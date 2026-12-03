<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\CustomerLedger;
use App\Models\Invoice;
use App\Services\CustomerLedgerService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SiteLedgerAccountAllocationTest extends TestCase
{
    use RefreshDatabase;

    public function test_account_credit_handoff_cancellation_and_reapproval(): void
    {
        $customer = Customer::create(['first_name' => 'Synthetic', 'mobile' => '09120000027', 'opening_balance' => 0]);
        $entry = fn ($type, $amount, $reference, $id) => CustomerLedger::create([
            'customer_id' => $customer->id, 'type' => $type, 'amount' => $amount,
            'reference_type' => $reference, 'reference_id' => $id,
        ]);
        $balance = fn () => $customer->fresh()->balance;
        $ledger = app(CustomerLedgerService::class);
        $entry('credit', 100_000_000, 'App\\Models\\Transaction', 10);
        $this->assertSame(-100_000_000, $balance());
        $entry('debit', 100_000_000, CustomerLedger::SITE_ACCOUNT_ALLOCATION, 101);
        $this->assertSame(0, $balance());
        $first = Invoice::create(['uuid' => '04001', 'customer_id' => $customer->id, 'external_order_id' => 101,
            'customer_name' => 'Synthetic', 'total' => 100_000_000, 'status' => Invoice::STATUS_PENDING_COLLECTION]);
        $ledger->syncInvoiceDebit($first);
        $this->assertSame(0, $balance());
        $first->update(['status' => Invoice::STATUS_NOT_SHIPPED]);
        $ledger->voidInvoiceDebit($first);
        $this->assertSame(-100_000_000, $balance());
        $this->assertDatabaseHas('customer_ledgers', ['reference_type' => Invoice::class, 'reference_id' => $first->id, 'amount' => 100_000_000]);
        $first->update(['status' => Invoice::STATUS_PENDING_COLLECTION]);
        $this->assertSame(0, $balance());
        $first->update(['status' => Invoice::STATUS_NOT_SHIPPED]);
        $entry('credit', 1_600_000, 'App\\Models\\Transaction', 11);
        $entry('debit', 101_600_000, CustomerLedger::SITE_ACCOUNT_ALLOCATION, 102);
        $second = Invoice::create(['uuid' => '04002', 'customer_id' => $customer->id, 'external_order_id' => 102,
            'customer_name' => 'Synthetic', 'total' => 101_600_000, 'status' => Invoice::STATUS_PENDING_COLLECTION]);
        $ledger->syncInvoiceDebit($second);
        $this->assertSame(0, $balance());
        $second->update(['total' => 58_400_000, 'status' => Invoice::STATUS_PENDING_FINANCE_REAPPROVAL]);
        $ledger->syncInvoiceDebit($second);
        $this->assertSame(0, $balance());
        $this->assertSame(101_600_000, $second->approved_ledger_amount);
        $second->update(['status' => Invoice::STATUS_READY_TO_SHIP]);
        $ledger->syncInvoiceDebit($second);
        $ledger->syncInvoiceDebit($second);
        $this->assertSame(-43_200_000, $balance());
        $third = Invoice::create(['uuid' => '04003', 'customer_id' => $customer->id,
            'customer_name' => 'Synthetic', 'total' => 42_000_000, 'status' => Invoice::STATUS_READY_TO_SHIP]);
        $ledger->syncInvoiceDebit($third);
        $this->assertSame(-1_200_000, $balance());
        $this->assertSame(0, $second->payments()->count());
    }
    public function test_report_allocation_matches_model_without_counting_ambiguous_allocations(): void
    {
        $customer = Customer::create(['first_name' => 'Synthetic', 'mobile' => '09120000028']);
        $other = Customer::create(['first_name' => 'Other', 'mobile' => '09120000029']);
        $invoice = Invoice::create(['uuid' => '04004', 'customer_id' => $customer->id,
            'external_order_id' => 103, 'total' => 10000, 'status' => Invoice::STATUS_SHIPPED]);
        $invoice->payments()->create(['customer_id' => $customer->id, 'method' => 'cash',
            'amount' => 2000, 'paid_at' => now()->toDateString()]);
        $allocation = ['customer_id' => $customer->id, 'reference_id' => 103,
            'reference_type' => CustomerLedger::SITE_ACCOUNT_ALLOCATION, 'type' => 'debit', 'amount' => 6000];
        $row = CustomerLedger::create($allocation);
        CustomerLedger::create(array_replace($allocation, ['customer_id' => $other->id]));
        $check = function (int $expected) use ($invoice): void {
            $report = Invoice::query()->whereKey($invoice->id)
                ->select('invoices.*')->selectRaw(Invoice::allocatedPaymentSql().' AS paid_total')->firstOrFail();
            $this->assertSame($expected, (int) $report->paid_total);
            $this->assertSame($expected, $report->allocatedPaymentTotal());
        };
        $check(8000);
        $duplicate = CustomerLedger::create($allocation);
        $check(2000);
        $duplicate->delete();
        $invoice->update(['status' => Invoice::STATUS_NOT_SHIPPED]);
        $check(2000);
        $invoice->update(['status' => Invoice::STATUS_SHIPPED]);
        $row->delete();
        $check(2000);
    }
}
