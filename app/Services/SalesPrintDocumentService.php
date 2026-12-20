<?php

namespace App\Services;

use App\Models\Invoice;
use App\Models\PreinvoiceOrder;
use App\Support\SalesDocumentTotals;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Collection;

class SalesPrintDocumentService
{
    public function invoiceData(Invoice $invoice, string $mode = 'warehouse'): array
    {
        $invoice->loadMissing(['items.product', 'items.variant.modelList', 'items.variant.color', 'payments', 'seller', 'preinvoiceOrder.seller', 'preinvoiceOrder.creator', 'shippingMethod', 'customer']);

        $paid = $invoice->relationLoaded('payments') ? (int) $invoice->payments->sum('amount') : (int) $invoice->paid_amount;
        $totals = SalesDocumentTotals::fromDocument($invoice);
        $printItems = $this->items($invoice->items);
        $isCustomerCopy = $mode === 'customer';
        $isCancelled = $invoice->isCancelled();
        $customerPayment = null;
        $paymentWarning = null;
        if ($isCustomerCopy && !$isCancelled) {
            try {
                $customerPayment = app(CustomerInvoicePaymentSettingsService::class)->details();
            } catch (\Illuminate\Contracts\Encryption\DecryptException $exception) {
                // Imported encrypted settings may belong to a different app key.
                // Never invent bank details or alter the stored encrypted values.
                $paymentWarning = 'اطلاعات واریز قابل بازیابی نیست؛ مشخصات حساب را پیش از پرداخت از واحد مالی دریافت کنید.';
            }
        }
        // This is the CURRENT whole-customer ledger balance, not the balance of this invoice.
        // Customer::balance includes opening balance and only effective debit/credit rows.
        $signedAccountBalance = $isCustomerCopy && !$isCancelled && $invoice->customer
            ? (int) $invoice->customer->balance
            : null;

        return [
            'documentType' => 'invoice',
            'isCancelled' => $isCancelled,
            'title' => $isCancelled ? 'فاکتور فروش لغوشده' : 'فاکتور فروش',
            'numberLabel' => 'شماره فاکتور',
            'number' => $invoice->uuid,
            'customerNumber' => $invoice->external_order_id ?: null,
            'registeredAt' => $invoice->display_document_date,
            'issuedAt' => $invoice->display_document_date,
            'status' => $isCancelled ? 'لغوشده' : $this->statusLabel($invoice->status),
            'seller' => $invoice->effectiveSeller()?->name,
            'customer' => [
                'name' => $invoice->customer_name ?: $invoice->customer?->display_name,
                'mobile' => $invoice->customer_mobile ?: $invoice->customer?->mobile,
                'address' => $invoice->display_customer_address,
                'code' => $invoice->customer?->crm_customer_id ?: $invoice->customer_id,
            ],
            'shipping' => [
                'method' => $invoice->shippingMethod?->name ?? ($invoice->shipping_id ? 'روش ارسال #' . $invoice->shipping_id : null),
                'cost' => (int) $invoice->shipping_price,
                'description' => null,
            ],
            'items' => $printItems,
            'customerGroups' => $this->customerGroups($printItems),
            'totals' => [
                'subtotal' => $totals['subtotal_before_discount'],
                'discount' => $totals['total_discount'],
                'itemsDiscount' => $totals['items_discount'],
                'itemsNetSubtotal' => $totals['subtotal_after_product_discount'],
                'invoiceDiscount' => $totals['invoice_discount'],
                'subtotalAfterDiscount' => $totals['subtotal_after_discount'],
                'shipping' => $totals['shipping'],
                'total' => $totals['grand_total'],
                'paid' => $paid,
                'accountAllocation' => $invoice->site_account_allocation,
                'approvedTotal' => $invoice->approved_ledger_amount,
                'remaining' => $isCancelled ? null : $invoice->remaining_amount,
            ],
            'accountBalance' => $signedAccountBalance === null ? null : [
                'amount' => abs($signedAccountBalance),
                'status' => $signedAccountBalance > 0 ? 'بدهکار' : ($signedAccountBalance < 0 ? 'بستانکار' : 'تسویه'),
                'asOf' => now(),
            ],
            'customerPayment' => $customerPayment,
            'paymentWarning' => $paymentWarning,
            'company' => config('company'),
            'logo' => asset('logo.png'),
            'mode' => $isCustomerCopy ? 'customer' : 'warehouse',
            'backUrl' => route('invoices.show', $invoice->uuid),
        ];
    }

    public function preinvoiceData(PreinvoiceOrder $order, string $mode = 'warehouse'): array
    {
        $order->loadMissing(['items.product', 'items.variant.modelList', 'items.variant.color', 'shippingMethod', 'customer', 'invoice']);
        $totals = SalesDocumentTotals::fromDocument($order);
        $printItems = $this->items($order->items);

        return [
            'documentType' => 'preinvoice',
            'title' => 'پیش‌فاکتور فروش',
            'numberLabel' => 'شماره پیش‌فاکتور',
            'number' => $order->uuid,
            'customerNumber' => $order->external_order_id ?: null,
            'registeredAt' => $order->display_document_date,
            'issuedAt' => null,
            'status' => $this->statusLabel($order->status),
            'seller' => $order->seller?->name ?? $order->creator?->name,
            'customer' => [
                'name' => $order->customer_name,
                'mobile' => $order->customer_mobile,
                'address' => $order->customer_address,
                'code' => $order->customer?->crm_customer_id ?: $order->customer_id,
            ],
            'shipping' => [
                'method' => $order->shippingMethod?->name ?? ($order->shipping_id ? 'روش ارسال #' . $order->shipping_id : null),
                'cost' => (int) $order->shipping_price,
                'description' => $order->description,
            ],
            'items' => $printItems,
            'customerGroups' => $this->customerGroups($printItems),
            'totals' => [
                'subtotal' => $totals['subtotal_before_discount'],
                'discount' => $totals['total_discount'],
                'itemsDiscount' => $totals['items_discount'],
                'itemsNetSubtotal' => $totals['subtotal_after_product_discount'],
                'invoiceDiscount' => $totals['invoice_discount'],
                'subtotalAfterDiscount' => $totals['subtotal_after_discount'],
                'shipping' => $totals['shipping'],
                'total' => $totals['grand_total'],
                'paid' => null,
                'remaining' => null,
            ],
            'company' => config('company'),
            'logo' => asset('logo.png'),
            'mode' => $mode === 'customer' ? 'customer' : 'warehouse',
            'backUrl' => route('preinvoice.my.show', $order->uuid),
        ];
    }

    /** Same visible row order for collection and both printed copies; no persisted reorder. */
    public function orderedItems(Collection $items): Collection
    {
        return $items->groupBy('product_id')->flatMap(fn (Collection $group) => $group->all())->values();
    }

    private function items(EloquentCollection|Collection $items): Collection
    {
        return $this->orderedItems($items)->map(function ($item) {
            $variant = $item->variant;
            $product = $item->product;
            $quantity = max((int) $item->quantity, 0);
            $lineDiscount = (int) ($item->line_discount_amount ?? 0);
            // The stored line discount applies to the whole row. Per-unit figures
            // are display-only; retain the original integer for all financial totals.
            $positiveDiscount = max($lineDiscount, 0);
            $unitDiscount = $quantity > 0
                ? intdiv($positiveDiscount, $quantity)
                    + ((($positiveDiscount % $quantity) >= intdiv($quantity, 2) + ($quantity % 2)) ? 1 : 0)
                : 0;
            $unitDiscountApproximate = $quantity > 0 && ($positiveDiscount % $quantity) !== 0;

            return [
                'productId' => $item->product_id,
                'productName' => $this->cleanText($product?->name) ?: ('#' . $item->product_id),
                'variantDescription' => $this->variantDescription($item),
                'description' => $this->formatInvoiceItemDescription($item),
                'warehouseLabel' => $item->source_warehouse_id ? 'انبار شوروم' : 'انبار مرکزی',
                'sourceWarehouseId' => $item->source_warehouse_id,
                'bundle_contents' => ($product?->is_bundle || !empty($item->bundle_components_snapshot)) ? \App\Support\BundleContentsDisplay::rows($item->bundle_components_snapshot ?? null, $item->variant_id, $item->product_id) : [],
                'inventoryCode' => $this->inventoryCode($variant, $product),
                'quantity' => (int) $item->quantity,
                'unitPrice' => (int) $item->price,
                'lineDiscount' => $lineDiscount,
                'unitDiscount' => $unitDiscount,
                'unitDiscountApproximate' => $unitDiscountApproximate,
                'netUnitPrice' => SalesDocumentTotals::netUnitPrice($item),
                'lineTotal' => SalesDocumentTotals::lineTotal($item),
            ];
        });
    }

    public function formatInvoiceItemDescription($item): string
    {
        $variant = $item->variant;
        $product = $item->product;

        $parts = collect([
            $product?->name,
            $variant?->modelList?->model_name,
            $variant?->variant_name,
            $variant?->variety_name,
            $variant?->color?->name,
        ])
            ->map(fn ($value) => $this->cleanText($value))
            ->filter()
            ->reduce(function (Collection $carry, string $part) {
                $normalizedPart = $this->normalizeText($part);

                if ($carry->contains(fn (string $existing) => $this->normalizeText($existing) === $normalizedPart)) {
                    return $carry;
                }

                if ($carry->contains(fn (string $existing) => str_contains($this->normalizeText($existing), $normalizedPart))) {
                    return $carry;
                }

                return $carry->push($part);
            }, collect());

        $description = $parts->isNotEmpty() ? $parts->implode(' | ') : ('#' . $item->product_id);
        return $description;
    }

    private function variantDescription($item): string
    {
        $name = $this->cleanText($item->product?->name);
        $variant = $item->variant;
        $parts = collect([$variant?->modelList?->model_name, $variant?->variant_name,
            $variant?->variety_name, $variant?->color?->name])
            ->map(function ($part) use ($name) {
                $part = $this->cleanText($part) ?? '';
                if ($name && str_starts_with($part, $name)) {
                    $part = substr($part, strlen($name));
                }
                return preg_replace('/^[\s|—-]+|[\s|—-]+$/u', '', $part);
            })->filter()->reduce(function (Collection $carry, string $part) {
                $normalized = $this->normalizeText($part);
                if ($carry->contains(fn ($existing) => str_contains($this->normalizeText($existing), $normalized))) {
                    return $carry;
                }
                return $carry->reject(fn ($existing) => str_contains($normalized, $this->normalizeText($existing)))->push($part);
            }, collect());

        return $parts->implode(' | ') ?: 'بدون تنوع';
    }

    private function customerGroups(Collection $items): Collection
    {
        // Presentation only: never average historical prices or allocate discounts again.
        return $items->groupBy(fn (array $item) => (string) $item['productId'])
            ->map(fn (Collection $rows) => [
                'name' => $rows->first()['productName'],
                'quantity' => $rows->sum('quantity'),
                'discount' => $rows->sum('lineDiscount'),
                'total' => $rows->sum('lineTotal'),
                'items' => $rows->values(),
            ])->values();
    }

    private function inventoryCode($variant, $product): string
    {
        return collect([
            $variant?->barcode,
            $variant?->sku,
            $variant?->variant_code,
            $variant?->variety_code,
            $variant?->unique_key,
            $product?->barcode,
            $product?->sku,
            $product?->code,
            $product?->short_barcode,
        ])->first(fn ($value) => filled($value)) ?: '—';
    }

    private function statusLabel(?string $status): string
    {
        if (! filled($status)) {
            return '—';
        }

        $labels = [
            'pending_collection' => 'در انتظار جمع‌آوری',
            'warehouse_received' => 'دریافت‌شده در انبار',
            'pending_finance_reapproval' => 'در انتظار تأیید مجدد مالی',
            'ready_to_ship' => 'آمادهٔ ارسال',
            'cancelled' => 'لغوشده',
            'pending_warehouse_approval' => 'در انتظار تایید انبار',
            'warehouse_approved' => 'تایید شده توسط انبار',
            'pending_finance_approval' => 'در انتظار تایید مالی',
            'finance_approved' => 'تایید شده توسط مالی',
            'sent' => 'ارسال شده',
            'shipped' => 'ارسال شده',
            'collecting' => 'در حال جمع‌آوری',
            'draft' => 'پیش‌نویس',
            'rejected' => 'رد شده',
            'reserved_waiting_warehouse' => 'در انتظار تایید انبار',
            'warehouse_reviewing' => 'در حال بررسی توسط انبار',
            'warehouse_approved_waiting_finance' => 'تایید انبار و در انتظار مالی',
            'finance_reviewing' => 'در حال بررسی توسط مالی',
            'converted_to_invoice' => 'تبدیل‌شده به فاکتور',
            'cancelled_by_warehouse' => 'لغوشده توسط انبار',
            'cancelled_by_finance' => 'لغوشده توسط مالی',
            'returned_to_warehouse' => 'برگشت‌خورده از مالی به انبار',
            'checking_discrepancy' => 'در حال مغایرت و بررسی',
            'final_check' => 'در حال چک نهایی',
            'packing' => 'در حال بسته‌بندی',
            'not_shipped' => 'کنسل شده',
        ];

        return $labels[$status] ?? str_replace('_', ' ', $status);
    }

    private function cleanText($value): ?string
    {
        if (! filled($value)) {
            return null;
        }

        return trim(preg_replace('/\s+/u', ' ', (string) $value));
    }

    private function normalizeText(string $value): string
    {
        return mb_strtolower(preg_replace('/[\s\-_|()]+/u', '', $value));
    }

}
