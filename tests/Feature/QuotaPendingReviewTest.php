<?php

namespace Tests\Feature;

use App\Models\{AccessPermission, PreinvoiceOrder, SalesQuotaApproval, User, WarehouseStock};
use App\Services\SalesActivity\Access;
use App\Services\{SalesQuotaAccess, SalesQuotaApprovalService};
use App\Support\PermissionCatalog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

require_once __DIR__.'/../Support/QuotaInboxFixtures.php';

class QuotaPendingReviewTest extends TestCase
{
    use RefreshDatabase;

    private User $manager;
    private User $seller;
    private SalesQuotaApproval $approval;
    private SalesQuotaApprovalService $service;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(now()->setDate(2026, 12, 15)->setTime(16, 0));
        PermissionCatalog::syncToDatabase();
        $attrs = ['is_active' => true, 'can_access_erp' => true, 'profile_contact_phone' => null];
        $this->manager = User::factory()->create($attrs + ['phone' => '09121110001']);
        $this->manager->permissions()->attach(AccessPermission::whereIn('key', [
            SalesQuotaAccess::APPROVE_PERMISSION, Access::VIEW,
        ])->pluck('id')->all());
        $this->seller = User::factory()->create($attrs + ['manager_id' => $this->manager->id]);
        $this->seller->permissions()->attach(AccessPermission::where('key', 'page.sales.preinvoices')->firstOrFail()->id);
        config(['sales-quota.all_sellers_approver_id' => $this->manager->id, 'sales-quota.all_sellers_approver_phone' => $this->manager->phone]);
        $this->service = app(SalesQuotaApprovalService::class);
        $this->approval = pendingQuotaFixture($this->manager, $this->seller);
    }

    private function assertVisibility(bool $visible): void
    {
        $status = $visible ? 'pending' : 'stale';
        $this->assertSame($status, $this->service->displayStatus($this->approval));
        $this->assertSame((int) $visible, $this->service->pendingCount($this->manager));
        $this->assertSame((int) $visible, $this->service->inbox($this->manager, 'pending')->total());
        $this->assertSame((int) !$visible, $this->service->inbox($this->manager, 'stale')->total());
        $this->assertSame($status, $this->service->inbox($this->manager, 'all')->first()->display_status);
        $this->assertSame('pending', $this->approval->fresh()->status);
        $this->assertSame(1, $this->approval->fresh()->version);
    }

    public function test_live_stock_excludes_unfulfillable_requests_without_invalidating_a_review_or_waiting_for_cron(): void
    {
        WarehouseStock::query()->update(['quantity' => 98]);
        $this->assertVisibility(true);
        WarehouseStock::query()->update(['quantity' => 90]);
        $this->assertVisibility(false);
        WarehouseStock::query()->update(['quantity' => 98]);
        $this->assertVisibility(true);
    }

    public function test_changed_order_or_lost_requester_access_hides_pending_without_writes(): void
    {
        $order = $this->approval->order;
        $order->items()->update(['quantity' => 95]);
        $this->assertVisibility(false);
        $order->items()->update(['quantity' => 98]);
        $this->assertVisibility(true);
        $this->seller->permissions()->detach();
        $this->assertVisibility(false);
    }

    private function line(): array
    {
        $item = $this->approval->items_snapshot[0];
        return ['id' => $item['product_id'], 'variety_id' => $item['variant_id'], 'quantity' => 98, 'price' => 1001];
    }

    private function reserve(PreinvoiceOrder $order, string $scope, int $quantity, bool $tokenOnly = false): int
    {
        $item = $this->approval->items_snapshot[0];
        return DB::table('preinvoice_draft_reservations')->insertGetId([
            'preinvoice_order_id' => $tokenOnly ? null : $order->id, 'token' => $order->draft_token ?: (string) Str::uuid(),
            'product_id' => $item['product_id'], 'variant_id' => $item['variant_id'], 'user_id' => $order->created_by,
            'quantity' => $quantity, 'reservation_scope' => $scope, 'created_at' => now(), 'expires_at' => now()->addDay(),
        ]);
    }

    public function test_usage_changes_only_hide_the_affected_customer_until_the_hold_is_released(): void
    {
        $second = pendingQuotaFixture($this->manager, $this->seller, $this->line());
        $otherOrder = largePayloadOrder($this->seller, [['quantity' => 1] + $this->line()]);
        $otherOrder->forceFill([
            'customer_id' => $this->approval->customer_id, 'status' => PreinvoiceOrder::STATUS_PENDING_FINANCE,
            'sales_limit_submitted_at' => now(), 'stock_frozen_until' => now()->addDay(),
        ])->save();
        $hold = $this->reserve($otherOrder, 'official', 1);
        $this->assertSame('stale', $this->service->displayStatus($this->approval));
        $this->assertSame(1, $this->service->pendingCount($this->manager));
        $this->assertSame([$second->id], $this->service->inbox($this->manager, 'pending')->pluck('id')->all());
        $this->assertSame([$this->approval->id], $this->service->inbox($this->manager, 'stale')->pluck('id')->all());
        DB::table('preinvoice_draft_reservations')->where('id', $hold)->update(['released_at' => now()]);
        $this->assertSame(2, $this->service->pendingCount($this->manager));
    }

    public function test_manager_dashboard_and_badge_work_with_a_token_only_online_hold(): void
    {
        $this->manager->permissions()->attach(AccessPermission::whereIn('key', ['dashboard.view', 'page.dashboard'])->pluck('id')->all());
        $order = $this->approval->order;
        $order->forceFill(['draft_token' => (string) Str::uuid()])->save();
        WarehouseStock::query()->update(['quantity' => 90]);
        $this->reserve($order, 'temporary_online', 8, tokenOnly: true);

        $this->actingAs($this->manager)->get(route('dashboard'))
            ->assertOk()->assertSee('data-sales-quota-pending-count', false);
        $this->getJson(route('commercial.sales-activity.quota-requests.pending-count'))
            ->assertOk()->assertJsonPath('count', 1);
        $this->assertVisibility(true);
    }

    public function test_token_only_in_person_hold_is_limited_to_its_draft_and_creator(): void
    {
        $other = pendingQuotaFixture($this->manager, $this->seller, $this->line());
        $order = $this->approval->order;
        $order->forceFill(['draft_token' => (string) Str::uuid()])->save();
        WarehouseStock::query()->update(['quantity' => 90]);
        $hold = $this->reserve($order, 'temporary_in_person', 8, tokenOnly: true);

        $this->assertSame(1, $this->service->pendingCount($this->manager));
        $this->assertSame([$this->approval->id], $this->service->inbox($this->manager, 'pending')->pluck('id')->all());
        $this->assertSame([$other->id], $this->service->inbox($this->manager, 'stale')->pluck('id')->all());
        DB::table('preinvoice_draft_reservations')->where('id', $hold)->update(['user_id' => $this->manager->id]);
        $this->assertSame(0, $this->service->pendingCount($this->manager));
    }

    public function test_official_hold_requires_an_order_id_even_if_the_token_matches(): void
    {
        $order = $this->approval->order;
        $order->forceFill(['draft_token' => (string) Str::uuid()])->save();
        WarehouseStock::query()->update(['quantity' => 90]);
        $this->reserve($order, 'official', 8, tokenOnly: true);
        $this->assertVisibility(false);
    }

    public function test_live_own_hold_is_counted_once_even_when_order_and_token_both_match(): void
    {
        $order = $this->approval->order;
        $order->forceFill(['draft_token' => (string) Str::uuid()])->save();
        WarehouseStock::query()->update(['quantity' => 90]);
        $hold = $this->reserve($order, 'temporary_online', 5);
        $this->assertVisibility(false);
        DB::table('preinvoice_draft_reservations')->where('id', $hold)->update(['quantity' => 8]);
        $this->assertVisibility(true);
        DB::table('preinvoice_draft_reservations')->where('id', $hold)->update(['expires_at' => now()]);
        $this->assertVisibility(false);
    }

    public function test_pending_filters_and_pagination_use_live_status_before_limiting_and_do_not_query_per_order(): void
    {
        DB::enableQueryLog();
        $this->assertSame(1, $this->service->pendingCount($this->manager));
        $single = count(DB::getQueryLog());
        DB::disableQueryLog();
        $line = $this->line();
        $permission = AccessPermission::where('key', 'page.sales.preinvoices')->firstOrFail();
        for ($i = 0; $i < 21; $i++) {
            $seller = User::factory()->create(['is_active' => true, 'can_access_erp' => true]);
            $seller->permissions()->attach($permission->id);
            $last = pendingQuotaFixture($this->manager, $seller, $line);
        }
        $last->order->items()->update(['quantity' => 10]);
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->assertSame(21, $this->service->pendingCount($this->manager));
        $this->assertLessThanOrEqual($single + 2, count(DB::getQueryLog()));
        DB::disableQueryLog();
        $first = $this->service->inbox($this->manager, 'pending');
        $this->assertSame(21, $first->total());
        $this->assertCount(20, $first);
        $this->assertNotContains($last->id, $first->pluck('id')->all());
        $this->assertSame(0, $this->service->inbox($this->manager, ['seller_id' => $seller->id])->total());
        $this->assertSame(1, $this->service->inbox($this->manager, ['seller_id' => $this->seller->id])->total());
        $this->assertSame(0, $this->service->inbox($this->manager, ['q' => $last->uuid])->total());
        $this->assertSame(1, $this->service->inbox($this->manager, ['status' => 'stale', 'q' => $last->uuid])->total());
        request()->merge(['page' => 2]);
        $second = $this->service->inbox($this->manager, 'pending');
        $this->assertCount(1, $second);
        $this->assertNotContains($second->first()->id, $first->pluck('id')->all());
    }
}
