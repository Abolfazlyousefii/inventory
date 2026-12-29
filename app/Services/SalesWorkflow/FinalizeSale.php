<?php

namespace App\Services\SalesWorkflow;

use App\Models\Customer;
use App\Models\Invoice;
use App\Models\PreinvoiceOrder;
use App\Models\User;
use App\Services\CustomerLedgerService;
use App\Services\PaymentRegistrationService;
use App\Services\PreinvoiceReservationService;
use App\Support\BundleContentsDisplay;
use App\Support\DocumentCodeGenerator;
use App\Support\JalaliDate;
use App\Support\OpenAccountAccess;
use App\Support\PhoneNormalizer;
use App\Support\ReservationSideEffects;
use App\Support\SalesDocumentTotals;
use App\Support\SalesWorkflow;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

final class FinalizeSale
{
    public function __construct(
        private readonly PreinvoiceReservationService $reservations,
        private readonly CustomerLedgerService $ledger,
        private readonly PaymentRegistrationService $payments,
        private readonly PriorReceipts $prior,
        private readonly CustomerCashCredit $credit,
    ) {}

    /** The controller verifies the submitted version before calling the service. */
    public function finalize(PreinvoiceOrder $order, User $actor, array $input): Invoice
    {
        abort_unless(SalesWorkflow::enabled(), 404);
        abort_unless(SalesWorkflow::canReview($actor, 'finance'), 403);

        return ReservationSideEffects::transaction(function () use ($order, $actor, $input): Invoice {
            $locked = PreinvoiceOrder::query()->whereKey($order->id)->lockForUpdate()->firstOrFail();
            $existing = Invoice::query()->where('preinvoice_order_id', $locked->id)->lockForUpdate()->first();
            if ($existing && $locked->sales_stage === 'completed' && $locked->status === PreinvoiceOrder::STATUS_CONVERTED_TO_INVOICE) {
                return $existing;
            }
            if ($existing || $locked->sales_stage !== 'finance' || $locked->status !== PreinvoiceOrder::STATUS_PENDING_FINANCE) {
                $this->fail('preinvoice', 'این پیش‌فاکتور در انتظار تأیید مالی نیست.');
            }
            $locked->setRelation('items', $locked->items()->with('product')->lockForUpdate()->get());
            if (! hash_equals(SalesWorkflow::version($locked), SalesWorkflow::version($order))) {
                $this->fail('preinvoice', 'توافق فروش تغییر کرده است. صفحه را دوباره بارگذاری کنید.');
            }
            if ($locked->stock_released_at || ! $locked->stock_frozen_until?->isFuture()) {
                $this->fail('preinvoice', $this->reservations->expiredMessage());
            }
            $this->reservations->assertFinanceApprovable($locked, $actor);
            if (! $locked->customer_id || ! Customer::query()->whereKey($locked->customer_id)->lockForUpdate()->first(['id'])) {
                $this->fail('customer', 'برای ثبت سند، پیش‌فاکتور باید به پروندهٔ معتبر مشتری متصل باشد.');
            }

            $plan = $this->approvedPlan($locked);
            $note = $this->text($input['note'] ?? null, 'note', 'توضیح تأیید مالی را وارد کنید.', 2000);
            $deferred = $this->flag($input, 'defer_receipts');
            $early = $this->flag($input, 'allow_early_dispatch');
            if ($early && ! $deferred) {
                $this->fail('allow_early_dispatch', 'مجوز ارسال زودتر فقط برای دریافت‌های ناتمام است.');
            }
            if ($deferred) {
                if (isset($plan['open_amount']) || ! SalesWorkflow::hasMatchingSchedule($plan, $plan['total'])) {
                    $this->fail('defer_receipts', 'ثبت بعدی دریافت‌ها فقط برای توافق عادی نقد و چک امکان‌پذیر است.');
                }
                $date = is_string($input['follow_up_date'] ?? null)
                    ? PhoneNormalizer::normalizeDigits(trim($input['follow_up_date'])) : '';
                // Use the same Jalali year range as FinanceDate in the finance desk.
                $followUp = preg_match('~^1[2-5]\d{2}/\d{2}/\d{2}$~D', $date) ? JalaliDate::toGregorianDate($date) : null;
                if (! $followUp || $followUp < today()->toDateString()) {
                    $this->fail('follow_up_date', 'تاریخ شمسی پیگیری را از امروز به بعد انتخاب کنید.');
                }
            }
            $amount = $this->rials($input['customer_credit'] ?? 0);
            if ($amount === null || $amount > $plan['cash'] || (!$amount && filled($input['customer_credit_version'] ?? null))) {
                $this->fail('customer_credit', 'مبلغ بستانکاری را تا سقف سهم نقدی مصوب وارد کنید.');
            }
            if ($amount && filled($input['cash_receipt'] ?? null)) {
                $this->fail('customer_credit', 'برای سهم نقدی فقط یکی از دو گزینهٔ بستانکاری یا رسید قبلی را انتخاب کنید.');
            }
            $receipts = $this->receipts($plan, $input, $locked->customer_id, $actor, $deferred, $amount);
            $credit = $amount ? $this->credit->reserve($actor, $locked, $amount, $input['customer_credit_version'] ?? null, $receipts) : null;
            app(SalesCredit::class)->verifyForPosting($locked, $plan, $receipts, $amount);
            $invoice = $this->issue($locked, $plan, $actor);
            $this->ledger->syncInvoiceDebit($invoice);
            $terms = $locked->sales_terms;
            unset($terms['customer_credit'], $terms['deferred_receipts']);
            if ($credit) {
                $terms['customer_credit'] = $this->credit->record($invoice, $actor, $credit);
                $receipts = array_merge($receipts, $credit['receipts']);
            }
            $approvedReceipts = $reused = [];
            foreach ($receipts as $receipt) {
                if (isset($receipt['prior'])) {
                    $payment = $receipt['prior'];
                    $this->prior->apply($actor, $invoice, $payment, $receipt['amount']);
                    $reused[] = $payment->id;
                } else {
                    $payment = $this->payments->registerForInvoice($invoice, $receipt + [
                        'note' => $note,
                        'cheque_customer_name' => $invoice->customer_name,
                    ], $invoice->customer_id, $actor->id);
                }
                $approvedReceipts[] = [
                    'id' => $payment->id, 'amount' => $receipt['amount'],
                    'method' => $receipt['method'], 'due_date' => $receipt['due_date'] ?? null,
                ];
            }

            $terms['approved_receipts'] = $approvedReceipts;
            if ($deferred) {
                $terms['deferred_receipts'] = [
                    'version' => 1, 'invoice_id' => (int) $invoice->id, 'customer_id' => (int) $invoice->customer_id,
                    'approved_by' => (int) $actor->id, 'approved_at' => now()->toDateTimeString(),
                    'total' => $plan['total'], 'amount' => $plan['total'] - array_sum(array_column($approvedReceipts, 'amount')) - ($credit['offset'] ?? 0),
                    'reason' => $note, 'follow_up_date' => $followUp, 'allow_early_dispatch' => $early,
                ];
            }
            $this->reservations->consumeOfficialReservationsForOrder($locked, $actor);
            $locked->forceFill([
                'sales_stage' => 'completed',
                'sales_terms' => $terms,
                'status' => PreinvoiceOrder::STATUS_CONVERTED_TO_INVOICE,
                'stock_frozen_until' => null,
                'stock_released_at' => now(),
                'total_price' => $invoice->total,
            ]);
            $posted = collect($approvedReceipts)->reject(fn ($row) => isset($credit['receipt_shares'][$row['id']]));
            $changes = 'فاکتور '.$invoice->uuid.' به مبلغ '.number_format($invoice->total).' ریال، نقدی '.number_format($posted->where('method', 'cash')->sum('amount')).' ریال';
            if ($amount) {
                $changes .= '، استفاده از بستانکاری مشتری '.number_format($amount).' ریال';
            }
            if (isset($plan['open_amount'])) {
                $changes .= '، ماندهٔ حساب‌باز '.number_format($plan['open_amount']).' ریال';
            }
            if ($count = $posted->where('method', 'cheque')->count()) {
                $changes .= ' و '.$count.' چک ثبت‌شده با تأیید استعلام';
            }
            if ($deferred) {
                $changes .= '، ماندهٔ دریافت '.number_format($terms['deferred_receipts']['amount']).' ریال، پیگیری '.JalaliDate::date($followUp)
                    .($early ? '، ارسال پیش از تکمیل دریافت‌ها مجاز است' : '، فقط جمع‌آوری تا تکمیل دریافت‌ها');
            }
            if ($reused) {
                $changes .= '، استفاده از دریافت قبلی شمارهٔ '.implode('، ', $reused);
            }
            SalesWorkflow::record($locked, $actor, 'تأیید مالی و صدور فاکتور', $note, $changes);
            $locked->save();

            return $invoice;
        });
    }

    private function approvedPlan(PreinvoiceOrder $order): array
    {
        $terms = $order->sales_terms;
        $contract = $order->discount_breakdown ?? [];
        $plan = $terms['plan'] ?? null;
        $discount = $terms['discount'] ?? null;
        if (! is_array($plan) || ! is_array($contract) || ! is_int($discount) || $order->items->isEmpty()
            || $order->items->contains(fn ($item) => $item->quantity < 1 || $item->price < 1
                || (int) $item->line_discount_amount !== 0 || $item->line_total !== SalesDocumentTotals::lineSubtotal($item))) {
            $this->fail('preinvoice', 'اقلام یا توافق فروش معتبر نیست. پیش‌فاکتور را به مدیر فروش برگردانید.');
        }
        $totals = SalesDocumentTotals::calculate($order->items, $discount, (int) $order->shipping_price);
        $net = $totals['grand_total'];
        // Do not reprice historical approvals. New agreements must be free of
        // freight at the point where finance matches cash and cheque receipts.
        if (($terms['shipping_at_dispatch'] ?? false) && (int) $order->shipping_price !== 0) {
            $this->fail('preinvoice', 'کرایه فقط در صف ارسال تعیین می‌شود. توافق را به مدیر فروش برگردانید.');
        }
        if (($terms['subtotal'] ?? null) !== $totals['subtotal_before_discount']
            || (isset($terms['quantities']) && $order->items->contains(fn ($item) => ($terms['quantities'][$item->id] ?? null) !== $item->quantity))
            || (isset($terms['shipping']) && $terms['shipping'] !== $totals['shipping'])
            || $discount !== $totals['invoice_discount'] || (int) $order->discount_amount !== $discount
            || ($terms['net'] ?? null) !== $net || ($plan['net'] ?? null) !== $net || $net < 1
            || ! is_int($plan['cash'] ?? null) || $plan['cash'] < 0 || $plan['cash'] > $net
            || ! is_array($plan['cheques'] ?? null) || ! array_is_list($plan['cheques'])
            || ! is_int($plan['increase'] ?? null) || ($plan['total'] ?? null) !== $net + $plan['increase']
            || (int) $order->total_price !== $plan['total']) {
            $this->fail('preinvoice', 'مبالغ پیش‌فاکتور با توافق مدیر فروش یکسان نیست. توافق را دوباره بررسی کنید.');
        }

        // Spreading the fee changes the customer's copy only. Reconcile the saved
        // approval, never reprice cheques or add the fee a second time at posting.
        if (array_key_exists('sales_increase', $contract) || array_key_exists('spread_fee', $contract)
            || array_key_exists('spread_fee', $terms)) {
            $spread = $terms['spread_fee'] ?? false;
            if (! is_bool($spread) || ($contract['spread_fee'] ?? false) !== $spread
                || ($contract['sales_increase'] ?? null) !== $plan['increase']
                || ($contract['shipping'] ?? null) !== $totals['shipping']
                || ($contract['grand_total'] ?? null) !== $plan['total']) {
                $this->fail('preinvoice', 'کارمزد، نحوهٔ نمایش آن یا مبلغ مصوب تغییر کرده است. توافق را به مدیر فروش برگردانید.');
            }
        }

        if (array_key_exists('open_account', $plan) || array_key_exists('open_amount', $plan)
            || array_key_exists('open_customer_id', $terms)) {
            if (($terms['open_customer_id'] ?? null) !== (int) $order->customer_id
                || ($plan['open_account'] ?? false) !== true || ! SalesWorkflow::hasMatchingSchedule($plan, $plan['total'])
                || ! OpenAccountAccess::allowed($order->customer_id, true)) {
                $this->fail('open_account', 'مجوز یا مبلغ حساب‌باز معتبر نیست. پیش‌فاکتور را به مدیر فروش ارجاع دهید.');
            }
        }

        return $plan;
    }

    private function flag(array $input, string $key): bool
    {
        return match ($input[$key] ?? null) {
            null, false, 0, '0' => false,
            true, 1, '1' => true,
            default => $this->fail($key, 'وضعیت انتخاب معتبر نیست.'),
        };
    }

    /** The agreement caps cash and supplies immutable cheque amounts and due dates. */
    private function receipts(array $plan, array $input, int $customerId, User $actor, bool $deferred, int $credit): array
    {
        $cash = $plan['cash'] - $credit;
        $received = $input['cash_received'] ?? ($cash === 0 && ($credit || isset($plan['open_amount'])) ? 0 : null);
        if ($deferred) {
            $cash = $received === null || $received === '' ? 0 : $this->rials($received);
            if ($cash === null || $cash > $plan['cash'] - $credit) {
                $this->fail('cash_received', 'مبلغ دریافتی باید بین صفر و ماندهٔ سهم نقدی باشد.');
            }
        } elseif ($this->rials($received) !== $cash) {
            $this->fail('cash_received', $credit ? 'جمع بستانکاری و دریافت جدید باید برابر سهم نقدی مصوب باشد.' : 'مبلغ دریافتی باید با مبلغ نقدی مصوب مدیر فروش برابر باشد.');
        }
        $rows = $input['cheques'] ?? [];
        if (! is_array($rows) || ! array_is_list($rows) || count($rows) !== count($plan['cheques'])) {
            $this->fail('cheques', 'برای هر چک مصوب دقیقاً یک سند ثبت کنید.');
        }
        if ($rows && ! in_array($input['inquiry'] ?? null, [true, 1, '1'], true)) {
            $this->fail('inquiry', 'پیش از تأیید چک‌ها، نتیجهٔ استعلام مشتری را تأیید کنید.');
        }
        $today = now()->toDateString();
        $reference = $input['cash_reference'] ?? '';
        if (! is_string($reference) || mb_strlen(trim($reference)) > 190) {
            $this->fail('cash_reference', 'شناسهٔ رسید نقدی باید حداکثر ۱۹۰ نویسه باشد.');
        }
        $reference = PhoneNormalizer::normalizeDigits(trim($reference));
        if ($cash === 0 && $reference !== '') {
            $this->fail('cash_reference', 'برای فروش بدون دریافت نقدی نمی‌توان شناسهٔ رسید نقدی ثبت کرد.');
        }
        $receipts = $cash > 0 ? [[
            'method' => 'cash', 'amount' => $cash, 'paid_at' => $today,
            'payment_identifier' => $reference !== '' ? $reference : null,
        ]] : [];
        if (isset($input['cash_receipt']) && $input['cash_receipt'] !== '') {
            if ($cash === 0 || $cash !== $plan['cash']) {
                $this->fail('cash_receipt', 'برای انتخاب دریافت قبلی، کل مبلغ نقدی مصوب را وارد کنید.');
            }
            if ($reference !== '') {
                $this->fail('cash_reference', 'برای دریافت قبلی، شناسهٔ رسید جدید وارد نکنید.');
            }
            $receipts[0]['prior'] = $this->prior->lock($actor, $customerId, $input['cash_receipt'], $cash, null, 'cash_receipt');
        } elseif ($cash > 0 && $reference !== '') {
            $this->payments->assertNewCash($customerId, $cash, $reference, field: 'cash_reference');
        }
        $seen = $cheques = [];
        foreach ($plan['cheques'] as $i => $approved) {
            $row = $rows[$i];
            $key = "cheques.$i";
            if (! is_array($row)) {
                $this->fail($key, 'اطلاعات چک را بررسی کنید.');
            }
            if (! is_int($approved['amount'] ?? null) || $approved['amount'] < 1
                || ! is_string($approved['due_date'] ?? null) || ! ($date = JalaliDate::toGregorianDate($approved['due_date']))
                || (array_key_exists('amount', $row) && $this->rials($row['amount']) !== $approved['amount'])
                || (array_key_exists('due_date', $row) && (! is_string($row['due_date']) || JalaliDate::toGregorianDate($row['due_date']) !== $date))) {
                $this->fail($key, 'برای تغییر مبلغ یا سررسید چک، پیش‌فاکتور را به مدیر فروش برگردانید.');
            }
            if ($this->flag($row, 'defer')) {
                $details = array_diff_key($row, array_flip(['defer', 'amount', 'due_date']));
                if (! $deferred || array_filter($details, fn ($value) => filled($value))) {
                    $this->fail("$key.defer", 'برای چک دریافت‌نشده، مشخصات یا رسید ثبت نکنید.');
                }
                continue;
            }
            if (! in_array($row['registered'] ?? null, [true, 1, '1'], true)) {
                $this->fail("$key.registered", 'تا زمان دریافت و ثبت چک، ارسال به انبار امکان‌پذیر نیست.');
            }
            $prior = null;
            if (isset($row['receipt']) && $row['receipt'] !== '') {
                $prior = $this->prior->lock($actor, $customerId, $row['receipt'], $approved['amount'], $date, "$key.receipt");
                $number = $prior->currentInstruments->sole()->cheque_number;
                $bank = $prior->currentInstruments->sole()->bank_name;
                $account = $prior->currentInstruments->sole()->account_number;
            } else {
                $number = PhoneNormalizer::normalizeDigits($this->text($row['number'] ?? null, "$key.number", 'شمارهٔ چک را وارد کنید.', 64));
                $bank = $this->text($row['bank'] ?? null, "$key.bank", 'نام بانک را وارد کنید.', 120);
                $account = $this->optionalDetail($row['account_number'] ?? null, "$key.account_number", 'شماره حساب');
            }
            $this->payments->checkBatchSerial($seen, $bank, $number, $account, "$key.number");
            if ($prior) {
                $cheques[] = ['method'=>'cheque', 'amount'=>$approved['amount'], 'due_date'=>$date, 'prior'=>$prior];
                continue;
            }
            $cheques[] = [
                'method' => 'cheque', 'amount' => $approved['amount'], 'due_date' => $date,
                'received_at' => $today, 'cheque_number' => $number, 'cheque_bank_name' => $bank,
                'cheque_branch_name' => $this->optionalDetail($row['branch'] ?? null, "$key.branch", 'شعبه'),
                'cheque_account_number' => $account !== null ? PhoneNormalizer::normalizeDigits($account) : null,
                'cheque_account_holder' => $this->optionalDetail($row['account_holder'] ?? null, "$key.account_holder", 'صاحب حساب'),
                'cheque_status' => 'registered',
            ];
        }
        if ($cheques) {
            $new = array_filter($cheques, fn ($cheque) => !isset($cheque['prior']));
            if ($new) $this->payments->assertNewCheques($customerId, $new);
            $receipts = array_merge($receipts, $cheques);
        }
        $covered = array_sum(array_column($receipts, 'amount')) + ($plan['open_amount'] ?? 0) + $credit;
        if ($deferred && $covered >= $plan['total']) {
            $this->fail('defer_receipts', 'دریافت‌ها کامل است. تأیید عادی را انتخاب کنید.');
        }
        if (! $deferred && $covered !== $plan['total']) {
            $this->fail('cheques', 'جمع مبالغ نقدی و چک‌ها با مبلغ فروش شرایطی برابر نیست.');
        }

        return $receipts;
    }

    private function optionalDetail(mixed $value, string $key, string $label): ?string
    {
        if ($value === null || (is_string($value) && $this->payments->comparisonKey($value) === '')) {
            return null;
        }

        return $this->text($value, $key, "$label را به‌درستی وارد کنید.", 255);
    }

    private function issue(PreinvoiceOrder $order, array $plan, User $actor): Invoice
    {
        if (! preg_match('/^\d{5}$/D', (string) $order->uuid)) {
            $order->uuid = DocumentCodeGenerator::nextInvoiceCode();
        }
        $used = Invoice::query()->where('uuid', $order->uuid)->lockForUpdate()->first(['id']);
        $discount = $order->sales_terms['discount'];
        $invoice = new Invoice($order->only([
            'seller_id', 'customer_id', 'customer_name', 'customer_mobile', 'customer_address',
            'province_id', 'city_id', 'shipping_id', 'shipping_price',
        ]) + [
            'uuid' => $used ? DocumentCodeGenerator::nextInvoiceCode() : $order->uuid,
            'preinvoice_order_id' => $order->id,
            'document_date' => $order->display_document_date,
            'discount_amount' => $discount,
            'invoice_discount_type' => $discount ? 'amount' : null,
            'invoice_discount_value' => $discount,
            'invoice_discount_amount' => $discount,
            'product_discount_amount' => 0,
            'discount_allocation_mode' => 'product_lines',
            'subtotal' => $order->sales_terms['subtotal'],
            'total' => $plan['total'],
            'status' => Invoice::STATUS_PENDING_COLLECTION,
            'status_changed_at' => now(),
            'status_changed_by' => $actor->id,
        ]);
        $invoice->sales_increase = $plan['increase'];
        $invoice->save();
        $supportsBundles = Schema::hasColumn('invoice_items', 'bundle_components_snapshot');
        foreach ($order->items as $item) {
            $invoice->items()->create($item->only([
                'product_id', 'variant_id', 'source_warehouse_id', 'quantity', 'price', 'line_total',
            ]) + [
                'sort_order' => (int) $item->sort_order,
                'line_discount_amount' => 0,
                ...($supportsBundles && $item->product?->is_bundle
                    ? ['bundle_components_snapshot' => BundleContentsDisplay::fromVariant($item->variant_id)] : []),
            ]);
        }
        $invoice->load('items');
        $invoice->discount_breakdown = SalesDocumentTotals::canonicalBreakdown($invoice, SalesDocumentTotals::fromDocument($invoice));
        $invoice->save();

        return $invoice;
    }

    private function rials(mixed $value): ?int
    {
        if (! is_string($value) && ! is_int($value)) {
            return null;
        }
        $text = str_replace('٬', ',', PhoneNormalizer::normalizeDigits(trim((string) $value)));

        return preg_match('/^(?:\d{1,18}|\d{1,3}(?:,\d{3}){1,5})$/D', $text)
            ? (int) str_replace(',', '', $text) : null;
    }

    private function text(mixed $value, string $key, string $message, int $limit): string
    {
        if (! is_string($value) || mb_strlen(trim($value)) > $limit || $this->payments->comparisonKey($value) === '') {
            $this->fail($key, $message." (حداکثر $limit نویسه)");
        }

        return trim($value);
    }

    private function fail(string $key, string $message): never
    {
        throw ValidationException::withMessages([$key => $message]);
    }
}
