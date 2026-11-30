<?php

use App\Models\Customer;
use App\Models\CustomerLedger;
use App\Models\Invoice;
use App\Services\CustomerLedgerService;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

it('keeps the approved debit during repeated proposals and preserves the receipt through cancellation', function (): void {
    $customer = Customer::factory()->create(['opening_balance' => 0]);
    $invoice = Invoice::create(['uuid' => 'LEDGER-01', 'customer_id' => $customer->id, 'total' => 100_000_000, 'status' => Invoice::STATUS_COLLECTING]);
    $ledger = app(CustomerLedgerService::class);
    CustomerLedger::create(['customer_id' => $customer->id, 'type' => 'credit', 'amount' => 100_000_000]);
    $ledger->syncInvoiceDebit($invoice);
    expect($customer->fresh()->balance)->toBe(0);
    $invoice->update(['total' => 58_400_000, 'status' => Invoice::STATUS_PENDING_FINANCE_REAPPROVAL]);
    $ledger->syncInvoiceDebit($invoice);
    $ledger->syncInvoiceDebit($invoice);
    expect($customer->fresh()->balance)->toBe(0);
    $invoice->update(['status' => Invoice::STATUS_READY_TO_SHIP]);
    $ledger->syncInvoiceDebit($invoice);
    expect($customer->fresh()->balance)->toBe(-41_600_000);
    $ledger->voidInvoiceDebit($invoice);
    $invoice->update(['status' => Invoice::STATUS_NOT_SHIPPED]);
    expect($customer->fresh()->balance)->toBe(-100_000_000);
    expect(CustomerLedger::where('reference_type', Invoice::class)->count())->toBe(1);
    $invoice->update(['status' => Invoice::STATUS_COLLECTING]);
    $ledger->syncInvoiceDebit($invoice);
    expect($customer->fresh()->balance)->toBe(-41_600_000);
});

it('does not silently overwrite duplicate or wrong-customer invoice debits', function (): void {
    $customer = Customer::factory()->create();
    $other = Customer::factory()->create();
    $invoice = Invoice::create(['uuid' => 'LEDGER-02', 'customer_id' => $customer->id, 'total' => 1000, 'status' => Invoice::STATUS_COLLECTING]);
    CustomerLedger::create(['customer_id' => $other->id, 'type' => 'debit', 'amount' => 1000, 'reference_type' => Invoice::class, 'reference_id' => $invoice->id]);
    expect(fn () => app(CustomerLedgerService::class)->syncInvoiceDebit($invoice))->toThrow(\Illuminate\Validation\ValidationException::class);
    expect(CustomerLedger::where('reference_type', Invoice::class)->count())->toBe(1);
});

it('reports discrepancies without writing customer or ledger data', function (): void {
    $customer = Customer::factory()->create(['opening_balance' => 0]);
    $invoice = Invoice::create(['uuid' => 'AUDIT-01', 'customer_id' => $customer->id, 'total' => 1000, 'status' => Invoice::STATUS_COLLECTING]);
    $before = CustomerLedger::query()->get()->toJson();
    $this->artisan('ledger:audit-integrity', ['--customer' => $customer->id])->assertSuccessful();
    expect(CustomerLedger::query()->get()->toJson())->toBe($before)
        ->and((int) $invoice->fresh()->total)->toBe(1000);
});
