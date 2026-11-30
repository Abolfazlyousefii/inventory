<?php

namespace App\Services;

use App\Models\City;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\InvoicePayment;
use App\Support\SiteOrderFinancials;
use InvalidArgumentException;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Province;
use App\Models\User;
use App\Support\DocumentCodeGenerator;
use Carbon\Carbon;
use Illuminate\Database\QueryException;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ExternalPaidOrderService
{
    private const SITE_SELLER_USERNAME = 'ariya_site';
    public const ORDER_MONEY_FIELDS = [
        'shipping_price', 'shipping_amount', 'carrier_price', 'delivery_price', 'postage', 'carrier.price',
        'discount_amount', 'discount_price', 'discount.amount', 'payable_amount', 'payable_price',
        'final_price', 'total_price', 'total', 'amount', 'price',
    ];
    public function __construct(
        private readonly CustomerLedgerService $customerLedgerService,
        private readonly PaymentRegistrationService $paymentRegistrationService,
        private readonly SalesHavalehHistoryService $historyService,
        private readonly SiteOrderStockHoldService $siteStockHolds,
    ) {}

    /**
     * @return array{invoice: Invoice, created: bool}
     */
    public function import(array $payload, bool $startCollection = true): array
    {
        $externalOrderId = (int) $payload['crm_order_id'];
        $existing = Invoice::query()->where('external_order_id', $externalOrderId)->first();

        if ($existing) {
            return ['invoice' => $existing, 'created' => false];
        }

        $payload = $this->normalizeCurrency($payload);

        try {
            return DB::transaction(function () use ($payload, $externalOrderId, $startCollection): array {
                $existing = Invoice::query()
                    ->where('external_order_id', $externalOrderId)
                    ->lockForUpdate()
                    ->first();

                if ($existing) {
                    return ['invoice' => $existing, 'created' => false];
                }

                $resolvedItems = $this->resolveItems(
                    $payload['items'], (int) data_get($payload, 'order.stock_hold_id', 0) > 0
                );
                $invoiceNumber = DocumentCodeGenerator::generateUnique5DigitCode(Invoice::class);

                // Generating the official number serializes concurrent invoice
                // creation. Recheck the idempotency key after acquiring that lock.
                $existing = Invoice::query()
                    ->where('external_order_id', $externalOrderId)
                    ->lockForUpdate()
                    ->first();

                if ($existing) {
                    return ['invoice' => $existing, 'created' => false];
                }

                $shippingAddress = $this->shippingAddress($payload);
                $customer = $this->resolveCustomer($payload, $shippingAddress);
                $totals = $this->calculateTotals($payload, $resolvedItems);
                try {
                    $financial = SiteOrderFinancials::normalize(data_get($payload, 'order.financial'), $totals['total']);
                } catch (InvalidArgumentException $exception) {
                    throw ValidationException::withMessages(['order.financial' => $exception->getMessage()]);
                }
                $this->assertFinancialEvidence($customer, $financial);
                $occurredAt = $this->occurredAt($payload);
                [$provinceId, $cityId] = $this->resolveLocationIds($shippingAddress);

                $siteSellerId = User::query()
                    ->where('username', self::SITE_SELLER_USERNAME)
                    ->where('is_seller', true)
                    ->value('id');

                if (! $siteSellerId) {
                    throw ValidationException::withMessages([
                        'seller' => 'Ariya Site seller account does not exist in Inventory.',
                    ]);
                }

                $initialStatus = $startCollection
                    ? Invoice::STATUS_COLLECTING
                    : Invoice::STATUS_PENDING_COLLECTION;

                $invoice = Invoice::create([
                    'uuid' => $invoiceNumber,
                    'external_order_id' => $externalOrderId,
                    'seller_id' => $siteSellerId,
                    'document_date' => $occurredAt,
                    'customer_id' => $customer->id,
                    'customer_name' => $this->customerName($payload, $shippingAddress, $customer),
                    // Invoice contact is the shipping recipient; never rewrite the
                    // linked customer's own mobile number from order delivery data.
                    'customer_mobile' => $this->normalizeMobile((string) Arr::get($shippingAddress, 'mobile')) ?: $customer->mobile,
                    'customer_address' => $this->addressText($shippingAddress, $customer),
                    'province_id' => $provinceId,
                    'city_id' => $cityId,
                    'shipping_price' => $totals['shipping'],
                    'discount_amount' => $totals['total_discount'],
                    'invoice_discount_type' => $totals['invoice_discount'] > 0 ? 'amount' : null,
                    'invoice_discount_value' => $totals['invoice_discount'],
                    'invoice_discount_amount' => $totals['invoice_discount'],
                    'product_discount_amount' => $totals['product_discount'],
                    'discount_allocation_mode' => 'separate',
                    'subtotal' => $totals['subtotal'],
                    'total' => $totals['total'],
                    'site_credit_applied' => $financial['credit_used'],
                    'status' => $initialStatus,
                    'status_changed_at' => now(),
                    'warehouse_received_at' => $startCollection ? now() : null,
                    'collection_started_at' => $startCollection ? now() : null,
                ]);

                foreach ($resolvedItems as $index => $row) {
                    $invoice->items()->create([
                        'product_id' => (int) $row['variant']->product_id,
                        'variant_id' => (int) $row['variant']->id,
                        'quantity' => $row['quantity'],
                        'price' => $row['price'],
                        'line_total' => $row['line_total'],
                        'sort_order' => $index + 1,
                        'line_discount_amount' => $row['discount'],
                        'bundle_components_snapshot' => $this->bundleSnapshot($row['variant']),
                    ]);
                }

                $holdId = (int) data_get($payload, 'order.stock_hold_id', 0);
                if ($holdId > 0) {
                    $physicalItems = array_values(array_filter($resolvedItems,
                        static fn ($row) => $row['is_physical']));
                    $this->siteStockHolds->consumeForPaidInvoice(
                        $externalOrderId, $holdId, $physicalItems, $invoice
                    );
                } else {
                    $this->consumeStock($resolvedItems, $invoice);
                }
                // The hold was already deducted at reservation, or stock was
                // deducted above. Persist the verified outcome in this transaction.
                $invoice->forceFill(['stock_deduction_status' => 'deducted'])->save();
                $this->customerLedgerService->syncInvoiceDebit($invoice);
                foreach ($financial['receipts'] as $receipt) {
                    $this->paymentRegistrationService->registerForInvoice($invoice, [
                        'method' => 'online',
                        'amount' => $receipt['amount'],
                        'paid_at' => $receipt['paid_at'],
                        'payment_identifier' => $receipt['reference'],
                        'site_receipt_reference' => strtolower($receipt['reference']),
                        'site_allocated_amount' => $receipt['allocated_amount'],
                        'note' => 'دریافت واقعی سفارش سایت #'.$externalOrderId,
                    ], (int) $customer->id);
                }

                $this->historyService->log(
                    $invoice,
                    'external_paid_order_imported',
                    'status',
                    null,
                    $initialStatus,
                    $startCollection
                        ? "سفارش پرداخت‌شده سایت #{$externalOrderId} دریافت و جمع‌آوری آن آغاز شد."
                        : "سفارش پرداخت‌شده سایت #{$externalOrderId} دریافت و در صف جمع‌آوری قرار گرفت."
                );

                return [
                    'invoice' => $invoice->fresh(['items.product', 'items.variant', 'payments']),
                    'created' => true,
                ];
            }, 3);
        } catch (QueryException $exception) {
            // The unique index remains the final idempotency guard for the
            // uncommon case where two servers receive the same event together.
            $existing = Invoice::query()->where('external_order_id', $externalOrderId)->first();

            if ($existing) {
                return ['invoice' => $existing, 'created' => false];
            }

            throw $exception;
        }
    }

    /**
     * @return array<int, array{variant: ProductVariant, quantity: int, price: int, discount: int, line_total: int}>
     */
    private function resolveItems(array $items, bool $hasStockHold = false): array
    {
        $resolved = [];

        foreach (array_values($items) as $index => $item) {
            $variant = $this->resolveVariant($item, $index, $hasStockHold);
            $quantity = (int) $item['quantity'];
            $price = (int) $item['price'];
            $gross = $quantity * $price;
            if ($gross > 1_000_000_000_000_000) {
                throw ValidationException::withMessages(["items.{$index}.price" => 'مبلغ ردیف بیش از حد مجاز است.']);
            }
            $discount = min(max((int) ($item['discount_amount'] ?? 0), 0), $gross);

            $resolved[] = [
                'variant' => $variant,
                'quantity' => $quantity,
                'price' => $price,
                'discount' => $discount,
                'line_total' => max($gross - $discount, 0),
                'is_physical' => (bool) ($item['is_physical'] ?? true),
            ];
        }

        return $resolved;
    }

    private function resolveVariant(array $item, int $index, bool $hasStockHold = false): ProductVariant
    {
        $siteVariantId = $this->firstPositiveInteger($item, [
            'price_variant.variety_id',
            'price_variant.id',
            'variety_id',
            'price_id',
            'get_price_id',
        ]);

        $query = ProductVariant::query()->with('product')->lockForUpdate();
        // New held orders arrive through the direct Inventory→Site sync, which preserves
        // Inventory variant IDs in Site prices.id. Resolve those IDs first to avoid
        // colliding with an unrelated variant's legacy variety_id.
        $explicitInventoryId = $this->firstPositiveInteger($item, [
            'inventory_variant_id', 'price_variant.inventory_variant_id',
        ]);
        if ($hasStockHold) {
            if (!$explicitInventoryId) {
                throw ValidationException::withMessages(["items.{$index}.inventory_variant_id" => 'Missing stock-held variant identity.']);
            }
            $variant = (clone $query)->whereKey($explicitInventoryId)->first();
            if (!$variant) {
                throw ValidationException::withMessages(["items.{$index}.inventory_variant_id" => 'Unknown held variant.']);
            }
            return $variant;
        }
        $variant = $siteVariantId ? (clone $query)->where('variety_id', $siteVariantId)->first() : null;

        $inventoryVariantId = $this->firstPositiveInteger($item, [
            'inventory_variant_id',
            'price_variant.inventory_variant_id',
        ]);

        if (! $variant && $inventoryVariantId) {
            $variant = (clone $query)->whereKey($inventoryVariantId)->first();
        }

        if (! $variant) {
            $uniqueKey = trim((string) data_get($item, 'price_variant.unique_key', ''));
            if ($uniqueKey !== '') {
                $variant = (clone $query)->where('unique_key', $uniqueKey)->first();
            }
        }

        if (! $variant) {
            $code = $this->firstNonEmptyString($item, [
                'price_variant.variant_code',
                'price_variant.variety_code',
                'price_variant.sku',
                'price_variant.barcode',
                'variant_code',
                'stock_code',
            ]);

            if ($code !== null) {
                $variant = (clone $query)->where(function ($codeQuery) use ($code) {
                    $codeQuery->where('variant_code', $code)
                        ->orWhere('variety_code', $code);
                })->first();
            }
        }

        if (! $variant) {
            $title = trim((string) ($item['title'] ?? ''));
            $product = $title !== ''
                ? Product::query()->where('name', $title)->first()
                : null;

            if ($product && $product->variants()->count() === 1) {
                $variant = $product->variants()->with('product')->lockForUpdate()->first();
            }
        }

        if (! $variant) {
            throw ValidationException::withMessages([
                "items.{$index}.price_variant" => 'تنوع این ردیف در انبار پیدا نشد. شناسه price_variant.id باید با variety_id تنوع انبار یکسان باشد.',
            ]);
        }

        $siteProductId = $this->firstPositiveInteger($item, [
            'product.id',
            'product_id',
        ]);
        $inventoryExternalProductId = trim((string) ($variant->product?->external_id ?? ''));

        if ($siteProductId && $inventoryExternalProductId !== '' && $inventoryExternalProductId !== (string) $siteProductId) {
            throw ValidationException::withMessages([
                "items.{$index}.product" => 'تنوع ارسال‌شده متعلق به کالای ارسال‌شده نیست.',
            ]);
        }

        return $variant;
    }

    /** An immutable picking description; invoice still contains one commercial bundle line. */
    private function bundleSnapshot(ProductVariant $variant): ?array
    {
        if (!$variant->product?->is_bundle) return null;
        return $variant->bundleComponents()->with('product')->get()
            ->map(static fn ($component): array => [
                'variant_id' => (int) $component->id,
                'product_id' => (int) $component->product_id,
                'product_name' => (string) ($component->product?->name ?? ''),
                'variant_name' => (string) $component->variant_name,
                'quantity_per_bundle' => (int) $component->pivot->quantity,
            ])->values()->all();
    }

    private function consumeStock(array $resolvedItems, Invoice $invoice): void
    {
        $quantities = [];
        $variants = [];

        foreach ($resolvedItems as $row) {
            if ($row['variant']->product?->is_bundle && $row['variant']->product->bundle_stock_mode === 'automatic') {
                throw ValidationException::withMessages(['stock' => 'Automatic bundles require an Inventory stock hold at checkout.']);
            }
            $variantId = (int) $row['variant']->id;
            $quantities[$variantId] = ($quantities[$variantId] ?? 0) + (int) $row['quantity'];
            $variants[$variantId] = $row['variant'];
        }

        foreach ($quantities as $variantId => $quantity) {
            /** @var ProductVariant $variant */
            $variant = $variants[$variantId];

            $stock = WarehouseStockService::change(
                WarehouseStockService::centralWarehouseId(),
                (int) $variant->product_id,
                -$quantity,
                (int) $variant->id
            );
            \App\Models\StockMovement::create([
                'product_id' => $variant->product_id, 'product_variant_id' => $variant->id,
                'warehouse_id' => $stock->warehouse_id, 'type' => 'out', 'reason' => 'sale',
                'user_id' => $invoice->seller_id,
                'quantity' => $quantity, 'stock_before' => (int) $stock->quantity + $quantity,
                'stock_after' => (int) $stock->quantity, 'reference_type' => Invoice::class,
                'reference_id' => $invoice->id, 'reference' => 'SITE-ORDER-'.$invoice->external_order_id,
                'note' => 'کسر موجودی بابت سفارش سایت؛ فاکتور '.$invoice->uuid,
            ]);
        }
    }

    private function resolveCustomer(array $payload, array $shippingAddress): Customer
    {
        $user = $this->userPayload($payload);

        // Direct Site imports identify the *purchaser* by the dedicated Site
        // customer mapping. Site user IDs and CRM customer IDs are unrelated.
        // The recipient phone/address can belong to somebody else, so never
        // merge customers or rewrite CRM/customer contact data from shipping.
        $siteUserId = $this->firstPositiveInteger($user, ['site_user_id']);
        if ($siteUserId !== null) {
            $siteCustomer = Customer::query()
                ->where('site_customer_id', $siteUserId)
                ->lockForUpdate()
                ->first();
            if (! $siteCustomer) {
                throw ValidationException::withMessages([
                    'user.site_user_id' => 'حساب مشتری سایت در انبار یافت نشد؛ همگام‌سازی مشتری باید بررسی شود.',
                ]);
            }

            return $siteCustomer;
        }

        // Use purchaser identity, never the potentially unrelated recipient.
        $mobile = $this->normalizeMobile((string) (
            Arr::get($user, 'mobile')
            ?: Arr::get($user, 'phone')
            ?: Arr::get($user, 'username')
        ));

        if ($mobile === null) {
            throw ValidationException::withMessages([
                'user.mobile' => 'شماره موبایل خریدار معتبر نیست.',
            ]);
        }

        $crmUserId = trim((string) (Arr::get($user, 'crm_user_id') ?: Arr::get($user, 'id')));
        [$firstName, $lastName] = $this->resolveName($user, $shippingAddress);

        $customer = null;
        if ($crmUserId !== '') {
            $customer = Customer::query()
                ->where('crm_customer_id', $crmUserId)
                ->lockForUpdate()
                ->first();
        }

        $mobileCustomer = Customer::query()->where('mobile', $mobile)->lockForUpdate()->first();

        if ($customer && $mobileCustomer && $customer->id !== $mobileCustomer->id) {
            throw ValidationException::withMessages([
                'user.crm_user_id' => 'شناسه کاربر و شماره موبایل به دو مشتری متفاوت در انبار متصل هستند.',
            ]);
        }

        if ($mobileCustomer && $crmUserId !== '' && $mobileCustomer->crm_customer_id
            && (string) $mobileCustomer->crm_customer_id !== $crmUserId) {
            throw ValidationException::withMessages(['user.crm_user_id' => 'شماره موبایل به شناسه مشتری دیگری متصل است.']);
        }

        $customer ??= $mobileCustomer ?? new Customer;
        $created = ! $customer->exists;
        [$provinceId, $cityId] = $this->resolveLocationIds($shippingAddress);

        $customer->fill([
            'crm_customer_id' => $crmUserId !== '' ? $crmUserId : $customer->crm_customer_id,
            'sync_source' => 'store_order',
            'first_name' => $firstName ?: ($customer->first_name ?: 'بدون نام'),
            'last_name' => $lastName ?: $customer->last_name,
            'mobile' => $mobile,
            'address' => $this->addressText($shippingAddress, $customer),
            'postal_code' => Arr::get($shippingAddress, 'postal_code') ?: $customer->postal_code,
            'province_id' => $provinceId ?: $customer->province_id,
            'city_id' => $cityId ?: $customer->city_id,
            'synced_at' => now(),
            'crm_updated_at' => Arr::get($user, 'updated_at'),
            'last_crm_payload' => collect($user)->except(['password', 'password_hash'])->all(),
        ]);

        if ($created) {
            $customer->reservation_tier = 'new_or_low_purchase';
        }

        $customer->save();

        return $customer;
    }

    private function calculateTotals(array $payload, array $items): array
    {
        if (collect($items)->sum(fn (array $row) => $row['quantity'] * $row['price']) > 1_000_000_000_000_000) {
            throw ValidationException::withMessages(['items' => 'جمع مبلغ سفارش بیش از حد مجاز است.']);
        }
        $subtotal = (int) collect($items)->sum(
            fn (array $row): int => $row['quantity'] * $row['price']
        );
        $productDiscount = min(
            $subtotal,
            (int) collect($items)->sum(fn (array $row): int => $row['discount'])
        );
        $order = (array) ($payload['order'] ?? []);
        $shipping = $this->firstMoney($order, [
            'shipping_price',
            'shipping_amount',
            'carrier_price',
            'delivery_price',
            'postage',
            'carrier.price',
        ]) ?? 0;
        // The sale total is distinct from the cash payable at checkout.
        $declaredTotal = $this->firstMoney($order, ['total']);
        if ($declaredTotal === null || $declaredTotal < $shipping
            || $declaredTotal > $subtotal + $shipping - $productDiscount) {
            throw ValidationException::withMessages(['order.total' => 'مبلغ نهایی فروش با اقلام، تخفیف و حمل سازگار نیست.']);
        }
        $totalDiscount = $subtotal + $shipping - $declaredTotal;

        $invoiceDiscount = max($totalDiscount - $productDiscount, 0);

        return [
            'subtotal' => $subtotal,
            'product_discount' => $productDiscount,
            'invoice_discount' => $invoiceDiscount,
            'total_discount' => $totalDiscount,
            'shipping' => $shipping,
            'total' => max($subtotal - $totalDiscount, 0) + $shipping,
        ];
    }

    private function shippingAddress(array $payload): array
    {
        foreach ([
            Arr::get($payload, 'shipping_address'),
            Arr::get($payload, 'order.shipping_address'),
            Arr::get($payload, 'order.address_details'),
            Arr::get($payload, 'address'),
        ] as $candidate) {
            if (is_array($candidate) && $candidate !== []) {
                return $candidate;
            }
        }

        return [];
    }

    private function userPayload(array $payload): array
    {
        $user = Arr::get($payload, 'user');

        if (! is_array($user) || $user === []) {
            $user = Arr::get($payload, 'customer', []);
        }

        return is_array($user) ? $user : [];
    }

    private function customerName(array $payload, array $shippingAddress, Customer $customer): string
    {
        $name = trim((string) Arr::get($shippingAddress, 'name'));

        if ($name !== '') {
            return $name;
        }

        $user = $this->userPayload($payload);
        $name = trim((string) Arr::get($user, 'name'));

        return $name !== '' ? $name : ($customer->display_name ?: 'مشتری سایت');
    }

    private function resolveName(array $user, array $shippingAddress): array
    {
        $firstName = trim((string) Arr::get($user, 'first_name'));
        $lastName = trim((string) Arr::get($user, 'last_name'));
        $fullName = trim((string) (
            Arr::get($user, 'name')
            ?: Arr::get($shippingAddress, 'name')
        ));

        if ($firstName === '' && $fullName !== '') {
            $parts = preg_split('/\s+/u', $fullName, 2) ?: [];
            $firstName = $parts[0] ?? '';
            $lastName = $lastName ?: ($parts[1] ?? '');
        }

        return [$firstName, $lastName ?: null];
    }

    private function resolveLocationIds(array $address): array
    {
        $province = null;
        $provinceName = trim((string) Arr::get($address, 'province.name'));

        if ($provinceName !== '') {
            $province = Province::query()->where('name', $provinceName)->first();
        }

        $provinceId = (int) Arr::get($address, 'province_id');
        if (! $province && $provinceId > 0) {
            $province = Province::query()->find($provinceId);
        }

        $city = null;
        $cityName = trim((string) Arr::get($address, 'city.name'));

        if ($cityName !== '') {
            $city = City::query()
                ->where('name', $cityName)
                ->when($province, fn ($query) => $query->where('province_id', $province->id))
                ->first();
        }

        $cityId = (int) Arr::get($address, 'city_id');
        if (! $city && $cityId > 0) {
            $city = City::query()
                ->when($province, fn ($query) => $query->where('province_id', $province->id))
                ->find($cityId);
        }

        return [$province?->id, $city?->id];
    }

    private function addressText(array $shippingAddress, Customer $customer): string
    {
        $address = trim((string) (
            Arr::get($shippingAddress, 'address')
            ?: Arr::get($shippingAddress, 'full_address')
            ?: $customer->address
        ));

        return $address !== '' ? $address : '—';
    }

    private function occurredAt(array $payload): Carbon
    {
        $value = Arr::get($payload, 'occurred_at')
            ?: Arr::get($payload, 'order.paid_at')
            ?: Arr::get($payload, 'order.updated_at')
            ?: Arr::get($payload, 'order.created_at');

        return $value ? Carbon::parse($value) : now();
    }

    private function assertFinancialEvidence(Customer $customer, array $financial): void
    {
        // The official invoice sequence lock serializes imports. A receipt already
        // posted elsewhere must be allocated as existing credit, never recreated.
        if ($financial['credit_used'] > 0 && $customer->usable_credit < $financial['credit_used']) {
            throw ValidationException::withMessages(['order.financial' => 'Existing ERP credit is insufficient; reconcile the source receipt first.']);
        }
        foreach ($financial['receipts'] as $receipt) {
            $existing = InvoicePayment::query()->where('method', 'online')
                ->whereRaw('LOWER(payment_identifier) = ?', [strtolower($receipt['reference'])])->lockForUpdate()->first();
            if ($existing) {
                throw ValidationException::withMessages(['order.financial' => 'Receipt already recorded; review customer ownership and allocate existing credit instead.']);
            }
        }
    }

    private function normalizeMobile(string $value): ?string
    {
        $value = strtr($value, [
            '۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4',
            '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9',
            '٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4',
            '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9',
        ]);
        $value = preg_replace('/\D+/', '', $value) ?? '';

        if (str_starts_with($value, '0098')) {
            $value = '0'.substr($value, 4);
        } elseif (str_starts_with($value, '98')) {
            $value = '0'.substr($value, 2);
        } elseif (strlen($value) === 10 && str_starts_with($value, '9')) {
            $value = '0'.$value;
        }

        return preg_match('/^09\d{9}$/', $value) ? $value : null;
    }

    private function firstPositiveInteger(array $payload, array $paths): ?int
    {
        foreach ($paths as $path) {
            $value = data_get($payload, $path);

            if (is_numeric($value) && (int) $value > 0) {
                return (int) $value;
            }
        }

        return null;
    }

    private function firstNonEmptyString(array $payload, array $paths): ?string
    {
        foreach ($paths as $path) {
            $value = trim((string) data_get($payload, $path, ''));

            if ($value !== '') {
                return $value;
            }
        }

        return null;
    }

    /** Site amounts are toman by default. Convert once, before invoice/payment/ledger creation. */
    private function normalizeCurrency(array $payload): array
    {
        $top = $payload['currency'] ?? null;
        $nested = data_get($payload, 'order.currency');
        try {
            $factor = SiteOrderFinancials::factor($top ?? $nested ?? 'IRT');
            if ($top !== null && $nested !== null && SiteOrderFinancials::factor($top) !== SiteOrderFinancials::factor($nested)) {
                throw new InvalidArgumentException('Conflicting order currencies.');
            }
        } catch (InvalidArgumentException $exception) {
            throw ValidationException::withMessages(['currency' => $exception->getMessage()]);
        }
        $convert = static function ($value) use ($factor): int {
            try {
                return SiteOrderFinancials::rial($value, $factor);
            } catch (InvalidArgumentException $exception) {
                throw ValidationException::withMessages(['currency' => $exception->getMessage()]);
            }
        };
        foreach ($payload['items'] as &$item) {
            foreach (['price', 'discount_amount', 'line_total'] as $key) {
                if (isset($item[$key])) $item[$key] = $convert($item[$key]);
            }
        }
        unset($item);
        foreach (self::ORDER_MONEY_FIELDS as $path) {
            $value = data_get($payload, 'order.'.$path);
            if ($value !== null) data_set($payload, 'order.'.$path, $convert($value));
        }
        $payload['currency'] = 'IRR';
        data_set($payload, 'order.currency', 'IRR');
        return $payload;
    }

    private function firstMoney(array $payload, array $paths): ?int
    {
        foreach ($paths as $path) {
            $value = data_get($payload, $path);

            if (is_numeric($value)) {
                return max((int) $value, 0);
            }
        }

        return null;
    }
}
