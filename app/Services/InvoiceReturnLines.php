<?php

namespace App\Services;

use App\Models\Invoice;
use App\Models\SalesReturnDocument;
use App\Models\SalesReturnDocumentItem;
use App\Models\WarehouseTransfer;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** The invoice determines the reporting period. A later return belongs to that same sale. */
final class InvoiceReturnLines
{
    /**
     * @param  list<int>  $invoiceIds
     * @return list<array{invoice_id:int,invoice_item_id:?int,source:string,document_id:int,number:string,
     *     date:string,condition:string,quantity:int,amount:int,product:string,variant:string}>
     */
    public function forInvoices(array $invoiceIds): array
    {
        $ids = array_unique(array_filter(array_map('intval', $invoiceIds), fn ($id) => $id > 0));
        if (! $ids) {
            return [];
        }

        $legacy = Schema::hasTable('warehouse_transfers') && Schema::hasTable('warehouse_transfer_items');
        $modern = Schema::hasTable('sales_return_documents') && Schema::hasTable('sales_return_document_items');
        $lines = [];
        foreach (array_chunk($ids, 500) as $batch) {
            $seen = [];
            if ($legacy) {
                foreach ($this->transfers($batch)->get() as $row) {
                    $lines[] = $this->format($row, 'legacy');
                    if (trim((string) $row->ref) !== '') {
                        $seen[$this->referenceKey($row)][(int) $row->invoice_item_id] = true;
                    }
                }
            }
            if ($modern) {
                foreach ($this->documents($batch)->get() as $row) {
                    // A migrated voucher can cover only one invoice in a multi-invoice document.
                    $matches = $seen[$this->referenceKey($row)] ?? [];
                    if (! isset($matches[0]) && ! isset($matches[(int) $row->invoice_item_id])) {
                        $lines[] = $this->format($row, 'document');
                    }
                }
            }
        }

        return $lines;
    }

    private function referenceKey(object $row): string
    {
        return implode(':', [$row->invoice_id, $row->product_id, (int) $row->product_variant_id, trim((string) $row->ref)]);
    }

    private function shipped(Builder $query, array $ids): Builder
    {
        return $query->whereIntegerInRaw('i.id', $ids)
            ->where('i.status', Invoice::STATUS_SHIPPED)->whereNull('i.cancelled_at');
    }

    private function documents(array $ids): Builder
    {
        $query = DB::table('sales_return_document_items as r')
            ->join('sales_return_documents as d', 'd.id', 'r.document_id')
            ->join('invoice_items as line', 'line.id', 'r.invoice_item_id')
            ->join('invoices as i', 'i.id', 'line.invoice_id')
            ->leftJoin('products as p', 'p.id', 'r.product_id')
            ->leftJoin('product_variants as v', 'v.id', 'r.product_variant_id')
            ->where('d.source_type', SalesReturnDocument::SOURCE_INTERNAL_INVOICE)
            ->where('d.status', SalesReturnDocument::STATUS_APPLIED)->whereNull('d.cancelled_at')
            ->where(fn ($q) => $q->whereNull('d.return_flow')
                ->orWhere('d.return_flow', '<>', SalesReturnDocument::FLOW_FINANCIAL_ONLY))
            ->whereColumn('d.customer_id', 'i.customer_id')
            ->where(fn ($q) => $q->whereColumn('d.invoice_id', 'i.id')
                ->orWhere(fn ($multi) => $multi->whereNull('d.invoice_id')
                    ->whereIn('d.return_flow', [SalesReturnDocument::FLOW_RETURN_ONLY, SalesReturnDocument::FLOW_CONTROLLED])))
            ->where('r.item_source', SalesReturnDocumentItem::SOURCE_INVOICE_ITEM)
            ->where('r.return_quantity', '>', 0)
            ->whereColumn('line.product_id', 'r.product_id')
            ->whereRaw('COALESCE(line.variant_id, 0) = COALESCE(r.product_variant_id, 0)')
            ->select('i.id as invoice_id', 'r.invoice_item_id', 'r.product_id', 'r.product_variant_id',
                'd.id as document_id', 'd.document_number as number', 'd.reference_number as ref',
                'r.item_condition as kind', 'r.return_quantity as quantity', 'r.refund_amount as amount')
            ->selectRaw('COALESCE(d.applied_at, d.created_at) as posted_at')
            ->selectRaw("COALESCE(NULLIF(r.product_name_snapshot, ''), p.name) as product")
            ->selectRaw("COALESCE(NULLIF(r.variant_name_snapshot, ''), v.variant_name) as variant");

        return $this->shipped($query, $ids);
    }

    private function transfers(array $ids): Builder
    {
        $query = DB::table('warehouse_transfer_items as r')
            ->join('warehouse_transfers as d', 'd.id', 'r.warehouse_transfer_id')
            ->leftJoin('invoice_items as line', 'line.id', 'r.invoice_item_id')
            ->join('invoices as i', 'i.id', DB::raw('COALESCE(line.invoice_id, d.related_invoice_id)'))
            ->leftJoin('warehouses as wh', 'wh.id', DB::raw('COALESCE(r.destination_warehouse_id, d.to_warehouse_id)'))
            ->leftJoin('products as p', 'p.id', 'r.product_id')
            ->leftJoin('product_variants as v', 'v.id', 'r.product_variant_id')
            ->where('d.voucher_type', WarehouseTransfer::TYPE_CUSTOMER_RETURN)
            ->where(fn ($q) => $q->whereNull('d.return_type')->orWhere('d.return_type', WarehouseTransfer::RETURN_SOURCE_INTERNAL_INVOICE))
            ->where(fn ($q) => $q->whereNull('d.customer_id')->orWhereColumn('d.customer_id', 'i.customer_id'))
            ->where(fn ($q) => $q->whereNull('d.related_invoice_id')->orWhereColumn('d.related_invoice_id', 'i.id'))
            ->where('r.quantity', '>', 0)
            ->where(function ($q) {
                $q->where(fn ($linked) => $linked->whereColumn('line.product_id', 'r.product_id')
                    ->whereRaw('COALESCE(line.variant_id, 0) = COALESCE(r.product_variant_id, 0)'))
                    // An old voucher can identify only an invoice and SKU. Never join to all
                    // matching sale rows, or a repeated SKU will multiply the refund.
                    ->orWhere(fn ($old) => $old->whereNull('r.invoice_item_id')
                        ->whereExists(fn ($sku) => $sku->selectRaw('1')->from('invoice_items as sold')
                            ->whereColumn('sold.invoice_id', 'i.id')->whereColumn('sold.product_id', 'r.product_id')
                            ->whereRaw('COALESCE(sold.variant_id, 0) = COALESCE(r.product_variant_id, 0)')));
            })
            ->select('i.id as invoice_id', 'r.invoice_item_id', 'r.product_id', 'r.product_variant_id',
                'd.id as document_id', 'd.reference as number', 'd.reference as ref', 'r.quantity')
            ->selectRaw('COALESCE(d.transferred_at, d.created_at) as posted_at')
            ->selectRaw('COALESCE(r.line_total, r.quantity * r.unit_price) as amount')
            ->addSelect('p.name as product')
            ->selectRaw("COALESCE(NULLIF(r.variant_name, ''), v.variant_name) as variant")
            ->selectRaw("COALESCE(NULLIF(r.return_kind, ''), CASE
                WHEN wh.type = 'return' OR (wh.type IS NULL AND wh.name LIKE '%مرجوع%') THEN 'damaged'
                WHEN wh.id IS NOT NULL THEN 'healthy' END) as kind");

        return $this->shipped($query, $ids);
    }

    private function format(object $row, string $source): array
    {
        return [
            'invoice_id' => (int) $row->invoice_id,
            'invoice_item_id' => $row->invoice_item_id === null ? null : (int) $row->invoice_item_id,
            'source' => $source,
            'document_id' => (int) $row->document_id,
            'number' => (string) ($row->number ?: $row->document_id),
            'date' => (string) $row->posted_at,
            'condition' => in_array($row->kind, ['healthy', 'damaged'], true) ? $row->kind : 'unknown',
            'quantity' => (int) $row->quantity,
            'amount' => (int) $row->amount,
            'product' => (string) ($row->product ?: 'کالا #'.$row->product_id),
            'variant' => (string) ($row->variant ?: ($row->product_variant_id ? 'تنوع #'.$row->product_variant_id : '')),
        ];
    }
}
