<?php

namespace Tests\Feature;

use App\Models\{AccessPermission, User, WarehouseSalesLimitRule};
use App\Services\{SalesQuotaAccess, WeeklySalesQuotaPeriod};
use App\Services\SalesActivity\Access;
use App\Support\PermissionCatalog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\{DB, Http};
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

require_once __DIR__.'/../Support/LargePayloadFixtures.php';

final class WeeklyQuotaActivationTest extends TestCase
{
    use RefreshDatabase;

    private User $manager;
    private const RULES = '/warehouse/sales-limits/rules';

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('2026-12-27 09:00:00', 'Asia/Tehran'));
        Http::fake();
        PermissionCatalog::syncToDatabase();
        $active = ['is_active' => true, 'can_access_erp' => true, 'profile_contact_phone' => null];
        $operator = User::factory()->create($active);
        $operator->permissions()->attach(AccessPermission::where('key', 'page.warehouse.sales_limits')->firstOrFail()->id);
        $this->manager = User::factory()->create($active + ['phone' => '09121110001']);
        $this->manager->permissions()->attach(AccessPermission::whereIn('key', [
            SalesQuotaAccess::APPROVE_PERMISSION, Access::VIEW,
        ])->pluck('id')->all());
        config([
            'services.request_driven_site_stock' => false,
            'sales-quota.all_sellers_approver_id' => (string) $this->manager->id,
            'sales-quota.all_sellers_approver_phone' => '09121110001',
            'sms.default' => 'melipayamak', 'services.melipayamak.token' => 'unused-test-token',
            'services.melipayamak.username' => null, 'services.melipayamak.password' => null,
            'services.melipayamak.body_id' => '901', 'sales-approval.sms_pattern' => '902',
            'sales-quota.request_pattern' => '903', 'sales-quota.otp_pattern' => '904',
            'sales-quota.result_pattern' => '905',
        ]);
        largePayloadProducts(1);
        $this->actingAs($operator->fresh())->withSession(['_token' => 'quota-activation'])
            ->withHeader('X-CSRF-TOKEN', 'quota-activation');
    }

    private function draft(bool $exceptions = true, string $start = 'now'): WarehouseSalesLimitRule
    {
        $this->postJson(self::RULES, [
            'request_key' => (string) Str::uuid(), 'level' => WeeklySalesQuotaPeriod::LEVEL,
            'allocation' => 'each', 'scope' => 'customer', 'mode' => 'percent', 'percent' => '30',
            'minimum' => 0, 'period' => 'week', 'start_mode' => $start,
            'override_enabled' => $exceptions, 'override_approver_user_id' => $exceptions ? $this->manager->id : null,
        ])->assertCreated()->assertJsonPath('enabled', false);
        return WarehouseSalesLimitRule::sole();
    }

    private function toggle(WarehouseSalesLimitRule $rule, bool $enable = true): TestResponse
    {
        // Only exercise the release branch on the guarded SQLite connection.
        $this->assertSame('sqlite', DB::connection()->getDriverName());
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());
        $env = $this->app['env'];
        try {
            $this->app['env'] = 'production';
            return $this->postJson(self::RULES.'/'.$rule->id.'/activation', [
                'version' => $rule->version, 'enabled' => $enable,
            ]);
        } finally {
            $this->app['env'] = $env;
        }
    }

    public function test_default_off_then_explicit_activation_then_stop_without_sms(): void
    {
        $rule = $this->draft();
        $this->assertFalse(config('sales-quota.allow_production_activation'));
        $this->toggle($rule)->assertUnprocessable()->assertJsonValidationErrors('enabled');
        $this->assertDatabaseCount('warehouse_sales_limit_periods', 0);
        config(['sales-quota.allow_production_activation' => true]);
        $this->toggle($rule)->assertOk()->assertJsonPath('enforced', true)->assertJsonPath('weekly_period.status', 'ready');
        $this->assertDatabaseHas('warehouse_sales_limit_period_items', ['base_quantity' => 1000]);
        $this->toggle($rule)->assertConflict();
        config(['sales-quota.allow_production_activation' => false]);
        $this->assertNotNull($rule->refresh()->enabled_at);
        $this->toggle($rule, false)->assertOk()->assertJsonPath('enabled', false);
        $this->toggle($rule->refresh())->assertUnprocessable();
        $this->assertDatabaseCount('warehouse_sales_limit_periods', 1);
        Http::assertNothingSent();
    }

    public static function invalidSettings(): array
    {
        return [
            'invalid flag' => [['sales-quota.allow_production_activation' => 'false']],
            'no fixed manager' => [['sales-quota.all_sellers_approver_id' => null, 'sales-quota.all_sellers_approver_phone' => null]],
            'wrong manager' => [['sales-quota.all_sellers_approver_id' => '999999']],
            'phone mismatch' => [['sales-quota.all_sellers_approver_phone' => '09121110002']],
            'log driver' => [['sms.default' => 'log']],
            'no credentials' => [['services.melipayamak.token' => null]],
            'login pattern' => [['sales-quota.request_pattern' => '901']],
            'missing request' => [['sales-quota.request_pattern' => '']],
            'invalid result' => [['sales-quota.result_pattern' => 'abc']],
            'zero pattern' => [['sales-quota.request_pattern' => '0']],
            'duplicate notifications' => [['sales-quota.result_pattern' => '0903']],
            'OTP reused' => [['sales-quota.request_pattern' => '904']],
        ];
    }

    public function test_notification_setup_does_not_require_a_quota_code_template(): void
    {
        $rule = $this->draft();
        config(['sales-quota.otp_pattern' => null, 'sales-quota.allow_production_activation' => true]);
        $this->toggle($rule)->assertSuccessful();
        $this->assertNotNull($rule->refresh()->enabled_at);
    }

    #[DataProvider('invalidSettings')]
    public function test_invalid_configuration_leaves_draft_unchanged(array $changes): void
    {
        $rule = $this->draft();
        config($changes + ['sales-quota.allow_production_activation' => true]);
        $this->toggle($rule)->assertUnprocessable()->assertJsonValidationErrors('enabled');
        $this->assertNull($rule->refresh()->enabled_at);
        $this->assertSame(1, $rule->version);
        $this->assertDatabaseCount('warehouse_sales_limit_periods', 0);
        Http::assertNothingSent();
    }

    public function test_manager_must_still_have_direct_grant_at_activation(): void
    {
        $rule = $this->draft();
        config(['sales-quota.allow_production_activation' => true]);
        $this->manager->permissions()->detach(AccessPermission::where('key', SalesQuotaAccess::APPROVE_PERMISSION)->firstOrFail()->id);
        $this->toggle($rule)->assertUnprocessable()->assertJsonValidationErrors('enabled');
        $this->assertNull($rule->refresh()->enabled_at);
    }

    public function test_failed_snapshot_rolls_back_activation_and_revision(): void
    {
        $rule = $this->draft();
        config(['sales-quota.allow_production_activation' => true]);
        DB::table('warehouses')->where('type', 'central')->update(['is_active' => false]);
        $this->toggle($rule)->assertUnprocessable()->assertJsonValidationErrors('enabled');
        $this->assertNull($rule->refresh()->enabled_at);
        $this->assertSame(1, $rule->version);
        $this->assertDatabaseCount('warehouse_sales_limit_periods', 0);
        $this->assertDatabaseMissing('warehouse_sales_limit_revisions', ['rule_id' => $rule->id, 'action' => 'enabled']);
    }

    public function test_next_week_does_not_capture_stock_early(): void
    {
        config(['sales-quota.allow_production_activation' => true]);
        $this->toggle($this->draft(true, 'next_week'))->assertOk()
            ->assertJsonPath('enabled', true)->assertJsonPath('enforced', false);
        $this->assertDatabaseCount('warehouse_sales_limit_periods', 0);
    }

    public function test_daily_limits_are_independent_of_weekly_rollout_and_sms(): void
    {
        config(['sales-quota.allow_production_activation' => false, 'sms.default' => 'log']);
        $this->postJson(self::RULES, [
            'request_key' => (string) Str::uuid(), 'level' => 'variant',
            'target_id' => DB::table('product_variants')->value('id'), 'allocation' => 'each',
            'scope' => 'seller', 'mode' => 'percent', 'percent' => '10', 'minimum' => 0, 'period' => 'day',
        ])->assertCreated();
        $this->toggle(WarehouseSalesLimitRule::sole())->assertOk()->assertJsonPath('enforced', true);
        $this->assertDatabaseCount('warehouse_sales_limit_periods', 0);
    }

    public function test_incomplete_approval_schema_cannot_activate_exceptions(): void
    {
        $rule = $this->draft();
        config(['sales-quota.allow_production_activation' => true]);
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());
        DB::statement('ALTER TABLE warehouse_sales_quota_outbox RENAME COLUMN status TO old_status');
        $this->toggle($rule)->assertUnprocessable()->assertJsonValidationErrors('enabled');
        $this->assertNull($rule->fresh()->enabled_at);
    }

    public function test_no_exceptions_still_requires_opt_in_but_does_not_need_sms(): void
    {
        config(['sms.default' => 'log', 'sales-quota.otp_pattern' => null]);
        $rule = $this->draft(false);
        $this->toggle($rule)->assertUnprocessable();
        config(['sales-quota.allow_production_activation' => true]);
        $this->toggle($rule)->assertOk()->assertJsonPath('weekly_period.status', 'ready');
        Http::assertNothingSent();
    }
}
