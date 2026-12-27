<?php

namespace App\Services;

use App\Models\{Cheque, Customer, Invoice, InvoicePayment, User};
use App\Support\{AccountStatementAccess, ActivityLogger, JalaliDate, PageAccessCatalog, PhoneNormalizer};
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** Both screens change the same physical cheque. Never post another receipt here. */
final class ReceivedChequeCollection
{
    public const SAVED = 'وضعیت چک ثبت شد. گردش حساب مشتری تغییری نکرد.';

    public static function permitted(User $actor): bool
    {
        return Cheque::tracksCollection() && !AccountStatementAccess::readOnly($actor)
            && PageAccessCatalog::userCanRoute($actor, 'finance.cheques.index')
            && PageAccessCatalog::userCanRoute($actor, 'finance.cheques.collection')
            && InvoiceChequeSettlement::canHandleFinance($actor);
    }

    public static function canManage(User $actor, Cheque $cheque): bool
    {
        if (!self::permitted($actor)) return false;
        self::load($cheque);

        return self::problem($cheque) === null
            && self::invoices($cheque->payment)->every(fn (Invoice $invoice) =>
                InvoiceChequeSettlement::canManage($actor)
                && app(SalesDocumentAccessService::class)->canViewInvoiceReadonly($invoice, $actor));
    }

    private static function load(Cheque $cheque): void
    {
        $cheque->loadMissing(['depositEntry', 'payment.customer', 'payment.invoice']);
        if (InvoicePayment::supportsAllocations()) $cheque->loadMissing('payment.allocatedInvoices');
    }

    private static function invoices(InvoicePayment $payment)
    {
        $invoices = InvoicePayment::supportsAllocations() ? $payment->allocatedInvoices->toBase() : collect();
        if ($payment->invoice) $invoices->push($payment->invoice);

        return $invoices->sortBy('id')->values();
    }

    public static function version(Cheque $cheque): string
    {
        self::load($cheque);
        $payment = $cheque->payment;

        return hash('sha256', json_encode([
            $cheque->only(['id', 'invoice_payment_id', 'cheque_number', 'bank_name', 'branch_name', 'account_number',
                'amount', 'received_at', 'due_date', 'status', 'collection_state', 'collection_date', 'collection_revision']),
            $payment?->only(['id', 'customer_id', 'invoice_id', 'amount', 'method', 'paid_at', 'payment_identifier', 'bank_name', 'updated_at']),
            $payment ? self::invoices($payment)->map(fn (Invoice $invoice) => [
                $invoice->id, $invoice->customer_id, $invoice->status, $invoice->cancelled_at, $invoice->pivot?->amount,
            ]) : [],
            $cheque->depositEntry?->only(['id', 'amount', 'version', 'status', 'effective_date']),
        ], JSON_THROW_ON_ERROR));
    }

    private static function problem(Cheque $cheque): ?string
    {
        if ($cheque->id <= ChequeTrackingStart::lastChequeId()) {
            return 'این چک مربوط به سوابق قبلی است و در صف پیگیری جدید قرار ندارد.';
        }
        if (in_array($cheque->collection_state, ['replaced','cash_settled'], true)) {
            return 'این چک قبلاً جایگزین یا به‌صورت نقدی تسویه شده است.';
        }
        $payment = $cheque->payment;
        if (!$payment?->customer || !InvoiceChequeSettlement::matchesReceipt($payment, $cheque)) {
            return 'مشخصات چک با دریافت مشتری هم‌خوانی ندارد. ابتدا سند را بررسی کنید.';
        }
        if (in_array($cheque->status, ['cleared', 'returned', 'bounced'], true)) {
            return 'این چک قبلاً در سوابق مالی تعیین تکلیف شده است.';
        }
        $invoices = self::invoices($payment);
        if ($payment->invoice_id !== null && (!$payment->invoice || $invoices->count() !== 1)) {
            return 'ارجاع مستقیم و سهم‌های چک با هم سازگار نیستند.';
        }
        $sum = 0;
        foreach ($invoices as $invoice) {
            if ($invoice->isCancelled() || $invoice->cancelled_at) return 'یکی از فاکتورهای این چک لغو شده است.';
            if ((int) $invoice->customer_id !== (int) $payment->customer_id) return 'مشتری فاکتور با دریافت یکسان نیست.';
            $share = $payment->invoice_id === null ? (int) $invoice->pivot->amount : (int) $payment->amount;
            $sum += $share;
            if ($share <= 0 || $sum > (int) $payment->amount) return 'سهم فاکتورها با مبلغ چک سازگار نیست.';
        }

        return null;
    }

    /** Recheck receipt ownership, invoice access and the exact reviewed version under one lock. */
    public function forUpdate(User $actor, Cheque $cheque, string $version, ?string $invoiceUuid = null): Cheque
    {
        abort_unless(DB::transactionLevel() > 0, 500);
        abort_unless($invoiceUuid === null ? self::permitted($actor)
            : Cheque::tracksCollection() && InvoiceChequeSettlement::canManage($actor), 403);
        $current = $this->lockReceipt($cheque);
        $payment = $current->payment;
        $invoices = self::invoices($payment);
        $source = $invoiceUuid === null ? null : $invoices->firstWhere('uuid', $invoiceUuid);
        abort_if($invoiceUuid !== null && !$source, 404);
        foreach ($invoices as $invoice) {
            abort_unless(InvoiceChequeSettlement::canManage($actor)
                && app(SalesDocumentAccessService::class)->canViewInvoiceReadonly($invoice, $actor), 403);
        }
        if ($problem = self::problem($current)) $this->fail($problem);
        if ($source) {
            $share = ChequeReceiptParts::intervalShares($payment->shares(), ChequeReceiptParts::offset($current), $current->amount)[$source->id] ?? 0;
            abort_unless($share > 0, 404);
            $expected = InvoiceChequeSettlement::version($current, $source->id, $share);
        } else {
            $expected = self::version($current);
        }
        if (!hash_equals($expected, $version)) $this->fail('چک یا سهم فاکتورها تغییر کرده است. وضعیت تازه را بررسی کنید.');
        return $current;
    }

    public function change(User $actor, Cheque $cheque, array $input, ?string $invoiceUuid = null): void
    {
        abort_unless($invoiceUuid === null ? self::permitted($actor)
            : Cheque::tracksCollection() && InvoiceChequeSettlement::canManage($actor), 403);
        $data = Validator::make($input, [
            'collection_state' => ['required', 'string', Rule::in(array_keys(InvoiceChequeSettlement::STATES))],
            'collection_date' => ['required', 'string', 'max:10'],
            'version' => ['required', 'string', 'size:64'],
            'reason' => ['nullable', 'string', 'max:500'],
        ], [
            'collection_date.required' => 'تاریخ تغییر وضعیت را وارد کنید.',
            'collection_state.*' => 'وضعیت معتبر چک را انتخاب کنید.',
            'version.*' => 'صفحه را تازه کنید و دوباره وضعیت چک را بررسی کنید.',
            'reason.*' => 'توضیح باید متنی و حداکثر ۵۰۰ حرف باشد.',
        ])->validate();
        $solar = PhoneNormalizer::normalizeDigits($data['collection_date']);
        $date = preg_match('~^1[34]\d{2}/\d{1,2}/\d{1,2}$~D', $solar) ? JalaliDate::toGregorianDate($solar) : null;
        if (!$date || $date > now('Asia/Tehran')->toDateString()) $this->fail('تاریخ شمسی معتبر تا امروز را وارد کنید.');

        DB::transaction(function () use ($actor, $cheque, $invoiceUuid, $data, $date) {
            $current = $this->forUpdate($actor, $cheque, $data['version'], $invoiceUuid);
            $payment = $current->payment;
            $invoices = self::invoices($payment);
            $source = $invoiceUuid === null ? null : $invoices->firstWhere('uuid', $invoiceUuid);

            $received = InvoiceChequeSettlement::date($current->received_at)
                ?? InvoiceChequeSettlement::date($payment->paid_at ? Carbon::parse($payment->paid_at) : null);
            if ($received && $date < $received) $this->fail('تاریخ انتخابی قبل از تاریخ دریافت چک است.');

            $previous = InvoiceChequeSettlement::state($current);
            $previousDate = $current->collection_date?->toDateString();
            $next = $data['collection_state'];
            $reason = trim($data['reason'] ?? '');
            if ($previous === $next && $previousDate === $date) $this->fail('این وضعیت برای همین تاریخ ثبت شده است.');
            $correction = in_array($previous, ['cleared', 'bounced'], true) || ($previous === 'deposited' && $next === 'in_hand')
                || ($previous === $next && $previousDate);
            if (($next === 'bounced' || $correction) && mb_strlen($reason) < 3) {
                $this->fail($next === 'bounced' ? 'دلیل برگشت چک را بنویسید.' : 'دلیل اصلاح وضعیت چک را بنویسید.');
            }
            if (!$correction && $previousDate && $date < $previousDate) {
                $this->fail('تاریخ جدید نباید پیش از آخرین تغییر وضعیت باشد.');
            }

            $current->forceFill([
                'collection_state' => $next, 'collection_date' => $date,
                'collection_revision' => (int) $current->collection_revision + 1,
            ])->save();
            ActivityLogger::logForActor($actor->id, 'cheque.collection_changed', $current, 'تغییر وضعیت وصول چک', [
                'invoice_id' => $source?->id ?? $payment->invoice_id, 'invoice_ids' => $invoices->pluck('id')->all(),
                'payment_id' => $payment->id, 'customer_id' => $payment->customer_id,
                'before' => $previous, 'after' => $next, 'previous_date' => $previousDate,
                'date' => $date, 'reason' => $reason, 'revision' => $current->collection_revision,
            ]);
        }, 3);
    }

    private function lockReceipt(Cheque $cheque): Cheque
    {
        // Follow the same lock order as editing the receipt. Reload all links
        // inside this transaction, including other invoices sharing the cheque.
        $hint = InvoicePayment::find($cheque->invoice_payment_id);
        if (!$hint || !($customer = Customer::whereKey($hint->customer_id)->lockForUpdate()->first())) {
            $this->fail('دریافت یا مشتری این چک پیدا نشد.');
        }
        $invoice = $hint->invoice_id ? Invoice::whereKey($hint->invoice_id)->lockForUpdate()->first() : null;
        $payment = InvoicePayment::whereKey($hint->id)->lockForUpdate()->first();
        if (!$payment || (int) $payment->customer_id !== $customer->id || $payment->invoice_id !== $hint->invoice_id) {
            $this->fail('ارتباط سند تغییر کرده است. صفحه را تازه کنید.');
        }
        $payment->setRelation('customer', $customer)->setRelation('invoice', $invoice);
        if (InvoicePayment::supportsAllocations()) {
            $payment->setRelation('allocatedInvoices', $payment->allocatedInvoices()->orderBy('invoices.id')->lockForUpdate()->get());
        }
        $matches = $payment->currentInstruments()->lockForUpdate()->get();
        $payment->setRelation('currentInstruments', $matches);
        $current = $matches->firstWhere('id', $cheque->id);
        if (!$current) $this->fail('این چک دیگر فعال نیست. وضعیت تازه را بررسی کنید.');
        $current->setRelation('payment', $payment);
        $current->setRelation('depositEntry', $current->depositEntry()->lockForUpdate()->first());

        return $current;
    }

    private function fail(string $message): never
    {
        throw ValidationException::withMessages(['collection' => $message]);
    }
}
