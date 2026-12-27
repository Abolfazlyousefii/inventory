<?php

namespace Tests\Feature;

use App\Models\{AccessPermission, ActivityLog, SalesQuotaApproval, User, WarehouseSalesLimitRule};
use App\Services\{SalesQuotaAccess, WeeklySalesQuotaPeriod};
use App\Services\SalesActivity\Access;
use App\Support\PermissionCatalog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\{DB, Http};
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

require_once __DIR__.'/../Support/LargePayloadFixtures.php';

final class WeeklyQuotaManagementTest extends TestCase
{
    use RefreshDatabase;

    private User $operator;
    private User $manager;
    private const RULES = '/warehouse/sales-limits/rules';

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('2026-12-27 09:00:00', 'Asia/Tehran'));
        Http::fake();
        PermissionCatalog::syncToDatabase();
        $active = ['is_active' => true, 'can_access_erp' => true, 'profile_contact_phone' => null];
        $this->operator = User::factory()->create($active);
        $this->operator->permissions()->attach(AccessPermission::where('key', 'page.warehouse.sales_limits')->firstOrFail()->id);
        $this->manager = User::factory()->create($active + ['phone' => '09121110001']);
        $this->manager->permissions()->attach(AccessPermission::whereIn('key', [
            SalesQuotaAccess::APPROVE_PERMISSION, Access::VIEW,
        ])->pluck('id')->all());
        config([
            'services.request_driven_site_stock' => false, 'app.timezone' => 'Asia/Tehran',
            'sales-quota.allow_production_activation' => true,
            'sales-quota.all_sellers_approver_id' => (string) $this->manager->id,
            'sales-quota.all_sellers_approver_phone' => '09121110001',
            'sms.default' => 'melipayamak', 'services.melipayamak.token' => 'unused-test-token',
            'services.melipayamak.username' => null, 'services.melipayamak.password' => null,
            'services.melipayamak.body_id' => '901', 'sales-approval.sms_pattern' => '902',
            'sales-quota.request_pattern' => '903', 'sales-quota.otp_pattern' => '904',
            'sales-quota.result_pattern' => '905',
        ]);
        largePayloadProducts(1);
        $this->actingAs($this->operator->fresh())->withSession(['_token' => 'quota-activation'])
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

    private function change(WarehouseSalesLimitRule $rule, array $data): TestResponse
    {
        $this->assertSame('sqlite', DB::connection()->getDriverName());
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());
        $env = $this->app['env'];
        try {
            $this->app['env'] = 'production';
            return $this->postJson(self::RULES.'/'.$rule->id.'/activation', $data + ['version' => $rule->version]);
        } finally {
            $this->app['env'] = $env;
        }
    }

    private function activate(bool $exceptions = true, string $start = 'now'): WarehouseSalesLimitRule
    {
        $rule = $this->draft($exceptions, $start);
        $this->change($rule, ['enabled' => true])->assertOk()->assertJsonPath('enabled', true);
        return $rule->refresh();
    }

    private function refused(TestResponse $response): void
    {
        $this->assertContains($response->status(), [409, 422], $response->getContent());
    }

    private function recovery(): array
    {
        return [
            'action' => 'recover', 'week_start' => '2027-01-02', 'confirm' => true,
            'reason' => 'Scheduler was offline at the Saturday boundary.',
        ];
    }

    public function test_pause_invalidates_only_open_exceptions_and_resume_keeps_the_same_basis(): void
    {
        $rule = $this->activate();
        $period = DB::table('warehouse_sales_limit_periods')->sole();
        $order = largePayloadOrder($this->operator, []);
        foreach (['pending', 'approved', 'consumed'] as $status) {
            $approvals[$status] = SalesQuotaApproval::create([
                'uuid' => (string) Str::uuid(), 'request_key' => (string) Str::uuid(),
                'preinvoice_order_id' => $order->id, 'preinvoice_uuid' => $order->uuid,
                'rule_id' => $rule->id, 'rule_version' => $rule->version, 'version' => 1, 'period_id' => $period->id,
                'requester_id' => $this->operator->id, 'approver_id' => $this->manager->id,
                'customer_id' => 1, 'status' => $status, 'reason' => 'Review quantity',
                'fingerprint' => str_repeat('a', 64), 'items_snapshot' => [],
                'requested_at' => now(), 'expires_at' => now()->addMinutes(30),
                'approval_expires_at' => $status === 'approved' ? now()->addMinutes(10) : null,
                'otp_hash' => $status === 'pending' ? str_repeat('x', 64) : null,
            ]);
        }
        $pause = ['action' => 'exceptions', 'override_enabled' => false];
        $resume = ['action' => 'exceptions', 'override_enabled' => true];
        config(['sales-quota.allow_production_activation' => false]);
        $this->change($rule, $pause)->assertOk()->assertJsonPath('enabled', true)
            ->assertJsonPath('enforced', true)->assertJsonPath('version', $rule->version + 1)
            ->assertJsonPath('settings.override_enabled', false)
            ->assertJsonPath('settings.override_approver_user_id', $this->manager->id)
            ->assertJsonPath('settings.percent_bps', 3000);
        $this->assertSame('stale', $approvals['pending']->refresh()->status);
        $this->assertNull($approvals['pending']->otp_hash);
        $this->assertSame('stale', $approvals['approved']->refresh()->status);
        $this->assertSame('consumed', $approvals['consumed']->refresh()->status);
        $this->assertSame(1, $approvals['consumed']->version);
        $this->refused($this->change($rule->fresh(), $resume));
        config(['sales-quota.allow_production_activation' => true]);
        $this->refused($this->change($rule, $resume)); // stale version
        DB::table('warehouse_stocks')->update(['quantity' => 500]);
        $this->change($rule->refresh(), $resume)->assertOk()->assertJsonPath('settings.override_enabled', true)
            ->assertJsonPath('settings.override_approver_user_id', $this->manager->id)
            ->assertJsonPath('settings.override_percent_bps', 5000)->assertJsonPath('enforced', true);
        $this->assertEquals($period, DB::table('warehouse_sales_limit_periods')->sole());
        $this->assertDatabaseHas('warehouse_sales_limit_period_items', ['period_id' => $period->id, 'base_quantity' => 1000]);
        $this->assertSame('stale', $approvals['approved']->refresh()->status);
        Http::assertNothingSent();
    }

    public function test_enabling_exceptions_requires_a_valid_manager_and_rechecks_the_direct_grant(): void
    {
        $rule = $this->activate(false);
        $resume = ['action' => 'exceptions', 'override_enabled' => true];
        $this->refused($this->change($rule, $resume));
        $this->refused($this->change($rule, $resume + ['override_approver_user_id' => $this->operator->id]));
        $this->change($rule, $resume + ['override_approver_user_id' => $this->manager->id])->assertOk()
            ->assertJsonPath('settings.override_enabled', true)
            ->assertJsonPath('settings.override_approver_user_id', $this->manager->id);
        $this->change($rule->refresh(), ['action' => 'exceptions', 'override_enabled' => false])->assertOk();
        $this->manager->permissions()->detach(AccessPermission::where('key', SalesQuotaAccess::APPROVE_PERMISSION)->firstOrFail()->id);
        $this->refused($this->change($rule->refresh(), $resume));
        $this->assertFalse($rule->fresh()->settings['override_enabled']);
    }

    public function test_only_sales_limit_operators_can_manage_a_weekly_rule_and_actions_require_csrf(): void
    {
        $rule = $this->activate(true, 'next_week');
        $this->travelTo(Carbon::parse('2027-01-02 09:00:00', 'Asia/Tehran'));
        $pause = ['action' => 'exceptions', 'override_enabled' => false];
        $this->withHeader('X-CSRF-TOKEN', 'wrong');
        $this->change($rule, $this->recovery())->assertStatus(419);
        $this->withHeader('X-CSRF-TOKEN', 'quota-activation')->actingAs($this->manager->fresh());
        $this->change($rule, $pause)->assertForbidden();
        $this->change($rule, $this->recovery())->assertForbidden();
        $this->assertSame($rule->version, $rule->fresh()->version);
        $this->assertDatabaseCount('warehouse_sales_limit_periods', 0);
    }

    public function test_recovery_requires_current_week_version_confirmation_and_a_started_enabled_rule(): void
    {
        $rule = $this->draft(false, 'next_week');
        $recovery = $this->recovery();
        $this->refused($this->change($rule, ['action' => 'exceptions', 'override_enabled' => true, 'override_approver_user_id' => $this->manager->id]));
        $this->change($rule, ['enabled' => true])->assertOk();
        $rule->refresh();
        $this->refused($this->change($rule, ['week_start' => '2026-12-26'] + $recovery));
        $this->travelTo(Carbon::parse('2027-01-02 09:00:00', 'Asia/Tehran'));
        foreach ([
            ['version' => $rule->version - 1], ['week_start' => '2026-12-26'], ['week_start' => null],
            ['confirm' => false], ['reason' => 'too short'], ['reason' => str_repeat('x', 1001)],
        ] as $invalid) {
            $this->refused($this->change($rule, $invalid + $recovery));
        }
        config(['sales-quota.allow_production_activation' => false]);
        $this->refused($this->change($rule, $recovery));
        config(['sales-quota.allow_production_activation' => true]);
        $this->change($rule, ['enabled' => false])->assertOk();
        $this->refused($this->change($rule->refresh(), $recovery));
        $this->assertDatabaseCount('warehouse_sales_limit_periods', 0);
        $this->assertDatabaseMissing('activity_logs', ['action' => 'sales_limit_weekly_manual_recovery']);
    }

    public function test_missing_week_recovers_from_current_stock_once_with_authenticated_audit_actor(): void
    {
        $rule = $this->activate(false, 'next_week');
        $this->travelTo(Carbon::parse('2027-01-02 09:14:27', 'Asia/Tehran'));
        DB::table('warehouse_stocks')->update(['quantity' => 640]);
        $this->change($rule, $this->recovery())->assertOk()->assertJsonPath('enabled', true)
            ->assertJsonPath('enforced', true)->assertJsonPath('weekly_period.status', 'ready');
        $period = DB::table('warehouse_sales_limit_periods')->sole();
        $this->assertSame('2027-01-02 09:14:27', $period->starts_at);
        $this->assertSame($period->starts_at, $period->captured_at);
        $this->assertSame('2027-01-09 00:00:00', $period->ends_at);
        DB::table('warehouse_stocks')->update(['quantity' => 800]);
        $this->refused($this->change($rule->refresh(), $this->recovery()));
        $this->assertDatabaseHas('warehouse_sales_limit_period_items', [
            'period_id' => $period->id, 'base_quantity' => 640, 'capture_source' => 'manual_recovery',
        ]);
        $log = ActivityLog::where('action', 'sales_limit_weekly_manual_recovery')->where('subject_id', $rule->id)->sole();
        $this->assertSame($this->operator->id, (int) $log->user_id);
        $this->assertSame($this->recovery()['reason'], $log->properties['recovery_reason']);
        $this->assertSame($period->id, $log->properties['period_id']);
        Http::assertNothingSent();
    }

    public function test_a_paused_rule_that_missed_saturday_can_be_recovered_and_resumed_atomically(): void
    {
        $rule = $this->activate();
        $previous = DB::table('warehouse_sales_limit_periods')->sole();
        $this->change($rule, ['enabled' => false])->assertOk()->assertJsonPath('weekly_recovery_week', null);
        $rule->refresh();
        $version = $rule->version;
        $resume = ['action' => 'recover_and_activate'] + $this->recovery();
        $this->refused($this->change($rule, ['week_start' => '2026-12-26'] + $resume));
        $this->travelTo(Carbon::parse('2027-01-02 09:00:00', 'Asia/Tehran'));
        $this->getJson(self::RULES)->assertOk()->assertJsonPath('data.0.weekly_recovery_week', '2027-01-02');
        $this->getJson(self::RULES.'/'.$rule->id)->assertOk()->assertJsonPath('weekly_recovery_week', '2027-01-02');
        $this->refused($this->change($rule, ['enabled' => true]));
        $this->refused($this->change($rule, $this->recovery()));
        $this->refused($this->change($rule, ['confirm' => false] + $resume));
        config(['sales-quota.allow_production_activation' => false]);
        $this->refused($this->change($rule, $resume));
        config(['sales-quota.allow_production_activation' => true]);
        DB::table('warehouses')->where('type', 'central')->update(['is_active' => false]);
        $this->refused($this->change($rule, $resume));
        $this->assertNull($rule->refresh()->enabled_at);
        $this->assertSame($version, $rule->version);
        $this->assertDatabaseCount('warehouse_sales_limit_periods', 1);
        $this->assertDatabaseMissing('warehouse_sales_limit_revisions', ['rule_id' => $rule->id, 'version' => $version + 1]);

        DB::table('warehouses')->where('type', 'central')->update(['is_active' => true]);
        DB::table('warehouse_stocks')->update(['quantity' => 415]);
        $this->change($rule, $resume)->assertOk()->assertJsonPath('enabled', true)
            ->assertJsonPath('weekly_period.status', 'ready')->assertJsonPath('weekly_recovery_week', null)
            ->assertJsonPath('weekly_period.capture_reason', 'manual_recovery')->assertJsonPath('version', $version + 1);
        $this->assertEquals($previous, DB::table('warehouse_sales_limit_periods')->where('id', $previous->id)->first());
        $this->assertDatabaseCount('warehouse_sales_limit_periods', 2);
        $this->assertDatabaseHas('warehouse_sales_limit_period_items', ['base_quantity' => 415, 'capture_source' => 'manual_recovery']);
        $this->refused($this->change($rule->refresh(), $resume));
        $this->assertSame(1, ActivityLog::where('action', 'sales_limit_weekly_manual_recovery')->count());
    }

    public function test_missing_capture_must_wait_for_the_window_and_action_payloads_cannot_toggle_the_whole_rule(): void
    {
        $rule = $this->activate(false, 'next_week');
        $this->travelTo(Carbon::parse('2027-01-02 00:05:00', 'Asia/Tehran'));
        $this->getJson(self::RULES)->assertJsonPath('data.0.weekly_recovery_week', null);
        $this->refused($this->change($rule, $this->recovery()));
        $this->travel(1)->seconds();
        $this->getJson(self::RULES)->assertJsonPath('data.0.weekly_recovery_week', '2027-01-02');
        foreach ([
            ['action' => 'unknown', 'enabled' => false],
            ['action' => 'exceptions', 'override_enabled' => true, 'enabled' => false],
            ['enabled' => false] + $this->recovery(),
            ['action' => 'recover_and_activate'] + $this->recovery(),
        ] as $invalid) {
            $this->refused($this->change($rule, $invalid));
        }
        $this->assertDatabaseCount('warehouse_sales_limit_periods', 0);
        $this->assertNotNull($rule->fresh()->enabled_at);
        $this->change($rule, $this->recovery() + ['actor_id' => $this->manager->id])->assertOk();
        $this->assertSame($this->operator->id, (int) ActivityLog::where('action', 'sales_limit_weekly_manual_recovery')->sole()->user_id);
    }

    public function test_failed_snapshot_is_preserved_on_error_then_recovered_in_place(): void
    {
        $rule = $this->activate(true, 'next_week');
        $this->travelTo(Carbon::parse('2027-01-02 09:00:00', 'Asia/Tehran'));
        app(WeeklySalesQuotaPeriod::class)->prepareActive();
        $failed = DB::table('warehouse_sales_limit_periods')->sole();
        $this->assertSame('failed', $failed->status);
        DB::table('warehouses')->where('type', 'central')->update(['is_active' => false]);
        $this->refused($this->change($rule, $this->recovery()));
        $this->assertEquals($failed, DB::table('warehouse_sales_limit_periods')->sole());
        $this->assertDatabaseCount('warehouse_sales_limit_period_items', 0);
        $this->assertDatabaseMissing('activity_logs', ['action' => 'sales_limit_weekly_manual_recovery']);
        DB::table('warehouses')->where('type', 'central')->update(['is_active' => true]);
        $this->change($rule, $this->recovery())->assertOk()->assertJsonPath('weekly_period.status', 'ready');
        $this->assertSame($failed->id, DB::table('warehouse_sales_limit_periods')->sole()->id);
        $log = ActivityLog::where('action', 'sales_limit_weekly_manual_recovery')->sole();
        $this->assertSame('failed', $log->properties['previous_status']);
    }
}
