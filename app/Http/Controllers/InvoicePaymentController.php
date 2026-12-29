<?php

namespace App\Http\Controllers;

use App\Models\Customer;
use App\Models\Invoice;
use App\Models\InvoicePayment;
use App\Models\CustomerLedger;
use App\Services\PaymentRegistrationService;
use App\Services\ReceiptAllocationService;
use App\Services\InvoiceChequeSettlement;
use App\Support\ActivityLogger;
use App\Support\PhoneNormalizer;
use App\Support\SalesActivityFormat;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Morilog\Jalali\Jalalian;

class InvoicePaymentController extends Controller
{
    public function __construct(private readonly PaymentRegistrationService $paymentService, private readonly ReceiptAllocationService $allocator)
    {
    }

    public function store(string $uuid, Request $request)
    {
        abort_unless($this->canHandleFinanceActions(), 403);
        $invoice = Invoice::query()->where('uuid', $uuid)->firstOrFail();
        $request->validate(['allocation_mode' => 'prohibited', 'allocations' => 'prohibited']);

        return $this->receive($request, $invoice->customer, $invoice);
    }

    public function storeForCustomer(Customer $customer, Request $request)
    {
        abort_unless($this->canHandleFinanceActions(), 403);

        return $this->receive($request, $customer);
    }

    private function receive(Request $request, ?Customer $customer, ?Invoice $selected = null)
    {
        $split = $request->filled('allocation_mode');
        $enabled = InvoicePayment::supportsAllocations();
        if ($split && (!$enabled || !$customer)) {
            throw ValidationException::withMessages(['allocation_mode' => 'امکان تقسیم دریافت برای این پرونده فراهم نیست.']);
        }
        $this->normalizeAmounts($request);
        $input = $this->paymentInput($request);
        $allocation = $split ? $this->allocationInput($request) : [];
        $reviewKey = null;
        $invoiceId = $selected?->id ?? $request->input('invoice_id');
        if (!$split && !$selected) {
            if ($enabled && is_string($invoiceId) && preg_match('/^review:([1-9]\d{0,18}):[a-f0-9]{64}$/D', $invoiceId, $match)) {
                $request->validate(['receipt_token'=>'required|uuid', 'allocations'=>'prohibited',
                    'cheque_status'=>'exclude_unless:method,cheque|required|in:registered'], [
                        'cheque_status.in'=>'برای مابه‌التفاوت فاکتور فقط چک ثبت‌شده بپذیرید.',
                    ]);
                $reviewKey = $invoiceId;
                $invoiceId = $match[1];
            } else {
                $request->validate(['invoice_id' => 'required|integer|min:1', 'allocations' => 'prohibited']);
            }
        }
        $source = $selected ? 'invoice_page' : 'account_statement';

        $payment = DB::transaction(function () use ($customer, $input, $invoiceId, $source, $allocation, $enabled, $split, $reviewKey) {
            if ($customer) Customer::whereKey($customer->id)->lockForUpdate()->firstOrFail();
            $invoice = null;
            $remaining = null;
            $amount = (int) $input['amount'];
            $shares = null;
            if ($split) {
                $shares = $this->allocator->validateShares($customer, $amount, $allocation);
            } else {
                $invoice = Invoice::query()->whereKey($invoiceId)->where('customer_id', $customer?->id)
                    ->lockForUpdate()->first();
                if (!$invoice) {
                    throw ValidationException::withMessages(['invoice_id' => 'فاکتور انتخاب‌شده متعلق به این مشتری نیست.']);
                }
                $invoice->assertNotCancelled();
                $remaining = $reviewKey
                    ? $this->allocator->assertReviewTarget(auth()->user(), $invoice, $reviewKey, $amount)
                    : $invoice->remaining_amount;
                if ($enabled && $customer && $input['method'] === 'cheque') {
                    // The checkbox carries the exact rial amount finance agreed to leave unassigned.
                    // Recheck under lock even if the invoice now covers the entire cheque.
                    $unassigned = max(0, $amount - $remaining);
                    if ($unassigned !== (int) ($input['confirmed_cheque_credit'] ?? 0)) {
                        throw ValidationException::withMessages([
                            'confirmed_cheque_credit' => $unassigned
                                ? 'با ماندهٔ فعلی فاکتور، '.SalesActivityFormat::number($unassigned).' ریال از چک بدون فاکتور می‌ماند. برای ثبت، این مبلغ را تأیید کنید.'
                                : 'ماندهٔ فاکتور تغییر کرده است. کل مبلغ چک روی فاکتور می‌نشیند. دوباره بررسی کنید.',
                        ]);
                    }
                }
                if ($enabled && $customer && $amount > $remaining) {
                    $shares = $remaining > 0 ? [$invoice->id => $remaining] : [];
                }
            }

            $data = $this->normalizeEditPaymentPayload($input, $invoice, $customer);
            if (!$enabled) unset($data['receipt_token']);
            if (!empty($data['receipt_token']) && InvoicePayment::where('receipt_token', $data['receipt_token'])->lockForUpdate()->exists()) {
                throw ValidationException::withMessages(['receipt_token' => 'این دریافت قبلاً ثبت شده است. صفحه را تازه کنید.']);
            }
            $payment = $this->paymentService->registerForInvoice(
                $shares === null ? $invoice : null, $data, $customer?->id, auth()->id()
            );
            if ($shares !== null) $this->allocator->replace($payment, $shares);

            ActivityLogger::log('invoice_payment_added', $invoice ?? $payment, 'دریافت مشتری ثبت شد.', [
                'payment_id' => $payment->id, 'invoice_id' => $invoice?->id,
                'customer_id' => $customer?->id, 'amount' => $amount,
                'remaining_before' => $remaining,
                'remaining_after' => $remaining === null ? null : max($remaining - $amount, 0),
                'method' => $payment->method, 'source' => $source,
                'allocations' => $shares, 'allocation_mode' => $reviewKey ? 'review' : ($allocation['allocation_mode'] ?? 'single'),
                'review_id' => $reviewKey ? $invoice->preinvoiceOrder->sales_terms['review_request']['id'] : null,
                'unapplied' => $shares === null ? 0 : $amount - array_sum($shares),
            ]);
            return $payment;
        }, 3);

        $message = 'پرداخت '.$this->methodLabel($payment->method).' ثبت شد.';
        if ($payment->unappliedAmount() > 0) {
            $message .= ' '.SalesActivityFormat::number($payment->unappliedAmount()).' ریال برای تخصیص بعدی در حساب مشتری ماند.';
        }
        return back()->with('success', $message);
    }

    private function normalizeAmounts(Request $request): void
    {
        $parts = [];
        foreach (['amount', 'cheque_amount', 'confirmed_cheque_credit'] as $name) {
            if ($request->has($name)) $parts[$name] = $this->rial($request->input($name));
        }
        $request->merge($parts);
    }

    private function rial(mixed $value): mixed
    {
        if ($value === null || is_int($value)) return $value;
        if (!is_string($value)) return 'invalid';
        $value = PhoneNormalizer::normalizeDigits($value);
        return preg_match('/^\d{1,3}(?:[,٬]\d{3})+$/Du', $value)
            ? str_replace([',','٬'], '', $value) : $value;
    }

    private function allocationInput(Request $request): array
    {
        if (is_array($request->input('allocations'))) {
            $request->merge(['allocations' => array_map($this->rial(...), $request->input('allocations'))]);
        }
        return $request->validate([
            'invoice_id' => 'prohibited',
            'allocation_mode' => 'required|in:manual,oldest',
            'allocations' => 'sometimes|array',
            'allocations.*' => 'required|integer|min:1',
            'confirm_credit' => 'sometimes|accepted',
        ], ['allocations.*.integer' => 'سهم هر فاکتور را به ریال و به صورت عدد صحیح وارد کنید.',
            'allocations.*.min' => 'سهم فاکتور باید مثبت باشد.']);
    }

    public function editForCustomer(Customer $customer, InvoicePayment $payment)
    {
        abort_unless($this->canHandleFinanceActions(), 403);
        abort_unless((int) $payment->customer_id === (int) $customer->id, 404);
        $payment->load('currentInstruments', 'invoice');
        $payment->setRelation('cheque', $payment->currentInstruments->first());
        abort_unless($payment->invoice_id === null || (int) $payment->invoice?->customer_id === (int) $customer->id, 404);
        $canAllocate = InvoicePayment::supportsAllocations() && !$payment->currentInstruments->contains(fn ($item) => InvoiceChequeSettlement::awaitingResolution($item))
            && in_array($payment->method, ['cash', 'cheque'], true)
            && ($payment->invoice_id === null || ($payment->receipt_token && !$payment->invoice->isCancelled()));
        $options = $canAllocate ? $this->allocator->options($customer, $payment->shares()) : collect();

        $ledgers = CustomerLedger::query()->where('reference_type', InvoicePayment::class)->where('reference_id', $payment->id)->get();
        $ledger = $ledgers->first();
        $managementIssue = $this->isSiteOnlinePayment($payment, $payment->invoice) || $ledgers->count() !== 1 || (int) $ledger->customer_id !== (int) $customer->id
            || $ledger->type !== 'credit' || (int) $ledger->amount !== (int) $payment->amount
            || ($payment->cheque && !InvoiceChequeSettlement::matchesReceipt($payment, $payment->cheque))
            || ($payment->invoice_id === null && ($payment->unappliedAmount() < 0
                || array_diff_key($payment->shares(), $options->all())));
        return view('payments.edit', [
            'customer' => $customer, 'payment' => $payment,
            'version' => $this->paymentVersion($payment), 'managementIssue' => $managementIssue,
            'canAllocate' => $canAllocate, 'paymentInvoiceOptions' => $options,
            'collectionProtected' => InvoiceChequeSettlement::protectsReceipt($payment->cheque),
            'hasChequeDetails' => $payment->cheque?->hasRegisteredDetails() ?? false,
        ]);
    }

    public function updateForCustomer(Customer $customer, InvoicePayment $payment, Request $request)
    {
        abort_unless($this->canHandleFinanceActions(), 403);
        abort_unless((int) $payment->customer_id === (int) $customer->id, 404);
        if ($request->input('operation') === 'allocate') {
            return $this->reallocate($customer, $payment, $request);
        }
        $this->normalizeAmounts($request);
        $data = $request->validate([
            'method' => ['required', Rule::in($payment->method === 'online' && $payment->invoice?->external_order_id
                ? ['online'] : array_unique(['cash', 'cheque', $payment->method]))],
            'amount' => 'required|integer|min:1',
            'payment_date' => 'required_unless:method,cheque|nullable|string|max:20',
            'bank_name' => 'nullable|string|max:255',
            'tracking_number' => 'nullable|string|max:190',
            'payment_identifier' => 'nullable|string|max:190',
            'note' => 'nullable|string|max:2000',
            'cheque_number' => 'required_if:method,cheque|nullable|string|max:255',
            'cheque_branch_name' => 'nullable|string|max:255',
            'due_date' => 'required_if:method,cheque|nullable|string|max:20',
            'received_date' => 'required_if:method,cheque|nullable|string|max:20',
            'cheque_customer_name' => 'nullable|string|max:255',
            'cheque_account_number' => 'nullable|string|max:255',
            'cheque_account_holder' => 'nullable|string|max:255',
            'cheque_status' => ['nullable', Rule::in(array_unique(['registered', 'unregistered', $payment->cheque?->status ?? 'unregistered']))],
            'reason' => 'required|string|min:5|max:1000',
            'version' => 'required|string|size:64',
        ]);

        DB::transaction(function () use ($customer, $payment, $data) {
            [$invoice, $payment, $ledger] = $this->lockPayment($customer, $payment, $data['version']);
            if ($invoice) $invoice->assertNotCancelled();
            $before = $this->paymentSnapshot($payment, $payment->cheque);
            $data = $this->normalizeEditPaymentPayload($data, $invoice, $customer);
            if ($payment->cheque?->hasRegisteredDetails(true) && ($data['method'] !== 'cheque'
                || (filled($payment->cheque->cheque_number)
                    && PhoneNormalizer::normalizeDigits($data['cheque_number']) !== PhoneNormalizer::normalizeDigits($payment->cheque->cheque_number)))) {
                throw ValidationException::withMessages(['payment' => 'این چک شناسه یا تصویر ثبت‌شده دارد. تغییر شماره یا تبدیل آن به دریافت نقدی امکان‌پذیر نیست.']);
            }
            if ($data['method'] === 'cheque') {
                $this->paymentService->assertNewCheques($customer->id, [$data], $payment->id);
            } elseif ($data['method'] === 'cash') {
                $this->paymentService->assertNewCash($customer->id, $data['amount'], $data['payment_identifier'], $payment);
            }
            if (!$invoice && array_sum($payment->shares()) > $data['amount']) {
                throw ValidationException::withMessages(['amount' => 'ابتدا سهم فاکتورها را کاهش دهید، سپس مبلغ دریافت را اصلاح کنید.']);
            }
            // An increase beyond the balance must remain available, including
            // when it is made through the existing single-invoice edit form.
            $cap = $invoice && InvoicePayment::supportsAllocations()
                ? max(0, (int) ($invoice->approved_ledger_amount ?? $invoice->total) - $invoice->applied_return_amount
                    - $invoice->allocatedPaymentTotal() + (int) $payment->amount)
                : null;
            $excess = $cap !== null && $data['amount'] > $cap && $data['amount'] !== (int) $payment->amount
                && in_array($data['method'], ['cash', 'cheque'], true);
            $payment->update([
                'invoice_id' => $excess ? null : $payment->invoice_id,
                'method' => $data['method'], 'amount' => (int) $data['amount'],
                'paid_at' => $data['paid_at'], 'bank_name' => $data['bank_name'] ?? null,
                'payment_identifier' => $data['method'] === 'cheque' ? $data['cheque_number'] : ($data['payment_identifier'] ?? null),
                'note' => $data['note'] ?? null,
            ]);
            if ($excess) {
                $this->allocator->replace($payment, $cap ? [$invoice->id => $cap] : []);
            }
            if ($data['method'] === 'cheque') {
                $payment->cheque()->updateOrCreate([], [
                    ...($payment->cheque ? [] : \App\Models\Cheque::newReceiptState()),
                    'bank_name' => $data['bank_name'] ?? null,
                    'branch_name' => $data['cheque_branch_name'] ?? null,
                    'cheque_number' => $data['cheque_number'], 'amount' => (int) $data['amount'],
                    'due_date' => $data['cheque_due_date'], 'received_at' => $data['cheque_received_at'],
                    'customer_name' => $data['cheque_customer_name'] ?? null,
                    'account_number' => $data['cheque_account_number'] ?? null,
                    'account_holder' => $data['cheque_account_holder'] ?? null,
                    'status' => $data['cheque_status'] ?? $payment->cheque?->status ?? 'unregistered',
                ]);
            } else {
                $payment->cheque()->delete();
            }
            $ledger->update(['amount' => (int) $payment->amount,
                'note' => $payment->invoice_id ? 'ثبت پرداخت برای فاکتور '.$invoice->uuid.' ('.$this->methodLabel($payment->method).')'
                    : 'ثبت دریافت مشتری · '.$this->methodLabel($payment->method).' · سند '.$payment->id]);
            $payment->unsetRelation('cheque')->load('cheque');
            ActivityLogger::log('invoice_payment_updated', $invoice ?? $payment, 'پرداخت مشتری ویرایش شد.', [
                'payment_id' => $payment->id, 'customer_id' => $customer->id,
                'before' => $before, 'after' => $this->paymentSnapshot($payment, $payment->cheque),
                'reason' => trim($data['reason']),
            ]);
        });
        return $this->paymentReturn($customer, $payment->invoice?->uuid)->with('success', 'پرداخت و مانده حساب به‌روزرسانی شد.');
    }

    public function destroyForCustomer(Customer $customer, InvoicePayment $payment, Request $request)
    {
        abort_unless($this->canHandleFinanceActions(), 403);
        abort_unless((int) $payment->customer_id === (int) $customer->id, 404);
        $data = $request->validate(['reason' => 'required|string|min:5|max:1000', 'version' => 'required|string|size:64']);
        $uuid = DB::transaction(function () use ($customer, $payment, $data) {
            [$invoice, $payment, $ledger] = $this->lockPayment($customer, $payment, $data['version']);
            if ($payment->cheque?->hasRegisteredDetails(true)) {
                throw ValidationException::withMessages(['payment' => 'برای حفظ شناسه و تصویر چک، حذف این دریافت غیرفعال است.']);
            }
            $before = $this->paymentSnapshot($payment, $payment->cheque);
            $ledger->delete();
            $payment->cheque()->delete();
            $payment->delete();
            ActivityLogger::log('invoice_payment_deleted', $invoice ?? $customer, 'پرداخت مشتری حذف شد.', [
                'payment_id' => $before['id'], 'customer_id' => $customer->id,
                'before' => $before, 'reason' => trim($data['reason']),
            ]);
            return $invoice?->uuid;
        });
        return $this->paymentReturn($customer, $uuid)->with('success', 'پرداخت حذف شد و مانده حساب به‌روزرسانی شد.');
    }

    private function reallocate(Customer $customer, InvoicePayment $payment, Request $request)
    {
        abort_unless(InvoicePayment::supportsAllocations() && in_array($payment->method, ['cash', 'cheque'], true)
            && ($payment->invoice_id === null || $payment->receipt_token), 403);
        $input = $this->allocationInput($request) + $request->validate([
            'reason' => 'required|string|min:5|max:1000', 'version' => 'required|string|size:64',
        ]);
        DB::transaction(function () use ($customer, $payment, $input) {
            [$invoice, $current, $ledger] = $this->lockPayment($customer, $payment, $input['version'], sharesOnly: true);
            if ($invoice) $invoice->assertNotCancelled();
            $before = $current->shares();
            $shares = $this->allocator->validateShares($customer, (int) $current->amount, $input, $before);
            if ($before === $shares) {
                throw ValidationException::withMessages(['allocations' => 'تغییری در سهم فاکتورها ایجاد نشده است.']);
            }
            if ($invoice) {
                $current->update(['invoice_id' => null]);
                $ledger->update(['note' => 'ثبت دریافت مشتری · '.$this->methodLabel($current->method).' · سند '.$current->id]);
            }
            $this->allocator->replace($current, $shares);
            ActivityLogger::log('invoice_payment_reallocated', $current, 'تقسیم دریافت بین فاکتورها اصلاح شد.', [
                'customer_id' => $customer->id, 'payment_id' => $current->id,
                'before' => $before, 'after' => $shares, 'reason' => trim($input['reason']),
                'unapplied' => (int) $current->amount - array_sum($shares),
            ]);
        }, 3);
        return redirect()->route('account-statements.show', $customer->id)
            ->with('success', 'سهم فاکتورها به‌روز شد. مبلغ دریافت و گردش حساب تغییری نکرد.');
    }

    private function isSiteOnlinePayment(InvoicePayment $payment, ?Invoice $invoice): bool
    {
        // Historical Site online entries need receipt reconciliation, not direct edits.
        return $payment->method === 'online' && (int) $invoice?->external_order_id > 0;
    }

    private function paymentVersion(InvoicePayment $payment): string
    {
        $snapshot = $this->paymentSnapshot($payment, $payment->cheque);
        if ($payment->currentInstruments->count() > 1) {
            $snapshot['instruments'] = $payment->currentInstruments->map(fn ($item) =>
                $item->only(['id','amount','status','collection_state','collection_revision']))->all();
        }
        return hash('sha256', json_encode($snapshot, JSON_THROW_ON_ERROR));
    }

    private function lockPayment(Customer $customer, InvoicePayment $original, string $version, bool $sharesOnly = false): array
    {
        Customer::whereKey($customer->id)->lockForUpdate()->firstOrFail();
        $invoice = $original->invoice_id ? Invoice::query()->whereKey($original->invoice_id)->lockForUpdate()->firstOrFail() : null;
        $payment = InvoicePayment::query()->whereKey($original->id)->lockForUpdate()->firstOrFail();
        if ($this->isSiteOnlinePayment($payment, $invoice)) {
            throw ValidationException::withMessages(['payment' => 'دریافت تاییدشده سایت قابل حذف یا ویرایش مستقیم نیست؛ سند اصلاحی مالی لازم است.']);
        }
        abort_unless((int) $payment->customer_id === (int) $customer->id
            && (!$invoice || (int) $invoice->customer_id === (int) $customer->id)
            && (int) $payment->invoice_id === (int) $invoice?->id, 404);
        if (!$invoice) {
            $payment->setRelation('allocatedInvoices', $payment->allocatedInvoices()->lockForUpdate()->get());
            if ($payment->unappliedAmount() < 0 || $payment->allocatedInvoices->contains(
                fn ($row) => (int) $row->customer_id !== (int) $customer->id || (int) $row->pivot->amount < 1
            )) {
                throw ValidationException::withMessages(['payment' => 'سهم فاکتورها نیازمند بررسی مالی است.']);
            }
        }
        $cheques = $payment->currentInstruments()->lockForUpdate()->get();
        $payment->setRelation('currentInstruments', $cheques);
        $payment->setRelation('cheque', $cheques->first());
        if ($payment->cheque && !InvoiceChequeSettlement::matchesReceipt($payment, $payment->cheque)) {
            throw ValidationException::withMessages(['payment' => 'روش یا مبلغ دریافت با چک پیوست هم‌خوان نیست. ابتدا ارتباط سند را بررسی کنید.']);
        }
        if (!hash_equals($this->paymentVersion($payment), $version)) {
            throw ValidationException::withMessages(['version' => 'این پرداخت تغییر کرده است؛ صفحه را دوباره باز کنید.']);
        }
        if ($sharesOnly && $cheques->contains(fn ($item) => InvoiceChequeSettlement::awaitingResolution($item))) {
            throw ValidationException::withMessages(['allocations' => 'ابتدا چک برگشتی را در چک‌های دریافتی تعیین تکلیف کنید.']);
        }
        if (!$sharesOnly && $payment->cheque) {
            $payment->cheque->setRelation('depositEntry', $payment->cheque->depositEntry()->lockForUpdate()->first());
            if (InvoiceChequeSettlement::protectsReceipt($payment->cheque)) {
                throw ValidationException::withMessages(['payment' => 'پیش از ویرایش یا حذف این دریافت، وضعیت وصول و واگذاری چک را بررسی کنید.']);
            }
        }
        $ledgers = CustomerLedger::query()->where('reference_type', InvoicePayment::class)
            ->where('reference_id', $payment->id)->lockForUpdate()->get();
        $ledger = $ledgers->first();
        if ($ledgers->count() !== 1 || (int) $ledger->customer_id !== (int) $customer->id
            || $ledger->type !== 'credit' || (int) $ledger->amount !== (int) $payment->amount) {
            throw ValidationException::withMessages(['payment' => 'سند مالی این پرداخت نیاز به بررسی دارد؛ تغییری ثبت نشد.']);
        }
        return [$invoice, $payment, $ledger];
    }

    private function paymentReturn(Customer $customer, ?string $uuid)
    {
        if (!$uuid || request('return_to') === 'account-statement') {
            return redirect()->route('account-statements.show', $customer->id);
        }

        return \App\Support\PageAccessCatalog::userCanRoute(auth()->user(), 'invoices.show')
            ? redirect()->route('invoices.show', $uuid)
            : redirect()->route('account-statements.show', $customer->id);
    }

    private function paymentSnapshot(InvoicePayment $payment, ?\App\Models\Cheque $cheque): array
    {
        return [
            'id' => $payment->id,
            'invoice_id' => $payment->invoice_id,
            'allocations' => $payment->invoice_id === null ? $payment->shares() : null,
            'customer_id' => $payment->customer_id,
            'created_by' => $payment->created_by,
            'method' => $payment->method,
            'amount' => (int) $payment->amount,
            'paid_at' => $payment->paid_at,
            'bank_name' => $payment->bank_name,
            'payment_identifier' => $payment->payment_identifier,
            'receipt_image' => $payment->receipt_image,
            'note' => $payment->note,
            'cheque' => $cheque?->only(['id', 'cheque_number', 'bank_name', 'branch_name', 'amount', 'due_date', 'received_at', 'customer_name', 'customer_code', 'account_number', 'account_holder', 'image', 'status', 'collection_state', 'collection_date', 'collection_revision']),
        ];
    }

    private function paymentInput(Request $request): array
    {
        return $request->validate([
            'receipt_token' => 'required_with:allocation_mode|nullable|uuid',
            'confirmed_cheque_credit' => 'sometimes|integer|min:1',
            'method' => 'required|in:cash,cheque',
            'amount' => 'required|integer|min:1',
            'payment_date' => 'nullable|string|max:20',
            'paid_at' => 'nullable|date',
            'bank_name' => 'nullable|string|max:255',
            'tracking_number' => 'nullable|string|max:190',
            'payment_identifier' => 'nullable|string|max:190',
            'description' => 'nullable|string|max:2000',
            'note' => 'nullable|string|max:2000',
            'cheque_bank_name' => 'nullable|string|max:255',
            'branch_name' => 'nullable|string|max:255',
            'cheque_branch_name' => 'nullable|string|max:255',
            'cheque_number' => 'required_if:method,cheque|nullable|string|max:255',
            'cheque_amount' => 'nullable|integer|min:1',
            'due_date' => 'nullable|string|max:20',
            'cheque_due_date' => 'nullable|date',
            'received_date' => 'nullable|string|max:20',
            'cheque_received_at' => 'nullable|date',
            'cheque_owner_name' => 'nullable|string|max:255',
            'cheque_customer_name' => 'nullable|string|max:255',
            'customer_code' => 'nullable|string|max:255',
            'cheque_customer_code' => 'nullable|string|max:255',
            'cheque_account_number' => 'nullable|string|max:255',
            'cheque_account_holder' => 'nullable|string|max:255',
            'cheque_status' => 'nullable|in:registered,unregistered',
        ]);
    }

    private function normalizeEditPaymentPayload(array $data, ?Invoice $invoice, ?Customer $customer = null): array
    {
        $data['amount'] = (int) $data['amount'];
        if ($data['method'] === 'cheque' && isset($data['cheque_amount']) && (int) $data['cheque_amount'] !== $data['amount']) {
            throw ValidationException::withMessages(['cheque_amount' => 'مبلغ چک با مبلغ دریافت یکسان نیست.']);
        }
        $receivedAt = $this->normalizeDate($data['cheque_received_at'] ?? $data['received_date'] ?? null, 'received_date');
        $dueDate = $this->normalizeDate($data['cheque_due_date'] ?? $data['due_date'] ?? null, 'due_date');
        if (($data['method'] ?? 'cash') === 'cheque' && (! $receivedAt || ! $dueDate)) {
            throw ValidationException::withMessages(['received_date' => 'تاریخ دریافت و تاریخ سررسید چک الزامی است.']);
        }
        $data['paid_at'] = ($data['method'] ?? 'cash') === 'cheque'
            ? $receivedAt
            : ($data['paid_at'] ?? $this->normalizeDate($data['payment_date'] ?? null, 'payment_date') ?? now()->toDateString());
        $data['payment_identifier'] = $data['payment_identifier'] ?? $data['tracking_number'] ?? null;
        $data['note'] = $data['note'] ?? $data['description'] ?? null;
        $data['cheque_bank_name'] = $data['cheque_bank_name'] ?? $data['bank_name'] ?? null;
        $data['cheque_branch_name'] = $data['cheque_branch_name'] ?? $data['branch_name'] ?? null;
        $data['cheque_due_date'] = $dueDate;
        $data['due_date'] = $dueDate;
        $data['cheque_received_at'] = $receivedAt;
        $data['cheque_customer_name'] = $data['cheque_customer_name'] ?? $data['cheque_owner_name'] ?? $invoice?->customer_name ?? $customer?->display_name ?? $invoice?->customer?->display_name ?? null;
        $data['cheque_customer_code'] = $data['cheque_customer_code'] ?? $data['customer_code'] ?? $customer?->crm_customer_id ?? $invoice?->customer?->crm_customer_id ?? $invoice?->customer_id ?? null;
        $data['cheque_amount'] = $data['cheque_amount'] ?? $data['amount'];

        return $data;
    }

    private function normalizeDate(?string $value, string $field): ?string
    {
        if (blank($value)) return null;
        $normalized = strtr(trim($value), ['۰'=>'0','۱'=>'1','۲'=>'2','۳'=>'3','۴'=>'4','۵'=>'5','۶'=>'6','۷'=>'7','۸'=>'8','۹'=>'9','٠'=>'0','١'=>'1','٢'=>'2','٣'=>'3','٤'=>'4','٥'=>'5','٦'=>'6','٧'=>'7','٨'=>'8','٩'=>'9','-'=>'/','.'=>'/']);
        $date = null;
        if (preg_match('/^1[34]\d{2}\/\d{1,2}\/\d{1,2}$/', $normalized)) {
            $date = \App\Support\JalaliDate::toGregorianDate($normalized);
        } elseif (preg_match('/^(\d{4})\/(\d{1,2})\/(\d{1,2})$/', $normalized, $parts)
            && (int) $parts[1] >= 1900 && checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1])) {
            $date = sprintf('%04d-%02d-%02d', $parts[1], $parts[2], $parts[3]);
        }
        if (!$date) throw ValidationException::withMessages([$field => 'تاریخ واردشده معتبر نیست.']);
        return $date;
    }

    private function methodLabel(string $method): string
    {
        return $this->paymentService->methodLabel($method);
    }

    private function canHandleFinanceActions(): bool
    {
        $user = auth()->user();

        return $user && ! \App\Support\AccountStatementAccess::cannotPost($user)
            && ($user->isAdministrator() || $user->hasAnyRole(['Manager', 'manager', 'finance', 'Accountant']) || $user->can('finance.approve'));
    }
}
