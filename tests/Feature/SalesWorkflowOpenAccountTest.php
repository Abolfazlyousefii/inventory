<?php

namespace Tests\Feature;

use App\Models\{Cheque, Customer, CustomerLedger, Invoice, InvoicePayment, PreinvoiceDraftReservation, PreinvoiceOrder, Product, ProductVariant, ShippingMethod, User, WarehouseStock};
use App\Support\{JalaliDate, OpenAccountAccess, SalesWorkflow};
use App\Services\SalesWorkflow\SalesCredit;
use Illuminate\Support\Facades\DB;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Spatie\Permission\Models\{Permission, Role};
use Tests\TestCase;

require_once __DIR__.'/../Support/LargePayloadFixtures.php';

final class SalesWorkflowOpenAccountTest extends TestCase
{
    use RefreshDatabase, VerifiesWarehouseCollection, VerifiesWarehouseDispatch;

    private User $owner;
    private User $manager;
    private User $finance;
    private Customer $customer;
    private PreinvoiceOrder $order;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame(':memory:', config('database.connections.sqlite.database'));
        Http::fake();
        $this->owner = $this->staff('open-account-owner', 'finance.accounts');
        config([
            'sales_workflow.enabled' => true,
            'sales_workflow.open_account_manager_ids' => [$this->owner->id],
            'tracking_sms.enabled' => false,
        ]);
        $seller = $this->staff('Sales', 'sales.preinvoices');
        $this->manager = $this->staff('reviewer', 'sales.manager_review');
        $this->finance = $this->staff('finance', 'sales.preinvoice_finance_review', 'finance.accounts');
        $this->customer = Customer::factory()->create(['opening_balance' => 1_000_000, 'is_active' => true]);
        $this->customer->assignment()->create(['seller_id' => $seller->id]);
        $rows = largePayloadProducts(1);
        $rows[0]['price'] = 10_000_000;
        Product::whereKey($rows[0]['id'])->update(['price' => 10_000_000]);
        ProductVariant::whereKey($rows[0]['variant_id'])->update(['sell_price' => 10_000_000]);
        $this->actingAs($seller)->post(route('preinvoice.draft.save'), largePayloadPost($rows, [
            'customer_id' => $this->customer->id, 'customer_mobile' => $this->customer->mobile,
            'sales_note' => 'بررسی شرایط پرداخت',
        ]))->assertSessionHasNoErrors();
        $this->order = PreinvoiceOrder::with('items')->sole();
    }

    private function staff(string $roleName, string ...$pages): User
    {
        $role = Role::findOrCreate($roleName, 'web');
        foreach ($pages as $page) {
            $key = 'page.'.$page;
            $permission = Permission::where('key', $key)->first() ?? Permission::findOrCreate($key, 'web');
            $permission->forceFill(['key' => $key])->save();
            $role->givePermissionTo($permission);
        }
        $user = User::factory()->create(['is_active' => true, 'can_access_erp' => true, 'is_seller' => $roleName === 'Sales']);
        $user->assignRole($role);

        return $user;
    }

    private function decision(string $action, array $data = []): \Illuminate\Testing\TestResponse
    {
        $this->order->refresh();
        if ($action === 'approve' || $action === 'preview') {
            $data += ['discount' => 2_000_000, 'quantities' => [$this->order->items->sole()->id => 2]];
        }
        $actor = $this->order->sales_stage === 'manager' ? $this->manager : $this->finance;

        return $this->actingAs($actor)->postJson(route('sales-workflow.act', [$this->order, $action]), $data + [
            'version' => SalesWorkflow::version($this->order), 'note' => 'توافق با مشتری بررسی شد',
        ]);
    }

    private function approveOpen(array $payment = []): void
    {
        OpenAccountAccess::setAllowed($this->customer, $this->owner, true);
        $this->decision('approve', ['payment' => ['open_account' => '1'] + $payment])->assertRedirect();
        $this->assertSame('finance', $this->order->refresh()->sales_stage);
        $this->assertTrue($this->order->sales_terms['plan']['open_account']);
        $this->assertDatabaseCount('invoices', 0);
        $this->assertDatabaseCount('customer_ledgers', 0);
    }

    public function test_open_account_keeps_its_own_rules_and_cannot_be_posted_as_a_deferred_ordinary_sale(): void
    {
        $this->approveOpen();
        $this->actingAs($this->finance)->get(route('sales-workflow.show', $this->order))
            ->assertOk()->assertDontSee('name="defer_receipts"', false);
        $this->decision('finalize', ['defer_receipts' => 1, 'allow_early_dispatch' => 1])
            ->assertUnprocessable()->assertJsonValidationErrors('defer_receipts');
        $this->assertDatabaseCount('invoices', 0);
        $this->decision('finalize', [])->assertRedirect();
        $this->assertArrayNotHasKey('deferred_receipts', $this->order->refresh()->sales_terms);
    }

    private function creditTerms(array $attributes = [], array $payment = []): array
    {
        OpenAccountAccess::setAllowed($this->customer, $this->owner, true);
        DB::table('sales_credit_policies')->insert($attributes + [
            'customer_id' => $this->customer->id, 'limit_rial' => 19_000_000, 'rate' => 2.5,
            'months' => 2, 'changed_by' => $this->owner->id,
        ]);
        $policy = app(SalesCredit::class)->policy($this->customer->id);

        return ['credit_version' => $policy['fingerprint'], 'payment' => ['open_account' => 1] + $payment];
    }

    private function assertFinanceWarning(?string $amount): void
    {
        $this->actingAs($this->finance);
        foreach ([route('preinvoice.draft.index'), route('sales-workflow.show', $this->order)] as $url) {
            $page = $this->get($url)->assertOk()->assertDontSee('/finance/sales-credit/pending');
            // The review page can keep a hidden warning to reflect changes to allocated receipts.
            $dom = new \DOMDocument();
            @$dom->loadHTML('<?xml encoding="UTF-8">'.$page->getContent());
            $warnings = (new \DOMXPath($dom))->query('//text()[contains(., "عبور از سقف اعتبار") and not(ancestor::*[@hidden])]');
            $this->assertCount($amount === null ? 0 : 1, $warnings, $url);
            if ($amount !== null) {
                $this->assertStringContainsString($amount, str_replace(',', '٬', $warnings->item(0)->parentNode->parentNode->textContent), $url);
            }
        }
    }

    public function test_diamond_note_is_private_to_the_manager_review_and_not_copied_to_the_agreement(): void
    {
        $note = 'توافق ویژه فقط برای مدیر فروش';
        $input = $this->creditTerms(['limit_rial' => 80_000_000, 'manager_note' => $note]);
        $this->actingAs($this->manager)->get(route('sales-workflow.show', $this->order))
            ->assertOk()->assertSeeText('دایموند')->assertSeeText($note);
        $this->get(route('sales-credit.index'))->assertForbidden();
        $this->getJson(route('sales-credit.search', ['q'=>'آفتاب']))->assertForbidden();
        $this->decision('approve', $input)->assertRedirect();
        $this->assertSame('finance', $this->order->refresh()->sales_stage);
        $this->assertStringNotContainsString($note, json_encode([$this->order->sales_terms, $this->order->sales_history], JSON_UNESCAPED_UNICODE));
        $this->actingAs($this->finance)->get(route('sales-workflow.show', $this->order))
            ->assertOk()->assertDontSeeText($note);
        $this->get(route('sales-workflow.print', $this->order))->assertOk()->assertDontSeeText($note);
    }

    public function test_over_limit_order_goes_directly_to_finance_with_a_warning_and_no_payment_or_limit_change(): void
    {
        $input = $this->creditTerms();
        $this->actingAs($this->manager)->get(route('sales-workflow.show', $this->order))
            ->assertOk()->assertSee('credit_version')->assertSee('اعتبار باقی‌مانده');
        $this->decision('preview', $input)->assertOk()->assertJsonPath('plan.open_fee', 900000)
            ->assertJsonPath('plan.open_amount', 18900000)->assertJsonPath('credit.excess', 900000);
        $until = $this->order->stock_frozen_until;
        $this->decision('approve', $input)->assertRedirect(route('sales-workflow.index'));
        $this->assertSame('finance', $this->order->refresh()->sales_stage);
        $this->assertSame(1, app(\App\Services\SalesQueueCounts::class)->forUser($this->finance)['finance']);
        $this->assertArrayNotHasKey('credit', app(\App\Services\SalesQueueCounts::class)->forUser($this->owner));
        $this->assertDatabaseCount('invoices', 0);
        $this->assertDatabaseCount('customer_ledgers', 0);
        $this->assertSame(1_000_000, $this->customer->fresh()->balance);
        $this->assertTrue($this->order->stock_frozen_until->equalTo($until));
        $this->assertArrayNotHasKey('credit_approval', $this->order->sales_terms);
        $this->assertSame(900_000, $this->order->sales_terms['credit']['excess']);
        $this->assertSame(['ارسال به مدیر فروش', 'تأیید مدیر فروش و ارسال به مالی'], array_column($this->order->sales_history, 'action'));
        $this->assertFinanceWarning('۹۰۰٬۰۰۰');
        $this->actingAs($this->finance)->get(route('sales-workflow.show', $this->order))->assertOk()
            ->assertDontSee('تأیید مدیریت برای همین سفارش ثبت شد')->assertSee('صدور فاکتور و ارسال به انبار');
        $this->get(route('sales-workflow.print', $this->order))->assertOk()->assertDontSeeText('عبور از سقف اعتبار');
        $this->decision('finalize')->assertRedirect();
        $this->assertSame(18_900_000, (int) Invoice::sole()->total);
        $this->assertSame(19_900_000, $this->customer->fresh()->balance);
        $this->assertDatabaseCount('invoice_payments', 0);
        $this->assertDatabaseCount('cheques', 0);
        $this->assertDatabaseHas('sales_credit_policies', ['customer_id'=>$this->customer->id, 'limit_rial'=>19_000_000]);
    }

    public function test_two_orders_for_one_customer_are_evaluated_individually_until_finance_posts_one(): void
    {
        $input = $this->creditTerms();
        $this->decision('approve', $input)->assertRedirect();
        $large = $this->order->refresh();
        $item = $large->items->sole();
        $rows = [[
            'id'=>$item->product_id, 'variety_id'=>$item->variant_id, 'price'=>$item->price,
            'quantity'=>1, 'line_discount_amount'=>0,
        ]];
        $this->actingAs($large->creator)->post(route('preinvoice.draft.save'), largePayloadPost($rows, [
            'customer_id'=>$this->customer->id, 'customer_mobile'=>$this->customer->mobile,
            'sales_note'=>'سفارش دوم زیر سقف اعتبار',
        ]))->assertSessionHasNoErrors();
        $this->order = PreinvoiceOrder::where('sales_stage', 'manager')->with('items')->sole();
        $this->decision('approve', $input + ['quantities'=>[$this->order->items->sole()->id=>1]])->assertRedirect();
        $this->assertSame('finance', $this->order->refresh()->sales_stage);
        $queue = $this->actingAs($this->finance)->get(route('preinvoice.draft.index'))->assertOk()
            ->assertSee(route('sales-workflow.show', $large))->assertSee(route('sales-workflow.show', $this->order));
        $this->assertSame([$large->id=>900_000], $queue->viewData('creditExcesses'));
        $this->assertSame(1_000_000, $this->customer->fresh()->balance);
        $this->decision('finalize')->assertRedirect();
        $this->assertSame(9_400_000, $this->customer->fresh()->balance);
        $this->order = $large;
        $this->assertFinanceWarning('۹٬۳۰۰٬۰۰۰');
    }

    public function test_only_pending_credit_reviews_move_to_finance_keeping_the_agreement_audit_and_reservation(): void
    {
        $this->decision('approve', $this->creditTerms())->assertRedirect();
        $history = $this->order->refresh()->sales_history;
        $history[1]['action'] = 'درخواست تأیید مازاد اعتبار';
        $this->order->forceFill(['sales_stage'=>'credit', 'sales_history'=>$history])->save();
        foreach ([
            ['credit', PreinvoiceOrder::STATUS_RESERVATION_EXPIRED],
            ['manager', PreinvoiceOrder::STATUS_PENDING_FINANCE],
        ] as [$stage, $status]) {
            $this->order->replicate(['uuid', 'submission_token', 'draft_token', 'external_order_id'])
                ->forceFill(['uuid'=>(string)Str::uuid(), 'status'=>$status, 'sales_stage'=>$stage])->save();
        }
        $snapshot = static fn (string $table) => DB::table($table)->orderBy('id')->get()->keyBy('id')
            ->map(static fn ($row) => (array) $row)->all();
        $orders = $snapshot('preinvoice_orders');
        $orders[$this->order->id]['sales_stage'] = 'finance';
        $holds = $snapshot('preinvoice_draft_reservations');
        $migration = require database_path('migrations/2026_12_27_190000_move_pending_credit_reviews_to_finance.php');
        $migration->up();
        $migration->up();
        $this->assertSame($orders, $snapshot('preinvoice_orders'));
        $this->assertSame($holds, $snapshot('preinvoice_draft_reservations'));
        $this->assertDatabaseCount('invoices', 0);
        $this->assertDatabaseCount('customer_ledgers', 0);
        $this->assertFinanceWarning('۹۰۰٬۰۰۰');
    }

    public function test_retired_credit_queue_never_records_a_decision_or_grants_finance_access(): void
    {
        $this->decision('approve', $this->creditTerms())->assertRedirect();
        $history = $this->order->refresh()->sales_history;
        $url = '/finance/sales-credit/pending';
        $this->actingAs($this->owner)->get($url)->assertForbidden();
        $this->postJson($url.'/'.$this->order->id, ['decision'=>'approve', 'note'=>'تصمیم قدیمی'])->assertNotFound();
        $this->actingAs($this->finance)->get($url)->assertRedirect(route('preinvoice.draft.index'));
        $this->get(route('sales-credit.index'))->assertForbidden();
        $this->assertSame('finance', $this->order->refresh()->sales_stage);
        $this->assertSame($history, $this->order->sales_history);
        $this->assertArrayNotHasKey('credit_approval', $this->order->sales_terms);
        $this->assertDatabaseCount('invoices', 0);
    }

    public function test_credit_exact_limit_compound_and_mixed_receipts_only_price_the_open_principal(): void
    {
        $due = JalaliDate::date(now()->addDays(30));
        $input = $this->creditTerms(['limit_rial'=>11_506_250, 'fee_mode'=>'compound'], [
            'cash'=>3_000_000, 'cheques'=>[['amount'=>5_000_000,'due_date'=>$due]], 'rate'=>0,
        ]);
        $this->decision('preview', $input)->assertOk()->assertJsonPath('plan.open_principal', 10000000)
            ->assertJsonPath('plan.open_fee', 506250)->assertJsonPath('credit.excess', 0);
        $this->decision('approve', $input)->assertRedirect();
        $this->assertSame('finance', $this->order->refresh()->sales_stage);
        $this->assertFinanceWarning(null);
        $this->decision('finalize', ['cash_received'=>3_000_000,'inquiry'=>true,
            'cheques'=>[['number'=>'352001','bank'=>'ملی','registered'=>true]]])->assertRedirect();
        $this->assertSame(10_506_250, Invoice::sole()->remaining_amount);
        $this->assertSame(11_506_250, $this->customer->fresh()->balance);
        $this->assertDatabaseCount('invoice_payments', 2);
    }

    public function test_live_warning_follows_balance_changes_and_referral_keeps_the_original_reservation(): void
    {
        $input = $this->creditTerms(['limit_rial'=>20_000_000]);
        $this->decision('approve', ['credit_version'=>'old'] + $input)->assertJsonValidationErrors('credit');
        $this->decision('approve', $input)->assertRedirect();
        $until = $this->order->stock_frozen_until;
        $this->assertFinanceWarning(null);
        $this->customer->increment('opening_balance', 300_000);
        $this->assertFinanceWarning('۲۰۰٬۰۰۰');
        $this->decision('return')->assertRedirect();
        $this->assertSame('manager', $this->order->refresh()->sales_stage);
        $this->assertTrue($this->order->stock_frozen_until->equalTo($until));
        $this->decision('approve', $input)->assertRedirect();
        $this->assertSame('finance', $this->order->refresh()->sales_stage);
        $this->assertSame(200_000, $this->order->sales_terms['credit']['excess']);
        $this->customer->decrement('opening_balance', 300_000);
        $this->assertFinanceWarning(null);
        $this->decision('finalize')->assertRedirect();
        $this->assertSame(19_900_000, $this->customer->fresh()->balance);
    }

    public function test_shared_debt_and_pending_cheques_affect_the_warning_without_blocking_issuance(): void
    {
        $group = DB::table('sales_credit_groups')->insertGetId([
            'name'=>'گروه نمونه','limit_rial'=>21_000_000,'changed_by'=>$this->owner->id,'include_pending_cheques'=>true,
        ]);
        $other = Customer::factory()->create(['opening_balance'=>2_000_000]);
        $input = $this->creditTerms(['group_id'=>$group,'limit_rial'=>null,'rate'=>0,'months'=>0], [
            'cheques'=>[['amount'=>5_000_000, 'due_date'=>JalaliDate::date(now()->addDays(30))]], 'rate'=>0,
        ]);
        DB::table('sales_credit_policies')->insert(['customer_id'=>$other->id,'group_id'=>$group,'changed_by'=>$this->owner->id]);
        $this->decision('preview', $input)->assertOk()->assertJsonPath('credit.projected', 21000000)->assertJsonPath('credit.excess', 0);
        $this->decision('approve', $input)->assertRedirect();
        $other->increment('opening_balance', 345_678);
        $this->assertFinanceWarning('۳۴۵٬۶۷۸');
        $this->decision('finalize', ['inquiry'=>true, 'cheques'=>[['number'=>'352002','bank'=>'ملی','registered'=>true]]])
            ->assertRedirect();
        $this->assertDatabaseCount('invoice_payments', 1);
        $this->assertSame(13_000_000, Invoice::sole()->remaining_amount);
        $this->assertSame(14_000_000, $this->customer->fresh()->balance);
    }

    public function test_credit_inactive_and_revised_settings_stop_an_older_finance_agreement(): void
    {
        $input = $this->creditTerms(['limit_rial'=>20_000_000]);
        $this->decision('approve', $input)->assertRedirect();
        DB::table('sales_credit_policies')->update(['revision'=>2,'rate'=>3]);
        $this->decision('finalize')->assertJsonValidationErrors('credit');
        $this->actingAs($this->finance)->get(route('sales-workflow.show', $this->order))
            ->assertSee('شرایط اعتبار تغییر کرده است')->assertDontSee('صدور فاکتور و ارسال به انبار');
        $this->decision('return')->assertRedirect();
        $this->decision('approve', $input)->assertJsonValidationErrors('credit');
        $this->assertDatabaseCount('customer_ledgers', 0);
    }

    public function test_credit_pending_cheques_include_active_instruments_and_ordinary_cheque_sale_only_when_selected(): void
    {
        $input = $this->creditTerms(['include_pending_cheques'=>true, 'limit_rial'=>20_000_000]);
        $input['payment'] = ['cash'=>0, 'rate'=>0, 'cheques'=>[
            ['amount'=>18_000_000, 'due_date'=>JalaliDate::date(now()->addDays(30))],
        ]];
        foreach (['in_hand','deposited','cleared','replaced','cash_settled','bounced'] as $state) {
            $payment = InvoicePayment::create(['method'=>'cheque','amount'=>500_000,'customer_id'=>$this->customer->id,
                'paid_at'=>today(),'created_by'=>$this->finance->id]);
            $payment->cheque()->create(['amount'=>500_000,'status'=>'registered','cheque_number'=>'CASE-'.$payment->id,
                'due_date'=>today(),'collection_state'=>$state]);
        }
        $this->decision('preview', $input)->assertOk()->assertJsonPath('credit.pending', 1_500_000)
            ->assertJsonPath('credit.exposure', 2_500_000)->assertJsonPath('credit.projected', 20_500_000)
            ->assertJsonPath('credit.excess', 500_000)->assertJsonPath('plan.increase', 0);
        $this->decision('approve', $input)->assertRedirect();
        $this->assertSame('finance', $this->order->refresh()->sales_stage);
        $this->assertFinanceWarning('۵۰۰٬۰۰۰');
        $this->decision('return')->assertRedirect();
        DB::table('sales_credit_policies')->update(['revision'=>2,'include_pending_cheques'=>false]);
        $this->decision('preview', $input)->assertOk()->assertJsonPath('credit', null);
    }

    public function test_over_limit_finance_review_expires_with_original_stock_reservation(): void
    {
        $input = $this->creditTerms();
        $this->decision('approve', $input)->assertRedirect();
        $this->assertSame('finance', $this->order->refresh()->sales_stage);
        $this->travelTo($this->order->stock_frozen_until->copy()->addSecond());
        $this->decision('finalize')->assertJsonValidationErrors('reservation');
        $this->assertSame(PreinvoiceOrder::STATUS_RESERVATION_EXPIRED, $this->order->refresh()->status);
        $this->assertNotNull($this->order->stock_released_at);
        $this->assertDatabaseCount('invoices', 0);
        $this->assertDatabaseCount('customer_ledgers', 0);
    }

    public function test_unapproved_customer_cannot_receive_open_credit_and_normal_sales_still_require_the_full_receipt(): void
    {
        $this->actingAs($this->manager)->get(route('sales-workflow.show', $this->order))
            ->assertOk()->assertDontSee('data-mode="open"', false);
        $request = ['payment' => ['open_account' => 1]];
        $this->decision('preview', $request)->assertUnprocessable();
        $this->decision('approve', $request)->assertUnprocessable();
        $this->assertSame('manager', $this->order->refresh()->sales_stage);
        $this->decision('approve', ['payment' => [
            'cash' => 8_000_000, 'rate' => 0,
            'cheques' => [['due_date' => JalaliDate::date(now()->addDays(30)), 'amount' => 10_000_000]],
        ]])->assertRedirect();
        $this->decision('finalize', ['cash_received' => 8_000_000, 'open_account' => 1])->assertUnprocessable();
        $this->assertDatabaseCount('invoices', 0);
        $this->assertDatabaseCount('customer_ledgers', 0);
        $this->decision('finalize', [
            'cash_received' => 8_000_000, 'inquiry' => true,
            'cheques' => [['number' => '00378', 'bank' => 'ملی', 'registered' => true]],
        ])->assertRedirect();
        $this->assertSame(10_000_000, Cheque::sole()->amount);
        $this->assertSame(0, Invoice::sole()->remaining_amount);
        $this->assertSame(1_000_000, $this->customer->fresh()->balance);
    }

    public function test_revocation_between_manager_and_finance_allows_referral_but_not_issuance(): void
    {
        $deadline = $this->order->stock_frozen_until->timestamp;
        $this->approveOpen();
        OpenAccountAccess::setAllowed($this->customer, $this->owner, false);
        $this->actingAs($this->finance)->get(route('sales-workflow.show', $this->order))
            ->assertOk()->assertSee('data-return-only', false)->assertSee('ارجاع به مدیر فروش')
            ->assertDontSee('صدور فاکتور و ارسال به انبار');
        $this->decision('finalize')->assertUnprocessable();
        $this->assertDatabaseCount('invoices', 0);
        $this->assertDatabaseCount('customer_ledgers', 0);
        $this->assertDatabaseCount('invoice_payments', 0);
        $this->decision('return', ['note' => 'مجوز مشتری لغو شد'])->assertRedirect();
        $this->assertSame('manager', $this->order->refresh()->sales_stage);
        $this->assertSame($deadline, $this->order->stock_frozen_until->timestamp);
        $this->assertSame(2, (int) PreinvoiceDraftReservation::whereNull('released_at')->sum('quantity'));
    }

    public function test_open_credit_approval_is_specific_to_the_customer_even_if_another_customer_is_also_allowed(): void
    {
        $this->approveOpen();
        $other = Customer::factory()->create(['is_active' => true]);
        OpenAccountAccess::setAllowed($other, $this->owner, true);
        $this->order->forceFill(['customer_id' => $other->id])->save();
        $this->decision('finalize')->assertUnprocessable()->assertJsonValidationErrors('open_account');
        $this->assertDatabaseCount('invoices', 0);
        $this->assertDatabaseCount('customer_ledgers', 0);
    }

    public function test_only_agreed_partial_cash_and_cheques_are_posted_and_the_rest_is_left_open(): void
    {
        $due = JalaliDate::date(now()->addDays(30));
        $this->approveOpen(['cash' => '۳٬۰۰۰٬۰۰۰', 'rate' => 0, 'cheques' => [['due_date' => $due, 'amount' => 5_000_000]]]);
        $plan = $this->order->sales_terms['plan'];
        $this->assertSame(10_000_000, $plan['open_amount']);
        $this->assertTrue(SalesWorkflow::hasMatchingSchedule($plan, 18_000_000));
        $this->assertFalse(SalesWorkflow::hasMatchingSchedule(['open_amount' => 10_000_001] + $plan, 18_000_000));
        $input = ['cash_received' => 3_000_000, 'inquiry' => true, 'cheques' => [[
            'number' => '۰۰۷۸۳۲', 'bank' => 'ملی', 'registered' => true,
        ]]];
        foreach ([['cash_received' => 0], ['inquiry' => false], ['cheques' => []]] as $invalid) {
            $this->decision('finalize', $invalid + $input)->assertUnprocessable();
        }
        $this->assertDatabaseCount('customer_ledgers', 0);
        $this->decision('finalize', $input)->assertRedirect();
        $invoice = Invoice::sole();
        $this->assertSame(10_000_000, $invoice->remaining_amount);
        $this->assertSame(11_000_000, $this->customer->fresh()->balance);
        $this->assertSame(8_000_000, $invoice->allocatedPaymentTotal());
        $this->assertSame(5_000_000, Cheque::sole()->amount);
        $this->assertSame($due, JalaliDate::date(Cheque::sole()->due_date));
        $this->assertSame(2, $invoice->payments()->count());
        $this->assertSame(2, CustomerLedger::where('type', 'credit')->count());
        $this->assertSame(18_000_000, (int) CustomerLedger::where('type', 'debit')->sole()->amount);
    }

    public function test_warehouse_changes_need_finance_and_reduce_open_exposure_without_a_fictitious_receipt(): void
    {
        $this->approveOpen();
        $this->decision('finalize')->assertRedirect();
        $invoice = Invoice::sole();
        $warehouse = $this->staff('warehouse', 'warehouse.collection');
        $this->actingAs($warehouse);
        foreach (['receive','start-collection'] as $action) {
            $this->post(route('vouchers.sales.queue.'.$action, $invoice->uuid))->assertSessionHasNoErrors();
        }
        $form = $this->get(route('vouchers.sales.queue.discrepancy', $invoice->uuid))
            ->assertOk()->assertDontSee('data-price=', false)->assertDontSee('id="sd-discount"', false);
        $payload = [
            'version'=>$form->viewData('version'), 'kind'=>'quantity_decreased',
            'reason'=>'یک عدد به درخواست مشتری کسر شود', 'qty'=>[$invoice->items->sole()->id=>'۱'],
        ];
        $report = route('vouchers.sales.queue.report', $invoice->uuid);
        $this->postJson($report, ['discount'=>'۱٬۰۰۰٬۰۰۰'] + $payload)->assertForbidden();
        $this->postJson($report, ['qty'=>[$invoice->items->sole()->id=>3]] + $payload)->assertUnprocessable();
        $this->postJson($report, ['qty'=>[$invoice->items->sole()->id=>0]] + $payload)->assertUnprocessable();
        $this->post($report, $payload)->assertSessionHasNoErrors()->assertRedirect();
        $review = route('finance.invoices.discrepancy', $invoice->uuid);
        $this->get($review)->assertForbidden();
        $form = $this->actingAs($this->finance)->get($review)->assertOk()->assertViewHas('short',0);
        $decision = [
            'decision'=>'approve', 'reason'=>'کاهش تعداد تأیید شد',
            'version'=>$form->viewData('version'), 'request_id'=>$form->viewData('proposal')['id'],
        ];
        $url = route('finance.invoices.decide', $invoice->uuid);
        $this->actingAs($warehouse)->post($url, $decision)->assertForbidden();
        $this->actingAs($this->finance)->post($url, $decision)->assertSessionHasNoErrors()->assertRedirect();
        $this->assertSame(8_000_000, $invoice->refresh()->remaining_amount);
        $this->assertSame(8_000_000, $invoice->preinvoiceOrder->sales_terms['dispatch_adjustment']['open_amount']);
        $this->assertSame(9_000_000, $this->customer->fresh()->balance);
        $this->assertDatabaseCount('invoice_payments', 0);
        $this->assertDatabaseCount('customer_ledgers', 1);
        $this->actingAs($warehouse);
        $this->performCollectionStep($invoice, 'complete-collection');
        $this->postJson(route('vouchers.sales.queue.receive', $invoice->uuid))->assertUnprocessable();
        $this->actingAs($this->staff('dispatcher', 'warehouse.shipping'));
        $method = ShippingMethod::create(['name'=>'پیک', 'price'=>500_000]);
        $this->post(route('warehouse.shipping.ship', $invoice->uuid), $this->dispatchDetails($invoice) + [
            'shipping_method_id'=>$method->id,
            'shipping_cost'=>500_000, 'shipping_note'=>'ارسال سفارش آزمایشی',
        ])->assertSessionHasNoErrors()->assertRedirect(route('warehouse.shipping.receipt', $invoice->uuid));
        $this->assertSame(Invoice::STATUS_SHIPPED, $invoice->refresh()->status);
        $this->assertSame(8_000_000, $invoice->remaining_amount);
        $this->assertSame(8_000_000, (int) CustomerLedger::sole()->amount);
        $this->assertSame(9_000_000, $this->customer->fresh()->balance);
        $this->assertDatabaseHas('dispatch_receipts', ['invoice_id'=>$invoice->id, 'freight'=>500_000, 'charged'=>0]);
        $this->assertDatabaseCount('invoice_payments', 0);
    }

    public function test_full_open_sale_ships_without_fictitious_payment_then_accepts_a_later_cheque_once(): void
    {
        $this->approveOpen();
        $this->assertSame(18_000_000, $this->order->sales_terms['plan']['open_amount']);
        $this->decision('finalize', ['cash_received' => 1])->assertUnprocessable();
        $this->decision('finalize', ['cheques' => [['number' => '01234']]])->assertUnprocessable();
        $this->decision('finalize')->assertRedirect();
        $invoice = Invoice::sole();
        $this->assertSame(Invoice::STATUS_PENDING_COLLECTION, $invoice->status);
        $this->assertSame(18_000_000, $invoice->remaining_amount);
        $this->assertSame(19_000_000, $this->customer->fresh()->balance);
        $this->assertSame(0, (int) $invoice->sales_increase);
        $debit = CustomerLedger::sole();
        $this->assertSame(Invoice::class, $debit->reference_type);
        $this->assertSame($invoice->id, (int) $debit->reference_id);
        $this->assertSame('debit', $debit->type);
        $this->actingAs($this->staff('warehouse', 'warehouse.collection'));
        foreach (['receive', 'start-collection', 'complete-collection'] as $action) {
            $this->performCollectionStep($invoice, $action);
        }
        $this->actingAs($this->staff('dispatcher', 'warehouse.shipping'));
        $method = ShippingMethod::create(['name' => 'پیک', 'price' => 500_000]);
        $this->post(route('warehouse.shipping.ship', $invoice->uuid), $this->dispatchDetails($invoice) + [
            'shipping_method_id' => $method->id,
            'shipping_cost' => '۵۰۰٬۰۰۰', 'shipping_note' => 'ارسال سفارش آزمایشی',
        ])->assertSessionHasNoErrors()->assertRedirect(route('warehouse.shipping.receipt', $invoice->uuid));
        $this->assertSame(Invoice::STATUS_SHIPPED, $invoice->refresh()->status);
        $this->assertSame(998, (int) WarehouseStock::sole()->quantity);
        $this->assertSame(18_000_000, $invoice->remaining_amount);
        $this->assertSame(18_000_000, (int) $debit->fresh()->amount);
        $this->assertSame(19_000_000, $this->customer->fresh()->balance);
        $this->assertDatabaseHas('dispatch_receipts', ['invoice_id'=>$invoice->id, 'freight'=>500_000, 'charged'=>0]);
        $this->assertDatabaseCount('invoice_payments', 0);
        $this->assertDatabaseCount('cheques', 0);
        $this->assertDatabaseCount('customer_ledgers', 1);

        $this->travel(3)->days();
        $receipt = [
            'receipt_token' => (string) Str::uuid(), 'method' => 'cheque', 'amount' => 10_000_000,
            'allocation_mode' => 'manual', 'allocations' => [$invoice->id => 10_000_000],
            'bank_name' => 'ملی', 'cheque_number' => '00476', 'cheque_status' => 'registered',
            'payment_date' => today()->toDateString(), 'received_date' => today()->toDateString(),
            'due_date' => today()->addMonth()->toDateString(),
        ];
        $url = route('account-statements.payments.store', $this->customer);
        $this->actingAs($this->finance)->post($url, $receipt)->assertRedirect()->assertSessionHasNoErrors();
        $this->post($url, $receipt)->assertRedirect();
        $payment = InvoicePayment::sole();
        $this->assertSame([$invoice->id => 10_000_000], $payment->shares());
        $this->assertSame($payment->id, Cheque::sole()->invoice_payment_id);
        $this->assertSame(8_000_000, $invoice->fresh()->remaining_amount);
        $this->assertSame(9_000_000, $this->customer->fresh()->balance);
        $this->assertDatabaseCount('customer_ledgers', 2);
        $this->assertSame(10_000_000, (int) CustomerLedger::where('type', 'credit')->sole()->amount);
        Http::assertNothingSent();
    }
}
