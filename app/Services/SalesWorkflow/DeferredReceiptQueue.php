<?php

namespace App\Services\SalesWorkflow;

use App\Models\{CustomerLedger, Invoice, InvoicePayment};
use App\Support\SalesWorkflow;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Schema;

/** Reuse the invoice balance for both the finance desk and the current invoice-list page. */
final class DeferredReceiptQueue
{
    /** @return Collection<int, array{invoice:Invoice, details:array}> keyed by invoice ID */
    public static function pending(?array $invoiceIds = null): Collection
    {
        if ($invoiceIds === [] || (! SalesWorkflow::enabled() && $invoiceIds === null)
            || ! Schema::hasColumns('preinvoice_orders', ['sales_stage', 'sales_terms'])) {
            return collect();
        }

        $underReview = [Invoice::STATUS_PENDING_FINANCE_REAPPROVAL, Invoice::STATUS_RETURNED_TO_SALES_AFTER_COLLECTION];
        $ids = Invoice::query()->active()->whereNull('cancelled_at')
            ->when($invoiceIds !== null, fn ($q) => $q->whereIntegerInRaw('invoices.id', $invoiceIds))
            ->whereHas('preinvoiceOrder', fn ($q) => $q->where('sales_stage', 'completed')
                ->where('sales_terms->deferred_receipts->version', 1))
            // While a revision awaits approval the posted debit, not the proposed total, applies.
            ->where(fn ($q) => $q->whereIn('status', $underReview)
                ->orWhereRaw('invoices.total > '.Invoice::allocatedPaymentSql()))
            ->pluck('invoices.id')->all();
        if (! $ids) {
            return collect();
        }

        $invoices = Invoice::query()->whereIntegerInRaw('invoices.id', $ids)->withAppliedReturns($ids)->withCustomerCredit()
            ->with([
                'preinvoiceOrder:id,created_by,seller_id,sales_stage,sales_terms',
                'payments:id,invoice_id,amount',
                ...(InvoicePayment::supportsAllocations() ? ['sharedPayments:invoice_payments.id,amount'] : []),
            ])->orderBy('invoices.id')->get();

        $review = $invoices->whereIn('status', $underReview);
        if ($review->isNotEmpty()) {
            $debits = CustomerLedger::query()->where('reference_type', Invoice::class)->where('type', 'debit')
                ->whereIntegerInRaw('reference_id', $review->modelKeys())
                ->get(['reference_id', 'customer_id', 'amount'])->groupBy('reference_id');
            foreach ($review as $invoice) {
                $invoice->setRelation('approvedDebitRows', $debits->get($invoice->id, collect())
                    ->where('customer_id', $invoice->customer_id));
            }
        }

        $rows = collect();
        foreach ($invoices as $invoice) {
            if ($details = DeferredReceipts::details($invoice)) {
                $rows->put($invoice->id, compact('invoice', 'details'));
            }
        }

        return $rows->sortBy('details.follow_up_date');
    }
}
