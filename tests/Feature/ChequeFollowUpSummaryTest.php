<?php

namespace Tests\Feature;

use App\Models\{Customer, Invoice, InvoicePayment, User};
use App\Services\{ChequeFollowUpSummary, PaymentRegistrationService};
use App\Support\AccountStatementAccess;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

final class ChequeFollowUpSummaryTest extends TestCase
{
    use RefreshDatabase;

    private User $actor;
    private Customer $customer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->actor = User::factory()->create();
        $this->actor->assignRole(Role::findOrCreate('Admin', 'web'));
        $this->actingAs($this->actor);
        $this->customer = Customer::factory()->create();
    }

    private function invoice(string $number): Invoice
    {
        return Invoice::create([
            'uuid' => $number, 'customer_id' => $this->customer->id, 'customer_name' => 'آزمایشی',
            'total' => 100_000, 'subtotal' => 100_000, 'status' => Invoice::STATUS_PENDING_COLLECTION,
            'document_date' => today()->subMonth(),
        ]);
    }

    private function receipt(string $serial, int $days, ?Invoice $invoice = null, ?Customer $customer = null): InvoicePayment
    {
        return app(PaymentRegistrationService::class)->registerForInvoice($invoice, [
            'method' => 'cheque', 'amount' => 80_000, 'cheque_number' => $serial,
            'cheque_bank_name' => 'ملی', 'cheque_status' => 'registered',
            'received_at' => today('Asia/Tehran')->subDays(20)->toDateString(),
            'due_date' => today('Asia/Tehran')->addDays($days)->toDateString(),
        ], ($customer ?? $this->customer)->id, $this->actor->id);
    }

    public function test_customer_cards_and_global_badge_match_drilldowns_without_double_counting_or_writing(): void
    {
        $old = $this->receipt('100001', -1);
        DB::table('cheque_tracking_start')->update(['last_cheque_id' => $old->cheque->id, 'last_payment_id' => $old->id]);
        $partial = $this->receipt('100002', 0);
        $partial->allocatedInvoices()->attach([
            $this->invoice('03310')->id => ['amount' => 20_000], $this->invoice('03311')->id => ['amount' => 30_000],
        ]);
        $this->receipt('100003', 1, $this->invoice('03312'))->cheque->update(['collection_state' => 'deposited']);
        $this->receipt('100004', -1, $this->invoice('03313'));
        $this->receipt('100005', -1)->cheque->update(['collection_state' => 'bounced']);
        $this->receipt('100006', -1, $this->invoice('03314'))->cheque->update(['collection_state' => 'cleared']);
        $this->receipt('100007', 0)->cheque->update(['amount' => 80_001]);
        $this->receipt('100008', 8, null, Customer::factory()->create());
        $duplicate = $this->receipt('100009', 0)->cheque;
        $duplicate->replicate()->forceFill(['cheque_number' => '100010'])->save();

        $snapshot = static fn () => collect(['cheques', 'invoice_payments', 'invoice_payment_allocations', 'customer_ledgers',
            'invoices', 'customers'])->mapWithKeys(fn ($table) => [$table => DB::table($table)->get()->toJson()]);
        $before = $snapshot();
        $queries = 0;
        DB::listen(function ($query) use (&$queries) {
            if (str_contains($query->sql, 'cheque_reminders')) $queries++;
        });
        $response = $this->get(route('account-statements.show', $this->customer))->assertOk()
            ->assertSee('data-customer-cheque-summary', false)->assertSee('data-cheque-reminders', false);
        $this->assertSame(1, $queries);
        $this->assertSame([$partial->id], $response->viewData('openReceipts')->pluck('id')->all());
        $this->assertSame([
            'in_hand' => ['count' => 2, 'amount' => 160_000],
            'deposited' => ['count' => 1, 'amount' => 80_000],
            'bounced' => ['count' => 1, 'amount' => 80_000],
            'unallocated' => ['count' => 1, 'amount' => 30_000],
        ], $response->viewData('chequeSummary'));
        $sidebar = app(ChequeFollowUpSummary::class)->sidebar($this->actor);
        $this->assertSame(4, $sidebar['count']);
        $this->assertSame(['count' => 2, 'amount' => 110_000], $sidebar['groups']['unallocated']);
        foreach ($sidebar['groups'] as $name => $bucket) {
            $url = route('finance.cheques.index', [$name === 'unallocated' ? 'link' : 'due' => $name]);
            $response->assertSee($url);
            $this->assertSame($bucket['count'], $this->get($url)->assertOk()->viewData('results')->total());
        }
        foreach ($response->viewData('chequeSummary') as $name => $bucket) {
            $url = route('finance.cheques.index', ['customer_id' => $this->customer->id, $name === 'unallocated' ? 'link' : 'state' => $name]);
            $response->assertSee($url);
            $this->assertSame($bucket['count'], $this->get($url)->assertOk()->viewData('results')->total());
        }
        $this->assertSame($before->all(), $snapshot()->all());
    }

    public function test_no_cheque_overview_for_archive_only_print_unrelated_or_statement_only_access(): void
    {
        $old = $this->receipt('100001', 0);
        DB::table('cheque_tracking_start')->update(['last_cheque_id' => $old->cheque->id, 'last_payment_id' => $old->id]);
        $cash = app(PaymentRegistrationService::class)->registerForInvoice(null, [
            'method' => 'cash', 'amount' => 30_000,
        ], $this->customer->id, $this->actor->id);
        $url = route('account-statements.show', $this->customer);
        $this->get($url)->assertOk()->assertDontSee('data-customer-cheque-summary', false)->assertDontSee('data-cheque-reminders', false)
            ->assertViewHas('openReceipts', fn ($receipts) => $receipts->sole()->id === $cash->id);
        $this->receipt('100002', 0);
        $this->get($url.'?print=1')->assertOk()->assertDontSee('data-customer-cheque-summary', false);
        $this->get(route('account-statements.show', Customer::factory()->create()))
            ->assertOk()->assertDontSee('data-customer-cheque-summary', false)->assertSee('data-cheque-reminders', false);
        $reader = User::factory()->create();
        $reader->assignRole(Role::findOrCreate(AccountStatementAccess::ROLE, 'web'));
        $reader->permissions()->attach(DB::table('permissions')->where('key', 'page.finance.accounts')->value('id'));
        $this->actingAs($reader)->get($url)->assertOk()->assertDontSee('data-customer-cheque-summary', false)
            ->assertDontSee('data-cheque-reminders', false);
        $this->assertNull(app(ChequeFollowUpSummary::class)->sidebar($reader));
    }
}
