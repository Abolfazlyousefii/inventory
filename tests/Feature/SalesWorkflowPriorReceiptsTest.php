<?php

namespace Tests\Feature;

use App\Models\{Customer, CustomerLedger, Invoice, InvoicePayment, PreinvoiceOrder, User};
use App\Services\PaymentRegistrationService;
use App\Services\SalesWorkflow\{DispatchReview, PriorReceipts, SalesCredit};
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
