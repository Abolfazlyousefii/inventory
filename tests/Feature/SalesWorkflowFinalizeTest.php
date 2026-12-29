<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Cheque;
use App\Models\Customer;
use App\Models\CustomerLedger;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\InvoicePayment;
use App\Models\PreinvoiceDraftReservation;
use App\Models\PreinvoiceOrder;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\ShippingMethod;
use App\Models\User;
use App\Services\PaymentRegistrationService;
use App\Services\PreinvoiceTimelineService;
use App\Services\SalesWorkflow\DeferredReceiptQueue;
use App\Services\SalesWorkflow\DeferredReceipts;
use App\Services\SalesWorkflow\FinalizeSale;
use App\Services\SalesWorkflow\ManagerReview;
use App\Services\SalesWorkflow\PaymentPlan;
use App\Services\WarehouseCollectionService;
use App\Support\JalaliDate;
use App\Support\ReservationSideEffects;
use App\Support\SalesDocumentTotals;
use App\Support\SalesWorkflow;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Permission\Models\Role;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

final class SalesWorkflowFinalizeTest extends TestCase
{
    use RefreshDatabase, VerifiesWarehouseCollection, VerifiesWarehouseDispatch;

    private User $actor;
    private PreinvoiceOrder $order;
    private PreinvoiceDraftReservation $reservation;
    private array $input;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame(':memory:', config('database.connections.sqlite.database'));
        config(['sales_workflow.enabled' => true]);
        Http::fake();
        $this->actor = User::factory()->create(['is_active' => true, 'can_access_erp' => true]);
        $this->actor->assignRole(Role::findOrCreate('admin', 'web'));
        $this->actingAs($this->actor);
        $customer = Customer::query()->create(['first_name' => 'خریدار', 'last_name' => 'آزمایشی', 'mobile' => '09122000000']);
        $product = Product::withoutEvents(fn () => Product::query()->create([
            'category_id' => Category::query()->create(['name' => 'گروه آزمایشی'])->id,
            'name' => 'کالا', 'sku' => 'SAMPLE-001', 'price' => 46_000_000, 'stock' => 20, 'reserved' => 0,
        ]));
        $variant = ProductVariant::withoutEvents(fn () => ProductVariant::query()->create([
            'product_id' => $product->id, 'variant_name' => 'سفید', 'variant_code' => 'VR-10001',
            'sell_price' => 46_000_000, 'stock' => 20, 'reserved' => 0, 'is_active' => true, 'sales_enabled' => true,
        ]));
        $this->order = PreinvoiceOrder::query()->create([
            'uuid' => '08185', 'status' => PreinvoiceOrder::STATUS_PENDING_FINANCE, 'seller_id' => $this->actor->id,
            'customer_id' => $customer->id, 'customer_name' => 'خریدار آزمایشی', 'customer_mobile' => $customer->mobile,
            'shipping_price' => 1_000_000, 'discount_amount' => 3_000_000, 'invoice_discount_amount' => 3_000_000,
            'invoice_discount_type' => 'amount', 'invoice_discount_value' => 3_000_000, 'total_price' => 90_000_000,
            'stock_frozen_until' => now()->addDay(),
        ]);
        $this->order->items()->create([
            'product_id' => $product->id, 'variant_id' => $variant->id, 'quantity' => 2,
            'price' => 46_000_000, 'line_discount_amount' => 0, 'line_total' => 92_000_000,
        ]);
        $this->reservation = ReservationSideEffects::transaction(function () use ($product, $variant) {
            ReservationSideEffects::touchProduct($product->id);

            return PreinvoiceDraftReservation::query()->create([
                'token' => (string) Str::uuid(), 'preinvoice_order_id' => $this->order->id,
                'product_id' => $product->id, 'variant_id' => $variant->id, 'quantity' => 2,
                'reservation_scope' => PreinvoiceDraftReservation::SCOPE_OFFICIAL,
                'expires_at' => $this->order->stock_frozen_until, 'last_seen_at' => now(),
            ]);
        });
        $this->agree(30_000_000, [60]);
    }

    private function agree(int $cash, array $days): void
    {
        $plan = app(PaymentPlan::class)->calculate(90_000_000, [
            'cash' => $cash, 'rate' => 3,
            'cheques' => array_map(fn ($n) => ['due_date' => JalaliDate::date(now()->addDays($n))], $days),
        ], now()->toDateString());
        $this->order->forceFill([
            'sales_stage' => 'finance', 'total_price' => $plan['total'],
            'sales_terms' => ['subtotal' => 92_000_000, 'discount' => 3_000_000, 'net' => 90_000_000, 'plan' => $plan],
            'sales_history' => [['action' => 'توافق فروش']],
        ])->save();
        $this->order->refresh()->load('items');
        $this->input = [
            'cash_received' => $cash, 'inquiry' => (bool) $days, 'note' => 'دریافت‌ها کنترل شد.',
            'cheques' => array_map(fn ($i) => [
                'bank' => 'ملی', 'number' => '۰۰۱۲۳'.$i, 'registered' => true,
                'due_date' => $plan['cheques'][$i]['due_date'], 'amount' => $plan['cheques'][$i]['amount'],
            ], array_keys($days)),
        ];
    }

    private function finalize(): Invoice
    {
        return app(FinalizeSale::class)->finalize($this->order, $this->actor, $this->input);
    }

    public function test_finance_issues_one_invoice_with_a_linked_debit_and_receipts_and_consumes_only_the_reservation(): void
    {
        $invoice = $this->finalize();
        $this->assertSame($invoice->id, $this->finalize()->id);
        $invoice->refresh();
        $this->assertSame(Invoice::STATUS_PENDING_COLLECTION, $invoice->status);
        $this->assertSame('08185', $invoice->uuid);
        $this->assertSame($this->order->id, $invoice->preinvoice_order_id);
        $this->assertSame($this->order->customer_id, $invoice->customer_id);
        $this->assertSame(93_654_000, (int) $invoice->total);
        $this->assertSame(3_654_000, $invoice->sales_increase);
        $this->assertSame(3_000_000, (int) $invoice->discount_amount);
        $this->assertSame(1_000_000, (int) $invoice->shipping_price);
        $this->assertSame(92_000_000, (int) $invoice->items->sole()->line_total);
        $this->assertFalse($invoice->hasTotalMismatch());
        $this->assertSame([], SalesDocumentTotals::integrityIssues($invoice));
        $invoice->recalculateSnapshotTotals();
        $this->assertSame(93_654_000, (int) $invoice->fresh()->total);
        $this->assertSame(93_654_000, $invoice->settled_amount);
        $this->assertSame(1, Invoice::count());
        $this->assertSame(2, InvoicePayment::count());
        $this->assertSame(3, CustomerLedger::count());
        $this->assertDatabaseHas('customer_ledgers', [
            'customer_id' => $invoice->customer_id, 'type' => 'debit', 'amount' => 93_654_000,
            'reference_type' => Invoice::class, 'reference_id' => $invoice->id,
        ]);
        foreach ($invoice->payments as $payment) {
            $this->assertDatabaseHas('customer_ledgers', [
                'customer_id' => $invoice->customer_id, 'type' => 'credit', 'amount' => $payment->amount,
                'reference_type' => InvoicePayment::class, 'reference_id' => $payment->id,
            ]);
        }
        $this->assertSame(30_000_000, (int) $invoice->payments->firstWhere('method', 'cash')->amount);
        $cheque = Cheque::query()->sole();
        $this->assertSame($invoice->payments->firstWhere('method', 'cheque')->id, $cheque->invoice_payment_id);
        $this->assertSame('001230', $cheque->cheque_number);
        $this->assertSame(63_654_000, $cheque->amount);
        $this->assertSame(now()->addDays(60)->toDateString(), $cheque->due_date->toDateString());
        $this->assertSame('registered', $cheque->status);
        $this->assertSame('consumed', $this->reservation->fresh()->release_reason);
        $this->assertSame(20, (int) ProductVariant::query()->sole()->stock);
        $this->order->refresh();
        $this->assertSame('completed', $this->order->sales_stage);
        $this->assertSame(PreinvoiceOrder::STATUS_CONVERTED_TO_INVOICE, $this->order->status);
        $this->assertNull($this->order->stock_frozen_until);
        $this->assertCount(2, $this->order->sales_history);
        $this->assertSame($this->input['note'], $this->order->sales_history[1]['note']);
        $this->assertStringContainsString($invoice->uuid, $this->order->sales_history[1]['changes']);
        Http::assertNothingSent();
    }

    public function test_cash_only_works_without_inquiry_or_cheque(): void
    {
        $this->agree(90_000_000, []);
        unset($this->input['cheques'], $this->input['inquiry']);
        $this->input['cash_received'] = '۹۰٬۰۰۰٬۰۰۰';
        $invoice = $this->finalize();
        $this->assertSame(90_000_000, $invoice->settled_amount);
        $this->assertSame('cash', $invoice->payments->sole()->method);
        $this->assertNull($invoice->payments->sole()->payment_identifier);
        $this->assertSame(0, Cheque::count());
    }

    public function test_cash_reference_is_optional_and_belongs_only_to_the_cash_receipt_with_its_actual_date(): void
    {
        $this->input['cash_reference'] = '  REF-۰۰۱۲٣  ';
        $this->input['paid_at'] = '2020-01-01';
        $invoice = $this->finalize();
        $cash = $invoice->payments->firstWhere('method', 'cash');
        $this->assertSame('REF-00123', $cash->payment_identifier);
        $this->assertSame(now()->toDateString(), substr((string) $cash->paid_at, 0, 10));
        $this->assertSame('001230', $invoice->payments->firstWhere('method', 'cheque')->payment_identifier);
    }

    public function test_manager_reapproval_removes_legacy_shipping_before_calculating_the_fee_and_receipts(): void
    {
        $this->order->forceFill(['sales_stage' => 'manager', 'sales_terms' => null, 'sales_history' => []]);
        SalesWorkflow::record($this->order, $this->actor, 'ارسال به مدیر فروش', 'یادداشت فروشنده');
        $this->order->save();
        $input = [
            'quantities' => [$this->order->items->sole()->id => 2], 'discount' => 3_000_000,
            'spread_fee' => true,
            'payment' => ['cash' => 29_000_000, 'rate' => 3, 'cheques' => [['due_date' => $this->input['cheques'][0]['due_date']]]],
        ];
        ReservationSideEffects::transaction(fn () => app(ManagerReview::class)->approve(
            $this->order, $this->actor, $input, 'یادداشت مدیر فروش'
        ));
        $this->order->refresh();
        $this->input['cash_received'] = 29_000_000;
        $invoice = $this->finalize();
        $this->assertTrue($invoice->preinvoiceOrder->sales_terms['spread_fee']);
        $this->assertSame(0, (int) $invoice->shipping_price);
        $this->assertTrue($invoice->preinvoiceOrder->sales_terms['shipping_at_dispatch']);
        $this->assertSame(3_654_000, (int) $invoice->sales_increase);
        $this->assertSame(92_654_000, (int) $invoice->total);
        $this->assertSame(92_654_000, (int) $invoice->payments->sum('amount'));
        $this->assertSame(92_654_000, (int) CustomerLedger::where('type', 'debit')->sum('amount'));
        $this->assertSame([], SalesDocumentTotals::integrityIssues($invoice));
        $timeline = app(PreinvoiceTimelineService::class)->entries($invoice->preinvoiceOrder)
            ->where('source', 'روند فروش')->pluck('note')->all();
        $this->assertSame([$this->input['note'], 'یادداشت مدیر فروش', 'یادداشت فروشنده'], $timeline);
    }

    public function test_manager_agreement_can_be_posted_without_recalculating_the_cheque_or_resetting_the_deadline(): void
    {
        $this->order->forceFill(['sales_stage' => 'manager', 'sales_terms' => null, 'sales_history' => []])->save();
        $deadline = $this->order->stock_frozen_until;
        $managerInput = [
            'quantities' => [$this->order->items->sole()->id => '۲'], 'discount' => '۳٬۰۰۰٬۰۰۰',
            'payment' => ['cash' => 29_000_000, 'rate' => 3, 'cheques' => [['due_date' => $this->input['cheques'][0]['due_date']]]],
        ];
        ReservationSideEffects::transaction(fn () => app(ManagerReview::class)->approve(
            $this->order, $this->actor, $managerInput, 'شرایط فروش تأیید شد.'
        ));
        $this->order->refresh();
        $this->assertSame('finance', $this->order->sales_stage);
        $this->assertTrue($deadline->equalTo($this->order->stock_frozen_until));
        $this->assertSame(92_654_000, SalesDocumentTotals::fromDocument($this->order)['grand_total']);
        $this->assertNothingPosted();
        $this->travel(3)->hours();
        $this->input['cash_received'] = 29_000_000;
        $invoice = $this->finalize();
        $this->assertSame($this->order->sales_terms['plan']['total'], $invoice->total);
        $this->assertSame(63_654_000, Cheque::query()->sole()->amount);
        $this->assertCount(2, $this->order->fresh()->sales_history);
        Http::assertNothingSent();
    }

    public function test_cheque_only_plan_records_one_payment_per_cheque(): void
    {
        $this->agree(0, [30, 60]);
        $invoice = $this->finalize();
        $this->assertSame(2, $invoice->payments()->count());
        $this->assertSame(2, Cheque::count());
        $this->assertSame((int) $invoice->total, (int) Cheque::sum('amount'));
        $this->assertSame(0, $invoice->payments()->where('method', 'cash')->count());
    }

    public function test_account_holder_can_differ_from_the_buyer_without_changing_the_invoice_or_credit_owner(): void
    {
        $other = Customer::factory()->create();
        $this->input['cash_reference'] = '۰۰۰۱۲۳';
        $this->input['customer_id'] = $other->id;
        $this->input['cheques'][0] += [
            'branch' => '  مرکزی  ', 'account_number' => ' ۰۰١۲۳  ', 'account_holder' => ' صاحب حساب دیگر ',
            'customer_id' => $other->id, 'cheque_customer_name' => 'شخص دیگر', 'received_at' => '2020-01-01',
        ];
        $this->input['cheques'][0]['due_date'] = strtr($this->input['cheques'][0]['due_date'], ['0' => '۰', '1' => '۱']);
        $invoice = $this->finalize();
        $cheque = Cheque::query()->sole();
        $this->assertSame('مرکزی', $cheque->branch_name);
        $this->assertSame('00123', $cheque->account_number);
        $this->assertSame('صاحب حساب دیگر', $cheque->account_holder);
        $this->assertSame('000123', $invoice->payments->firstWhere('method', 'cash')->payment_identifier);
        $this->assertSame($this->order->customer_name, $cheque->customer_name);
        $this->assertSame($this->order->customer_id, $cheque->payment->customer_id);
        $this->assertSame($invoice->id, $cheque->payment->invoice_id);
        $this->assertSame($this->actor->id, $cheque->payment->created_by);
        $this->assertSame(now()->toDateString(), $cheque->received_at->toDateString());
        $this->assertSame(now()->addDays(60)->toDateString(), $cheque->due_date->toDateString());
        $this->assertDatabaseMissing('customer_ledgers', ['customer_id' => $other->id]);
    }

    public function test_identical_prior_cheque_is_rejected_before_posting_and_another_account_is_allowed(): void
    {
        $prior = Invoice::query()->create([
            'uuid' => '08184', 'customer_id' => $this->order->customer_id, 'customer_name' => $this->order->customer_name,
            'total' => 63_654_000, 'status' => Invoice::STATUS_PENDING_COLLECTION,
        ]);
        app(PaymentRegistrationService::class)->registerForInvoice($prior, [
            'method' => 'cheque', 'amount' => 63_654_000, 'due_date' => now()->addDays(60)->toDateString(),
            'cheque_bank_name' => 'ملي', 'cheque_number' => '٠٠١ ٢٣٠', 'cheque_account_number' => '۰۰۱۲۳',
        ], $prior->customer_id, $this->actor->id);
        $before = $this->financialSnapshot($prior);
        foreach ([null, '00123'] as $account) {
            $this->input['cheques'][0]['account_number'] = $account;
            try {
                $this->finalize();
                $this->fail('A cheque already credited to this customer must not be posted twice.');
            } catch (ValidationException $e) {
                $this->assertArrayHasKey('cheques.0.number', $e->errors());
            }
            $this->assertSame(1, Invoice::count());
            $this->assertSame(1, InvoicePayment::count());
            $this->assertSame(1, Cheque::count());
            $this->assertSame($before, $this->financialSnapshot($prior));
            $this->assertNull($this->reservation->fresh()->released_at);
            $this->assertSame('finance', $this->order->fresh()->sales_stage);
        }
        $this->input['cheques'][0]['account_number'] = '۰۰۱۲۴';
        $invoice = $this->finalize();
        $this->assertSame('00124', $invoice->payments->firstWhere('method', 'cheque')->cheque->account_number);
        $this->assertSame(2, Cheque::count());
    }

    private function readyForDispatch(bool $collecting = false, array $defer = []): Invoice
    {
        config(['tracking_sms.enabled' => false]);
        $this->order->forceFill(['sales_stage' => 'manager', 'sales_terms' => null, 'sales_history' => []])->save();
        ReservationSideEffects::transaction(fn () => app(ManagerReview::class)->approve(
            $this->order, $this->actor, [
                'quantities' => [$this->order->items->sole()->id => 2], 'discount' => 3_000_000, 'spread_fee' => true,
                'payment' => ['cash' => 29_000_000, 'rate' => 3, 'cheques' => [['due_date' => $this->input['cheques'][0]['due_date']]]],
            ], 'فروش چکی بدون احتساب کرایه'
        ));
        $this->order->refresh();
        $this->input['cash_received'] = 29_000_000;
        if ($defer) {
            $this->input = $defer + $this->input;
            $this->post(route('sales-workflow.act', [$this->order, 'finalize']), $this->input + [
                'version' => SalesWorkflow::version($this->order),
            ])->assertSessionHasNoErrors()->assertRedirect();
            $invoice = Invoice::sole();
        } else {
            $invoice = $this->finalize();
        }
        $actions = ['receive','start-collection'];
        if (!$collecting) $actions[] = 'complete-collection';
        foreach ($actions as $action) {
            $this->performCollectionStep($invoice, $action);
        }
        $this->assertSame($collecting ? Invoice::STATUS_COLLECTING : Invoice::STATUS_READY_TO_SHIP, $invoice->refresh()->status);
        $this->assertSame(0, $invoice->dispatchFreightAmount());
        $this->assertTrue($invoice->usesDispatchFreight());

        return $invoice;
    }

    private function deferredInput(): array
    {
        return [
            'defer_receipts' => '1', 'cash_received' => '', 'cheques' => [['defer' => '1']],
            'note' => 'پیگیری دریافت با مشتری', 'follow_up_date' => JalaliDate::date(today()->addDay()),
        ];
    }

    public function test_collection_only_blocks_direct_dispatch_until_all_later_receipts_are_linked(): void
    {
        $invoice = $this->readyForDispatch(defer: $this->deferredInput());
        $terms = $this->order->refresh()->sales_terms;
        $this->assertSame([], $terms['approved_receipts']);
        $this->assertFalse($terms['deferred_receipts']['allow_early_dispatch']);
        $this->assertSame($this->actor->id, $terms['deferred_receipts']['approved_by']);
        $this->assertSame(29_000_000, $terms['plan']['cash']);
        $this->assertSame((int) $invoice->total, (int) $invoice->customer->balance);
        $this->assertSame(1, CustomerLedger::count());
        $this->assertSame(0, InvoicePayment::count());
        $this->assertSame(0, Cheque::count());
        $this->assertSame((int) $invoice->total, DeferredReceiptQueue::pending()->sole()['details']['remaining']);
        $this->get(route('warehouse.shipping.index'))->assertOk()->assertSee('منتظر تکمیل دریافت‌ها');
        $inspect = route('warehouse.shipping.inspect', $invoice->uuid);
        $this->get($inspect)->assertOk()->assertSee('منتظر تکمیل دریافت‌ها')->assertSee('بازگشت به جمع‌آوری')
            ->assertDontSee('id="dispatch-form"', false)->assertDontSee('ارجاع به مالی');
        $ship = route('warehouse.shipping.ship', $invoice->uuid);
        $method = ShippingMethod::create(['name' => 'پیک', 'price' => 0]);
        $shipping = ['shipping_method_id' => $method->id, 'shipping_cost' => '0'];
        foreach ([29_000_000, $terms['plan']['cheques'][0]['amount']] as $amount) {
            $this->postJson($ship, $shipping + $this->dispatchDetails($invoice) + ['allow_early_dispatch' => 1])
                ->assertUnprocessable()->assertJsonValidationErrors('deferred_receipts');
            $this->assertDatabaseCount('dispatch_receipts', 0);
            $this->assertSame(Invoice::STATUS_READY_TO_SHIP, $invoice->refresh()->status);
            $this->assertSame($invoice->remaining_amount, DeferredReceipts::details($invoice)['remaining']);
            $receipt = $amount === 29_000_000 ? ['method' => 'cash'] : [
                'method' => 'cheque', 'received_date' => JalaliDate::date(today()),
                'cheque_number' => '12345678', 'cheque_bank_name' => 'ملی', 'cheque_status' => 'registered',
                'due_date' => $terms['plan']['cheques'][0]['due_date'],
            ];
            $this->post(route('invoices.payments.store', $invoice->uuid), ['amount' => $amount] + $receipt)
                ->assertSessionHasNoErrors()->assertRedirect();
        }
        $this->assertTrue(DeferredReceiptQueue::pending()->isEmpty());
        $this->assertSame(0, (int) $invoice->customer()->first()->balance);
        $this->get($inspect)->assertOk()->assertSee('id="dispatch-form"', false);
        $this->post($ship, $shipping + $this->dispatchDetails($invoice))->assertSessionHasNoErrors()->assertRedirect();
        $this->assertSame(Invoice::STATUS_SHIPPED, $invoice->refresh()->status);
        $this->assertSame(2, InvoicePayment::count());
    }

    public function test_an_unregistered_cheque_allocated_later_cannot_release_a_collection_only_order(): void
    {
        $invoice = $this->readyForDispatch(defer: $this->deferredInput());
        $this->post(route('account-statements.payments.store', $invoice->customer), [
            'receipt_token' => (string) Str::uuid(), 'method' => 'cheque', 'amount' => $invoice->total,
            'received_date' => JalaliDate::date(today()), 'due_date' => JalaliDate::date(today()->addDays(60)),
            'cheque_number' => '12345678', 'cheque_bank_name' => 'ملی', 'cheque_status' => 'unregistered',
            'allocation_mode' => 'manual', 'allocations' => [$invoice->id => $invoice->total],
        ])->assertSessionHasNoErrors()->assertRedirect();
        $method = ShippingMethod::create(['name' => 'پیک', 'price' => 0]);
        $ship = route('warehouse.shipping.ship', $invoice->uuid);
        $shipping = ['shipping_method_id' => $method->id, 'shipping_cost' => 0];
        $this->assertSame(0, $invoice->refresh()->remaining_amount);
        $this->postJson($ship, $shipping + $this->dispatchDetails($invoice))
            ->assertUnprocessable()->assertJsonValidationErrors('receipts');
        $this->assertSame(Invoice::STATUS_READY_TO_SHIP, $invoice->refresh()->status);
        Cheque::sole()->forceFill(['status' => 'registered'])->save();
        $this->post($ship, $shipping + $this->dispatchDetails($invoice))->assertSessionHasNoErrors()->assertRedirect();
        $this->assertSame(Invoice::STATUS_SHIPPED, $invoice->refresh()->status);
        $this->assertSame(1, InvoicePayment::count());
    }

    public function test_explicit_early_dispatch_keeps_the_unpaid_balance_and_requires_original_receipt_integrity(): void
    {
        $invoice = $this->readyForDispatch(defer: [
            'allow_early_dispatch' => '1', 'cash_received' => '۱۲٬۰۰۰٬۰۰۰',
        ] + $this->deferredInput());
        $this->assertSame(12_000_000, (int) InvoicePayment::sole()->amount);
        $this->assertSame(0, Cheque::count());
        $debt = (int) $invoice->total - 12_000_000;
        $this->assertSame($debt, DeferredReceipts::details($invoice)['remaining']);
        $this->assertSame($debt, (int) $invoice->customer->balance);
        $this->get(route('warehouse.shipping.index'))->assertOk()->assertSee('ارسال با مجوز مالی');
        $this->get(route('warehouse.shipping.inspect', $invoice->uuid))->assertOk()->assertSee('ارسال با مجوز مالی')
            ->assertSee('id="dispatch-form"', false)->assertDontSee('id="dispatch-total"', false);
        $ship = route('warehouse.shipping.ship', $invoice->uuid);
        $method = ShippingMethod::create(['name' => 'پیک', 'price' => 0]);
        $shipping = ['shipping_method_id' => $method->id, 'shipping_cost' => '0'];
        $credit = CustomerLedger::where('type', 'credit')->sole();
        $credit->update(['amount' => 1]);
        $this->postJson($ship, $shipping + $this->dispatchDetails($invoice))
            ->assertUnprocessable()->assertJsonValidationErrors('receipts');
        $credit->update(['amount' => 12_000_000]);
        $this->post($ship, $shipping + $this->dispatchDetails($invoice))->assertSessionHasNoErrors()->assertRedirect();
        $this->assertSame(Invoice::STATUS_SHIPPED, $invoice->refresh()->status);
        $this->assertSame($debt, DeferredReceiptQueue::pending()->sole()['details']['remaining']);
        $this->assertSame($debt, (int) $invoice->customer->balance);
        $this->assertSame(1, InvoicePayment::count());
        $this->assertSame(1, CustomerLedger::where('type', 'debit')->count());
    }

    public function test_deferred_finance_posts_only_received_cheques_and_does_not_change_the_schedule(): void
    {
        $this->agree(30_000_000, [30, 60]);
        $plan = $this->order->sales_terms['plan'];
        $this->input = ['cheques' => [$this->input['cheques'][0], ['defer' => 1]]] + $this->deferredInput() + $this->input;
        $invoice = $this->finalize();
        $this->assertSame($invoice->id, $this->finalize()->id);
        $this->assertSame($plan, $this->order->refresh()->sales_terms['plan']);
        $this->assertSame(1, Cheque::count());
        $this->assertSame($plan['cheques'][0]['amount'], (int) InvoicePayment::sole()->amount);
        $this->assertSame(30_000_000 + $plan['cheques'][1]['amount'], DeferredReceipts::details($invoice)['remaining']);
    }

    public function test_postpaid_freight_is_separate_from_the_sales_receipts_tracked_after_dispatch(): void
    {
        $invoice = $this->readyForDispatch(defer: ['allow_early_dispatch' => 1] + $this->deferredInput());
        $original = (int) $invoice->total;
        $method = ShippingMethod::create(['name' => 'پس‌کرایه', 'price' => 0, 'dispatch_type' => 'collect']);
        $this->post(route('warehouse.shipping.ship', $invoice->uuid), $this->dispatchDetails($invoice) + [
            'shipping_method_id' => $method->id, 'shipping_cost' => 450000, 'dispatch_type' => 'collect',
        ])->assertSessionHasNoErrors()->assertRedirect();
        $this->assertSame(450000, $invoice->refresh()->dispatchFreightAmount());
        $this->assertSame($original, DeferredReceiptQueue::pending()->sole()['details']['remaining']);
        $this->post(route('invoices.payments.store', $invoice->uuid), [
            'amount' => $original, 'method' => 'cash',
        ])->assertSessionHasNoErrors()->assertRedirect();
        $this->assertTrue(DeferredReceiptQueue::pending()->isEmpty());
        $this->assertSame(450000, $invoice->refresh()->remaining_amount);
        $this->assertSame(450000, (int) $invoice->customer->balance);
    }

    public function test_early_permission_cannot_be_copied_between_invoices_or_used_to_override_a_bounced_cheque(): void
    {
        $invoice = $this->readyForDispatch(defer: [
            'allow_early_dispatch' => 1, 'cheques' => $this->input['cheques'],
        ] + $this->deferredInput());
        $terms = $this->order->refresh()->sales_terms;
        $modified = $terms;
        $modified['deferred_receipts']['invoice_id'] += 1;
        $this->order->forceFill(['sales_terms' => $modified])->save();
        $ship = route('warehouse.shipping.ship', $invoice->uuid);
        $method = ShippingMethod::create(['name' => 'پیک', 'price' => 0]);
        $shipping = ['shipping_method_id' => $method->id, 'shipping_cost' => '0'];
        $this->postJson($ship, $shipping + $this->dispatchDetails($invoice))
            ->assertUnprocessable()->assertJsonValidationErrors('receipts');
        $this->order->forceFill(['sales_terms' => $terms])->save();
        Cheque::sole()->forceFill(['collection_state'=>'bounced'])->save();
        $this->postJson($ship, $shipping + $this->dispatchDetails($invoice))
            ->assertUnprocessable()->assertJsonValidationErrors('receipts');
        $this->assertSame(Invoice::STATUS_READY_TO_SHIP, $invoice->refresh()->status);
    }

    public function test_finance_cannot_silently_discard_receipts_or_grant_early_shipping_on_normal_approval(): void
    {
        $body = $this->deferredInput() + $this->input;
        foreach ([
            [['follow_up_date' => ''], 'follow_up_date'],
            [['follow_up_date' => '۱۴۰۵/۱۲/۳۱'], 'follow_up_date'],
            [['follow_up_date' => '2027/01/01'], 'follow_up_date'],
            [['follow_up_date' => JalaliDate::date(today()->subDay())], 'follow_up_date'],
            [['allow_early_dispatch' => 'yes'], 'allow_early_dispatch'],
            [['note' => ''], 'note'],
            [['cash_received' => 30_000_001], 'cash_received'],
            [['cash_reference' => '12345'], 'cash_reference'],
            [['inquiry' => 0], 'inquiry'],
            [['cheques' => [['defer' => 1, 'number' => '123456']]], 'cheques.0.defer'],
            [['cheques' => [['defer' => 1, 'amount' => 1]]], 'cheques.0'],
            [['defer_receipts' => 0, 'allow_early_dispatch' => 1], 'allow_early_dispatch'],
            [['defer_receipts' => 0, 'cash_received' => 30_000_000], 'cheques.0.defer'],
            [$this->input, 'defer_receipts'],
        ] as [$changes, $field]) {
            try {
                app(FinalizeSale::class)->finalize($this->order, $this->actor, $changes + $body);
                $this->fail("Expected rejection for $field");
            } catch (ValidationException $e) {
                $this->assertArrayHasKey($field, $e->errors());
            }
        }
        $this->assertSame(0, CustomerLedger::count());
        $this->assertSame(0, Invoice::count());
        $this->assertSame('finance', $this->order->refresh()->sales_stage);
        $this->assertNotNull($this->reservation->fresh());
        $invoice = $this->finalize();
        $this->assertArrayNotHasKey('deferred_receipts', $this->order->refresh()->sales_terms);
        $this->assertNull(DeferredReceipts::details($invoice));
    }

    private function proposeCorrection(Invoice $invoice, int $qty, int $discount): array
    {
        $version = $this->get(route('vouchers.sales.queue.discrepancy', $invoice->uuid))
            ->assertOk()->assertSee('تعداد واقعی')->viewData('version');
        $this->post(route('vouchers.sales.queue.report', $invoice->uuid), [
            'version'=>$version, 'kind'=>$qty === 2 ? 'discount' : 'physical_shortage',
            'items_json'=>json_encode([$invoice->items->sole()->id => (string) $qty]),
            'discount'=>number_format($discount), 'reason'=>'بررسی جمع‌آوری سفارش',
        ])->assertSessionHasNoErrors()->assertRedirect(route('vouchers.sales.queue'));
        $this->assertSame(Invoice::STATUS_PENDING_FINANCE_REAPPROVAL, $invoice->refresh()->status);
        $this->get(route('preinvoice.draft.index',['tab'=>'reapprovals']))->assertOk()
            ->assertSee(route('finance.invoices.discrepancy',$invoice->uuid), false);
        $review = $this->get(route('finance.invoices.discrepancy', $invoice->uuid))->assertOk();
        $this->assertNull($review->viewData('warning'));
        $this->assertSame(92_654_000, $review->viewData('paid'));
        return [
            'version'=>$review->viewData('version'), 'request_id'=>$review->viewData('proposal')['id'],
            'decision'=>'approve', 'reason'=>'بررسی و تطبیق مالی',
        ];
    }

    public function test_opening_a_shortage_from_counting_is_a_preview_and_rejects_stale_counts(): void
    {
        $invoice = $this->readyForDispatch(true);
        $form = $this->collectionConfirmation($invoice);
        $item = $invoice->items->sole();
        $before = $this->financialSnapshot($invoice);
        $params = ['uuid'=>$invoice->uuid, 'bucket'=>'collecting'];
        $prepare = route('vouchers.sales.queue.prepare', $params);
        $report = route('vouchers.sales.queue.discrepancy', $params);
        $form['quantities_json'] = json_encode([$item->id => 1]);
        $this->post($prepare, $form)->assertSessionHasNoErrors()->assertRedirect($report);
        $this->get($report)->assertOk()->assertViewHas('workspaceCounts', [$item->id => 1]);
        $this->postJson($prepare, ['quantities_json'=>json_encode([$item->id=>3])] + $form)->assertUnprocessable();
        $this->postJson($prepare, ['version'=>str_repeat('f',64)] + $form)->assertUnprocessable();
        $this->assertSame(Invoice::STATUS_COLLECTING, $invoice->refresh()->status);
        $this->assertSame(2, (int) $item->fresh()->quantity);
        $this->assertSame($before, $this->financialSnapshot($invoice));
    }

    public function test_collection_snapshot_rejects_a_warehouse_change_even_if_counts_and_total_match(): void
    {
        $service = app(WarehouseCollectionService::class);
        $invoice = $service->startCollection($this->finalize(), $this->actor);
        $version = $service->collectionVersion($invoice);
        $item = $invoice->items->sole();
        $showroom = \App\Models\Warehouse::firstOrCreate(
            ['name' => 'انبار شوروم', 'type' => 'showroom'], ['is_active' => true]
        );
        $item->update(['source_warehouse_id' => $showroom->id]);
        $before = $this->financialSnapshot($invoice);
        try {
            $service->finishVerified($invoice, $this->actor, $version, [$item->id => 2]);
            $this->fail('A changed warehouse requires a new count.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('version', $e->errors());
        }
        $this->assertSame(Invoice::STATUS_COLLECTING, $invoice->refresh()->status);
        $this->assertSame($before, $this->financialSnapshot($invoice));
    }

    public function test_received_invoice_cannot_skip_start_even_with_a_matching_snapshot(): void
    {
        $service = app(WarehouseCollectionService::class);
        $invoice = $service->receiveInvoice($this->finalize(), $this->actor);
        $before = $this->financialSnapshot($invoice);
        $this->postJson(route('vouchers.sales.queue.complete-collection', $invoice->uuid), [
            'version' => $service->collectionVersion($invoice),
            'quantities_json' => json_encode([$invoice->items->sole()->id => 2]),
        ])->assertUnprocessable()->assertJsonValidationErrors('status');
        $this->assertSame(Invoice::STATUS_WAREHOUSE_RECEIVED, $invoice->refresh()->status);
        $this->assertNull($invoice->collection_started_at);
        $this->assertNull($invoice->collected_at);
        $this->assertSame($before, $this->financialSnapshot($invoice));
    }

    public function test_collection_cannot_complete_a_shipped_or_cancelled_record_with_stale_status(): void
    {
        $invoice = $this->readyForDispatch(true);
        $form = $this->collectionConfirmation($invoice);
        $url = route('vouchers.sales.queue.complete-collection', $invoice->uuid);
        foreach (['shipped_at', 'cancelled_at'] as $date) {
            $invoice->update([$date => now()]);
            $this->postJson($url, $form)->assertUnprocessable()->assertJsonValidationErrors('status');
            $this->assertNull($invoice->refresh()->collected_at);
            $invoice->update([$date => null]);
        }
    }

    public function test_collection_requires_exact_counts_for_each_warehouse_and_cannot_be_submitted_twice(): void
    {
        $invoice = $this->readyForDispatch(true);
        $central = $invoice->items->sole();
        $central->update(['quantity' => 1]);
        $showroom = $invoice->items()->create($central->only(['product_id', 'variant_id', 'price']) + [
            'quantity' => 1,
            'source_warehouse_id' => \App\Models\Warehouse::firstOrCreate(
                ['name' => 'انبار شوروم', 'type' => 'showroom'], ['is_active' => true]
            )->id,
        ]);
        $before = $this->financialSnapshot($invoice);
        $url = route('vouchers.sales.queue.complete-collection', $invoice->uuid);
        $form = $this->collectionConfirmation($invoice);
        $this->postJson($url, [])->assertUnprocessable()->assertJsonValidationErrors(['version', 'quantities_json']);
        foreach ([
            '{', '{}', '[]', 'null',
            json_encode([$central->id => 2]),
            json_encode([$central->id => 2, $showroom->id => 0]),
            json_encode([$central->id => 1, $showroom->id + 1 => 1]),
            json_encode([$central->id => 1, $showroom->id => 1, $showroom->id + 1 => 1]),
            json_encode([$central->id => true, $showroom->id => 1]),
            json_encode([$central->id => '1', $showroom->id => 1]),
        ] as $invalid) {
            $this->postJson($url, ['quantities_json' => $invalid] + $form)
                ->assertUnprocessable()->assertJsonValidationErrors('quantities_json');
        }
        $this->assertSame(Invoice::STATUS_COLLECTING, $invoice->refresh()->status);
        $this->assertNull($invoice->collected_at);
        $this->post($url, ['collection_note' => 'کنترل هر دو انبار'] + $form)
            ->assertSessionHasNoErrors()->assertRedirect(route('vouchers.sales.queue'));
        $this->postJson($url, $form)->assertUnprocessable();
        $this->assertSame(Invoice::STATUS_READY_TO_SHIP, $invoice->refresh()->status);
        $this->assertSame('کنترل هر دو انبار', $invoice->collection_note);
        $this->assertSame(1, $invoice->histories()->where('action_type', 'collection_completed_without_changes')->count());
        $this->assertSame($before, $this->financialSnapshot($invoice));
    }

    public function test_warehouse_shortage_is_only_posted_after_finance_approval_and_credit_survives_dispatch(): void
    {
        $invoice = $this->readyForDispatch(true);
        $oldForm = $this->collectionConfirmation($invoice);
        $before = $this->financialSnapshot($invoice);
        $stock = ProductVariant::sole()->stock;
        $data = $this->proposeCorrection($invoice, 1, 3_000_000);
        $this->assertSame(array_slice($before, 0, 4), array_slice($this->financialSnapshot($invoice), 0, 4));
        $this->assertSame(0, \App\Models\WarehouseInboundReceipt::count());
        $this->assertSame(0, (int) $invoice->customer->balance);
        $this->get(route('finance.invoices.discrepancy', $invoice->uuid))->assertSee('مازاد به نفع مشتری');
        $url = route('finance.invoices.decide', $invoice->uuid);
        $this->postJson($url, ['version'=>str_repeat('0',64)] + $data)->assertUnprocessable();
        $this->post($url, $data)->assertSessionHasNoErrors()->assertRedirect();
        $this->post($url, $data)->assertStatus(409);
        $this->assertSame(Invoice::STATUS_COLLECTING, $invoice->refresh()->status);
        $this->assertSame(46_654_000, (int) $invoice->total);
        $this->assertSame(1, (int) $invoice->items->sole()->quantity);
        $this->assertSame(46_654_000, (int) CustomerLedger::where('type','debit')->sole()->amount);
        $this->assertSame(-46_000_000, (int) $invoice->customer->balance);
        $this->assertSame($before[2], $this->financialSnapshot($invoice)[2]);
        $this->assertSame(1, \App\Models\WarehouseInboundReceipt::count());
        $this->assertSame($stock, ProductVariant::sole()->stock);
        $complete = route('vouchers.sales.queue.complete-collection', $invoice->uuid);
        $this->postJson($complete, $oldForm)->assertUnprocessable()->assertJsonValidationErrors('version');
        $this->assertSame(Invoice::STATUS_COLLECTING, $invoice->refresh()->status);
        $this->post($complete, $this->collectionConfirmation($invoice) + ['collection_note'=>'کنترل مجدد'])
            ->assertSessionHasNoErrors()->assertRedirect(route('vouchers.sales.queue'));
        $method = ShippingMethod::create(['name'=>'پیک', 'price'=>850_000]);
        $this->post(route('warehouse.shipping.ship', $invoice->uuid), $this->dispatchDetails($invoice) + [
            'shipping_method_id'=>$method->id, 'shipping_cost'=>'۸۵۰٬۰۰۰', 'shipping_note'=>'تحویل به پیک',
        ])->assertSessionHasNoErrors()->assertRedirect(route('warehouse.shipping.receipt', $invoice->uuid));
        $this->assertSame(Invoice::STATUS_SHIPPED, $invoice->refresh()->status);
        $this->assertSame(46_654_000, (int) $invoice->total);
        $this->assertSame(46_654_000, (int) CustomerLedger::where('type','debit')->sole()->amount);
        $this->assertSame(-46_000_000, (int) $invoice->customer->balance);
        $this->assertDatabaseHas('dispatch_receipts', ['invoice_id'=>$invoice->id, 'freight'=>850_000, 'charged'=>0]);
        $this->assertSame($before[2], $this->financialSnapshot($invoice)[2]);
        $this->assertSame([], SalesDocumentTotals::integrityIssues($invoice));
        Http::assertNothingSent();
    }

    public function test_finance_cannot_approve_a_short_payment_and_can_return_without_any_posting(): void
    {
        $this->freezeTime();
        $invoice = $this->readyForDispatch(true);
        $oldForm = $this->collectionConfirmation($invoice);
        $before = $this->financialSnapshot($invoice);
        $data = $this->proposeCorrection($invoice, 2, 0);
        $url = route('finance.invoices.decide', $invoice->uuid);
        $this->get(route('finance.invoices.discrepancy', $invoice->uuid))->assertSee('کسری دریافت')->assertViewHas('short',3_000_000);
        $this->postJson($url, $data)->assertUnprocessable();
        $this->postJson(route('vouchers.sales.queue.receive', $invoice->uuid))->assertUnprocessable();
        $this->assertSame(Invoice::STATUS_PENDING_FINANCE_REAPPROVAL, $invoice->refresh()->status);
        $this->post($url, ['decision'=>'return'] + $data)->assertSessionHasNoErrors()->assertRedirect();
        $this->assertSame(Invoice::STATUS_COLLECTING, $invoice->refresh()->status);
        $this->postJson(route('vouchers.sales.queue.complete-collection', $invoice->uuid), $oldForm)
            ->assertUnprocessable()->assertJsonValidationErrors('version');
        $this->assertSame(Invoice::STATUS_COLLECTING, $invoice->refresh()->status);
        $this->assertSame($before, $this->financialSnapshot($invoice));
        $this->assertSame(0, \App\Models\WarehouseInboundReceipt::count());
    }

    public function test_prepaid_freight_is_saved_once_on_the_dispatch_receipt_and_does_not_change_the_approved_sale(): void
    {
        $invoice = $this->readyForDispatch();
        $before = $this->financialSnapshot($invoice);
        $debit = CustomerLedger::where('type', 'debit')->sole();
        $method = ShippingMethod::create(['name' => 'پیک', 'price' => 1_000_000]);
        $url = route('warehouse.shipping.ship', $invoice->uuid);
        $inspect = route('warehouse.shipping.inspect', $invoice->uuid);
        $this->get(route('warehouse.shipping.index'))->assertOk()
            ->assertSee('۰۸۱۸۵')->assertSee($inspect)->assertDontSee('name="shipping_cost"', false);
        $page = $this->get($inspect)->assertOk()
            ->assertSee('id="dispatch-recorded"', false)->assertSee('id="dispatch-total"', false)
            ->assertSee('id="dispatch-effect"', false)->assertSee('۹۲٬۶۵۴٬۰۰۰ ریال')
            ->assertViewHas('invoice', fn (Invoice $row) => $row->usesDispatchFreight());
        $payload = [
            'version' => $page->viewData('version'), 'shipping_method_id' => $method->id,
            'shipping_cost' => '۸۵۰٬۰۰۰', 'shipping_note' => 'تحویل به پیک',
        ] + $this->dispatchDetails($invoice);
        $receipt = route('warehouse.shipping.receipt', $invoice->uuid);
        $this->post($url, $payload)->assertSessionHasNoErrors()->assertRedirect($receipt);
        $this->get($receipt)->assertOk()->assertSee('رسید ارسال بار')->assertSee('۸۵۰٬۰۰۰');
        $this->postJson($url, $payload)->assertUnprocessable();
        $this->assertSame(Invoice::STATUS_SHIPPED, $invoice->refresh()->status);
        $this->assertDatabaseCount('dispatch_receipts', 1);
        $this->assertDatabaseHas('dispatch_receipts', [
            'invoice_id' => $invoice->id, 'method_type' => 'prepaid', 'freight' => 850_000, 'charged' => 0,
        ]);
        $this->assertSame(0, $invoice->dispatchFreightAmount());
        $this->assertSame(0, (int) $invoice->shipping_cost);
        $this->assertSame(0, (int) $invoice->shipping_price);
        $this->assertSame(92_654_000, (int) $invoice->total);
        $this->assertSame(92_654_000, (int) $debit->fresh()->amount);
        $this->assertSame(1, CustomerLedger::where('type', 'debit')->count());
        $this->assertSame(0, (int) $invoice->total - $invoice->settled_amount);
        $this->assertSame(0, (int) $invoice->customer->balance);
        $this->assertSame(3_654_000, (int) $invoice->sales_increase);
        $this->assertSame([], SalesDocumentTotals::integrityIssues($invoice));
        $this->assertSame($before, $this->financialSnapshot($invoice));
        $this->assertSame(1, \App\Models\ActivityLog::where('action','invoice_shipped')->where('subject_id',$invoice->id)->count());
        Http::assertNothingSent();
    }

    public function test_dispatch_rejects_bad_freight_or_disputed_ledger_without_altering_an_invoice(): void
    {
        $invoice = $this->readyForDispatch();
        $method = ShippingMethod::create(['name' => 'پیک', 'price' => 0]);
        $url = route('warehouse.shipping.ship', $invoice->uuid);
        $details = $this->dispatchDetails($invoice) + ['shipping_method_id' => $method->id];
        foreach (['', '-۱۰۰', '۱,۰۰', ['bad'], '۹۹۹۹۹۹۹۹۹۹۹۹۹۹۹۹۹۹۹۹۹۹'] as $cost) {
            $this->postJson($url, $details + ['shipping_cost' => $cost])
                ->assertUnprocessable()->assertJsonValidationErrors('shipping_cost');
        }
        CustomerLedger::where('type', 'debit')->update(['amount' => 1]);
        $before = $this->financialSnapshot($invoice);
        $this->postJson($url, $details + ['shipping_cost' => 100])
            ->assertUnprocessable()->assertJsonValidationErrors('shipping_cost');
        $this->assertSame($before, $this->financialSnapshot($invoice));
        $this->assertSame(Invoice::STATUS_READY_TO_SHIP, $invoice->refresh()->status);
        $this->assertNull($invoice->shipped_at);
        $this->assertDatabaseMissing('activity_logs', ['action' => 'invoice_shipped', 'subject_id' => $invoice->id]);
    }

    public function test_prior_approved_sale_without_freight_can_resolve_a_shortage_without_changing_its_freight_policy(): void
    {
        $invoice = $this->readyForDispatch(true);
        $order = $invoice->preinvoiceOrder;
        $terms = $order->sales_terms;
        unset($terms['shipping_at_dispatch']);
        $order->forceFill(['sales_terms' => $terms])->save();
        $this->assertFalse($invoice->usesDispatchFreight());
        $this->assertTrue($invoice->canProposeCollectionChange());
        $before = $this->financialSnapshot($invoice);
        $decision = $this->proposeCorrection($invoice, 1, 3_000_000);
        $this->post(route('finance.invoices.decide', $invoice->uuid), $decision)
            ->assertSessionHasNoErrors()->assertRedirect();
        $this->assertSame(Invoice::STATUS_COLLECTING, $invoice->refresh()->status);
        $this->assertSame(1, (int) $invoice->items->sole()->quantity);
        $this->assertSame(46_654_000, (int) $invoice->total);
        $this->performCollectionStep($invoice, 'complete-collection');
        $method = ShippingMethod::create(['name' => 'پیک', 'price' => 850_000]);
        $this->post(route('warehouse.shipping.ship', $invoice->uuid), $this->dispatchDetails($invoice) + [
            'shipping_method_id' => $method->id,
            'shipping_cost' => 850_000, 'shipping_note' => 'تحویل به پیک',
        ])->assertSessionHasNoErrors()->assertRedirect(route('warehouse.shipping.receipt', $invoice->uuid));
        $this->assertSame(Invoice::STATUS_SHIPPED, $invoice->refresh()->status);
        $this->assertSame(850_000, (int) $invoice->shipping_cost);
        $this->assertSame(0, (int) $invoice->shipping_price);
        $this->assertSame(46_654_000, (int) $invoice->total);
        $this->assertSame(-46_000_000, (int) $invoice->customer->balance);
        $this->assertSame($before[2], $this->financialSnapshot($invoice)[2]);
    }

    public function test_legacy_agreement_with_approved_shipping_keeps_the_original_sale_and_receipts_intact(): void
    {
        config(['tracking_sms.enabled' => false]);
        $invoice = $this->finalize();
        $snapshot = $this->financialSnapshot($invoice);
        foreach ([
            'receive' => Invoice::STATUS_WAREHOUSE_RECEIVED,
            'start-collection' => Invoice::STATUS_COLLECTING,
            'complete-collection' => Invoice::STATUS_READY_TO_SHIP,
        ] as $action => $expected) {
            $this->performCollectionStep($invoice, $action);
            $this->assertSame($expected, $invoice->refresh()->status);
            if ($expected === Invoice::STATUS_COLLECTING) {
                $this->assertFalse($invoice->canProposeCollectionChange());
                $this->get(route('vouchers.sales.queue.discrepancy', $invoice->uuid))->assertStatus(409);
            }
            $this->assertSame($snapshot, $this->financialSnapshot($invoice));
        }
        $method = ShippingMethod::query()->create(['name' => 'ارسال داخلی آزمایشی', 'price' => 1_000_000]);
        $this->post(route('warehouse.shipping.ship', $invoice->uuid), $this->dispatchDetails($invoice) + [
            'shipping_method_id' => $method->id, 'shipping_cost' => 850_000, 'shipping_note' => 'تحویل به پیک',
        ])->assertRedirect(route('warehouse.shipping.receipt', $invoice->uuid))->assertSessionHasNoErrors();
        $this->assertSame(Invoice::STATUS_SHIPPED, $invoice->refresh()->status);
        $this->assertSame(850_000, $invoice->shipping_cost);
        $this->assertSame($snapshot, $this->financialSnapshot($invoice));
        Http::assertNothingSent();
    }

    public function test_collection_only_offers_item_edits_for_invoices_without_approved_terms(): void
    {
        config(['tracking_sms.enabled' => false]);
        $invoice = app(WarehouseCollectionService::class)->startCollection($this->finalize(), $this->actor);
        $edit = route('vouchers.sales.collection.edit', $invoice->uuid);
        $queue = route('vouchers.sales.queue');
        $refresh = route('vouchers.sales.queue.data');
        $workspace = route('vouchers.sales.queue.collect', $invoice->uuid);
        $this->get($queue)->assertOk()->assertSeeText('ادامه جمع‌آوری')->assertSee($workspace, false)->assertDontSee($edit, false);
        $this->get($workspace)->assertOk()->assertDontSee($edit, false);
        $this->getJson($refresh)->assertOk()->assertJsonPath('rows.0.uuid', $invoice->uuid)
            ->assertJsonPath('rows.0.edit_items_url', null);
        $this->get($edit)->assertOk()->assertViewHas('canEditItems', false);
        $invoiceEdit = route('invoices.edit', $invoice->uuid);
        $this->get($invoiceEdit)->assertOk()->assertViewHas('canEditItemsWithCollectionFlow', false)
            ->assertSeeText('شرایط فروش به تأیید مالی رسیده است');

        // An older invoice can be collected in the same queue.
        $invoice->update(['preinvoice_order_id' => null]);
        $this->get(route('vouchers.sales.queue.discrepancy', $invoice->uuid))->assertStatus(409);
        $this->get($workspace)->assertOk()->assertSee($edit, false);
        $this->getJson($refresh)->assertOk()->assertJsonPath('rows.0.edit_items_url', $edit);
        $this->get($edit)->assertOk()->assertViewHas('canEditItems', true);
        $this->get($invoiceEdit)->assertOk()->assertViewHas('canEditItemsWithCollectionFlow', true);
    }

    public function test_legacy_edits_cannot_desynchronise_an_approved_sale_or_bypass_finance_reapproval(): void
    {
        config(['tracking_sms.enabled' => false]);
        $service = app(WarehouseCollectionService::class);
        $invoice = $service->startCollection($this->finalize(), $this->actor);
        $snapshot = $this->financialSnapshot($invoice);
        $item = $invoice->items->sole();
        $change = [$item->only(['id', 'variant_id', 'product_id']) + ['quantity' => 1, 'price' => 10_000_000, 'line_discount_amount' => 100]];
        config(['sales_workflow.enabled' => false]);
        foreach (['updateCollectedItems', 'updateInvoiceItemsInPlace'] as $method) {
            try {
                if ($method === 'updateCollectedItems') {
                    $service->updateCollectedItems($invoice, $change, $this->actor, 'اصلاح', true, 'wrong_item');
                } else {
                    $service->updateInvoiceItemsInPlace($invoice, $change, $this->actor, true, 'اصلاح');
                }
                $this->fail('Legacy edit should be rejected.');
            } catch (ValidationException $e) {
                $this->assertStringContainsString('تطبیق مجدد مالی', $e->errors()['items'][0]);
            }
            $this->assertSame(Invoice::STATUS_COLLECTING, $invoice->refresh()->status);
            $this->assertSame($snapshot, $this->financialSnapshot($invoice));
        }
        $invoice->update(['status' => Invoice::STATUS_PENDING_FINANCE_REAPPROVAL]);
        try {
            $service->receiveInvoice($invoice, $this->actor);
            $this->fail('Warehouse must not reopen an invoice awaiting financial reconciliation.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('تطبیق مجدد مالی', $e->errors()['status'][0]);
        }
        $this->assertSame(Invoice::STATUS_PENDING_FINANCE_REAPPROVAL, $invoice->refresh()->status);
        $this->assertSame($snapshot, $this->financialSnapshot($invoice));
    }

    private function financialSnapshot(Invoice $invoice): array
    {
        return [
            $invoice->fresh()->only(['subtotal', 'total', 'sales_increase', 'shipping_price', 'discount_amount', 'discount_breakdown']),
            $invoice->items()->get()->toArray(), $invoice->payments()->with('cheque')->get()->toArray(),
            CustomerLedger::query()->orderBy('id')->get()->toArray(), $this->order->fresh()->sales_terms,
        ];
    }

    public static function invalidCases(): array
    {
        return array_map(fn ($case) => [$case], [
            'stage', 'expired', 'released', 'quantity', 'note', 'inquiry', 'missing', 'registered', 'duplicate',
            'bank', 'number', 'amount', 'date', 'cash', 'invalid_cash', 'discount', 'stale', 'row_discount', 'customer',
            'long_reference', 'invalid_reference', 'reference_without_cash', 'stale_spread', 'spread_mismatch', 'fee_mismatch', 'shipping_mismatch',
            'invalid_branch', 'invalid_account', 'invalid_holder', 'invisible_number', 'invalid_date',
        ]);
    }

    #[DataProvider('invalidCases')]
    public function test_invalid_or_stale_documents_cannot_post_partial_entries(string $case): void
    {
        if ($case === 'duplicate') {
            $this->agree(0, [30, 60]);
            $this->input['cheques'][1]['number'] = '001 230';
            $this->input['cheques'][1]['bank'] = 'ملي';
        }
        if ($case === 'reference_without_cash') {
            $this->agree(0, [60]);
            $this->input['cash_reference'] = 'REF-001';
        }
        match ($case) {
            'stage' => $this->order->forceFill(['sales_stage' => 'manager'])->save(),
            'expired' => $this->order->forceFill(['stock_frozen_until' => now()])->save(),
            'released' => $this->reservation->forceFill(['released_at' => now()])->save(),
            'quantity' => $this->reservation->forceFill(['quantity' => 1])->save(),
            'note' => $this->input['note'] = '  ',
            'inquiry' => $this->input['inquiry'] = false,
            'missing' => $this->input['cheques'] = [],
            'registered' => $this->input['cheques'][0]['registered'] = false,
            'bank', 'number' => $this->input['cheques'][0][$case] = '',
            'invalid_branch' => $this->input['cheques'][0]['branch'] = str_repeat('ب', 256),
            'invalid_account' => $this->input['cheques'][0]['account_number'] = ['۱'],
            'invalid_holder' => $this->input['cheques'][0]['account_holder'] = str_repeat('ن', 256),
            'invisible_number' => $this->input['cheques'][0]['number'] = " \u{200C}\u{200F} ",
            'invalid_date' => $this->input['cheques'][0]['due_date'] = ['bad'],
            'amount' => $this->input['cheques'][0]['amount']++,
            'date' => $this->input['cheques'][0]['due_date'] = JalaliDate::date(now()->addDay()),
            'cash' => $this->input['cash_received']--,
            'invalid_cash' => $this->input['cash_received'] = '30000000.00',
            'long_reference' => $this->input['cash_reference'] = str_repeat('۱', 191),
            'invalid_reference' => $this->input['cash_reference'] = ['123'],
            'stale_spread' => $this->order->fresh()->forceFill(['sales_terms' => $this->order->sales_terms + ['spread_fee' => true]])->save(),
            'spread_mismatch' => $this->order->forceFill(['sales_terms' => $this->order->sales_terms + ['spread_fee' => true],
                'discount_breakdown' => ['spread_fee' => false, 'sales_increase' => 3_654_000, 'grand_total' => 93_654_000, 'shipping' => 1_000_000]])->save(),
            'fee_mismatch' => $this->order->forceFill(['discount_breakdown' => ['sales_increase' => 3_653_999, 'grand_total' => 93_654_000, 'shipping' => 1_000_000]])->save(),
            'shipping_mismatch' => $this->order->forceFill(['sales_terms' => $this->order->sales_terms + ['shipping' => 1_000_001]])->save(),
            'discount' => $this->order->forceFill(['discount_amount' => 5])->save(),
            'stale' => $this->order->fresh()->forceFill(['sales_history' => [['action' => 'اصلاح']]])->save(),
            'row_discount' => $this->order->items->sole()->update(['line_discount_amount' => 1]),
            'customer' => $this->order->forceFill(['customer_id' => null])->save(),
            default => null,
        };
        try {
            $this->finalize();
            $this->fail('Invalid preinvoice was accepted.');
        } catch (ValidationException $e) {
            $this->assertNotEmpty($e->errors());
        }
        $this->assertNothingPosted();
    }

    public function test_failure_on_the_last_cheque_rolls_back_cash_first_cheque_invoice_and_all_credits(): void
    {
        $this->agree(30_000_000, [30, 60]);
        $payments = $this->partialMock(PaymentRegistrationService::class);
        $payments->shouldReceive('registerForInvoice')->twice()->passthru();
        $payments->shouldReceive('registerForInvoice')->once()->andReturnUsing(function () {
            $this->assertSame(2, InvoicePayment::count());
            $this->assertSame(1, Cheque::count());
            $this->assertSame(3, CustomerLedger::count());
            throw new \RuntimeException('payment error');
        });
        try {
            $this->finalize();
            $this->fail('Expected payment error.');
        } catch (\RuntimeException $e) {
            $this->assertSame('payment error', $e->getMessage());
        }
        $this->assertNothingPosted();
        $this->assertNull($this->reservation->fresh()->released_at);
        $this->assertSame('finance', $this->order->fresh()->sales_stage);
    }

    public function test_non_financial_user_cannot_issue_an_invoice(): void
    {
        $this->actor = User::factory()->create();
        try {
            $this->finalize();
            $this->fail('Expected permission error.');
        } catch (HttpException $e) {
            $this->assertSame(403, $e->getStatusCode());
        }
        $this->assertNothingPosted();
    }

    private function assertNothingPosted(): void
    {
        foreach ([Invoice::class, InvoiceItem::class, InvoicePayment::class, Cheque::class, CustomerLedger::class] as $model) {
            $this->assertSame(0, $model::count(), $model);
        }
    }
}
