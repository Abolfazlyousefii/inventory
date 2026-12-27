<?php

namespace Tests\Feature;

use App\Models\{AccessPermission, PreinvoiceOrder, SalesQuotaApproval, SystemNotification, User, WarehouseSalesLimitRule};
use App\Services\{NotificationService, SalesQuotaAccess, SalesQuotaApprovalService, WarehouseSalesLimits, WeeklySalesQuotaPeriod};
use App\Services\SalesActivity\Access;
use App\Support\PermissionCatalog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

require_once __DIR__.'/../Support/QuotaInboxFixtures.php';

class QuotaAccessRegressionTest extends TestCase
{
    use RefreshDatabase;

    private User $manager;
    private User $seller;
    private WarehouseSalesLimitRule $rule;
    private PreinvoiceOrder $order;
    private SalesQuotaApproval $approval;

    protected function setUp(): void
    {
        parent::setUp();
        PermissionCatalog::syncToDatabase();
        config(['sales-quota.all_sellers_approver_id' => null, 'sales-quota.all_sellers_approver_phone' => null]);
        $active = ['is_active' => true, 'can_access_erp' => true, 'profile_contact_phone' => null];
        $this->manager = User::factory()->create($active + ['phone' => '09121110001']);
        $this->manager->permissions()->attach(AccessPermission::whereIn('key', [
            SalesQuotaAccess::APPROVE_PERMISSION, Access::VIEW,
        ])->pluck('id')->all());
        $this->seller = User::factory()->create($active + ['manager_id' => $this->manager->id]);
        $this->seller->permissions()->attach(AccessPermission::where('key', 'page.sales.preinvoices')->firstOrFail()->id);
    }

    private function notificationFixture(): void
    {
        $this->order = largePayloadOrder($this->seller, []);
        $this->rule = WarehouseSalesLimitRule::create([
            'request_key' => (string) Str::uuid(), 'target_name' => 'Weekly test rule',
            'settings' => [
                'level' => WeeklySalesQuotaPeriod::LEVEL, 'scope' => 'customer', 'period' => 'week',
                'allocation' => 'each', 'mode' => 'percent', 'percent_bps' => 3000, 'minimum' => 0,
                'stock_basis' => 'weekly_snapshot', 'start_mode' => 'now', 'weekly_starts_at' => now()->toDateTimeString(),
                'override_enabled' => true, 'override_percent_bps' => 5000, 'override_approver_user_id' => $this->manager->id,
            ],
            'snapshot' => [], 'version' => 1, 'enabled_at' => now(),
            'created_by' => $this->manager->id, 'updated_by' => $this->manager->id,
        ]);
        $this->approval = SalesQuotaApproval::create([
            'uuid' => (string) Str::uuid(), 'request_key' => (string) Str::uuid(),
            'preinvoice_order_id' => $this->order->id, 'preinvoice_uuid' => $this->order->uuid,
            'rule_id' => $this->rule->id, 'rule_version' => 1, 'version' => 1, 'period_id' => 1,
            'requester_id' => $this->seller->id, 'approver_id' => $this->manager->id,
            'seller_id' => null, 'customer_id' => 1, 'status' => 'pending', 'reason' => 'synthetic data',
            'fingerprint' => str_repeat('a', 64), 'items_snapshot' => [],
            'requested_at' => now()->subMinutes(5), 'expires_at' => now()->addMinutes(30),
            'otp_challenge_id' => (string) Str::uuid(), 'otp_hash' => str_repeat('x', 64),
            'otp_session_hash' => str_repeat('y', 64), 'otp_recipient_hash' => str_repeat('z', 64),
            'otp_expires_at' => now()->addMinutes(3),
        ]);
    }

    private function notice(User $recipient, string $type): SystemNotification
    {
        return app(NotificationService::class)->notifyUser($recipient, [
            'type' => $type, 'title' => 'Quota', 'message' => $this->order->uuid, 'url' => '/'.$this->approval->uuid,
            'notifiable_type' => SalesQuotaApproval::class, 'notifiable_id' => $this->approval->id,
        ]);
    }

    public function test_transfer_excludes_personal_notice_before_pagination_and_bulk_read(): void
    {
        $this->notificationFixture();
        $manager = $this->manager;
        $this->actingAs($manager);
        $this->notice($manager, 'sales_quota_request');
        $this->getJson(route('notifications.latest'))->assertOk()->assertJsonPath('count', 1);
        $this->seller->update(['manager_id' => null]);
        $notice = SystemNotification::sole();
        foreach (['One', 'Two'] as $title) app(NotificationService::class)->notifyUser($manager, ['title' => $title]);
        $this->getJson(route('notifications.latest', ['filter' => 'all', 'per_page' => 1]))
            ->assertOk()->assertJsonPath('count', 2)->assertJsonPath('total', 2)->assertJsonPath('last_page', 2);
        $this->get(route('notifications.index', ['filter' => 'all']))->assertOk()->assertDontSee($this->order->uuid);
        $this->postJson(route('notifications.read', $notice))->assertForbidden();
        $this->postJson(route('notifications.open', $notice))->assertForbidden();
        $this->postJson(route('notifications.read-all'))->assertOk()->assertJsonPath('count', 0);
        $this->assertDatabaseMissing('notification_reads', ['notification_id' => $notice->id]);
        $this->assertDatabaseCount('notification_reads', 2);
        $this->seller->update(['manager_id' => $manager->id]);
        $this->getJson(route('notifications.latest'))->assertJsonPath('items.0.id', $notice->id)->assertJsonPath('count', 1);
    }

    public function test_result_notice_requires_current_seller_access_and_the_same_document_owner(): void
    {
        $this->notificationFixture();
        $this->approval->update(['status' => 'rejected']);
        $this->actingAs($this->seller);
        $notice = $this->notice($this->seller, 'sales_quota_rejected');
        $this->getJson(route('notifications.latest'))->assertOk()->assertJsonPath('items.0.id', $notice->id);
        $this->postJson(route('notifications.read', $notice))->assertOk()->assertJsonPath('url', '/'.$this->approval->uuid);
        $this->order->forceFill(['created_by' => $this->manager->id])->save();
        $this->getJson(route('notifications.latest', ['filter' => 'read']))->assertJsonPath('total', 0);
        $this->getJson(route('notifications.open', $notice))->assertForbidden();
        $this->order->forceFill(['created_by' => $this->seller->id])->save();
        $this->seller->load('permissions');
        $this->seller->permissions()->detach();
        $this->getJson(route('notifications.latest', ['filter' => 'all']))->assertJsonPath('total', 0);
        $this->postJson(route('notifications.read', $notice))->assertForbidden();
    }

    public function test_archive_closes_pending_and_approved_atomically_and_preserves_history(): void
    {
        $this->approval = pendingQuotaFixture($this->manager, $this->seller);
        $this->rule = WarehouseSalesLimitRule::findOrFail($this->approval->rule_id);
        $this->approval->update([
            'otp_challenge_id' => (string) Str::uuid(), 'otp_hash' => str_repeat('x', 64),
            'otp_session_hash' => str_repeat('y', 64), 'otp_recipient_hash' => str_repeat('z', 64),
            'otp_expires_at' => now()->addMinutes(3),
        ]);
        $this->actingAs($this->manager);
        $service = app(SalesQuotaApprovalService::class);
        $limits = app(WarehouseSalesLimits::class);
        $copy = function (array $changes): SalesQuotaApproval {
            $row = $this->approval->replicate();
            $row->fill($changes + ['uuid' => (string) Str::uuid(), 'request_key' => (string) Str::uuid()])->save();
            return $row;
        };
        $approved = $copy(['status' => 'approved', 'approval_expires_at' => now()->addMinute()]);
        $expired = $copy(['expires_at' => now()->subMinute()]);
        $consumed = $copy(['status' => 'consumed']);
        DB::beginTransaction();
        try {
            $limits->archive($this->rule, $this->manager->id, 1, true);
            $this->assertSame(0, $service->pendingCount($this->manager));
            $this->assertSame(2, $service->inbox($this->manager, 'stale')->total());
        } finally {
            DB::rollBack();
        }
        $this->assertSame(1, $service->pendingCount($this->manager));
        $this->assertNotNull($this->approval->fresh()->otp_hash);
        $limits->archive($this->rule, $this->manager->id, 1, true);
        $this->assertSame(0, $service->inbox($this->manager, 'pending')->total());
        $this->assertSame('stale', $approved->fresh()->status);
        $this->assertSame('expired', $expired->fresh()->status);
        $this->assertSame('consumed', $consumed->fresh()->status);
        $this->assertSame(1, $consumed->fresh()->version);
        $this->assertDatabaseHas('warehouse_sales_limit_approvals', [
            'id' => $this->approval->id, 'status' => 'stale', 'version' => 2,
            'otp_challenge_id' => null, 'otp_hash' => null, 'otp_recipient_hash' => null,
            'otp_session_hash' => null, 'otp_expires_at' => null,
        ]);
        $this->assertSame(2, DB::table('activity_logs')->where('action', 'sales_quota_stale')->count());
        $this->assertSame(0, $service->expire());
    }
}
