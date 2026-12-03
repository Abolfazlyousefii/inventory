<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\CustomerLedger;
use App\Models\Invoice;
use App\Models\User;
use App\Services\CustomerLedgerService;
use App\Services\PersonAccountStatementService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class SitePersonAccountLifecycleTest extends TestCase
{
    use RefreshDatabase;

    public function test_mixed_site_order_has_one_effective_sale_in_person_account_through_invoice_lifecycle(): void
    {
        $this->withoutVite();
        $owner = User::factory()->create();
        $owner->assignRole(Role::findOrCreate('Owner', 'web'));
        $this->actingAs($owner);

        $customer = Customer::create(['first_name' => 'Synthetic statement', 'mobile' => '09120000027', 'opening_balance' => -4_000_000]);
        $personKey = 'customer-'.$customer->id;
        $statement = app(PersonAccountStatementService::class);
        $service = app(CustomerLedgerService::class);

        $check = function (int $debit, int $credit, int $balance, array $effectiveIds) use ($customer, $personKey, $statement): void {
            // Exercise the existing aliased SQL interface as well as the Eloquent scope.
            [$sql, $bindings] = CustomerLedger::effectiveCondition('cl');
            $aliasedIds = DB::table('customer_ledgers as cl')->where('cl.customer_id', $customer->id)
                ->whereRaw($sql, $bindings)->orderBy('cl.id')->pluck('cl.id')->map(fn ($id) => (int) $id)->all();
            $this->assertSame($effectiveIds, $aliasedIds);
            $this->assertSame($effectiveIds, $customer->ledgers()->effectiveForBalance()->orderBy('id')->pluck('id')->map(fn ($id) => (int) $id)->all());
            $this->assertSame($balance, $customer->fresh()->balance);
            $this->assertSame($balance, Customer::withBalance()->findOrFail($customer->id)->balance);

            $result = $statement->statement($personKey);
            $this->assertSame(-4_000_000, $result['openingBalance']);
            $this->assertSame($debit, $result['totalDebit']);
            $this->assertSame($credit, $result['totalCredit']);
            $this->assertSame($balance, $result['netBalance']);
            $this->assertSame($effectiveIds, $result['ledgers']->getCollection()->filter(fn ($row) => (int) $row->is_effective === 1)->pluck('id')->map(fn ($id) => (int) $id)->sort()->values()->all());

            $response = $this->get(route('persons.account', $personKey));
            $response->assertOk();
            $this->assertSame($balance, $response->viewData('netBalance'));
            $this->assertSame($debit, $response->viewData('totalDebit'));
            $this->assertSame($credit, $response->viewData('totalCredit'));
        };

        $check(0, 0, -4_000_000, []);
        $receipt = CustomerLedger::create(['customer_id' => $customer->id, 'type' => 'credit', 'amount' => 6_000_000,
            'reference_type' => 'App\\Models\\Transaction', 'reference_id' => 10]);
        $check(0, 6_000_000, -10_000_000, [$receipt->id]);
        $allocation = CustomerLedger::create(['customer_id' => $customer->id, 'type' => 'debit', 'amount' => 10_000_000,
            'reference_type' => CustomerLedger::SITE_ACCOUNT_ALLOCATION, 'reference_id' => 101]);
        $check(10_000_000, 6_000_000, 0, [$receipt->id, $allocation->id]);

        $invoice = Invoice::create(['uuid' => '04001', 'customer_id' => $customer->id, 'external_order_id' => 101,
            'customer_name' => 'Synthetic statement', 'total' => 10_000_000, 'status' => Invoice::STATUS_PENDING_COLLECTION]);
        $service->syncInvoiceDebit($invoice);
        $invoiceDebit = $customer->ledgers()->where('reference_type', Invoice::class)->where('reference_id', $invoice->id)->sole();
        $check(10_000_000, 6_000_000, 0, [$receipt->id, $invoiceDebit->id]);
        $service->syncInvoiceDebit($invoice);
        $check(10_000_000, 6_000_000, 0, [$receipt->id, $invoiceDebit->id]);

        $invoice->update(['total' => 8_000_000, 'status' => Invoice::STATUS_PENDING_FINANCE_REAPPROVAL]);
        $service->syncInvoiceDebit($invoice);
        $check(10_000_000, 6_000_000, 0, [$receipt->id, $invoiceDebit->id]);
        $invoice->update(['status' => Invoice::STATUS_READY_TO_SHIP]);
        $service->syncInvoiceDebit($invoice);
        $check(8_000_000, 6_000_000, -2_000_000, [$receipt->id, $invoiceDebit->id]);

        $invoice->update(['status' => Invoice::STATUS_NOT_SHIPPED]);
        $service->voidInvoiceDebit($invoice);
        $check(0, 6_000_000, -10_000_000, [$receipt->id]);
        $invoice->update(['status' => Invoice::STATUS_READY_TO_SHIP]);
        $service->syncInvoiceDebit($invoice);
        $check(8_000_000, 6_000_000, -2_000_000, [$receipt->id, $invoiceDebit->id]);
        $this->assertSame(3, $customer->ledgers()->count());
        $this->assertSame(0, $invoice->payments()->count());
    }
}
