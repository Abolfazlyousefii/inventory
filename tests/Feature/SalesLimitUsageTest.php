<?php

namespace Tests\Feature;

use App\Models\{Category, Customer, Invoice, PreinvoiceOrder, Product, ProductVariant, User, Warehouse};
use App\Services\SalesLimitUsage;
use App\Services\WeeklySalesQuotaPeriod;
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

    private function weeklySettings(): array
    {
        return [
            'level' => WeeklySalesQuotaPeriod::LEVEL, 'scope' => 'customer', 'period' => 'week',
            'date_from' => null, 'date_to' => null,
            'period_starts_at' => '2026-12-12 10:45:43', 'period_ends_at' => '2026-12-19 00:00:00',
        ];
    }

    private function reserve(int $order, int $quantity, array $fields = [], int $index = 0): void
    {
        DB::table('preinvoice_draft_reservations')->insert($fields + [
            'preinvoice_order_id' => $order, 'token' => (string) Str::uuid(), 'product_id' => $this->product,
            'variant_id' => $this->rows[$index]['variant_id'], 'quantity' => $quantity,
            'reservation_scope' => 'official', 'created_at' => now(), 'expires_at' => now()->addDay(),
        ]);
    }

    public function test_weekly_usage_combines_sellers_by_customer_and_variant_before_evaluating_both_caps(): void
    {
        $weekly = $this->weeklySettings();
        $this->reserve($this->order(20), 20);
        $second = $this->order(10, ['created_by' => User::factory()->create()->id], 0, $this->central);
        $this->reserve($second, 10, ['source_warehouse_id' => $this->central]);
        $this->reserve($this->order(8, [], 1), 8, [], 1);
        $this->reserve($this->order(11, ['customer_id' => Customer::factory()->create()->id]), 11);

        foreach ([false, true] as $lock) {
            $usage = $this->usage($weekly, $this->customer, lock: $lock);
            $used = $usage['by_key'][$this->rows[0]['key']]['spent'];
            $this->assertSame(30, $used);
            $this->assertSame(8, $usage['by_key'][$this->rows[1]['key']]['spent']);
            $this->assertSame('approval_required', WeeklySalesQuotaPeriod::evaluate(100, $used, 20, 70)['result']);
            $this->assertSame('absolute_limit', WeeklySalesQuotaPeriod::evaluate(100, $used, 25, 70)['result']);
            $except = $this->usage($weekly, $this->customer, $second, lock: $lock);
            $this->assertSame(20, $except['by_key'][$this->rows[0]['key']]['spent']);
        }
    }

    public function test_weekly_usage_uses_exact_shortened_start_and_exclusive_end_and_counts_converted_sales_once(): void
    {
        $weekly = $this->weeklySettings();
        $this->reserve($this->order(40, ['sales_limit_submitted_at' => '2026-12-12 10:45:42']), 40);
        $converted = $this->order(19, ['sales_limit_submitted_at' => $weekly['period_starts_at']]);
        $this->reserve($converted, 19);
        $this->invoice($converted, 7, ['created_at' => '2026-12-19 11:00:00']);
        $this->reserve($this->order(4, ['sales_limit_submitted_at' => '2026-12-18 23:59:59']), 4);
        $this->invoice($this->order(26, ['sales_limit_submitted_at' => $weekly['period_ends_at']]), 26);
        $this->invoice($this->order(24), 24, ['cancelled_at' => now()]);
        $this->assertSame(11, $this->usage($weekly, $this->customer)['spent']);
        $this->assertSame(11, $this->usage($weekly, $this->customer, lock: true)['spent']);
    }

    public function test_weekly_pending_orders_require_a_live_official_reservation_for_the_matching_central_variant(): void
    {
        $weekly = $this->weeklySettings();
        $showroom = Warehouse::create(['type' => 'showroom', 'name' => 'شوروم', 'is_active' => true])->id;
        $this->order(12);
        $this->reserve($this->order(9), 9, [], 1);
        foreach ([
            ['reservation_scope' => 'temporary_online'], ['released_at' => now()], ['expires_at' => now()],
            ['converted_at' => now()], ['source_warehouse_id' => $showroom], ['quantity' => 0],
        ] as $fields) {
            $this->reserve($this->order(12), 12, $fields);
        }
        $this->reserve($this->order(14, ['external_order_id' => 123]), 14);
        $this->reserve($this->order(4), 4, ['expires_at' => null]);
        $this->assertSame(4, $this->usage($weekly, $this->customer)['spent']);
        $this->assertSame(4, $this->usage($weekly, $this->customer, lock: true)['spent']);
    }

    public function test_missing_weekly_period_must_not_silently_report_zero_usage(): void
    {
        $weekly = $this->weeklySettings();
        unset($weekly['period_starts_at']);
        $this->expectException(\Illuminate\Validation\ValidationException::class);
        $this->usage($weekly, $this->customer);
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
