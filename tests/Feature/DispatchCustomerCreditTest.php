<?php

namespace Tests\Feature;

use App\Models\{Customer, CustomerLedger, Invoice, PreinvoiceOrder, ShippingMethod, User, WarehouseInboundReceipt};
use App\Services\{SalesHavalehService, WarehouseCollectionService};
use App\Services\SalesWorkflow\{CustomerCashCredit, DispatchReview, FinalizeSale, SaleDiscrepancy};
use App\Support\SalesWorkflow;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

require_once __DIR__.'/../Support/LargePayloadFixtures.php';

final class DispatchCustomerCreditTest extends TestCase
{
    use RefreshDatabase, VerifiesWarehouseDispatch;

    private User $actor;
    private Customer $customer;
    private Invoice $invoice;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());
        Http::fake();
        config(['sales_workflow.enabled' => true, 'tracking_sms.enabled' => false]);
        $this->actor = User::factory()->create(['is_active'=>true, 'can_access_erp'=>true, 'is_seller'=>true]);
        $this->actor->assignRole(Role::findOrCreate('admin', 'web'));
        $this->customer = Customer::factory()->create(['opening_balance'=>-9000, 'is_active'=>true]);
        $this->actingAs($this->actor)->post(route('preinvoice.draft.save'), largePayloadPost(largePayloadProducts(1), [
            'customer_id'=>$this->customer->id, 'customer_mobile'=>$this->customer->mobile, 'sales_note'=>'نمونه فروش',
        ]))->assertSessionHasNoErrors();
        $order = PreinvoiceOrder::with('items')->sole();
        $this->postJson(route('sales-workflow.act', [$order, 'approve']), [
            'version'=>SalesWorkflow::version($order), 'note'=>'تأیید مبلغ و تخفیف',
            'quantities'=>[$order->items->sole()->id=>10], 'discount'=>1010, 'payment'=>['cash'=>9000],
        ])->assertRedirect();
        $credit = app(CustomerCashCredit::class)->preview($this->actor, $order->refresh(), 9000);
        $this->invoice = app(FinalizeSale::class)->finalize($order, $this->actor, [
            'note'=>'تأیید بستانکاری', 'cash_received'=>0,
            'customer_credit'=>9000, 'customer_credit_version'=>$credit['version'],
        ]);
    }

    public function test_dispatch_accepts_a_verified_offset_without_creating_a_payment(): void
    {
        $this->invoice->update(['status'=>Invoice::STATUS_READY_TO_SHIP, 'collected_at'=>now(), 'collected_by'=>$this->actor->id]);
        $method = ShippingMethod::create(['name'=>'پیک', 'price'=>0]);
        $this->postJson(route('warehouse.shipping.ship', $this->invoice->uuid),
            ['shipping_cost'=>0, 'shipping_method_id'=>$method->id] + $this->dispatchDetails($this->invoice))
            ->assertSessionHasNoErrors()->assertRedirect();
        $this->assertSame(Invoice::STATUS_SHIPPED, $this->invoice->refresh()->status);
        $this->assertSame(0, $this->customer->fresh()->balance);
        $this->assertDatabaseCount('invoice_payments', 0);
        $this->assertDatabaseCount('customer_ledgers', 1);
    }

    public function test_a_changed_offset_is_not_proof_of_settlement_even_if_it_exceeds_the_total(): void
    {
        DB::table('invoice_customer_credits')->where('invoice_id', $this->invoice->id)->update(['amount'=>9001]);
        $this->expectException(ValidationException::class);
        app(DispatchReview::class)->assertReceipts($this->invoice->refresh());
    }

    public function test_reapproval_recognises_the_offset_and_preserves_surplus_after_a_discount(): void
    {
        app(WarehouseCollectionService::class)->startCollection($this->invoice, $this->actor);
        $invoice = $this->invoice->refresh();
        $service = app(SaleDiscrepancy::class);
        $review = $service->report($invoice, $this->actor, 'discount', 'تخفیف با تأیید مالی',
            [$invoice->items->sole()->id=>10], 2010, SaleDiscrepancy::version($invoice));
        $page = $this->get(route('finance.invoices.discrepancy', $review->uuid))->assertOk()
            ->assertSee('بستانکاری حساب مشتری')->assertSee('مازاد به نفع مشتری')->assertViewHas('short', 0);
        $service->decide($review, $this->actor, $review->preinvoiceOrder->sales_terms['review_request']['id'],
            true, 'تطبیق شد', $page->viewData('version'));
        app(DispatchReview::class)->assertReceipts($invoice->refresh());
        $this->assertSame(8000, (int) $invoice->total);
        $this->assertSame(-1000, $this->customer->fresh()->balance);
        $this->assertSame(0, $invoice->remaining_amount);
        $this->assertDatabaseCount('invoice_payments', 0);
        CustomerLedger::create(['customer_id'=>$this->customer->id, 'type'=>'debit', 'amount'=>1000, 'note'=>'مصرف مازاد تخفیف']);
        $sales = app(SalesHavalehService::class);
        $cancelled = $sales->cancelAndRestore($invoice, 'درخواست مشتری', $this->actor->id);
        $this->assertSame(-8000, $this->customer->fresh()->balance);
        $restored = $sales->undoCancelAndReserve($cancelled, 'بازگردانی با مبلغ اصلاح‌شده', $this->actor->id);
        $this->assertSame(0, $this->customer->fresh()->balance);
        app(DispatchReview::class)->assertReceipts($restored);
    }

    public function test_a_supplement_after_credit_can_only_collect_the_difference(): void
    {
        app(WarehouseCollectionService::class)->startCollection($this->invoice, $this->actor);
        $invoice = $this->invoice->refresh();
        $service = app(SaleDiscrepancy::class);
        $review = $service->report($invoice, $this->actor, 'discount', 'کاهش تخفیف کل',
            [$invoice->items->sole()->id=>10], 10, SaleDiscrepancy::version($invoice));
        $url = route('finance.invoices.discrepancy', $review->uuid);
        $this->get($url)->assertOk()->assertViewHas('short', 1000);
        $target = $this->get(route('account-statements.show', $this->customer))->assertOk()
            ->viewData('reviewTargets')[$invoice->id];
        $this->assertSame(1000, $target['remaining']);
        $this->postJson(route('account-statements.payments.store', $this->customer), [
            'invoice_id'=>$target['key'], 'receipt_token'=>(string) Str::uuid(), 'method'=>'cash', 'amount'=>1000,
        ])->assertRedirect();
        $page = $this->get($url)->assertOk()->assertViewHas('short', 0);
        $service->decide($review, $this->actor, $review->preinvoiceOrder->sales_terms['review_request']['id'],
            true, 'تطبیق تکمیل شد', $page->viewData('version'));
        app(DispatchReview::class)->assertReceipts($invoice->refresh());
        $this->assertSame(1000, $invoice->paid_amount);
        $this->assertSame(0, $invoice->remaining_amount);
        $this->assertSame(0, $this->customer->fresh()->balance);
    }

    public function test_undo_requires_the_original_credit_record(): void
    {
        $sales = app(SalesHavalehService::class);
        $cancelled = $sales->cancelAndRestore($this->invoice, 'درخواست مشتری', $this->actor->id);
        DB::table('invoice_customer_credits')->where('invoice_id', $cancelled->id)->delete();
        $this->expectException(ValidationException::class);
        $sales->undoCancelAndReserve($cancelled, 'بازگردانی', $this->actor->id);
    }

    public function test_cancellation_releases_the_offset_and_undo_cannot_reuse_spent_credit(): void
    {
        $sales = app(SalesHavalehService::class);
        $cancelled = $sales->cancelAndRestore($this->invoice, 'درخواست مشتری', $this->actor->id);
        $this->assertSame(0, $cancelled->customer_credit_amount);
        $this->assertSame(-9000, $this->customer->fresh()->balance);
        $restored = $sales->undoCancelAndReserve($cancelled, 'بازگردانی', $this->actor->id);
        $this->assertSame(0, $this->customer->fresh()->balance);
        $this->assertSame(9000, $restored->customer_credit_amount);
        $sales->cancelAndRestore($restored, 'لغو مجدد', $this->actor->id);
        CustomerLedger::create(['customer_id'=>$this->customer->id, 'type'=>'debit', 'amount'=>1000, 'note'=>'مصرف بخشی از مانده']);
        try {
            $sales->undoCancelAndReserve($cancelled, 'بازگردانی تکراری', $this->actor->id);
            $this->fail('The spent balance was reused.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('invoice', $e->errors());
        }
        $this->assertTrue($restored->fresh()->isCancelled());
        $this->assertSame(-8000, $this->customer->fresh()->balance);
        $this->assertSame(1, WarehouseInboundReceipt::where('status', WarehouseInboundReceipt::STATUS_PENDING)->count());
    }
}
