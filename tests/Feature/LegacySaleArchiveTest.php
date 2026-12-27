<?php

namespace Tests\Feature;

use App\Models\{Cheque, Customer, CustomerLedger, Invoice, InvoicePayment, User};
use App\Services\{AccountStatementPresentationService, PaymentRegistrationService, PaymentReportService};
use App\Support\AccountStatementRow;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

final class LegacySaleArchiveTest extends TestCase
{
    use RefreshDatabase;

    private Customer $customer;
    private Invoice $invoice;

    protected function setUp(): void
    {
        parent::setUp();
        $user = User::factory()->create();
        $user->assignRole(Role::findOrCreate('Admin', 'web'), Role::findOrCreate('finance', 'web'));
        $this->actingAs($user);
        $this->customer = Customer::factory()->create(['opening_balance' => 100]);
        $this->invoice = Invoice::create([
            'uuid' => (string) Str::uuid(), 'customer_id' => $this->customer->id,
            'customer_name' => 'نمونه', 'total' => 900, 'subtotal' => 900,
            'status' => Invoice::STATUS_PENDING_COLLECTION, 'document_date' => '2026-06-02',
        ]);
    }

    public function test_archived_posting_keeps_its_booked_date_and_balance_after_unrelated_invoice_is_cancelled(): void
    {
        $other = Customer::factory()->create(['opening_balance' => 80]);
        $ledger = CustomerLedger::create([
            'customer_id' => $other->id, 'type' => 'debit', 'amount' => 300,
            'reference_type' => Invoice::class, 'reference_id' => $this->invoice->id, 'note' => 'فاکتور قدیمی ۹۹',
        ]);
        $ledger->forceFill(['created_at' => '2026-05-01'])->save();
        $service = app(AccountStatementPresentationService::class);
        $range = ['from' => '2026-06-01', 'to' => '2026-06-03'];
        $before = $service->rangeTotals($other, $range);
        $this->assertSame(380, $before['closing']);
        $this->assertSame(80, $before['opening']);
        DB::table('legacy_sale_archives')->insert([
            'ledger_id' => $ledger->id, 'batch_id' => Str::uuid()->toString(),
            'invoice_number' => '99', 'statement_date' => $service->entries($other)->first()->statement_date,
            'original_ledger' => json_encode($ledger->getAttributes()), 'reason' => 'تداخل شناسه', 'archived_at' => now(),
        ]);
        $ledger->update(['reference_type' => CustomerLedger::ARCHIVED_SALE, 'reference_id' => $ledger->id]);
        $this->invoice->update(['document_date' => '2026-07-12', 'status' => Invoice::STATUS_NOT_SHIPPED]);
        $this->assertSame($before, $service->rangeTotals($other, $range));
        $this->assertSame(380, $other->fresh()->balance);
        $this->assertSame(100, $this->customer->fresh()->balance);
        $line = AccountStatementRow::describe($ledger, ['invoices' => [$this->invoice->id => $this->invoice]]);
        $this->assertNull($line['invoice']);
        $this->assertStringContainsString('بایگانی فروش', $line['description']);
    }

    public function test_manual_cheque_must_match_the_locked_receipt_and_can_only_be_added_once(): void
    {
        $receipt = $this->invoice->payments()->create([
            'customer_id' => $this->customer->id, 'method' => 'cheque', 'amount' => 700, 'paid_at' => today(),
        ]);
        $url = route('cheques.store', $receipt);
        $this->post($url, ['amount' => 701])->assertSessionHasErrors('amount');
        $this->assertDatabaseCount('cheques', 0);
        $this->post($url, ['cheque_number' => '0012'])->assertSessionHasNoErrors();
        $this->assertSame(700, $receipt->cheque->amount);
        $this->post($url, ['amount' => 700])->assertSessionHasErrors('cheque');
        $this->assertDatabaseCount('cheques', 1);
    }

    public function test_a_mislinked_cash_receipt_cannot_be_deleted_or_counted_as_a_due_cheque(): void
    {
        $receipt = app(PaymentRegistrationService::class)->registerForInvoice($this->invoice, ['method' => 'cash', 'amount' => 900]);
        $receipt->cheque()->create(['amount' => 120, 'due_date' => today()->subWeek()]);
        $this->post(route('cheques.store', $receipt), ['amount' => 900])->assertForbidden();
        $args = [$this->customer, $receipt];
        $edit = $this->get(route('account-statements.payments.edit', $args))->assertOk()->assertViewHas('managementIssue', true);
        $this->delete(route('account-statements.payments.destroy', $args), [
            'version' => $edit->viewData('version'), 'reason' => 'نمونه بررسی عدم حذف',
        ])->assertSessionHasErrors('payment');
        $this->assertDatabaseCount('cheques', 1);
        $this->assertDatabaseCount('invoice_payments', 1);
        $filters = ['method' => null, 'customer' => null, 'bank' => null];
        $this->assertFalse(app(PaymentReportService::class)->dueQuery($filters, 'past')->exists());
    }

    public function test_mismatched_cheque_amount_or_customer_is_rejected_before_registration(): void
    {
        $service = app(PaymentRegistrationService::class);
        foreach ([$this->customer->id => 799, Customer::factory()->create()->id => 800] as $id => $amount) {
            try {
                $service->registerForInvoice($this->invoice, ['method' => 'cheque', 'amount' => 800, 'cheque_amount' => $amount], $id);
                $this->fail('Invalid receipt accepted');
            } catch (ValidationException $error) {
                $this->assertArrayHasKey($id === $this->customer->id ? 'cheque_amount' : 'invoice_id', $error->errors());
            }
        }
        $this->assertDatabaseCount('invoice_payments', 0);
        $this->assertDatabaseCount('cheques', 0);
    }
}
