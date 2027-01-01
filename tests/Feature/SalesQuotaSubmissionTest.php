<?php

namespace Tests\Feature;

use App\Models\{AccessPermission, Customer, PreinvoiceOrder, ProductVariant, SalesQuotaApproval, User, Warehouse, WarehouseSalesLimitRule};
use App\Services\PreinvoiceDiscountService;
use App\Services\SalesActivity\Access;
use App\Services\{SalesQuotaAccess, SalesQuotaApprovalService, SalesQuotaSubmission, WarehouseSalesLimits, WarehouseStockService, WeeklySalesQuotaPeriod};
use App\Support\PermissionCatalog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\{DB, Http};
use Illuminate\Support\Str;
use Tests\TestCase;

require_once __DIR__.'/../Support/LargePayloadFixtures.php';

final class SalesQuotaSubmissionTest extends TestCase
{
    use RefreshDatabase;

    private User $seller;
    private User $manager;
    private PreinvoiceOrder $order;
    private array $line;
    private string $baseVersion;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(now()->setDate(2026, 12, 15)->setTime(16, 0));
        config([
            'sales_workflow.enabled' => true, 'services.request_driven_site_stock' => false,
            'sms.default' => 'melipayamak', 'services.melipayamak.token' => 'test-only-fake-token',
            'services.melipayamak.body_id' => '901', 'sales-approval.sms_pattern' => '902',
            'sales-quota.request_pattern' => '903', 'sales-quota.otp_pattern' => '904',
            'sales-quota.result_pattern' => '905',
        ]);
        Http::preventStrayRequests();
        Http::fake(['*' => Http::response(['recId' => 1])]);
        PermissionCatalog::syncToDatabase();
        $active = ['is_active' => true, 'can_access_erp' => true, 'profile_contact_phone' => null];
        $this->manager = User::factory()->create($active + ['phone' => '09121110001']);
        $this->manager->permissions()->attach(AccessPermission::whereIn('key', [
            SalesQuotaAccess::APPROVE_PERMISSION, Access::VIEW,
        ])->pluck('id'));
        $this->seller = User::factory()->create($active + ['manager_id' => $this->manager->id, 'is_seller' => true]);
        $this->seller->permissions()->attach(AccessPermission::where('key', 'page.sales.preinvoices')->firstOrFail()->id);
        $this->actingAs($this->seller);
        $customer = Customer::factory()->create(['is_active' => true]);
        $customer->assignment()->create(['seller_id' => $this->seller->id]);
        $this->line = ['quantity' => 40] + largePayloadProducts(1)[0];
        WarehouseStockService::set(WarehouseStockService::centralWarehouseId(), $this->line['id'], $this->line['variant_id'], 100);
        WarehouseSalesLimitRule::create([
            'request_key' => (string) Str::uuid(), 'target_name' => 'Weekly customer quota',
            'settings' => [
                'level' => WeeklySalesQuotaPeriod::LEVEL, 'scope' => 'customer', 'period' => 'week',
                'allocation' => 'each', 'mode' => 'percent', 'percent_bps' => 3000, 'minimum' => 0,
                'stock_basis' => 'weekly_snapshot', 'start_mode' => 'now', 'weekly_starts_at' => now()->toDateTimeString(),
                'override_enabled' => true, 'override_percent_bps' => 5000, 'override_approver_user_id' => $this->manager->id,
            ],
            'snapshot' => [], 'version' => 1, 'enabled_at' => now(),
            'created_by' => $this->manager->id, 'updated_by' => $this->manager->id,
        ]);
        app(WeeklySalesQuotaPeriod::class)->prepareActive();

        $saved = $this->postJson(route('preinvoice.autosave'), [
            'reservation_token' => (string) Str::uuid(), 'customer_id' => $customer->id,
            'customer_name' => 'مشتری آزمایشی', 'customer_mobile' => $customer->mobile,
            'payment_terms_note' => 'تسویه نقدی', 'products' => [$this->line],
        ])->assertOk()->json();
        $this->order = PreinvoiceOrder::where('uuid', $saved['uuid'])->firstOrFail();
        $this->baseVersion = $saved['version'];
        $this->assertSame(60, $this->freeStock());
    }

    private function freeStock(): int
    {
        return WarehouseStockService::available(WarehouseStockService::centralWarehouseId(), $this->line['id'], $this->line['variant_id']);
    }

    private function requestQuota(bool $autoSubmit = true): SalesQuotaApproval
    {
        $input = [
            'draft_uuid' => $this->order->uuid, 'customer_id' => $this->order->customer_id,
            'products' => $this->order->items()->get()->map(fn ($item) => [
                'id' => $item->product_id, 'variety_id' => $item->variant_id,
                'source_warehouse_id' => $item->source_warehouse_id, 'quantity' => $item->quantity,
            ])->all(),
        ];
        $preview = $this->postJson(route('preinvoice.quota-requests.preview'), $input)->assertOk()->json();
        $this->assertSame('approval_required', $preview['status']);
        $input['document_version'] = $preview['document_version'];
        if ($autoSubmit) $input['auto_submit'] = 1;
        $id = $this->postJson(route('preinvoice.quota-requests.store'), $input + [
            'reason' => 'نیاز مشتری به تعداد بیشتر', 'request_key' => (string) Str::uuid(),
        ])->assertOk()->json('request_id');
        $approval = SalesQuotaApproval::findOrFail($id);
        $this->assertSame($autoSubmit ? SalesQuotaSubmission::snapshot($this->order) : null, $approval->submit_version);
        $this->actingAs($this->manager);
        return $approval;
    }

    private function approve(SalesQuotaApproval $approval): SalesQuotaApproval
    {
        return app(SalesQuotaApprovalService::class)->approveSystem($this->manager, $approval->uuid, $approval->version);
    }

    private function assertManualSubmissionAvailable(SalesQuotaApproval $approval): void
    {
        $this->assertSame('approved', $approval->status);
        $this->assertNull($approval->consumed_at);
        $this->assertNull($approval->auto_submitted_at);
        $this->assertSame(PreinvoiceOrder::STATUS_DRAFT, $this->order->refresh()->status);
        $this->assertNull($this->order->sales_limit_submitted_at);
        $this->assertNull($this->order->sales_stage);
        $this->assertSame(60, $this->freeStock());
        $this->assertDatabaseHas('preinvoice_draft_reservations', [
            'token' => $this->order->draft_token, 'released_at' => null, 'quantity' => 40,
        ]);
        $this->assertDatabaseMissing('preinvoice_draft_reservations', ['reservation_scope' => 'official']);
    }

    public function test_final_approval_converts_the_sellers_hold_once_and_queues_the_same_order_for_manager_review(): void
    {
        $approval = $this->approve($this->requestQuota());
        $this->assertSame('consumed', $approval->status);
        $this->assertNotNull($approval->auto_submitted_at);
        $this->assertNotNull($approval->consumed_at);
        app(SalesQuotaSubmission::class)->submit($approval, $this->manager);
        $order = $this->order->refresh();
        $this->assertSame(PreinvoiceOrder::STATUS_PENDING_FINANCE, $order->status);
        $this->assertSame('manager', $order->sales_stage);
        $this->assertFalse($order->is_auto_draft);
        $this->assertSame($order->draft_token, $order->submission_token);
        $this->assertSame($this->seller->id, (int) $order->created_by);
        $this->assertSame($this->seller->id, (int) $order->seller_id);
        $this->assertTrue(now()->addHours(24)->equalTo($order->stock_frozen_until));
        $this->assertNotNull($order->sales_limit_submitted_at);
        $this->assertCount(1, $order->sales_history);
        $this->assertSame('تسویه نقدی', $order->sales_history[0]['note']);
        $this->assertSame($this->manager->id, $order->sales_history[0]['user_id']);
        $this->assertSame($this->manager->id, (int) $order->reviews()->sole()->user_id);
        $this->assertSame(60, $this->freeStock());
        $this->assertDatabaseCount('preinvoice_orders', 1);
        $this->assertDatabaseCount('preinvoice_draft_reservations', 2);
        $this->assertDatabaseHas('preinvoice_draft_reservations', [
            'preinvoice_order_id' => $order->id, 'user_id' => $this->seller->id, 'reservation_scope' => 'official',
            'expires_at' => $order->stock_frozen_until, 'quantity' => 40,
        ]);
        $this->assertDatabaseHas('preinvoice_draft_reservations', [
            'token' => $order->draft_token, 'release_reason' => 'submitted_to_manager', 'released_by' => $this->manager->id,
        ]);
        $this->actingAs($this->seller)->getJson(route('preinvoice.quota-requests.status', $order->uuid))
            ->assertOk()->assertJsonPath('submitted_to_manager', true)->assertJsonPath('status', 'consumed');
    }

    public function test_shared_reviewer_can_complete_an_existing_submission_without_a_second_hold(): void
    {
        $approval = $this->requestQuota();
        $delegate = User::factory()->create(['phone' => '09121110009', 'profile_contact_phone' => null,
            'can_access_erp' => true, 'is_active' => true]);
        $delegate->permissions()->sync($this->manager->permissions()->get()->modelKeys());
        config([
            'sales-quota.all_sellers_approver_id' => $this->manager->id,
            'sales-quota.all_sellers_approver_phone' => $this->manager->phone,
            'sales-quota.delegate_id' => $delegate->id, 'sales-quota.delegate_phone' => $delegate->phone,
        ]);
        $this->actingAs($delegate);
        $service = app(SalesQuotaApprovalService::class);
        $result = $service->approveSystem($delegate, $approval->uuid, $approval->version);
        $this->assertSame('consumed', $result->status);
        $this->assertNull($result->delegate_otp);
        $this->assertSame($delegate->id, (int) $result->approved_by);
        $this->assertSame('manager', $this->order->refresh()->sales_stage);
        $this->assertSame($delegate->id, (int) $this->order->reviews()->sole()->user_id);
        $this->assertSame(60, $this->freeStock());
        $this->assertDatabaseCount('preinvoice_draft_reservations', 2);
    }

    public function test_system_approval_submits_the_existing_draft_once_and_preserves_its_reservation(): void
    {
        $approval = $this->requestQuota();
        $reviewer = User::factory()->create(['phone' => '09121110008', 'profile_contact_phone' => null,
            'can_access_erp' => true, 'is_active' => true]);
        $reviewer->permissions()->sync($this->manager->permissions()->get()->modelKeys());
        config(['sales-quota.all_sellers_approver_id' => $this->manager->id,
            'sales-quota.all_sellers_approver_phone' => $this->manager->phone,
            'sales-quota.system_reviewer_ids' => [$reviewer->id]]);
        $this->actingAs($reviewer);
        $decision = app(SalesQuotaApprovalService::class)->approveSystem($reviewer, $approval->uuid, $approval->version);
        $this->assertSame('consumed', $decision->status);
        $this->assertNotNull($decision->system_approved_at);
        $this->assertNull($decision->otp_verified_at);
        $this->assertNotNull($decision->auto_submitted_at);
        $this->assertSame('manager', $this->order->refresh()->sales_stage);
        $this->assertSame($reviewer->id, (int) $this->order->reviews()->sole()->user_id);
        $this->assertSame(60, $this->freeStock());
        $this->assertDatabaseCount('preinvoice_draft_reservations', 2);
    }

    public function test_approval_without_the_sellers_consent_does_not_submit(): void
    {
        $this->assertManualSubmissionAvailable($this->approve($this->requestQuota(false)));
    }

    private function prepareFullStockRequest(): array
    {
        $executive = User::factory()->create([
            'is_active' => true, 'can_access_erp' => true, 'phone' => '09121110003', 'profile_contact_phone' => null,
        ]);
        $executive->permissions()->attach(AccessPermission::where('key', Access::VIEW)->firstOrFail()->id);
        config(['sales-quota.executive_user_id' => $executive->id]);
        $this->line['quantity'] = 100;
        $this->postJson(route('preinvoice.autosave'), [
            'draft_uuid' => $this->order->uuid, 'base_version' => $this->baseVersion, 'edit_existing_draft' => true,
            'reservation_token' => $this->order->draft_token, 'customer_id' => $this->order->customer_id,
            'customer_name' => $this->order->customer_name, 'customer_mobile' => $this->order->customer_mobile,
            'payment_terms_note' => $this->order->payment_terms_note, 'products' => [$this->line],
        ])->assertOk();
        $this->order->refresh();
        $this->assertSame(0, $this->freeStock());
        $pending = $this->requestQuota();
        $this->assertTrue($pending->requiresExecutive());
        return [$executive, $pending];
    }

    public function test_emergency_approval_from_the_manager_drawer_books_stock_once_with_the_actual_final_reviewer(): void
    {
        $reviewer = User::factory()->create(['is_active' => true, 'can_access_erp' => true]);
        $reviewer->permissions()->sync($this->manager->permissions()->get()->modelKeys());
        config([
            'sales-quota.all_sellers_approver_id' => $this->manager->id,
            'sales-quota.all_sellers_approver_phone' => $this->manager->phone,
            'sales-quota.system_reviewer_ids' => [$reviewer->id],
            'sales-quota.emergency_reviewer_id' => $reviewer->id,
        ]);
        [$executive, $pending] = $this->prepareFullStockRequest();
        $service = app(SalesQuotaApprovalService::class);
        $forwarded = $service->forward($this->manager, $pending->uuid, $pending->version);
        $url = route('commercial.sales-activity.quota-requests.approve', $forwarded->uuid);
        $payload = ['version' => $forwarded->version, 'emergency_approve' => true];
        $this->actingAs($reviewer)->postJson($url, $payload)->assertUnprocessable()->assertJsonValidationErrors('reason');
        $this->assertDatabaseMissing('preinvoice_draft_reservations', ['reservation_scope' => 'official']);
        $payload['reason'] = 'نیاز فوری مشتری و غیبت مدیر اجرایی';
        $this->postJson($url, $payload)->assertOk()->assertJsonPath('status', 'consumed');
        $this->postJson($url, $payload)->assertStatus(409);
        $this->assertSame('consumed', $forwarded->refresh()->status);
        $this->assertTrue($forwarded->hasVerifiedDecision());
        $this->assertNotNull($forwarded->auto_submitted_at);
        $this->assertSame($executive->id, (int) $forwarded->executive_id);
        $this->assertSame($this->manager->id, (int) $forwarded->forwarded_by);
        $this->assertNull($forwarded->manager_delegate_id);
        $this->assertSame($reviewer->id, (int) $forwarded->decided_by);
        $this->assertSame('manager', $this->order->refresh()->sales_stage);
        $this->assertSame($reviewer->id, (int) $this->order->reviews()->sole()->user_id);
        $this->assertSame(0, $this->freeStock());
        $this->assertDatabaseCount('preinvoice_draft_reservations', 2);
        $this->assertDatabaseHas('preinvoice_draft_reservations', [
            'preinvoice_order_id' => $this->order->id, 'reservation_scope' => 'official',
            'quantity' => 100, 'user_id' => $this->seller->id, 'released_at' => null,
        ]);
        Http::assertNotSent(fn (Request $request) => ($request['bodyId'] ?? null) === 904);
    }

    public function test_selling_all_stock_requires_referral_then_executive_decision_and_submits_once(): void
    {
        [$executive, $pending] = $this->prepareFullStockRequest();
        $service = app(SalesQuotaApprovalService::class);
        $forwarded = $service->forward($this->manager, $pending->uuid, $pending->version, 'لطفاً فروش کل موجودی را بررسی کنید.');
        $this->assertSame('pending', $forwarded->status);
        $this->assertSame($this->manager->id, (int) $forwarded->forwarded_by);
        $this->assertSame($executive->id, $forwarded->currentReviewerId());
        $this->assertSame(PreinvoiceOrder::STATUS_DRAFT, $this->order->refresh()->status);
        $this->assertDatabaseMissing('preinvoice_draft_reservations', ['reservation_scope' => 'official']);
        $this->actingAs($executive);
        $result = $service->approveSystem($executive, $forwarded->uuid, $forwarded->version);
        Http::assertNotSent(fn (Request $request) => ($request['bodyId'] ?? null) === 904);
        $this->assertTrue($result->hasVerifiedDecision());
        $this->assertNull($result->otp_verified_at);
        $this->assertSame('consumed', $result->status);
        $this->assertNotNull($result->auto_submitted_at);
        $this->assertSame($executive->id, (int) $result->decided_by);
        // Even a stale in-memory decision cannot issue a second reservation.
        app(SalesQuotaSubmission::class)->submit($result->fresh()->forceFill(['status' => 'approved']), $executive);
        $this->assertSame(0, $this->freeStock());
        $this->assertSame('manager', $this->order->refresh()->sales_stage);
        $this->assertSame($executive->id, (int) $this->order->reviews()->sole()->user_id);
        $this->assertDatabaseCount('preinvoice_orders', 1);
        $this->assertDatabaseCount('preinvoice_draft_reservations', 2);
        $this->assertDatabaseHas('preinvoice_draft_reservations', [
            'preinvoice_order_id' => $this->order->id, 'reservation_scope' => 'official',
            'quantity' => 100, 'user_id' => $this->seller->id, 'released_at' => null,
        ]);
    }

    public function test_edits_outside_quota_identity_require_a_new_manual_submission(): void
    {
        $pending = $this->requestQuota();
        $this->order->update(['payment_terms_note' => 'تسویه چکی']);
        $this->assertManualSubmissionAvailable($this->approve($pending));
        $this->assertSame('تسویه چکی', $this->order->payment_terms_note);
    }

    public function test_consent_cannot_be_attached_to_a_different_draft_than_the_preview(): void
    {
        $input = ['draft_uuid' => $this->order->uuid, 'customer_id' => $this->order->customer_id];
        $version = $this->postJson(route('preinvoice.quota-requests.preview'), $input)->assertOk()->json('document_version');
        $this->order->update(['payment_terms_note' => 'تسویه چکی']);
        $this->postJson(route('preinvoice.quota-requests.store'), $input + [
            'document_version' => $version, 'auto_submit' => 1,
            'reason' => 'نیاز مشتری به تعداد بیشتر', 'request_key' => (string) Str::uuid(),
        ])->assertConflict();
        $this->assertDatabaseCount('warehouse_sales_limit_approvals', 0);
    }

    public function test_submission_rechecks_the_sellers_access_to_the_customer(): void
    {
        $pending = $this->requestQuota();
        $this->order->customer->assignment()->update(['seller_id' => $this->manager->id]);
        $this->assertManualSubmissionAvailable($this->approve($pending));
    }

    public function test_a_stock_count_started_after_the_request_keeps_the_order_in_draft(): void
    {
        $pending = $this->requestQuota();
        DB::table('inventory_count_freezes')->where('id', 1)->update(['enabled' => true, 'all_products' => true]);
        $this->assertManualSubmissionAvailable($this->approve($pending));
    }

    public function test_showroom_shortage_rolls_back_the_already_consumed_central_quota(): void
    {
        // The extra row is outside the weekly rule and no longer has a temporary hold.
        $showroom = Warehouse::firstOrCreate(['type' => 'showroom'], ['name' => 'شوروم', 'is_active' => true]);
        $this->order->items()->create([
            'product_id' => $this->line['id'], 'variant_id' => $this->line['variant_id'],
            'source_warehouse_id' => $showroom->id, 'quantity' => 1, 'price' => $this->line['price'],
            'line_total' => $this->line['price'], 'sort_order' => 2,
        ]);
        app(PreinvoiceDiscountService::class)->applyToOrder($this->order->refresh(), []);
        $this->assertManualSubmissionAvailable($this->approve($this->requestQuota()));
    }

    public function test_catalog_price_changes_are_not_silently_accepted(): void
    {
        $pending = $this->requestQuota();
        ProductVariant::whereKey($this->line['variant_id'])->update(['sell_price' => $this->line['price'] + 10]);
        $this->assertManualSubmissionAvailable($this->approve($pending));
        $this->assertSame($this->line['price'], $this->order->items()->sole()->price);
    }

    public function test_independent_limit_rolls_back_consumption_and_restores_the_original_temporary_hold(): void
    {
        $pending = $this->requestQuota();
        $daily = app(WarehouseSalesLimits::class)->save([
            'level' => 'variant', 'target_id' => $this->line['variant_id'], 'target_ids' => [$this->line['variant_id']],
            'allocation' => 'each', 'mode' => 'count', 'fixed' => 3, 'percent_bps' => null, 'minimum' => 0,
            'scope' => 'customer', 'period' => 'day',
        ], (string) Str::uuid(), $this->manager->id);
        $daily->forceFill(['enabled_at' => now()])->save();
        $this->assertManualSubmissionAvailable($this->approve($pending));
    }
}
