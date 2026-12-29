<?php

namespace Tests\Feature;

use App\Models\{Customer, CustomerLedger, Invoice, InvoicePayment, PreinvoiceOrder, User};
use App\Services\PaymentRegistrationService;
use App\Services\SalesWorkflow\{CustomerCashCredit, DeferredReceipts, DispatchReview, PriorReceipts, SalesCredit};
use App\Support\{JalaliDate, OpenAccountAccess, SalesWorkflow};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

require_once __DIR__.'/../Support/LargePayloadFixtures.php';

final class SalesWorkflowPriorReceiptsTest extends TestCase
{
    use RefreshDatabase;

    private User $actor;
    private PreinvoiceOrder $order;
    private Customer $customer;
    private array $plan;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame(':memory:', config('database.connections.sqlite.database'));
        config(['sales_workflow.enabled'=>true, 'tracking_sms.enabled'=>false]);
        Http::fake();
        $this->actor = User::factory()->create(['is_active'=>true,'can_access_erp'=>true,'is_seller'=>true]);
        $this->actor->assignRole(Role::findOrCreate('admin','web'));
        $this->customer = Customer::factory()->create(['opening_balance'=>0]);
        $this->actingAs($this->actor)->post(route('preinvoice.draft.save'), largePayloadPost(largePayloadProducts(1), [
            'customer_id'=>$this->customer->id, 'customer_mobile'=>$this->customer->mobile, 'sales_note'=>'نمونه فروش',
        ]))->assertSessionHasNoErrors();
        $this->order = PreinvoiceOrder::with('items')->sole();
        $this->postJson(route('sales-workflow.act', [$this->order, 'approve']), [
            'version'=>SalesWorkflow::version($this->order), 'note'=>'توافق با مشتری',
            'quantities'=>[$this->order->items->sole()->id=>10], 'discount'=>1010,
            'payment'=>['cash'=>3000,'rate'=>0,'cheques'=>[['due_date'=>JalaliDate::date(now()->addDays(30)), 'amount'=>6000]]],
        ])->assertRedirect();
        $this->plan = $this->order->refresh()->sales_terms['plan'];
    }

    private function createCredit(string $method, ?int $customer = null, array $extra = []): InvoicePayment
    {
        return app(PaymentRegistrationService::class)->registerForInvoice(null, $extra + [
            'method'=>$method, 'amount'=>$method === 'cash' ? 5000 : 6000, 'cheque_number'=>'003227',
            'received_at'=>today()->subDays(3)->toDateString(), 'cheque_status'=>'registered',
            'cheque_bank_name'=>'ملی', 'due_date'=>now()->addDays(30)->toDateString(),
        ], $customer ?? $this->customer->id, $this->actor->id);
    }

    private function choices(): array
    {
        return app(PriorReceipts::class)->options($this->actor, $this->customer->id, $this->plan);
    }

    private function credit(): array
    {
        return app(CustomerCashCredit::class)->preview($this->actor, $this->order, $this->plan['cash']);
    }

    private function spend(int $credit, array $extra = [])
    {
        return $this->postJson(route('sales-workflow.act', [$this->order, 'finalize']), $extra + [
            'version'=>SalesWorkflow::version($this->order), 'note'=>'تطبیق بستانکاری با دریافت نقدی',
            'customer_credit_version'=>$this->credit()['version'], 'customer_credit'=>$credit,
            'cash_received'=>3000 - $credit, 'inquiry'=>1,
            'cheques'=>[['bank'=>'ملی', 'number'=>'004725', 'registered'=>1]],
        ]);
    }

    public function test_finance_can_use_part_of_the_cash_share_without_posting_a_second_receipt(): void
    {
        $this->customer->update(['opening_balance'=>-1200]);
        $page = $this->get(route('sales-workflow.show', $this->order))->assertOk()
            ->assertSee('استفاده از بستانکاری')->assertSee($this->credit()['version']);
        if (getenv('PLAYWRIGHT_MODULE')) {
            $browser = new \Symfony\Component\Process\Process(['node', 'tests/browser/sales-customer-credit.cjs'], base_path());
            $browser->setInput($page->getContent())->mustRun();
            parse_str($browser->getOutput(), $body);
            $this->post(route('sales-workflow.act', [$this->order, 'finalize']), $body)->assertSessionHasNoErrors()->assertRedirect();
        } else {
            $this->spend(1200, ['customer_credit'=>'۱٬۲۰۰', 'cash_received'=>'۱٬۸۰۰'])->assertRedirect();
        }
        $invoice = Invoice::sole();
        $this->assertSame(1200, $invoice->customer_credit_amount);
        $this->assertSame(1800, (int) InvoicePayment::where('method', 'cash')->sole()->amount);
        $this->assertSame(6000, (int) InvoicePayment::where('method', 'cheque')->sole()->amount);
        $this->assertSame($this->plan, $this->order->fresh()->sales_terms['plan']);
        $this->assertSame(7800, $invoice->paid_amount);
        $this->assertSame(9000, $invoice->settled_amount);
        $this->assertSame(0, $invoice->remaining_amount);
        $this->assertSame(0, $this->customer->fresh()->balance);
        $this->assertDatabaseCount('customer_ledgers', 3);
        app(DispatchReview::class)->assertReceipts($invoice);
    }

    public function test_applied_returns_and_multiple_existing_receipts_cover_cash_exactly_once(): void
    {
        $first = $this->createCredit('cash', null, ['amount'=>800]);
        $second = $this->createCredit('cash', null, ['amount'=>700]);
        $return = CustomerLedger::create(['customer_id'=>$this->customer->id, 'type'=>'credit', 'amount'=>2200,
            'reference_type'=>\App\Models\SalesReturnDocument::class, 'reference_id'=>515]);
        $this->assertSame(3000, $this->credit()['limit']);
        $this->spend(3000)->assertRedirect();
        $invoice = Invoice::sole();
        $this->assertSame(1500, $invoice->customer_credit_amount);
        $this->assertSame(0, $first->fresh()->unappliedAmount());
        $this->assertSame(0, $second->fresh()->unappliedAmount());
        $this->assertSame(-700, $this->customer->fresh()->balance);
        $this->assertSame(2200, (int) $return->fresh()->amount);
        $this->assertDatabaseCount('invoice_payments', 3);
        $this->assertSame(0, $invoice->remaining_amount);
        app(DispatchReview::class)->assertReceipts($invoice);
    }

    public function test_a_pending_or_bounced_cheque_cannot_fund_cash_and_a_cleared_cheque_cannot_be_used_twice(): void
    {
        $cheque = $this->createCredit('cheque');
        $this->assertSame(0, $this->credit()['available']);
        $this->spend(100)->assertJsonValidationErrors('customer_credit');
        $cheque->cheque->update(['collection_state'=>'bounced']);
        $this->assertSame(0, $this->credit()['limit']);
        $cheque->cheque->update(['collection_state'=>'cleared', 'status'=>'cleared']);
        $this->assertSame(6000, $this->credit()['available']);
        $choice = $this->choices()['cheques'][0][0];
        $this->assertSame(6000, $choice['credit_reserved']);
        $this->spend(3000, ['cheques'=>[['receipt'=>$choice['token'], 'registered'=>1]]])
            ->assertJsonValidationErrors('customer_credit');
        $this->assertDatabaseCount('invoices', 0);
        $this->spend(2000)->assertRedirect();
        $invoice = Invoice::sole();
        $this->assertSame(4000, $cheque->fresh()->unappliedAmount());
        $this->assertSame(0, $invoice->remaining_amount);
        $this->assertDatabaseCount('invoice_customer_credits', 0);
        app(DispatchReview::class)->assertReceipts($invoice);
    }

    public function test_credit_is_optional_and_stale_or_invalid_amounts_do_not_change_any_data(): void
    {
        $this->customer->update(['opening_balance'=>-4000]);
        $prior = $this->createCredit('cash');
        $version = $this->credit()['version'];
        $this->customer->update(['opening_balance'=>-3100]);
        $this->spend(500, ['customer_credit_version'=>$version])->assertJsonValidationErrors('customer_credit');
        $this->spend(3001)->assertJsonValidationErrors('customer_credit');
        $this->spend(100, ['cash_received'=>3000])->assertJsonValidationErrors('cash_received');
        $this->spend(100, ['customer_credit'=>['100']])->assertJsonValidationErrors('customer_credit');
        $this->spend(100, ['cash_receipt'=>$this->choices()['cash'][0]['token']])->assertJsonValidationErrors('customer_credit');
        $this->assertDatabaseCount('invoices', 0);
        $this->assertDatabaseCount('invoice_customer_credits', 0);
        $this->assertSame(5000, $prior->fresh()->unappliedAmount());
        $this->spend(0, ['customer_credit_version'=>null])->assertRedirect();
        $this->assertSame(-8100, $this->customer->fresh()->balance);
        $this->assertArrayNotHasKey('customer_credit', $this->order->fresh()->sales_terms);
    }

    public function test_deferred_amount_only_contains_the_remainder_after_credit_and_actual_money(): void
    {
        $this->customer->update(['opening_balance'=>-1000]);
        $this->spend(1000, ['defer_receipts'=>1, 'follow_up_date'=>JalaliDate::date(today()->addDay()),
            'cash_received'=>750])->assertRedirect();
        $invoice = Invoice::sole();
        $this->assertSame(1250, $this->customer->fresh()->balance);
        $this->assertSame(1250, DeferredReceipts::details($invoice)['amount']);
        $this->assertSame(1250, $invoice->remaining_amount);
        $this->expectException(\Illuminate\Validation\ValidationException::class);
        app(DispatchReview::class)->assertReceipts($invoice);
    }

    public function test_prior_pending_cheque_only_covers_its_maturity_and_does_not_consume_confirmed_credit(): void
    {
        $this->customer->update(['opening_balance'=>-1200]);
        $this->createCredit('cheque');
        $this->assertSame(1200, $this->credit()['available']);
        $prior = $this->choices()['cheques'][0][0];
        $this->assertSame(0, $prior['credit_reserved']);
        $this->spend(1200, ['cheques'=>[['receipt'=>$prior['token'], 'registered'=>1]]])->assertRedirect();
        $invoice = Invoice::sole();
        $this->assertSame(0, $invoice->remaining_amount);
        $this->assertSame(0, $this->customer->fresh()->balance);
        $this->assertDatabaseCount('cheques', 1);
        $this->assertDatabaseCount('invoice_payments', 2);
        app(DispatchReview::class)->assertReceipts($invoice);
    }

    public function test_no_cross_customer_credit_even_with_identical_amounts_or_a_stale_ledger(): void
    {
        $other = Customer::factory()->create(['opening_balance'=>-3000]);
        $this->assertSame(0, $this->credit()['available']);
        $this->get(route('sales-workflow.show', $this->order))->assertOk()->assertDontSee('id="sf-use-credit"', false);
        $this->customer->update(['opening_balance'=>-3000]);
        $version = $this->credit()['version'];
        $otherOrder = clone $this->order;
        $otherOrder->customer_id = $other->id;
        $otherVersion = app(CustomerCashCredit::class)->preview($this->actor, $otherOrder, 3000)['version'];
        $this->spend(3000, ['customer_credit_version'=>$otherVersion])->assertJsonValidationErrors('customer_credit');
        CustomerLedger::create(['customer_id'=>$this->customer->id, 'type'=>'debit', 'amount'=>3000, 'note'=>'مصرف قبلی']);
        $this->spend(3000, ['customer_credit_version'=>$version])->assertJsonValidationErrors('customer_credit');
        $this->assertDatabaseCount('invoices', 0);
        $this->assertDatabaseCount('invoice_payments', 0);
        $this->assertSame(-3000, $other->fresh()->balance);
        $this->assertSame('finance', $this->order->refresh()->sales_stage);
    }

    private function finalize(array $options)
    {
        return $this->postJson(route('sales-workflow.act', [$this->order, 'finalize']), [
            'version'=>SalesWorkflow::version($this->order), 'note'=>'دریافت قبلی بررسی شد.',
            'cash_received'=>3000, 'cash_receipt'=>$options['cash'][0]['token'] ?? null, 'inquiry'=>1,
            'cheques'=>[['receipt'=>$options['cheques'][0][0]['token'], 'registered'=>1]],
        ]);
    }

    public function test_finance_can_use_previous_cash_and_cheque_once_on_a_new_invoice(): void
    {
        $this->get(route('sales-workflow.show', $this->order))->assertOk()->assertDontSee('data-prior-receipt');
        $cash = $this->createCredit('cash');
        $cheque = $this->createCredit('cheque');
        $before = CustomerLedger::orderBy('id')->get()->toArray();
        $options = $this->choices();
        $page = $this->get(route('sales-workflow.show', $this->order))->assertOk()
            ->assertSee($options['cash'][0]['token'])->assertSee($options['cheques'][0][0]['token']);
        if (getenv('PLAYWRIGHT_MODULE')) {
            $browser = new \Symfony\Component\Process\Process(['node', 'tests/browser/sales-prior-receipts.cjs'], base_path());
            $browser->setInput($page->getContent())->mustRun();
            parse_str($browser->getOutput(), $body);
            $this->assertSame($options['cash'][0]['token'], $body['cash_receipt']);
            $this->assertSame($options['cheques'][0][0]['token'], $body['cheques'][0]['receipt']);
            $this->post(route('sales-workflow.act', [$this->order, 'finalize']), $body)->assertSessionHasNoErrors()->assertRedirect();
        } else {
            $this->finalize($options)->assertRedirect();
        }
        $invoice = Invoice::sole();
        $this->assertTrue($invoice->hasApprovedSalesTerms());
        app(DispatchReview::class)->assertReceipts($invoice);
        $this->assertDatabaseCount('invoice_payments', 2);
        $this->assertDatabaseCount('cheques', 1);
        $this->assertDatabaseCount('customer_ledgers', 3);
        $this->assertSame($before, CustomerLedger::where('type','credit')->orderBy('id')->get()->toArray());
        $this->assertSame(2000, $cash->fresh()->unappliedAmount());
        $this->assertSame(0, $cheque->fresh()->unappliedAmount());
        $this->assertSame(9000, $invoice->allocatedPaymentTotal());
        $this->assertSame(-2000, (int) $this->customer->fresh()->balance);
        $this->assertSame([
            ['id'=>$cash->id, 'amount'=>3000, 'method'=>'cash', 'due_date'=>null],
            ['id'=>$cheque->id, 'amount'=>6000, 'method'=>'cheque', 'due_date'=>now()->addDays(30)->toDateString()],
        ], $this->order->fresh()->sales_terms['approved_receipts']);
        $this->assertSame(['cash'=>[], 'cheques'=>[]], $this->choices());
        $this->finalize($options)->assertForbidden();
        $this->assertDatabaseCount('invoice_payment_allocations', 2);
    }

    public function test_applying_previous_receipts_updates_the_open_balance_and_warning_without_blocking_finance(): void
    {
        $this->postJson(route('sales-workflow.act', [$this->order, 'return']), [
            'version'=>SalesWorkflow::version($this->order), 'note'=>'اصلاح توافق حساب‌باز',
        ])->assertRedirect();
        config(['sales_workflow.open_account_manager_ids'=>[$this->actor->id]]);
        $this->customer->forceFill(['opening_balance'=>7000, 'is_active'=>true])->save();
        OpenAccountAccess::setAllowed($this->customer, $this->actor, true);
        DB::table('sales_credit_policies')->insert([
            'customer_id'=>$this->customer->id, 'limit_rial'=>5000, 'rate'=>0, 'months'=>0,
            'include_pending_cheques'=>false, 'changed_by'=>$this->actor->id,
        ]);
        $policy = app(SalesCredit::class)->policy($this->customer->id);
        $this->postJson(route('sales-workflow.act', [$this->order, 'approve']), [
            'version'=>SalesWorkflow::version($this->order->refresh()), 'note'=>'باقی‌مانده روی حساب',
            'quantities'=>[$this->order->items->sole()->id=>10], 'discount'=>10,
            'credit_version'=>$policy['fingerprint'],
            'payment'=>['open_account'=>1, 'cash'=>3000, 'rate'=>0,
                'cheques'=>[['due_date'=>JalaliDate::date(now()->addDays(30)), 'amount'=>6000]]],
        ])->assertRedirect();
        $this->plan = $this->order->refresh()->sales_terms['plan'];
        $this->assertSame(1000, $this->plan['open_amount']);
        $this->createCredit('cash');
        $this->createCredit('cheque');
        $page = $this->get(route('sales-workflow.show', $this->order))->assertOk()
            ->assertSee('data-initial-balance="-3000"', false)->assertSee('data-prior-offset="3000"', false);
        if (getenv('PLAYWRIGHT_MODULE')) {
            $browser = new \Symfony\Component\Process\Process(['node', 'tests/browser/sales-prior-receipts.cjs'], base_path());
            $browser->setInput($page->getContent())->mustRun();
            parse_str($browser->getOutput(), $body);
            $this->post(route('sales-workflow.act', [$this->order, 'finalize']), $body)->assertSessionHasNoErrors()->assertRedirect();
        } else {
            $this->finalize($this->choices())->assertRedirect();
        }
        $this->assertDatabaseCount('invoices', 1);
        $this->assertDatabaseCount('invoice_payments', 2);
        $this->assertSame(6000, (int) $this->customer->fresh()->balance);
    }

    public function test_a_new_cheque_and_partially_allocated_cash_keep_the_previous_invoice_share(): void
    {
        $cash = $this->createCredit('cash');
        $older = Invoice::create([
            'uuid'=>'09187', 'customer_id'=>$this->customer->id, 'customer_name'=>'نمونه',
            'total'=>1000, 'subtotal'=>1000, 'status'=>Invoice::STATUS_PENDING_COLLECTION,
            'document_date'=>today()->subDays(3),
        ]);
        $cash->allocatedInvoices()->attach($older->id, ['amount'=>1000]);
        $this->postJson(route('sales-workflow.act', [$this->order, 'finalize']), [
            'version'=>SalesWorkflow::version($this->order), 'note'=>'ارجاع نقد و ثبت چک جدید',
            'cash_received'=>3000, 'cash_receipt'=>$this->choices()['cash'][0]['token'], 'inquiry'=>1,
            'cheques'=>[['bank'=>'ملی', 'number'=>'26633', 'registered'=>1]],
        ])->assertRedirect();
        $invoice = Invoice::where('preinvoice_order_id', $this->order->id)->sole();
        app(DispatchReview::class)->assertReceipts($invoice);
        $this->assertSame([$older->id=>1000, $invoice->id=>3000], $cash->fresh()->shares());
        $this->assertSame(1000, $cash->fresh()->unappliedAmount());
        $this->assertSame(9000, $invoice->allocatedPaymentTotal());
        $this->assertDatabaseCount('invoice_payments', 2);
        $this->assertDatabaseCount('cheques', 1);
        $this->assertSame(2, CustomerLedger::where('type', 'credit')->count());
    }

    public function test_only_eligible_receipts_are_listed_and_a_later_bounce_blocks_posting(): void
    {
        $this->createCredit('cash', Customer::factory()->create()->id);
        $this->createCredit('cash', null, ['amount'=>2000]);
        $invalid = $this->createCredit('cash');
        CustomerLedger::where('reference_id',$invalid->id)->update(['amount'=>1]);
        $this->createCredit('cheque', null, ['due_date'=>now()->addDays(31)->toDateString()]);
        $this->createCredit('cheque', null, ['cheque_status'=>'unregistered', 'cheque_number'=>'003228']);
        $this->assertSame(['cash'=>[], 'cheques'=>[]], $this->choices());
        $cheque = $this->createCredit('cheque');
        $options = $this->choices();
        $this->assertCount(1, $options['cheques'][0]);
        $cheque->cheque->update(['collection_state'=>'bounced']);
        $this->finalize($options)->assertJsonValidationErrors('cheques.0.receipt');
        $this->assertSame([], $this->choices()['cheques']);
        $this->assertDatabaseCount('invoices', 0);
        $this->assertDatabaseCount('invoice_payment_allocations', 0);
        $this->assertSame('finance', $this->order->refresh()->sales_stage);
    }

    public function test_stale_cash_receipt_is_not_silently_replaced_by_a_new_credit(): void
    {
        $cash = $this->createCredit('cash');
        $this->createCredit('cheque');
        $options = $this->choices();
        $cash->update(['payment_identifier'=>'changed']);
        $this->finalize($options)->assertJsonValidationErrors('cash_receipt');
        $this->assertDatabaseCount('invoices', 0);
        $this->assertDatabaseCount('invoice_payments', 2);
        $this->assertDatabaseCount('customer_ledgers', 2);
    }

    public function test_finance_must_reuse_an_identified_cash_receipt_instead_of_crediting_the_same_slip_again(): void
    {
        $cash = $this->createCredit('cash', null, ['amount'=>3000, 'payment_identifier'=>'Ref-۰۰۱۲٣']);
        $this->createCredit('cheque');
        $options = $this->choices();
        $before = CustomerLedger::orderBy('id')->get()->toArray();
        $response = $this->postJson(route('sales-workflow.act', [$this->order, 'finalize']), [
            'version'=>SalesWorkflow::version($this->order), 'note'=>'کنترل دریافت تکراری',
            'cash_received'=>3000, 'cash_reference'=>' REF-00 123 ', 'inquiry'=>1,
            'cheques'=>[['receipt'=>$options['cheques'][0][0]['token'], 'registered'=>1]],
        ])->assertJsonValidationErrors('cash_reference');
        $this->assertStringContainsString('دریافت قبلی', $response->json('errors.cash_reference.0'));
        $this->assertStringContainsString('سند دریافت شمارهٔ '.\App\Support\SalesActivityFormat::fa($cash->id), $response->json('errors.cash_reference.0'));
        $this->assertStringNotContainsString('Ref-', $response->json('errors.cash_reference.0'));
        $this->assertSame($before, CustomerLedger::orderBy('id')->get()->toArray());
        $this->assertDatabaseCount('invoices', 0);
        $this->assertDatabaseCount('invoice_payment_allocations', 0);
        $this->assertSame('finance', $this->order->fresh()->sales_stage);

        $this->finalize($options)->assertRedirect();
        $this->assertSame([Invoice::sole()->id=>3000], $cash->fresh()->shares());
        $this->assertDatabaseCount('invoice_payments', 2);
        $this->assertSame($before, CustomerLedger::where('type', 'credit')->orderBy('id')->get()->toArray());
    }
}
