<?php

namespace App\Services\SalesWorkflow;

use App\Models\{Customer, CustomerLedger, Invoice, InvoicePayment, PreinvoiceOrder, User};
use App\Services\{ChequeReceiptParts, ChequeTrackingStart, InvoiceChequeSettlement};
use Illuminate\Support\Facades\{DB, Schema};
use Illuminate\Validation\ValidationException;

/**
 * The sale debit consumes the customer's balance by itself. Only link the existing
 * money to this invoice. Never create a second receipt or a second ledger entry.
 */
final class CustomerCashCredit
{
    public function __construct(private readonly PriorReceipts $prior) {}

    public function preview(User $actor, PreinvoiceOrder $order, int $cash): ?array
    {
        if ($cash < 1 || !$order->customer_id || !$this->prior->enabled($actor)
            || !Schema::hasTable('invoice_customer_credits')) {
            return null;
        }
        $state = $this->snapshot($order->customer_id, false);
        return [
            'available' => $state['available'], 'limit' => min($cash, $state['available']),
            'withheld' => $state['withheld'], 'version' => $this->version($order, $state),
        ];
    }

    private function version(PreinvoiceOrder $order, array $state): string
    {
        return hash_hmac('sha256', json_encode([
            $order->id, $order->customer_id, $state['available'], $state['fingerprint'],
        ], JSON_THROW_ON_ERROR), config('app.key'));
    }

    /** The order and customer are locked by FinalizeSale before this current read. */
    public function reserve(User $actor, PreinvoiceOrder $order, int $amount, mixed $version, array $receipts): array
    {
        abort_unless(DB::transactionLevel() && $this->prior->enabled($actor), 403);
        if (!Schema::hasTable('invoice_customer_credits')) $this->stale();
        $state = $this->snapshot($order->customer_id, true);
        if (!is_string($version) || !hash_equals($this->version($order, $state), $version)) $this->stale();

        // A settled cheque explicitly selected for an agreed maturity cannot fund cash as well.
        foreach ($receipts as $receipt) {
            $id = $receipt['prior']->id ?? null;
            if ($id && isset($state['sources'][$id])) {
                $state['available'] -= $state['sources'][$id]->unappliedAmount();
                unset($state['sources'][$id]);
            }
        }
        if ($amount < 1 || $amount > $state['available']) $this->stale();

        // Use traceable, unassigned receipts first. The remainder is already in
        // the account, e.g. a posted sales return, adjustment or opening credit.
        $offset = $amount;
        $shares = $prior = [];
        foreach ($state['sources'] as $id => $payment) {
            $part = min($offset, $payment->unappliedAmount());
            $shares[$id] = $part;
            $prior[] = [
                'prior' => $payment, 'method' => $payment->method === 'cheque' ? 'cheque' : 'cash', 'amount' => $part,
                'due_date' => InvoiceChequeSettlement::date($payment->currentInstruments->first()?->due_date),
            ];
            $offset -= $part;
            if (!$offset) break;
        }
        return ['amount' => $amount, 'offset' => $offset, 'receipt_shares' => $shares, 'receipts' => $prior];
    }

    public function record(Invoice $invoice, User $actor, array $credit): array
    {
        abort_unless(DB::transactionLevel(), 500);
        unset($credit['receipts']);
        $keys = ['invoice_id' => (int) $invoice->id, 'customer_id' => (int) $invoice->customer_id, 'applied_by' => (int) $actor->id];
        if ($credit['offset'] > 0) {
            DB::table('invoice_customer_credits')->insert($keys + [
                'amount' => $credit['offset'], 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
        return $keys + $credit;
    }

    /** Reinstating a sale cannot consume credit spent on another sale since cancellation. */
    public function assertRestorable(Invoice $invoice): void
    {
        $terms = $invoice->preinvoiceOrder?->sales_terms;
        $credit = $terms['customer_credit'] ?? null;
        if (!$credit) return;
        $state = $this->snapshot($invoice->customer_id, true, $invoice->id);
        $required = $credit['amount'];
        foreach ($terms['approved_receipts'] ?? [] as $receipt) {
            $id = $receipt['id'];
            if (isset($state['sources'][$id]) && !isset($credit['receipt_shares'][$id])) {
                $required += $receipt['amount'];
            }
        }
        foreach ($credit['receipt_shares'] as $id => $amount) {
            if (!isset($state['sources'][$id]) || $state['sources'][$id]->unappliedAmount() < $amount) $this->stale();
        }
        // A later warehouse reduction may have released some of the original
        // credit even before cancellation. Only the revised sale is restored.
        $required = min($required, max(0, (int) $invoice->total - $state['attached']));
        if ($state['available'] < $required) {
            throw ValidationException::withMessages(['invoice' => 'بستانکاری قطعی مشتری برای بازگردانی این فاکتور کافی نیست.']);
        }
    }

    /** Rebuild the same effective balance as Customer::withBalance, including opening balance. */
    private function snapshot(int $customerId, bool $lock, ?int $restoring = null): array
    {
        $current = static fn ($query) => $query->when($lock, fn ($q) => $q->lockForUpdate());
        $customer = $current(Customer::whereKey($customerId))->firstOrFail(['id', 'opening_balance']);
        $ledger = $current(CustomerLedger::effectiveForBalance()->where('customer_id', $customerId)->orderBy('id'))
            ->get(['id', 'reference_type', 'reference_id', 'type', 'amount']);
        $net = (int) $ledger->where('type', 'credit')->sum('amount')
            - (int) $ledger->where('type', 'debit')->sum('amount') - (int) $customer->opening_balance;
        $credits = $ledger->where('type', 'credit')->where('reference_type', InvoicePayment::class)->groupBy('reference_id');
        $payments = $current(InvoicePayment::query()->where('customer_id', $customerId)
            ->whereIntegerInRaw('id', $credits->keys()->all())->orderBy('id'))
            ->with(['allocatedInvoices' => $current, 'currentInstruments' => $current,
                'currentInstruments.depositEntry' => $current])->get()->keyBy('id');
        $parts = ChequeReceiptParts::active($payments->where('method', 'cheque')->modelKeys(), $lock);
        $withheld = $attached = 0;
        $sources = $evidence = [];
        foreach ($credits->sortKeys() as $id => $rows) {
            $payment = $payments->get($id);
            $face = (int) $rows->sum('amount');
            if (!$payment || $face < 1 || $rows->count() !== 1 || (int) $payment->amount !== $face) {
                $withheld += max(0, $face);
                continue;
            }
            if ($restoring && (int) $payment->invoice_id === $restoring) {
                $attached += $face;
                $withheld += $face;
                continue;
            }
            $instruments = $payment->currentInstruments;
            $pending = 0;
            if ($payment->method === 'cheque') {
                if (!ChequeReceiptParts::valid($payment, $instruments, $parts->get($id, collect()))) {
                    $withheld += $face;
                    continue;
                }
                foreach ($instruments as $instrument) {
                    if (!in_array(InvoiceChequeSettlement::state($instrument), ['cleared', 'cash_settled'], true)) {
                        $pending += (int) $instrument->amount;
                    }
                }
            } elseif ($instruments->isNotEmpty() || !in_array($payment->method, ['cash', 'online'], true)) {
                $withheld += $face;
                continue;
            }
            $free = $payment->unappliedAmount();
            $evidence[] = [$id, $pending, $payment->shares(), $payment->updated_at];
            if (!$payment->invoice_id && $free > 0) {
                // Keep ambiguous or historical free receipts for explicit reconciliation.
                if ($pending || !$payment->paid_at || $id <= ChequeTrackingStart::lastPaymentId()
                    || ($payment->method === 'cheque' && ($instruments->count() !== 1 || !$instruments->first()->due_date
                        || $instruments->first()->id <= ChequeTrackingStart::lastChequeId()))
                    || $payment->allocatedInvoices->contains(fn ($i) => (int) $i->customer_id !== $customerId
                        || $i->isCancelled() || $i->cancelled_at || $i->pivot->amount < 1)) {
                    $withheld += min($face, $free + $pending);
                    continue;
                }
                $sources[$id] = $payment;
            }
            $withheld += $pending;
        }
        return [
            'available' => max(0, $net - $withheld), 'withheld' => min(max(0, $net), $withheld),
            'sources' => $sources, 'attached' => $attached,
            'fingerprint' => [$customer->opening_balance, $ledger->toArray(), $evidence],
        ];
    }

    private function stale(): never
    {
        throw ValidationException::withMessages([
            'customer_credit' => 'بستانکاری قطعی مشتری تغییر کرده یا کافی نیست. صفحه را تازه و مبلغ را دوباره بررسی کنید.',
        ]);
    }
}
