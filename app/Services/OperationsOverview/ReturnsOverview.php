<?php

namespace App\Services\OperationsOverview;

use App\Models\SalesReturnDocument as Document;
use App\Models\SalesReturnDocumentItem as Item;
use App\Models\WarehouseTransfer as Transfer;
use App\Support\JalaliDate;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as Query;
use Illuminate\Support\Facades\DB;

final class ReturnsOverview
{
    public function statuses(): array
    {
        return Document::statusLabels();
    }

    public function listing(array $filters): array
    {
        $query = $this->records($filters);
        $summary = (clone $query)->select([])->selectRaw(
            'COUNT(*) AS documents,
             COUNT(CASE WHEN r.status = ? THEN 1 END) AS pending,
             SUM(CASE WHEN r.status = ? THEN r.amount ELSE 0 END) AS finalized',
            [Document::STATUS_PENDING_WAREHOUSE, Document::STATUS_APPLIED]
        )->first();
        // A short voucher number often also appears in customer mobile numbers.
        if ($filters['q'] !== '') {
            $query->orderByRaw('CASE WHEN r.number = ? THEN 0 WHEN inv.uuid = ? OR r.external_invoice_number = ? THEN 1 ELSE 2 END',
                array_fill(0, 3, $filters['q']));
        }
        $rows = $query->orderByDesc('r.registered_at')->orderByDesc('r.id')->orderBy('r.legacy')
            ->paginate(15, ['*'], 'page', $filters['page'], (int) $summary->documents)
            ->through(function ($row) {
                $customer = $row->name ?: trim($row->first_name.' '.$row->last_name);
                $invoice = $row->invoice_number ?: $row->external_invoice_number;

                return [
                    // Both source tables have their own ID sequence. The low bit identifies the source.
                    'id' => 2 * (int) $row->id + (int) $row->legacy,
                    'cells' => [
                        ['text' => ($row->legacy ? 'حواله ' : '').($row->number ?: (string) $row->id),
                            'sub' => JalaliDate::date($row->registered_at)],
                        ['text' => $customer ?: $row->company_name ?: $row->beneficiary_name ?: '—',
                            'sub' => $invoice ? 'فاکتور '.$invoice : null],
                        (int) $row->quantity,
                        (int) $row->amount,
                        $this->status($row->status),
                    ],
                ];
            });

        return [
            'stats' => [
                ['label' => 'اسناد برگشت', 'value' => (int) $summary->documents, 'unit' => 'سند'],
                ['label' => 'در انتظار انبار', 'value' => (int) $summary->pending, 'unit' => 'سند'],
                ['label' => 'مبلغ برگشت‌های نهایی', 'value' => (int) $summary->finalized, 'unit' => 'ریال'],
            ],
            'columns' => ['سند و تاریخ', 'مشتری', 'تعداد', 'مبلغ برگشت (ریال)', 'وضعیت'],
            'rows' => $rows,
        ];
    }

    private function documents(): Builder
    {
        // A consolidated header is not another refund. Use the original voucher for
        // imported duplicates, as in SalesReturnReportService's official reports.
        return Document::query()
            ->where('source_type', '!=', Document::SOURCE_CONSOLIDATED_HISTORY)
            ->where('status', '!=', Document::STATUS_CONSOLIDATED)
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('warehouse_transfers as duplicate')
                ->where('duplicate.voucher_type', Transfer::TYPE_CUSTOMER_RETURN)
                ->whereColumn('duplicate.reference', 'sales_return_documents.reference_number'));
    }

    private function transfers(): Builder
    {
        return Transfer::query()->where('voucher_type', Transfer::TYPE_CUSTOMER_RETURN);
    }

    private function records(array $filters): Query
    {
        $documents = $this->documents()->selectRaw(
            'id, 0 AS legacy, document_number AS number, reference_number, customer_id,
             NULL AS beneficiary_name, invoice_id, external_invoice_number,
             COALESCE(created_at, applied_at) AS registered_at, status,
             total_quantity AS quantity, total_refund_amount AS amount'
        );
        $vouchers = $this->transfers()->selectRaw(
            "id, 1 AS legacy, COALESCE(NULLIF(reference, ''), CAST(id AS CHAR)) AS number, reference AS reference_number, customer_id,
             beneficiary_name, related_invoice_id AS invoice_id, external_invoice_number,
             COALESCE(created_at, transferred_at) AS registered_at, ? AS status,
             (SELECT SUM(quantity) FROM warehouse_transfer_items WHERE warehouse_transfer_id = warehouse_transfers.id) AS quantity,
             COALESCE(NULLIF(total_amount, 0), (SELECT SUM(line_total) FROM warehouse_transfer_items WHERE warehouse_transfer_id = warehouse_transfers.id), 0) AS amount",
            [Document::STATUS_APPLIED]
        );

        $query = DB::query()->fromSub($documents->toBase()->unionAll($vouchers->toBase()), 'r')
            ->leftJoin('customers as c', fn ($join) => $join->on('c.id', '=', 'r.customer_id')->whereNull('c.deleted_at'))
            ->leftJoin('invoices as inv', 'inv.id', '=', 'r.invoice_id')
            ->select('r.*', 'c.name', 'c.first_name', 'c.last_name', 'c.company_name', 'inv.uuid as invoice_number')
            ->when($filters['status'], fn ($q, $status) => $q->where('r.status', $status))
            ->when($filters['from'], fn ($q, $date) => $q->where('r.registered_at', '>=', $date))
            ->when($filters['to'], fn ($q, $date) => $q->where('r.registered_at', '<', CarbonImmutable::parse($date)->addDay()->toDateString()));

        foreach (preg_split('/\s+/u', $filters['q'], 6, PREG_SPLIT_NO_EMPTY) as $term) {
            $like = '%'.strtr($term, ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
            $query->where(function ($q) use ($like) {
                foreach (['r.number', 'r.reference_number', 'inv.uuid', 'r.external_invoice_number', 'r.beneficiary_name',
                    'c.name', 'c.first_name', 'c.last_name', 'c.company_name', 'c.mobile'] as $field) {
                    $q->orWhereRaw("$field LIKE ? ESCAPE '!'", [$like]);
                }
                $q->orWhereExists($this->matchingLines($like, false))
                    ->orWhereExists($this->matchingLines($like, true));
            });
        }

        return $query;
    }

    private function matchingLines(string $like, bool $legacy): Query
    {
        $table = $legacy ? 'warehouse_transfer_items' : 'sales_return_document_items';
        $fields = $legacy ? ['line.variant_name', 'line.variant_code']
            : ['line.product_name_snapshot', 'line.variant_name_snapshot', 'line.sku_snapshot'];

        return DB::table($table.' as line')->selectRaw('1')
            ->where('r.legacy', (int) $legacy)
            ->whereColumn($legacy ? 'line.warehouse_transfer_id' : 'line.document_id', 'r.id')
            ->leftJoin('products as product', 'product.id', '=', 'line.product_id')
            ->leftJoin('invoice_items as ii', 'ii.id', '=', 'line.invoice_item_id')
            ->leftJoin('invoices as source_invoice', 'source_invoice.id', '=', 'ii.invoice_id')
            ->where(function ($q) use ($fields, $like) {
                foreach (['product.name', 'source_invoice.uuid', ...$fields] as $field) {
                    $q->orWhereRaw("$field LIKE ? ESCAPE '!'", [$like]);
                }
            });
    }

    public function detail(array $filters, int $id): array
    {
        $legacy = (bool) ($id % 2);
        $record = $legacy
            ? $this->transfers()->with(['customer', 'relatedInvoice:id,uuid', 'toWarehouse:id,name,type'])
                ->withSum('items', 'quantity')->withSum('items', 'line_total')->findOrFail(intdiv($id, 2))
            : $this->documents()->with(['customer', 'invoice:id,uuid', 'defaultDestinationWarehouse:id,name,type'])
                ->findOrFail(intdiv($id, 2));
        $number = $legacy ? ($record->reference ?: (string) $record->id) : $record->document_number;
        $name = $record->customer?->display_name ?: $record->customer?->company_name;
        $invoice = ($legacy ? $record->relatedInvoice : $record->invoice)?->uuid ?: $record->external_invoice_number;
        $multiple = ! $legacy && $record->hasMultipleSourceInvoices();
        $reasonLabels = $legacy ? Transfer::returnReasonOptions() : Document::returnReasonLabels();
        $quantity = $legacy ? $record->items_sum_quantity : $record->total_quantity;
        $amount = $legacy ? ($record->total_amount ?: $record->items_sum_line_total) : $record->total_refund_amount;
        $warehouse = $legacy ? $record->toWarehouse : $record->defaultDestinationWarehouse;
        $status = $legacy ? Document::STATUS_APPLIED : $record->status;
        $registered = $record->created_at ?? ($legacy ? $record->transferred_at : $record->applied_at);
        $with = ['product:id,name', 'variant:id,variant_name', 'destinationWarehouse:id,name,type'];
        if ($multiple) {
            $with[] = 'invoiceItem.invoice:id,uuid';
        }
        $items = $record->items()->with($with)->orderBy('id')
            ->paginate(20, ['*'], 'detail_page', $filters['detail_page'])
            ->through(function ($item) use ($legacy, $warehouse, $multiple, $record) {
                $product = $legacy ? $item->product?->name : ($item->product_name_snapshot ?: $item->product?->name);
                $variant = ($legacy ? $item->variant_name : $item->variant_name_snapshot) ?: $item->variant?->variant_name;
                $destination = $item->destinationWarehouse ?? $warehouse;
                $condition = $legacy ? ($item->return_kind ?: ($destination?->type === 'return' ? 'damaged' : 'healthy'))
                    : $item->item_condition;
                $source = $multiple ? $item->invoiceItem?->invoice?->uuid : null;

                return ['cells' => [
                    ['text' => $product ?: '—', 'sub' => implode(' · ', array_filter([$variant, $source ? 'فاکتور '.$source : null]))],
                    ['text' => Item::conditionLabels()[$condition] ?? '—',
                        'sub' => ! $legacy && $record->isFinancialOnly() ? 'صرفاً مالی' : $destination?->name],
                    (int) ($legacy ? $item->quantity : $item->return_quantity),
                    (int) ($legacy ? $item->unit_price : $item->refund_unit_price),
                    (int) ($legacy ? $item->line_total : $item->refund_amount),
                ]];
            });

        return [
            'title' => ($legacy ? 'حواله برگشت ' : 'برگشت از فروش ').$number,
            'subtitle' => $name ?: ($legacy ? $record->beneficiary_name : null) ?: '—',
            'facts' => [
                ['label' => 'وضعیت', 'value' => $this->status($status)],
                ['label' => 'زمان ثبت', 'value' => JalaliDate::dateTime($registered)],
                ['label' => 'فاکتور مبدأ', 'value' => $invoice ?: ($multiple ? 'در ریز اقلام' : '—')],
                ['label' => 'علت برگشت', 'value' => $reasonLabels[$record->return_reason] ?? ($record->return_reason ?: '—')],
                ['label' => 'تعداد کل', 'value' => (int) $quantity],
                ['label' => 'مبلغ برگشت (ریال)', 'value' => (int) $amount],
            ],
            'heading' => 'اقلام برگشتی',
            'columns' => ['کالا و تنوع', 'وضعیت و مقصد', 'تعداد', 'فی (ریال)', 'جمع (ریال)'],
            'rows' => $items,
        ];
    }

    private function status(string $status): array
    {
        return [
            'text' => $this->statuses()[$status] ?? 'نامشخص',
            'tone' => match ($status) {
                Document::STATUS_APPLIED => 'good',
                Document::STATUS_PENDING_WAREHOUSE => 'warn',
                Document::STATUS_CANCELLED => 'bad',
                default => 'neutral',
            },
        ];
    }
}
