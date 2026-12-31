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
    private bool $providerAccepts = true;
    private bool $noReceipt = false;
    private const SESSION = 'test-manager-session';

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
                if ($this->noReceipt) {
                    return Http::response([
                        'recId' => 0, 'Status' => 'پاسخ خصوصی '.$request['args'][1],
                        'ErrorCode' => '27', 'debug' => $request->data(), $request['to'] => $request->url(),
                    ], 200);
                }
                if (!$this->providerAccepts) {
                    // A provider can echo submitted data. Never reflect the original response.
                    return Http::response(['status' => 'تعداد متغیرها صحیح نیست', 'debug' => $request->data()], 400);
                }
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

    public function test_two_stage_page_enforces_referral_and_one_time_otp_and_real_stock(): void
    {
        [$exec, $approval, $detail, $post] = $this->specialOrder();
        $this->assertTrue($approval->requiresExecutive());
        $this->get($detail)->assertForbidden();
        $this->actingAs($exec)->get($detail)->assertNotFound();
        $this->post($post, ['action'=>'otp', 'version'=>1])->assertNotFound();
        $this->actingAs($this->manager)->get(route('commercial.special-sales.index'))->assertOk()->assertSee('نیاز به ارجاع');
        $this->get($detail)->assertOk()->assertSee('ارجاع به مهندس دست‌آموز')->assertDontSee('دریافت کد تأیید');
        $this->postJson(route('commercial.sales-activity.quota-requests.otp', $approval->uuid), ['version'=>1])
            ->assertUnprocessable()->assertJsonValidationErrors('request');
        $this->post($post, ['action'=>'forward','version'=>1,'reason'=>'فروش یکجای موجودی'])->assertRedirect();
        $this->post($post, ['action'=>'forward','version'=>1])->assertStatus(409);
        $this->post($post, ['action'=>'reject','version'=>2,'reason'=>'عدم موافقت'])->assertNotFound();
        $this->assertSame(0, $this->service->pendingCount($this->manager));
        $this->assertSame(1, $this->service->pendingCount($exec));
        $this->assertSame(1, app(SalesQuotaOutboxService::class)->dispatch()['sent']);
        $this->assertSame($exec->phone, $this->messages[0]['to']);
        $this->actingAs($this->requester)->getJson(route('preinvoice.quota-requests.status', '03100'))
            ->assertOk()->assertJsonPath('stage','executive')->assertJsonPath('requires_executive',true);
        $this->assertValidationError('sales_quota', fn () => DB::transaction(fn () => $this->checkSubmission()));
        $this->actingAs($exec)->get($detail)->assertOk()->assertSee('فروش یکجای موجودی')->assertSee('دریافت کد تأیید');
        $this->post($post, ['action'=>'otp','version'=>2])->assertRedirect($detail);
        $this->assertSame($exec->phone, $this->messages[1]['to']);
        // Keep the same browser session across OTP POST, redirect and final decision.
        $this->withCookie(config('session.cookie'), app('session')->getId());
        $this->get($detail)->assertOk()->assertSee('تأیید فروش ویژه');
        $code = $this->messages[1]['args'][1];
        $this->post($post, ['action'=>'approve','version'=>2,'code'=>$code])->assertRedirect();
        $this->assertSame('approved',$approval->refresh()->status);
        $this->assertSame($exec->id,(int)$approval->approved_by);
        $this->post($post, ['action'=>'approve','version'=>2,'code'=>$code])->assertStatus(409);
        $this->actingAs($this->requester);
        DB::transaction(fn () => $this->checkSubmission());
        $this->assertSame('consumed', $approval->refresh()->status);
        $this->assertValidationError('sales_quota', fn () => DB::transaction(fn () => $this->checkSubmission()));
    }

    public function test_manager_can_refer_from_the_manager_queue_once_without_a_final_decision(): void
    {
        config(['sales_workflow.enabled' => true]);
        $this->manager->permissions()->attach(AccessPermission::where('key', 'page.sales.manager_review')->sole()->id);
        $this->manager = $this->manager->fresh();
        [$exec, $approval, , $post] = $this->specialOrder(99);
        $show = route('commercial.sales-activity.quota-requests.show', $approval->uuid);
        $data = ['action'=>'forward', 'version'=>1, 'reason'=>'فروش یکجای موجودی'];
        $this->actingAs($this->requester)->postJson($post, $data)->assertForbidden();
        $this->actingAs($this->manager)->get(route('sales-workflow.index', ['filter' => 'quota']))
            ->assertOk()->assertSee('۱ تنوع مازاد')->assertSee('نیاز به ارجاع')
            ->assertSee('sf-quota-status is-pending', false);
        $drawer = $this->actingAs($this->manager)->get($show)->assertOk()
            ->assertSee('data-sq-forward-reason', false)->assertSee('data-url="'.$post.'"', false)
            ->assertDontSee('data-sq-send-otp')->assertDontSee('data-sq-system-approve');
        $this->assertMatchesRegularExpression('/<button\b[^>]*\bdata-sq-forward(?=[\s=>])/', $drawer->getContent());
        $this->postJson($post, $data)->assertOk()->assertJson([
            'ok'=>true, 'uuid'=>$approval->uuid, 'version'=>2, 'status'=>'pending', 'stage'=>'executive',
        ]);
        $this->assertSame($data['reason'], $approval->refresh()->forward_note);
        $this->assertSame($exec->id, (int) $approval->executive_id);
        $this->assertNull($approval->approved_by);
        $this->assertSame(0, $this->service->pendingCount($this->manager));
        $this->assertSame(1, $this->service->pendingCount($exec));
        $this->postJson($post, $data)->assertStatus(409);
        $this->get($show)->assertOk()->assertDontSee('data-sq-actions');
        $this->assertSame([], $this->messages);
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
        $this->actingAs($this->manager)->get($detail)->assertOk()->assertSee('دریافت کد تأیید');
        $this->post($post,['action'=>'forward','version'=>1])->assertStatus(409);
        $this->assertSame('approved',$this->approve($approval)->status);
        $this->assertSame(0,$this->service->pendingCount($exec));
    }

    public function test_special_sale_blocked_if_stock_is_short_or_order_changes_after_referral(): void
    {
        [$exec,$approval,$detail,$post] = $this->specialOrder(150);
        $this->actingAs($this->manager)->post($post,['action'=>'forward','version'=>1])->assertRedirect();
        $this->order->items()->update(['quantity'=>151]);
        $this->actingAs($exec)->postJson($post,['action'=>'otp','version'=>2])->assertUnprocessable();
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

    private function challenge(SalesQuotaApproval $approval): string
    {
        $this->actingAs($this->manager);
        $version = $this->service->sendOtp($this->manager, $approval->uuid, self::SESSION, $approval->version);
        $this->assertSame($approval->version, $version);
        $message = $this->messages[array_key_last($this->messages)];
        $this->assertSame(904, $message['bodyId']);
        $this->assertSame($this->manager->phone, $message['to']);
        $this->assertSame('03100', $message['args'][0]);
        $this->assertMatchesRegularExpression('/^[0-9]{6}$/', $message['args'][1]);
        $this->assertSame('sent', $approval->fresh()->otp_delivery_status);
        $this->assertNotSame($message['args'][1], $approval->fresh()->otp_hash);
        return $message['args'][1];
    }

    private function approve(SalesQuotaApproval $approval): SalesQuotaApproval
    {
        $code = $this->challenge($approval);
        return $this->service->approve($this->manager, $approval->uuid, $code, self::SESSION, $approval->version);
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

    public function test_team_request_to_otp_to_seller_submission_is_atomic_and_counts_once(): void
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
        $this->assertNotNull($approved->otp_verified_at);
        $this->assertSame(1, app(SalesQuotaOutboxService::class)->dispatch()['sent']);
        $this->assertSame(905, $this->messages[2]['bodyId']);
        $this->assertSame($this->requester->phone, $this->messages[2]['to']);
        $this->assertSame(['03100', 'تأیید'], $this->messages[2]['args']);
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

    public function test_version_and_session_checks_prevent_approval_then_an_edit_invalidates_the_challenge(): void
    {
        $pending = $this->requestException();
        try {
            $this->service->sendOtp($this->manager, $pending->uuid, self::SESSION, $pending->version + 1);
            $this->fail('A stale request version must not send a code.');
        } catch (HttpExceptionInterface $e) {
            $this->assertSame(409, $e->getStatusCode());
        }
        $this->assertSame([], $this->messages);
        $code = $this->challenge($pending);
        $this->assertValidationError('otp', fn () => $this->service->approve(
            $this->manager, $pending->uuid, $code, 'different-session', $pending->version
        ));
        $this->assertSame('pending', $pending->fresh()->status);
        $this->order->items()->update(['quantity' => 97]);
        $this->assertValidationError('request', fn () => $this->service->approve(
            $this->manager, $pending->uuid, $code, self::SESSION, $pending->version
        ));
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

    public function test_delegate_and_manager_share_pending_orders_but_keep_independent_otp_sessions_and_one_decision(): void
    {
        $pending = $this->requestException();
        $delegate = $this->enableQuotaDelegate();
        foreach ([$this->manager, $delegate] as $reviewer) {
            $this->assertSame(1, $this->service->pendingCount($reviewer));
            $this->assertSame([$pending->id], $this->service->inbox($reviewer)->getCollection()->modelKeys());
            $this->actingAs($reviewer)->get(route('commercial.special-sales.index', ['request' => $pending->uuid]))
                ->assertOk()->assertSee('دریافت کد تأیید');
        }

        $managerCode = $this->challenge($pending);
        $this->actingAs($delegate);
        $session = 'delegate-session';
        $this->service->sendOtp($delegate, $pending->uuid, $session, $pending->version);
        $this->assertSame([$this->manager->phone, $delegate->phone], array_column($this->messages, 'to'));
        $code = $this->messages[1]['args'][1];
        $this->assertMatchesRegularExpression('/^[0-9]{6}$/', $code);
        $this->assertTrue($this->service->hasUsableChallenge($pending->fresh(), $this->manager, self::SESSION));
        $this->assertTrue($this->service->hasUsableChallenge($pending->fresh(), $delegate, $session));
        $this->assertFalse($this->service->hasUsableChallenge($pending->fresh(), $this->manager, $session));
        $this->assertValidationError('otp', fn () => $this->service->approve(
            $delegate, $pending->uuid, $code, self::SESSION, $pending->version
        ));
        // Independent random codes can coincide. Only a different code is an invalid guess.
        if ($managerCode !== $code) {
            $this->assertValidationError('otp', fn () => $this->service->approve(
                $delegate, $pending->uuid, $managerCode, $session, $pending->version
            ));
        }
        $approved = $this->service->approve($delegate, $pending->uuid, $code, $session, $pending->version);
        $this->assertSame('approved', $approved->status);
        $this->assertSame($this->manager->id, (int) $approved->approver_id);
        $this->assertSame($delegate->id, (int) $approved->approved_by);
        $this->assertSame($delegate->id, (int) $approved->decided_by);
        $this->assertFalse($this->service->hasUsableChallenge($approved, $this->manager, self::SESSION));
        $this->actingAs($this->manager)->post(route('commercial.special-sales.decide', $pending->uuid), [
            'action' => 'approve', 'version' => $pending->version, 'code' => $managerCode,
        ])->assertStatus(409);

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
            $this->actingAs($reviewer)->postJson($post, ['action' => 'otp', 'version' => 1])
                ->assertUnprocessable()->assertJsonValidationErrors('request');
            $this->postJson($post, ['action' => 'approve', 'version' => 1, 'code' => '123456'])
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
        $this->actingAs($exec)->get($detail)->assertOk()->assertSee('دریافت کد تأیید');
        $this->service->sendOtp($exec, $approval->uuid, 'exec-session', $approval->version);
        $this->assertSame($exec->phone, $this->messages[0]['to']);
        $this->service->approve($exec, $approval->uuid, $this->messages[0]['args'][1], 'exec-session', $approval->version);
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
        $this->postJson(route($prefix.'otp', $approval->uuid), ['version' => 1])->assertOk();
        $this->withCookie(config('session.cookie'), app('session')->getId());
        $this->get(route($prefix.'show', $approval->uuid))->assertOk()->assertSee('ارسال مجدد کد');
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
        $this->actingAs($this->manager)->get($detail)->assertOk()->assertSee('دریافت کد تأیید')
            ->assertDontSee('value="system_approve"', false);
        $this->postJson($post, ['action' => 'system_approve', 'version' => 1])->assertForbidden();
        $this->postJson(route($prefix.'approve', $approval->uuid), ['system_approve' => 1, 'version' => 1])->assertForbidden();
        $this->challenge($approval);
        foreach ([$first, $second] as $reviewer) {
            $this->actingAs($reviewer)->get($detail)->assertOk()->assertSee('تأیید سیستمی')->assertDontSee('value="otp"', false);
            $this->get(route($prefix.'show', $approval->uuid))->assertOk()->assertSee('تأیید سیستمی')->assertDontSee('data-sq-send-otp');
            $this->postJson($post, ['action' => 'otp', 'version' => 1])->assertForbidden();
            $this->postJson(route($prefix.'otp', $approval->uuid), ['version' => 1])->assertForbidden();
        }
        $this->assertSame([$this->manager->phone, $this->manager->phone], array_column($this->messages, 'to'));
        $this->assertTrue($this->service->hasUsableChallenge($approval->fresh(), $this->manager, self::SESSION));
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

    public function test_system_reviewers_can_only_refer_special_sales_to_the_executive_for_final_otp(): void
    {
        [$first, $second] = $this->enableSystemReviewers();
        [$exec, $approval, $detail, $post] = $this->specialOrder(99);
        $this->actingAs($first)->get($detail)->assertOk()->assertSee('ارجاع به مهندس دست‌آموز')
            ->assertDontSee('value="system_approve"', false);
        $this->postJson($post, ['action' => 'system_approve', 'version' => 1])->assertUnprocessable();
        $this->actingAs($second)->post($post, ['action' => 'forward', 'version' => 1])->assertRedirect();
        $this->assertSame($second->id, (int) $approval->refresh()->forwarded_by);
        $this->assertSame(0, $this->service->pendingCount($first));
        $this->actingAs($exec)->postJson($post, ['action' => 'system_approve', 'version' => 2])->assertForbidden();
        $this->assertSame('pending', $approval->refresh()->status);
        $this->assertNull($approval->system_approved_at);
        $this->assertSame([], $this->messages);
        $this->get($detail)->assertOk()->assertSee('دریافت کد تأیید');
    }

    public function test_all_sellers_opt_in_restores_the_original_pending_request_and_allows_otp_approval(): void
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
        $this->assertNotNull($approved->otp_verified_at);
        $this->assertCount(1, $this->messages);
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
        // A changed contact must never redirect the OTP away from the configured number.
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

        foreach (['otp' => [], 'approve' => ['code' => '000000'], 'reject' => ['reason' => 'بررسی دوباره درخواست'], 'sms.retry' => []] as $action => $data) {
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

    public function test_team_transfer_after_a_successful_send_blocks_confirmation_before_code_verification(): void
    {
        $pending = $this->requestException();
        $this->actingAs($this->manager);
        $prefix = 'commercial.sales-activity.quota-requests.';
        $this->postJson(route($prefix.'otp', $pending->uuid), ['version' => $pending->version])
            ->assertOk()->assertJsonPath('ok', true);
        $this->assertCount(1, $this->messages);
        $this->assertSame('sent', $pending->fresh()->otp_delivery_status);
        $this->requester->forceFill(['manager_id' => null])->save();
        $this->postJson(route($prefix.'approve', $pending->uuid), [
            'version' => $pending->version, 'code' => $this->messages[0]['args'][1],
        ])->assertNotFound()->assertJsonPath('code', 'quota_request_unavailable')
            ->assertDontSee('SalesQuotaApproval')->assertJsonMissingPath('trace');
        $pending->refresh();
        $this->assertSame('pending', $pending->status);
        $this->assertNull($pending->otp_verified_at);
        $this->assertSame(0, $pending->otp_attempts);
        $this->assertCount(1, $this->messages);
    }

    public function test_provider_rejection_clears_the_challenge_and_never_approves_the_document(): void
    {
        $pending = $this->requestException();
        $this->providerAccepts = false;
        try {
            $this->service->sendOtp($this->manager, $pending->uuid, self::SESSION, $pending->version);
            $this->fail('A rejected pattern cannot unlock approval.');
        } catch (ValidationException $error) {
            $message = $error->errors()['otp'][0];
            $this->assertStringContainsString('شماره پیش‌فاکتور', $message);
            $this->assertStringContainsString('کد شش‌رقمی', $message);
        }
        $event = \App\Models\ActivityLog::where('action', 'sales_quota_otp_delivery_failed')
            ->where('subject_id', $pending->id)->sole();
        $this->assertSame('parameters', $event->properties['failure_reason']);
        $this->assertSame(400, $event->properties['http_status']);
        $this->assertSame($message, $event->description);
        $this->assertCount(1, $this->messages);
        $visible = $message.json_encode($event->properties, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        foreach ([$this->messages[0]['args'][1], $this->manager->phone, 'تعداد متغیرها صحیح نیست', 'test-only-fake-token'] as $sensitive) {
            $this->assertStringNotContainsString($sensitive, $visible);
        }
        $pending->refresh();
        $this->assertSame('pending', $pending->status);
        $this->assertSame('failed', $pending->otp_delivery_status);
        $this->assertNull($pending->otp_hash);
        $this->assertNull($pending->otp_challenge_id);
        $this->assertFalse($this->service->hasUsableChallenge($pending, $this->manager, self::SESSION));
    }

    public function test_http_200_with_zero_receipt_leaves_only_safe_diagnostics_and_requires_a_fresh_send(): void
    {
        $pending = $this->requestException();
        $this->actingAs($this->manager);
        $this->noReceipt = true;
        try {
            $this->service->sendOtp($this->manager, $pending->uuid, self::SESSION, $pending->version);
            $this->fail('A response without a receipt cannot unlock approval.');
        } catch (ValidationException $error) {
            $message = $error->errors()['otp'][0];
            $this->assertStringContainsString('رسید', $message);
        }
        $event = \App\Models\ActivityLog::where('action', 'sales_quota_otp_delivery_failed')
            ->where('subject_id', $pending->id)->sole();
        $this->assertSame('missing_receipt', $event->properties['failure_reason']);
        $this->assertSame(200, $event->properties['http_status']);
        $this->assertSame('zero', $event->properties['provider_diagnostic']['receipt']);
        $this->assertSame(27, $event->properties['provider_diagnostic']['error_code']);
        $this->assertCount(1, $this->messages);
        $visible = $message.json_encode($event->properties, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        foreach ([$this->messages[0]['args'][1], $this->manager->phone, 'پاسخ خصوصی', 'test-only-fake-token', 'https://'] as $sensitive) {
            $this->assertStringNotContainsString($sensitive, $visible);
        }
        $pending->refresh();
        $this->assertSame('pending', $pending->status);
        $this->assertSame('failed', $pending->otp_delivery_status);
        $this->assertNull($pending->otp_hash);
        $this->assertNull($pending->otp_challenge_id);
        $this->assertFalse($this->service->hasUsableChallenge($pending, $this->manager, self::SESSION));
        $this->noReceipt = false;
        $this->travel(61)->seconds();
        $this->service->sendOtp($this->manager, $pending->uuid, self::SESSION, $pending->version);
        $this->assertCount(2, $this->messages);
        $this->assertTrue($this->service->hasUsableChallenge($pending->fresh(), $this->manager, self::SESSION));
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

    public function test_a_missing_otp_template_does_not_spend_a_send_or_create_a_challenge(): void
    {
        $pending = $this->requestException();
        config(['sales-quota.otp_pattern' => '']);
        $this->assertValidationError('otp', fn () => $this->service->sendOtp(
            $this->manager, $pending->uuid, self::SESSION, $pending->version
        ));
        $pending->refresh();
        $this->assertNull($pending->otp_challenge_id);
        $this->assertSame(0, $pending->otp_send_count);
        $this->assertSame([], $this->messages);
    }

    public function test_five_wrong_attempts_across_a_resend_persist_and_lock_the_request(): void
    {
        $pending = $this->requestException();
        $code = $this->challenge($pending);
        for ($i = 1; $i <= 5; $i++) {
            if ($i === 3) {
                $this->travel(61)->seconds();
                $code = $this->challenge($pending);
            }
            $wrong = $code === '111111' ? '222222' : '111111';
            $this->assertValidationError('otp', fn () => $this->service->approve(
                $this->manager, $pending->uuid, $wrong, self::SESSION, $pending->version
            ));
            $this->assertSame($i, $pending->fresh()->otp_attempts);
        }
        $this->assertNull($pending->fresh()->otp_hash);
        $this->travel(16)->minutes();
        $this->assertValidationError('otp', fn () => $this->service->sendOtp(
            $this->manager, $pending->uuid, self::SESSION, $pending->version
        ));
        $this->assertCount(2, $this->messages);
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
