<?php

namespace Tests\Feature;

use App\Services\SalesAvailabilityHistory;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class SalesAvailabilityHistoryTest extends TestCase
{
    private SalesAvailabilityHistory $history;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(now()->setDate(2026, 12, 20)->setTime(12, 0));
        $this->history = app(SalesAvailabilityHistory::class);
        $migration = require database_path('migrations/2026_12_20_190000_create_sales_availability_days.php');
        $migration->up();
    }

    public function test_recording_uses_free_stock_and_enabled_skus_once_per_slot_without_double_counting_the_parent(): void
    {
        $this->catalog();
        $this->artisan('sales-availability:capture')->assertSuccessful();
        $this->assertSame(0, $this->history->capture());
        $this->assertDatabaseCount('sales_availability_days', 2);
        $row = DB::table('sales_availability_days')->where('warehouse_id', 1)->first();
        $this->assertSame([1 => [11], 4 => [0]], json_decode($row->skus, true));
        $this->assertSame(1, substr_count($row->samples, '1'));
        $this->assertSame([1 => [12]], json_decode(DB::table('sales_availability_days')
            ->where('warehouse_id', 2)->value('skus'), true));

        DB::table('warehouse_stocks')->where('product_variant_id', 11)->update(['quantity' => 0]);
        DB::table('warehouse_stocks')->where('product_variant_id', 12)->update(['quantity' => 2]);
        DB::table('bundle_component_allocations')->update(['remaining' => 2]);
        $this->travel(15)->minutes();
        $this->assertSame(2, $this->history->capture());
        $row = DB::table('sales_availability_days')->where('warehouse_id', 1)->first();
        $this->assertSame([1 => [11, 12], 4 => [0], 3 => [31]], json_decode($row->skus, true));
        $this->assertSame(2, substr_count($row->samples, '1'));
        $this->assertSame([], $this->history->days('2026-12-20', '2026-12-20', [1], 'variant')['observed']);

        $this->travel(1)->days();
        DB::table('inventory_count_freezes')->insert(['id' => 1, 'enabled' => 1, 'all_products' => 1]);
        $this->history->capture();
        $this->assertDatabaseHas('sales_availability_days', ['day' => '2026-12-21', 'warehouse_id' => 1, 'skus' => '[]']);
        $this->assertDatabaseHas('sales_availability_days', ['day' => '2026-12-21', 'warehouse_id' => 2, 'skus' => '{"1":[12]}']);
    }

    public function test_combines_only_well_observed_days_and_counts_an_available_product_once_across_sources_and_variants(): void
    {
        $this->sample(1, 16, [1 => [11, 12]], [0, 20, 21, 22]);
        $this->sample(2, 16, [1 => [11], 3 => [33]]);
        $this->sample(1, 17, [1 => [12]]);
        $this->sample(2, 17, []);
        $this->sample(1, 18, [1 => [11]]);
        $this->sample(2, 18, [1 => [11]], [20, 21, 22, 23]);
        $this->sample(1, 19, [1 => [11]]);
        $this->sample(1, 20, [1 => [11]]);
        $this->sample(2, 20, [1 => [11]]);
        $report = $this->history->days('2026-12-16', '2026-12-31', [1, 2], 'product');
        $this->assertFalse($report['covered']);
        $this->assertSame('2026-12-19', $report['through']);
        $this->assertSame('2026-12-16', $report['start']);
        $this->assertSame(['2026-12-16' => true, '2026-12-17' => true], $report['observed']);
        $this->assertSame(['1:0' => 2, '3:0' => 1], $report['counts']);
        $this->assertSame(['2026-12-16' => true], $report['dates']['3:0']);
        $all = $this->history->days('2026-12-16', '2026-12-17', [1, 2], 'variant');
        $this->assertTrue($all['covered']);
        $this->assertSame(['1:11' => 1, '1:12' => 2, '3:33' => 1], $all['counts']);
        $filtered = $this->history->days('2026-12-16', '2026-12-17', [1, 2], 'product', ['1:11' => true]);
        $this->assertSame(['1:0' => 1], $filtered['counts']);
        $central = $this->history->days('2026-12-16', '2026-12-31', [1], 'product');
        $this->assertTrue($central['covered']);
        $this->assertSame(['1:0' => 4], $central['counts']);
    }

    public function test_sparse_snapshots_and_unknown_history_never_imply_a_day_of_availability(): void
    {
        $this->sample(1, 17, [1 => [11]], [5, 10, 15, 20, 25]);
        $this->sample(1, 18, [1 => [11]], [0, 1]);
        $this->sample(1, 19, [1 => [11]], [94, 95]);
        $this->assertSame([], $this->history->days('2026-12-16', '2026-12-19', [1], 'variant')['observed']);
        Schema::drop('sales_availability_days');
        $report = $this->history->days('2026-12-01', '2026-12-20', [1], 'variant');
        $this->assertFalse($report['covered']);
        $this->assertNull($report['start']);
        $this->assertSame([], $report['counts']);
        $this->assertSame(0, $this->history->capture());
    }

    private function sample(int $warehouse, int $day, array $skus, array $missed = []): void
    {
        $samples = str_repeat('1', 96);
        foreach ($missed as $slot) {
            $samples[$slot] = '0';
        }
        DB::table('sales_availability_days')->insert([
            'warehouse_id' => $warehouse, 'day' => '2026-12-'.$day, 'samples' => $samples,
            'skus' => json_encode($skus, JSON_THROW_ON_ERROR),
        ]);
    }

    private function catalog(): void
    {
        foreach ([
            'warehouses' => ['type', 'is_active', 'parent_id'],
            'products' => ['is_sellable', 'is_bundle', 'bundle_stock_mode'],
            'product_variants' => ['product_id', 'is_active', 'sales_enabled'],
            'warehouse_stocks' => ['warehouse_id', 'product_id', 'product_variant_id', 'quantity'],
            'product_bundle_components' => ['bundle_variant_id', 'component_variant_id', 'quantity'],
            'bundle_component_allocations' => ['bundle_variant_id', 'component_variant_id', 'remaining'],
            'inventory_count_freezes' => ['enabled', 'all_products'],
        ] as $table => $columns) {
            Schema::create($table, function (Blueprint $t) use ($columns) {
                $t->id();
                foreach ($columns as $column) {
                    if (in_array($column, ['type', 'bundle_stock_mode'])) {
                        $t->string($column)->nullable();
                    } else {
                        $t->integer($column)->nullable();
                    }
                }
            });
        }
        foreach (['central', 'showroom', 'return'] as $type) {
            DB::table('warehouses')->insert(['type' => $type, 'is_active' => true]);
        }
        foreach ([1, 2, 3, 4] as $id) {
            DB::table('products')->insert(['id' => $id, 'is_sellable' => $id !== 2,
                'is_bundle' => $id === 3, 'bundle_stock_mode' => $id === 3 ? 'automatic' : null]);
        }
        foreach ([11, 12, 13, 14, 21, 31] as $variant) {
            DB::table('product_variants')->insert(['id' => $variant, 'product_id' => intdiv($variant, 10),
                'is_active' => $variant !== 13, 'sales_enabled' => $variant !== 14]);
        }
        foreach ([[1, 1, null, 8], [1, 1, 11, 5], [1, 1, 12, 0], [1, 1, 13, 2], [1, 1, 14, 1],
            [1, 2, 21, 10], [1, 3, 31, 100], [1, 4, null, 7], [2, 1, 12, 5]] as $line) {
            DB::table('warehouse_stocks')->insert(array_combine(['warehouse_id', 'product_id', 'product_variant_id', 'quantity'], $line));
        }
        $recipe = ['bundle_variant_id' => 31, 'component_variant_id' => 11];
        DB::table('product_bundle_components')->insert($recipe + ['quantity' => 2]);
        DB::table('bundle_component_allocations')->insert($recipe + ['remaining' => 1]);
    }
}
