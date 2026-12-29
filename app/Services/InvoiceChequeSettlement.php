<?php

namespace App\Services;

use App\Models\Cheque;
use App\Models\Invoice;
use App\Models\InvoicePayment;
use App\Models\User;
use App\Support\AccountStatementAccess;
use App\Support\JalaliDate;
use App\Support\PageAccessCatalog;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\{DB, Schema};

final class InvoiceChequeSettlement
{
    public const STATES = [
        'in_hand' => 'نزد شرکت',
        'deposited' => 'در جریان وصول',
        'cleared' => 'وصول‌شده',
        'bounced' => 'برگشتی',
    ];
    public const LABELS = self::STATES + [
        'cash_settled' => 'تسویه نقدی',
        'replaced' => 'جایگزین‌شده',
        'split' => 'تسویه چندبخشی',
        'unknown' => 'نیازمند بررسی',
        'legacy_unknown' => 'سابقهٔ قبلی · وصول نامشخص',
        'conflict' => 'مغایرت سند',
    ];

    public static function canManage(User $actor): bool
    {
        return !AccountStatementAccess::readOnly($actor)
            && PageAccessCatalog::userCanRoute($actor, 'invoices.show')
            && PageAccessCatalog::userCanRoute($actor, 'invoices.cheques.collection')
            && self::canHandleFinance($actor);
    }

    public static function canHandleFinance(User $actor): bool
    {
        return !AccountStatementAccess::cannotPost($actor)
            && ($actor->isAdministrator() || $actor->hasAnyRole(['Manager', 'manager', 'finance', 'Accountant'])
                || $actor->can('finance.approve'));
    }

    /** Older imports sometimes persisted a Jalali year in a SQL DATE column. */
    public static function date(?CarbonInterface $value): ?string
    {
        if (!$value) return null;
        return $value->year < 1700 ? JalaliDate::toGregorianDate($value->format('Y/m/d')) : $value->toDateString();
    }

    public static function state(Cheque $cheque): string
    {
        if (in_array($cheque->status, ['returned', 'bounced'], true)) return 'bounced';
        if ($cheque->status === 'cleared') return 'cleared';
        if ($cheque->collection_revision > 0 || in_array($cheque->collection_state, ['cleared', 'deposited', 'bounced', 'cash_settled', 'replaced'], true)) {
            return $cheque->collection_state ?? 'unknown';
        }
        // Only a confirmed deposit is evidence of custody. Calendar settlement
        // is not a bank confirmation, and does not settle a customer's invoice.
        return match ($cheque->depositEntry?->status) {
            'active' => 'deposited',
            'settled', 'bounced', 'cancelled' => 'unknown',
            default => $cheque->collection_state === 'in_hand' ? 'in_hand' : 'unknown',
        };
    }

    public static function awaitingResolution(?Cheque $cheque): bool
    {
        return $cheque && $cheque->id > ChequeTrackingStart::lastChequeId() && self::state($cheque) === 'bounced';
    }

    public static function protectsReceipt(?Cheque $cheque): bool
    {
        return $cheque && (in_array(self::state($cheque), ['cleared', 'deposited', 'bounced', 'cash_settled', 'replaced'], true)
            || (ChequeReceiptParts::supported() && DB::table('cheque_resolution_parts')->where('cheque_id', $cheque->id)->exists())
            || (Schema::hasTable('cheque_resolutions') && DB::table('cheque_resolutions')
                ->where('cheque_id', $cheque->id)->orWhere('replacement_id', $cheque->id)->exists())
            // A cancelled deposit still references the original cheque.
            || $cheque->depositEntry !== null);
    }

    public static function version(Cheque $cheque, int $invoiceId, int $share): string
    {
        return hash('sha256', json_encode([
            $invoiceId, $share, ReceivedChequeCollection::version($cheque),
        ], JSON_THROW_ON_ERROR));
    }

    public static function matchesReceipt(InvoicePayment $payment, Cheque $cheque): bool
    {
        return ChequeReceiptParts::matches($payment, $cheque);
    }

    public static function consistent(InvoicePayment $payment, ?Cheque $cheque, Invoice $invoice): bool
    {
        return $cheque && self::matchesReceipt($payment, $cheque)
            && (int) $payment->customer_id === (int) $invoice->customer_id;
    }

    /** Only confirmed collections reduce this exposure. Receiving the cheque
     * has already credited the account, so this projection never posts money. */
    public function summary(Invoice $invoice): ?array
    {
        if ($invoice->isCancelled() || $invoice->cancelled_at) return null;
        $payments = $invoice->appliedPayments();
        if ($payments->isEmpty()) return null;
        $byReceipt = Cheque::with(['depositEntry', 'payment.customer', 'payment.invoice'])->currentInstrument()
            ->when(InvoicePayment::supportsAllocations(), fn ($q) => $q->with('payment.allocatedInvoices'))
            ->whereIn('invoice_payment_id', $payments->modelKeys())
            ->get()->groupBy('invoice_payment_id');
        $receipts = $payments->filter(fn ($payment) => $payment->method === 'cheque' || $byReceipt->has($payment->id));
        if ($receipts->isEmpty()) return null;
        $totals = [];
        $rows = [];
        $unconfirmed = 0;
        $today = now('Asia/Tehran')->toDateString();
        $partsByReceipt = ChequeReceiptParts::active($payments->modelKeys());
        foreach ($receipts as $payment) {
            $matches = $byReceipt->get($payment->id, collect())->keyBy('id');
            $layout = $partsByReceipt->get($payment->id, collect());
            $invoiceShare = $payment->invoiceShare();
            $consistent = (int) $payment->customer_id === (int) $invoice->customer_id
                && $invoiceShare > 0 && $invoiceShare <= $payment->amount
                && ChequeReceiptParts::valid($payment, $matches, $layout);
            $historical = ChequeTrackingStart::historical($matches->max('id'), $payment->id);
            if ($layout->isNotEmpty() && $consistent) {
                $shares = $matches->first()->payment->shares();
                $consistent = ($shares[$invoice->id] ?? null) === $invoiceShare
                    && min($shares) > 0 && array_sum($shares) <= (int) $payment->amount;
            }
            $split = $consistent && $layout->isNotEmpty();
            foreach ($split ? $layout : [null] as $part) {
                $share = $split ? (ChequeReceiptParts::intervalShares($shares, $part->offset_rial, $part->amount)[$invoice->id] ?? 0)
                    : $invoiceShare;
                if ($split && !$share) continue;
                $cash = $split && !$part->cheque_id;
                $cheque = $split ? $matches->get($part->cheque_id) : ($matches->count() === 1 ? $matches->first() : null);
                $state = !$consistent ? 'conflict' : ($cash ? 'cash_settled' : self::state($cheque));
                if ($historical && $state === 'unknown') $state = 'legacy_unknown';
                $due = self::date($cheque?->due_date);
                $totals[$state] ??= ['count' => 0, 'amount' => 0];
                $totals[$state]['count']++;
                $totals[$state]['amount'] += $share;
                if (!in_array($state, ['cleared', 'cash_settled'], true)) $unconfirmed += $share;
                $rows[] = [
                    'payment' => $payment, 'cheque' => $cheque, 'state' => $state, 'share' => $share,
                    'due' => $due, 'past' => !$historical && $due && $due < $today && in_array($state, ['in_hand', 'deposited'], true),
                    'editable' => !$historical && $consistent && $state !== 'cash_settled' && !in_array($cheque->status, ['cleared', 'bounced', 'returned'], true),
                    'version' => !$historical && $consistent && $cheque ? self::version($cheque, $invoice->id, $share) : null,
                    'historical' => $historical, 'split_cash' => $cash, 'part_amount' => (int) ($part->amount ?? $payment->amount),
                    'cash_reference' => $cash ? $part->cash_reference : null, 'cash_date' => $cash ? $part->effective_date : null,
                ];
            }
        }
        $approved = $invoice->net_receivable;
        $covered = $payments->sum(fn ($p) => $p->invoiceShare()) + $invoice->site_account_allocation;
        $rows = collect($rows)->sortBy(fn ($row) => (in_array($row['state'], ['cleared', 'cash_settled'], true) ? '1' : '0').($row['due'] ?? '9999-12-31'));
        return [
            'rows' => $rows, 'totals' => $totals, 'unconfirmed' => $unconfirmed,
            'outstanding' => $approved === null || isset($totals['conflict']) ? null : max(0, $approved - ($covered - $unconfirmed)),
            'uncovered' => $approved === null ? null : max(0, $approved - $covered),
        ];
    }
}
