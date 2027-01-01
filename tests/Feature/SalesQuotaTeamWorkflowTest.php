<?php

namespace Tests\Feature;

use App\Models\{AccessPermission, Customer, PreinvoiceOrder, SalesQuotaApproval, User, WarehouseSalesLimitRule, WarehouseStock};
use App\Services\SalesActivity\Access as ActivityAccess;
use App\Services\{SalesLimitGuard, SalesQuotaAccess, SalesQuotaApprovalService, SalesQuotaOutboxService, WarehouseStockService, WeeklySalesQuotaPeriod};
use App\Support\PermissionCatalog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Tests\TestCase;

require_once __DIR__.'/../Support/LargePayloadFixtures.php';

class SalesQuotaTeamWorkflowTest extends TestCase
{
    use RefreshDatabase;

    private User $manager;
    private User $requester;
    private Customer $customer;
    private PreinvoiceOrder $order;
    private SalesQuotaApprovalService $service;
    private array $row;
    private array $messages = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(now()->setDate(2026, 12, 15)->setTime(16, 0));
        config([
            'services.request_driven_site_stock' => false,
            'sms.default' => 'melipayamak', 'services.melipayamak.token' => 'test-only-fake-token',
            'services.melipayamak.body_id' => '901', 'sales-approval.sms_pattern' => '902',
            'sales-quota.request_pattern' => '903', 'sales-quota.otp_pattern' => '904',
            'sales-quota.result_pattern' => '905',
        ]);
        // Exercise the real pattern driver with an in-memory provider. Never send a real message.
        Http::preventStrayRequests();
        Http::fake(function (Request $request) {
            if (str_starts_with($request->url(), 'https://console.melipayamak.com/')) {
                $this->messages[] = $request->data();
                return Http::response(['recId' => 1]);
            }
            return Http::response([]);
        });
        PermissionCatalog::syncToDatabase();
        $attrs = ['is_active' => true, 'can_access_erp' => true, 'profile_contact_phone' => null, 'is_seller' => false];
        $manager = User::factory()->create($attrs + ['phone' => '09121110001']);
        $manager->permissions()->syncWithoutDetaching(AccessPermission::whereIn('key', [
            SalesQuotaAccess::APPROVE_PERMISSION, ActivityAccess::VIEW,
        ])->pluck('id')->all());
        $this->manager = $manager->fresh();
        $actor = User::factory()->create($attrs + ['phone' => '09121110002', 'manager_id' => $manager->id]);
        $actor->permissions()->syncWithoutDetaching([AccessPermission::where('key', 'page.sales.preinvoices')->firstOrFail()->id]);
        $this->requester = $actor->fresh();
        $this->actingAs($this->requester);
        $this->customer = Customer::factory()->create();
        $this->customer->assignment()->create(['seller_id' => $this->requester->id]);

        $this->row = ['quantity' => 98] + largePayloadProducts(1)[0];
        WarehouseStockService::set(WarehouseStockService::centralWarehouseId(), $this->row['id'], $this->row['variety_id'], 196);
        $this->order = largePayloadOrder($this->requester, [$this->row]);
        $this->order->forceFill(['uuid' => '03100', 'customer_id' => $this->customer->id, 'seller_id' => null])->save();
        WarehouseSalesLimitRule::create([
            'request_key' => (string) Str::uuid(), 'target_name' => 'تمام تنوع‌های قابل فروش انبار مرکزی',
            'settings' => [
                'level' => WeeklySalesQuotaPeriod::LEVEL, 'scope' => 'customer', 'period' => 'week',
                'allocation' => 'each', 'mode' => 'percent', 'percent_bps' => 3000, 'minimum' => 0,
                'stock_basis' => 'weekly_snapshot', 'start_mode' => 'now', 'weekly_starts_at' => now()->toDateTimeString(),
                'override_enabled' => true, 'override_percent_bps' => 5000, 'override_approver_user_id' => $manager->id,
            ],
            'snapshot' => [], 'version' => 1, 'enabled_at' => now(),
            'created_by' => $manager->id, 'updated_by' => $manager->id,
        ]);
        app(WeeklySalesQuotaPeriod::class)->prepareActive();
        $this->service = app(SalesQuotaApprovalService::class);
    }

    private function specialOrder(int $quantity = 196): array
    {
        $exec = User::factory()->create(['phone'=>'09121110003', 'profile_contact_phone'=>'09121119999',
            'can_access_erp'=>true, 'is_active'=>true]);
        $exec->permissions()->attach(AccessPermission::where('key', ActivityAccess::VIEW)->firstOrFail()->id);
        config(['sales-quota.executive_user_id'=>$exec->id,
            'sales-quota.all_sellers_approver_id'=>$this->manager->id,
            'sales-quota.all_sellers_approver_phone'=>$this->manager->phone]);
        $this->order->items()->update(['quantity'=>$quantity]);
        $approval = $this->requestException();
        return [$exec->fresh(), $approval, route('commercial.special-sales.index', ['request'=>$approval->uuid]),
            route('commercial.special-sales.decide', $approval->uuid)];
    }

    public function test_two_stage_page_enforces_referral_and_one_system_decision_and_real_stock(): void
    {
        [$exec, $approval, $detail, $post] = $this->specialOrder();
        $this->assertTrue($approval->requiresExecutive());
        $this->get($detail)->assertForbidden();
        $this->actingAs($exec)->get($detail)->assertNotFound();
        $this->post($post, ['action'=>'system_approve', 'version'=>1])->assertNotFound();
        $this->actingAs($this->manager)->get(route('commercial.special-sales.index'))->assertOk()->assertSee('نیاز به ارجاع');
        $this->get($detail)->assertOk()->assertSee('ارجاع به مدیر داخلی')->assertDontSee('دریافت کد تأیید');
        $this->postJson($post, ['action'=>'system_approve', 'version'=>1])
            ->assertUnprocessable()->assertJsonValidationErrors('request');
        $this->post($post, ['action'=>'forward','version'=>1,'reason'=>'فروش یکجای موجودی'])->assertRedirect();
        $this->post($post, ['action'=>'forward','version'=>1])->assertRedirect($detail)->assertSessionHas('quota_conflict');
        $this->post($post, ['action'=>'reject','version'=>2,'reason'=>'عدم موافقت'])->assertNotFound();
        $this->assertSame(0, $this->service->pendingCount($this->manager));
        $this->assertSame(1, $this->service->pendingCount($exec));
        $this->assertSame(1, app(SalesQuotaOutboxService::class)->dispatch()['sent']);
        $this->assertSame($exec->phone, $this->messages[0]['to']);
        $this->actingAs($this->requester)->getJson(route('preinvoice.quota-requests.status', '03100'))
            ->assertOk()->assertJsonPath('stage','executive')->assertJsonPath('requires_executive',true);
        $this->assertValidationError('sales_quota', fn () => DB::transaction(fn () => $this->checkSubmission()));
        $this->actingAs($exec)->get($detail)->assertOk()->assertSee('فروش یکجای موجودی')
            ->assertSee('تأیید نهایی فروش ویژه')->assertDontSee('دریافت کد تأیید');
        $this->post($post, ['action'=>'system_approve','version'=>2])->assertRedirect();
        $this->assertCount(1, $this->messages);
        $this->assertTrue($approval->fresh()->hasVerifiedDecision());
        $this->assertSame('approved',$approval->refresh()->status);
        $this->assertSame($exec->id,(int)$approval->approved_by);
        $this->postJson($post, ['action'=>'system_approve','version'=>2])->assertStatus(409);
        $this->actingAs($this->requester);
        DB::transaction(fn () => $this->checkSubmission());
        $this->assertSame('consumed', $approval->refresh()->status);
        $this->assertValidationError('sales_quota', fn () => DB::transaction(fn () => $this->checkSubmission()));
    }

    public function test_manager_can_refer_from_the_unified_queue_once_without_a_final_decision(): void
    {
        config(['sales_workflow.enabled' => true]);
        $this->manager->permissions()->attach(AccessPermission::where('key', 'page.sales.manager_review')->sole()->id);
        $this->manager = $this->manager->fresh();
        [$exec, $approval, , $post] = $this->specialOrder(99);
        $show = route('commercial.sales-activity.quota-requests.show', $approval->uuid);
        $data = ['action'=>'forward', 'version'=>1, 'reason'=>'فروش یکجای موجودی'];
        $this->actingAs($this->requester)->postJson($post, $data)->assertForbidden();
        $this->actingAs($this->manager)->get(route('sales-workflow.index', ['filter' => 'quota']))
            ->assertRedirect(route('commercial.special-sales.index'));
        $detail = route('commercial.special-sales.index', ['request' => $approval->uuid]);
        $this->get($show)->assertRedirect($detail);
        $this->get($detail)->assertOk()->assertSee('ارجاع به مدیر داخلی')
            ->assertDontSee('value="system_approve"', false);
        $this->assertSame(0, $this->service->inbox($this->manager, 'history')->total());
        $this->postJson($post, $data)->assertOk()->assertJson([
            'ok'=>true, 'uuid'=>$approval->uuid, 'version'=>2, 'status'=>'pending', 'stage'=>'executive',
        ]);
        $this->assertSame($data['reason'], $approval->refresh()->forward_note);
        $this->assertSame($exec->id, (int) $approval->executive_id);
        $this->assertNull($approval->approved_by);
        $this->assertSame(0, $this->service->pendingCount($this->manager));
        $this->assertSame(1, $this->service->pendingCount($exec));
        $this->postJson($post, $data)->assertStatus(409);
        $this->get($detail)->assertOk()->assertDontSee('value="forward"', false);
        $this->assertSame(1, $this->service->inbox($this->manager, 'history')->total());
        $this->assertSame(0, $this->service->inbox($exec, 'history')->total());
        $this->assertSame([], $this->messages);
    }

    public function test_changed_order_warns_instead_of_showing_a_success_notice_on_the_review_page(): void
    {
        [, $approval, , $post] = $this->specialOrder(120);
        $this->order->items()->update(['quantity'=>130]);
        $this->actingAs($this->manager)->post($post, ['action'=>'forward', 'version'=>1])
            ->assertRedirect(route('commercial.special-sales.index'))
            ->assertSessionHas('quota_conflict')
            ->assertSessionMissing('quota_notice');
        $this->assertNull($approval->refresh()->executive_id);
        $this->assertSame('stale', $approval->status);
    }

    public function test_changed_order_does_not_report_a_successful_activity_referral(): void
    {
        [, $approval, , $post] = $this->specialOrder(120);
        $this->order->items()->update(['quantity'=>130]);
        $this->actingAs($this->manager)->postJson($post, ['action'=>'forward', 'version'=>1])
            ->assertStatus(409)->assertJson(['ok'=>false, 'status'=>'stale', 'stage'=>null]);
        $this->assertNull($approval->refresh()->executive_id);
        $this->assertNull($approval->forwarded_at);
        $this->assertSame([], $this->messages);
    }

    public function test_executive_rejection_and_seller_retry_keep_original_draft(): void
    {
        [$exec,$approval,$detail,$post] = $this->specialOrder(99);
        $this->actingAs($this->manager)->post($post,['action'=>'forward','version'=>1])->assertRedirect();
        $this->actingAs($exec)->postJson($post,['action'=>'reject','version'=>2])->assertUnprocessable();
        $this->post($post,['action'=>'reject','version'=>2,'reason'=>'تعداد کاهش یابد'])->assertRedirect();
        $this->actingAs($this->requester)->getJson(route('preinvoice.quota-requests.status','03100'))
            ->assertOk()->assertJsonPath('status','rejected')->assertJsonPath('decision_reason','تعداد کاهش یابد');
        $this->assertSame(PreinvoiceOrder::STATUS_DRAFT, $this->order->fresh()->status);
        $this->assertFreshRequestOnSameDraft($approval,'rejected',99);
    }

    public function test_half_does_not_escalate_and_manager_still_can_decide(): void
    {
        [$exec, $approval, $detail, $post] = $this->specialOrder(98);
        $this->assertFalse($approval->requiresExecutive());
        $this->actingAs($this->manager)->get($detail)->assertOk()->assertSee('value="system_approve"', false)->assertDontSee('دریافت کد تأیید');
        $this->post($post,['action'=>'forward','version'=>1])->assertStatus(409);
        $this->assertSame('approved',$this->approve($approval)->status);
        $this->assertSame(0,$this->service->pendingCount($exec));
    }

    public function test_special_sale_blocked_if_stock_is_short_or_order_changes_after_referral(): void
    {
        [$exec,$approval,$detail,$post] = $this->specialOrder(150);
        $this->actingAs($this->manager)->post($post,['action'=>'forward','version'=>1])->assertRedirect();
        $this->order->items()->update(['quantity'=>151]);
        $this->actingAs($exec)->postJson($post,['action'=>'system_approve','version'=>2])->assertUnprocessable();
        $this->assertSame('stale',$approval->fresh()->status);
        $this->order->items()->update(['quantity'=>197]);
        $this->actingAs($this->requester);
        $preview=$this->service->preview($this->requester, ['draft_uuid'=>'03100']);
        $this->assertSame('stock',$preview['items'][0]['result']);
        $this->assertSame('blocked',$preview['status']);
    }

    private function requestException(array $input = []): SalesQuotaApproval
    {
        $input['draft_uuid'] = $this->order->uuid;
        $preview = $this->service->preview($this->requester, $input);
        $this->assertSame('approval_required', $preview['status']);
        $this->assertSame(58, $preview['items'][0]['normal_cap']);
        $this->assertSame(98, $preview['items'][0]['absolute_cap']);
        $input['document_version'] = $preview['document_version'];
        return $this->service->request($this->requester, $this->order->uuid, 'نیاز مشتری به تعداد بیشتر', (string) Str::uuid(), $input);
    }

    private function assertFreshRequestOnSameDraft(SalesQuotaApproval $previous, string $closedStatus, int $quantity = 98): void
    {
        $this->actingAs($this->requester);
        $replacement = $this->requestException()->fresh();
        $this->assertNotSame($previous->uuid, $replacement->uuid);
        $this->assertNotSame($previous->request_key, $replacement->request_key);
        $this->assertSame($closedStatus, $previous->fresh()->status);
        $this->assertSame('pending', $replacement->status);
        $this->assertSame($this->order->id, (int) $replacement->preinvoice_order_id);
        $this->assertSame($quantity, $replacement->items_snapshot[0]['requested']);
        $this->assertSame(0, $replacement->otp_send_count);
        $this->assertNull($replacement->otp_challenge_id);
        $this->assertNull($replacement->otp_verified_at);
        $latest = $this->service->statusForSeller($this->requester, $this->order->uuid);
        $this->assertSame($replacement->id, $latest?->id);
        $this->assertSame('pending', $latest->display_status);
        $this->assertSame(1, $this->service->pendingCount($this->manager));
        $this->assertDatabaseCount('warehouse_sales_limit_approvals', 2);
        $this->assertDatabaseHas('warehouse_sales_quota_outbox', ['approval_id' => $replacement->id, 'event_type' => 'request']);
        $this->assertSame(PreinvoiceOrder::STATUS_DRAFT, $this->order->fresh()->status);
        $this->assertDatabaseCount('preinvoice_orders', 1);
        $this->assertDatabaseCount('preinvoice_draft_reservations', 0);
    }

    private function approve(SalesQuotaApproval $approval): SalesQuotaApproval
    {
        $this->actingAs($this->manager);
        return $this->service->approveSystem($this->manager, $approval->uuid, $approval->version);
    }

    private function assertValidationError(string $field, callable $call): void
    {
        try {
            $call();
            $this->fail('Expected validation to block this action.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey($field, $e->errors());
        }
    }

    private function checkSubmission(): void
    {
        $guard = app(SalesLimitGuard::class);
        $rules = $guard->lockRules();
        $guard->check(PreinvoiceOrder::lockForUpdate()->findOrFail($this->order->id), $rules);
    }

    public function test_team_request_to_system_approval_to_seller_submission_is_atomic_and_counts_once(): void
    {
        $this->assertFalse((bool) $this->requester->is_seller);
        $pending = $this->requestException();
        $this->assertSame('pending', $pending->status);
        $duplicate = $this->service->request($this->requester, '03100', $pending->reason, $pending->request_key);
        $this->assertSame($pending->id, $duplicate->id);
        $secondClick = $this->service->request($this->requester, '03100', $pending->reason, (string) Str::uuid());
        $this->assertSame($pending->id, $secondClick->id);
        $this->assertSame($pending->request_key, $secondClick->request_key);
        $this->assertDatabaseCount('warehouse_sales_limit_approvals', 1);
        $this->assertDatabaseCount('warehouse_sales_quota_outbox', 1);
        $this->assertSame(1, app(SalesQuotaOutboxService::class)->dispatch()['sent']);
        $this->assertSame(903, $this->messages[0]['bodyId']);
        $this->assertSame($this->manager->phone, $this->messages[0]['to']);
        $this->assertSame(['03100', $this->requester->name], $this->messages[0]['args']);
        $this->assertValidationError('sales_quota', fn () => DB::transaction(fn () => $this->checkSubmission()));

        $approved = $this->approve($pending);
        $this->assertSame('approved', $approved->status);
        $this->assertSame($pending->version + 1, $approved->version);
        $this->assertNull($approved->otp_hash);
        $this->assertNull($approved->otp_verified_at);
        $this->assertNotNull($approved->system_approved_at);
        $this->assertTrue($approved->hasVerifiedDecision());
        $this->assertSame(1, app(SalesQuotaOutboxService::class)->dispatch()['sent']);
        $this->assertSame(905, $this->messages[1]['bodyId']);
        $this->assertSame($this->requester->phone, $this->messages[1]['to']);
        $this->assertSame(['03100', 'تأیید'], $this->messages[1]['args']);
        $this->assertSame(PreinvoiceOrder::STATUS_DRAFT, $this->order->fresh()->status);
        $this->assertDatabaseCount('preinvoice_draft_reservations', 0);

        // A failure later in the finance transaction must leave the approval reusable.
        $this->actingAs($this->requester);
        DB::beginTransaction();
        try {
            $this->checkSubmission();
            $this->assertSame('consumed', $approved->fresh()->status);
        } finally {
            DB::rollBack();
        }
        $this->assertSame('approved', $approved->fresh()->status);
        $this->assertNull($this->order->fresh()->sales_limit_submitted_at);
        $line = ['item_id' => $this->order->items()->sole()->id] + $this->row;
        $payload = largePayloadPost([$line], ['customer_id' => $this->customer->id, 'customer_mobile' => $this->customer->mobile]);
        $edit = route('preinvoice.draft.edit', '03100');
        $show = route('preinvoice.my.show', '03100');
        $this->from($edit)->put(route('preinvoice.draft.update', '03100'), $payload)
            ->assertRedirect($show)->assertSessionHasNoErrors();
        $this->get($show)->assertOk()->assertSee('در انتظار تایید مالی');
        $this->get($edit)->assertForbidden();
        $this->assertSame('consumed', $approved->fresh()->status);
        $this->assertNotNull($approved->fresh()->consumed_at);
        $this->assertSame(PreinvoiceOrder::STATUS_PENDING_FINANCE, $this->order->fresh()->status);
        $this->assertSame(98, (int) WarehouseStock::where('product_variant_id', $this->row['variety_id'])->value('quantity'));
        $this->assertDatabaseHas('preinvoice_draft_reservations', [
            'preinvoice_order_id' => $this->order->id, 'reservation_scope' => 'official', 'quantity' => 98,
        ]);
        $this->assertValidationError('sales_quota', fn () => DB::transaction(fn () => $this->checkSubmission()));

        $next = largePayloadOrder($this->requester, [['quantity' => 1] + $this->row]);
        $next->forceFill(['customer_id' => $this->customer->id])->save();
        $preview = $this->service->preview($this->requester, ['draft_uuid' => $next->uuid]);
        $this->assertSame('blocked', $preview['status']);
        $this->assertSame(98, $preview['items'][0]['used']);
        $this->assertSame('absolute_limit', $preview['items'][0]['result']);
    }

    public function test_finance_reviewer_without_invoice_access_gets_a_usable_receipt_on_success_and_retry(): void
    {
        $approval = $this->approve($this->requestException());
        $this->actingAs($this->requester);
        $line = ['item_id' => $this->order->items()->sole()->id] + $this->row;
        $payload = largePayloadPost([$line], [
            'customer_id' => $this->customer->id, 'customer_mobile' => $this->customer->mobile,
        ]);
        $this->put(route('preinvoice.draft.update', '03100'), $payload)->assertSessionHasNoErrors();

        $order = $this->order->fresh('items');
        $item = $order->items->sole();
        $finance = User::factory()->create(['phone' => '09121110003', 'is_active' => true, 'can_access_erp' => true]);
        $finance->permissions()->syncWithoutDetaching([
            AccessPermission::where('key', 'page.sales.preinvoice_finance_review')->firstOrFail()->id,
        ]);
        $this->actingAs($finance->fresh());
        $this->get(route('preinvoice.draft.finance.edit', $order->uuid))->assertOk();
        $state = app(\App\Services\PreinvoiceDiscountHydrator::class)->hydrateForEditing($order);
        $group = $state['product_groups'][$item->product_id];
        $review = [
            'finance_version' => \App\Support\FinanceDocumentVersion::token($order),
            'items' => [['id' => $item->id, 'quantity' => $item->quantity, 'price' => $item->price]],
            'product_discounts' => [[
                'product_id' => $item->product_id, 'type' => $group['discount_type'], 'value' => $group['discount_value'],
            ]],
            'invoice_discount_type' => $state['invoice_discount']['type'], 'invoice_discount_value' => 0,
            'edit_reason' => '', 'intent' => 'save_and_finalize',
        ];
        for ($attempt = 0; $attempt < 2; $attempt++) {
            $this->post(route('preinvoice.draft.finance.save-and-finalize', $order->uuid), [
                'finance_payload' => json_encode($review, JSON_THROW_ON_ERROR), 'finance_payload_item_count' => 1,
            ])->assertRedirect(route('preinvoice.draft.index'))->assertSessionHasNoErrors()->assertSessionHas('success');
            $this->get(route('preinvoice.draft.index'))->assertOk();
        }
        $invoice = \App\Models\Invoice::where('preinvoice_order_id', $order->id)->sole();
        $this->get(route('invoices.show', $invoice->uuid))->assertForbidden();

        // A finance actor with invoice access still lands on the invoice.
        $finance->assignRole(\Spatie\Permission\Models\Role::findOrCreate('finance', 'web'));
        $this->actingAs($finance->fresh());
        $this->post(route('preinvoice.draft.finalize', $order->uuid))
            ->assertRedirect(route('invoices.show', $invoice->uuid))->assertSessionHasNoErrors();
        $this->get(route('invoices.show', $invoice->uuid))->assertOk();
        $this->assertSame('consumed', $approval->fresh()->status);
        $this->assertSame(98, (int) WarehouseStock::where('product_variant_id', $this->row['variety_id'])->value('quantity'));

        $this->actingAs($this->requester);
        $next = largePayloadOrder($this->requester, [['quantity' => 1] + $this->row]);
        $next->forceFill(['customer_id' => $this->customer->id])->save();
        $preview = $this->service->preview($this->requester, ['draft_uuid' => $next->uuid]);
        $this->assertSame('blocked', $preview['status']);
        $this->assertSame(98, $preview['items'][0]['used']);
    }

    public function test_owner_draft_save_keeps_the_editor_and_the_detail_renders_blade_partials(): void
    {
        $line = ['item_id' => $this->order->items()->sole()->id] + $this->row;
        $payload = largePayloadPost([$line], [
            'intent' => 'draft', 'customer_id' => $this->customer->id, 'customer_mobile' => $this->customer->mobile,
        ]);
        $edit = route('preinvoice.draft.edit', '03100');
        $this->from($edit)->put(route('preinvoice.draft.update', '03100'), $payload)
            ->assertRedirect($edit)->assertSessionHasNoErrors();
        $this->assertSame(PreinvoiceOrder::STATUS_DRAFT, $this->order->fresh()->status);
        $this->get(route('preinvoice.my.show', '03100'))->assertOk()
            ->assertSee($this->order->items()->sole()->product->name)->assertDontSee('@include(', false);
    }

    public function test_wrong_version_and_changed_order_cannot_be_approved(): void
    {
        $pending = $this->requestException();
        $this->actingAs($this->manager)->postJson(route('commercial.special-sales.decide', $pending->uuid),
            ['action'=>'system_approve','version'=>$pending->version + 1])->assertStatus(409);
        $this->assertSame([], $this->messages);
        $this->assertSame('pending', $pending->fresh()->status);
        $this->order->items()->update(['quantity' => 97]);
        $this->assertValidationError('request', fn () => $this->approve($pending));
        $this->assertSame('stale', $pending->fresh()->status);
        $this->assertNull($pending->fresh()->otp_hash);
        $this->assertFreshRequestOnSameDraft($pending, 'stale', 97);
        $this->assertSame(98, $pending->fresh()->items_snapshot[0]['requested']);
    }

    public function test_a_seller_outside_the_team_blocks_the_request_and_reassignment_revokes_inbox_access(): void
    {
        $outsider = User::factory()->create(['manager_id' => null, 'is_active' => true, 'can_access_erp' => true]);
        $this->order->forceFill(['seller_id' => $outsider->id])->save();
        $this->assertValidationError('request', fn () => $this->service->request(
            $this->requester, '03100', 'درخواست بررسی مشتری', (string) Str::uuid()
        ));
        $this->assertDatabaseCount('warehouse_sales_quota_outbox', 0);
        $this->order->forceFill(['seller_id' => null])->save();
        $pending = $this->requestException();
        $access = app(SalesQuotaAccess::class);
        $this->assertTrue($access->assignedRequests($this->manager)->whereKey($pending->id)->exists());
        $this->requester->forceFill(['manager_id' => $outsider->id])->save();
        $this->assertFalse($access->assignedRequests($this->manager)->whereKey($pending->id)->exists());
        $this->assertFalse($access->canReviewRequest($this->manager, $pending));
        $this->assertSame('stale', $this->service->displayStatus($pending));
        $this->assertSame(1, app(SalesQuotaOutboxService::class)->dispatch()['skipped']);
        $this->assertSame([], $this->messages);
    }

    private function enableAllSellersForManager(): void
    {
        config([
            'sales-quota.all_sellers_approver_id' => (string) $this->manager->id,
            'sales-quota.all_sellers_approver_phone' => $this->manager->phone,
        ]);
    }

    private function enableQuotaDelegate(): User
    {
        $this->enableAllSellersForManager();
        $delegate = User::factory()->create([
            'phone' => '09121110004', 'profile_contact_phone' => null,
            'can_access_erp' => true, 'is_active' => true, 'is_seller' => false,
        ]);
        $delegate->permissions()->sync($this->manager->permissions()->get()->modelKeys());
        config(['sales-quota.delegate_id' => (string) $delegate->id, 'sales-quota.delegate_phone' => $delegate->phone]);
        return $delegate->fresh();
    }

    private function endQuotaDelegation(User $delegate): void
    {
        $delegate->permissions()->detach(AccessPermission::where('key', SalesQuotaAccess::APPROVE_PERMISSION)->sole()->id);
        config(['sales-quota.delegate_id' => null, 'sales-quota.delegate_phone' => null]);
    }

    public function test_delegate_and_manager_share_pending_orders_with_one_decision(): void
    {
        $pending = $this->requestException();
        $delegate = $this->enableQuotaDelegate();
        foreach ([$this->manager, $delegate] as $reviewer) {
            $this->assertSame(1, $this->service->pendingCount($reviewer));
            $this->assertSame([$pending->id], $this->service->inbox($reviewer)->getCollection()->modelKeys());
            $this->actingAs($reviewer)->get(route('commercial.special-sales.index', ['request' => $pending->uuid]))
                ->assertOk()->assertSee('value="system_approve"', false)->assertDontSee('دریافت کد تأیید');
        }

        $this->actingAs($delegate);
        $approved = $this->service->approveSystem($delegate, $pending->uuid, $pending->version);
        $this->assertSame([], $this->messages);
        $this->assertSame('approved', $approved->status);
        $this->assertSame($this->manager->id, (int) $approved->approver_id);
        $this->assertSame($delegate->id, (int) $approved->approved_by);
        $this->assertSame($delegate->id, (int) $approved->decided_by);
        $this->assertTrue($approved->hasVerifiedDecision());
        $this->actingAs($this->manager)->post(route('commercial.special-sales.decide', $pending->uuid), [
            'action' => 'system_approve', 'version' => $pending->version,
        ])->assertRedirect(route('commercial.special-sales.index', ['request'=>$pending->uuid]))->assertSessionHas('quota_conflict');
        $this->assertSame($delegate->id, (int) $approved->fresh()->decided_by);

        $this->endQuotaDelegation($delegate);
        $this->actingAs($this->requester);
        DB::transaction(fn () => $this->checkSubmission());
        $this->assertSame('consumed', $approved->refresh()->status);
        $this->assertValidationError('sales_quota', fn () => DB::transaction(fn () => $this->checkSubmission()));
    }

    public function test_delegate_can_forward_but_only_the_executive_can_approve_even_after_delegation_ends(): void
    {
        $delegate = $this->enableQuotaDelegate();
        [$exec, $approval, $detail, $post] = $this->specialOrder(99);
        foreach ([$this->manager, $delegate] as $reviewer) {
            $this->actingAs($reviewer)->postJson($post, ['action' => 'system_approve', 'version' => 1])
                ->assertUnprocessable()->assertJsonValidationErrors('request');
        }
        $this->assertSame([], $this->messages);
        $this->actingAs($delegate)->post($post, ['action' => 'forward', 'version' => 1])->assertRedirect();
        $this->assertSame($delegate->id, (int) $approval->refresh()->forwarded_by);
        $this->assertSame($this->manager->id, (int) $approval->approver_id);
        $this->assertSame($exec->id, (int) $approval->executive_id);
        $this->assertSame(0, $this->service->pendingCount($delegate));
        $this->assertSame(0, $this->service->pendingCount($this->manager));

        $this->endQuotaDelegation($delegate);
        $this->assertSame(1, $this->service->pendingCount($exec));
        $this->actingAs($exec)->get($detail)->assertOk()->assertSee('value="system_approve"', false)->assertDontSee('دریافت کد تأیید');
        $this->service->approveSystem($exec, $approval->uuid, $approval->version);
        $this->assertSame([], $this->messages);
        $this->assertSame($exec->id, (int) $approval->refresh()->approved_by);
        $this->actingAs($this->requester);
        DB::transaction(fn () => $this->checkSubmission());
        $this->assertSame('consumed', $approval->refresh()->status);
    }

    public function test_delegate_rejection_is_attributed_to_the_delegate_and_closes_both_inboxes(): void
    {
        $delegate = $this->enableQuotaDelegate();
        $pending = $this->requestException();
        $this->actingAs($delegate)->post(route('commercial.special-sales.decide', $pending->uuid), [
            'action' => 'reject', 'version' => $pending->version, 'reason' => 'تعداد کاهش یابد',
        ])->assertRedirect();
        $this->assertSame('rejected', $pending->refresh()->status);
        $this->assertSame($delegate->id, (int) $pending->decided_by);
        $this->assertSame($this->manager->id, (int) $pending->approver_id);
        $this->assertSame(0, $this->service->pendingCount($delegate));
        $this->assertSame(0, $this->service->pendingCount($this->manager));
    }

    public function test_delegate_without_manager_queue_uses_special_sales_and_the_manager_can_still_finish_first(): void
    {
        $delegate = $this->enableQuotaDelegate();
        $approval = $this->requestException();
        $prefix = 'commercial.sales-activity.quota-requests.';
        foreach ([$this->manager, $delegate] as $reviewer) {
            $this->assertTrue(\App\Models\SystemNotification::forUser($reviewer)
                ->where('type', 'sales_quota_request')->where('notifiable_id', $approval->id)->exists());
        }
        $this->actingAs($delegate)->get(route('commercial.sales-activity.index', ['tab' => 'quota_requests']))
            ->assertRedirect(route('commercial.special-sales.index'));
        $this->get(route('commercial.sales-activity.index', ['tab'=>'quota_requests', 'quota_request'=>$approval->uuid]))
            ->assertRedirect(route('commercial.special-sales.index', ['request'=>$approval->uuid]));
        $this->get(route('commercial.special-sales.index', ['request'=>$approval->uuid]))->assertOk()
            ->assertSee($approval->uuid);
        $this->postJson(route($prefix.'otp', $approval->uuid), ['version' => 1])->assertStatus(410);
        $this->get(route($prefix.'show', $approval->uuid))
            ->assertRedirect(route('commercial.special-sales.index', ['request'=>$approval->uuid]));
        $this->assertArrayNotHasKey('delegate_otp', $approval->fresh()->toArray());
        $this->assertSame('approved', $this->approve($approval)->status);
        $this->assertNull($approval->refresh()->delegate_otp);
        $this->assertNull($approval->manager_delegate_id);
        $this->actingAs($delegate)->postJson(route($prefix.'reject', $approval->uuid),
            ['version' => 1, 'reason' => 'درخواست بررسی شد'])->assertStatus(409);
        $this->assertSame($this->manager->id, (int) $approval->refresh()->decided_by);
        $this->endQuotaDelegation($delegate);
        $this->assertFalse(\App\Models\SystemNotification::forUser($delegate->fresh())
            ->where('type', 'sales_quota_request')->where('notifiable_id', $approval->id)->exists());
    }

    public function test_delegate_cannot_review_own_orders_or_act_without_the_pinned_phone_and_direct_grant(): void
    {
        $delegate = $this->enableQuotaDelegate();
        $pending = $this->requestException();
        $access = app(SalesQuotaAccess::class);
        foreach (['requester_id', 'seller_id'] as $field) {
            $original = $pending->$field;
            $pending->forceFill([$field => $delegate->id])->save();
            $this->assertFalse($access->canAct($delegate, $pending));
            $this->assertFalse($access->assignedRequests($delegate)->whereKey($pending->id)->exists());
            $this->assertTrue($access->canAct($this->manager, $pending));
            $pending->forceFill([$field => $original])->save();
        }

        $detail = route('commercial.special-sales.index', ['request' => $pending->uuid]);
        config(['sales-quota.delegate_phone' => $this->requester->phone]);
        $this->actingAs($delegate)->get($detail)->assertForbidden();
        config(['sales-quota.delegate_phone' => $delegate->phone]);
        $delegate->permissions()->detach(AccessPermission::where('key', SalesQuotaAccess::APPROVE_PERMISSION)->sole()->id);
        $role = \Spatie\Permission\Models\Role::findOrCreate('QuotaDelegateTest', 'web');
        $role->givePermissionTo(\Spatie\Permission\Models\Permission::where('key', SalesQuotaAccess::APPROVE_PERMISSION)->sole());
        $delegate->assignRole($role);
        $this->assertTrue($delegate->fresh()->hasPermission(SalesQuotaAccess::APPROVE_PERMISSION));
        $this->actingAs($delegate->fresh())->get($detail)->assertForbidden();
        $this->assertSame(1, $this->service->pendingCount($this->manager));
        $this->assertSame([], $this->messages);
    }

    private function enableSystemReviewers(): array
    {
        $previousDelegate = $this->enableQuotaDelegate();
        $second = User::factory()->create(['phone' => '09121110005', 'profile_contact_phone' => null,
            'can_access_erp' => true, 'is_active' => true, 'is_seller' => false]);
        $second->permissions()->sync($this->manager->permissions()->get()->modelKeys());
        config(['sales-quota.system_reviewer_ids' => [$previousDelegate->id, $second->id],
            'sales-quota.delegate_phone' => null]);
        return [$previousDelegate, $second->fresh()];
    }

    public function test_system_reviewers_share_the_manager_inbox_but_only_the_manager_gets_sms(): void
    {
        [$first, $second] = $this->enableSystemReviewers();
        $approval = $this->requestException();
        $detail = route('commercial.special-sales.index', ['request' => $approval->uuid]);
        $post = route('commercial.special-sales.decide', $approval->uuid);
        $prefix = 'commercial.sales-activity.quota-requests.';
        foreach ([$this->manager, $first, $second] as $user) {
            $this->assertSame(1, $this->service->pendingCount($user));
            $this->assertSame(1, \App\Models\SystemNotification::forUser($user)
                ->where('type', 'sales_quota_request')->where('notifiable_id', $approval->id)->count());
        }
        $this->assertDatabaseCount('warehouse_sales_quota_outbox', 1);
        $this->assertSame(1, app(SalesQuotaOutboxService::class)->dispatch()['sent']);
        foreach ([$this->manager, $first, $second] as $reviewer) {
            $this->actingAs($reviewer)->get($detail)->assertOk()->assertSee('تأیید سهمیه')->assertDontSee('value="otp"', false);
            $this->get(route($prefix.'show', $approval->uuid))->assertRedirect($detail);
            $this->postJson($post, ['action' => 'otp', 'version' => 1])->assertUnprocessable();
            $this->postJson(route($prefix.'otp', $approval->uuid), ['version' => 1])->assertStatus(410);
        }
        $this->assertSame([$this->manager->phone], array_column($this->messages, 'to'));
        $this->actingAs($first)->post($post, ['action' => 'system_approve', 'version' => 1])->assertRedirect();
        $this->assertSame('approved', $approval->refresh()->status);
        $this->assertNotNull($approval->system_approved_at);
        $this->assertNull($approval->otp_verified_at);
        $this->assertNull($approval->otp_hash);
        $this->assertTrue($approval->hasVerifiedDecision());
        foreach (['system_approved_at' => null, 'decided_at' => null, 'manager_delegate_id' => null,
            'approved_by' => $this->manager->id, 'otp_verified_at' => now(), 'executive_id' => 999] as $key => $value) {
            $this->assertFalse((clone $approval)->forceFill([$key => $value])->hasVerifiedDecision());
        }
        $this->assertSame($this->manager->id, (int) $approval->approver_id);
        foreach (['manager_delegate_id', 'approved_by', 'decided_by'] as $field) {
            $this->assertSame($first->id, (int) $approval->$field);
        }
        $this->actingAs($second)->postJson(route($prefix.'approve', $approval->uuid),
            ['system_approve' => 1, 'version' => 1])->assertStatus(409);
        $this->assertSame($first->id, (int) $approval->refresh()->approved_by);
        $this->endQuotaDelegation($first);
        config(['sales-quota.system_reviewer_ids' => []]);
        $this->actingAs($this->requester);
        DB::transaction(fn () => $this->checkSubmission());
        $this->assertSame('consumed', $approval->refresh()->status);
    }

    public function test_system_approval_from_activity_tab_still_requires_direct_permission_and_separation_of_duties(): void
    {
        $approval = $this->requestException();
        [$first, $second] = $this->enableSystemReviewers();
        $url = route('commercial.sales-activity.quota-requests.approve', $approval->uuid);
        $data = ['system_approve' => 1, 'version' => $approval->version];
        $access = app(SalesQuotaAccess::class);
        foreach (['seller_id', 'requester_id'] as $field) {
            $original = $approval->$field;
            $approval->update([$field => $second->id]);
            $this->assertFalse($access->canAct($second, $approval));
            $this->assertFalse($access->assignedRequests($second)->whereKey($approval->id)->exists());
            $approval->update([$field => $original]);
        }
        $this->endQuotaDelegation($first);
        $this->actingAs($first->fresh())->postJson($url, $data)->assertForbidden();
        $this->actingAs($second)->postJson($url, $data)->assertOk()->assertJsonPath('status', 'approved');
        $this->assertSame($second->id, (int) $approval->refresh()->approved_by);
        $this->assertNull($approval->otp_verified_at);
        $this->assertSame([], $this->messages);
    }

    public function test_system_reviewers_can_only_refer_special_sales_to_the_executive_for_final_system_approval(): void
    {
        [$first, $second] = $this->enableSystemReviewers();
        [$exec, $approval, $detail, $post] = $this->specialOrder(99);
        $this->actingAs($first)->get($detail)->assertOk()->assertSee('ارجاع به مدیر داخلی')
            ->assertDontSee('value="system_approve"', false);
        $this->postJson($post, ['action' => 'system_approve', 'version' => 1])->assertUnprocessable();
        $this->actingAs($second)->post($post, ['action' => 'forward', 'version' => 1])->assertRedirect();
        $this->assertSame($second->id, (int) $approval->refresh()->forwarded_by);
        $this->assertSame(0, $this->service->pendingCount($first));
        $this->actingAs($exec)->get($detail)->assertOk()->assertSee('تأیید نهایی فروش ویژه');
        $this->post($post, ['action' => 'system_approve', 'version' => 2])->assertRedirect();
        $this->assertTrue($approval->refresh()->hasVerifiedDecision());
        $this->assertSame($exec->id, (int) $approval->approved_by);
        $this->assertSame([], $this->messages);
    }

    public function test_emergency_reviewer_can_complete_an_existing_own_referral_once_with_a_recorded_reason(): void
    {
        [$other, $reviewer] = $this->enableSystemReviewers();
        [$exec, $approval, $detail, $post] = $this->specialOrder(99);
        $this->actingAs($reviewer)->post($post, ['action' => 'forward', 'version' => 1])->assertRedirect();
        $this->assertSame(0, $this->service->pendingCount($reviewer));
        config(['sales-quota.emergency_reviewer_id' => (string) $reviewer->id]);
        $this->assertSame(1, $this->service->pendingCount($reviewer));
        $this->assertSame(1, $this->service->pendingCount($exec));
        $this->assertSame(0, $this->service->pendingCount($other));
        $this->get($detail)->assertOk()->assertSee('تأیید اضطراری')->assertSee('value="emergency_approve"', false)
            ->assertDontSee('value="otp"', false)->assertDontSee('value="reject"', false);
        $this->get(route('commercial.sales-activity.quota-requests.show', $approval->uuid))
            ->assertRedirect($detail);

        $reason = 'در غیاب مدیر اجرایی، درخواست فروش ویژه بررسی شد.';
        $decision = ['action' => 'emergency_approve', 'version' => 2, 'reason' => $reason];
        $this->postJson($post, ['version' => 1] + $decision)->assertStatus(409);
        foreach (['', '   ', 'کوتا', '-----', str_repeat('م', 1501)] as $invalid) {
            $this->postJson($post, ['reason' => $invalid] + $decision)->assertUnprocessable()->assertJsonValidationErrors('reason');
        }
        $this->postJson($post, ['action' => 'otp', 'version' => 2])->assertUnprocessable();
        $this->postJson($post, ['action' => 'reject'] + $decision)->assertForbidden();
        $this->postJson($post, ['action' => 'system_approve'] + $decision)->assertForbidden();
        $this->assertSame('pending', $approval->refresh()->status);
        $this->post($post, $decision)->assertRedirect();
        $this->assertSame('approved', $approval->refresh()->status);
        $this->assertTrue($approval->isEmergencyDecision());
        $this->assertTrue($approval->hasVerifiedDecision());
        foreach (['emergency_reason' => '   ', 'forwarded_at' => null,
            'approved_by' => $exec->id, 'otp_verified_at' => now(), 'system_approved_at' => null] as $key => $value) {
            $this->assertFalse((clone $approval)->forceFill([$key => $value])->hasVerifiedDecision(), $key);
        }
        $this->assertSame($reason, $approval->emergency_reason);
        $this->assertSame($exec->id, (int) $approval->executive_id);
        $this->assertSame($this->manager->id, (int) $approval->approver_id);
        foreach (['forwarded_by', 'manager_delegate_id', 'approved_by', 'decided_by'] as $field) {
            $this->assertSame($reviewer->id, (int) $approval->$field);
        }
        $this->assertNull($approval->otp_verified_at);
        $this->assertNotNull($approval->system_approved_at);
        $this->assertSame([], $this->messages);
        $log = \App\Models\ActivityLog::where('subject_type', SalesQuotaApproval::class)
            ->where('subject_id', $approval->id)->where('action', 'sales_quota_approved')->sole();
        $this->assertSame($reviewer->id, (int) $log->user_id);
        $this->assertSame('emergency', $log->properties['method']);
        $this->assertSame($reason, $log->properties['reason']);
        $this->get($detail)->assertOk()->assertSee($reason)->assertSee($reviewer->name);
        $this->postJson($post, $decision)->assertStatus(409);
        $this->assertSame(0, $this->service->pendingCount($exec));
        $this->assertSame(0, $this->service->pendingCount($reviewer));
        $this->actingAs($this->requester);
        config(['sales-quota.emergency_reviewer_id' => null]);
        $this->assertValidationError('sales_quota', fn () => DB::transaction(fn () => $this->checkSubmission()));
        config(['sales-quota.emergency_reviewer_id' => $reviewer->id]);
        DB::transaction(fn () => $this->checkSubmission());
        $this->assertSame('consumed', $approval->refresh()->status);
        $this->assertValidationError('sales_quota', fn () => DB::transaction(fn () => $this->checkSubmission()));
    }

    public function test_emergency_authority_needs_a_real_referral_the_pinned_reviewer_and_live_direct_access(): void
    {
        [$other, $reviewer] = $this->enableSystemReviewers();
        config(['sales-quota.emergency_reviewer_id' => $reviewer->id]);
        [$exec, $approval, $detail, $post] = $this->specialOrder(99);
        $access = app(SalesQuotaAccess::class);
        $this->assertFalse($access->canApproveEmergency($reviewer, $approval));
        $this->actingAs($reviewer)->get($detail)->assertOk()->assertDontSee('value="emergency_approve"', false);
        $this->postJson($post, ['action' => 'emergency_approve', 'version' => 1, 'reason' => 'درخواست هنوز ارجاع نشده'])->assertForbidden();
        $this->service->forward($other, $approval->uuid, $approval->version);
        $approval->refresh();
        $this->assertTrue($access->canApproveEmergency($reviewer, $approval));
        $this->assertSame($other->id, (int) $approval->manager_delegate_id);
        foreach (['requester_id' => $reviewer->id, 'seller_id' => $reviewer->id,
            'forwarded_at' => null, 'forwarded_by' => $reviewer->id, 'executive_id' => null] as $key => $value) {
            $this->assertFalse($access->canApproveEmergency($reviewer, (clone $approval)->forceFill([$key => $value])), $key);
        }
        $payload = ['action' => 'emergency_approve', 'version' => $approval->version, 'reason' => 'بررسی درخواست فروش ویژه'];
        foreach ([$other, $this->manager, $exec, $this->requester] as $user) {
            $this->assertFalse($access->canApproveEmergency($user, $approval));
            $this->actingAs($user)->postJson($post, $payload)->assertForbidden();
        }
        $this->actingAs($exec)->get($detail)->assertOk()->assertSee('value="system_approve"', false)->assertDontSee('دریافت کد تأیید');
        $this->actingAs($reviewer)->get($detail)->assertOk()->assertSee('تأیید اضطراری');
        $reviewer->permissions()->detach(AccessPermission::where('key', SalesQuotaAccess::APPROVE_PERMISSION)->sole()->id);
        $this->postJson($post, $payload)->assertForbidden();
        $this->assertSame('pending', $approval->refresh()->status);
        $this->assertNull($approval->decided_by);
    }

    public function test_emergency_decision_cannot_approve_a_changed_document(): void
    {
        [, $reviewer] = $this->enableSystemReviewers();
        config(['sales-quota.emergency_reviewer_id' => $reviewer->id]);
        [, $approval] = $this->specialOrder(99);
        $forwarded = $this->service->forward($reviewer, $approval->uuid, $approval->version);
        $this->order->items()->update(['quantity' => 100]);
        $this->assertValidationError('request', fn () =>
            $this->service->approveEmergency($reviewer, $forwarded->uuid, $forwarded->version, 'بررسی فروش ویژه در غیاب مدیر اجرایی'));
        $this->assertSame('stale', $approval->refresh()->status);
        $this->assertNull($approval->decided_by);
        $this->assertNull($approval->emergency_reason);
        $this->assertSame(PreinvoiceOrder::STATUS_DRAFT, $this->order->refresh()->status);
    }

    public function test_all_sellers_opt_in_restores_the_original_pending_request_and_allows_system_approval_after_failed_sms(): void
    {
        $pending = $this->requestException();
        $pending->forceFill(['otp_delivery_status' => 'failed', 'otp_send_count' => 1,
            'otp_last_sent_at' => now()->subMinutes(3)])->save();
        $this->requester->forceFill(['manager_id' => null])->save();
        $access = app(SalesQuotaAccess::class);
        $this->assertFalse($access->assignedRequests($this->manager)->whereKey($pending->id)->exists());
        $this->assertSame(0, $this->service->pendingCount($this->manager));

        $this->enableAllSellersForManager();
        $this->assertTrue($access->assignedRequests($this->manager)->whereKey($pending->id)->exists());
        $this->assertSame(1, $this->service->pendingCount($this->manager));
        $this->assertSame('pending', $this->service->displayStatus($pending));
        $this->assertSame('pending', $this->service->preview($this->requester, [
            'draft_uuid' => $this->order->uuid,
        ])['active_request_status']);
        $inbox = $this->service->inbox($this->manager, ['status' => 'pending', 'q' => '03100']);
        $this->assertSame([$pending->id], $inbox->getCollection()->pluck('id')->all());
        $approved = $this->approve($pending);
        $this->assertSame($pending->id, $approved->id);
        $this->assertSame('approved', $approved->status);
        $this->assertNull($approved->otp_verified_at);
        $this->assertNotNull($approved->system_approved_at);
        $this->assertTrue($approved->hasVerifiedDecision());
        $this->assertSame([], $this->messages);
        $this->assertSame(0, $this->service->pendingCount($this->manager));
        $this->assertNull($this->requester->fresh()->manager_id);
        $this->assertDatabaseCount('warehouse_sales_limit_approvals', 1);
    }

    public function test_all_sellers_opt_in_accepts_new_requests_but_excludes_self_and_other_managers(): void
    {
        $this->enableAllSellersForManager();
        $other = User::factory()->create(['is_active' => true, 'can_access_erp' => true, 'profile_contact_phone' => null]);
        $other->permissions()->syncWithoutDetaching($this->manager->permissions()->get()->modelKeys());
        $other->refresh();
        $this->requester->forceFill(['manager_id' => $other->id])->save();
        $access = app(SalesQuotaAccess::class);
        $this->assertFalse($access->covers($this->manager, $this->manager->id, $this->requester->id));
        $this->assertFalse($access->covers($this->manager, $this->requester->id, $this->manager->id));
        $this->order->forceFill(['seller_id' => $this->manager->id])->save();
        $this->assertValidationError('request', fn () => $this->service->request(
            $this->requester, $this->order->uuid, 'درخواست بررسی مشتری', (string) Str::uuid()
        ));

        $this->order->forceFill(['seller_id' => null])->save();
        $pending = $this->requestException();
        $this->assertTrue($access->canReviewRequest($this->manager, $pending));
        // Even the requester's direct manager cannot open an approval assigned to someone else.
        $this->assertFalse($access->covers($other, $this->requester->id, null));
        $this->assertFalse($access->canReviewRequest($other, $pending));
        $this->assertSame([$this->manager->id], $access->approvers()->pluck('id')->all());
        $this->assertNull($access->assignedApprover(['override_approver_user_id' => $other->id]));
        $this->assertSame(0, $this->service->pendingCount($other));
        // A pre-existing row naming the approver as seller must also stay out of the inbox.
        $pending->forceFill(['seller_id' => $this->manager->id])->save();
        $this->assertFalse($access->assignedRequests($this->manager)->whereKey($pending->id)->exists());
        $pending->forceFill(['seller_id' => null, 'requester_id' => $this->manager->id])->save();
        $this->assertFalse($access->assignedRequests($this->manager)->whereKey($pending->id)->exists());
        $this->assertSame([], $this->messages);
    }

    public function test_all_sellers_opt_in_requires_both_account_id_and_registered_phone(): void
    {
        $pending = $this->requestException();
        $this->requester->forceFill(['manager_id' => null])->save();
        $access = app(SalesQuotaAccess::class);
        foreach ([
            [$this->manager->id, null],
            [null, $this->manager->phone],
            [$this->requester->id, $this->manager->phone],
            [$this->manager->id.'x', $this->manager->phone],
            [$this->manager->id, $this->requester->phone],
            [$this->manager->id, ''],
        ] as [$id, $phone]) {
            config(['sales-quota.all_sellers_approver_id' => $id, 'sales-quota.all_sellers_approver_phone' => $phone]);
            $this->assertFalse($access->canReviewRequest($this->manager, $pending));
            $this->assertSame(0, $this->service->pendingCount($this->manager));
        }
        $this->enableAllSellersForManager();
        // A changed contact must never redirect notifications away from the configured number.
        $this->manager->forceFill(['profile_contact_phone' => $this->requester->phone])->save();
        $this->assertFalse($access->canReviewRequest($this->manager, $pending));
        $this->assertNull($access->approverPhone($this->manager));
        $this->assertSame($this->requester->phone, $access->normalizedPhone($this->requester));
        $this->assertSame([], $this->messages);
    }

    public function test_seller_sees_team_guidance_then_recovers_the_existing_pending_request_on_the_same_draft(): void
    {
        $pending = $this->requestException();
        $draft = ['draft_uuid' => $this->order->uuid];
        $statusUrl = route('preinvoice.quota-requests.status', $this->order->uuid);
        $this->requester->forceFill(['manager_id' => null])->save();
        $this->getJson($statusUrl)->assertOk()
            ->assertJsonPath('request_id', $pending->id)
            ->assertJsonPath('status', 'stale')->assertJsonPath('can_cancel', true)
            ->assertJsonPath('review_blocker', 'team')
            ->assertJsonPath('message', SalesQuotaApprovalService::TEAM_GUIDANCE);
        $this->postJson(route('preinvoice.quota-requests.preview'), $draft)->assertOk()
            ->assertJsonPath('status', 'blocked')->assertJsonPath('review_blocker', 'team');
        $this->postJson(route('preinvoice.quota-requests.store'), $draft + [
            'request_key' => $pending->request_key, 'reason' => $pending->reason,
        ])->assertOk()->assertJsonPath('status', 'stale')->assertJsonPath('review_blocker', 'team');
        $this->assertSame('pending', $pending->fresh()->status);
        $this->assertSame(0, $this->service->pendingCount($this->manager));

        $this->requester->forceFill(['manager_id' => $this->manager->id])->save();
        $this->postJson(route('preinvoice.quota-requests.preview'), $draft)->assertOk()
            ->assertJsonPath('active_request_status', 'pending');
        $this->getJson($statusUrl)->assertOk()->assertJsonPath('request_id', $pending->id)
            ->assertJsonPath('status', 'pending')->assertJsonPath('review_blocker', null);
        $this->assertSame(1, $this->service->pendingCount($this->manager));
        $this->assertDatabaseCount('warehouse_sales_limit_approvals', 1);
        $this->assertDatabaseCount('warehouse_sales_quota_outbox', 1);
        $this->assertSame([], $this->messages);
    }

    public function test_open_drawer_cannot_send_or_decide_after_team_transfer_even_in_debug_mode(): void
    {
        config(['app.debug' => true]);
        $pending = $this->requestException();
        $this->actingAs($this->manager);
        $prefix = 'commercial.sales-activity.quota-requests.';
        $this->assertTrue(app(SalesQuotaAccess::class)->assignedRequests($this->manager)->whereKey($pending->id)->exists());
        $this->requester->forceFill(['manager_id' => null])->save();

        $missing = $this->getJson(route($prefix.'show', (string) Str::uuid()))->assertNotFound()
            ->assertJsonPath('ok', false)->assertJsonPath('code', 'quota_request_unavailable');
        $message = $missing->json('message');
        $this->assertStringContainsString('منتظر اقدام', $message);
        $this->assertStringContainsString('مسئول فروش', $message);
        $this->assertStringNotContainsString('SalesQuotaApproval', $message);
        $expected = ['ok' => false, 'code' => 'quota_request_unavailable', 'message' => $message];
        $missing->assertExactJson($expected);
        $this->getJson(route($prefix.'show', $pending->uuid))->assertNotFound()->assertExactJson($expected);
        $this->get(route($prefix.'show', $pending->uuid))->assertNotFound()
            ->assertSeeText('منتظر اقدام')->assertDontSee('SalesQuotaApproval');

        foreach (['approve' => ['system_approve' => 1], 'reject' => ['reason' => 'بررسی دوباره درخواست'], 'sms.retry' => []] as $action => $data) {
            $params = $action === 'sms.retry' ? [$pending->uuid, 1] : [$pending->uuid];
            $response = $this->postJson(route($prefix.$action, $params), $data + ['version' => $pending->version]);
            $response->assertNotFound()->assertExactJson($expected);
            $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        }
        $pending->refresh();
        $this->assertSame('pending', $pending->status);
        $this->assertNull($pending->otp_challenge_id);
        $this->assertSame(0, $pending->otp_send_count);
        $this->assertSame(0, $pending->otp_attempts);
        $this->assertSame([], $this->messages);
    }

    public function test_old_sms_form_and_codes_cannot_send_or_approve(): void
    {
        $pending = $this->requestException();
        $prefix = 'commercial.sales-activity.quota-requests.';
        $this->actingAs($this->manager);
        $this->postJson(route($prefix.'otp', $pending->uuid), ['version' => $pending->version])->assertStatus(410);
        $this->postJson(route($prefix.'approve', $pending->uuid), ['version' => $pending->version, 'code' => '123456'])->assertStatus(410);
        $this->postJson(route('commercial.special-sales.decide', $pending->uuid),
            ['action'=>'approve','code'=>'123456','version'=>1])->assertUnprocessable();
        $this->assertSame('pending', $pending->refresh()->status);
        $this->assertNull($pending->otp_hash);
        $this->assertSame([], $this->messages);
    }

    public function test_a_previously_verified_sms_approval_can_still_be_consumed_once(): void
    {
        $pending = $this->requestException();
        $approved = $this->approve($pending);
        $approved->forceFill(['otp_verified_at' => $approved->decided_at, 'system_approved_at' => null])->save();
        $this->assertTrue($approved->fresh()->hasVerifiedDecision());
        $this->actingAs($this->requester);
        DB::transaction(fn () => $this->checkSubmission());
        $this->assertSame('consumed', $approved->refresh()->status);
        $this->assertValidationError('sales_quota', fn () => DB::transaction(fn () => $this->checkSubmission()));
    }

    public function test_expired_permission_can_be_requested_again_for_the_same_eligible_draft(): void
    {
        $approved = $this->approve($this->requestException());
        $this->travelTo($approved->approval_expires_at->copy()->addSecond());
        $this->actingAs($this->requester);
        $this->assertSame('expired', $this->service->displayStatus($approved));
        $this->assertValidationError('sales_quota', fn () => DB::transaction(fn () => $this->checkSubmission()));

        $this->assertFreshRequestOnSameDraft($approved, 'expired');
    }

    public function test_seller_can_request_again_on_the_same_draft_after_cancelling(): void
    {
        $pending = $this->requestException();
        $this->service->cancel($this->requester, $pending->uuid, $pending->version);
        $this->assertFreshRequestOnSameDraft($pending, 'cancelled');
        $this->assertSame($this->requester->id, (int) $pending->fresh()->cancelled_by);
        $this->assertSame([], $this->messages);
    }

    public function test_rejected_request_sends_only_the_decision_when_the_worker_runs_late(): void
    {
        $pending = $this->requestException();
        $this->actingAs($this->manager);
        $result = $this->service->reject($this->manager, $pending->uuid, 'فروش بیشتر تأیید نشد', $pending->version);
        $this->assertSame('rejected', $result->status);
        $dispatch = app(SalesQuotaOutboxService::class)->dispatch();
        $this->assertSame(1, $dispatch['skipped']);
        $this->assertSame(1, $dispatch['sent']);
        $this->assertCount(1, $this->messages);
        $this->assertSame(905, $this->messages[0]['bodyId']);
        $this->assertSame($this->requester->phone, $this->messages[0]['to']);
        $this->assertSame(['03100', 'رد'], $this->messages[0]['args']);
        $this->assertFreshRequestOnSameDraft($result, 'rejected');
        $this->assertSame('فروش بیشتر تأیید نشد', $result->fresh()->decision_reason);
    }

    public function test_returned_document_is_not_edited_by_approving_a_new_proposal(): void
    {
        $this->order->forceFill(['status' => PreinvoiceOrder::STATUS_RETURNED_TO_SALES])->save();
        $this->order->items()->update(['quantity' => 90]);
        $pending = $this->requestException([
            'customer_id' => $this->customer->id,
            'products' => [['id' => $this->row['id'], 'variety_id' => $this->row['variety_id'], 'quantity' => 98]],
        ]);
        $approved = $this->approve($pending);
        $this->assertSame(98, $approved->approved_items_snapshot[0]['approved_quantity']);
        $this->assertSame(90, (int) $this->order->items()->sole()->quantity);
        $this->assertSame(PreinvoiceOrder::STATUS_RETURNED_TO_SALES, $this->order->fresh()->status);
        $this->actingAs($this->requester);
        $this->assertValidationError('sales_quota', fn () => DB::transaction(fn () => $this->checkSubmission()));
        $this->assertSame('approved', $approved->fresh()->status);
    }

    public function test_live_sales_referral_excludes_its_own_reservation_and_accepts_a_manager_approved_proposal(): void
    {
        config(['sales_workflow.enabled' => true]);
        $deadline = now()->addHours(3);
        $this->order->forceFill([
            'status' => PreinvoiceOrder::STATUS_PENDING_FINANCE, 'sales_stage' => 'returned',
            'stock_frozen_until' => $deadline, 'stock_released_at' => null, 'sales_limit_submitted_at' => now(),
        ])->save();
        $this->order->items()->update(['quantity' => 50]);
        WarehouseStockService::set(WarehouseStockService::centralWarehouseId(), $this->row['id'], $this->row['variety_id'], 146);
        DB::table('preinvoice_draft_reservations')->insert([
            'preinvoice_order_id' => $this->order->id, 'token' => (string) Str::uuid(),
            'product_id' => $this->row['id'], 'variant_id' => $this->row['variety_id'], 'quantity' => 50,
            'reservation_scope' => 'official', 'expires_at' => $deadline, 'created_at' => now(),
        ]);
        $pending = $this->requestException(['products' => [[
            'id' => $this->row['id'], 'variety_id' => $this->row['variety_id'], 'quantity' => 98,
        ]]]);
        $this->assertSame(0, $pending->items_snapshot[0]['used']);
        $this->assertSame(196, $pending->items_snapshot[0]['available_stock']);
        $this->assertSame(1, $this->service->pendingCount($this->manager));
        $this->order->forceFill(['sales_stage' => 'finance'])->save();
        $this->assertSame(0, $this->service->pendingCount($this->manager));
        $this->assertSame('stale', $this->service->displayStatus($pending));
        $this->order->forceFill(['sales_stage' => 'returned', 'stock_frozen_until' => now()->subMinute()])->save();
        $this->assertSame(0, $this->service->pendingCount($this->manager));
        $this->order->forceFill(['stock_frozen_until' => $deadline])->save();
        $approved = $this->approve($pending);
        $this->assertSame(50, (int) $this->order->items()->sole()->quantity);
        $this->actingAs($this->requester);
        $this->order->items()->update(['quantity' => 98]);
        DB::transaction(fn () => $this->checkSubmission());
        $this->assertSame('consumed', $approved->fresh()->status);
        $this->assertTrue($deadline->equalTo($this->order->fresh()->stock_frozen_until));
    }

    public function test_decision_works_with_no_sms_provider_and_no_otp_pattern(): void
    {
        config(['sales-quota.otp_pattern' => null, 'sms.default' => 'log']);
        $approval = $this->approve($this->requestException());
        $this->assertTrue($approval->hasVerifiedDecision());
        $this->assertSame(0, $approval->otp_send_count);
        $this->assertSame([], $this->messages);
    }

    public function test_price_changes_preserve_pending_but_a_saved_quantity_change_invalidates_it_immediately(): void
    {
        $pending = $this->requestException();
        $this->order->items()->update(['price' => 9999]);
        $this->assertSame(0, DB::transaction(fn () => $this->service->invalidateForChangedOrder($this->order)));
        $this->assertSame('pending', $pending->fresh()->status);
        $this->order->items()->update(['quantity' => 50]);
        $this->assertSame(1, DB::transaction(fn () => $this->service->invalidateForChangedOrder($this->order)));
        $this->assertSame('stale', $pending->fresh()->status);
        $this->assertSame(0, $this->service->pendingCount($this->manager));
    }

    public function test_independent_daily_cap_blocks_a_weekly_request_even_before_finance(): void
    {
        $settings = [
            'level' => 'variant', 'target_id' => $this->row['variety_id'], 'target_ids' => [$this->row['variety_id']],
            'allocation' => 'each', 'mode' => 'count', 'fixed' => 70, 'percent_bps' => null, 'minimum' => 0,
            'scope' => 'customer', 'period' => 'day', 'date_from' => '2026-12-10', 'date_to' => '2026-12-20',
        ];
        $daily = app(\App\Services\WarehouseSalesLimits::class)->save($settings, (string) Str::uuid(), $this->manager->id);
        $daily->forceFill(['enabled_at' => now()])->save();
        $preview = $this->service->preview($this->requester, ['draft_uuid' => '03100']);
        $this->assertSame('blocked', $preview['status']);
        $this->assertStringContainsString('روزانه', $preview['message']);
        $this->assertValidationError('preinvoice', fn () => $this->service->request(
            $this->requester, '03100', 'درخواست بررسی مشتری', (string) Str::uuid()
        ));
        $this->assertDatabaseCount('warehouse_sales_limit_approvals', 0);
    }

    public function test_seller_and_manager_writes_reject_a_missing_csrf_token(): void
    {
        $this->app->bind(\App\Http\Middleware\ProtectSalesCsrf::class, fn () =>
            new class(app(), app('encrypter')) extends \App\Http\Middleware\ProtectSalesCsrf {
                protected function runningUnitTests() { return false; }
            }
        );
        $uuid = (string) Str::uuid();
        foreach (['preview', 'store', 'cancel'] as $action) {
            $params = $action === 'cancel' ? [$uuid] : [];
            $this->postJson(route('preinvoice.quota-requests.'.$action, $params), [])->assertStatus(419);
        }
        $this->actingAs($this->manager);
        foreach (['otp', 'approve', 'reject', 'sms.retry'] as $action) {
            $params = $action === 'sms.retry' ? [$uuid, 1] : [$uuid];
            $this->postJson(route('commercial.sales-activity.quota-requests.'.$action, $params), [])->assertStatus(419);
        }
        $this->assertSame([], $this->messages);
    }
}
