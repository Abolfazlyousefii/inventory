<?php

namespace Tests\Feature;

use App\Services\TopProductsReportService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class ProductAvailabilityRankingTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(now()->setDate(2026, 12, 22)->setTime(12, 0));
        $migration = require database_path('migrations/2026_12_20_190000_create_sales_availability_days.php');
        $migration->up();
        Schema::create('preinvoice_orders', fn (Blueprint $t) => $t->id());
        Schema::create('invoices', function (Blueprint $t) {
            $t->id();
            $t->integer('customer_id');
            $t->integer('preinvoice_order_id')->nullable();
            $t->string('status');
            $t->timestamp('created_at')->nullable();
            $t->timestamp('shipped_at');
            $t->timestamp('cancelled_at')->nullable();
        });
        Schema::create('invoice_items', function (Blueprint $t) {
            $t->id();
            $t->integer('invoice_id');
            $t->integer('product_id');
            $t->integer('variant_id');
            $t->integer('quantity');
            $t->integer('price');
        });
        Schema::create('products', function (Blueprint $t) {
            $t->id();
            $t->string('name');
            $t->integer('category_id')->nullable();
            $t->string('image_path')->nullable();
            $t->boolean('is_sellable');
        });
        Schema::create('product_variants', function (Blueprint $t) {
            $t->id();
            $t->integer('product_id');
            $t->string('variant_name');
            $t->boolean('sales_enabled');
            $t->boolean('is_active');
        });
        Schema::create('warehouses', function (Blueprint $t) {
            $t->id();
            $t->string('type');
        });
        Schema::create('warehouse_stocks', function (Blueprint $t) {
            $t->id();
            $t->integer('warehouse_id');
            $t->integer('product_id');
            $t->integer('product_variant_id');
            $t->integer('quantity');
        });

        DB::table('warehouses')->insert(['id' => 1, 'type' => 'central']);
        foreach (range(1, 7) as $product) {
            DB::table('products')->insert(['id' => $product, 'name' => 'Product '.$product, 'is_sellable' => $product !== 7]);
        }
        foreach ([11 => 40, 21 => 70, 22 => 500, 23 => 1000, 31 => 20, 41 => 10, 51 => 30, 61 => 20, 71 => 50] as $variant => $quantity) {
            $product = intdiv($variant, 10);
            DB::table('product_variants')->insert(['id' => $variant, 'product_id' => $product,
                'variant_name' => 'SKU '.$variant, 'is_active' => $variant !== 23, 'sales_enabled' => $variant !== 22]);
            DB::table('warehouse_stocks')->insert(['warehouse_id' => 1, 'product_id' => $product,
                'product_variant_id' => $variant, 'quantity' => $quantity]);
        }
        for ($day = 1; $day <= 21; $day++) {
            $skus = [1 => [11], 2 => [22, 23], 4 => [41], 6 => [61], 7 => [71]];
            if ($day <= 8) {
                $skus[2][] = 21;
            }
            if ($day <= 6) {
                $skus[3] = [31];
            }
            if ($day <= 20) {
                $skus[5] = [51];
            }
            DB::table('sales_availability_days')->insert([
                'day' => sprintf('2026-12-%02d', $day), 'warehouse_id' => 1, 'samples' => str_repeat('1', 96),
                'skus' => json_encode($skus, JSON_THROW_ON_ERROR),
            ]);
        }

        $this->sale(11, 105, '2026-12-01');
        $this->sale(21, 70, '2026-12-04');
        $this->sale(21, 10, '2026-12-08', '2026-12-14', 2);
        $this->sale(31, 40, '2026-12-01');
        $this->sale(22, 500, '2026-12-14');
        $this->sale(23, 1000, '2026-12-14');
        $this->sale(71, 999, '2026-12-14');
    }

    public function test_velocity_uses_order_dates_and_matching_available_skus_instead_of_gross_volume(): void
    {
        $report = $this->report();
        $this->assertSame([2, 1, 3], array_column($report['rows'], 'product_id'));
        $this->assertSame([1, 2, 3], array_column($this->report(['metric' => 'quantity'])['rows'], 'product_id'));
        $this->assertSame([1, 2, 3], array_column($this->report(['ranking' => 'least'])['rows'], 'product_id'));
        $this->assertSame(225, $report['summary']['quantity']);
        $this->assertSame(4, $report['summary']['invoices']);
        [$fast, $slow, $unknown] = $report['rows'];
        $this->assertSame(8, $fast['available_days']);
        $this->assertSame(80, $fast['observed_quantity']);
        $this->assertEquals(10, $fast['velocity']);
        $this->assertSame(70, $fast['stock']);
        $this->assertEquals(7, $fast['coverage']);
        $this->assertSame(2, $fast['buyers']);
        $this->assertEquals(87.5, $fast['largest_share']);
        $this->assertEquals(5, $slow['velocity']);
        $this->assertEquals(8, $slow['coverage']);
        $this->assertSame([2], array_column($report['supply'], 'product_id'));
        $this->assertSame(6, $unknown['available_days']);
        $this->assertNull($unknown['velocity']);
        $this->assertNull($unknown['coverage']);
        $this->assertSame([3], array_column($report['insufficient'], 'product_id'));
        $this->assertSame([21, 11, 31], array_column($this->report(['group' => 'variant'])['rows'], 'variant_id'));
    }

    public function test_only_complete_history_with_at_least_twenty_one_available_days_marks_stagnation(): void
    {
        $report = $this->report();
        $this->assertTrue($report['history_complete']);
        $this->assertSame([6, 4], array_column($report['stagnant'], 'product_id'));
        $this->assertSame([5, 6, 4], array_column($report['unsold'], 'product_id'));
        $this->assertSame(20, $report['unsold'][0]['available_days']);
        $this->assertNull($report['unsold'][0]['coverage']);

        // Even 21 positive days cannot prove stagnation if a day in the interval went unobserved.
        DB::table('sales_availability_days')->insert([
            'day' => '2026-11-30', 'warehouse_id' => 1, 'samples' => str_repeat('1', 96), 'skus' => '{"4":[41]}',
        ]);
        DB::table('sales_availability_days')->where('day', '2026-12-08')->update(['samples' => str_repeat('0', 96)]);
        $partial = $this->report(['from' => '2026-11-30']);
        $this->assertFalse($partial['history_complete']);
        $this->assertSame(21, $partial['observed_days']);
        $this->assertSame(21, collect($partial['unsold'])->firstWhere('product_id', 4)['available_days']);
        $this->assertSame([], $partial['stagnant']);
        $fast = $partial['rows'][0];
        $this->assertSame(7, $fast['available_days']);
        $this->assertSame(70, $fast['observed_quantity']);
        $this->assertSame(80, $fast['quantity']);
        $this->assertEquals(10, $fast['velocity']);
    }

    public function test_previous_period_has_the_same_elapsed_length_and_excludes_disabled_skus(): void
    {
        $this->sale(21, 1000, '2026-11-09');
        $this->sale(21, 1, '2026-11-10');
        $this->sale(21, 3, '2026-11-30');
        $this->sale(22, 600, '2026-11-30');
        $row = $this->report()['rows'][0];
        $this->assertSame(2, $row['product_id']);
        $this->assertSame(4, $row['previous_quantity']);
        $this->assertSame(80, $row['quantity']);
    }

    public function test_an_order_without_matching_stock_evidence_is_not_classified_as_slow_or_fast(): void
    {
        $this->sale(21, 5, '2026-12-12');
        $report = $this->report();
        $row = collect($report['rows'])->firstWhere('product_id', 2);
        $this->assertSame(85, $row['quantity']);
        $this->assertNull($row['velocity']);
        $this->assertNull($row['coverage']);
        $this->assertSame([2, 3], array_column($report['insufficient'], 'product_id'));
        $this->assertSame([], $report['supply']);
    }

    public function test_missing_order_date_does_not_manufacture_a_zero_velocity(): void
    {
        $this->sale(61, 20, null, '2026-12-15');
        $row = collect($this->report()['rows'])->firstWhere('product_id', 6);
        $this->assertSame(20, $row['quantity']);
        $this->assertNull($row['velocity']);
    }

    public function test_today_is_part_of_shipped_volume_but_cannot_distort_the_last_complete_day_of_velocity(): void
    {
        $this->sale(11, 900, '2026-12-22');
        $report = $this->report(['to' => '2026-12-31']);
        $row = collect($report['rows'])->firstWhere('product_id', 1);
        $this->assertSame('2026-12-21', $report['through']);
        $this->assertSame(1005, $row['quantity']);
        $this->assertSame(105, $row['observed_quantity']);
        $this->assertEquals(5, $row['velocity']);
    }

    public function test_stock_is_known_but_velocity_is_unknown_for_an_unobserved_warehouse_combination(): void
    {
        Schema::table('invoice_items', fn (Blueprint $t) => $t->integer('source_warehouse_id')->nullable());
        DB::table('warehouses')->insert(['id' => 2, 'type' => 'showroom']);
        DB::table('warehouse_stocks')->insert([
            'warehouse_id' => 2, 'product_id' => 2, 'product_variant_id' => 21, 'quantity' => 3,
        ]);
        DB::table('invoice_items')->where('quantity', 10)->update(['source_warehouse_id' => 2]);
        $all = collect($this->report()['rows'])->firstWhere('product_id', 2);
        $this->assertSame(73, $all['stock']);
        $this->assertSame(80, $all['quantity']);
        $this->assertNull($all['velocity']);
        $this->assertNull($all['coverage']);
        $central = collect($this->report(['warehouse' => 'central'])['rows'])->firstWhere('product_id', 2);
        $this->assertSame(70, $central['stock']);
        $this->assertSame(70, $central['observed_quantity']);
        $this->assertEquals(8.75, $central['velocity']);
        $showroom = $this->report(['warehouse' => 'showroom'])['rows'][0];
        $this->assertSame(3, $showroom['stock']);
        $this->assertSame(10, $showroom['quantity']);
        $this->assertNull($showroom['velocity']);
    }

    private function report(array $filters = []): array
    {
        return app(TopProductsReportService::class)->report($filters + [
            'from' => '2026-12-01', 'to' => '2026-12-21', 'group' => 'product', 'metric' => 'velocity',
        ]);
    }

    private function sale(int $variant, int $quantity, ?string $date, ?string $shipped = null, int $customer = 1): void
    {
        $id = DB::table('invoices')->insertGetId([
            'customer_id' => $customer, 'status' => 'shipped',
            'created_at' => $date ? $date.' 08:00:00' : null,
            'shipped_at' => ($shipped ?? $date).' 16:00:00',
        ]);
        DB::table('invoice_items')->insert([
            'invoice_id' => $id, 'product_id' => intdiv($variant, 10), 'variant_id' => $variant,
            'quantity' => $quantity, 'price' => 1000,
        ]);
    }
}
