<?php

namespace Tests\Feature;

use App\Models\{Customer, CustomerLedger, InvoicePayment, User};
use App\Services\SalesWorkflow\SalesCredit;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class DiamondBalancesTest extends TestCase
{
    use RefreshDatabase;

    private User $actor;
    private SalesCredit $credit;

    protected function setUp(): void
    {
        parent::setUp();
        config(['sales_workflow.enabled' => true]);
        $this->actor = User::factory()->create();
        $this->credit = app(SalesCredit::class);
    }

    private function member(int $opening, ?int $limit = null, ?int $group = null, bool $cheques = false): Customer
    {
        $customer = Customer::factory()->create(['opening_balance' => $opening, 'is_active' => true]);
        if ($limit !== null || $group !== null) {
            DB::table('sales_credit_policies')->insert([
                'customer_id' => $customer->id, 'changed_by' => $this->actor->id, 'group_id' => $group,
                'limit_rial' => $group ? null : $limit, 'include_pending_cheques' => !$group && $cheques,
            ]);
        }

        return $customer->forceFill(['group_id' => $group, 'limit_rial' => $limit, 'include_pending_cheques' => $cheques]);
    }

    private function cheque(Customer $customer, int $amount, string $state): int
    {
        $payment = InvoicePayment::create([
            'method' => 'cheque', 'amount' => $amount, 'customer_id' => $customer->id,
            'paid_at' => today(), 'created_by' => $this->actor->id,
        ]);

        return $payment->cheque()->create([
            'amount' => $amount, 'status' => 'registered', 'cheque_number' => 'DB-'.$payment->id,
            'due_date' => today(), 'collection_state' => $state,
        ])->id;
    }

    public function test_effective_debt_credits_and_unconfigured_limits_are_read_without_extra_queries_per_member(): void
    {
        $customer = $this->member(900, 1_000);
        $creditor = $this->member(-200, 1_000);
        $unpriced = $this->member(300);
        $atLimit = $this->member(1_000, 1_000);
        CustomerLedger::create(['customer_id' => $customer->id, 'type' => 'debit', 'amount' => 750]);
        CustomerLedger::create(['customer_id' => $customer->id, 'type' => 'credit', 'amount' => 100]);
        CustomerLedger::create([
            'customer_id' => $customer->id, 'type' => 'debit', 'amount' => 1_000,
            'reference_type' => CustomerLedger::INVOICE_REFERENCE, 'reference_id' => 9999,
        ]);
        $this->cheque($customer, 450, 'deposited');

        DB::enableQueryLog();
        $this->assertSame([], $this->credit->diamondBalances(collect()));
        $this->assertSame([], DB::getQueryLog());
        $rows = $this->credit->diamondBalances(collect([$customer, $creditor, $unpriced, $atLimit]));
        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        $this->assertCount(2, $queries);
        $this->assertSame([
            'balance' => 1_550, 'available' => 0, 'excess' => 550, 'exposure' => 1_550, 'counted_cheques' => 0,
        ], $rows[$customer->id]);
        $this->assertSame(-200, $rows[$creditor->id]['balance']);
        $this->assertSame(1_000, $rows[$creditor->id]['available']);
        $this->assertSame(0, $rows[$creditor->id]['exposure']);
        $this->assertNull($rows[$unpriced->id]['available']);
        $this->assertNull($rows[$unpriced->id]['excess']);
        $this->assertSame(300, $rows[$unpriced->id]['balance']);
        $this->assertSame(0, $rows[$atLimit->id]['available']);
        $this->assertSame(0, $rows[$atLimit->id]['excess']);
        $this->assertDatabaseCount('customer_ledgers', 3);
    }

    public function test_shared_limit_includes_off_page_members_without_netting_another_members_credit(): void
    {
        $group = DB::table('sales_credit_groups')->insertGetId([
            'name' => 'مشترک', 'limit_rial' => 1_500, 'changed_by' => $this->actor->id,
            'include_pending_cheques' => true,
        ]);
        $first = $this->member(900, 1_500, $group, true);
        $second = $this->member(-600, 1_500, $group, true);
        $offPage = $this->member(400, 1_500, $group, true);
        $other = $this->member(100, 2_000);
        $archive = $this->cheque($first, 5_000, 'in_hand');
        DB::table('cheque_tracking_start')->where('id', 1)->update(['last_cheque_id' => $archive]);
        $this->cheque($first, 70, 'in_hand');
        $this->cheque($second, 300, 'deposited');
        $this->cheque($offPage, 150, 'bounced');
        $this->cheque($other, 600, 'in_hand');
        foreach (['cleared', 'replaced', 'cash_settled'] as $state) {
            $this->cheque($first, 600, $state);
        }

        $rows = $this->credit->diamondBalances(collect([$first, $second, $other]));
        $this->assertCount(3, $rows);
        $this->assertSame(900, $rows[$first->id]['balance']);
        $this->assertSame(-600, $rows[$second->id]['balance']);
        $this->assertSame(520, $rows[$first->id]['counted_cheques']);
        $this->assertSame(1_520, $rows[$second->id]['exposure']);
        $this->assertSame(20, $rows[$second->id]['excess']);
        $this->assertSame(1_900, $rows[$other->id]['available']);
        foreach ([$first, $second, $other] as $customer) {
            $projection = $this->credit->projection($this->credit->policy($customer->id));
            foreach (['available', 'excess', 'exposure'] as $key) {
                $this->assertSame($projection[$key], $rows[$customer->id][$key]);
            }
            $this->assertSame($projection['pending'], $rows[$customer->id]['counted_cheques']);
        }
    }
}
