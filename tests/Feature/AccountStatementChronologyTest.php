<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\CustomerLedger;
use App\Models\Invoice;
use App\Models\InvoicePayment;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class AccountStatementChronologyTest extends TestCase
{
    use RefreshDatabase;

    private Customer $customer;

    private Invoice $paymentInvoice;

    protected function setUp(): void
    {
        parent::setUp();
        $user = User::factory()->create();
        $user->assignRole(Role::findOrCreate('Owner', 'web'));
        $this->actingAs($user);
        $this->customer = Customer::factory()->create(['opening_balance' => 1000]);
        $this->paymentInvoice = Invoice::withoutEvents(fn () => Invoice::create([
            'uuid' => 'CHRONO-PAYMENTS', 'customer_id' => $this->customer->id,
            'total' => 0, 'status' => Invoice::STATUS_SHIPPED,
        ]));
    }

    private function entry(string $registeredAt, int $amount, string $type = 'debit', ?string $paidAt = null, bool $payment = false): CustomerLedger
    {
        $reference = $payment ? InvoicePayment::query()->create([
            'invoice_id' => $this->paymentInvoice->id,
            'customer_id' => $this->customer->id,
            'method' => 'cash',
            'amount' => $amount,
            'paid_at' => $paidAt,
        ]) : null;
        $entry = new CustomerLedger([
            'customer_id' => $this->customer->id,
            'type' => $type,
            'amount' => $amount,
            'reference_type' => $reference ? InvoicePayment::class : null,
            'reference_id' => $reference?->id,
        ]);
        $entry->created_at = $registeredAt;
        $entry->updated_at = $registeredAt;
        $entry->save();

        return $entry;
    }

    private function statement(int $page = 1)
    {
        return $this->get(route('account-statements.show', ['customer' => $this->customer, 'page' => $page]))->assertOk();
    }

    public function test_late_registered_payments_are_grouped_with_their_document_dates_and_balances_follow_that_order(): void
    {
        $sixth = $this->entry('2026-09-01 10:00:00', 100);
        $seventh = $this->entry('2026-10-01 10:00:00', 200);
        $eighth = $this->entry('2026-10-24 10:00:00', 300);
        $lateSeventh = $this->entry('2026-10-24 11:00:00', 50, 'credit', '2026-10-01', true);
        $lateSixth = $this->entry('2026-10-24 12:00:00', 40, 'credit', '2026-09-01', true);
        $before = DB::table('customer_ledgers')->orderBy('id')->get()->toJson();

        $response = $this->statement();
        $this->assertSame([$eighth->id, $lateSeventh->id, $seventh->id, $lateSixth->id, $sixth->id], $response['ledgers']->pluck('id')->all());
        $this->assertSame([
            $eighth->id => 1510, $lateSeventh->id => 1210,
            $seventh->id => 1260, $lateSixth->id => 1060, $sixth->id => 1100,
        ], $response['ledgerBalances']);
        $this->assertSame(1510, $response['netBalance']);
        $response->assertSee('بر اساس تاریخ سند');
        $this->assertSame($before, DB::table('customer_ledgers')->orderBy('id')->get()->toJson());
    }

    public function test_backdated_entries_on_page_two_keep_the_correct_running_balance(): void
    {
        $oldDebit = $this->entry('2026-09-01 10:00:00', 100);
        $oldPayment = $this->entry('2026-10-24 20:00:00', 30, 'credit', '2026-09-01', true);
        $newer = [];
        for ($n = 0; $n < 25; $n++) {
            $newer[] = $this->entry(sprintf('2026-10-24 10:%02d:00', $n), 10);
        }

        $page1 = $this->statement();
        $page2 = $this->statement(2);
        $this->assertSame(array_reverse(array_map(fn ($row) => $row->id, $newer)), $page1['ledgers']->pluck('id')->all());
        $this->assertSame([$oldPayment->id, $oldDebit->id], $page2['ledgers']->pluck('id')->all());
        $this->assertSame([$oldPayment->id => 1070, $oldDebit->id => 1100], $page2['ledgerBalances']);
        $this->assertSame(1320, $page2['netBalance']);
    }

    public function test_changing_a_payment_date_moves_it_without_rewriting_its_registration_date(): void
    {
        $debit = $this->entry('2026-10-01 10:00:00', 100);
        $payment = $this->entry('2026-10-24 10:00:00', 50, 'credit', '2026-10-24', true);
        $originalTimestamp = $payment->created_at->toDateTimeString();
        InvoicePayment::query()->whereKey($payment->reference_id)->update(['paid_at' => '2026-09-01']);

        $response = $this->statement();
        $this->assertSame([$debit->id, $payment->id], $response['ledgers']->pluck('id')->all());
        $this->assertSame([$debit->id => 1050, $payment->id => 950], $response['ledgerBalances']);
        $this->assertSame($originalTimestamp, $payment->fresh()->created_at->toDateTimeString());
    }

    public function test_equal_document_dates_use_registration_time_then_id_as_stable_tiebreakers(): void
    {
        $first = $this->entry('2026-10-24 10:00:00', 10, 'credit', '2026-09-01', true);
        $second = $this->entry('2026-10-24 10:00:00', 20, 'credit', '2026-09-01', true);
        $older = $this->entry('2026-10-23 10:00:00', 30, 'credit', '2026-09-01', true);
        $response = $this->statement();
        $this->assertSame([$second->id, $first->id, $older->id], $response['ledgers']->pluck('id')->all());
        $this->assertSame([$second->id => 940, $first->id => 960, $older->id => 970], $response['ledgerBalances']);
    }

    public function test_missing_payment_or_missing_payment_date_uses_original_ledger_date(): void
    {
        $dated = $this->entry('2026-10-24 09:00:00', 10, 'credit', '2026-09-01', true);
        $undated = $this->entry('2026-10-01 10:00:00', 20, 'credit', null, true);
        $missing = $this->entry('2026-10-02 10:00:00', 30, 'credit');
        $missing->update(['reference_type' => InvoicePayment::class, 'reference_id' => 999999]);
        $response = $this->statement();
        $this->assertSame([$missing->id, $undated->id, $dated->id], $response['ledgers']->pluck('id')->all());
        $this->assertSame(940, $response['netBalance']);
    }

    public function test_cancelled_invoice_does_not_affect_balances_after_document_date_sorting(): void
    {
        $invoice = Invoice::create(['uuid' => 'CHRONO-CANCELLED', 'customer_id' => $this->customer->id, 'total' => 9000, 'status' => Invoice::STATUS_NOT_SHIPPED]);
        $debit = $this->entry('2026-10-01 10:00:00', 100);
        $excluded = $this->entry('2026-10-02 10:00:00', 9000);
        $excluded->update(['reference_type' => Invoice::class, 'reference_id' => $invoice->id]);
        $payment = $this->entry('2026-10-24 10:00:00', 50, 'credit', '2026-09-01', true);
        $response = $this->statement();
        $this->assertSame([$excluded->id, $debit->id, $payment->id], $response['ledgers']->pluck('id')->all());
        $this->assertSame([$excluded->id => 1050, $debit->id => 1050, $payment->id => 950], $response['ledgerBalances']);
        $this->assertSame(1050, $response['netBalance']);
    }

    public function test_same_day_ties_across_pages_have_no_missing_entries_or_balance_jump(): void
    {
        $ids = [];
        for ($n = 0; $n < 30; $n++) {
            $ids[] = $this->entry('2026-10-24 10:00:00', 1, 'credit', '2026-09-01', true)->id;
        }
        $response = $this->statement(2);
        $this->assertSame(array_reverse(array_slice($ids, 0, 5)), $response['ledgers']->pluck('id')->all());
        $this->assertSame(array_combine(array_reverse(array_slice($ids, 0, 5)), range(995, 999)), $response['ledgerBalances']);
    }

    public function test_null_registration_timestamps_are_stable_and_other_customers_are_excluded(): void
    {
        $first = $this->entry('2026-09-01 10:00:00', 10);
        $second = $this->entry('2026-09-01 10:00:00', 20);
        DB::table('customer_ledgers')->whereIn('id', [$first->id, $second->id])->update(['created_at' => null]);
        $dated = $this->entry('2026-10-01 10:00:00', 30);
        $other = Customer::factory()->create();
        CustomerLedger::create(['customer_id' => $other->id, 'type' => 'debit', 'amount' => 999999]);
        $response = $this->statement();
        $this->assertSame([$dated->id, $second->id, $first->id], $response['ledgers']->pluck('id')->all());
        $this->assertSame([$dated->id => 1060, $second->id => 1030, $first->id => 1010], $response['ledgerBalances']);

        $rows = app(\App\Services\AccountStatementPresentationService::class)->entries($this->customer)
            ->orderByDesc('statement_date')->orderByDesc('created_at')->orderByDesc('id')->skip(1)->take(2)->get();
        $ids = collect([$first->id => true, $second->id => true]);
        $this->assertSame([$second->id => 1030, $first->id => 1010], app(\App\Services\AccountStatementPresentationService::class)->pageBalances($this->customer, $rows, $ids, 1060));
    }

    public function test_jalali_range_includes_both_days_and_carries_prior_balance(): void
    {
        $this->entry('2026-09-30 23:59:59', 200);
        $debit = $this->entry('2026-10-01 00:00:00', 100);
        $credit = $this->entry('2026-11-01 12:00:00', 50, 'credit', '2026-10-02', true);
        $this->entry('2026-10-03 00:00:00', 400);
        $before = DB::table('customer_ledgers')->get()->toJson();
        $response = $this->get(route('account-statements.show', ['customer'=>$this->customer, 'from'=>'۱۴۰۵/۰۷/۰۹', 'to'=>'۱۴۰۵/۰۷/۱۰']))->assertOk();
        $this->assertSame([$credit->id, $debit->id], $response['ledgers']->pluck('id')->all());
        $this->assertSame(['opening'=>1200,'debit'=>100,'credit'=>50,'closing'=>1250], $response['rangeTotals']);
        $this->assertSame(1650, $response['netBalance']);
        $this->assertSame([$credit->id=>1250, $debit->id=>1300], $response['ledgerBalances']);
        $this->assertSame($before, DB::table('customer_ledgers')->get()->toJson());
    }

    public function test_filtered_statement_counts_imported_sale_once_and_preserves_allocation_for_audit(): void
    {
        $invoice = Invoice::withoutEvents(fn () => Invoice::create([
            'uuid' => 'CHRONO-SITE-ALLOCATION', 'customer_id' => $this->customer->id,
            'external_order_id' => 98765, 'total' => 300, 'status' => Invoice::STATUS_SHIPPED,
        ]));
        $this->entry('2026-09-30 12:00:00', 300, 'credit');
        $allocation = $this->entry('2026-10-01 10:00:00', 300);
        $allocation->update(['reference_type' => CustomerLedger::SITE_ACCOUNT_ALLOCATION, 'reference_id' => 98765]);
        $sale = $this->entry('2026-10-01 11:00:00', 300);
        $sale->update(['reference_type' => Invoice::class, 'reference_id' => $invoice->id]);
        $before = DB::table('customer_ledgers')->orderBy('id')->get()->toJson();

        $response = $this->get(route('account-statements.show', [
            'customer' => $this->customer, 'from' => '1405/07/09', 'to' => '1405/07/09',
        ]))->assertOk();
        $this->assertSame([$sale->id, $allocation->id], $response['ledgers']->pluck('id')->all());
        $this->assertTrue($response['effectiveLedgerIds']->has($sale->id));
        $this->assertFalse($response['effectiveLedgerIds']->has($allocation->id));
        $this->assertSame(['opening' => 700, 'debit' => 300, 'credit' => 0, 'closing' => 1000], $response['rangeTotals']);
        $this->assertSame([$sale->id => 1000, $allocation->id => 700], $response['ledgerBalances']);
        $this->assertSame(1000, $response['netBalance']);
        $this->assertSame($before, DB::table('customer_ledgers')->orderBy('id')->get()->toJson());
    }

    public function test_invalid_and_reversed_ranges_are_rejected(): void
    {
        foreach ([['from'=>'1405/13/01'], ['from'=>'1405/07/10','to'=>'1405/07/09']] as $range) {
            $this->from(route('account-statements.show', $this->customer))
                ->get(route('account-statements.show', ['customer'=>$this->customer]+$range))
                ->assertRedirect()->assertSessionHasErrors();
        }
    }

    public function test_empty_and_one_sided_ranges_have_correct_balances(): void
    {
        $this->entry('2026-10-01 10:00:00', 100);
        $url = route('account-statements.show', $this->customer);
        $empty = $this->get($url.'?from=1405/08/01')->assertOk();
        $this->assertSame(0, $empty['ledgers']->total());
        $this->assertSame(['opening'=>1100,'debit'=>0,'credit'=>0,'closing'=>1100], $empty['rangeTotals']);
        $early = $this->get($url.'?to=1405/07/08')->assertOk();
        $this->assertSame(['opening'=>1000,'debit'=>0,'credit'=>0,'closing'=>1000], $early['rangeTotals']);
    }

    public function test_print_and_csv_use_the_whole_filtered_range_including_other_pages(): void
    {
        for ($i=0;$i<27;$i++) $this->entry('2026-10-01 12:00:00', 10);
        $this->entry('2026-10-03 12:00:00', 500);
        $url = route('account-statements.show', $this->customer).'?from=1405/07/09&to=1405/07/09';
        $page = $this->get($url)->assertOk();
        $this->assertSame(25, $page['ledgers']->count());
        $this->assertStringContainsString('from=1405', $page['ledgers']->nextPageUrl());
        $print = $this->get($url.'&print=1&page=2')->assertOk();
        $this->assertSame(27, $print['ledgers']->count());
        $this->assertSame(1270, $print['rangeTotals']['closing']);
        $csv = $this->get($url.'&export=csv&page=2')->assertOk();
        $content = $csv->streamedContent();
        $this->assertStringContainsString('1270', $content);
        $this->assertStringNotContainsString('1770', $content);
    }

    public function test_toolbar_uses_only_the_applied_range_and_restores_invalid_draft(): void
    {
        $this->withoutVite();
        $url = route('account-statements.show', $this->customer);
        $this->get($url)->assertOk()
            ->assertSee('بازه زمانی: تمام دوره')->assertSee('export=xlsx')
            ->assertDontSee('حذف فیلتر')->assertDontSee('خروجی CSV')
            ->assertDontSee('aria-label="خلاصه بازه گردش حساب"', false)
            ->assertSee('aria-expanded="false"', false)
            ->assertSee('id="statement-range-panel" hidden', false);
        $rangeUrl = $url.'?from=1405/07/09';
        $this->get($rangeUrl)->assertOk()->assertSee('از 1405/07/09')
            ->assertSee('حذف فیلتر')->assertSee('aria-label="خلاصه بازه گردش حساب"', false);
        $this->from($rangeUrl)->get($url.'?from=1405/13/01')->assertRedirect(route('account-statements.show', ['customer' => $this->customer, 'from' => '1405/07/09']))
            ->assertSessionHasErrors('from');
        $restored = $this->get($rangeUrl)->assertOk()->assertSee('aria-expanded="true"', false)
            ->assertSee('value="1405/13/01"', false)
            ->assertDontSee('id="statement-range-panel" hidden', false);
        $this->assertSame(['from' => '1405/07/09'], $restored['appliedRange']);
        $this->assertSame('2026-10-01', $restored['dateRange']['from']);
        $this->get($url)->assertOk()->assertDontSee('حذف فیلتر');
    }

}
