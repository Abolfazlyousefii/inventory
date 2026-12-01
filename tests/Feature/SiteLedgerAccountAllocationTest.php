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
}
