<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\CustomerLedger;
use App\Models\Invoice;
use App\Models\InvoicePayment;
use App\Models\PreinvoiceOrder;
use App\Models\User;
use App\Services\CustomerLedgerService;
use App\Services\InvoiceChequeSettlement;
use App\Services\ReceiptAllocationService;
use App\Services\SalesPrintDocumentService;
use App\Support\InvoiceListReportRow;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class InvoiceCustomerCreditReportTest extends TestCase
{
    use RefreshDatabase;

    private Customer $customer;
    private Invoice $invoice;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $actor = User::factory()->create(['is_seller' => true]);
        $actor->assignRole(Role::findOrCreate('Owner', 'web'), Role::findOrCreate('Admin', 'web'));
        $this->actingAs($actor);
        $this->customer = Customer::factory()->create(['opening_balance' => -3000]);
        $this->invoice = Invoice::create([
            'uuid' => '17053', 'seller_id' => $actor->id, 'customer_id' => $this->customer->id,
            'customer_name' => $this->customer->display_name, 'total' => 10000, 'subtotal' => 10000,
            'status' => Invoice::STATUS_PENDING_COLLECTION,
        ]);
        app(CustomerLedgerService::class)->syncInvoiceDebit($this->invoice);
        DB::table('invoice_customer_credits')->insert([
            'invoice_id' => $this->invoice->id, 'customer_id' => $this->customer->id,
            'amount' => 3000, 'applied_by' => $actor->id, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    public function test_statements_and_sales_reports_distinguish_covered_credit_from_received_money(): void
    {
        $cash = InvoicePayment::create([
            'customer_id' => $this->customer->id, 'method' => 'cash', 'amount' => 2000, 'paid_at' => today(),
        ]);
        $cash->allocatedInvoices()->attach($this->invoice->id, ['amount' => 2000]);
        CustomerLedger::create(['customer_id' => $this->customer->id, 'reference_type' => InvoicePayment::class,
            'reference_id' => $cash->id, 'type' => 'credit', 'amount' => 2000]);
        $this->assertSame(5000, $this->customer->fresh()->balance);
        $this->assertSame(2000, $this->invoice->paid_amount);
        $this->assertCoverage(3000, 5000);
        $this->assertSame(5000, app(ReceiptAllocationService::class)->options($this->customer)[$this->invoice->id]['remaining']);

        $this->get(route('invoices.show', $this->invoice->uuid))->assertOk()->assertSee('از بستانکاری مشتری')
            ->assertViewHas('paidTotal', 5000)->assertViewHas('remainingAmount', 5000);
        $this->get(route('invoices.edit', $this->invoice->uuid))->assertOk()->assertViewHas('remainingAmount', 5000);
        $statement = $this->get(route('account-statements.show', $this->customer))->assertOk();
        $item = $statement->viewData('invoiceSummaries')->sole();
        $this->assertSame([2000, 3000, 5000], [$item['paid_total'], $item['account_allocation'], $item['remaining']]);
        $this->assertSame(5000, $statement->viewData('paymentInvoiceOptions')->sole()['remaining']);
        $totals = $this->get(route('finance.reports.sales-visitors'))->assertOk()->viewData('totals');
        $this->assertSame([2000, 3000, 5000], [$totals['paid_amount'], $totals['account_allocation'], $totals['remaining_amount']]);
        $print = app(SalesPrintDocumentService::class)->invoiceData($this->invoice->fresh(), 'customer')['totals'];
        $this->assertSame([2000, 3000, 5000], [$print['paid'], $print['accountAllocation'], $print['remaining']]);
        $this->assertDatabaseCount('invoice_payments', 1);
        $this->assertDatabaseCount('customer_ledgers', 2);
        $this->assertSame(5000, $this->customer->fresh()->balance);
    }

    public function test_wrong_customer_and_cancelled_invoices_never_consume_credit_in_sql_or_model(): void
    {
        $this->assertCoverage(3000, 3000);
        $this->invoice->update(['status' => Invoice::STATUS_NOT_SHIPPED]);
        $this->assertCoverage(0, 0);
        $this->invoice->update(['status' => Invoice::STATUS_PENDING_COLLECTION, 'cancelled_at' => now()]);
        $this->assertCoverage(0, 0);
        $this->invoice->update(['cancelled_at' => null]);
        DB::table('invoice_customer_credits')->where('invoice_id', $this->invoice->id)
            ->update(['customer_id' => Customer::factory()->create()->id]);
        $this->assertCoverage(0, 0);
        $this->assertDatabaseCount('invoice_customer_credits', 1);
    }

    public function test_receipt_backed_credit_is_explained_without_adding_it_twice(): void
    {
        $receipt = InvoicePayment::create([
            'customer_id' => $this->customer->id, 'method' => 'cash', 'amount' => 1000, 'paid_at' => today(),
        ]);
        $receipt->allocatedInvoices()->attach($this->invoice->id, ['amount' => 1000]);
        $order = PreinvoiceOrder::forceCreate([
            'uuid' => '17053', 'created_by' => $this->invoice->seller_id, 'customer_id' => $this->customer->id,
            'customer_name' => $this->customer->display_name, 'customer_mobile' => $this->customer->mobile,
            'customer_address' => 'تهران', 'province_id' => 1, 'shipping_id' => 0,
            'status' => PreinvoiceOrder::STATUS_CONVERTED_TO_INVOICE, 'sales_stage' => 'completed',
            'sales_terms' => ['customer_credit' => [
                'invoice_id' => $this->invoice->id, 'customer_id' => $this->customer->id,
                'receipt_shares' => [$receipt->id => 1000], 'offset' => 3000, 'amount' => 4000,
            ]],
        ]);
        $this->invoice->update(['preinvoice_order_id' => $order->id]);
        $this->assertSame(1000, $this->invoice->fresh()->creditIncludedInReceipts());
        $this->assertCoverage(3000, 4000);
        $this->get(route('invoices.show', $this->invoice->uuid))->assertOk()
            ->assertSee('در دریافت‌های بالا محاسبه شده است')->assertViewHas('remainingAmount', 6000);
        $receipt->allocatedInvoices()->detach();
        $this->assertSame(0, $this->invoice->fresh()->creditIncludedInReceipts());
    }

    public function test_cheque_outstanding_includes_only_credit_and_collected_receipts(): void
    {
        $payment = $this->invoice->payments()->create([
            'customer_id' => $this->customer->id, 'method' => 'cheque', 'amount' => 7000, 'paid_at' => today(),
        ]);
        $payment->cheque()->create([
            'cheque_number' => '20012', 'received_at' => today(), 'collection_state' => 'in_hand',
            'due_date' => today()->addMonth(), 'amount' => 7000,
        ]);
        $this->assertCoverage(3000, 10000);
        $summary = app(InvoiceChequeSettlement::class)->summary($this->invoice->fresh());
        $this->assertSame(0, $summary['uncovered']);
        $this->assertSame(7000, $summary['outstanding']);
    }

    private function assertCoverage(int $credit, int $covered): void
    {
        $row = Invoice::query()->withCustomerCredit()->withAppliedReturns()->whereKey($this->invoice->id)
            ->selectRaw(Invoice::allocatedPaymentSql().' AS paid_total')->firstOrFail();
        $this->assertSame($credit, $this->invoice->fresh()->customer_credit_amount);
        $this->assertSame($credit, $row->customer_credit_amount);
        $this->assertSame($covered, (int) $row->paid_total);
        $this->assertSame($covered, $row->allocatedPaymentTotal());
        $this->assertSame([10000, $covered, 10000 - $covered], array_slice(InvoiceListReportRow::values($row, [], 1), -3));
    }
}
