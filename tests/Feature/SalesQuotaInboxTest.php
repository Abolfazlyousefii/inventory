<?php

namespace Tests\Feature;

use App\Models\AccessPermission;
use App\Models\SalesQuotaApproval;
use App\Models\User;
use App\Services\SalesActivity\Access;
use App\Services\SalesQuotaAccess;
use App\Services\SalesQuotaApprovalService;
use App\Support\PermissionCatalog;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

require_once __DIR__.'/../Support/QuotaInboxFixtures.php';

class SalesQuotaInboxTest extends TestCase
{
    use RefreshDatabase;

    private User $manager;
    private User $supervisor;
    private User $requester;
    private SalesQuotaApprovalService $service;

    protected function setUp(): void
    {
        parent::setUp();
        PermissionCatalog::syncToDatabase();
        $attrs = ['is_active' => true, 'can_access_erp' => true, 'profile_contact_phone' => null];
        $this->manager = User::factory()->create($attrs + ['phone' => '09120000000']);
        $this->manager->permissions()->attach(AccessPermission::whereIn('key', [
            SalesQuotaAccess::APPROVE_PERMISSION, Access::VIEW, Access::ALL,
        ])->pluck('id')->all());
        $this->supervisor = User::factory()->create($attrs + ['manager_id' => $this->manager->id]);
        $this->requester = User::factory()->create($attrs + [
            'manager_id' => $this->supervisor->id, 'is_seller' => false,
        ]);
        $this->requester->permissions()->attach(AccessPermission::where('key', 'page.sales.preinvoices')->firstOrFail()->id);
        $this->service = app(SalesQuotaApprovalService::class);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function approval(int $orderId, array $attributes = []): SalesQuotaApproval
    {
        return SalesQuotaApproval::query()->create($attributes + [
            'uuid' => (string) Str::uuid(), 'request_key' => (string) Str::uuid(),
            'preinvoice_order_id' => $orderId, 'preinvoice_uuid' => '0'.$orderId,
            'rule_id' => 10, 'rule_version' => 6, 'version' => 1, 'period_id' => 1,
            'requester_id' => $this->requester->id, 'approver_id' => $this->manager->id,
            'seller_id' => $this->requester->id, 'customer_id' => 3159,
            'status' => 'pending', 'reason' => 'درخواست آزمایشی',
            'fingerprint' => str_repeat('a', 64), 'items_snapshot' => [],
            'requested_at' => now()->subMinutes(5), 'expires_at' => now()->addMinutes(30),
        ]);
    }

    public function test_expired_pending_request_is_not_in_pending_but_is_labeled_and_filterable_as_expired(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-26 09:13:00', 'Asia/Tehran'));
        $expired = $this->approval(3160, ['requested_at' => now()->subHours(12), 'expires_at' => now()->startOfDay()]);

        $pending = $this->service->inbox($this->manager, 'pending');
        $all = $this->service->inbox($this->manager, 'all');
        $expiredInbox = $this->service->inbox($this->manager, 'expired');

        $this->assertSame(0, $this->service->pendingCount($this->manager));
        $this->assertSame(0, $pending->total());
        $this->assertSame(1, $all->total());
        $this->assertSame('expired', $all->first()->display_status);
        $this->assertSame(1, $expiredInbox->total());
        $this->assertSame($expired->id, $expiredInbox->first()->id);
    }

    public function test_unexpired_pending_request_remains_in_the_default_pending_inbox(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-25 21:30:00', 'Asia/Tehran'));
        pendingQuotaFixture($this->manager, $this->requester);
        $pending = $this->service->inbox($this->manager);

        $this->assertSame(1, $pending->total());
        $this->assertSame('pending', $pending->first()->display_status);
        $this->assertSame(1, $this->service->pendingCount($this->manager));
    }

    public function test_team_assignment_scopes_every_filter_badge_and_detail_after_transfer(): void
    {
        $other = User::factory()->create(['is_active' => true, 'can_access_erp' => true, 'is_seller' => true]);
        $visible = pendingQuotaFixture($this->manager, $this->requester);
        $visible->update(['seller_id' => null]);
        $unrelated = $this->approval(3162, ['requester_id' => $other->id]);
        $this->approval(3163, ['seller_id' => $other->id]);
        $this->approval(3164, ['requester_id' => $this->manager->id, 'seller_id' => $this->manager->id]);
        $this->approval(3165, ['approver_id' => $other->id]);
        $access = app(SalesQuotaAccess::class);

        $this->assertSame([$visible->id], $this->service->inbox($this->manager, 'all')->pluck('id')->all());
        $this->assertSame(1, $this->service->pendingCount($this->manager));
        $this->assertSame([$this->requester->id], $access->inboxSellers($this->manager)->pluck('id')->all());
        $this->assertSame(1, $this->service->inbox($this->manager, ['seller_id' => $this->requester->id])->total());
        $this->assertSame(0, $this->service->inbox($this->manager, ['seller_id' => $other->id])->total());
        $this->assertSame(0, $this->service->inbox($this->manager, ['q' => $unrelated->uuid])->total());

        $show = 'commercial.sales-activity.quota-requests.show';
        $this->actingAs($this->manager)->getJson(route($show, $unrelated->uuid))->assertNotFound();
        $this->supervisor->update(['manager_id' => $other->id]);
        $this->assertSame(0, $this->service->inbox($this->manager, 'all')->total());
        $this->assertSame(0, $this->service->pendingCount($this->manager));
        $this->assertTrue($access->inboxSellers($this->manager)->isEmpty());
        $this->getJson(route($show, $visible->uuid))->assertNotFound();
    }

    public function test_sales_activity_viewer_cannot_read_the_quota_detail_or_count_without_direct_approval_permission(): void
    {
        $this->manager->permissions()->detach(AccessPermission::where('key', SalesQuotaAccess::APPROVE_PERMISSION)->firstOrFail()->id);
        $request = $this->approval(3161);
        $this->actingAs($this->manager->fresh())
            ->getJson(route('commercial.sales-activity.quota-requests.show', $request->uuid))->assertForbidden();
        $this->getJson(route('commercial.sales-activity.quota-requests.pending-count'))->assertForbidden();
    }
}
