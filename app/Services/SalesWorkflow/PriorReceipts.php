<?php

namespace App\Services\SalesWorkflow;

use App\Models\{CustomerLedger, Invoice, InvoicePayment, User};
use App\Services\{ChequeReceiptParts, ChequeTrackingStart, InvoiceChequeSettlement, ReceiptAllocationService};
use App\Support\{AccountStatementAccess, ActivityLogger, JalaliDate, SalesWorkflow};
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

/** Reuse the customer's existing credit. Never change its original receipt or ledger entry. */
final class PriorReceipts
{
    public function __construct(private readonly ReceiptAllocationService $allocator) {}

    public function enabled(User $actor): bool
    {
        return SalesWorkflow::canReview($actor, 'finance') && !AccountStatementAccess::readOnly($actor)
            && InvoicePayment::supportsAllocations() && Schema::hasTable('cheque_tracking_start')
            && DB::table('cheque_tracking_start')->where('id', 1)->exists();
    }

    private function query(int $customerId)
    {
        return InvoicePayment::query()->where('customer_id', $customerId)->whereNull('invoice_id')
            ->where('id', '>', ChequeTrackingStart::lastPaymentId())->whereIn('method', ['cash', 'cheque'])
            ->where('amount', '>', 0)->whereNotNull('paid_at');
    }

    public function options(User $actor, int $customerId, array $plan): array
    {
        $options = ['cash'=>[], 'cheques'=>[]];
        if (!$customerId || (!$plan['cash'] && !$plan['cheques']) || !$this->enabled($actor)) {
            return $options;
        }
        $payments = $this->query($customerId)
            ->where(function ($q) use ($plan) {
                if ($plan['cash']) {
                    $q->where(fn ($q) => $q->where('method', 'cash')->where('amount', '>=', $plan['cash']));
                }
                if ($plan['cheques']) {
                    $q->orWhere(fn ($q) => $q->where('method', 'cheque')->whereIn('amount', array_column($plan['cheques'], 'amount')));
                }
            })
            ->with(['allocatedInvoices', 'currentInstruments.depositEntry'])->orderByDesc('id')->get();
        $credits = CustomerLedger::where('reference_type', InvoicePayment::class)
            ->whereIntegerInRaw('reference_id', $payments->modelKeys())->get()->groupBy('reference_id');
        $parts = ChequeReceiptParts::active($payments->where('method', 'cheque')->modelKeys());
        foreach ($payments as $payment) {
            $entry = $this->entry($payment, $credits->get($payment->id, collect()), $parts->get($payment->id, collect()));
            if (!$entry) continue;
            if ($payment->method === 'cash' && $entry['available'] >= $plan['cash']) {
                $options['cash'][] = $entry;
            } elseif ($payment->method === 'cheque') {
                foreach ($plan['cheques'] as $i => $approved) {
                    if ($entry['available'] === $approved['amount']
                        && $entry['due_date'] === JalaliDate::toGregorianDate($approved['due_date'])) {
                        $options['cheques'][$i][] = $entry;
                    }
                }
            }
        }
        return $options;
    }

    private function entry(InvoicePayment $payment, $credits, $parts): ?array
    {
        $credit = $credits->first();
        if ($credits->count() !== 1 || $credit->type !== 'credit'
            || (int) $credit->customer_id !== (int) $payment->customer_id || (int) $credit->amount !== (int) $payment->amount
            || $payment->allocatedInvoices->contains(fn ($i) => (int) $i->customer_id !== (int) $payment->customer_id
                || $i->isCancelled() || $i->cancelled_at || (int) $i->pivot->amount < 1)
            || $payment->unappliedAmount() < 1) {
            return null;
        }
        $cheque = $payment->currentInstruments->first();
        if ($payment->method === 'cheque') {
            // A cheque covers exactly one agreed maturity. No inferred split, no historic import.
            if ($payment->currentInstruments->count() !== 1 || $payment->allocatedInvoices->isNotEmpty()
                || $cheque->id <= ChequeTrackingStart::lastChequeId()
                || !ChequeReceiptParts::valid($payment, $payment->currentInstruments, $parts)
                || !in_array($cheque->status, ['registered', 'cleared'], true)
                || blank($cheque->bank_name) || blank($cheque->cheque_number) || !$cheque->due_date
                || !in_array(InvoiceChequeSettlement::state($cheque), ['in_hand','deposited','cleared'], true)) {
                return null;
            }
        } elseif ($cheque) {
            return null;
        }
        $receipt = [
            'id' => $payment->id, 'available' => $payment->unappliedAmount(),
            'reference' => $payment->payment_identifier, 'date' => JalaliDate::date($payment->paid_at),
            'bank' => $cheque?->bank_name, 'number' => $cheque?->cheque_number,
            'due_date' => InvoiceChequeSettlement::date($cheque?->due_date),
        ];
        $receipt['token'] = $payment->id.'.'.hash('sha256', json_encode([
            $receipt, $payment->customer_id, $payment->method, $payment->shares(), $credit->id,
            $payment->updated_at, $cheque?->id, $cheque?->collection_revision,
        ], JSON_THROW_ON_ERROR));
        // A pending cheque is already excluded from confirmed customer credit.
        $receipt['credit_reserved'] = $cheque && InvoiceChequeSettlement::state($cheque) === 'cleared'
            ? $receipt['available'] : 0;
        return $receipt;
    }

    /** Called after locking the customer. Re-read all eligibility checks inside the sale transaction. */
    public function lock(User $actor, int $customerId, mixed $token, int $amount, ?string $dueDate, string $key): InvoicePayment
    {
        abort_unless(DB::transactionLevel() > 0 && $this->enabled($actor), 403);
        $error = ValidationException::withMessages([$key=>'دریافت قبلی تغییر کرده یا با توافق فروش هم‌خوان نیست. صفحه را دوباره باز کنید.']);
        if (!is_string($token) || !preg_match('/^([1-9]\d{0,18})\.[a-f0-9]{64}$/D', $token, $match) || $amount < 1) {
            throw $error;
        }
        $payment = $this->query($customerId)->whereKey($match[1])
            ->where('method', $dueDate === null ? 'cash' : 'cheque')->lockForUpdate()->first();
        if (!$payment) throw $error;
        $payment->setRelation('allocatedInvoices', $payment->allocatedInvoices()->lockForUpdate()->get());
        $instruments = $payment->currentInstruments()->lockForUpdate()->get();
        foreach ($instruments as $cheque) {
            $cheque->setRelation('depositEntry', $cheque->depositEntry()->lockForUpdate()->first());
        }
        $payment->setRelation('currentInstruments', $instruments);
        $credits = CustomerLedger::where('reference_type', InvoicePayment::class)
            ->where('reference_id', $payment->id)->lockForUpdate()->get();
        $parts = $dueDate === null ? collect() : ChequeReceiptParts::active([$payment->id], true)->get($payment->id, collect());
        $entry = $this->entry($payment, $credits, $parts);
        if (!$entry || !hash_equals($entry['token'], $token) || $entry['available'] < $amount
            || $entry['due_date'] !== $dueDate || ($dueDate !== null && $entry['available'] !== $amount)) {
            throw $error;
        }
        return $payment;
    }

    /** The new invoice has just been issued. Keep every other allocation exactly as it was. */
    public function apply(User $actor, Invoice $invoice, InvoicePayment $payment, int $amount): void
    {
        $before = $payment->shares();
        if (DB::transactionLevel() < 1 || $amount < 1 || (int) $invoice->customer_id !== (int) $payment->customer_id
            || isset($before[$invoice->id]) || $amount > $payment->unappliedAmount()) {
            throw ValidationException::withMessages(['allocations'=>'امکان ارجاع دریافت قبلی به این فاکتور وجود ندارد.']);
        }
        $after = $before + [$invoice->id=>$amount];
        $this->allocator->replace($payment, $after);
        ActivityLogger::logForActor($actor->id, 'invoice_payment_reallocated', $payment,
            'دریافت قبلی مشتری در زمان صدور فاکتور به آن ارجاع شد.', [
                'payment_id'=>$payment->id, 'invoice_id'=>$invoice->id, 'customer_id'=>$invoice->customer_id,
                'before'=>$before, 'after'=>$after, 'unapplied'=>(int) $payment->amount - array_sum($after),
            ]);
    }
}
