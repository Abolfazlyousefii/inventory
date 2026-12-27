<?php

namespace Tests\Feature;

use App\Models\{AccessPermission, User, WarehouseSalesLimitRule};
use App\Services\{WarehouseStockService, WeeklySalesQuotaPeriod};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\{DB, Http};
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

require_once getcwd().'/tests/Support/LargePayloadFixtures.php';

final class QuotaSnapshotRegressionTest extends TestCase
{
    use RefreshDatabase;

    public static function interleavings(): array
    {
        return [
            'scheduled, before item insert' => [false, true],
            'scheduled, before ready' => [false, false],
            'recovery, before item insert' => [true, true],
            'recovery, before ready' => [true, false],
        ];
    }

    #[DataProvider('interleavings')]
    public function test_first_receipt_during_capture_is_recorded_once(bool $recover, bool $beforeInsert): void
    {
        Http::fake();
        config(['services.request_driven_site_stock' => false, 'app.timezone' => 'Asia/Tehran']);
        $this->travelTo(now()->setDate(2026, 12, 26)->setTime($recover ? 10 : 0, 0, 1));
        $actor = User::factory()->create(['is_active' => true, 'can_access_erp' => true]);
        $permission = AccessPermission::firstOrCreate(['key' => 'page.warehouse.sales_limits'],
            ['name' => 'Sales limits', 'guard_name' => 'web']);
        $actor->permissions()->syncWithoutDetaching([$permission->id]);
        $row = largePayloadProducts(1)[0];
        $central = WarehouseStockService::centralWarehouseId();
        WarehouseStockService::set($central, $row['id'], $row['variety_id'], 0);
        $rule = WarehouseSalesLimitRule::create([
            'request_key' => (string) Str::uuid(), 'target_name' => 'Weekly capture',
            'settings' => [
                'level' => WeeklySalesQuotaPeriod::LEVEL, 'scope' => 'customer', 'period' => 'week',
                'allocation' => 'each', 'mode' => 'percent', 'percent_bps' => 3000, 'minimum' => 0,
                'start_mode' => 'now', 'weekly_starts_at' => '2026-12-24 12:00:00',
            ],
            'snapshot' => [], 'version' => 1, 'enabled_at' => now()->subDays(2),
            'created_by' => $actor->id, 'updated_by' => $actor->id,
        ]);
        $periods = app(WeeklySalesQuotaPeriod::class);
        if ($recover) {
            $periods->prepareActive();
            $this->assertSame('failed', $periods->current($rule)->status);
        }

        // Match a completed catalogue read or completed basis write on the in-memory connection.
        $received = false;
        DB::listen(function ($event) use (&$received, $beforeInsert, $central, $row) {
            $sql = strtolower($event->sql);
            $matches = $beforeInsert
                ? str_contains($sql, '"ws"."quantity"') && str_contains($sql, 'warehouse_stocks')
                : str_starts_with($sql, 'insert into "warehouse_sales_limit_period_items"');
            if (!$received && $matches) {
                $received = true;
                WarehouseStockService::change($central, $row['id'], 80, $row['variety_id']);
            }
        });
        if ($recover) {
            $periods->recover($rule, $actor->id, 1, 'Testing a missed capture');
        } else {
            $periods->prepareActive();
        }
        $this->assertTrue($received);
        WarehouseStockService::set($central, $row['id'], $row['variety_id'], 81);
        $periods->prepareActive();
        $this->assertSame('ready', $periods->current($rule)->status);
        $basis = DB::table('warehouse_sales_limit_period_items')->sole();
        $this->assertSame(80, (int) $basis->base_quantity);
        $this->assertSame('first_stock', $basis->capture_source);
        $this->assertSame(1, DB::table('activity_logs')->where('action', 'sales_limit_weekly_entry')->count());
    }
}
