<?php

namespace App\Services;

use App\Models\Invoice;
use App\Models\PreinvoiceOrder;
use App\Models\SalesReturnDocument;
use App\Models\SalesReturnDocumentItem;
use App\Models\WarehouseTransfer;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Read-only, batched evidence for the product report. Reuse across invoice chunks. */
class ProductReportMetrics
{
    private array $columns = [];

    private function has(string $table, string ...$columns): bool
    {
        $this->columns[$table] ??= Schema::getColumnListing($table);

        return ! array_diff($columns, $this->columns[$table]);
    }

    /**
     * Physical returns attributable to the selected shipped lines, regardless of
     * the return date. Missing return tables mean unknown, not zero returns.
     *
     * @return array<int,int>|null invoice_item_id => quantity
     */
    public function linkedReturns(array $itemIds): ?array
    {
        if (! $itemIds) {
            return [];
        }
        if (! $this->has('invoice_items', 'id', 'invoice_id', 'product_id', 'variant_id')
            || ! $this->has('invoices', 'id', 'customer_id', 'status', 'cancelled_at')) {
            return null;
        }

        $modern = $this->has('sales_return_documents', 'id', 'invoice_id', 'customer_id', 'source_type', 'status', 'cancelled_at', 'reference_number')
            && $this->has('sales_return_document_items', 'document_id', 'invoice_item_id', 'product_id', 'product_variant_id', 'item_source', 'return_quantity');
        $legacy = $this->has('warehouse_transfers', 'id', 'voucher_type', 'reference', 'return_type', 'related_invoice_id', 'customer_id')
            && $this->has('warehouse_transfer_items', 'warehouse_transfer_id', 'invoice_item_id', 'product_id', 'product_variant_id', 'quantity');
        if (! $modern && ! $legacy) {
            return null;
        }

        $queries = [];
        if ($modern) {
            $hasFlow = $this->has('sales_return_documents', 'return_flow');
            $queries[] = $this->linkedLines('sales_return_document_items', $itemIds)
                ->join('sales_return_documents as d', 'd.id', '=', 'r.document_id')
                ->where('d.source_type', SalesReturnDocument::SOURCE_INTERNAL_INVOICE)
                ->where('d.status', SalesReturnDocument::STATUS_APPLIED)
                ->whereNull('d.cancelled_at')
                ->where('r.item_source', SalesReturnDocumentItem::SOURCE_INVOICE_ITEM)
                ->where('r.return_quantity', '>', 0)
                ->whereColumn('d.customer_id', 'i.customer_id')
                ->when($hasFlow, fn ($q) => $q->where(fn ($f) => $f->whereNull('d.return_flow')
                    ->orWhere('d.return_flow', '<>', SalesReturnDocument::FLOW_FINANCIAL_ONLY)))
                ->where(function ($q) use ($hasFlow) {
                    $q->whereColumn('d.invoice_id', 'i.id');
                    // A simple return can combine several invoices for the same customer.
                    if ($hasFlow) {
                        $q->orWhere(fn ($multi) => $multi->whereNull('d.invoice_id')
                            ->whereIn('d.return_flow', [SalesReturnDocument::FLOW_RETURN_ONLY, SalesReturnDocument::FLOW_CONTROLLED]));
                    }
                })
                ->selectRaw('r.invoice_item_id, d.reference_number as ref, 0 as legacy, SUM(r.return_quantity) as qty')
                ->groupBy('r.invoice_item_id', 'd.reference_number');
        }
        if ($legacy) {
            $queries[] = $this->linkedLines('warehouse_transfer_items', $itemIds)
                ->join('warehouse_transfers as d', 'd.id', '=', 'r.warehouse_transfer_id')
                ->where('d.voucher_type', WarehouseTransfer::TYPE_CUSTOMER_RETURN)
                ->where('r.quantity', '>', 0)
                ->where(fn ($q) => $q->whereNull('d.return_type')->orWhere('d.return_type', WarehouseTransfer::RETURN_SOURCE_INTERNAL_INVOICE))
                ->where(fn ($q) => $q->whereNull('d.related_invoice_id')->orWhereColumn('d.related_invoice_id', 'i.id'))
                ->where(fn ($q) => $q->whereNull('d.customer_id')->orWhereColumn('d.customer_id', 'i.customer_id'))
                ->selectRaw('r.invoice_item_id, d.reference as ref, 1 as legacy, SUM(r.quantity) as qty')
                ->groupBy('r.invoice_item_id', 'd.reference');
        }

        $query = $queries[0];
        if (isset($queries[1])) {
            $query->unionAll($queries[1]);
        }
        $totals = $seen = [];
        // Prefer the transfer for migrated duplicates, but only when the exact
        // same invoice line is linked. A blank reference is never proof of a match.
        foreach ($query->get()->sortByDesc('legacy') as $row) {
            $id = (int) $row->invoice_item_id;
            $ref = trim((string) $row->ref);
            if ($ref !== '' && ! $row->legacy && isset($seen[$id][$ref])) {
                continue;
            }
            if ($row->legacy && $ref !== '') {
                $seen[$id][$ref] = true;
            }
            $totals[$id] = ($totals[$id] ?? 0) + (int) $row->qty;
        }

        return $totals;
    }

    private function linkedLines(string $table, array $itemIds): Builder
    {
        return DB::table($table.' as r')
            ->join('invoice_items as line', 'line.id', '=', 'r.invoice_item_id')
            ->join('invoices as i', 'i.id', '=', 'line.invoice_id')
            ->whereIntegerInRaw('r.invoice_item_id', $itemIds)
            ->where('i.status', Invoice::STATUS_SHIPPED)
            ->whereNull('i.cancelled_at')
            ->whereColumn('line.product_id', 'r.product_id')
            ->whereRaw('COALESCE(line.variant_id, 0) = COALESCE(r.product_variant_id, 0)');
    }

    /**
     * Latest explicit submission before invoice creation. A preinvoice and
     * its temporary reservations can exist for days while still a draft.
     *
     * @return array<int,string> invoice ID => Gregorian YYYY-MM-DD
     */
    public function orderDates(array $invoiceIds): array
    {
        if (! $invoiceIds || ! $this->has('invoices', 'id', 'created_at')) {
            return [];
        }
        $query = DB::table('invoices as i')->whereIntegerInRaw('i.id', $invoiceIds)->select('i.id', 'i.created_at');
        if ($this->has('invoices', 'preinvoice_order_id')) {
            if ($this->has('preinvoice_order_reviews', 'preinvoice_order_id', 'action', 'created_at')) {
                $query->selectSub(DB::table('preinvoice_order_reviews')
                    ->whereColumn('preinvoice_order_id', 'i.preinvoice_order_id')
                    ->where('action', 'seller_submitted_to_finance')
                    ->whereColumn('created_at', '<=', 'i.created_at')
                    ->selectRaw('MAX(created_at)'), 'seller_submission');
            }
            if ($this->has('activity_logs', 'subject_type', 'subject_id', 'action', 'occurred_at')) {
                $query->selectSub(DB::table('activity_logs')
                    ->whereColumn('subject_id', 'i.preinvoice_order_id')
                    ->where('subject_type', (new PreinvoiceOrder)->getMorphClass())
                    ->where('action', 'preinvoice_submitted')
                    ->whereColumn('occurred_at', '<=', 'i.created_at')
                    ->selectRaw('MAX(occurred_at)'), 'logged_submission');
            }
            if ($this->has('customer_sale_approvals', 'preinvoice_order_id', 'submitted_at')) {
                $query->selectSub(DB::table('customer_sale_approvals')
                    ->whereColumn('preinvoice_order_id', 'i.preinvoice_order_id')
                    ->whereColumn('submitted_at', '<=', 'i.created_at')
                    ->selectRaw('MAX(submitted_at)'), 'approved_submission');
            }
        }

        $result = [];
        foreach ($query->get() as $row) {
            $date = max($row->seller_submission ?? null, $row->logged_submission ?? null, $row->approved_submission ?? null) ?: $row->created_at;
            if ($date && preg_match('/^(\d{4})-(\d{2})-(\d{2})/', $date, $parts) && checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1])) {
                $result[(int) $row->id] = $parts[0];
            }
        }

        return $result;
    }
}
