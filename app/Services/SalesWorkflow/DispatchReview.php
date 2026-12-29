<?php

namespace App\Services\SalesWorkflow;

use App\Models\{Cheque, CustomerLedger, Invoice, InvoicePayment};
use App\Services\{ChequeReceiptParts, InvoiceChequeSettlement};
use App\Support\JalaliDate;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Recheck the approved receipts under the same locks as dispatch. Never post another payment. */
final class DispatchReview
{
    public function assertReceipts(Invoice $invoice, bool $lock = true): void
    {
        if (! $invoice->hasApprovedSalesTerms()) {
            return;
        }

        $terms = $invoice->preinvoiceOrder->sales_terms;
        $plan = $terms['dispatch_adjustment'] ?? $terms['plan'] ?? [];
        $open = $plan['open_amount'] ?? 0;
        if (($plan['total'] ?? null) !== (int) $invoice->total || ! is_int($open) || $open < 0
            || $open > $plan['total'] || $open > ($terms['plan']['open_amount'] ?? 0)
            || ($open && ($terms['plan']['open_account'] ?? false) !== true)) {
            $this->fail();
        }
        $required = $plan['total'] - $open;
        // A later discrepancy approval replaces the original decision and requires full reconciliation.
        $decision = null;
        if (array_key_exists('deferred_receipts', $terms) && ! isset($terms['dispatch_adjustment'])) {
            $decision = DeferredReceipts::decision($invoice);
            if (! $decision || ! isset($terms['approved_receipts'])) $this->fail();
        }
        $actual = collect($this->reconciledReceipts($invoice, $decision ? 0 : $required, $lock))->keyBy('id');
        if (array_key_exists('approved_receipts', $terms)) {
            if (! is_array($terms['approved_receipts'])) $this->fail();
            // The ledger offset has no payment row. Receipt-backed shares are
            // already in approved_receipts, so only the verified offset is extra.
            $confirmed = $terms['customer_credit']['offset'] ?? 0;
            foreach ($terms['approved_receipts'] as $entry) {
                $row = $actual->pull($entry['id'] ?? null);
                if (! $row || $row['amount'] !== ($entry['amount'] ?? null)
                    || $row['method'] !== ($entry['method'] ?? null)
                    || $row['due_date'] !== ($entry['due_date'] ?? null)) {
                    $this->fail();
                }
                $confirmed += $row['amount'];
            }
            if ($decision) {
                // Every originally posted receipt must still match. Only later receipts can close the gap.
                if ($confirmed + $decision['amount'] !== $required) $this->fail();
                if (! $decision['allow_early_dispatch'] && $actual->sum('amount') < $decision['amount']) {
                    throw ValidationException::withMessages([
                        'deferred_receipts' => 'تا تکمیل دریافت‌های فاکتور، فقط جمع‌آوری مجاز است.',
                    ]);
                }
            } elseif ($confirmed < $required) {
                $this->fail();
            }
            return;
        }

        // Earlier approvals have no receipt IDs. Match every original cheque once.
        if (! is_int($plan['cash'] ?? null) || ! is_array($plan['cheques'] ?? null)
            || $actual->where('method', 'cash')->sum('amount') < $plan['cash']) $this->fail();
        foreach ($plan['cheques'] as $cheque) {
            $due = JalaliDate::toGregorianDate($cheque['due_date'] ?? '');
            $id = $actual->search(fn ($row) => $row['method'] === 'cheque' && $row['amount'] === ($cheque['amount'] ?? null)
                && $row['due_date'] === $due);
            if (! $due || $id === false) $this->fail();
            $actual->forget($id);
        }
    }

    /** Match the finance decision to its offset even while a cancellation hides it from totals. */
    public function verifiedCredit(Invoice $invoice, bool $lock = true): ?array
    {
        $terms = $invoice->preinvoiceOrder?->sales_terms ?? [];
        $row = Invoice::supportsCustomerCredits()
            ? DB::table('invoice_customer_credits')->where('invoice_id', $invoice->id)
                ->when($lock, fn ($query) => $query->lockForUpdate())->first()
            : null;
        if (!array_key_exists('customer_credit', $terms)) {
            if ($row) $this->fail();
            return null;
        }

        $credit = $terms['customer_credit'];
        if (!is_array($credit) || !is_array($terms['approved_receipts'] ?? null)
            || ($credit['invoice_id'] ?? null) !== (int) $invoice->id
            || ($credit['customer_id'] ?? null) !== (int) $invoice->customer_id
            || !is_int($credit['applied_by'] ?? null) || $credit['applied_by'] < 1
            || !is_int($credit['amount'] ?? null) || $credit['amount'] < 1
            || !is_int($terms['plan']['cash'] ?? null) || $credit['amount'] > $terms['plan']['cash']
            || !is_int($credit['offset'] ?? null) || $credit['offset'] < 0
            || !is_array($credit['receipt_shares'] ?? null)) $this->fail();
        $offset = $credit['offset'];
        if (($offset === 0 && $row) || ($offset > 0 && (!$row
            || (int) $row->amount !== $offset || (int) $row->customer_id !== $credit['customer_id']
            || (int) $row->applied_by !== $credit['applied_by']))) $this->fail();

        $approved = collect($terms['approved_receipts'])->keyBy('id');
        foreach ($credit['receipt_shares'] as $id => $amount) {
            if (!is_int($id) || !is_int($amount) || $amount < 1 || ($approved->get($id)['amount'] ?? null) !== $amount) {
                $this->fail();
            }
        }
        if ($offset + array_sum($credit['receipt_shares']) !== $credit['amount']) $this->fail();
        return $credit;
    }

    /** Caller locks the invoice. Required is before any credit; return real receipts only. */
    public function reconciledReceipts(Invoice $invoice, int $required, bool $lock = true): array
    {
        $invoice->setRelation('payments', $invoice->payments()->orderBy('id')->when($lock, fn ($query) => $query->lockForUpdate())->get());
        if (InvoicePayment::supportsAllocations()) {
            $invoice->setRelation('sharedPayments', $invoice->sharedPayments()->orderBy('invoice_payments.id')->when($lock, fn ($query) => $query->lockForUpdate())->get());
        }
        $payments = $invoice->appliedPayments()->sortBy('id');
        $creditUse = $this->verifiedCredit($invoice, $lock);
        $sharesFromCredit = $creditUse['receipt_shares'] ?? [];
        if ($sharesFromCredit) {
            $actual = $payments->keyBy('id');
            foreach ($sharesFromCredit as $id => $amount) {
                $payment = $actual->get($id);
                if (!$payment || $payment->invoice_id !== null || $payment->invoiceShare() !== $amount) $this->fail();
            }
        }
        $covered = ($creditUse['offset'] ?? 0) + $payments->sum(fn ($p) => $p->invoiceShare());
        if ($required < 0 || $covered < $required) $this->fail();
        if ($payments->isEmpty()) return [];

        $ids = $payments->pluck('id')->all();
        $credits = CustomerLedger::where('reference_type', InvoicePayment::class)->where('type', 'credit')
            ->whereIn('reference_id', $ids)->when($lock, fn ($query) => $query->lockForUpdate())->get()->groupBy('reference_id');
        $allocations = InvoicePayment::supportsAllocations()
            ? DB::table('invoice_payment_allocations')->whereIn('invoice_payment_id', $ids)
                ->orderBy('invoice_id')->when($lock, fn ($query) => $query->lockForUpdate())->get()->groupBy('invoice_payment_id')
            : collect();
        $cheques = Cheque::whereIn('invoice_payment_id', $ids)->with(['depositEntry' => fn ($q) => $q->when($lock, fn ($query) => $query->lockForUpdate())])
            ->orderBy('id')->when($lock, fn ($query) => $query->lockForUpdate())->get()->groupBy('invoice_payment_id');
        $parts = ChequeReceiptParts::active($ids, $lock);
        $approvedDates = collect($invoice->preinvoiceOrder?->sales_terms['approved_receipts'] ?? [])->pluck('due_date', 'id');
        // A later receipt can also be allocated from a customer statement. Custody alone
        // does not complete cheque registration for a collection-only approval.
        $requireRegistration = ($invoice->preinvoiceOrder?->sales_terms['deferred_receipts']['allow_early_dispatch'] ?? null) === false;

        $result = [];
        foreach ($payments as $payment) {
            $id = $payment->id;
            $credit = $credits->get($id, collect());
            $shares = $allocations->get($id, collect())->pluck('amount', 'invoice_id')->all();
            $share = $payment->invoiceShare();
            if ((int) $payment->customer_id !== (int) $invoice->customer_id || $share < 1
                || ! in_array($payment->method, ['cash', 'online', 'cheque'], true)
                || ($payment->invoice_id && $shares) || array_sum($shares) > (int) $payment->amount
                || $credit->count() !== 1 || (int) $credit->first()->amount !== (int) $payment->amount
                || (int) $credit->first()->customer_id !== (int) $invoice->customer_id) $this->fail();
            $instruments = $cheques->get($id, collect());
            $due = null;
            if ($payment->method === 'cheque') {
                $asCredit = isset($sharesFromCredit[$id]);
                $due = $this->checkCheques($payment, $instruments, $parts->get($id, collect()), $shares, $invoice->id, $approvedDates->get($id), $requireRegistration, $asCredit);
            } elseif ($instruments->isNotEmpty()) {
                $this->fail();
            }
            $result[] = ['id' => $id, 'amount' => $share, 'method' => $payment->method === 'cheque' ? 'cheque' : 'cash', 'due_date' => $due];
        }
        return $result;
    }

    private function checkCheques(InvoicePayment $payment, Collection $all, Collection $parts, array $shares, int $invoiceId, mixed $approvedDate, bool $requireRegistration, bool $asCredit): string
    {
        $current = $all->reject(fn (Cheque $cheque) => $cheque->collection_state === 'replaced');
        if (! ChequeReceiptParts::valid($payment, $current, $parts)) $this->fail();
        $offsets = $parts->pluck('offset_rial', 'cheque_id');
        foreach ($current as $cheque) {
            if ($shares && ! isset(ChequeReceiptParts::intervalShares($shares, (int) $offsets->get($cheque->id, 0), $cheque->amount)[$invoiceId])) {
                continue;
            }
            $state = InvoiceChequeSettlement::state($cheque);
            if (! in_array($state, ['in_hand', 'deposited', 'cleared', 'cash_settled'], true)
                || ($asCredit && !in_array($state, ['cleared', 'cash_settled'], true))
                || ($requireRegistration && in_array($state, ['in_hand', 'deposited'], true) && $cheque->status !== 'registered')) {
                $this->fail();
            }
        }
        // A prior receipt may already have been replaced when finance approved it.
        // A later replacement does not invalidate the maturity vouched for at approval.
        if (is_string($approvedDate) && $all->contains(fn (Cheque $cheque) =>
            $cheque->amount === (int) $payment->amount && InvoiceChequeSettlement::date($cheque->due_date) === $approvedDate)) {
            return $approvedDate;
        }
        return InvoiceChequeSettlement::date($all->first()->due_date) ?? $this->fail();
    }

    private function fail(): never
    {
        throw ValidationException::withMessages([
            'receipts' => 'دریافت‌ها یا وضعیت چک‌ها با تأیید مالی تطابق ندارد. از «ارجاع» برای بررسی مالی استفاده کنید.',
        ]);
    }
}
