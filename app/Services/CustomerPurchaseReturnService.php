<?php
namespace App\Services;

use App\Models\{ActivityLog, Customer, Invoice, InvoiceItem, SalesReturnDocument};
use App\Support\ActivityLogger;
use Illuminate\Support\Facades\DB;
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
            $byProduct = $items->groupBy(fn (InvoiceItem $item) => $this->productKey($item));
            $prices = [];

            foreach ($page as $key) {
                $productKey = $this->productKey($key);
                $purchases = $byProduct->get($productKey, collect());
                $first = $purchases->first();
                if (! $first) {
                    continue;
                }
                $sources = $purchases->map(function (InvoiceItem $item) use ($calculator, $previous, &$prices) {
                    $invoice = $item->invoice;
                    $prices[$invoice->id] ??= $calculator->invoiceItemBreakdowns($invoice);
                    $date = $invoice->display_document_date;
                    $sold = (int) $item->quantity;
                    $returned = (int) ($previous[$item->id] ?? 0);

                    return [
                        'invoice_item_id' => $item->id,
                        'invoice_number' => $invoice->uuid,
                        'date' => $date ? Jalalian::fromDateTime($date)->format('Y/m/d') : null,
                        'sold' => $sold,
                        'returned' => $returned,
                        'available' => max($sold - $returned, 0),
                        'unit_price' => $prices[$invoice->id][$item->id]['net_refund_unit_price'],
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

    private function productKey(InvoiceItem $item): string
    {
        return $item->product_id.':'.($item->variant_id ?? 0);
    }

    public function allocate(int $customer,array $selections): array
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
        $groups = $items->groupBy('invoice_id')->map(function ($items) use ($selected, $calculator, $workflow) {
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
            $prices = $calculator->calculatePartitionedPreview($invoice, $rows);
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

    public function save(int $customer, array $data, int $actor): array
    {
        return DB::transaction(function () use ($customer, $data, $actor) {
            $customerRecord = Customer::lockForUpdate()->findOrFail($customer);
            $hash = hash('sha256', json_encode([$customer, $data['items'], $data['action'], $data['version']]));
            $old = ActivityLog::where('action', 'sales_return.purchase_batch')->where('subject_type', Customer::class)
                ->where('subject_id', $customer)->get()
                ->first(fn ($log) => ($log->properties['request_key'] ?? null) === $data['request_key']);
            if ($old) {
                if (($old->properties['request_hash'] ?? null) !== $hash) {
                    throw ValidationException::withMessages(['request_key' => 'این درخواست قبلاً با اطلاعات دیگری ثبت شده است.']);
                }

                return $old->properties['documents'];
            }

            $this->invoices($customer)->orderBy('id')->lockForUpdate()->get(['id']);
            $allocation = $this->allocate($customer, $data['items']);
            if (! hash_equals($allocation['version'], $data['version'])) {
                throw ValidationException::withMessages(['version' => 'سوابق خرید یا برگشت تغییر کرده است؛ پیش‌نمایش را دوباره بررسی کنید.']);
            }

            $docs = [];
            $service = app(SalesReturnService::class);
            foreach ($allocation['groups'] as $group) {
                $token = hash('sha256', $data['request_key'].':'.$group['invoice_id']);
                $token = substr($token, 0, 8).'-'.substr($token, 8, 4).'-4'.substr($token, 13, 3).'-8'.substr($token, 17, 3).'-'.substr($token, 20, 12);
                $doc = $service->createSimpleDraft([
                    'submission_token' => $token,
                    'source_type' => SalesReturnDocument::SOURCE_INTERNAL_INVOICE,
                    'customer_id' => $customer,
                    'invoice_id' => $group['invoice_id'],
                    'items' => $group['items'],
                    'default_destination_warehouse_id' => $group['items'][0]['destination_warehouse_id'],
                ], $actor);
                if ($data['action'] === 'apply') {
                    $doc = $service->apply($doc, $actor);
                }
                $docs[] = [
                    'id' => $doc->id, 'number' => $doc->document_number, 'invoice' => $group['number'],
                    'status' => $doc->status, 'url' => route('vouchers.return-from-sale.show', $doc),
                ];
            }
            if (count($docs) > 1) {
                SalesReturnDocument::whereKey(array_column($docs, 'id'))->toBase()
                    ->update(['purchase_batch_id' => $docs[0]['id']]);
            }
            ActivityLogger::logForActor($actor, 'sales_return.purchase_batch', $customerRecord,
                'ثبت برگشت از خریدهای مشتری با فاکتورهای مرجع انتخاب‌شده',
                ['request_key' => $data['request_key'], 'request_hash' => $hash, 'documents' => $docs]);

            return $docs;
        }, 3);
    }
}
