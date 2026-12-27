<?php

namespace Tests\Feature;

use App\Models\{Customer, CustomerLedger, Invoice, InvoicePayment, PreinvoiceOrder, User};
use App\Services\SalesWorkflow\{DispatchReview, FinalizeSale, SaleDiscrepancy};
use App\Services\WarehouseCollectionService;
use App\Support\{OpenAccountAccess, SalesWorkflow};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

require_once __DIR__.'/../Support/LargePayloadFixtures.php';

final class SalesReviewSupplementTest extends TestCase
{
    use RefreshDatabase;

    private User $actor;
    private Customer $customer;
    private Invoice $invoice;
    private array $target;
    private string $review;

    private function propose(bool $open = false): void
    {
        $this->assertSame(':memory:', config('database.connections.sqlite.database'));
        Http::fake();
        $this->actor = User::factory()->create(['is_active'=>true,'can_access_erp'=>true,'is_seller'=>true]);
        $this->actor->assignRole(Role::findOrCreate('admin','web'));
        config(['sales_workflow.enabled'=>true, 'sales_workflow.open_account_manager_ids'=>[$this->actor->id], 'tracking_sms.enabled'=>false]);
        $this->customer = Customer::factory()->create(['opening_balance'=>0, 'is_active'=>true]);
        $this->actingAs($this->actor)->post(route('preinvoice.draft.save'), largePayloadPost(largePayloadProducts(1), [
            'customer_id'=>$this->customer->id, 'customer_mobile'=>$this->customer->mobile, 'sales_note'=>'نمونه فروش',
        ]))->assertSessionHasNoErrors();
        $order = PreinvoiceOrder::with('items')->sole();
        if ($open) OpenAccountAccess::setAllowed($this->customer, $this->actor, true);
        $cash = $open ? 3000 : 9000;
        $this->postJson(route('sales-workflow.act', [$order, 'approve']), [
            'version'=>SalesWorkflow::version($order), 'note'=>'تأیید مبلغ و تخفیف',
            'quantities'=>[$order->items->sole()->id=>10], 'discount'=>1010,
            'payment'=>['cash'=>$cash, 'open_account'=>$open ? '1' : '0'],
        ])->assertRedirect();
        $invoice = app(FinalizeSale::class)->finalize($order->refresh(), $this->actor, [
            'note'=>'ثبت دریافت اولیه', 'cash_received'=>$cash,
        ]);
        app(WarehouseCollectionService::class)->startCollection($invoice, $this->actor);
        $invoice->refresh();
        $this->invoice = app(SaleDiscrepancy::class)->report($invoice, $this->actor, 'discount', 'اصلاح تخفیف کل',
            [$invoice->items->sole()->id=>10], 10, SaleDiscrepancy::version($invoice));
        $this->review = $this->invoice->preinvoiceOrder->sales_terms['review_request']['id'];
        $page = $this->get(route('account-statements.show', $this->customer))->assertOk();
        $this->target = $page->viewData('reviewTargets')[$invoice->id];
        $page->assertSee($this->target['key'])->assertSee('مابه‌التفاوت در انتظار تأیید مالی');
        $this->assertSame(1000, $this->target['remaining']);
        $this->assertSame($open ? 6000 : 0, $page->viewData('paymentInvoiceOptions')->sole()['remaining']);
    }

    private function pay(int $amount, array $extras = [])
    {
        return $this->postJson(route('account-statements.payments.store', $this->customer), $extras + [
            'invoice_id'=>$this->target['key'], 'receipt_token'=>(string) Str::uuid(), 'method'=>'cash', 'amount'=>$amount,
        ]);
    }

    private function approve(int $required): void
    {
        $receipts = app(DispatchReview::class)->reconciledReceipts($this->invoice->refresh(), $required);
        app(SaleDiscrepancy::class)->decide($this->invoice, $this->actor, $this->review, true,
            'دریافت‌ها تطبیق داده شد', SaleDiscrepancy::receiptVersion($receipts));
        $this->assertSame(10000, $this->invoice->refresh()->total);
        $this->assertSame(10000, CustomerLedger::where('type','debit')->sole()->amount);
        app(DispatchReview::class)->assertReceipts($this->invoice);
    }

    public function test_only_the_shortfall_can_be_received_once_before_approval(): void
    {
        $this->propose();
        $this->pay(1001)->assertJsonValidationErrors('invoice_id');
        $this->pay(1000)->assertRedirect();
        $this->pay(1000)->assertJsonValidationErrors('invoice_id');
        $this->assertSame(9000, $this->invoice->refresh()->total);
        $this->assertSame(9000, CustomerLedger::where('type','debit')->sole()->amount);
        $this->assertSame(10000, $this->invoice->allocatedPaymentTotal());
        $this->assertDatabaseCount('invoice_payments', 2);
        $this->approve(10000);
        $this->assertSame(0, $this->customer->fresh()->balance);
        $this->assertDatabaseCount('customer_ledgers', 3);
    }

    public function test_a_supplement_cheque_preserves_previously_authorized_open_credit(): void
    {
        $this->propose(true);
        $this->pay(1000, ['method'=>'cheque','cheque_number'=>'123456','cheque_status'=>'unregistered'])
            ->assertJsonValidationErrors('cheque_status');
        $this->pay(1000, [
            'method'=>'cheque','cheque_status'=>'registered','bank_name'=>'ملی','cheque_number'=>'123456',
            'cheque_due_date'=>today()->addDays(30)->toDateString(),'cheque_received_at'=>today()->toDateString(),
        ])->assertRedirect();
        $this->assertDatabaseCount('cheques', 1);
        $this->approve(4000);
        $this->assertSame(6000, $this->invoice->remaining_amount);
        $this->assertSame(6000, $this->invoice->preinvoiceOrder->sales_terms['dispatch_adjustment']['open_amount']);
        $this->assertSame(6000, $this->customer->fresh()->balance);
    }

    public function test_partial_receipts_reduce_the_pending_difference_without_touching_ordinary_allocations(): void
    {
        $this->propose();
        $this->pay(350)->assertRedirect();
        $this->pay(350)->assertJsonValidationErrors('invoice_id');
        $page = $this->get(route('account-statements.show', $this->customer))->assertOk();
        $this->target = $page->viewData('reviewTargets')[$this->invoice->id];
        $this->assertSame(650, $this->target['remaining']);
        $this->assertSame(0, $page->viewData('paymentInvoiceOptions')->sole()['remaining']);
        $this->pay(650)->assertRedirect();
        $this->approve(10000);
        $this->assertSame(0, $this->customer->fresh()->balance);
    }

    public function test_a_returned_proposal_cannot_collect_a_stale_supplement(): void
    {
        $this->propose();
        app(SaleDiscrepancy::class)->decide($this->invoice, $this->actor, $this->review, false, 'اصلاح لازم نیست');
        $this->pay(1000)->assertJsonValidationErrors('invoice_id');
        $this->assertSame(9000, InvoicePayment::sole()->amount);
        $this->assertDatabaseCount('customer_ledgers', 2);
    }
}
