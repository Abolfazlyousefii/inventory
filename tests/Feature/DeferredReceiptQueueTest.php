<?php

namespace Tests\Feature;

use App\Models\{Customer, Invoice, InvoicePayment, PreinvoiceOrder, User};
use App\Services\SalesWorkflow\DeferredReceiptQueue;
use App\Support\JalaliDate;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Spatie\Permission\Models\{Permission, Role};
use Tests\TestCase;

final class DeferredReceiptQueueTest extends TestCase
{
    use RefreshDatabase;

    private User $actor;
    private Customer $customer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame(':memory:', config('database.connections.sqlite.database'));
        config(['sales_workflow.enabled' => true, 'sales_workflow.separate_queues' => false]);
        Http::fake();
        $this->actor = User::factory()->create(['is_active' => true, 'can_access_erp' => true]);
        $this->actor->assignRole(Role::findOrCreate('Admin', 'web'));
        $this->actingAs($this->actor);
        $this->customer = Customer::factory()->create(['opening_balance' => 0]);
    }

    private function sale(string $number, int $days = 0, bool $deferred = true): Invoice
    {
        $order = PreinvoiceOrder::forceCreate([
            'uuid' => $number, 'created_by' => $this->actor->id, 'customer_id' => $this->customer->id,
            'customer_name' => $this->customer->display_name, 'customer_mobile' => $this->customer->mobile,
            'status' => PreinvoiceOrder::STATUS_CONVERTED_TO_INVOICE, 'sales_stage' => 'completed',
            'total_price' => 10000,
        ]);
        $invoice = Invoice::forceCreate([
            'uuid' => $number, 'preinvoice_order_id' => $order->id, 'customer_id' => $this->customer->id,
            'customer_name' => $this->customer->display_name, 'total' => 10000,
            'status' => Invoice::STATUS_SHIPPED, 'shipped_at' => now(), 'document_date' => today(),
        ]);
        $terms = [
            'shipping_at_dispatch' => true,
            'plan' => ['total' => 10000, 'cash' => 2000, 'increase' => 0, 'net' => 10000,
                'cheques' => [['amount' => 8000, 'due_date' => JalaliDate::date(today()->addDays(30))]]],
        ];
        if ($deferred) {
            $terms['deferred_receipts'] = [
                'version' => 1, 'invoice_id' => $invoice->id, 'customer_id' => $this->customer->id,
                'total' => 10000, 'amount' => 10000, 'approved_by' => $this->actor->id,
                'approved_at' => now()->toDateTimeString(), 'reason' => 'منتظر اصل چک',
                'follow_up_date' => today()->addDays($days)->toDateString(), 'allow_early_dispatch' => true,
            ];
        }
        $order->forceFill(['sales_terms' => $terms])->save();
        return $invoice;
    }

    public function test_finance_follows_shipped_sales_until_their_allocated_receipts_are_complete(): void
    {
        $sale = $this->sale('04001');
        $this->sale('04002', 0, false);
        $this->sale('04003')->forceFill(['status' => Invoice::STATUS_NOT_SHIPPED])->save();
        $url = route('preinvoice.draft.index', ['tab' => 'deferred', 'deferred_page' => 999]);
        $this->get($url)->assertOk()->assertViewHas('deferredCount', 1)
            ->assertSee(route('invoices.show', $sale->uuid).'#register-payment', false)
            ->assertSee('پیگیری امروز')->assertSee('منتظر اصل چک')->assertSee('ارسال‌شده');
        $this->get(route('invoices.show', $sale->uuid))->assertOk()
            ->assertSee('در انتظار تکمیل دریافت‌ها')->assertSee('showPaymentModal');
        $list = $this->getJson(route('invoices.data', ['customer_id' => $this->customer->id]))->assertOk();
        foreach (['desktop_html', 'mobile_html'] as $key) {
            $this->assertSame(1, substr_count($list->json($key), 'در انتظار تکمیل دریافت‌ها'));
        }
        $this->assertDatabaseCount('invoice_payments', 0);
        $this->post(route('invoices.payments.store', $sale->uuid), [
            'method' => 'cash', 'amount' => 10000,
        ])->assertSessionHasNoErrors()->assertRedirect();
        $this->assertSame($sale->id, InvoicePayment::sole()->invoice_id);
        $this->get($url)->assertOk()->assertViewHas('deferredCount', 0);
        $this->get(route('invoices.show', $sale->uuid))->assertOk()->assertDontSee('در انتظار تکمیل دریافت‌ها');
    }

    public function test_only_each_invoices_share_counts_and_earliest_follow_up_is_first(): void
    {
        $later = $this->sale('04005', 3);
        $earlier = $this->sale('04006', -1);
        $this->post(route('account-statements.payments.store', $this->customer), [
            'receipt_token' => (string) Str::uuid(), 'method' => 'cash', 'amount' => 9000,
            'payment_date' => today()->toDateString(), 'allocation_mode' => 'manual',
            'allocations' => [$later->id => 7000, $earlier->id => 2000],
        ])->assertSessionHasNoErrors()->assertRedirect();
        $pending = DeferredReceiptQueue::pending();
        $this->assertSame([$earlier->id, $later->id], $pending->keys()->all());
        $this->assertSame([8000, 3000], $pending->pluck('details.remaining')->all());
        $this->assertSame([$later->id], DeferredReceiptQueue::pending([$later->id])->keys()->all());
    }

    public function test_previous_decisions_stay_visible_on_invoices_when_new_approvals_are_disabled(): void
    {
        $sale = $this->sale('04007');
        config(['sales_workflow.enabled' => false]);
        $this->assertTrue(DeferredReceiptQueue::pending()->isEmpty());
        $this->assertSame([$sale->id], DeferredReceiptQueue::pending([$sale->id])->keys()->all());
        $this->get(route('invoices.show', $sale->uuid))->assertOk()->assertSee('در انتظار تکمیل دریافت‌ها');
        $list = $this->getJson(route('invoices.data', ['customer_id' => $this->customer->id]))->assertOk();
        $this->assertStringContainsString('در انتظار تکمیل دریافت‌ها', $list->json('desktop_html'));
    }

    public function test_queue_assignment_stays_independent_of_receipt_entry_rights(): void
    {
        $sale = $this->sale('04008');
        $finance = User::factory()->create(['is_active' => true, 'can_access_erp' => true]);
        $finance->assignRole(Role::findOrCreate('finance', 'web'));
        foreach (['page.sales.invoices', 'page.finance.payments'] as $key) {
            $permission = Permission::where('key', $key)->first() ?? Permission::findOrCreate($key, 'web');
            $permission->forceFill(['key' => $key])->save();
            $finance->givePermissionTo($permission);
        }
        config([
            'sales_workflow.separate_queues' => true,
            'sales_workflow.queue_assignments' => ['page.sales.preinvoice_finance_review' => [$finance->id]],
            'sensitive_access.enabled' => true, 'sensitive_access.finance' => [],
        ]);
        $tab = route('preinvoice.draft.index', ['tab' => 'deferred']);
        $link = route('invoices.show', $sale->uuid);
        $this->actingAs($finance->fresh())->get($tab)->assertOk()->assertSee('منتظر اصل چک')
            ->assertDontSee('#register-payment')->assertDontSee('ثبت در گردش حساب');
        config(['sensitive_access.finance' => [$finance->id]]);
        $this->get($tab)->assertOk()->assertSee($link.'#register-payment', false);
        $this->get($link)->assertOk()->assertSee('showPaymentModal');
        $this->post(route('invoices.payments.store', $sale->uuid), ['method' => 'cash', 'amount' => 1200])
            ->assertSessionHasNoErrors()->assertRedirect();
        $this->assertSame(8800, DeferredReceiptQueue::pending()->sole()['details']['remaining']);
    }
}
