<?php

namespace Tests\Feature;

use App\Models\{Cheque, Customer, CustomerLedger, Invoice, InvoicePayment, PreinvoiceOrder, ShippingMethod, User};
use App\Services\{CustomerLedgerService, PaymentRegistrationService, ReceivedChequeCollection};
use App\Services\SalesWorkflow\DispatchReview;
use App\Support\{JalaliDate, SalesDocumentTotals};
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Permission\Models\{Permission, Role};
use Tests\TestCase;

require_once __DIR__.'/../Support/LargePayloadFixtures.php';

final class DispatchReviewTest extends TestCase
{
    use RefreshDatabase, VerifiesWarehouseDispatch;

    private User $actor;
    private Invoice $invoice;
    private InvoicePayment $cash;
    private InvoicePayment $cheque;
    private array $payload;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame(':memory:', config('database.connections.sqlite.database'));
        config(['sales_workflow.enabled' => true, 'tracking_sms.enabled' => false]);
        Http::fake();
        $this->actor = User::factory()->create(['is_active'=>true, 'can_access_erp'=>true]);
        $this->actor->assignRole(Role::findOrCreate('admin', 'web'));
        $this->actingAs($this->actor);
        $customer = Customer::factory()->create();
        $order = PreinvoiceOrder::create(['uuid'=>'09240', 'customer_id'=>$customer->id, 'customer_name'=>'آزمایش',
            'customer_mobile'=>'09120000000', 'status'=>PreinvoiceOrder::STATUS_CONVERTED_TO_INVOICE, 'total_price'=>90_000]);
        $this->invoice = Invoice::create(['uuid'=>'09240', 'preinvoice_order_id'=>$order->id, 'customer_id'=>$customer->id,
            'customer_name'=>'آزمایش', 'subtotal'=>90_000, 'total'=>90_000, 'discount_breakdown'=>['grand_total'=>90_000],
            'status'=>Invoice::STATUS_READY_TO_SHIP, 'collected_at'=>now(), 'collected_by'=>$this->actor->id]);
        $row = largePayloadProducts(1)[0];
        $this->invoice->items()->create(['product_id'=>$row['product_id'],'variant_id'=>$row['variant_id'],
            'quantity'=>3, 'price'=>30_000, 'line_total'=>90_000]);
        app(CustomerLedgerService::class)->syncInvoiceDebit($this->invoice);
        $service = app(PaymentRegistrationService::class);
        $this->cash = $service->registerForInvoice($this->invoice, ['method'=>'cash', 'amount'=>20_000], $customer->id, $this->actor->id);
        $date = today()->addDays(30);
        $this->cheque = $service->registerForInvoice($this->invoice, [
            'method'=>'cheque', 'amount'=>60_000, 'due_date'=>$date->toDateString(), 'cheque_number'=>'94815',
            'cheque_bank_name'=>'ملت', 'cheque_status'=>'registered',
        ], $customer->id, $this->actor->id);
        $order->forceFill(['sales_stage'=>'completed', 'sales_terms'=>[
            'shipping_at_dispatch'=>true,
            'plan'=>['total'=>90_000, 'net'=>90_000, 'increase'=>0, 'cash'=>20_000, 'open_account'=>true, 'open_amount'=>10_000,
                'cheques'=>[['amount'=>60_000, 'due_date'=>JalaliDate::date($date)]]],
            'approved_receipts'=>[
                ['id'=>$this->cash->id, 'method'=>'cash', 'amount'=>20_000, 'due_date'=>null],
                ['id'=>$this->cheque->id, 'method'=>'cheque', 'amount'=>60_000, 'due_date'=>$date->toDateString()],
            ],
        ]])->save();
        $this->payload = ['shipping_cost'=>0, 'shipping_method_id'=>ShippingMethod::create(['name'=>'پیک', 'price'=>0])->id];
    }

    private function snapshot(?int $changingDebitId = null): array
    {
        return collect(['warehouse_stocks','customer_ledgers','invoice_payments','invoice_payment_allocations','cheques','invoice_items'])
            ->mapWithKeys(function ($table) use ($changingDebitId) {
                $rows = DB::table($table)->get();
                if ($table === 'customer_ledgers' && $changingDebitId !== null) {
                    $debit = $rows->sole('id', $changingDebitId);
                    unset($debit->amount, $debit->updated_at);
                }
                return [$table=>$rows->toJson()];
            })->all();
    }

    private function ship()
    {
        return $this->postJson(route('warehouse.shipping.ship', $this->invoice->uuid),
            $this->payload + $this->dispatchDetails($this->invoice));
    }

    public function test_dispatcher_returns_ready_invoice_once_with_reason_without_reversing_stock_or_receipts(): void
    {
        $inspect = route('warehouse.shipping.inspect', $this->invoice->uuid);
        $this->get(route('warehouse.shipping.index'))->assertOk()->assertSee($inspect)->assertSee('بررسی و ارسال');
        $page = $this->get($inspect)->assertOk()->assertSee('علت ارجاع')->assertSee('ارجاع به مالی');
        $url = route('warehouse.shipping.return', $this->invoice->uuid);
        $before = $this->snapshot();
        $version = $page->viewData('version');
        $this->postJson($url, ['version'=>$version, 'reason'=>'  '])->assertJsonValidationErrors('reason');
        $args = ['version'=>$version, 'reason'=>'بازبینی بسته‌بندی پیش از خروج'];
        $this->post($url, $args)->assertRedirect(route('warehouse.shipping.index'))->assertSessionHasNoErrors();
        $this->assertSame(Invoice::STATUS_PENDING_COLLECTION, $this->invoice->refresh()->status);
        $this->assertSame($args['reason'], $this->invoice->collection_note);
        $this->assertNull($this->invoice->collected_at);
        $this->assertStringContainsString($args['reason'], $this->invoice->histories()->sole()->description);
        $this->postJson($url, $args)->assertUnprocessable();
        $this->ship()->assertUnprocessable();
        $this->assertSame($before, $this->snapshot());
    }

    public function test_dispatcher_can_hold_a_bounced_cheque_for_finance_without_reposting_the_sale(): void
    {
        $this->cheque->cheque->update(['collection_state'=>'bounced']);
        $this->get(route('warehouse.shipping.inspect', $this->invoice->uuid))->assertOk()
            ->assertSee('ارسال متوقف است')->assertSee('ارجاع به مالی')->assertDontSee('id="dispatch-form"', false);
        $before = $this->snapshot();
        $url = route('warehouse.shipping.review', $this->invoice->uuid);
        $reason = 'برگشت چک پیش از ارسال';
        $args = ['version'=>$this->dispatchVersion($this->invoice), 'reason'=>$reason];
        $this->post($url, $args)->assertRedirect(route('warehouse.shipping.index'))->assertSessionHasNoErrors();
        $this->assertSame(Invoice::STATUS_PENDING_FINANCE_REAPPROVAL, $this->invoice->refresh()->status);
        $this->get(route('warehouse.shipping.index', ['bucket'=>'finance']))->assertOk()
            ->assertViewHas('counts', fn ($counts) => $counts['finance'] === 1 && $counts['ready'] === 0)
            ->assertSee('data-invoice-uuid="09240"', false)->assertDontSee('data-dispatch-inspect', false);
        $review = $this->invoice->preinvoiceOrder->sales_terms['review_request'];
        $this->assertSame('payment', $review['kind']);
        $this->assertSame($reason, $review['reason']);
        $this->assertSame(90_000, $review['total']);
        $this->assertSame(10_000, $review['open_amount']);
        $this->get(route('invoices.show', $this->invoice->uuid))->assertOk()
            ->assertSee(route('finance.invoices.discrepancy', $this->invoice->uuid))
            ->assertDontSee(route('finance.invoices.reapprove', $this->invoice->uuid))
            ->assertDontSee('سررسید و مبالغ توافق‌شده');
        $this->postJson($url, $args)->assertUnprocessable();
        $this->ship()->assertUnprocessable();
        $this->assertSame($before, $this->snapshot());
    }

    public function test_collect_charges_the_original_invoice_debit_once_without_changing_the_payment_agreement(): void
    {
        $method = ShippingMethod::create(['name'=>'داخل استان (پس‌کرایه)', 'price'=>700_000]);
        $customer = $this->invoice->customer;
        $customer->update(['address'=>'نشانی پرونده']);
        $debit = app(CustomerLedgerService::class)->invoiceDebits($this->invoice)->sole();
        $debit->update(['note'=>'یادداشت مالی هنگام صدور']);
        $before = $this->snapshot($debit->id);
        $terms = $this->invoice->preinvoiceOrder->sales_terms;
        $balance = $customer->fresh()->balance;
        $uuid = $this->invoice->uuid;
        $view = $this->get(route('warehouse.shipping.inspect', $uuid))->assertOk()
            ->assertSee('نشانی پرونده')->assertSee('data-type="collect"', false)->assertSee('تأیید مالی');
        $post = [
            'version'=>$view->viewData('version'), 'shipping_method_id'=>$method->id,
            'shipping_cost'=>'۸۰۰٬۰۰۰', 'packages'=>'۲', 'tracking_code'=>'۰۰۱۲۸',
            'address'=>'گرگان، کوچه نمونه', 'address_confirmed'=>'1', 'dispatch_type'=>'prepaid',
        ];
        $url = route('warehouse.shipping.ship', $uuid);
        $receiptUrl = route('warehouse.shipping.receipt', $uuid);
        $this->post($url, $post)->assertRedirect($receiptUrl)->assertSessionHasNoErrors();
        $this->postJson($url, $post)->assertUnprocessable();
        $this->assertSame($before, $this->snapshot($debit->id));
        $this->assertSame(890_000, (int) $debit->fresh()->amount);
        $this->assertSame($balance + 800_000, $customer->fresh()->balance);
        $invoice = $this->invoice->fresh();
        $this->assertSame([890_000, 800_000, 800_000, 0], [(int)$invoice->total, (int)$invoice->shipping_price,
            $invoice->dispatchFreightAmount(), (int)$invoice->shipping_cost]);
        $this->assertSame(810_000, $invoice->remaining_amount);
        $this->assertSame(800_000, $invoice->discount_breakdown['shipping']);
        $this->assertSame([], SalesDocumentTotals::integrityIssues($invoice));
        $this->assertSame($terms, $invoice->preinvoiceOrder->sales_terms);
        $this->assertSame(90_000, (int) $invoice->preinvoiceOrder->total_price);
        $this->assertSame('نشانی پرونده', $customer->fresh()->address);
        $this->assertDatabaseCount('dispatch_receipts', 1);
        $this->assertDatabaseHas('dispatch_receipts', ['invoice_id'=>$invoice->id, 'method_type'=>'collect',
            'freight'=>800_000, 'charged'=>800_000, 'tracking_code'=>'00128', 'packages'=>2, 'address_source'=>'manual']);
        $method->update(['name'=>'نام جدید']);
        $customer->update(['address'=>'نشانی بعدی']);
        $customerPrint = route('warehouse.shipping.sheet', $uuid);
        $this->get($receiptUrl)->assertOk()->assertSee($customerPrint)->assertDontSee('چاپ انبار')->assertSee('چاپ رسید')->assertSee('پس‌کرایه')->assertSee('۸۰۰٬۰۰۰')->assertSee('۰۰۱۲۸')
            ->assertSee('داخل استان')->assertSee('گرگان، کوچه نمونه')->assertDontSee('نشانی بعدی')->assertDontSee('نام جدید')
            ->assertSee('به مبلغ فاکتور و بدهی مشتری اضافه شد')->assertDontSee('پرداخت به باربری با گیرنده است')
            ->assertDontSee('مبلغی به فاکتور اضافه نشد');
        $this->get(route('warehouse.shipping.sheet', ['invoice'=>$uuid, 'mode'=>'warehouse']))->assertOk()
            ->assertSee('گرگان، کوچه نمونه')->assertSee('ریال')->assertSee('۸۰۰٬۰۰۰')->assertDontSee('نسخه انبار');
        $this->get($customerPrint)->assertOk()->assertSee('گرگان، کوچه نمونه')->assertDontSee('نشانی بعدی')
            ->assertSee('مبلغ نهایی فاکتور')->assertSee('۸۹۰٬۰۰۰')->assertSee('۸۰۰٬۰۰۰')
            ->assertSee('مانده بدهکاری مشتری')->assertSee('۸۱۰٬۰۰۰');
        $doc = app(\App\Services\SalesPrintDocumentService::class)->invoiceData($invoice, 'customer');
        $this->assertSame(800_000, $doc['shipping']['cost']);
        $this->assertSame(890_000, $doc['totals']['total']);
        $this->assertSame(810_000, $doc['totals']['remaining']);
        $this->assertSame($terms['plan'], $doc['workflow']['plan']);
        $this->assertSame('گرگان، کوچه نمونه', $doc['customer']['address']);
        foreach (['today','archive'] as $bucket) {
            $this->get(route('warehouse.shipping.index', ['bucket'=>$bucket, 'q'=>'۰۰۱۲۸']))->assertOk()
                ->assertSee($customerPrint.'?bucket='.$bucket)
                ->assertSee('data-invoice-uuid="09240"', false)->assertSee('۰۰۱۲۸')->assertDontSee('نشانی بعدی');
        }
        $this->get(route('warehouse.shipping.index'))->assertOk()->assertDontSee('data-invoice-uuid="09240"', false);
    }

    public static function unchargedFreightCases(): array
    {
        return [
            'prepaid' => ['prepaid', 800_000],
            'pickup with packaging cost' => ['pickup', 800_000],
            'free collect' => ['collect', 0],
        ];
    }

    #[DataProvider('unchargedFreightCases')]
    public function test_freight_with_no_customer_share_only_records_the_actual_cost(string $type, int $cost): void
    {
        $method = ShippingMethod::create(['name'=>'روش نمونه', 'dispatch_type'=>$type, 'price'=>50_000]);
        $this->payload = ['shipping_cost'=>$cost, 'shipping_method_id'=>$method->id, 'dispatch_type'=>'collect'];
        $before = $this->snapshot();
        $balance = $this->invoice->customer->balance;
        $terms = $this->invoice->preinvoiceOrder->sales_terms;
        $this->ship()->assertRedirect(route('warehouse.shipping.receipt', $this->invoice->uuid));
        $invoice = $this->invoice->fresh();
        $this->assertSame(Invoice::STATUS_SHIPPED, $invoice->status);
        $this->assertSame(90_000, (int) $invoice->total);
        $this->assertSame(0, (int) $invoice->shipping_price);
        $this->assertSame(10_000, $invoice->remaining_amount);
        $this->assertSame($balance, $invoice->customer->balance);
        $this->assertSame($terms, $invoice->preinvoiceOrder->sales_terms);
        $this->assertSame($before, $this->snapshot());
        $this->assertDatabaseHas('dispatch_receipts', [
            'invoice_id'=>$invoice->id, 'method_type'=>$type, 'freight'=>$cost, 'charged'=>0,
        ]);
        $receipt = $this->get(route('warehouse.shipping.receipt', $invoice->uuid))->assertOk()
            ->assertDontSee('به مبلغ فاکتور و بدهی مشتری اضافه شد');
        if ($cost > 0) $receipt->assertSee('هزینه با شرکت است')->assertSee('۸۰۰٬۰۰۰');
        $this->get(route('warehouse.shipping.customer-print', $invoice->uuid))->assertOk()
            ->assertSee('۹۰٬۰۰۰')->assertDontSee('۸۰۰٬۰۰۰');
    }

    public function test_historical_collect_receipt_without_a_charge_is_not_relabelled_or_repriced(): void
    {
        $sentAt = now()->subDays(10);
        $this->invoice->update(['status'=>Invoice::STATUS_SHIPPED, 'shipped_at'=>$sentAt, 'shipped_by'=>$this->actor->id]);
        $this->invoice->dispatchReceipt()->create([
            'method_name'=>'باربری قدیمی', 'method_type'=>'collect', 'freight'=>800_000, 'charged'=>0,
            'packages'=>1, 'address_source'=>'manual', 'address'=>'گرگان', 'operator_id'=>$this->actor->id,
            'operator_name'=>$this->actor->name, 'dispatched_at'=>$sentAt,
        ]);
        $before = $this->snapshot();
        $this->get(route('warehouse.shipping.receipt', $this->invoice->uuid))->assertOk()
            ->assertSee('باربری قدیمی')->assertSee('۸۰۰٬۰۰۰')->assertSee('مبلغی به فاکتور اضافه نشد');
        $this->get(route('warehouse.shipping.customer-print', $this->invoice->uuid))->assertOk()
            ->assertSee('۹۰٬۰۰۰')->assertDontSee('۸۰۰٬۰۰۰');
        $this->assertSame(90_000, (int) $this->invoice->fresh()->total);
        $this->assertSame(0, $this->invoice->dispatchReceipt->charged);
        $this->assertSame($before, $this->snapshot());
    }

    public static function legacyFreightCases(): array
    {
        return ['prepaid' => ['prepaid', 800_000, 0], 'collect' => ['collect', 0, 800_000]];
    }

    #[DataProvider('legacyFreightCases')]
    public function test_legacy_dispatch_with_an_existing_customer_charges_only_collect(string $type, int $legacyCost, int $charged): void
    {
        $this->invoice->preinvoiceOrder->forceFill(['sales_stage'=>null, 'sales_terms'=>null])->save();
        $this->assertFalse($this->invoice->refresh()->hasApprovedSalesTerms());
        $debit = app(CustomerLedgerService::class)->invoiceDebits($this->invoice)->sole();
        $before = $this->snapshot($charged ? $debit->id : null);
        $balance = $this->invoice->customer->balance;
        $method = ShippingMethod::create(['name'=>'باربری', 'dispatch_type'=>$type, 'price'=>800_000]);
        $this->payload = ['shipping_cost'=>800_000, 'shipping_method_id'=>$method->id];
        $this->ship()->assertSessionHasNoErrors()->assertRedirect(route('warehouse.shipping.receipt', $this->invoice->uuid));
        $this->assertSame(Invoice::STATUS_SHIPPED, $this->invoice->refresh()->status);
        $this->assertSame($legacyCost, (int) $this->invoice->shipping_cost);
        $this->assertSame($charged, (int) $this->invoice->shipping_price);
        $this->assertSame(90_000 + $charged, (int) $this->invoice->total);
        $this->assertSame(90_000 + $charged, (int) $debit->fresh()->amount);
        $this->assertSame($balance + $charged, $this->invoice->customer->balance);
        $this->assertSame($before, $this->snapshot($charged ? $debit->id : null));
        $this->assertDatabaseHas('dispatch_receipts', [
            'invoice_id'=>$this->invoice->id, 'method_type'=>$type, 'freight'=>800_000, 'charged'=>$charged,
        ]);
    }

    public function test_cancel_and_restore_keep_a_single_collect_charge_and_the_original_receipts(): void
    {
        $method = ShippingMethod::create(['name'=>'پس‌کرایه', 'price'=>10_000]);
        $this->payload = ['shipping_cost'=>10_000, 'shipping_method_id'=>$method->id];
        $this->ship()->assertRedirect(route('warehouse.shipping.receipt', $this->invoice->uuid));
        $invoice = $this->invoice->refresh();
        $balance = $invoice->customer->balance;
        $before = $this->snapshot();
        $receiptId = $invoice->dispatchReceipt->id;
        $sales = app(\App\Services\SalesHavalehService::class);
        $sales->cancelAndRestore($invoice, 'آزمون لغو', $this->actor->id);
        $this->assertSame($balance - 100_000, $invoice->customer->fresh()->balance);
        $restored = $sales->undoCancelAndReserve($invoice, 'آزمون بازگردانی', $this->actor->id);
        $this->assertSame(Invoice::STATUS_SHIPPED, $restored->status);
        $this->assertSame($balance, $restored->customer->balance);
        $this->assertSame(20_000, $restored->remaining_amount);
        $this->assertSame($receiptId, $restored->dispatchReceipt->id);
        $this->assertSame(10_000, $restored->dispatchReceipt->charged);
        $this->assertSame($before, $this->snapshot());
        $this->ship()->assertUnprocessable();
        $this->assertDatabaseCount('dispatch_receipts', 1);
    }

    public function test_failed_receipt_insert_rolls_back_collect_charge_and_shipping_status(): void
    {
        $method = ShippingMethod::create(['name'=>'پس‌کرایه', 'price'=>800_000]);
        $this->payload = ['shipping_cost'=>800_000, 'shipping_method_id'=>$method->id];
        $before = $this->snapshot();
        $invoiceBefore = $this->invoice->fresh()->getAttributes();
        DB::statement("CREATE TEMP TRIGGER fail_dispatch_receipt BEFORE INSERT ON dispatch_receipts
            BEGIN SELECT RAISE(ABORT, 'dispatch receipt failure'); END");
        try {
            $this->withoutExceptionHandling();
            $this->ship();
            $this->fail('Expected the simulated receipt insert to fail.');
        } catch (QueryException $e) {
            $this->assertStringContainsString('dispatch receipt failure', $e->getMessage());
        } finally {
            DB::statement('DROP TRIGGER fail_dispatch_receipt');
        }
        $this->assertSame($invoiceBefore, $this->invoice->fresh()->getAttributes());
        $this->assertSame($before, $this->snapshot());
        $this->assertDatabaseCount('dispatch_receipts', 0);
    }

    public static function unsafeCollectCases(): array
    {
        return [
            'no customer account' => [['customer_id'=>null]],
            'website settlement' => [['external_order_id'=>214, 'stock_deduction_status'=>Invoice::STOCK_DEDUCTED]],
            'existing freight already billed' => [['shipping_price'=>2_000, 'total'=>92_000,
                'discount_breakdown'=>['shipping'=>2_000, 'grand_total'=>92_000]]],
        ];
    }

    #[DataProvider('unsafeCollectCases')]
    public function test_unsafe_legacy_collect_is_blocked_without_mutating_the_invoice_or_account(array $attributes): void
    {
        $this->invoice->preinvoiceOrder->forceFill(['sales_stage'=>null, 'sales_terms'=>null])->save();
        $this->invoice->forceFill($attributes)->save();
        if (isset($attributes['shipping_price'])) app(CustomerLedgerService::class)->syncInvoiceDebit($this->invoice);
        $method = ShippingMethod::create(['name'=>'پس‌کرایه', 'price'=>10_000]);
        $preview = $this->get(route('warehouse.shipping.inspect', $this->invoice->uuid))->assertOk();
        $this->assertNotEmpty($preview->viewData('collectWarning'));
        $this->assertNull($preview->viewData('dispatchWarning'));
        $this->payload = ['shipping_cost'=>10_000, 'shipping_method_id'=>$method->id];
        $before = $this->snapshot();
        $invoiceBefore = $this->invoice->fresh()->getAttributes();
        $this->ship()->assertUnprocessable()->assertJsonValidationErrors('shipping_cost');
        $this->assertSame($invoiceBefore, $this->invoice->fresh()->getAttributes());
        $this->assertSame($before, $this->snapshot());
        $this->assertDatabaseCount('dispatch_receipts', 0);
    }

    public function test_approved_older_sale_with_no_agreed_freight_keeps_its_payment_plan_on_collect(): void
    {
        $order = $this->invoice->preinvoiceOrder;
        $terms = $order->sales_terms;
        unset($terms['shipping_at_dispatch']);
        $order->forceFill(['sales_terms'=>$terms])->save();
        $method = ShippingMethod::create(['name'=>'پس‌کرایه', 'price'=>10_000]);
        $this->payload = ['shipping_cost'=>10_000, 'shipping_method_id'=>$method->id];
        $this->ship()->assertRedirect(route('warehouse.shipping.receipt', $this->invoice->uuid));
        $invoice = $this->invoice->fresh();
        $this->assertSame(10_000, $invoice->dispatchFreightAmount());
        $this->assertSame(100_000, (int) $invoice->total);
        $this->assertSame($terms, $invoice->preinvoiceOrder->sales_terms);
        $copy = $this->get(route('warehouse.shipping.customer-print', $invoice->uuid))->assertOk()->viewData('printData');
        $this->assertSame($terms['plan'], $copy['workflow']['plan']);
        $this->assertSame(100_000, $copy['totals']['total']);
    }

    public function test_collect_freight_does_not_skip_checking_for_changed_receipts_or_changed_ledger(): void
    {
        $method = ShippingMethod::create(['name'=>'باربری', 'dispatch_type'=>'collect', 'price'=>0]);
        $this->payload = ['shipping_cost'=>900_000, 'shipping_method_id'=>$method->id];
        $this->cheque->cheque->update(['collection_state'=>'bounced']);
        $this->ship()->assertJsonValidationErrors('receipts');
        $this->cheque->cheque->update(['collection_state'=>'in_hand']);
        CustomerLedger::where('type','debit')->update(['amount'=>91_000]);
        $this->ship()->assertJsonValidationErrors('shipping_cost');
        $this->assertDatabaseCount('dispatch_receipts', 0);
        $this->assertSame(Invoice::STATUS_READY_TO_SHIP, $this->invoice->fresh()->status);
    }

    public function test_blank_fee_unconfirmed_destination_bad_package_count_and_missing_version_cannot_ship(): void
    {
        $uuid = $this->invoice->uuid;
        $url = route('warehouse.shipping.ship', $uuid);
        $before = $this->snapshot();
        $valid = $this->payload + $this->dispatchDetails($this->invoice);
        foreach (['address'=>' ', 'address_confirmed'=>false, 'shipping_cost'=>'', 'version'=>null,
            'packages'=>'۰', 'tracking_code'=>str_repeat('1',101)] as $key=>$invalid) {
            $this->postJson($url, [$key=>$invalid] + $valid)->assertJsonValidationErrors($key);
        }
        $this->get(route('warehouse.shipping.receipt', $uuid))->assertNotFound();
        $this->assertSame($before, $this->snapshot());
        $this->assertDatabaseCount('dispatch_receipts', 0);
        $pickup = ShippingMethod::create(['name'=>'تحویل حضوری', 'price'=>0]);
        $this->post($url, ['version'=>$this->dispatchVersion($this->invoice), 'shipping_method_id'=>$pickup->id,
            'shipping_cost'=>'۰', 'packages'=>1])->assertSessionHasNoErrors()->assertRedirect(route('warehouse.shipping.receipt',$uuid));
        $this->assertDatabaseHas('dispatch_receipts', ['invoice_id'=>$this->invoice->id, 'method_type'=>'pickup', 'address'=>null]);
    }

    public function test_round_trip_or_method_change_invalidates_both_dispatch_and_referral_forms(): void
    {
        $this->freezeTime();
        $uuid = $this->invoice->uuid;
        $post = $this->payload + $this->dispatchDetails($this->invoice) + ['reason'=>'بررسی مجدد'];
        $return = route('warehouse.shipping.return', $uuid);
        $this->post($return, $post)->assertSessionHasNoErrors();
        $this->invoice->refresh()->forceFill(['status'=>Invoice::STATUS_READY_TO_SHIP, 'collection_note'=>null,
            'collected_at'=>now(), 'collected_by'=>$this->actor->id])->save();
        foreach (['ship','return','review'] as $action) {
            $this->postJson(route('warehouse.shipping.'.$action, $uuid), $post)->assertJsonValidationErrors('version');
        }
        $post['version'] = $this->dispatchVersion($this->invoice);
        ShippingMethod::findOrFail($post['shipping_method_id'])->update(['dispatch_type'=>'collect']);
        $this->postJson(route('warehouse.shipping.ship', $uuid), $post)->assertJsonValidationErrors('version');
        $this->assertDatabaseCount('dispatch_receipts', 0);
    }

    public function test_dispatcher_can_only_print_the_customer_copy_without_general_invoice_access_or_financial_changes(): void
    {
        $dispatcher = User::factory()->create(['is_active'=>true, 'can_access_erp'=>true]);
        $dispatcher->givePermissionTo(Permission::where('key', 'page.warehouse.shipping')->firstOrFail());
        $uuid = $this->invoice->uuid;
        $context = ['q'=>$uuid];
        $params = ['invoice'=>$uuid] + $context;
        $queue = route('warehouse.shipping.index', $context);
        $customer = route('warehouse.shipping.customer-print', $params);
        $sheet = route('warehouse.shipping.sheet', $params);
        $this->actingAs($dispatcher);
        $before = $this->snapshot();
        $this->get($queue)->assertOk()->assertSee($sheet)->assertSee('چاپ نسخه مشتری')->assertDontSee('چاپ انبار');
        $this->get(route('warehouse.shipping.inspect', $params))->assertOk()
            ->assertSee($sheet)->assertSee('چاپ نسخه مشتری')->assertDontSee('چاپ انبار');
        $this->get($customer)->assertOk()->assertViewIs('prints.invoice')->assertSee('چاپ نسخه مشتری')->assertDontSee('نسخه انبار');
        $copy = $this->get($sheet)->assertOk()->assertViewIs('prints.invoice')
            ->assertSee($queue)->assertSee('چاپ نسخه مشتری')->assertDontSee('نسخه انبار')->assertDontSee('?mode=warehouse')
            ->assertSee('مبلغ نهایی فاکتور')->assertSee('۹۰٬۰۰۰')->assertSee('ریال');
        $this->assertTrue($copy->headers->hasCacheControlDirective('no-store'));
        $this->assertSame('customer', $copy->viewData('printData')['mode']);
        $this->getJson(route('invoices.print', $uuid))->assertForbidden();
        config(['sales_workflow.separate_queues'=>true, 'sales_workflow.queue_assignments'=>[],
            'sales_workflow.queue_supervisors'=>[]]);
        $this->get($customer)->assertOk();
        $this->get($sheet)->assertOk();
        $this->actingAs($this->actor)->getJson($customer)->assertForbidden();
        $this->getJson($sheet)->assertForbidden();
        $this->assertSame($before, $this->snapshot());
        $this->assertSame(Invoice::STATUS_READY_TO_SHIP, $this->invoice->fresh()->status);
    }

    public function test_customer_print_is_not_available_for_orders_outside_dispatch(): void
    {
        $url = route('warehouse.shipping.customer-print', $this->invoice->uuid);
        foreach ([
            [Invoice::STATUS_PENDING_COLLECTION, null, null],
            [Invoice::STATUS_PENDING_FINANCE_REAPPROVAL, null, null],
            [Invoice::STATUS_READY_TO_SHIP, null, now()],
            [Invoice::STATUS_READY_TO_SHIP, now(), null],
            [Invoice::STATUS_SHIPPED, null, null],
            [Invoice::STATUS_SHIPPED, now(), now()],
        ] as [$status, $shipped, $cancelled]) {
            $this->invoice->forceFill(['status'=>$status, 'shipped_at'=>$shipped, 'cancelled_at'=>$cancelled])->saveQuietly();
            $this->get($url)->assertNotFound();
            $this->get(route('warehouse.shipping.sheet', $this->invoice->uuid))->assertNotFound();
        }
    }

    public function test_warehouse_endpoints_require_shipping_access_and_names_support_existing_variants(): void
    {
        foreach (['پس كرايه', 'داخل شهر (پس‌کرایه)', 'پسکرایه', 'پَس کرایه'] as $label) {
            $this->assertSame('collect', (new ShippingMethod(['name'=>$label]))->dispatchType(), $label);
        }
        $this->actingAs(User::factory()->create(['is_active'=>true,'can_access_erp'=>true]));
        foreach (['inspect','sheet','customer-print','receipt'] as $action) {
            $this->getJson(route('warehouse.shipping.'.$action, $this->invoice->uuid))->assertForbidden();
        }
    }

    public function test_legacy_delivery_and_havaleh_actions_cannot_bypass_finance_or_dispatch(): void
    {
        $this->cheque->cheque->update(['collection_state'=>'bounced']);
        $before = $this->snapshot();
        $payload = ['status'=>'shipped', 'items'=>[[
            'id'=>$this->invoice->items()->sole()->id, 'quantity'=>2, 'price'=>29_000,
        ]]];
        $this->get(route('vouchers.sale-delivery.edit', $this->invoice->uuid))->assertStatus(409);
        $this->putJson(route('vouchers.sale-delivery.update', $this->invoice->uuid), $payload)->assertStatus(409);
        $this->patchJson(route('sales-havaleh.status', $this->invoice), $payload)->assertStatus(409);
        $this->putJson(route('sales-havaleh.update', $this->invoice), $payload)->assertStatus(409);
        $this->assertSame(Invoice::STATUS_READY_TO_SHIP, $this->invoice->refresh()->status);
        $this->assertSame($before, $this->snapshot());
    }

    public function test_other_staff_cannot_refer_a_ready_invoice(): void
    {
        $this->actingAs(User::factory()->create(['is_active'=>true, 'can_access_erp'=>true]));
        foreach (['return', 'review'] as $action) {
            $this->postJson(route('warehouse.shipping.'.$action, $this->invoice->uuid),
                ['version'=>$this->dispatchVersion($this->invoice), 'reason'=>'تست ارجاع'])->assertForbidden();
        }
        $this->assertSame(Invoice::STATUS_READY_TO_SHIP, $this->invoice->refresh()->status);
    }

    public static function mismatches(): array
    {
        return [['cash_removed'], ['cash_reduced'], ['bounced'], ['changed_due_date'], ['missing_cheque'], ['missing_credit'], ['missing_debit']];
    }

    #[DataProvider('mismatches')]
    public function test_dispatch_blocks_a_changed_receipt_even_if_freight_is_zero(string $case): void
    {
        $cashCredit = CustomerLedger::where('reference_type', InvoicePayment::class)->where('reference_id', $this->cash->id);
        switch ($case) {
            case 'cash_removed':
                $cashCredit->delete();
                $this->cash->delete();
                app(PaymentRegistrationService::class)->registerForInvoice($this->invoice,
                    ['method'=>'cash', 'amount'=>20_000], $this->invoice->customer_id, $this->actor->id);
                break;
            case 'cash_reduced':
                $this->cash->update(['amount'=>19_999]);
                $cashCredit->update(['amount'=>19_999]);
                break;
            case 'bounced': $this->cheque->cheque->update(['collection_state'=>'bounced']); break;
            case 'changed_due_date': $this->cheque->cheque->update(['due_date'=>today()->addDays(31)]); break;
            case 'missing_cheque': $this->cheque->cheque->delete(); break;
            case 'missing_credit': $cashCredit->delete(); break;
            case 'missing_debit': CustomerLedger::where('type', 'debit')->delete(); break;
        }
        $before = $this->snapshot();
        $this->ship()->assertUnprocessable()->assertJsonValidationErrors($case === 'missing_debit' ? 'shipping_cost' : 'receipts');
        $this->assertSame(Invoice::STATUS_READY_TO_SHIP, $this->invoice->refresh()->status);
        $this->assertNull($this->invoice->shipped_at);
        $this->assertSame($before, $this->snapshot());
    }

    public function test_approved_shared_receipt_and_extra_payment_do_not_block_dispatch(): void
    {
        $this->cash->update(['invoice_id'=>null, 'amount'=>45_000]);
        $this->cash->allocatedInvoices()->attach($this->invoice->id, ['amount'=>20_000]);
        CustomerLedger::where('reference_type', InvoicePayment::class)->where('reference_id', $this->cash->id)->update(['amount'=>45_000]);
        app(PaymentRegistrationService::class)->registerForInvoice($this->invoice, ['method'=>'cash', 'amount'=>15_000],
            $this->invoice->customer_id, $this->actor->id);
        $before = $this->snapshot();
        $this->ship()->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame($before, $this->snapshot());
        $this->assertSame(Invoice::STATUS_SHIPPED, $this->invoice->refresh()->status);
    }

    public function test_a_prior_receipt_already_replaced_on_the_approved_date_is_accepted(): void
    {
        $original = $this->cheque->cheque;
        $original->update(['collection_state'=>'bounced', 'collection_date'=>today()]);
        $due = today()->addDays(38);
        $this->postJson(route('finance.cheques.resolution', $original), [
            'kind'=>'replace', 'date'=>JalaliDate::date(today()), 'note'=>'تعویض پیش از ارجاع', 'confirmed'=>1,
            'version'=>ReceivedChequeCollection::version($original->fresh()),
            'number'=>'36596', 'bank'=>'ملی', 'due_date'=>JalaliDate::date($due),
        ])->assertOk();
        $this->cheque->update(['invoice_id'=>null]);
        $this->cheque->allocatedInvoices()->attach($this->invoice->id, ['amount'=>60_000]);
        $order = $this->invoice->preinvoiceOrder;
        $terms = $order->sales_terms;
        $terms['approved_receipts'][1]['due_date'] = $due->toDateString();
        $terms['plan']['cheques'][0]['due_date'] = JalaliDate::date($due);
        $order->forceFill(['sales_terms'=>$terms])->save();
        $this->ship()->assertSessionHasNoErrors()->assertRedirect();
        $this->assertSame(Invoice::STATUS_SHIPPED, $this->invoice->refresh()->status);
    }

    public function test_valid_split_resolution_can_ship_without_repricing_or_recounting_the_original(): void
    {
        $original = $this->cheque->cheque;
        $original->update(['collection_state'=>'bounced', 'collection_date'=>today()]);
        $this->postJson(route('finance.cheques.resolution', $original), [
            'kind'=>'split', 'date'=>JalaliDate::date(today()), 'note'=>'وصول بخشی', 'confirmed'=>1,
            'version'=>ReceivedChequeCollection::version($original->fresh()), 'cash_amount'=>10_000, 'cash_reference'=>'101',
            'replacements'=>[['number'=>'36596', 'bank'=>'ملی', 'amount'=>50_000, 'due_date'=>JalaliDate::date(today()->addDays(38))]],
        ])->assertOk();
        $child = Cheque::where('id', '!=', $original->id)->sole();
        $child->update(['collection_state'=>'bounced']);
        $this->ship()->assertJsonValidationErrors('receipts');
        $this->postJson(route('finance.cheques.resolution', $child), [
            'kind'=>'cash', 'date'=>JalaliDate::date(today()), 'note'=>'تسویه نقدی', 'confirmed'=>1,
            'version'=>ReceivedChequeCollection::version($child->fresh()), 'cash_reference'=>'102',
        ])->assertOk();
        $before = $this->snapshot();
        $this->ship()->assertSessionHasNoErrors()->assertRedirect();
        $this->assertSame($before, $this->snapshot());
    }

    public function test_reapproval_supersedes_the_original_schedule_without_disclosing_receipts_to_warehouse_only_staff(): void
    {
        $order = $this->invoice->preinvoiceOrder;
        $terms = $order->sales_terms;
        $terms['plan']['net'] = 90_000;
        $terms['dispatch_adjustment'] = ['total'=>90_000, 'increase'=>0, 'net'=>90_000, 'open_amount'=>10_000];
        $order->forceFill(['sales_terms'=>$terms])->save();
        $url = route('invoices.show', $this->invoice->uuid);
        $this->get($url)->assertOk()->assertSee('آخرین تأیید مالی')->assertSee('حساب‌باز مصوب ۱۰٬۰۰۰ ریال')
            ->assertDontSee('سررسید و مبالغ توافق‌شده')->assertDontSee('توافق اولیه با مبالغ فعلی');
        $warehouse = User::factory()->create(['is_active'=>true, 'can_access_erp'=>true]);
        $permission = Permission::where('key', 'page.warehouse.issues')->firstOrFail();
        $warehouse->assignRole(Role::findOrCreate('warehouse', 'web')->givePermissionTo($permission));
        $this->actingAs($warehouse)->get($url)->assertOk()->assertSee('خلاصه فاکتور')
            ->assertDontSee('آخرین تأیید مالی')->assertDontSee('حساب‌باز مصوب')->assertDontSee('فروش حساب‌باز')
            ->assertDontSee('دریافت‌های ثبت‌شده برای فاکتور')->assertDontSee('جزئیات چک');
    }

    public function test_reconciled_correction_with_an_excess_payment_honours_the_revised_total(): void
    {
        $order = $this->invoice->preinvoiceOrder;
        $this->invoice->items()->update(['quantity'=>2, 'line_total'=>60_000]);
        $this->invoice->update(['total'=>60_000, 'subtotal'=>60_000, 'discount_breakdown'=>['grand_total'=>60_000]]);
        app(CustomerLedgerService::class)->syncInvoiceDebit($this->invoice);
        $terms = $order->sales_terms;
        $terms['dispatch_adjustment'] = ['total'=>60_000, 'increase'=>0, 'net'=>60_000, 'open_amount'=>0];
        $terms['approved_receipts'] = app(DispatchReview::class)->reconciledReceipts($this->invoice, 60_000);
        $order->forceFill(['sales_terms'=>$terms])->save();
        $this->payload['shipping_cost'] = 1_000;
        $before = $this->snapshot();
        $balance = $this->invoice->customer->balance;
        $this->ship()->assertSessionHasNoErrors()->assertRedirect();
        $this->assertSame(60_000, (int) $this->invoice->refresh()->total);
        $this->assertSame($balance, $this->invoice->customer->balance);
        $this->assertSame($before, $this->snapshot());
        $this->assertDatabaseHas('dispatch_receipts', ['invoice_id'=>$this->invoice->id, 'method_type'=>'prepaid',
            'freight'=>1_000, 'charged'=>0]);
        $this->assertSame(80_000, (int) $this->invoice->payments()->sum('amount'));
        $this->get(route('invoices.show', $this->invoice->uuid))->assertOk()->assertSee('مبلغ مصوب ۶۰٬۰۰۰ ریال')
            ->assertSee('حساب‌باز مصوب ۰ ریال')->assertSee('مازاد پرداخت فاکتور')->assertDontSee('توافق اولیه با مبالغ فعلی');
    }
}
