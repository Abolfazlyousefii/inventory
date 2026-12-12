<?php
namespace App\Services;

use App\Models\{Invoice, InvoiceItem, SalesReturnDocument};
use Illuminate\Validation\ValidationException;
use Morilog\Jalali\Jalalian;

class CustomerPurchaseReturnService
{
    public function invoices(int $customer)
    {
        return Invoice::where('customer_id',$customer)->where('status',Invoice::STATUS_SHIPPED)
            ->where(fn($q)=>$q->where('stock_deduction_status',Invoice::STOCK_DEDUCTED)->orWhere(fn($legacy)=>$legacy->whereNull('stock_deduction_status')->where(fn($internal)=>$internal->whereNull('external_order_id')->orWhere('external_order_id','<=',0))));
    }

    public function catalogue(int $customer, array $filters): array
    {
        $query=InvoiceItem::whereIn('invoice_id',$this->invoices($customer)->select('id'));
        if(!empty($filters['category_id']))$query->whereHas('product',fn($p)=>$p->whereIn('category_id',\App\Models\Category::selfAndDescendantIds((int)$filters['category_id'])));
        $q=trim((string)($filters['q']??''));
        if ($q !== '') {
            // Legacy databases do not all have optional barcode columns.
            $productColumns = array_intersect(['name', 'code', 'sku', 'barcode', 'short_barcode'], \Illuminate\Support\Facades\Schema::getColumnListing('products'));
            $variantColumns = array_intersect(['variant_name', 'variant_code', 'barcode', 'short_barcode'], \Illuminate\Support\Facades\Schema::getColumnListing('product_variants'));
            $query->where(function ($search) use ($q, $productColumns, $variantColumns) {
                $search->whereHas('product', function ($product) use ($q, $productColumns) {
                    $product->where(function ($fields) use ($q, $productColumns) {
                        foreach ($productColumns as $column) $fields->orWhere('products.'.$column, 'like', '%'.$q.'%');
                    });
                })->orWhereHas('variant', function ($variant) use ($q, $variantColumns) {
                    $variant->where(function ($fields) use ($q, $variantColumns) {
                        foreach ($variantColumns as $column) $fields->orWhere('product_variants.'.$column, 'like', '%'.$q.'%');
                    });
                });
            });
        }
        $page = $query->select('product_id', 'variant_id')->groupBy('product_id', 'variant_id')
            ->orderBy('product_id')->orderBy('variant_id')->paginate(20);
        $rows = [];
        if ($page->count()) {
            $items = InvoiceItem::with('product', 'variant', 'invoice.items')
                ->whereIn('invoice_id', $this->invoices($customer)->select('id'))
                ->where(function ($query) use ($page) {
                    foreach ($page as $key) {
                        $query->orWhere(fn ($match) => $match->where('product_id', $key->product_id)
                            ->where('variant_id', $key->variant_id));
                    }
                })->orderByDesc('invoice_id')->orderBy('id')->get();
            $calculator = app(SalesReturnCalculationService::class);
            $previous = $calculator->previouslyReturnedQuantities($items->modelKeys());
            $previousAmounts = $calculator->previouslyReturnedAmounts($items->modelKeys());
            $byProduct = $items->groupBy(fn (InvoiceItem $item) => $this->productKey($item));
            $prices = [];

            foreach ($page as $key) {
                $productKey = $this->productKey($key);
                $purchases = $byProduct->get($productKey, collect());
                $first = $purchases->first();
                if (! $first) {
                    continue;
                }
                $sources = $purchases->map(function (InvoiceItem $item) use ($calculator, $previous, $previousAmounts, &$prices) {
                    $invoice = $item->invoice;
                    $prices[$invoice->id] ??= $calculator->invoiceItemBreakdowns($invoice);
                    $date = $invoice->display_document_date;
                    $sold = (int) $item->quantity;
                    $returned = (int) ($previous[$item->id] ?? 0);
                    $basis = $prices[$invoice->id][$item->id];

                    return [
                        'invoice_item_id' => $item->id,
                        'invoice_id' => $invoice->id,
                        'invoice_number' => $invoice->uuid,
                        'date' => $date ? Jalalian::fromDateTime($date)->format('Y/m/d') : null,
                        'sold' => $sold,
                        'returned' => $returned,
                        'previously_returned_amount' => (int) ($previousAmounts[$item->id] ?? 0),
                        'available' => max($sold - $returned, 0),
                        'unit_price' => $basis['net_refund_unit_price'],
                        'historical_unit_price' => $basis['historical_unit_price'],
                        'line_discount' => $basis['line_discount_total'],
                        'allocated_invoice_discount' => $basis['allocated_invoice_discount_total'],
                        'net_refund_total' => $basis['net_refund_total'],
                    ];
                });
                $rows[] = [
                    'key' => $productKey,
                    'product_id' => $first->product_id,
                    'variant_id' => $first->variant_id,
                    'name' => $first->product?->name ?? 'کالای حذف‌شده',
                    'variant' => $first->variant?->variant_name ?? '—',
                    'sku' => $first->variant?->variant_code ?? $first->product?->sku,
                    'sold' => $sources->sum('sold'),
                    'returned' => $sources->sum('returned'),
                    'available' => $sources->sum('available'),
                    'sources' => $sources->values(),
                ];
            }
        }

        return ['data' => $rows, 'page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'total' => $page->total()];
    }

    public function lockFormSources(int $customer, array $rows): array
    {
        $groups = app(SalesReturnCalculationService::class)->partitionRowsByInvoice($rows);
        $ids = $groups->keys();
        $sources = $this->invoices($customer)->whereKey($ids->all())->orderBy('id')->lockForUpdate()->get(['id']);
        if ($sources->count() !== $ids->count()) {
            throw ValidationException::withMessages(['items' => 'یک یا چند قلم دیگر از خریدهای قابل برگشت این مشتری نیست.']);
        }

        return ['invoice_id' => $ids->count() === 1 ? $ids->first() : null, 'multiple_source_invoices' => $ids->count() > 1];
    }

    private function productKey(InvoiceItem $item): string
    {
        return $item->product_id.':'.($item->variant_id ?? 0);
    }

    public function allocate(int $customer, array $selections, ?int $excludeDocumentId = null): array
    {
        $selected = collect($selections)->keyBy(fn ($row) => (int) ($row['invoice_item_id'] ?? 0));
        $items = InvoiceItem::with('invoice.items', 'product', 'variant')
            ->whereIn('invoice_id', $this->invoices($customer)->select('id'))
            ->whereIn('id', $selected->keys())->orderBy('invoice_id')->orderBy('id')->get();
        if ($items->count() !== count($selections)) {
            throw ValidationException::withMessages(['items' => 'هر ردیف باید یک قلم یکتا از فاکتورهای قابل برگشت همین مشتری باشد.']);
        }

        $calculator = app(SalesReturnCalculationService::class);
        $workflow = app(SimpleSalesReturnWorkflow::class);
        $groups = $items->groupBy('invoice_id')->map(function ($items) use ($selected, $calculator, $workflow, $excludeDocumentId) {
            $invoice = $items->first()->invoice;
            $rows = $items->map(function (InvoiceItem $item) use ($selected) {
                $selection = $selected[$item->id];

                return [
                    'item_source' => 'invoice_item',
                    'invoice_item_id' => $item->id,
                    'return_quantity' => (int) $selection['quantity'],
                    'item_condition' => $selection['condition'],
                    'destination_warehouse_id' => (int) $selection['warehouse_id'],
                ];
            })->all();
            $workflow->normalize(['default_destination_warehouse_id' => $rows[0]['destination_warehouse_id'], 'items' => $rows]);
            $prices = $calculator->calculatePartitionedPreview($invoice, $rows, $excludeDocumentId);
            $lines = $items->values()->map(fn (InvoiceItem $item, int $index) => [
                'name' => $item->product?->name,
                'variant' => $item->variant?->variant_name,
                'quantity' => $prices[$index]['quantity'],
                'amount' => $prices[$index]['refund_amount'],
                'invoice_item_id' => $item->id,
            ])->all();

            return ['invoice_id' => $invoice->id, 'number' => $invoice->uuid, 'items' => $rows, 'lines' => $lines];
        })->values();

        return [
            'groups' => $groups->all(),
            'amount' => $groups->sum(fn ($group) => array_sum(array_column($group['lines'], 'amount'))),
            'version' => hash('sha256', json_encode($groups, JSON_UNESCAPED_UNICODE)),
        ];
    }

    public function draftData(int $customer, array $groups): array
    {
        $items = array_merge(...array_column($groups, 'items'));
        $singleInvoice = count($groups) === 1;

        return [
            'source_type' => SalesReturnDocument::SOURCE_INTERNAL_INVOICE,
            'customer_id' => $customer,
            'invoice_id' => $singleInvoice ? $groups[0]['invoice_id'] : null,
            'multiple_source_invoices' => ! $singleInvoice,
            'items' => $items,
            'default_destination_warehouse_id' => $items[0]['destination_warehouse_id'],
        ];
    }
}
