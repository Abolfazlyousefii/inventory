<?php

namespace Tests\Feature;

use App\Models\{Cheque, Customer, Invoice, InvoicePayment, PreinvoiceOrder, User, WarehouseStock};
use App\Services\DashboardWorkspaceService;
use App\Services\PaymentRegistrationService;
use App\Services\ReceivedChequeCollection;
use App\Services\SalesQueueCounts;
use App\Services\SalesWorkflow\ManagerReview;
use App\Services\SalesWorkflow\SaleDiscrepancy;
use App\Services\SalesWorkflowItems;
use App\Support\AccountStatementAccess;
use App\Support\{JalaliDate, SalesWorkflow};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Spatie\Permission\Models\{Permission, Role};
use Tests\TestCase;

require_once __DIR__.'/../Support/LargePayloadFixtures.php';

final class SalesWorkflowReviewTest extends TestCase
{
    use RefreshDatabase;

    private User $seller;
    private User $manager;
    private User $finance;
    private PreinvoiceOrder $order;
    private array $quote;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame(':memory:', config('database.connections.sqlite.database'));
        config(['sales_workflow.enabled' => true, 'tracking_sms.enabled' => false]);
        Http::fake();
        $this->travelTo(now()->setDate(2026, 12, 20)->setTime(16, 0));
        $this->seller = $this->staff('preinvoices');
        $this->manager = $this->staff('manager_review');
        $this->finance = $this->staff('preinvoice_finance_review');
        $customer = Customer::factory()->create();
        $customer->assignment()->create(['seller_id' => $this->seller->id]);
        $this->actingAs($this->seller)->post(route('preinvoice.draft.save'), largePayloadPost(largePayloadProducts(1), [
            'sales_note' => 'شرایط فروش بررسی شود', 'customer_id' => $customer->id, 'customer_mobile' => $customer->mobile,
        ]))->assertSessionHasNoErrors();
        $this->order = PreinvoiceOrder::with('items')->sole();
        $this->quote = [
            'version' => SalesWorkflow::version($this->order), 'note' => 'توافق با مشتری',
            'quantities' => [$this->order->items->sole()->id => '۱۰'], 'discount' => '۱٬۰۱۰',
            'payment' => ['cash' => '۳٬۰۰۰', 'rate' => '۳', 'cheques' => [
                ['due_date' => JalaliDate::date(now()->addDays(60)), 'amount' => '', 'weight' => '1'],
            ]],
        ];
    }

    private function staff(string $key): User
    {
        $permissionKey = 'page.sales.'.$key;
        $permission = Permission::where('key', $permissionKey)->first() ?? Permission::findOrCreate($permissionKey, 'web');
        $permission->forceFill(['key' => $permissionKey])->save();
        $role = Role::findOrCreate('review-'.$key, 'web');
        $role->givePermissionTo($permission);
        $user = User::factory()->create(['is_active' => true, 'can_access_erp' => true, 'is_seller' => $key === 'preinvoices']);
        $user->assignRole($role);

        return $user;
    }

    private function url(string $action = ''): string
    {
        return $action === '' ? route('sales-workflow.show', $this->order) : route('sales-workflow.act', [$this->order, $action]);
    }

    public function test_production_requires_explicit_activation_and_ignores_local_assignments(): void
    {
        $staff = User::factory()->create(['is_active' => true, 'can_access_erp' => true]);
        $previous = app()->environment();
        try {
            app()->instance('env', 'production');
            config(['sales_workflow.enabled' => false, 'sales_workflow.local_review_user_id' => $staff->id]);
            $this->assertFalse(\App\Support\SalesWorkflow::enabled());
            config(['sales_workflow.enabled' => true]);
            $this->assertTrue(\App\Support\SalesWorkflow::enabled());
            $this->assertFalse(\App\Support\SalesWorkflow::localAssignment($staff, $staff->id));
            $this->assertFalse(\App\Support\SalesWorkflow::canReview($staff, 'manager'));
        } finally {
            app()->instance('env', $previous);
        }
    }

    public function test_local_review_assignment_is_individual_and_does_not_grant_finance(): void
    {
        $role = Role::findOrCreate('SaleManager', 'web');
        [$target, $peer] = User::factory()->count(2)->create(['is_active' => true, 'can_access_erp' => true]);
        $target->assignRole($role);
        $peer->assignRole($role);
        config(['sales_workflow.local_review_user_id' => (string) $target->id]);
        $this->actingAs($target)->get(route('sales-workflow.index'))->assertOk()
            ->assertSee('data-sales-queue="manager">۱</span>', false);
        $this->get($this->url())->assertOk();
        $this->assertFalse(SalesWorkflow::canReview($target, 'finance'));
        $this->actingAs($peer)->get(route('sales-workflow.index'))->assertForbidden();
        $this->post($this->url('approve'), $this->quote)->assertForbidden();
        $this->assertSame('manager', $this->order->fresh()->sales_stage);
        $target->is_active = false;
        $this->assertFalse(SalesWorkflow::canReview($target, 'manager'));
        $target->is_active = true;
        $target->can_access_erp = false;
        $this->assertFalse(SalesWorkflow::canReview($target, 'manager'));
        $target->can_access_erp = true;
        config(['sales_workflow.enabled' => false]);
        $this->assertFalse(\App\Support\PageAccessCatalog::userCan($target, 'page.sales.manager_review'));
    }

    public function test_read_only_finance_cannot_approve_an_agreement(): void
    {
        $this->actingAs($this->manager)->post($this->url('approve'), $this->quote)->assertSessionHasNoErrors();
        $this->finance->assignRole(Role::findOrCreate(AccountStatementAccess::ROLE, 'web'));
        $this->assertFalse(SalesWorkflow::canReview($this->finance, 'finance'));
        $this->actingAs($this->finance)->get($this->url())->assertForbidden();
        $this->assertSame('finance', $this->order->fresh()->sales_stage);
        $this->assertSame(0, Invoice::count());
    }

    public function test_local_discount_assignment_requires_collection_and_does_not_grant_price_changes(): void
    {
        $key = 'page.warehouse.collection';
        $permission = Permission::where('key', $key)->first() ?? Permission::findOrCreate($key, 'web');
        $permission->forceFill(['key' => $key])->save();
        $role = Role::findOrCreate('local-collection', 'web');
        $role->givePermissionTo($permission);
        [$target, $peer] = User::factory()->count(2)->create(['is_active' => true, 'can_access_erp' => true]);
        $target->assignRole($role);
        $peer->assignRole($role);
        config(['sales_workflow.local_discount_user_id' => (string) $target->id]);
        $this->assertTrue(SaleDiscrepancy::canDiscount($target));
        $this->assertFalse($target->hasPermission('warehouse.collection.adjust_price'));
        $this->assertFalse(SaleDiscrepancy::canDiscount($peer));
        config(['sales_workflow.local_discount_user_id' => $this->seller->id]);
        $this->assertFalse(SaleDiscrepancy::canDiscount($this->seller));
    }

    public function test_manager_cannot_increase_a_bundle_disabled_for_erp_after_reservation(): void
    {
        $item = $this->order->items->sole();
        DB::table('products')->where('id', $item->product_id)->update([
            'is_bundle' => true, 'bundle_stock_mode' => 'automatic',
            'bundle_site_auto_publish' => false, 'bundle_erp_sales_enabled' => false,
        ]);
        $items = app(SalesWorkflowItems::class);
        $this->assertSame($item->quantity, $items->limits($this->order->fresh())[$item->id]['available']);
        $this->assertLessThan(10, $item->quantity); // The quote requests ten units.
        $this->actingAs($this->manager)->post($this->url('approve'), $this->quote)
            ->assertSessionHasErrors("quantities.{$item->id}");
        $this->assertSame($item->quantity, $item->fresh()->quantity);
        $this->assertSame('manager', $this->order->fresh()->sales_stage);
    }

    public function test_sidebar_counts_only_visible_active_queues_including_reapprovals_without_releasing_reservations(): void
    {
        $queues = app(SalesQueueCounts::class);
        $this->assertSame([], $queues->forUser($this->seller));
        $this->assertSame(['manager' => 1], $queues->forUser($this->manager));
        $this->assertSame([], $queues->forUser($this->finance));
        $this->actingAs($this->manager)->get(route('sales-workflow.index'))->assertOk()
            ->assertSee('data-sales-queue="manager">۱</span>', false)
            ->assertDontSee('data-sales-queue="finance"', false);
        $this->post($this->url('approve'), $this->quote)->assertSessionHasNoErrors();
        foreach ([
            Invoice::STATUS_PENDING_FINANCE_REAPPROVAL, Invoice::STATUS_PENDING_COLLECTION,
            Invoice::STATUS_WAREHOUSE_RECEIVED, Invoice::STATUS_COLLECTING, Invoice::STATUS_READY_TO_SHIP,
            Invoice::STATUS_SHIPPED,
        ] as $index => $status) {
            Invoice::create([
                'uuid' => '0810'.$index, 'customer_id' => $this->order->customer_id, 'customer_name' => 'آزمایشی',
                'total' => 10000, 'subtotal' => 10000, 'status' => $status, 'document_date' => today(),
            ]);
        }
        $this->assertSame([], $queues->forUser($this->manager));
        $this->assertSame(['finance' => 2], $queues->forUser($this->finance));
        $admin = User::factory()->create(['is_active' => true, 'can_access_erp' => true]);
        $admin->assignRole(Role::findOrCreate('Admin', 'web'));
        $this->assertSame(['finance' => 2, 'collection' => 3, 'shipping' => 1], $queues->forUser($admin));
        $this->order->forceFill(['stock_frozen_until' => now()->subMinute()])->save();
        $this->assertSame(['finance' => 1], $queues->forUser($this->finance));
        $this->assertNull($this->order->fresh()->stock_released_at);
        $this->order->forceFill(['stock_frozen_until' => null, 'sales_stage' => null])->save();
        $this->assertSame(['finance' => 2], $queues->forUser($this->finance));
        config(['sales_workflow.enabled' => false]);
        $this->assertSame([], $queues->forUser($admin));
    }

    public function test_cancellation_requires_authorized_stage_confirmation_and_reason_and_releases_only_once(): void
    {
        $input = ['version'=>$this->quote['version'], 'note'=>'انصراف خریدار', 'confirm_cancel'=>'1'];
        $this->actingAs($this->seller)->postJson($this->url('cancel'), $input)->assertForbidden();
        $this->actingAs($this->finance)->postJson($this->url('cancel'), $input)->assertForbidden();
        $this->actingAs($this->manager)->get($this->url())->assertOk()->assertSee(route('sales-workflow.act', [$this->order, 'cancel'], false), false);
        $this->postJson($this->url('cancel'), ['note'=>' '] + $input)->assertJsonValidationErrors('note');
        $this->postJson($this->url('cancel'), ['confirm_cancel'=>false] + $input)->assertJsonValidationErrors('confirm_cancel');
        $this->postJson($this->url('cancel'), ['version'=>'stale'] + $input)->assertJsonValidationErrors('version');
        $this->assertSame(1, DB::table('preinvoice_draft_reservations')->whereNull('released_at')->count());
        $this->post($this->url('cancel'), $input)->assertRedirect(route('sales-workflow.index'));
        $order = $this->order->fresh();
        $this->assertSame('cancelled', $order->sales_stage);
        $this->assertSame('لغو به درخواست مشتری', $order->status_label);
        $this->assertSame($this->manager->id, last($order->sales_history)['user_id']);
        $this->assertSame($input['note'], last($order->sales_history)['note']);
        $this->assertNotNull($order->stock_released_at);
        $this->assertNull($order->stock_frozen_until);
        $this->postJson($this->url('cancel'), $input)->assertForbidden();
        $this->assertSame(0, DB::table('preinvoice_draft_reservations')->whereNull('released_at')->count());
        $this->assertSame(1000, (int) WarehouseStock::sole()->quantity);
        foreach (['invoices','customer_ledgers','invoice_payments','cheques'] as $table) $this->assertDatabaseCount($table, 0);
    }

    public function test_finance_can_cancel_the_current_approved_agreement_without_posting_or_losing_history(): void
    {
        $this->actingAs($this->manager)->post($this->url('approve'), $this->quote)->assertSessionHasNoErrors();
        $order = $this->order->fresh('items');
        $this->assertSame('finance', $order->sales_stage);
        $this->actingAs($this->finance)->post($this->url('cancel'), [
            'version'=>SalesWorkflow::version($order), 'confirm_cancel'=>true, 'note'=>'لغو خرید مشتری',
        ])->assertRedirect(route('preinvoice.draft.index'));
        $cancelled = $order->fresh();
        $this->assertSame($order->sales_terms, $cancelled->sales_terms);
        $this->assertSame($this->finance->id, last($cancelled->sales_history)['user_id']);
        $this->assertSame(1000, (int) WarehouseStock::sole()->quantity);
        $this->assertSame(0, DB::table('preinvoice_draft_reservations')->whereNull('released_at')->count());
        foreach (['invoices','customer_ledgers','invoice_payments','cheques'] as $table) $this->assertDatabaseCount($table, 0);
    }

    public function test_manager_sees_only_current_open_exposure_for_this_customer_without_changing_the_account(): void
    {
        $customer = $this->order->customer;
        $receipt = function (string $state, int $amount, ?int $customerId = null) use ($customer) {
            $payment = InvoicePayment::create([
                'method' => 'cheque', 'amount' => $amount, 'customer_id' => $customerId ?? $customer->id,
                'paid_at' => today()->subMonth(), 'created_by' => $this->finance->id,
            ]);
            return $payment->cheque()->create([
                'amount' => $amount, 'status' => 'registered', 'collection_state' => $state,
                'due_date' => today(), 'cheque_number' => 'HIDDEN-'.$payment->id,
            ]);
        };
        $old = $receipt('bounced', 990_000);
        DB::table('cheque_tracking_start')->update(['last_cheque_id' => $old->id, 'last_payment_id' => $old->invoice_payment_id]);
        $shared = $receipt('in_hand', 12_500_000);
        foreach (['06311' => 7_000_000, '06312' => 5_500_000] as $number => $share) {
            $invoice = Invoice::create([
                'uuid' => $number, 'customer_id' => $customer->id, 'customer_name' => 'آزمایشی',
                'total' => $share, 'subtotal' => $share, 'status' => Invoice::STATUS_PENDING_COLLECTION,
                'document_date' => today()->subMonth(),
            ]);
            $shared->payment->allocatedInvoices()->attach($invoice->id, ['amount' => $share]);
        }
        $receipt('deposited', 9_750_000);
        $receipt('bounced', 4_900_000);
        $receipt('bounced', 998_877, Customer::factory()->create()->id);
        $receipt('in_hand', 300_000)->update(['amount' => 100_000]);
        $receipt('cash_settled', 500_000);
        $receipt('cleared', 300_000);
        $snapshot = static fn () => collect(['invoice_payments', 'invoice_payment_allocations', 'cheques', 'customer_ledgers', 'customers', 'preinvoice_orders'])
            ->mapWithKeys(fn ($table) => [$table => DB::table($table)->get()->toJson()])->all();
        $before = $snapshot();
        $this->actingAs($this->seller)->get($this->url())->assertForbidden();
        $this->actingAs($this->finance)->get($this->url())->assertForbidden();
        $view = $this->actingAs($this->manager)->get($this->url())->assertOk()
            ->assertSee('برگشتی باز · ۱ چک')->assertSee('۴٬۹۰۰٬۰۰۰')
            ->assertSee('در انتظار وصول · ۲ چک')->assertSee('۲۲٬۲۵۰٬۰۰۰')->assertDontSee('HIDDEN-');
        $this->assertSame(['count'=>2,'amount'=>22_250_000], $view->viewData('data')['customer']['exposure']['pending']);
        $this->assertSame(['count'=>1,'amount'=>4_900_000], $view->viewData('data')['customer']['exposure']['bounced']);
        $this->assertTrue($view->headers->hasCacheControlDirective('no-store'));
        $this->get(route('sales-workflow.print', $this->order))->assertOk()->assertDontSee('برگشتی باز')->assertDontSee('در انتظار وصول');
        $this->assertSame($before, $snapshot());
        $this->post($this->url('approve'), $this->quote)->assertSessionHasNoErrors();
        $this->actingAs($this->finance)->get($this->url())->assertOk()->assertDontSee('sw-credit-bounced')->assertDontSee('sw-credit-pending');
    }

    public function test_manager_has_no_warning_when_there_are_no_open_cheques(): void
    {
        $this->actingAs($this->manager)->get($this->url())->assertOk()
            ->assertDontSee('چک‌های باز مشتری')->assertDontSee('برگشتی باز')->assertDontSee('در انتظار وصول');
    }

    public function test_manager_exposure_tracks_only_the_remaining_instruments_after_mixed_resolution(): void
    {
        $cashier = User::factory()->create()->assignRole(Role::findOrCreate('Admin', 'web'));
        $customer = $this->order->customer;
        $payment = app(PaymentRegistrationService::class)->registerForInvoice(null, [
            'method' => 'cheque', 'amount' => 100_000_000, 'cheque_number' => '721100',
            'cheque_bank_name' => 'ملی', 'cheque_status' => 'registered',
            'received_at' => today()->subMonth()->toDateString(), 'due_date' => today()->toDateString(),
        ], $customer->id, $cashier->id);
        $original = $payment->cheque;
        $original->update(['collection_state'=>'bounced', 'collection_date'=>today()]);
        $balance = $customer->fresh()->balance;
        $split = $this->actingAs($cashier)->postJson(route('finance.cheques.resolution', $original), [
            'kind' => 'split', 'date' => JalaliDate::date(today()), 'cash_amount' => 30_000_000,
            'cash_reference' => '006852', 'confirmed' => 1, 'version' => ReceivedChequeCollection::version($original->fresh()),
            'replacements' => [
                ['number'=>'721101', 'bank'=>'ملی', 'amount'=>20_000_000, 'due_date'=>JalaliDate::date(today()->addDays(30))],
                ['number'=>'721102', 'bank'=>'ملت', 'amount'=>50_000_000, 'due_date'=>JalaliDate::date(today()->addDays(60))],
            ],
        ])->assertOk()->json('replacement_ids');
        $exposure = fn () => $this->actingAs($this->manager)->get($this->url())->assertOk()->viewData('data')['customer']['exposure'];
        $this->assertSame(['pending'=>['count'=>2, 'amount'=>70_000_000]], $exposure());
        $change = function (int $id, string $state) use ($cashier) {
            $child = Cheque::findOrFail($id);
            $this->actingAs($cashier)->patchJson(route('finance.cheques.collection', $id), [
                'collection_state'=>$state, 'collection_date'=>JalaliDate::date(today()), 'reason'=>'نتیجه بررسی بانک',
                'version'=>ReceivedChequeCollection::version($child),
            ])->assertOk();
        };
        $change($split[0], 'cleared');
        $this->assertSame(['pending'=>['count'=>1, 'amount'=>50_000_000]], $exposure());
        $change($split[1], 'bounced');
        $this->assertSame(['bounced'=>['count'=>1, 'amount'=>50_000_000]], $exposure());
        $this->assertSame($balance, $customer->fresh()->balance);
        $this->assertDatabaseCount('invoice_payments', 1);
        $this->assertDatabaseCount('customer_ledgers', 1);
    }

    public function test_manager_and_finance_are_separate_and_can_return_reapprove_and_settle_the_same_order_once(): void
    {
        $dashboard = app(DashboardWorkspaceService::class);
        $this->assertSame(route('sales-workflow.index'), $dashboard->attention($this->manager)[0]['url']);
        $this->assertEmpty($dashboard->attention($this->finance));
        $this->get($this->url())->assertForbidden();
        $this->actingAs($this->finance)->get($this->url())->assertForbidden();
        $this->get(route('preinvoice.draft.index'))->assertOk()->assertDontSee($this->url(), false);
        $this->actingAs($this->manager)->get(route('sales-workflow.index'))->assertOk()->assertSee('شرایط فروش بررسی شود');
        $this->get($this->url())->assertOk()->assertSee('بررسی مدیر فروش')->assertSee($this->quote['version']);
        $this->get(route('sales-workflow.print', $this->order))->assertOk()->assertSee('پیش‌فاکتور فروش');
        $this->postJson($this->url('finalize'), $this->quote)->assertForbidden();
        $preview = $this->postJson($this->url('preview'), $this->quote)->assertOk()
            ->assertJsonPath('subtotal', 10010)->assertJsonPath('net', 9000)->assertJsonPath('plan.cash', 3000);
        $total = $preview->json('plan.total');
        $this->assertGreaterThan(9000, $total);
        $this->assertSame(998, (int) WarehouseStock::sole()->quantity);
        $this->postJson($this->url('approve'), ['note' => '  '] + $this->quote)->assertUnprocessable();
        $this->post($this->url('approve'), $this->quote)->assertSessionHasNoErrors()->assertRedirect(route('sales-workflow.index'));
        $this->assertSame('finance', $this->order->refresh()->sales_stage);
        $this->assertEmpty($dashboard->attention($this->manager));
        $this->assertSame(route('preinvoice.draft.index'), $dashboard->attention($this->finance)[0]['url']);
        $this->assertSame(990, (int) WarehouseStock::sole()->quantity);
        $this->get($this->url())->assertForbidden();
        $this->actingAs($this->finance)->get(route('preinvoice.draft.index'))->assertOk()->assertSee('تطبیق');
        $this->get($this->url())->assertOk()->assertSee('تطبیق دریافت‌های مالی')->assertSee('توافق با مشتری');
        $this->postJson($this->url('approve'), $this->quote)->assertForbidden();
        $this->assertDatabaseCount('invoices', 0);
        $deadline = $this->order->stock_frozen_until->timestamp;
        $this->travel(3)->hours();
        $this->post($this->url('return'), ['note' => 'نیاز به بررسی چک', 'version' => SalesWorkflow::version($this->order)])
            ->assertSessionHasNoErrors()->assertRedirect(route('preinvoice.draft.index'));
        $this->assertSame('manager', $this->order->refresh()->sales_stage);
        $this->assertSame($deadline, $this->order->stock_frozen_until->timestamp);
        $this->actingAs($this->manager)->get($this->url())->assertOk()->assertSee('نیاز به بررسی چک');
        $this->postJson($this->url('approve'), $this->quote)->assertUnprocessable()->assertJsonValidationErrors('version');
        $this->quote['version'] = SalesWorkflow::version($this->order);
        $this->post($this->url('approve'), $this->quote)->assertSessionHasNoErrors();
        $this->assertSame($deadline, $this->order->refresh()->stock_frozen_until->timestamp);
        $this->assertSame($total, (int) $this->order->total_price);
        $receipt = ['version' => SalesWorkflow::version($this->order), 'note' => 'استعلام تأیید شد', 'inquiry' => '1',
            'cash_received' => '۳٬۰۰۰', 'cheques' => [['bank' => 'ملی', 'number' => '۱۲۳۴', 'registered' => '1']]];
        $this->actingAs($this->finance)->postJson($this->url('finalize'), ['inquiry' => '0'] + $receipt)->assertUnprocessable();
        $this->assertDatabaseCount('invoices', 0);
        $this->post($this->url('finalize'), $receipt)->assertSessionHasNoErrors()->assertRedirect(route('preinvoice.draft.index'));
        $invoice = Invoice::sole();
        $this->assertSame('completed', $this->order->refresh()->sales_stage);
        $this->assertCount(5, $this->order->sales_history);
        $this->assertSame($this->order->id, $invoice->preinvoice_order_id);
        $this->assertSame(Invoice::STATUS_PENDING_COLLECTION, $invoice->status);
        $this->assertSame($total, (int) $invoice->total);
        $this->assertSame($total, (int) InvoicePayment::where('invoice_id', $invoice->id)->sum('amount'));
        $this->assertSame($total - 3000, (int) Cheque::sole()->amount);
        $this->postJson($this->url('finalize'), $receipt)->assertForbidden();
        $this->assertDatabaseCount('invoices', 1);
        $this->assertSame(990, (int) WarehouseStock::sole()->quantity);
    }

    public function test_finance_can_refer_an_incomplete_payment_schedule_without_creating_receipts(): void
    {
        $this->actingAs($this->manager)->post($this->url('approve'), $this->quote)->assertSessionHasNoErrors();
        $terms = $this->order->refresh()->sales_terms;
        $deadline = $this->order->stock_frozen_until->timestamp;
        $terms['plan']['cheques'] = null;
        $this->order->forceFill(['sales_terms' => $terms])->save();
        $this->actingAs($this->finance)->get($this->url())->assertOk()
            ->assertSee('برنامهٔ پرداخت با پیش‌فاکتور مطابقت ندارد')
            ->assertSee('ارجاع به مدیر فروش')->assertDontSee('id="sw-accept"', false)
            ->assertDontSee('name="cash_received"', false);
        $action = ['version' => SalesWorkflow::version($this->order->refresh()), 'note' => 'اصلاح برنامهٔ ناقص'];
        $this->postJson($this->url('finalize'), $action)->assertUnprocessable();
        $this->post($this->url('return'), $action)->assertSessionHasNoErrors();
        $this->assertSame('manager', $this->order->refresh()->sales_stage);
        $this->assertSame($deadline, $this->order->stock_frozen_until->timestamp);
        $this->actingAs($this->manager)->get($this->url())->assertOk()->assertSee('اصلاح برنامهٔ ناقص');
        $this->assertDatabaseCount('invoices', 0);
        $this->assertDatabaseCount('invoice_payments', 0);
        $this->assertDatabaseCount('cheques', 0);
    }

    public function test_finance_only_collects_fields_for_the_approved_payment_method(): void
    {
        $this->quote['payment'] = ['cash' => 9000, 'cheques' => [], 'rate' => 0];
        $this->actingAs($this->manager)->post($this->url('approve'), $this->quote)->assertSessionHasNoErrors();
        $this->actingAs($this->finance)->get($this->url())->assertOk()
            ->assertSee('id="sw-received"', false)->assertDontSee('name="inquiry"', false)
            ->assertDontSee('data-cheque-row', false);
        $this->post($this->url('return'), [
            'version' => SalesWorkflow::version($this->order->refresh()), 'note' => 'مشتری مایل به پرداخت چکی است',
        ])->assertSessionHasNoErrors();
        $this->quote['version'] = SalesWorkflow::version($this->order->refresh());
        $this->quote['payment'] = ['cash' => 0, 'rate' => 3, 'cheques' => [
            ['due_date' => JalaliDate::date(now()->addDays(30)), 'amount' => '', 'weight' => '1'],
        ]];
        $this->actingAs($this->manager)->post($this->url('approve'), $this->quote)->assertSessionHasNoErrors();
        $this->actingAs($this->finance)->get($this->url())->assertOk()
            ->assertDontSee('id="sw-received"', false)->assertDontSee('name="cash_reference"', false)
            ->assertSee('name="inquiry"', false)->assertSee('data-cheque-row', false);
    }

    public function test_auto_cash_quote_survives_finance_return_and_posts_only_the_approved_receipts(): void
    {
        $dates = [JalaliDate::date(now()->addDays(30)), JalaliDate::date(now()->addDays(60))];
        $deadline = $this->order->stock_frozen_until->timestamp;
        $input = $this->quote;
        $input['payment'] = [
            'auto_cash' => '1', 'cash' => '۹۹۹', 'rate' => '۳', // Disregard a stale value from manual entry.
            'cheques' => [
                ['due_date' => $dates[0], 'amount' => '۳٬۰۰۰'],
                ['due_date' => $dates[1], 'amount' => '۴٬۰۰۰'],
            ],
        ];
        $preview = $this->actingAs($this->manager)->postJson($this->url('preview'), $input)
            ->assertOk()->assertJsonPath('auto_cash', true)->assertJsonPath('net', 9000)
            ->assertJsonPath('plan.cash', 2317)->assertJsonPath('plan.increase', 317)->assertJsonPath('plan.total', 9317)
            ->assertJsonPath('summary.cheque_total', 7000)->assertJsonPath('summary.increase_percent', 3.52);
        $plan = $preview->json('plan');
        $this->assertSame([30, 60], array_column($plan['cheques'], 'day'));
        $this->assertSame($dates, array_column($plan['cheques'], 'due_date'));
        $this->assertSame([3000, 4000], array_column($plan['cheques'], 'amount'));
        $this->assertNull($this->order->fresh()->sales_terms);

        $this->post($this->url('approve'), $input)->assertSessionHasNoErrors();
        $this->assertTrue($this->order->refresh()->sales_terms['auto_cash']);
        $this->assertSame($plan, $this->order->sales_terms['plan']);
        $this->actingAs($this->finance)->get($this->url())->assertOk()
            ->assertViewHas('data', fn ($data) => $data['plan'] === $plan && $data['summary'] === $preview->json('summary'));
        $this->travel(12)->hours(); // Cross midnight without changing the sale's base date.
        $this->post($this->url('return'), [
            'note' => 'تطبیق مجدد پیش‌پرداخت', 'version' => SalesWorkflow::version($this->order),
        ])->assertSessionHasNoErrors();
        $this->actingAs($this->manager)->get($this->url())->assertOk()->assertViewHas('data',
            fn ($data) => $data['auto_cash'] && $data['plan'] === $plan && $data['expires_at'] === $deadline);
        $input['version'] = SalesWorkflow::version($this->order->refresh());
        unset($input['payment']['cash']);
        $this->postJson($this->url('preview'), $input)->assertOk()->assertJsonPath('plan', $plan);
        $this->post($this->url('approve'), $input)->assertSessionHasNoErrors();
        $receipt = [
            'version' => SalesWorkflow::version($this->order->refresh()), 'note' => 'مبالغ تطبیق داده شد',
            'cash_received' => '۲٬۳۱۷', 'inquiry' => '1', 'cheques' => [
                ['number' => '۱۲۳۴', 'bank' => 'ملی', 'registered' => '1'],
                ['number' => '۵۶۷۸', 'bank' => 'ملت', 'registered' => '1'],
            ],
        ];
        $this->actingAs($this->finance)->postJson($this->url('finalize'), ['cash_received' => '2318'] + $receipt)
            ->assertUnprocessable()->assertJsonValidationErrors('cash_received');
        $this->assertDatabaseCount('invoices', 0);
        $this->post($this->url('finalize'), $receipt)->assertSessionHasNoErrors();
        $invoice = Invoice::sole();
        $this->assertSame(9317, (int) $invoice->total);
        $this->assertSame(317, (int) $invoice->sales_increase);
        $this->assertSame(2317, (int) $invoice->payments()->where('method', 'cash')->sole()->amount);
        $this->assertSame(9317, (int) $invoice->payments()->sum('amount'));
        $cheques = Cheque::orderBy('cheque_number')->get();
        $this->assertSame([3000, 4000], $cheques->pluck('amount')->all());
        $this->assertSame($dates, $cheques->map(fn (Cheque $cheque) => JalaliDate::date($cheque->due_date))->all());
    }

    public function test_auto_cash_cannot_approve_an_unknown_cheque_or_an_overfunded_order(): void
    {
        $this->actingAs($this->manager);
        $input = $this->quote;
        $input['payment']['auto_cash'] = '1';
        foreach (['preview', 'approve'] as $action) {
            $input['payment']['cheques'][0]['amount'] = '';
            $this->postJson($this->url($action), $input)->assertUnprocessable()->assertJsonValidationErrors('cheques.0.amount');
            $input['payment']['cheques'][0]['amount'] = '۱۰٬۰۰۰';
            $this->postJson($this->url($action), $input)->assertUnprocessable()->assertJsonValidationErrors('cheques');
        }
        $this->assertSame('manager', $this->order->refresh()->sales_stage);
        $this->assertNull($this->order->sales_terms);
        $this->assertSame(998, (int) WarehouseStock::sole()->quantity);
        $this->assertDatabaseCount('invoice_payments', 0);
    }

    public function test_return_to_creator_does_not_issue_an_invoice_or_release_stock(): void
    {
        $this->actingAs($this->manager)->post($this->url('return'), $this->quote)->assertSessionHasNoErrors();
        $this->assertSame('returned', $this->order->refresh()->sales_stage);
        $this->get($this->url())->assertForbidden();
        $this->assertDatabaseCount('invoices', 0);
        $this->assertSame(998, (int) WarehouseStock::sole()->quantity);
    }

    public function test_manager_profit_uses_proposed_quantities_and_keeps_delivery_and_fee_separate(): void
    {
        $review = app(ManagerReview::class);
        $this->order->shipping_price = 1000;
        $terms = $review->quote($this->order, $this->quote);
        $this->assertSame(0, $terms['shipping']);
        $this->assertTrue($terms['shipping_at_dispatch']);
        $this->assertFalse($terms['spread_fee']);
        $this->assertSame(9000, $terms['net']);
        $this->assertSame(365, $terms['plan']['increase']);
        $this->assertSame(['cost' => null, 'gross' => null, 'with_fee' => null, 'missing' => 1],
            $review->profit($this->order, $terms));

        $item = $this->order->items->sole();
        $item->variant->buy_price = 930;
        $this->assertSame(['cost' => 9300, 'gross' => -300, 'with_fee' => 65, 'missing' => 0],
            $review->profit($this->order, $terms));
        $this->assertSame(2, $item->quantity);
        $item->variant->buy_price = 0;
        $this->assertNull($review->profit($this->order, $terms)['gross']);
        $this->assertArrayNotHasKey('profit', $terms);
    }

    public function test_only_manager_can_estimate_profit_and_print_mode_never_changes_payments_or_line_prices(): void
    {
        $this->order->items->sole()->variant()->update(['buy_price' => 930]);
        $input = ['shipping' => '۰', 'spread_fee' => '1'] + $this->quote;
        $this->actingAs($this->manager);
        $preview = $this->postJson($this->url('preview'), $input)->assertOk()
            ->assertJsonPath('shipping', 0)->assertJsonPath('spread_fee', true)
            ->assertJsonPath('plan.total', 9365)->assertJsonPath('profit.gross', -300)
            ->assertJsonPath('profit.with_fee', 65);
        $this->postJson($this->url('preview'), ['spread_fee' => '0'] + $input)
            ->assertOk()->assertJsonPath('spread_fee', false)
            ->assertJsonPath('plan', $preview->json('plan'));
        $this->assertSame(0, (int) $this->order->fresh()->shipping_price);
        $this->post($this->url('approve'), $input)->assertSessionHasNoErrors();
        $this->order->refresh();
        $this->assertSame(0, (int) $this->order->shipping_price);
        $this->assertTrue($this->order->sales_terms['spread_fee']);
        $this->assertTrue($this->order->discount_breakdown['spread_fee']);
        $this->assertArrayNotHasKey('profit', $this->order->sales_terms);
        $this->assertArrayNotHasKey('cost', $this->order->discount_breakdown);
        $this->assertSame(1001, $this->order->items->sole()->price);

        $this->actingAs($this->finance)->postJson($this->url('preview'), $input)->assertForbidden();
        $this->get($this->url())->assertOk()->assertViewHas('data', fn ($data) => ! isset($data['profit']));
        $this->post($this->url('finalize'), [
            'version' => SalesWorkflow::version($this->order), 'note' => 'دریافت تأیید شد',
            'inquiry' => '1', 'cash_received' => '3000',
            'cheques' => [['bank' => 'ملی', 'number' => '1234', 'registered' => '1']],
        ])->assertSessionHasNoErrors();
        $invoice = Invoice::sole();
        $this->assertSame(0, (int) $invoice->shipping_price);
        $this->assertSame(365, (int) $invoice->sales_increase);
        $this->assertSame(9365, (int) $invoice->total);
        $this->assertSame(9365, (int) InvoicePayment::sum('amount'));
        $this->assertSame(1001, (int) $invoice->items->sole()->price);
    }

    public function test_proposed_customer_print_uses_current_form_without_approving_or_mutating_the_order(): void
    {
        $this->actingAs($this->manager);
        $url = $this->url('preview').'?print_preview=1';
        $input = $this->quote;
        unset($input['note']);
        foreach (['0', '1'] as $mode) {
            $print = $this->post($url, ['spread_fee' => $mode] + $input)
                ->assertOk()->assertSee('پیش‌نویس شرایط فروش')->assertSee('۹٬۳۶۵')
                ->assertDontSee('شرایط فروش بررسی شود')->assertDontSee('سود ناخالص');
            $data = $print->viewData('printData');
            $this->assertSame(10, $data['items']->sum('quantity'));
            $this->assertSame($mode === '1' ? 10375 : 10010, $data['items']->sum('lineTotal'));
            $this->assertSame($mode === '1', $data['workflow']['spreadFee']);
            $this->assertSame(9365, $data['totals']['total']);
        }
        $this->assertSame($this->quote['version'], SalesWorkflow::version($this->order->fresh()));
        $this->assertSame(998, (int) WarehouseStock::sole()->quantity);
        $this->assertDatabaseCount('invoices', 0);
        $this->actingAs($this->finance)->post($url, $input)->assertForbidden();
    }

    public function test_manager_filters_distinguish_urgent_and_returned_orders(): void
    {
        $url = route('sales-workflow.index');
        $this->actingAs($this->manager)->get($url.'?filter=returned')->assertOk()
            ->assertViewHas('orders', fn ($orders) => $orders->total() === 0);
        $this->get($url.'?filter=urgent')->assertOk()->assertViewHas('orders', fn ($orders) => $orders->total() === 0);
        $this->post($this->url('approve'), $this->quote)->assertSessionHasNoErrors();
        $this->actingAs($this->finance)->post($this->url('return'), [
            'version' => SalesWorkflow::version($this->order->refresh()), 'note' => 'اصلاح سررسید',
        ])->assertSessionHasNoErrors();
        $this->travel(23)->hours();
        $this->actingAs($this->manager);
        foreach (['urgent', 'returned'] as $filter) {
            $this->get($url.'?filter='.$filter)->assertOk()->assertSee('اصلاح سررسید')
                ->assertViewHas('orders', fn ($orders) => $orders->total() === 1);
        }
    }

    public function test_manager_archive_is_read_only_searchable_with_persian_digits_and_scoped_to_the_workflow(): void
    {
        $archive = route('sales-workflow.index', ['filter' => 'archive']);
        $this->actingAs($this->seller)->get($archive)->assertForbidden();
        $this->actingAs($this->finance)->get($archive)->assertForbidden();
        $this->actingAs($this->manager)->get($archive)->assertOk()
            ->assertViewHas('orders', fn ($list) => $list->total() === 0);
        $this->get($this->url())->assertOk()->assertSee('تخفیف کل فاکتور')
            ->assertSee('data-discount="percent"', false)->assertDontSee('name="shipping"', false);
        $this->post($this->url('approve'), $this->quote)->assertSessionHasNoErrors();
        $legacy = $this->order->refresh()->replicate();
        $legacy->forceFill(['uuid'=>'96135', 'submission_token'=>null, 'sales_stage'=>null])->save();
        $this->get($archive)->assertOk()->assertSee('توافق با مشتری')->assertDontSee('class="sw-link sq-open"', false)
            ->assertViewHas('orders', fn ($list) => $list->total() === 1 && $list->first()->is($this->order));
        $this->get($archive.'&q='.urlencode(\App\Support\SalesActivityFormat::fa($this->order->uuid)))
            ->assertOk()->assertSee('توافق با مشتری');
        $this->get($this->url())->assertForbidden();
        $this->actingAs($this->finance)->post($this->url('return'), [
            'version'=>SalesWorkflow::version($this->order->fresh()), 'note'=>'بررسی مجدد شرایط',
        ])->assertSessionHasNoErrors();
        $this->actingAs($this->manager)->get($archive)->assertOk()
            ->assertViewHas('orders', fn ($list) => $list->total() === 0);
    }

    public function test_invalid_fee_mode_or_delivery_cost_cannot_be_approved(): void
    {
        $this->actingAs($this->manager);
        foreach (['preview', 'approve'] as $action) {
            foreach (['۱٬۰۰۰', -10, [], 'invalid'] as $shipping) {
                $this->postJson($this->url($action), ['shipping' => $shipping] + $this->quote)
                    ->assertUnprocessable()->assertJsonValidationErrors('shipping');
            }
        }
        foreach (['shipping' => '-۱۰۰', 'spread_fee' => '2'] as $field => $value) {
            $this->postJson($this->url('approve'), [$field => $value] + $this->quote)
                ->assertUnprocessable()->assertJsonValidationErrors($field);
        }
        $this->assertSame('manager', $this->order->fresh()->sales_stage);
        $this->assertSame(998, (int) WarehouseStock::sole()->quantity);
    }

    public function test_the_local_queue_releases_expired_new_reservations_without_touching_older_orders(): void
    {
        $legacy = $this->order->replicate();
        $legacy->uuid = '90165';
        $legacy->submission_token = null;
        $legacy->sales_stage = null;
        $legacy->save();
        $this->travel(25)->hours();
        $this->actingAs($this->manager)->get(route('sales-workflow.index'))->assertOk();
        $this->assertSame(PreinvoiceOrder::STATUS_RESERVATION_EXPIRED, $this->order->fresh()->status);
        $this->assertSame(PreinvoiceOrder::STATUS_PENDING_FINANCE, $legacy->fresh()->status);
        $this->assertSame(1000, (int) WarehouseStock::sole()->quantity);
    }

    public function test_a_seller_edit_revokes_a_previously_discounted_agreement_and_preserves_the_original_expiry(): void
    {
        $deadline = $this->order->stock_frozen_until->timestamp;
        $this->actingAs($this->manager)->post($this->url('approve'), $this->quote)->assertSessionHasNoErrors();
        foreach ([$this->finance, $this->manager] as $actor) {
            $this->actingAs($actor)->post($this->url('return'), [
                'note' => 'اصلاح تعداد', 'version' => SalesWorkflow::version($this->order->refresh()),
            ])->assertSessionHasNoErrors();
        }
        $this->travel(4)->hours();
        $item = $this->order->items->sole();
        $this->actingAs($this->seller)->put(route('preinvoice.draft.update', $this->order->uuid), largePayloadPost([[
            'id' => $item->product_id, 'variety_id' => $item->variant_id, 'price' => $item->price, 'quantity' => 6,
        ]], [
            'sales_note' => 'تعداد اصلاح شد', 'customer_id' => $this->order->customer_id,
            'sales_referral_version' => SalesWorkflow::version($this->order->refresh()),
            'customer_mobile' => $this->order->customer_mobile,
        ]))->assertSessionHasNoErrors();
        $this->assertSame('manager', $this->order->refresh()->sales_stage);
        $this->assertNull($this->order->sales_terms);
        $this->assertSame(6006, (int) $this->order->total_price);
        $this->assertSame(0, (int) $this->order->discount_amount);
        $this->assertSame(994, (int) WarehouseStock::sole()->quantity);
        $this->assertSame($deadline, $this->order->stock_frozen_until->timestamp);
        $this->assertCount(5, $this->order->sales_history);
    }

    public function test_expired_review_cannot_finalize_or_hold_stock(): void
    {
        $this->travel(24)->hours();
        $this->actingAs($this->manager)->postJson($this->url('approve'), $this->quote)->assertUnprocessable();
        $this->assertSame(1000, (int) WarehouseStock::sole()->quantity);
        $this->assertDatabaseCount('invoices', 0);
    }
}
