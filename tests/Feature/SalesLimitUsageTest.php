<?php

namespace Tests\Feature;

use App\Models\{Category, Customer, Invoice, PreinvoiceOrder, Product, ProductVariant, User, Warehouse};
use App\Services\SalesLimitUsage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

class SalesLimitUsageTest extends TestCase
{
    use RefreshDatabase;

    private int $seller;
    private int $customer;
    private int $central;
    private int $product;
    private array $rows;
    private array $settings = [
        'scope' => 'seller', 'period' => 'range', 'allocation' => 'each',
        'date_from' => '2026-12-01', 'date_to' => '2026-12-15',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(now()->setDate(2026, 12, 15)->setTime(16, 0));
        $this->seller = User::factory()->create()->id;
        $this->customer = Customer::factory()->create()->id;
        $this->central = Warehouse::firstOrCreate(['type' => 'central'], ['name' => 'مرکزی', 'is_active' => true])->id;
        $this->product = Product::withoutEvents(fn () => Product::create([
            'name' => 'گارد', 'sku' => 'QUOTA-TEST', 'price' => 100,
            'category_id' => Category::create(['name' => 'سهمیه'])->id,
        ]))->id;
        foreach ([100, 50] as $i => $stock) {
            $id = ProductVariant::withoutEvents(fn () => ProductVariant::create([
                'product_id' => $this->product, 'variant_name' => 'مدل '.$i,
                'variant_code' => 'QUOTA-'.$i, 'sell_price' => 100,
            ]))->id;
            $this->rows[] = ['product_id' => $this->product, 'variant_id' => $id,
                'key' => $this->product.':'.$id, 'stock' => $stock, 'limit' => intdiv($stock, 10)];
        }
    }

    private function order(int $quantity, array $fields = [], int $index = 0, ?int $source = null): int
    {
        $id = DB::table('preinvoice_orders')->insertGetId($fields + [
            'uuid' => (string) Str::uuid(), 'created_by' => $this->seller, 'seller_id' => null,
            'customer_id' => $this->customer, 'status' => PreinvoiceOrder::STATUS_PENDING_FINANCE,
            'customer_name' => 'فروش آزمایشی', 'customer_mobile' => '09111111111', 'customer_address' => 'تست',
            'created_at' => now(), 'stock_frozen_until' => now()->addDay(),
        ]);
        DB::table('preinvoice_order_items')->insert([
            'preinvoice_order_id' => $id, 'product_id' => $this->product, 'source_warehouse_id' => $source,
            'variant_id' => $this->rows[$index]['variant_id'], 'quantity' => $quantity,
        ]);

        return $id;
    }

    private function invoice(int $order, int $quantity, array $fields = []): int
    {
        $id = DB::table('invoices')->insertGetId($fields + [
            'uuid' => (string) Str::uuid(), 'preinvoice_order_id' => $order,
            'status' => Invoice::STATUS_PENDING_COLLECTION, 'created_at' => now(),
        ]);
        DB::table('invoice_items')->insert([
            'invoice_id' => $id, 'product_id' => $this->product,
            'variant_id' => $this->rows[0]['variant_id'], 'quantity' => $quantity,
        ]);

        return $id;
    }

    private function usage(array $settings = [], ?int $party = null, ?int $except = null, ?string $asOf = null, bool $lock = false): array
    {
        return app(SalesLimitUsage::class)->calculate($settings + $this->settings,
            ['limit' => 15, 'rows' => $this->rows], $party, $except, $asOf, $lock);
    }

    public function test_scope_period_and_party_are_independent_and_the_end_date_is_inclusive(): void
    {
        $other = User::factory()->create()->id;
        $customer = Customer::factory()->create()->id;
        $this->order(2, ['created_at' => '2026-12-01 00:00:00']);
        $this->order(3, ['created_at' => '2026-12-15 23:59:59']);
        $this->order(11, ['created_at' => '2026-11-30 23:59:59']);
        $this->order(12, ['created_at' => '2026-12-16 00:00:00']);
        $this->order(1, ['seller_id' => $other, 'customer_id' => $customer]);
        $this->assertSame(5, $this->usage([], $this->seller)['spent']);
        $this->assertSame(3, $this->usage(['period' => 'day'], $this->seller)['spent']);
        $this->assertSame(2, $this->usage(['period' => 'day'], $this->seller, null, '2026-12-01')['spent']);
        $this->assertSame(0, $this->usage(['period' => 'day'], $this->seller, null, '2026-11-30')['spent']);
        $this->assertSame(1, $this->usage(['scope' => 'customer'], $customer)['spent']);
        $this->assertSame(0, $this->usage(['scope' => 'customer'])['spent']);
        $this->assertSame(0, $this->usage(['scope' => 'document'])['spent']);
        $this->assertSame(6, $this->usage(['scope' => 'company'])['spent']);
    }

    public function test_drafts_released_expired_cancelled_online_and_showroom_orders_never_consume_the_pool(): void
    {
        $showroom = Warehouse::create(['type' => 'showroom', 'name' => 'شوروم', 'is_active' => true])->id;
        foreach (['draft', 'cancelled_by_finance', 'cancelled_by_warehouse', 'returned_to_sales', 'reservation_expired'] as $status) {
            $this->order(11, ['status' => $status]);
        }
        $this->order(12, ['stock_released_at' => now()]);
        $this->order(14, ['stock_frozen_until' => now()]);
        $this->order(15, ['external_order_id' => 123]);
        $this->order(16, [], 0, $showroom);
        $this->invoice($this->order(17), 18, ['status' => Invoice::STATUS_NOT_SHIPPED]);
        $this->invoice($this->order(19), 20, ['external_order_id' => 42]);
        $this->order(4, [], 0, $this->central);
        $this->order(3, [], 1);
        $this->assertSame(7, $this->usage([], $this->seller)['spent']);
        $this->assertSame(7, $this->usage([], $this->seller, null, '2026-12-15', true)['spent']);
    }

    public function test_actual_invoice_quantities_replace_the_order_once_and_retain_original_submission_window(): void
    {
        $order = $this->order(44, ['created_at' => '2026-11-22', 'status' => PreinvoiceOrder::STATUS_CONVERTED_TO_INVOICE]);
        foreach (['2026-11-25' => 'official', '2026-12-03' => 'official', '2026-12-14' => 'temporary_online'] as $day => $scope) {
            DB::table('preinvoice_draft_reservations')->insert([
                'preinvoice_order_id' => $order, 'token' => (string) Str::uuid(), 'product_id' => $this->product,
                'variant_id' => $this->rows[0]['variant_id'], 'created_at' => $day, 'reservation_scope' => $scope,
                'converted_at' => now(), 'released_at' => now(), 'quantity' => 44,
            ]);
        }
        $this->invoice($order, 6);
        $other = $this->order(7);
        $this->invoice($other, 2);
        $this->assertSame(8, $this->usage([], $this->seller)['spent']);
        $this->assertSame(2, $this->usage([], $this->seller, $order)['spent']);
        $this->assertSame(6, $this->usage(['period' => 'day'], $this->seller, null, '2026-12-03', true)['spent']);
        $this->assertSame(2, $this->usage(['period' => 'day'], $this->seller)['spent']);
        if (Schema::hasColumn('preinvoice_orders', 'sales_limit_submitted_at')) {
            DB::table('preinvoice_orders')->where('id', $order)->update(['sales_limit_submitted_at' => '2026-11-26']);
            $this->assertSame(2, $this->usage([], $this->seller)['spent']);
        }
    }

    public function test_shared_pool_and_individual_row_limits_do_not_transfer_excess_between_items(): void
    {
        $this->order(11);
        $this->order(1, [], 1);
        $one = $this->rows[0]['key'];
        $two = $this->rows[1]['key'];
        $each = $this->usage([], $this->seller);
        $this->assertSame(4, $each['remaining']);
        $this->assertSame(['spent' => 11, 'remaining' => 0], $each['by_key'][$one]);
        $this->assertSame(['spent' => 1, 'remaining' => 4], $each['by_key'][$two]);
        $shared = $this->usage(['allocation' => 'shared'], $this->seller);
        $this->assertSame(3, $shared['remaining']);
        $this->assertSame(3, $shared['by_key'][$one]['remaining']);
        $this->assertSame(3, $shared['by_key'][$two]['remaining']);
    }

    public function test_invoice_owner_and_customer_override_the_original_order_and_showroom_lines_stay_out(): void
    {
        $other = User::factory()->create()->id;
        $customer = Customer::factory()->create()->id;
        $showroom = Warehouse::create(['type' => 'showroom', 'name' => 'شوروم', 'is_active' => true])->id;
        $id = $this->invoice($this->order(2), 4, ['seller_id' => $other, 'customer_id' => $customer]);
        DB::table('invoice_items')->insert([
            'invoice_id' => $id, 'product_id' => $this->product, 'source_warehouse_id' => $showroom,
            'variant_id' => $this->rows[1]['variant_id'], 'quantity' => 81,
        ]);
        $this->assertSame(0, $this->usage([], $this->seller)['spent']);
        $this->assertSame(4, $this->usage([], $other)['spent']);
        $this->assertSame(0, $this->usage(['scope' => 'customer'], $this->customer)['spent']);
        $this->assertSame(4, $this->usage(['scope' => 'customer'], $customer)['spent']);
    }

    public function test_large_catalog_uses_bounded_read_only_queries(): void
    {
        $this->order(3);
        for ($i = 100000; $i < 109998; ++$i) {
            $this->rows[] = ['product_id' => $this->product, 'variant_id' => $i,
                'key' => $this->product.':'.$i, 'stock' => 100, 'limit' => 10];
        }
        DB::flushQueryLog();
        DB::enableQueryLog();
        try {
            $result = $this->usage(['allocation' => 'shared'], $this->seller);
            $queries = DB::getQueryLog();
        } finally {
            DB::disableQueryLog();
        }
        $this->assertCount(10000, $result['by_key']);
        $this->assertSame(3, $result['spent']);
        $this->assertLessThanOrEqual(5, count($queries));
        foreach ($queries as $query) {
            $this->assertMatchesRegularExpression('/^\s*(select|pragma)\b/i', $query['query']);
        }
    }
}
