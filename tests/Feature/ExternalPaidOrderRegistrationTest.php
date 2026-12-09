<?php

use App\Models\Category;
use App\Models\City;
use App\Models\Customer;
use App\Models\CustomerLedger;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Province;
use App\Models\WarehouseStock;
use App\Services\WarehouseStockService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    config(['services.external_sync.token' => 'shared-secret']);
    Http::fake();
    // The recovered baseline predates the production bundle snapshot column.
    if (!\Illuminate\Support\Facades\Schema::hasColumn('invoice_items', 'bundle_components_snapshot')) {
        \Illuminate\Support\Facades\Schema::table('invoice_items', fn ($table) => $table->json('bundle_components_snapshot')->nullable());
    }
});

function externalPaidOrderCatalog(int $stock = 10): array
{
    $category = Category::query()->create(['name' => 'لوازم جانبی']);
    $product = Product::query()->create([
        'category_id' => $category->id,
        'name' => 'قاب گوشی',
        'sku' => 'CASE-100',
        'price' => 100_000,
        'stock' => $stock,
        'external_id' => '700',
    ]);
    $variant = ProductVariant::query()->create([
        'product_id' => $product->id,
        'variant_name' => 'iPhone 16',
        'variety_name' => 'مشکی',
        'variant_code' => 'CASE-100-BLK',
        'variety_id' => 9001,
        'sell_price' => 100_000,
        'stock' => $stock,
        'is_active' => true,
        'sales_enabled' => true,
    ]);
    $warehouseId = WarehouseStockService::centralWarehouseId();
    WarehouseStock::query()->create([
        'warehouse_id' => $warehouseId,
        'product_id' => $product->id,
        'product_variant_id' => $variant->id,
        'quantity' => $stock,
    ]);

    return [$product, $variant, $warehouseId];
}

function externalPaidOrderPayload(array $overrides = []): array
{
    $province = Province::query()->firstOrCreate(['name' => 'تهران']);
    $city = City::query()->firstOrCreate([
        'province_id' => $province->id,
        'name' => 'تهران',
    ]);

    return array_replace_recursive([
        'event' => 'order.paid',
        'currency' => 'IRR',
        'crm_order_id' => '4242',
        'occurred_at' => '2026-07-27T12:30:00+03:30',
        'user' => [
            'id' => 81,
            'site_user_id' => 81,
            'first_name' => 'علی',
            'last_name' => 'رضایی',
            'name' => 'علی رضایی',
            'mobile' => '09121234567',
            'password_hash' => 'must-not-be-stored',
        ],
        'shipping_address' => [
            'name' => 'علی رضایی',
            'mobile' => '09121234567',
            'province_id' => $province->id,
            'province' => ['id' => $province->id, 'name' => 'تهران'],
            'city_id' => $city->id,
            'city' => ['id' => $city->id, 'name' => 'تهران'],
            'postal_code' => '1234567890',
            'address' => 'تهران، خیابان مثال، پلاک ۱',
        ],
        'order' => [
            'id' => 4242,
            'shipping_price' => 20_000,
            'total' => 210_000,
            'transactions' => [
                ['id' => 501, 'tracking_code' => 'TRACK-501'],
            ],
        ],
        'items' => [
            [
                'id' => 301,
                'product_id' => 700,
                'quantity' => 2,
                'price' => 100_000,
                'line_total' => 200_000,
                'discount_amount' => 10_000,
                'product' => ['id' => 700, 'name' => 'قاب گوشی'],
                'price_variant' => [
                    'id' => 9001,
                    'variant_name' => 'iPhone 16',
                    'variety_name' => 'مشکی',
                ],
            ],
        ],
    ], $overrides);
}

function externalPaidOrderAccount(int $allocation, ?int $newReceipt = null, int $opening = 0): Customer
{
    $customer = Customer::query()->create(['site_customer_id' => 81, 'first_name' => 'Test', 'mobile' => '09121234567', 'opening_balance' => $opening,
        'address' => 'Existing account address', 'last_crm_payload' => ['source' => 'existing']]);
    CustomerLedger::create(['customer_id' => $customer->id, 'type' => 'debit', 'amount' => $allocation,
        'reference_type' => CustomerLedger::SITE_ACCOUNT_ALLOCATION, 'reference_id' => 4242]);
    if ($newReceipt !== null) CustomerLedger::create(['customer_id' => $customer->id, 'type' => 'credit', 'amount' => $newReceipt,
        'reference_type' => 'App\\Models\\Transaction', 'reference_id' => 501]);
    return $customer;
}

it('converts default site toman consistently to rial and does not reconvert duplicate imports', function (): void {
    externalPaidOrderCatalog();
    $payload = externalPaidOrderPayload();
    unset($payload['currency']);
    externalPaidOrderAccount(2_100_000, 2_100_000);
    $this->withHeader('X-CRM-Token', 'shared-secret')->postJson('/api/external/orders', $payload)->assertCreated();
    $invoice = Invoice::with(['items', 'payments'])->sole();
    expect($invoice->total)->toBe(2_100_000)
        ->and($invoice->subtotal)->toBe(2_000_000)
        ->and($invoice->shipping_price)->toBe(200_000)
        ->and($invoice->items->sole()->price)->toBe(1_000_000)
        ->and($invoice->items->sole()->line_discount_amount)->toBe(100_000)
        ->and($invoice->payments)->toHaveCount(0)
        ->and($invoice->site_account_allocation)->toBe(2_100_000);
    expect((int) \App\Models\CustomerLedger::effectiveForBalance()->where('type', 'debit')->sum('amount'))->toBe(2_100_000);
    expect((int) \App\Models\CustomerLedger::where('type', 'credit')->sum('amount'))->toBe(2_100_000);
    $this->postJson('/api/external/orders', $payload)->assertOk()->assertJsonPath('created', false);
    expect(Invoice::count())->toBe(1);
    expect($invoice->fresh()->total)->toBe(2_100_000);
});

it('rejects conflicting currency and monetary overflow without importing any financial rows', function (): void {
    externalPaidOrderCatalog();
    $payload = externalPaidOrderPayload(['currency' => 'IRT', 'order' => ['currency' => 'IRR']]);
    $this->withHeader('X-CRM-Token', 'shared-secret')->postJson('/api/external/orders', $payload)->assertUnprocessable()->assertJsonValidationErrors('currency');
    unset($payload['order']['currency']);
    $payload['items'][0]['price'] = 1_000_000_000_000_000;
    $this->postJson('/api/external/orders', $payload)->assertUnprocessable();
    expect(Invoice::count())->toBe(0);
    expect(\App\Models\CustomerLedger::count())->toBe(0);
});

it('records ten million site tomans as one hundred million rials', function (): void {
    externalPaidOrderCatalog();
    $payload = externalPaidOrderPayload();
    unset($payload['currency']);
    $payload['items'][0]['quantity'] = 1;
    $payload['items'][0]['price'] = 10_000_000;
    $payload['items'][0]['discount_amount'] = 0;
    $payload['items'][0]['line_total'] = 10_000_000;
    $payload['order']['shipping_price'] = 0;
    $payload['order']['total'] = 10_000_000;
    externalPaidOrderAccount(100_000_000, 1_600_000, -98_400_000);
    $this->withHeader('X-CRM-Token', 'shared-secret')->postJson('/api/external/orders', $payload)->assertCreated();
    $invoice = Invoice::with('payments')->sole();
    expect($invoice->total)->toBe(100_000_000)
        ->and($invoice->payments)->toHaveCount(0);
    expect((int) CustomerLedger::where('type', 'credit')->sum('amount'))->toBe(1_600_000);
    expect($invoice->customer->balance)->toBe(0);
});

it('accepts an explicit nested toman currency and keeps invoice-wide discounts and shipping in rial', function (): void {
    externalPaidOrderCatalog();
    $payload = externalPaidOrderPayload(['order' => ['currency' => 'IRT', 'total' => 200_000]]);
    externalPaidOrderAccount(2_000_000, null, -2_000_000);
    unset($payload['currency']);
    $this->withHeader('X-CRM-Token', 'shared-secret')->postJson('/api/external/orders', $payload)->assertCreated();
    $invoice = Invoice::sole();
    expect($invoice->total)->toBe(2_000_000)
        ->and($invoice->invoice_discount_amount)->toBe(100_000)
        ->and($invoice->product_discount_amount)->toBe(100_000)
        ->and($invoice->shipping_price)->toBe(200_000);
});

it('registers a paid store order with its variant in collecting status', function (): void {
    [$product, $variant, $warehouseId] = externalPaidOrderCatalog();
    externalPaidOrderAccount(210_000, 210_000);

    $response = $this->withHeaders([
        'Authorization' => 'Bearer shared-secret',
        'X-CRM-Token' => 'shared-secret',
    ])->postJson('/api/external/orders', externalPaidOrderPayload());

    $response->assertCreated()
        ->assertJsonPath('created', true)
        ->assertJsonPath('crm_order_id', '4242')
        ->assertJsonPath('status', Invoice::STATUS_COLLECTING);

    $invoice = Invoice::query()->with(['items', 'payments'])->sole();
    $item = $invoice->items->sole();

    expect($invoice->external_order_id)->toBe(4242)
        ->and($invoice->status)->toBe(Invoice::STATUS_COLLECTING)
        ->and($invoice->collection_started_at)->not->toBeNull()
        ->and($invoice->warehouse_received_at)->not->toBeNull()
        ->and($invoice->subtotal)->toBe(200_000)
        ->and($invoice->product_discount_amount)->toBe(10_000)
        ->and($invoice->shipping_price)->toBe(20_000)
        ->and($invoice->total)->toBe(210_000)
        ->and($item->product_id)->toBe($product->id)
        ->and($item->variant_id)->toBe($variant->id)
        ->and($item->quantity)->toBe(2)
        ->and($item->price)->toBe(100_000)
        ->and($item->line_discount_amount)->toBe(10_000)
        ->and($item->line_total)->toBe(190_000)
        ->and($invoice->payments)->toHaveCount(0)
        ->and($invoice->site_account_allocation)->toBe(210_000);

    $customer = Customer::query()->sole();
    expect((int) $customer->site_customer_id)->toBe(81)
        ->and($customer->mobile)->toBe('09121234567')
        ->and($customer->address)->toBe('Existing account address')
        ->and($customer->last_crm_payload)->not->toHaveKey('password_hash')
        ->and($invoice->customer_address)->toBe('تهران، خیابان مثال، پلاک ۱')
        ->and($customer->balance)->toBe(0);

    expect(
        WarehouseStock::query()
            ->where('warehouse_id', $warehouseId)
            ->where('product_variant_id', $variant->id)
            ->value('quantity')
    )->toBe(8)
        ->and($variant->fresh()->stock)->toBe(8)
        ->and($product->fresh()->stock)->toBe(8);
});

it('is idempotent and does not consume stock or create payments twice', function (): void {
    [, $variant, $warehouseId] = externalPaidOrderCatalog();
    $payload = externalPaidOrderPayload();
    externalPaidOrderAccount(210_000, null, -210_000);

    $this->withHeader('X-CRM-Token', 'shared-secret')
        ->postJson('/api/external/orders', $payload)
        ->assertCreated();

    $this->withHeader('X-CRM-Token', 'shared-secret')
        ->postJson('/api/external/orders', $payload)
        ->assertOk()
        ->assertJsonPath('created', false);

    $movement=\App\Models\StockMovement::sole();
    expect((int)$movement->stock_before)->toBe(10)
        ->and((int)$movement->stock_after)->toBe(8)
        ->and((int)$movement->product_variant_id)->toBe($variant->id)
        ->and((int)$movement->warehouse_id)->toBe($warehouseId)
        ->and(Invoice::first()->stock_deduction_status)->toBe(Invoice::STOCK_DEDUCTED);

    expect(Invoice::query()->count())->toBe(1)
        ->and(InvoiceItem::query()->count())->toBe(1)
        ->and(Invoice::query()->firstOrFail()->payments()->count())->toBe(0)
        ->and(
            WarehouseStock::query()
                ->where('warehouse_id', $warehouseId)
                ->where('product_variant_id', $variant->id)
                ->value('quantity')
        )->toBe(8);
});

it('rolls the whole import back when the store variant cannot be resolved', function (): void {
    [, $variant, $warehouseId] = externalPaidOrderCatalog();
    $payload = externalPaidOrderPayload([
        'items' => [
            [
                'price_variant' => ['id' => 999999],
            ],
        ],
    ]);

    $this->withHeader('X-CRM-Token', 'shared-secret')
        ->postJson('/api/external/orders', $payload)
        ->assertUnprocessable()
        ->assertJsonValidationErrors('items.0.price_variant');

    expect(Invoice::query()->count())->toBe(0)
        ->and(Customer::query()->count())->toBe(0)
        ->and(
            WarehouseStock::query()
                ->where('warehouse_id', $warehouseId)
                ->where('product_variant_id', $variant->id)
                ->value('quantity')
        )->toBe(10);
});

it('rolls the whole import back when variant stock is insufficient', function (): void {
    [, $variant, $warehouseId] = externalPaidOrderCatalog(1);
    externalPaidOrderAccount(210_000, 210_000);
    $before = CustomerLedger::orderBy('id')->get()->toJson();

    $this->withHeader('X-CRM-Token', 'shared-secret')
        ->postJson('/api/external/orders', externalPaidOrderPayload())
        ->assertUnprocessable();
    expect(CustomerLedger::orderBy('id')->get()->toJson())->toBe($before);

    expect(Invoice::query()->count())->toBe(0)
        ->and(Customer::query()->count())->toBe(1)
        ->and(
            WarehouseStock::query()
                ->where('warehouse_id', $warehouseId)
                ->where('product_variant_id', $variant->id)
                ->value('quantity')
        )->toBe(1);
});

it('rejects paid order requests with an invalid token', function (): void {
    externalPaidOrderCatalog();

    $this->withHeader('X-CRM-Token', 'wrong-token')
        ->postJson('/api/external/orders', externalPaidOrderPayload())
        ->assertUnauthorized();

    expect(Invoice::query()->count())->toBe(0);
});


it('rejects an ambiguous paid order without an account allocation before stock is consumed', function (): void {
    [, $variant, $warehouseId] = externalPaidOrderCatalog();
    Customer::query()->create(['site_customer_id' => 81, 'first_name' => 'Test', 'mobile' => '09121234567']);
    $this->withHeader('X-CRM-Token', 'shared-secret')->postJson('/api/external/orders', externalPaidOrderPayload())
        ->assertUnprocessable()->assertJsonValidationErrors('order.financial');
    expect(Invoice::count())->toBe(0)->and(CustomerLedger::count())->toBe(0);
    expect(WarehouseStock::where('warehouse_id', $warehouseId)->where('product_variant_id', $variant->id)->value('quantity'))->toBe(10);
});


it('uses existing account credit and preserves only the actual new gateway receipt in a mixed order', function (): void {
    externalPaidOrderCatalog();
    $customer = externalPaidOrderAccount(210_000, 60_000, -150_000);
    $payload = externalPaidOrderPayload();
    expect($customer->fresh()->balance)->toBe(0);

    $this->withHeader('X-CRM-Token', 'shared-secret')->postJson('/api/external/orders', $payload)->assertCreated();
    $invoice = Invoice::sole();
    expect($invoice->site_account_allocation)->toBe(210_000)
        ->and($invoice->settled_amount)->toBe(210_000)
        ->and($invoice->payments()->count())->toBe(0)
        ->and($customer->fresh()->balance)->toBe(0);

    $this->postJson('/api/external/orders', $payload)->assertOk()->assertJsonPath('created', false);
    expect(CustomerLedger::where('type', 'credit')->sum('amount'))->toEqual(60_000)
        ->and(CustomerLedger::where('reference_type', 'App\\Models\\Transaction')->count())->toBe(1)
        ->and(CustomerLedger::effectiveForBalance()->where('type', 'debit')->sum('amount'))->toEqual(210_000);

    // The previous order's receipt/allocation cannot authorize a different order.
    $payload['crm_order_id'] = 4243;
    $payload['order']['id'] = 4243;
    $this->postJson('/api/external/orders', $payload)->assertUnprocessable()->assertJsonValidationErrors('order.financial');
    expect(Invoice::count())->toBe(1)->and($customer->fresh()->balance)->toBe(0);
});

it('imports credit-only purchases without creating any new receipt', function (): void {
    externalPaidOrderCatalog();
    $customer = externalPaidOrderAccount(210_000, null, -210_000);
    $this->withHeader('X-CRM-Token', 'shared-secret')->postJson('/api/external/orders', externalPaidOrderPayload())->assertCreated();
    $invoice = Invoice::sole();
    expect($invoice->payments()->count())->toBe(0)
        ->and($invoice->settled_amount)->toBe(210_000)
        ->and(CustomerLedger::where('type', 'credit')->count())->toBe(0)
        ->and($customer->fresh()->balance)->toBe(0);
});

it('rejects a mismatched or duplicate account allocation without creating an invoice', function (): void {
    [, $variant] = externalPaidOrderCatalog();
    $customer = externalPaidOrderAccount(21_000, 210_000);
    $payload = externalPaidOrderPayload();
    $before = CustomerLedger::orderBy('id')->get()->toJson();
    $this->withHeader('X-CRM-Token', 'shared-secret')->postJson('/api/external/orders', $payload)
        ->assertUnprocessable()->assertJsonValidationErrors('order.financial');
    expect(CustomerLedger::orderBy('id')->get()->toJson())->toBe($before);

    CustomerLedger::create(['customer_id' => $customer->id, 'type' => 'debit', 'amount' => 210_000,
        'reference_type' => CustomerLedger::SITE_ACCOUNT_ALLOCATION, 'reference_id' => 4242]);
    $before = CustomerLedger::orderBy('id')->get()->toJson();
    $this->postJson('/api/external/orders', $payload)->assertUnprocessable()->assertJsonValidationErrors('order.financial');
    expect(Invoice::count())->toBe(0)
        ->and(CustomerLedger::orderBy('id')->get()->toJson())->toBe($before)
        ->and((int) $variant->fresh()->stock)->toBe(10);
});

it('rejects legacy order debit alongside a new allocation and leaves historical evidence untouched', function (): void {
    externalPaidOrderCatalog();
    $customer = externalPaidOrderAccount(210_000, 210_000);
    CustomerLedger::create(['customer_id' => $customer->id, 'type' => 'debit', 'amount' => 210_000,
        'reference_type' => 'App\\Models\\Order', 'reference_id' => 4242]);
    $before = CustomerLedger::orderBy('id')->get()->toJson();
    $this->withHeader('X-CRM-Token', 'shared-secret')->postJson('/api/external/orders', externalPaidOrderPayload())
        ->assertUnprocessable()->assertJsonValidationErrors('order.financial');
    expect(Invoice::count())->toBe(0)->and(CustomerLedger::orderBy('id')->get()->toJson())->toBe($before);
});

it('rejects an account allocation belonging to another customer', function (): void {
    externalPaidOrderCatalog();
    externalPaidOrderAccount(210_000, 210_000);
    $other = Customer::create(['first_name' => 'Other', 'mobile' => '09120000028']);
    CustomerLedger::where('reference_type', CustomerLedger::SITE_ACCOUNT_ALLOCATION)->update(['customer_id' => $other->id]);
    $before = CustomerLedger::orderBy('id')->get()->toJson();
    $this->withHeader('X-CRM-Token', 'shared-secret')->postJson('/api/external/orders', externalPaidOrderPayload())
        ->assertUnprocessable()->assertJsonValidationErrors('order.financial');
    expect(Invoice::count())->toBe(0)->and(CustomerLedger::orderBy('id')->get()->toJson())->toBe($before);
});
