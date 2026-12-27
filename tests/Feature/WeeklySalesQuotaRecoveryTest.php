<?php

namespace Tests\Feature;

use App\Models\AccessPermission;
use App\Models\ActivityLog;
use App\Models\Category;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\User;
use App\Models\Warehouse;
use App\Models\WarehouseSalesLimitRule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class WeeklySalesQuotaRecoveryTest extends TestCase
{
    use RefreshDatabase;

    private function fixture(bool $authorized = true): array
    {
        config(['app.timezone' => 'Asia/Tehran']);
        Carbon::setTestNow(Carbon::parse('2026-12-26 09:45:00', 'Asia/Tehran'));

        $actor = User::factory()->create(['is_active' => true, 'can_access_erp' => true]);
        if ($authorized) {
            $permission = AccessPermission::firstOrCreate(
                ['key' => 'page.warehouse.sales_limits'],
                ['name' => 'سهمیه و حدود فروش کالا', 'guard_name' => 'web']
            );
            $actor->permissions()->syncWithoutDetaching([$permission->id]);
        }

        $category = Category::create(['name' => 'گارد']);
        $product = Product::withoutEvents(fn () => Product::create([
            'category_id' => $category->id,
            'name' => 'کالای بازیابی',
            'sku' => 'RECOVERY-P',
            'price' => 1000,
            'is_sellable' => true,
        ]));
        $variant = ProductVariant::withoutEvents(fn () => ProductVariant::create([
            'product_id' => $product->id,
            'variant_name' => 'مدل بازیابی',
            'variant_code' => 'RECOVERY-V',
            'sell_price' => 1000,
            'is_active' => true,
            'sales_enabled' => true,
        ]));
        $warehouse = Warehouse::firstOrCreate(
            ['type' => 'central'],
            ['name' => 'انبار مرکزی', 'is_active' => true]
        );
        DB::table('warehouse_stocks')->insert([
            'warehouse_id' => $warehouse->id,
            'product_id' => $product->id,
            'product_variant_id' => $variant->id,
            'quantity' => 200,
        ]);

        $rule = WarehouseSalesLimitRule::query()->create([
            'request_key' => (string) Str::uuid(),
            'target_name' => 'تمام تنوع‌های قابل فروش انبار مرکزی',
            'settings' => [
                'schema_version' => 2,
                'level' => 'all_variants',
                'allocation' => 'each',
                'scope' => 'customer',
                'mode' => 'percent',
                'period' => 'week',
                'stock_basis' => 'weekly_snapshot',
                'percent_bps' => 3000,
                'fixed' => null,
                'minimum' => 0,
                'override_enabled' => true,
                'override_percent_bps' => 5000,
                'override_approver_user_id' => $actor->id,
                'start_mode' => 'now',
                'timezone' => 'Asia/Tehran',
                'weekly_starts_at' => '2026-12-24 12:07:17',
            ],
            'snapshot' => [],
            'version' => 6,
            'created_by' => $actor->id,
            'updated_by' => $actor->id,
            'enabled_at' => '2026-12-24 12:07:17',
        ]);

        return compact('actor', 'rule', 'product', 'variant');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_authorized_admin_can_recover_a_missed_week_as_an_audited_shortened_period(): void
    {
        ['actor' => $actor, 'rule' => $rule, 'product' => $product, 'variant' => $variant] = $this->fixture();

        $this->assertNull(app(\App\Services\WeeklySalesQuotaPeriod::class)->current($rule));

        $this->artisan('sales-limits:recover-weekly-period', [
            'rule' => $rule->id,
            '--actor' => $actor->id,
            '--expected-version' => 6,
            '--reason' => 'بازیابی مبنای هفته پس از توقف زمان‌بند در محیط محلی برای آزمون',
            '--confirm' => true,
        ])->assertExitCode(0);

        $period = DB::table('warehouse_sales_limit_periods')->where('rule_id', $rule->id)->first();
        $this->assertNotNull($period);
        $this->assertSame('2026-12-26', $period->week_start);
        $this->assertSame('2026-12-26 09:45:00', $period->starts_at);
        $this->assertSame('2027-01-02 00:00:00', $period->ends_at);
        $this->assertSame('ready', $period->status);
        $this->assertSame('manual_recovery', $period->capture_reason);
        $this->assertNotNull($period->captured_at);

        $this->assertDatabaseHas('warehouse_sales_limit_period_items', [
            'period_id' => $period->id,
            'product_id' => $product->id,
            'variant_id' => $variant->id,
            'base_quantity' => 200,
            'capture_source' => 'manual_recovery',
        ]);

        $log = ActivityLog::query()->where('action', 'sales_limit_weekly_manual_recovery')
            ->where('subject_id', $rule->id)->first();
        $this->assertNotNull($log);
        $this->assertSame($actor->id, (int) $log->user_id);
        $properties = $log->properties;
        $this->assertSame('بازیابی مبنای هفته پس از توقف زمان‌بند در محیط محلی برای آزمون', $properties['recovery_reason']);
        $this->assertSame($period->id, $properties['period_id']);

        $current = app(\App\Services\WeeklySalesQuotaPeriod::class)->current($rule->fresh());
        $this->assertSame((int) $period->id, (int) $current->id);
        $this->assertSame('ready', $current->status);
    }

    public function test_recovery_refuses_an_actor_without_sales_limit_management_access(): void
    {
        ['actor' => $actor, 'rule' => $rule] = $this->fixture(false);

        $this->artisan('sales-limits:recover-weekly-period', [
            'rule' => $rule->id,
            '--actor' => $actor->id,
            '--expected-version' => 6,
            '--reason' => 'بازیابی مبنای هفته پس از توقف زمان‌بند',
            '--confirm' => true,
        ])->assertExitCode(1);

        $this->assertDatabaseCount('warehouse_sales_limit_periods', 0);
    }

    public function test_recovery_reuses_an_empty_failed_period_and_preserves_its_failure_in_the_audit_log(): void
    {
        ['actor' => $actor, 'rule' => $rule] = $this->fixture();
        $periodId = DB::table('warehouse_sales_limit_periods')->insertGetId([
            'rule_id' => $rule->id,
            'week_start' => '2026-12-26',
            'starts_at' => '2026-12-26 00:00:00',
            'ends_at' => '2027-01-02 00:00:00',
            'rule_version_at_capture' => 6,
            'status' => 'failed',
            'capture_reason' => 'missed_capture_window',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->artisan('sales-limits:recover-weekly-period', [
            'rule' => $rule->id,
            '--actor' => $actor->id,
            '--expected-version' => 6,
            '--reason' => 'بازیابی دوره ناموفق پس از بررسی مدیر در محیط محلی',
            '--confirm' => true,
        ])->assertExitCode(0);

        $period = DB::table('warehouse_sales_limit_periods')->where('id', $periodId)->first();
        $this->assertSame('ready', $period->status);
        $this->assertSame('manual_recovery', $period->capture_reason);
        $this->assertSame('2026-12-26 09:45:00', $period->starts_at);

        $log = ActivityLog::query()->where('action', 'sales_limit_weekly_manual_recovery')
            ->where('subject_id', $rule->id)->firstOrFail();
        $this->assertSame('failed', $log->properties['previous_status']);
        $this->assertSame('missed_capture_window', $log->properties['previous_capture_reason']);
    }

    public function test_recovery_does_not_replace_an_existing_ready_period_or_its_basis(): void
    {
        ['actor' => $actor, 'rule' => $rule, 'product' => $product, 'variant' => $variant] = $this->fixture();
        $periodId = DB::table('warehouse_sales_limit_periods')->insertGetId([
            'rule_id' => $rule->id,
            'week_start' => '2026-12-26',
            'starts_at' => '2026-12-26 00:00:00',
            'ends_at' => '2027-01-02 00:00:00',
            'rule_version_at_capture' => 6,
            'status' => 'ready',
            'captured_at' => '2026-12-26 00:00:30',
            'capture_reason' => 'scheduled',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('warehouse_sales_limit_period_items')->insert([
            'period_id' => $periodId,
            'product_id' => $product->id,
            'variant_id' => $variant->id,
            'base_quantity' => 150,
            'captured_at' => '2026-12-26 00:00:30',
            'capture_source' => 'week_start',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->artisan('sales-limits:recover-weekly-period', [
            'rule' => $rule->id,
            '--actor' => $actor->id,
            '--expected-version' => 6,
            '--reason' => 'بازیابی مبنای هفته پس از توقف زمان‌بند',
            '--confirm' => true,
        ])->assertExitCode(1);

        $this->assertSame(150, (int) DB::table('warehouse_sales_limit_period_items')
            ->where('period_id', $periodId)->value('base_quantity'));
        $this->assertSame('scheduled', DB::table('warehouse_sales_limit_periods')->where('id', $periodId)->value('capture_reason'));
    }
}
