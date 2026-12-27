<?php

namespace App\Services;

use App\Models\Invoice;
use App\Models\SalesReturnCorrection;
use App\Models\SalesReturnDocument;
use App\Models\SalesReturnDocumentItem;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/** Read-only. A return reduces the invoice receivable, never the gross sale or the receipts. */
final class InvoiceReturnCredit
{
    /** A single row per source invoice, even if a voucher spans several invoices. */
    public static function totals(?array $invoiceIds = null): Builder
    {
        $posted = DB::query()->fromSub(self::postings(), 'entries')
            ->select('document_id', 'customer_id')
            ->selectRaw("SUM(CASE WHEN type = 'credit' THEN amount ELSE -CAST(amount AS SIGNED) END) AS credit")
            ->groupBy('document_id', 'customer_id');

        return DB::table('sales_return_documents as d')
            ->joinSub($posted, 'posted', fn ($j) => $j->on('posted.document_id', 'd.id')
                ->on('posted.customer_id', 'd.customer_id')->on('posted.credit', 'd.total_refund_amount'))
            ->join('sales_return_document_items as r', 'r.document_id', 'd.id')
            ->join('invoice_items as line', 'line.id', 'r.invoice_item_id')
            ->join('invoices as sale', 'sale.id', 'line.invoice_id')
            ->when($invoiceIds !== null, fn ($q) => $q->whereIntegerInRaw('sale.id', $invoiceIds))
            ->whereNotIn('sale.status', Invoice::cancelledStatuses())->whereNull('sale.cancelled_at')
            ->where('d.source_type', SalesReturnDocument::SOURCE_INTERNAL_INVOICE)
            ->where('d.status', SalesReturnDocument::STATUS_APPLIED)->whereNull('d.cancelled_at')
            ->whereColumn('d.customer_id', 'sale.customer_id')
            ->where(fn ($q) => $q->whereColumn('d.invoice_id', 'sale.id')
                ->orWhere(fn ($multi) => $multi->whereNull('d.invoice_id')
                    ->whereIn('d.return_flow', [SalesReturnDocument::FLOW_RETURN_ONLY, SalesReturnDocument::FLOW_CONTROLLED])))
            ->where('r.item_source', SalesReturnDocumentItem::SOURCE_INVOICE_ITEM)
            ->whereColumn('line.product_id', 'r.product_id')
            ->whereRaw('COALESCE(line.variant_id, 0) = COALESCE(r.product_variant_id, 0)')
            ->where('r.return_quantity', '>', 0)->where('r.refund_amount', '>', 0)
            ->where('d.total_refund_amount', DB::table('sales_return_document_items as ri')
                ->selectRaw('SUM(ri.refund_amount)')->whereColumn('ri.document_id', 'd.id')->where('ri.return_quantity', '>', 0))
            ->groupBy('line.invoice_id')
            ->selectRaw('line.invoice_id AS returned_invoice_id, SUM(r.refund_amount) AS return_credit');
    }

    /** Corrections and re-receipts post deltas, so match their net to the current document once. */
    private static function postings(): Builder
    {
        $rows = fn (string $type, string $key) => DB::table('customer_ledgers as l')
            ->where('l.reference_type', $type)
            ->select($key.' as document_id', 'l.customer_id', 'l.type', 'l.amount');

        return $rows(SalesReturnDocument::class, 'l.reference_id')
            ->unionAll($rows(SalesReturnCorrection::class, 'c.document_id')
                ->join('sales_return_corrections as c', 'c.id', 'l.reference_id')->where('c.status', 'applied'))
            ->unionAll($rows(WarehouseInboundService::TRANSACTION_TYPE, 'w.source_id')
                ->join('warehouse_inbound_receipts as w', 'w.id', 'l.reference_id')->where('w.source_type', 'sales_return'))
            ->unionAll($rows('sales_return_reversal', 'v.document_id')
                ->join('sales_return_document_revisions as v', 'v.id', 'l.reference_id')
                ->whereIn('v.action', ['applied_updated', 'applied_voided']));
    }
}
