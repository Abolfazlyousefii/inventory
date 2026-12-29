<?php

namespace App\Services\SalesWorkflow;

use App\Models\Invoice;
use App\Support\SalesWorkflow;

/** A finance decision applies to a single sale. It never grants the customer an open account. */
final class DeferredReceipts
{
    public static function decision(Invoice $invoice): ?array
    {
        if (! $invoice->hasApprovedSalesTerms() || $invoice->isCancelled() || $invoice->cancelled_at) {
            return null;
        }

        $terms = $invoice->preinvoiceOrder->sales_terms;
        $decision = $terms['deferred_receipts'] ?? null;
        $plan = $terms['plan'] ?? null;
        if (! is_array($decision) || ($decision['version'] ?? null) !== 1
            || ($decision['invoice_id'] ?? null) !== (int) $invoice->id
            || ($decision['customer_id'] ?? null) !== (int) $invoice->customer_id
            || ! is_int($decision['approved_by'] ?? null) || $decision['approved_by'] <= 0
            || ! is_bool($decision['allow_early_dispatch'] ?? null)
            || ! is_string($decision['follow_up_date'] ?? null) || blank($decision['reason'] ?? null)
            || ! is_int($decision['total'] ?? null) || ! is_int($decision['amount'] ?? null)
            || $decision['amount'] < 1 || $decision['amount'] > $decision['total']
            || isset($plan['open_amount']) || ! SalesWorkflow::hasMatchingSchedule($plan, $decision['total'])) {
            return null;
        }

        return $decision;
    }

    /** The live sale balance includes later allocations and returns, excluding freight added at dispatch. */
    public static function details(Invoice $invoice): ?array
    {
        $decision = self::decision($invoice);
        if (! $decision) {
            return null;
        }
        $terms = $invoice->preinvoiceOrder->sales_terms;
        $remaining = $invoice->remaining_amount - $invoice->dispatchFreightAmount();
        if ($remaining <= 0) {
            return null;
        }

        return [
            'remaining' => $remaining,
            'can_ship_early' => $decision['allow_early_dispatch'] && ! isset($terms['dispatch_adjustment'])
                && (int) $invoice->total === $decision['total'] && $remaining <= $decision['amount'],
            'plan' => $terms['plan'],
        ] + $decision;
    }
}
