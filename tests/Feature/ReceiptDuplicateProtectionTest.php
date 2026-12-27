<?php

namespace Tests\Feature;

use App\Models\{Cheque, Customer, CustomerLedger, Invoice, InvoicePayment, PreinvoiceOrder, User};
use App\Services\PaymentRegistrationService;
use App\Support\FinanceDocumentVersion;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

require_once __DIR__.'/../Support/LargePayloadFixtures.php';

final class ReceiptDuplicateProtectionTest extends TestCase
{
    use RefreshDatabase;

    private Customer $customer;
    private PaymentRegistrationService $payments;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame(':memory:', config('database.connections.sqlite.database'));
        Http::fake();
        config(['sales_workflow.enabled' => false, 'tracking_sms.enabled' => false]);
        $actor = User::factory()->create(['is_active'=>true, 'can_access_erp'=>true, 'is_seller'=>true]);
        $actor->assignRole(Role::findOrCreate('Admin', 'web'));
        $this->actingAs($actor);
        $this->customer = Customer::factory()->create(['opening_balance'=>0]);
        $this->payments = app(PaymentRegistrationService::class);
    }

    private function invoice(): Invoice
    {
        return Invoice::create([
            'uuid'=>(string) Str::uuid(), 'customer_id'=>$this->customer->id,
            'customer_name'=>'نمونه', 'total'=>10_000, 'status'=>Invoice::STATUS_PENDING_COLLECTION,
        ]);
    }

    private function cheque(): array
    {
        return [
            'method'=>'cheque', 'amount'=>3000, 'cheque_number'=>'۰۰۱ ٢٣',
            'cheque_bank_name'=>'ملي', 'cheque_account_number'=>'۰۰۴٢',
            'due_date'=>'2027-01-20', 'received_at'=>'2026-12-01',
        ];
    }

    public function test_duplicate_reference_from_a_different_invoice_and_a_new_token_cannot_credit_twice(): void
    {
        $a = $this->invoice();
        $b = $this->invoice();
        $this->postJson(route('account-statements.payments.store', $this->customer), [
            'method'=>'cash', 'amount'=>3000, 'tracking_number'=>'Ref-۰۰۱ ٢٣', 'receipt_token'=>(string) Str::uuid(),
            'allocation_mode'=>'manual', 'allocations'=>[$a->id=>1000, $b->id=>2000],
        ])->assertRedirect();
        $payment = InvoicePayment::sole();
        $before = CustomerLedger::sole()->toArray();
        $this->postJson(route('invoices.payments.store', $b->uuid), [
            'method'=>'cash', 'amount'=>'۳٬۰۰۰', 'payment_identifier'=>" ref-00\u{200c}123 ",
            'receipt_token'=>(string) Str::uuid(),
        ])->assertJsonValidationErrors('tracking_number');
        $this->assertSame($before, CustomerLedger::sole()->toArray());
        $this->assertSame([$a->id=>1000, $b->id=>2000], $payment->fresh()->shares());
        $this->assertDatabaseCount('invoice_payments', 1);
    }

    public function test_cash_without_a_reference_and_distinct_amounts_customers_and_leading_zeroes_are_allowed(): void
    {
        $invoice = $this->invoice();
        foreach ([null, ' ', '۰۰۱۲۳', '123'] as $reference) {
            $this->payments->registerForInvoice($invoice, ['method'=>'cash','amount'=>3000,'payment_identifier'=>$reference]);
        }
        $this->payments->registerForInvoice($invoice, ['method'=>'cash','amount'=>3001,'payment_identifier'=>'00123']);
        $this->payments->registerForInvoice(null, ['method'=>'cash','amount'=>3000,'payment_identifier'=>'00123'], Customer::factory()->create()->id);
        $this->assertDatabaseCount('invoice_payments', 6);
        $this->assertDatabaseCount('customer_ledgers', 6);
    }

    public function test_edit_may_keep_its_own_reference_but_may_not_copy_another_slip(): void
    {
        $this->payments->registerForInvoice($this->invoice(), ['method'=>'cash','amount'=>3000,'payment_identifier'=>'REF۱۲۳']);
        $payment = $this->payments->registerForInvoice($this->invoice(), ['method'=>'cash','amount'=>3000,'payment_identifier'=>'REF124']);
        $edit = route('account-statements.payments.edit', [$this->customer, $payment]);
        $update = route('account-statements.payments.update', [$this->customer, $payment]);
        $data = ['method'=>'cash', 'amount'=>3000, 'payment_date'=>'2026/12/01', 'reason'=>'اصلاح شرح دریافت'];
        $this->putJson($update, $data + ['version'=>$this->get($edit)->assertOk()->viewData('version'),
            'tracking_number'=>'REF124', 'note'=>'اصلاح شرح'])->assertRedirect();
        $before = CustomerLedger::orderBy('id')->get()->toArray();
        $this->putJson($update, $data + ['version'=>$this->get($edit)->assertOk()->viewData('version'),
            'tracking_number'=>' ref ١٢٣ '])->assertJsonValidationErrors('tracking_number');
        $this->assertSame('REF124', $payment->fresh()->payment_identifier);
        $this->assertSame($before, CustomerLedger::orderBy('id')->get()->toArray());
    }

    public function test_legacy_registration_checks_a_previous_cheque_even_if_shared_and_accepts_a_distinct_account(): void
    {
        $prior = $this->payments->registerForInvoice(null, $this->cheque(), $this->customer->id);
        $prior->allocatedInvoices()->attach($this->invoice()->id, ['amount'=>1200]);
        $prior->allocatedInvoices()->attach($this->invoice()->id, ['amount'=>1800]);
        $invoice = $this->invoice();
        $data = [
            'method'=>'cheque', 'amount'=>'3000', 'bank_name'=>'ملی', 'cheque_number'=>'00123',
            'cheque_due_date'=>'2027-01-20', 'cheque_received_at'=>'2026-12-01',
        ];
        foreach ([null, '0042'] as $account) {
            try {
                $this->payments->registerForInvoice($invoice, $data + ['cheque_account_number'=>$account]);
                $this->fail('The shared cheque was credited a second time.');
            } catch (ValidationException $e) {
                $this->assertArrayHasKey('cheques.0.number', $e->errors());
                $this->assertStringContainsString('سند دریافت شمارهٔ '.\App\Support\SalesActivityFormat::fa($prior->id), $e->getMessage());
            }
        }
        $this->assertDatabaseCount('cheques', 1);
        $this->assertDatabaseCount('invoice_payments', 1);
        $this->assertDatabaseCount('invoice_payment_allocations', 2);
        $this->assertDatabaseCount('customer_ledgers', 1);
        $this->payments->registerForInvoice($invoice, $data + ['cheque_account_number'=>'0043']);
        $this->assertSame(2, Cheque::count());
    }

    public function test_legacy_finance_modal_dates_guard_duplicates_without_issuing_an_invoice_or_consuming_stock(): void
    {
        $this->post(route('preinvoice.draft.save'), largePayloadPost(largePayloadProducts(1), [
            'customer_id'=>$this->customer->id, 'customer_mobile'=>$this->customer->mobile, 'sales_note'=>'نمونه فروش',
        ]))->assertSessionHasNoErrors();
        $order = PreinvoiceOrder::with('items')->sole();
        $this->payments->registerForInvoice(null, $this->cheque(), $this->customer->id);
        $before = $order->fresh()->getAttributes();
        $cash = ['method'=>'cash', 'amount'=>'1000', 'paid_at'=>'2026-12-01'];
        $this->postJson(route('preinvoice.draft.finalize', $order->uuid), [
            'finance_version'=>FinanceDocumentVersion::token($order),
            'payments'=>[$cash + ['tracking_number'=>'ABC۰۰۱'], $cash + ['payment_identifier'=>'abc 001']],
        ])->assertJsonValidationErrors('payments.1.payment_identifier');
        $this->postJson(route('preinvoice.draft.finalize', $order->uuid), [
            'finance_version'=>FinanceDocumentVersion::token($order),
            'payments'=>[[
                'method'=>'cheque', 'amount'=>'3000', 'bank_name'=>'ملی', 'cheque_number'=>'00123',
                'due_date'=>'2027-01-20', 'received_at'=>'2026-12-01', 'paid_at'=>'2026-12-01',
            ]],
        ])->assertJsonValidationErrors('cheques.0.number');
        $this->assertSame($before, $order->fresh()->getAttributes());
        $this->assertDatabaseCount('invoices', 0);
        $this->assertDatabaseCount('cheques', 1);
        $this->assertDatabaseCount('customer_ledgers', 1);
    }

    public function test_same_serial_can_be_entered_twice_only_if_the_accounts_are_known_and_different(): void
    {
        $seen = [];
        $this->payments->checkBatchSerial($seen, 'ملي', '۰۰۱۲۳', '۰۰۴۲', 'first');
        $this->payments->checkBatchSerial($seen, 'ملی', '001 23', '0043', 'second');
        foreach (['0042', null] as $account) {
            try {
                $this->payments->checkBatchSerial($seen, 'ملی', '00123', $account, 'third');
                $this->fail('A repeated or unknown account must not bypass the serial check.');
            } catch (ValidationException $e) {
                $this->assertArrayHasKey('third', $e->errors());
            }
        }
    }

    public function test_attaching_details_to_an_old_payment_must_not_clone_another_cheque(): void
    {
        $this->payments->registerForInvoice($this->invoice(), $this->cheque());
        $pending = InvoicePayment::create([
            'invoice_id'=>$this->invoice()->id, 'customer_id'=>$this->customer->id, 'method'=>'cheque',
            'amount'=>3000, 'paid_at'=>'2026-12-01',
        ]);
        $url = route('cheques.store', $pending);
        $data = ['bank_name'=>'ملی', 'cheque_number'=>'00123', 'due_date'=>'2027-01-20'];
        $this->postJson($url, $data + ['account_number'=>'0042'])->assertJsonValidationErrors('cheques.0.number');
        $this->assertNull($pending->fresh()->cheque);
        $this->postJson($url, $data + ['account_number'=>'0043'])->assertRedirect();
        $this->assertSame('0043', $pending->fresh()->cheque->account_number);
        $this->assertDatabaseCount('customer_ledgers', 1);
    }
}
