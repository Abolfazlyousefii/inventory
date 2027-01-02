<?php

namespace App\Services\OperationsOverview;

use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Support\CollectionQueue;
use App\Support\JalaliDate;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;

final class ShippingOverview
{
    private const EVENT_DATE = 'CASE WHEN invoices.status = ? THEN invoices.shipped_at
        ELSE COALESCE(invoices.status_changed_at, invoices.created_at) END';

    public function statuses(): array
    {
        return [
            Invoice::STATUS_PENDING_COLLECTION => 'در صف جمع‌آوری',
            Invoice::STATUS_WAREHOUSE_RECEIVED => 'دریافت در انبار',
            Invoice::STATUS_COLLECTING => 'در حال جمع‌آوری',
            Invoice::STATUS_PENDING_FINANCE_REAPPROVAL => 'بررسی مجدد مالی',
            Invoice::STATUS_READY_TO_SHIP => 'آمادهٔ ارسال',
            Invoice::STATUS_SHIPPED => 'ارسال‌شده',
            'undated' => 'ارسال‌شده بدون تاریخ ثبت',
        ];
    }

    private function visible(): Builder
    {
        // Include historical shipments with no timestamp, but never double-count a
        // cancelled document or treat a contradictory open status as a shipment.
        return Invoice::query()->whereNull('cancelled_at')->where(fn (Builder $q) => $q
            ->where('status', Invoice::STATUS_SHIPPED)
            ->orWhere(fn (Builder $open) => $open->whereNull('shipped_at')->whereIn('status', [
                ...CollectionQueue::activeStatuses(), Invoice::STATUS_PENDING_FINANCE_REAPPROVAL,
                Invoice::STATUS_READY_TO_SHIP,
            ])));
    }

    public function listing(array $filters): array
    {
        $query = CollectionQueue::searchInvoices($this->visible(), $filters['q'] ?? '', true);
        $status = $filters['status'] ?? '';
        if ($status === 'undated') {
            $query->where('status', Invoice::STATUS_SHIPPED)->whereNull('shipped_at');
        } elseif ($status === Invoice::STATUS_SHIPPED) {
            $query->where('status', Invoice::STATUS_SHIPPED)->whereNotNull('shipped_at');
        } elseif ($status !== '') {
            $query->where('status', $status);
        }
        if (!empty($filters['from'])) {
            $query->whereRaw(self::EVENT_DATE.' >= ?', [Invoice::STATUS_SHIPPED, $filters['from'].' 00:00:00']);
        }
        if (!empty($filters['to'])) {
            $query->whereRaw(self::EVENT_DATE.' < ?', [Invoice::STATUS_SHIPPED, CarbonImmutable::parse($filters['to'])->addDay()->startOfDay()]);
        }

        // A receipt snapshots the actual freight. A posted debit is only the customer portion.
        $summary = (clone $query)->leftJoin('dispatch_receipts as receipt', 'receipt.invoice_id', '=', 'invoices.id')
            ->selectRaw('COUNT(*) AS records, COUNT(invoices.shipped_at) AS sent,
                SUM(CASE WHEN invoices.shipped_at IS NOT NULL THEN COALESCE(receipt.freight, invoices.shipping_cost) ELSE 0 END) AS freight')
            ->toBase()->first();

        $rows = $query->with(['dispatchReceipt:invoice_id,method_name,freight,tracking_code', 'dispatchShippingMethod:id,name'])
            ->orderByRaw(self::EVENT_DATE.' DESC', [Invoice::STATUS_SHIPPED])->orderByDesc('id')
            ->paginate(15, [
                'id', 'uuid', 'status', 'customer_name', 'shipping_method_id', 'shipping_cost',
                'shipped_at', 'status_changed_at', 'created_at',
            ], 'page', $filters['page'] ?? 1, (int) $summary->records)
            ->through(function (Invoice $invoice) {
                $receipt = $invoice->dispatchReceipt;
                $date = $invoice->status === Invoice::STATUS_SHIPPED
                    ? $invoice->shipped_at : ($invoice->status_changed_at ?? $invoice->created_at);

                return ['id' => $invoice->id, 'cells' => [
                    ['text' => (string) $invoice->uuid, 'sub' => JalaliDate::date($date)],
                    $invoice->customer_name ?: '—',
                    $this->status($invoice),
                    ['text' => $receipt?->method_name ?? $invoice->dispatchShippingMethod?->name ?? '—',
                        'sub' => $receipt?->tracking_code],
                    $invoice->status === Invoice::STATUS_SHIPPED ? ($receipt?->freight ?? $invoice->shipping_cost ?? '—') : '—',
                ]];
            });

        return [
            'stats' => [
                ['label' => 'کل فاکتورها', 'value' => (int) $summary->records, 'unit' => 'فاکتور'],
                ['label' => 'ارسال‌های تاریخ‌دار', 'value' => (int) $summary->sent, 'unit' => 'فاکتور'],
                ['label' => 'کرایهٔ ارسال‌های تاریخ‌دار', 'value' => (int) $summary->freight, 'unit' => 'ریال'],
            ],
            'columns' => ['فاکتور و تاریخ وضعیت', 'مشتری', 'وضعیت', 'روش و کد رهگیری', 'کرایه (ریال)'],
            'rows' => $rows,
        ];
    }

    public function detail(array $filters, int $id): array
    {
        $invoice = $this->visible()
            ->with(['dispatchReceipt', 'dispatchShippingMethod:id,name', 'shippedBy:id,name'])
            ->findOrFail($id, [
                'id', 'uuid', 'status', 'customer_name', 'customer_address', 'document_date', 'created_at',
                'warehouse_received_at', 'collection_started_at', 'collected_at', 'shipped_at', 'shipped_by',
                'shipping_method_id', 'shipping_cost',
            ]);
        $receipt = $invoice->dispatchReceipt;
        $facts = [
            ['label' => 'وضعیت', 'value' => $this->status($invoice)],
            ['label' => 'صدور فاکتور', 'value' => JalaliDate::dateTime($invoice->display_document_date)],
        ];
        foreach (['دریافت در انبار' => $invoice->warehouse_received_at, 'شروع جمع‌آوری' => $invoice->collection_started_at,
            'پایان جمع‌آوری' => $invoice->collected_at, 'ارسال' => $invoice->shipped_at] as $label => $date) {
            if ($date) {
                $facts[] = ['label' => $label, 'value' => JalaliDate::dateTime($date)];
            }
        }
        if ($invoice->status === Invoice::STATUS_SHIPPED) {
            $method = $receipt?->method_name ?? $invoice->dispatchShippingMethod?->name ?? '—';
            $type = match ($receipt?->method_type) {
                'collect' => 'پس‌کرایه', 'prepaid' => 'پیش‌کرایه', 'pickup' => 'تحویل حضوری',
                default => null,
            };
            $facts[] = ['label' => 'روش تحویل', 'value' => ['text' => $method, 'sub' => $type !== $method ? $type : null]];
            $facts[] = ['label' => 'مسئول ارسال', 'value' => $receipt?->operator_name ?? $invoice->shippedBy?->displayStaffName() ?? '—'];
            $facts[] = ['label' => 'گیرنده', 'value' => $receipt?->recipient ?: ($invoice->customer_name ?: '—')];
            if ($receipt) {
                $facts[] = ['label' => 'تعداد بسته', 'value' => $receipt->packages];
                if (filled($receipt->tracking_code)) {
                    $facts[] = ['label' => 'کد رهگیری یا بارنامه', 'value' => $receipt->tracking_code];
                }
            }
            $facts[] = ['label' => 'کرایه (ریال)', 'value' => $receipt?->freight ?? $invoice->shipping_cost ?? '—'];
            if ($receipt) {
                $facts[] = ['label' => 'کرایهٔ افزوده به فاکتور (ریال)', 'value' => $receipt->charged];
            }
        }
        if ($receipt?->method_type !== 'pickup') {
            $facts[] = ['label' => 'نشانی تحویل', 'value' => ($receipt ? $receipt->address : $invoice->customer_address) ?: '—'];
        }
        $rows = $invoice->items()->with(['product:id,name', 'variant:id,variant_name'])
            ->paginate(20, ['product_id', 'variant_id', 'source_warehouse_id', 'quantity'], 'detail_page', $filters['detail_page'] ?? 1)
            ->through(fn (InvoiceItem $item) => ['cells' => [
                ['text' => $item->product?->name ?: '—', 'sub' => $item->variant?->variant_name],
                $item->source_warehouse_id ? 'شوروم' : 'مرکزی',
                (int) $item->quantity,
            ]]);

        return [
            'title' => 'فاکتور '.$invoice->uuid,
            'subtitle' => $invoice->customer_name ?: '—',
            'facts' => $facts,
            'heading' => 'اقلام محموله',
            'columns' => ['کالا و تنوع', 'مبدأ', 'تعداد'],
            'rows' => $rows,
            'note' => $invoice->status === Invoice::STATUS_SHIPPED && ! $invoice->shipped_at
                ? 'زمان ارسال ثبت نشده است. این فاکتور در جمع کرایهٔ ارسال‌های تاریخ‌دار محاسبه نمی‌شود.' : null,
        ];
    }

    private function status(Invoice $invoice): array
    {
        if ($invoice->status === Invoice::STATUS_SHIPPED && ! $invoice->shipped_at) {
            return ['text' => $this->statuses()['undated'], 'tone' => 'warn'];
        }
        return ['text' => $this->statuses()[$invoice->status], 'tone' => match ($invoice->status) {
            Invoice::STATUS_PENDING_FINANCE_REAPPROVAL => 'warn',
            Invoice::STATUS_SHIPPED => 'good',
            Invoice::STATUS_READY_TO_SHIP => 'info',
            default => 'neutral',
        }];
    }
}
