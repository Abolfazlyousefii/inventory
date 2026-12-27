<?php

namespace Tests\Feature;

use App\Models\{Customer, PreinvoiceDraftReservation, PreinvoiceOrder, User, WarehouseStock};
use App\Services\{MySalesDocumentsService, NotificationService, PreinvoiceReservationService, SalesWorkflowItems, WarehouseSalesLimits};
use App\Support\SalesWorkflow;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\Models\{Permission, Role};
use Tests\Support\InventorySqliteTestSchema;
use Tests\TestCase;

require_once __DIR__.'/../Support/LargePayloadFixtures.php';

class SalesWorkflowSubmissionTest extends TestCase
{
    use RefreshDatabase;

    private User $seller;
    private Customer $customer;
    private array $rows;

    protected function setUp(): void
    {
        parent::setUp();
        Http::fake();
        config(['sales_workflow.enabled' => true]);
        $this->travelTo(now()->setDate(2026, 12, 20)->setTime(16, 0));
        $key = 'page.sales.preinvoices';
        $permission = Permission::where('key', $key)->first() ?? Permission::findOrCreate($key, 'web');
        $permission->forceFill(['key' => $key])->save();
        $role = Role::findOrCreate('sales-flow-test', 'web');
        $role->givePermissionTo($permission);
        $this->seller = User::factory()->create(['is_active' => true, 'can_access_erp' => true, 'is_seller' => true]);
        $this->seller->assignRole($role);
        $this->customer = Customer::factory()->create();
        $this->customer->assignment()->create(['seller_id' => $this->seller->id]);
        $this->actingAs($this->seller);
        $this->rows = largePayloadProducts(2);
    }

    private function payload(int $quantity = 10, array $extra = []): array
    {
        return largePayloadPost([['quantity' => $quantity] + $this->rows[0]], $extra + [
            'customer_id' => $this->customer->id, 'customer_mobile' => $this->customer->mobile,
            'sales_note' => 'بررسی شرایط خرید',
        ]);
    }

    private function enableQuota(): void
    {
        $rule = app(WarehouseSalesLimits::class)->save([
            'level' => 'variant', 'target_id' => $this->rows[0]['variant_id'],
            'target_ids' => [$this->rows[0]['variant_id']], 'allocation' => 'each',
            'mode' => 'percent', 'fixed' => null, 'percent_bps' => 100, 'minimum' => 0,
            'scope' => 'seller', 'period' => 'range', 'date_from' => '2026-12-19', 'date_to' => '2026-12-24',
        ], (string) Str::uuid(), $this->seller->id);
        $rule->forceFill(['enabled_at' => now()])->save();
    }

    private function freeStock(): int
    {
        return (int) WarehouseStock::where('product_variant_id', $this->rows[0]['variant_id'])->value('quantity');
    }

    private function submit(): PreinvoiceOrder
    {
        $this->post(route('preinvoice.draft.save'), $this->payload())->assertSessionHasNoErrors();
        return PreinvoiceOrder::with('items')->sole();
    }

    public function test_submit_requires_note_and_no_discounts_and_uses_catalog_prices(): void
    {
        $url = route('preinvoice.draft.save');
        $this->get(route('preinvoice.create'))->assertOk()
            ->assertSee('name="sales_note"', false)->assertDontSee('name="payment_terms_note"', false)
            ->assertSee('ارسال به مدیر فروش')->assertSee('۲۴ ساعت');
        $this->post($url, $this->payload(10, ['sales_note' => '  ']))->assertSessionHasErrors('sales_note');
        $this->post($url, $this->payload(10, ['customer_id' => null]))->assertSessionHasErrors('customer_id');
        $this->post($url, $this->payload(10, ['discount_amount' => 100]))->assertSessionHasErrors('discount_amount');
        $this->post($url, $this->payload(10, ['discount_breakdown' => '{"order_discount_value":10}']))->assertSessionHasErrors('discount_amount');
        $this->rows[0]['line_discount_amount'] = 1;
        $this->post($url, $this->payload())->assertSessionHasErrors('discount_amount');
        $this->rows[0]['line_discount_amount'] = 0;
        $this->rows[0]['price'] = 1;
        $this->post($url, $this->payload())->assertSessionHasErrors('products.0.price');
        $this->assertDatabaseCount('preinvoice_orders', 0);
        $this->assertSame(1000, $this->freeStock());
    }

    public function test_seller_shipping_preference_does_not_charge_a_tariff_before_dispatch(): void
    {
        $method = \App\Models\ShippingMethod::create(['name' => 'پیک حضوری', 'price' => 1000]);
        $this->post(route('preinvoice.draft.save'), $this->payload(10, [
            'shipping_id' => $method->id, 'shipping_price' => 5000,
        ]))->assertSessionHasNoErrors();
        $order = PreinvoiceOrder::sole();
        $this->assertSame('manager', $order->sales_stage);
        $this->assertSame(0, $order->shipping_price);
        $this->assertSame(10_010, (int) $order->total_price);
    }

    public function test_submission_is_idempotent_and_does_not_notify_finance_or_allow_collaborative_edits(): void
    {
        $this->partialMock(NotificationService::class)->shouldNotReceive('notifyRoleAfterCommit');
        $payload = $this->payload();
        foreach ([1, 2] as $attempt) {
            $this->post(route('preinvoice.draft.save'), $payload)->assertSessionHasNoErrors();
        }
        $order = PreinvoiceOrder::sole();
        $this->assertSame('manager', $order->sales_stage);
        $this->assertSame(PreinvoiceOrder::STATUS_PENDING_FINANCE, $order->status);
        $this->assertSame(now()->addHours(24)->timestamp, $order->stock_frozen_until->timestamp);
        $this->assertCount(1, $order->sales_history);
        $this->assertSame('بررسی شرایط خرید', $order->sales_history[0]['note']);
        $this->assertSame(990, $this->freeStock());
        $this->assertDatabaseCount('invoices', 0);
        $this->assertSame(10, (int) PreinvoiceDraftReservation::sole()->quantity);
        $customerPrint = route('preinvoice.my.show', ['uuid' => $order->uuid, 'mode' => 'customer']);
        $this->get(route('preinvoice.my.index'))->assertOk()->assertSee('در انتظار مدیر فروش')
            ->assertSee($customerPrint, false);
        foreach ([$customerPrint, route('preinvoice.my.show', $order->uuid).'?print=1', route('preinvoice.print', $order->uuid)] as $url) {
            $this->get($url)->assertOk()->assertSeeText('مبلغ نهایی فاکتور')->assertSeeText('نسخه انبار');
        }
        $this->get(route('preinvoice.my.index', ['status' => 'pending_finance']))->assertOk()->assertDontSee($order->uuid);
        $this->get(route('preinvoice.my.index', ['status' => MySalesDocumentsService::MANAGER_REVIEW]))
            ->assertOk()->assertSee($order->uuid);
        $this->get(route('preinvoice.my.show', $order->uuid))->assertOk()->assertSee('بررسی شرایط خرید')
            ->assertSee('روند فروش')->assertDontSee('<th>تخفیف ردیف</th>', false);
        foreach (['manager', 'finance', 'returned'] as $stage) {
            $order->forceFill(['sales_stage' => $stage])->save();
            $this->postJson(route('preinvoice.collaborative.change', $order->uuid), [
                'action' => 'remove', 'item_id' => $order->items->sole()->id, 'reason' => 'تغییر مستقیم',
            ])->assertForbidden();
        }
    }

    public function test_warehouse_reviewer_prints_only_the_pick_slip_even_with_customer_query(): void
    {
        config(['customer_invoice_payment.name' => 'صاحب حساب نمونه']);
        $this->post(route('preinvoice.draft.save'), $this->payload())->assertSessionHasNoErrors();
        $order = PreinvoiceOrder::sole();
        $key = 'page.sales.preinvoice_warehouse_review';
        $permission = Permission::where('key', $key)->first() ?? Permission::findOrCreate($key, 'web');
        $permission->forceFill(['key' => $key])->save();
        $role = Role::findOrCreate('warehouse', 'web');
        $role->givePermissionTo($permission);
        $picker = User::factory()->create(['is_active' => true, 'can_access_erp' => true]);
        $picker->assignRole($role);
        $this->actingAs($picker)->get(route('preinvoice.print', ['uuid' => $order->uuid, 'mode' => 'customer']))
            ->assertOk()->assertSeeText('برگه بررسی موجودی')->assertDontSeeText('ریال')
            ->assertDontSeeText('صاحب حساب نمونه')->assertDontSeeText('مانده بدهکاری مشتری');
    }

    public function test_manager_can_exceed_seller_quota_but_not_available_stock_or_the_deadline(): void
    {
        $this->enableQuota();
        $this->post(route('preinvoice.draft.save'), $this->payload(11))->assertSessionHasErrors('preinvoice');
        $order = $this->submit();
        $deadline = $order->stock_frozen_until;
        $item = $order->items->sole();
        $service = app(SalesWorkflowItems::class);
        $this->assertSame(['available' => 1000, 'quota' => 10], $service->limits($order)[$item->id]);
        $this->travel(2)->hours();
        $manager = User::factory()->create();
        $order = $service->sync($order, [$item->id => 20], $manager);
        $this->assertSame(980, $this->freeStock());
        $this->assertSame(20020, (int) $item->fresh()->line_total);
        $this->assertSame($deadline->timestamp, $order->stock_frozen_until->timestamp);
        try {
            $service->sync($order, [$item->id => 1001], $manager);
            $this->fail('Overbooking succeeded.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('موجودی', $e->getMessage());
        }
        $this->assertSame(980, $this->freeStock());
        $this->assertSame(20, (int) $item->fresh()->quantity);
        $service->sync($order, [$item->id => 7], $manager);
        $this->assertSame(993, $this->freeStock());
        $this->travel(22)->hours();
        $this->assertTrue(app(PreinvoiceReservationService::class)->expireOrderIfFrozenUntilPassed($order));
        $this->assertSame(1000, $this->freeStock());
        $this->expectException(ValidationException::class);
        $service->sync($order, [$item->id => 3], $manager);
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('protectedScopes')]
    public function test_manager_cannot_bypass_shared_ceiling_by_increasing_two_rows_together(string $scope): void
    {
        $rule = app(WarehouseSalesLimits::class)->save([
            'level'=>'variant', 'target_id'=>$this->rows[0]['variant_id'],
            'target_ids'=>array_column($this->rows, 'variant_id'), 'allocation'=>'shared',
            'mode'=>'count', 'fixed'=>10, 'percent_bps'=>null, 'minimum'=>0,
            'scope'=>$scope, 'period'=>'range', 'date_from'=>'2026-12-19', 'date_to'=>'2026-12-24',
        ], (string) Str::uuid(), $this->seller->id);
        $rule->forceFill(['enabled_at'=>now()])->save();
        $rows = array_map(fn ($row) => ['quantity'=>4] + $row, $this->rows);
        $this->post(route('preinvoice.draft.save'), largePayloadPost($rows, [
            'customer_id'=>$this->customer->id, 'customer_mobile'=>$this->customer->mobile, 'sales_note'=>'قانون مشترک',
        ]))->assertSessionHasNoErrors();
        $order = PreinvoiceOrder::with('items')->sole();
        $amounts = array_fill_keys($order->items->modelKeys(), 6);
        $service = app(SalesWorkflowItems::class);
        foreach ([false,true] as $lock) {
            try {
                if ($lock) $service->sync($order, $amounts, $this->seller);
                else $service->previewIncreases($order, $amounts);
                $this->fail('Two increases together exceed the shared cap.');
            } catch (ValidationException $e) {
                $this->assertStringContainsString('مشترک', $e->errors()['preinvoice'][0]);
            }
        }
        $this->assertSame(8, (int) $order->items()->sum('quantity'));
        $this->assertSame(996, $this->freeStock());
        $updated = $service->sync($order, array_fill_keys($order->items->modelKeys(), 5), $this->seller);
        $this->assertSame(10, (int) $updated->items()->sum('quantity'));
        $this->assertSame($order->sales_limit_submitted_at, $updated->sales_limit_submitted_at);
    }

    public static function protectedScopes(): array
    {
        return [['customer'], ['company'], ['document']];
    }

    public function test_returned_order_remains_reserved_and_only_the_creator_can_resubmit_it(): void
    {
        InventorySqliteTestSchema::forReservationProductLookup();
        $this->enableQuota();
        $order = $this->submit();
        $deadline = $order->stock_frozen_until;
        $order->sales_stage = 'returned';
        $order->sales_terms = ['plan' => ['net' => 10010, 'increase' => 600, 'total' => 10610]];
        SalesWorkflow::record($order, $this->seller, 'ارجاع', 'اصلاح درخواست');
        $order->save();
        $this->travel(2)->hours();
        $counts = app(MySalesDocumentsService::class)->counts($this->seller->id);
        $this->assertSame(1, $counts['needs-correction']);
        $this->assertSame(0, $counts['active']);
        $this->get(route('preinvoice.my.index', ['tab' => 'needs-correction']))->assertOk()->assertSee('اصلاح درخواست');
        $this->get(route('preinvoice.draft.edit', $order->uuid))->assertOk()->assertSee('ارسال مجدد به مدیر فروش');
        $productUrl = route('preinvoice.api.product', ['product' => $this->rows[0]['product_id'], 'preinvoice_uuid' => $order->uuid]);
        $this->getJson($productUrl)->assertOk()->assertJsonPath('data.product.varieties.0.max_selectable_for_current_form', 1000);
        $url = route('preinvoice.draft.update', $order->uuid);
        $other = User::factory()->create(['is_active' => true, 'can_access_erp' => true, 'is_seller' => true]);
        $other->assignRole('sales-flow-test');
        $this->actingAs($other)->getJson($productUrl)->assertOk()->assertJsonPath('data.product.varieties.0.max_selectable_for_current_form', 990);
        $this->actingAs($other)->put($url, $this->payload())->assertForbidden();
        $referral = ['sales_referral_version' => SalesWorkflow::version($order->refresh())];
        $this->actingAs($this->seller)->put($url, $this->payload(8, ['intent' => 'draft'] + $referral))->assertSessionHasErrors('preinvoice');
        $this->put($url, $this->payload(11, $referral))->assertSessionHasErrors('preinvoice');
        $this->assertSame(990, $this->freeStock());
        $this->put($url, $this->payload(10, $referral))->assertSessionHasNoErrors()->assertRedirect(route('preinvoice.my.index'));
        $this->assertSame('manager', $order->refresh()->sales_stage);
        $this->assertNull($order->sales_terms);
        $this->assertSame(10010, (int) $order->total_price);
        $this->assertCount(3, $order->sales_history);
        $this->assertSame($deadline->timestamp, $order->stock_frozen_until->timestamp);
        $this->assertSame($deadline->timestamp, PreinvoiceDraftReservation::whereNull('released_at')->sole()->expires_at->timestamp);
        $this->assertSame(990, $this->freeStock());
    }

    public function test_my_document_displays_current_agreement_and_the_decision_trail(): void
    {
        $order = $this->submit();
        $order->sales_terms = ['plan' => [
            'cash' => 5010, 'net' => 10010, 'increase' => 300, 'total' => 10310,
            'cheques' => [['due_date' => '1405/11/01', 'amount' => 5300]],
        ]];
        $order->sales_stage = 'finance';
        SalesWorkflow::record($order, $this->seller, 'توافق چکی', 'مورد توافق طرفین', 'یک چک');
        $order->save();
        $this->get(route('preinvoice.my.show', $order->uuid))->assertOk()
            ->assertSee('توافق چکی')->assertSee('مورد توافق طرفین')->assertSee('بررسی شرایط خرید')
            ->assertSee('کارمزد فروش اقساطی')->assertSee('1405/11/01')->assertSee('سهم نقدی');
        $order->forceFill(['sales_stage' => 'manager'])->save();
        $this->get(route('preinvoice.my.show', $order->uuid))->assertOk()->assertDontSee('سهم نقدی');
    }

    public function test_saving_a_draft_is_optional_and_submitting_it_routes_to_manager(): void
    {
        $draft = $this->payload(5, ['intent' => 'draft', 'sales_note' => '']);
        $this->post(route('preinvoice.draft.save'), $draft)->assertSessionHasNoErrors();
        $order = PreinvoiceOrder::sole();
        $this->assertNull($order->sales_stage);
        $url = route('preinvoice.draft.update', $order->uuid);
        $this->put($url, $this->payload(8, ['sales_note' => '']))->assertSessionHasErrors('sales_note');
        $this->put($url, $this->payload(8))->assertSessionHasNoErrors();
        $this->assertSame('manager', $order->refresh()->sales_stage);
        $this->assertSame(992, $this->freeStock());
    }

    public function test_an_authorized_non_seller_also_uses_the_manager_queue_and_can_resume_a_saved_note(): void
    {
        $this->seller->forceFill(['is_seller' => false])->save();
        $this->post(route('preinvoice.draft.save'), $this->payload(5, [
            'intent' => 'draft', 'sales_note' => 'توافق اولیه با مشتری',
        ]))->assertSessionHasNoErrors();
        $order = PreinvoiceOrder::sole();
        $this->get(route('preinvoice.draft.edit', $order->uuid))->assertOk()->assertSee('توافق اولیه با مشتری');
        $this->put(route('preinvoice.draft.update', $order->uuid), $this->payload(7))->assertSessionHasNoErrors();
        $this->assertSame('manager', $order->refresh()->sales_stage);
        $this->assertSame($this->seller->id, $order->created_by);
        $this->assertNull($order->seller_id);
    }
}
