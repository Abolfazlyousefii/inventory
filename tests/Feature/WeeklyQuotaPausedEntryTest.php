<?php

namespace Tests\Feature;

use App\Models\{User, WarehouseSalesLimitRule};
use App\Services\{ProductSalesStatusService, SalesLimitUsage, WarehouseSalesLimits, WarehouseStockService, WeeklySalesQuotaPeriod};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\{DB, Http};
use Illuminate\Support\Str;
use Tests\TestCase;

require_once __DIR__.'/../Support/LargePayloadFixtures.php';

final class WeeklyQuotaPausedEntryTest extends TestCase
{
    use RefreshDatabase;

    private WarehouseSalesLimits $limits;
    private WeeklySalesQuotaPeriod $periods;
    private User $actor;
    private int $central;
    private int $product;
    private int $variant;

    protected function setUp(): void
    {
        parent::setUp();
        Http::fake();
        config(['services.request_driven_site_stock' => false, 'app.timezone' => 'Asia/Tehran']);
        $this->travelTo(now()->setDate(2026, 12, 27)->setTime(10, 0));
        $this->actor = User::factory()->create();
        $row = largePayloadProducts(1)[0];
        $this->central = WarehouseStockService::centralWarehouseId();
        $this->product = $row['id'];
        $this->variant = $row['variety_id'];
        $this->limits = app(WarehouseSalesLimits::class);
        $this->periods = app(WeeklySalesQuotaPeriod::class);
    }

    private function pause(): WarehouseSalesLimitRule
    {
        $rule = WarehouseSalesLimitRule::create([
            'request_key' => (string) Str::uuid(), 'target_name' => 'Weekly',
            'settings' => [
                'level' => WeeklySalesQuotaPeriod::LEVEL, 'scope' => 'customer', 'period' => 'week',
                'allocation' => 'each', 'mode' => 'percent', 'percent_bps' => 3000, 'minimum' => 0,
                'start_mode' => 'now', 'override_enabled' => false,
            ],
            'snapshot' => [], 'version' => 1,
            'created_by' => $this->actor->id, 'updated_by' => $this->actor->id,
        ]);
        $active = $this->limits->changeActivation($rule, $this->actor->id, 1, true);
        $this->assertSame('ready', $this->periods->current($active)->status);
        return $this->limits->changeActivation($active, $this->actor->id, $active->version, false);
    }

    private function stock(int $quantity): void
    {
        WarehouseStockService::set($this->central, $this->product, $this->variant, $quantity);
    }

    public function test_paused_first_receipt_is_atomic_and_usable_after_same_week_restart(): void
    {
        $this->stock(0);
        $rule = $this->pause();
        $period = $this->periods->current($rule);
        $basis = DB::table('warehouse_sales_limit_period_items')->where('period_id', $period->id)
            ->where('variant_id', $this->variant);
        DB::beginTransaction();
        try {
            $this->stock(75);
            $this->assertSame(75, (int) $basis->value('base_quantity'));
        } finally {
            DB::rollBack();
        }
        $this->assertSame(0, (int) $basis->value('base_quantity'));
        $this->stock(100);
        $this->stock(0);
        $this->stock(250);
        $this->assertSame(100, (int) $basis->value('base_quantity'));
        $this->assertSame('first_stock', $basis->value('capture_source'));
        $this->assertSame(1, DB::table('activity_logs')->where('action', 'sales_limit_weekly_entry')->count());
        $this->assertFalse($this->limits->enforced($rule->fresh()));
        $active = $this->limits->changeActivation($rule, $this->actor->id, $rule->version, true);
        $this->periods->prepareActive();
        $this->assertSame($period->id, $this->periods->current($active)->id);
        $this->assertSame($period->captured_at, $this->periods->current($active)->captured_at);
        $rows = $this->limits->weeklyRows([$this->variant])['rows'];
        $result = $this->periods->assess($active, $rows, [$rows[0]['key'] => 10], 1, 0, app(SalesLimitUsage::class), false);
        $this->assertSame('normal', $result[0]['result']);
        $this->assertSame(30, $result[0]['normal_cap']);
        $this->assertSame(50, $result[0]['absolute_cap']);
    }

    public function test_already_stocked_variant_becoming_eligible_during_pause_keeps_its_first_basis(): void
    {
        $sales = app(ProductSalesStatusService::class);
        $sales->change($this->product, 'deactivate', 'variants', [$this->variant], 'management_decision', null, $this->actor);
        $rule = $this->pause();
        $this->stock(64);
        $this->assertDatabaseCount('warehouse_sales_limit_period_items', 0);
        $sales->change($this->product, 'activate', 'variants', [$this->variant], 'restocked', null, $this->actor);
        $this->stock(80);
        $this->limits->changeActivation($rule, $this->actor->id, $rule->version, true);
        $this->assertDatabaseHas('warehouse_sales_limit_period_items', [
            'variant_id' => $this->variant, 'base_quantity' => 64, 'capture_source' => 'sales_enabled',
        ]);
    }

    public function test_paused_period_does_not_hide_another_rule_capturing_its_initial_basis(): void
    {
        $this->stock(0);
        $paused = $this->pause();
        $ready = $this->periods->current($paused);
        $active = $paused->replicate();
        $active->fill(['request_key' => (string) Str::uuid(), 'enabled_at' => now()])->save();
        $building = DB::table('warehouse_sales_limit_periods')->insertGetId([
            'rule_id' => $active->id, 'week_start' => $ready->week_start,
            'starts_at' => $ready->starts_at, 'ends_at' => $ready->ends_at,
            'rule_version_at_capture' => $active->version, 'status' => 'building',
        ]);
        $this->stock(85);
        foreach ([$ready->id, $building] as $id) {
            $this->assertDatabaseHas('warehouse_sales_limit_period_items', [
                'period_id' => $id, 'variant_id' => $this->variant, 'base_quantity' => 85,
            ]);
        }
    }

    public function test_paused_rule_cannot_start_a_new_week_or_extend_the_old_one(): void
    {
        $this->stock(0);
        $rule = $this->pause();
        $this->travelTo(now()->setDate(2027, 1, 2)->startOfDay());
        $this->stock(40);
        $this->periods->prepareActive();
        $this->assertNull($this->periods->current($rule));
        $this->assertDatabaseCount('warehouse_sales_limit_periods', 1);
        $this->assertDatabaseHas('warehouse_sales_limit_period_items', ['variant_id' => $this->variant, 'base_quantity' => 0]);
    }
}
