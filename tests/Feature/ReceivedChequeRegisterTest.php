<?php

namespace Tests\Feature;

use App\Models\{Cheque, Customer, Invoice, InvoicePayment, SaeidianChequeEntry, User};
use App\Services\{InvoiceChequeSettlement, PaymentRegistrationService, PaymentReportService, ReceivedChequeCollection};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

final class ReceivedChequeRegisterTest extends TestCase
{
    use RefreshDatabase;

    private Customer $customer;
    private User $actor;

    protected function setUp(): void
    {
        parent::setUp();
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

    private function receipt(string $serial, int $days, ?Invoice $invoice = null): InvoicePayment
    {
        return app(PaymentRegistrationService::class)->registerForInvoice($invoice, [
            'method' => 'cheque', 'amount' => 80_000, 'cheque_number' => $serial,
            'cheque_bank_name' => 'ملی', 'cheque_status' => 'registered',
            'received_at' => today('Asia/Tehran')->subDays(20)->toDateString(),
            'due_date' => today('Asia/Tehran')->addDays($days)->toDateString(),
        ], $this->customer->id, $this->actor->id);
    }

    private function page(array $filters = [])
    {
        return $this->get(route('finance.cheques.index', $filters))->assertOk()->assertSessionHasNoErrors();
    }

    public function test_totals_are_per_cheque_and_follow_up_excludes_final_and_unconfirmed_states(): void
    {
        $shared = $this->receipt('003851', 0);
        $shared->allocatedInvoices()->attach([
            $this->invoice('03310')->id => ['amount' => 50_000], $this->invoice('03311')->id => ['amount' => 30_000],
        ]);
        $this->receipt('003852', 1, $this->invoice('03312'));
        $this->receipt('003853', -1);
        $this->receipt('003854', 7)->cheque->update(['collection_state' => 'deposited']);
        $this->receipt('003855', 8);
        foreach (['003856' => 'cleared', '003857' => 'bounced', '003858' => null] as $n => $state) {
            $this->receipt($n, 0)->cheque->update(['collection_state' => $state]);
        }
        $summary = $this->page()->viewData('summary');
        $this->assertSame(8, (int) $summary->sum('qty'));
        $this->assertSame(640_000, (int) $summary->sum('total'));
        foreach (['today' => 1, 'tomorrow' => 1, 'week' => 2, 'past' => 1] as $name => $count) {
            $this->assertSame($count, $this->page(['due' => $name])->viewData('results')->total());
        }
        $results = $this->page(['link' => 'shared', 'q' => '۰۳۳۱۱', 'page' => 2])->viewData('results');
        $this->assertSame(1, $results->currentPage());
        $this->assertSame($shared->cheque->id, $results->sole()->id);
        // The sixth unapplied receipt is bounced. It stays in follow-up until resolved.
        $this->assertSame(5, $this->page(['link' => 'unallocated'])->viewData('results')->total());
        $this->assertSame(1, $this->page(['state' => 'bounced'])->viewData('results')->total());
        $this->assertSame(0, $this->page(['state' => 'bounced', 'link' => 'unallocated'])->viewData('results')->total());
    }

    public function test_legacy_jalali_dates_work_at_both_filter_boundaries_without_rewriting_receipts(): void
    {
        $receipt = $this->receipt('003851', 2);
        $raw = DB::table('cheques')->where('id', $receipt->cheque->id);
        $raw->update(['due_date' => '1405-07-01', 'received_at' => '1405-06-30']);
        $before = $raw->first();
        $filters = [
            'q' => '۰۰۳۸۵۱', 'due_from' => '۱۴۰۵/۰۷/۰۱', 'due_to' => '۱۴۰۵/۰۷/۰۱',
            'received_from' => '۱۴۰۵/۰۶/۳۰', 'received_to' => '۱۴۰۵/۰۶/۳۰',
        ];
        $this->page($filters)->assertSee('۱۴۰۵/۰۷/۰۱')->assertViewHas('results', fn ($r) => $r->total() === 1);
        $this->page(['due_from' => '۱۴۰۵/۰۷/۰۲'])->assertViewHas('results', fn ($r) => $r->total() === 0);
        $this->get(route('finance.cheques.show', $receipt->cheque))->assertOk()->assertSee('۱۴۰۵/۰۶/۳۰');
        $this->assertEquals($before, $raw->first());
    }

    public function test_invalid_or_reversed_filters_do_not_show_a_misleading_report(): void
    {
        $this->getJson(route('finance.cheques.index', ['due_from' => '2026-02-31']))
            ->assertUnprocessable()->assertJsonValidationErrors('due_from');
        $this->getJson(route('finance.cheques.index', ['state' => 'lost']))
            ->assertUnprocessable()->assertJsonValidationErrors('state');
        $this->getJson(route('finance.cheques.index', ['due_from' => '۱۴۰۵/۰۲/۰۲', 'due_to' => '۱۴۰۵/۰۲/۰۱']))
            ->assertUnprocessable()->assertJsonValidationErrors('due_to');
    }

    public function test_previous_cheques_remain_searchable_but_are_not_tasks_or_new_deposits(): void
    {
        $invoice = $this->invoice('03200');
        $old = $this->receipt('100001', -3, $invoice);
        $old->cheque->update(['collection_state' => null]);
        $deposited = $this->receipt('100002', 1);
        $entry = SaeidianChequeEntry::create([
            'kind' => 'deposit', 'cheque_id' => $deposited->cheque->id, 'amount' => 80_000,
            'effective_date' => today()->addDay(), 'party' => 'آزمایشی', 'created_by' => $this->actor->id, 'status' => 'active',
        ]);
        DB::table('cheque_tracking_start')->update([
            'last_payment_id' => $deposited->id, 'last_cheque_id' => $deposited->cheque->id,
        ]);
        $this->page()->assertSee('هنوز چک جدیدی ثبت نشده است')->assertDontSee('۱۰۰۰۰۱');
        // A newly entered cheque can be backdated into the legacy period.
        $new = $this->receipt('100003', -5);
        $before = static fn () => collect(['cheques','invoice_payments','invoice_payment_allocations','customer_ledgers',
            'invoices','customers','saeidian_cheque_entries'])->mapWithKeys(fn ($table) => [$table => DB::table($table)->get()->toJson()]);
        $snapshot = $before();
        $this->page()->assertSee('در انتظار ارجاع به فاکتور')->assertViewHas('results', fn ($r) => $r->sole()->id === $new->cheque->id);
        $this->page(['archive' => '1'])->assertViewHas('results', fn ($r) => $r->total() === 2)
            ->assertSee('وصول نامشخص')->assertSee('در جریان وصول')->assertDontSee('نیازمند بررسی')->assertDontSee('در انتظار ارجاع به فاکتور');
        $this->page(['archive' => '1', 'q' => '۰۳۲۰۰'])->assertViewHas('results', fn ($r) => $r->sole()->id === $old->cheque->id);
        $this->get(route('finance.cheques.show', $old->cheque))->assertOk()->assertSee('فقط برای مشاهده')
            ->assertDontSee('rc-state-form')->assertDontSee('تکمیل شناسه');
        $this->patchJson(route('finance.cheques.collection', $old->cheque), [
            'version' => ReceivedChequeCollection::version($old->cheque), 'collection_state' => 'cleared',
            'collection_date' => \App\Support\SalesActivityFormat::date(now('Asia/Tehran')),
        ])->assertUnprocessable();
        $this->assertSame([$new->cheque->id], Cheque::awaitingCollection()->pluck('id')->all());
        $this->assertSame('active', $entry->fresh()->status);
        $panel = app(InvoiceChequeSettlement::class)->summary($invoice->fresh());
        $this->assertFalse($panel['rows']->sole()['editable']);
        $this->assertSame(20_000, $panel['uncovered']);
        $this->assertSame(100_000, $panel['outstanding']);
        $this->get(route('invoices.show', $invoice->uuid))->assertOk()->assertSee('سابقهٔ قبلی')->assertDontSee('data-collection-control', false);
        $report = app(PaymentReportService::class);
        $filters = ['from' => today()->subMonth()->toDateString(), 'to' => today()->toDateString(),
            'method' => null, 'customer' => null, 'bank' => null];
        $data = $report->report($filters);
        $this->assertSame(['count' => 3, 'amount' => 240_000], $data['totals']['cheque']);
        $this->assertSame(1, collect($data['due'])->sum('count'));
        $this->assertSame($new->id, $report->dueQuery($filters, 'past')->sole('p.id')->id);
        $this->assertSame($snapshot->all(), $before()->all());
    }

    public function test_finance_can_assign_a_confirmed_advance_later_without_a_second_credit(): void
    {
        $store = route('account-statements.payments.store', $this->customer);
        $input = [
            'method' => 'cheque', 'amount' => 80_000, 'cheque_number' => '0012300', 'bank_name' => 'ملت',
            'received_date' => today()->toDateString(), 'due_date' => today()->addMonth()->toDateString(),
            'allocation_mode' => 'manual', 'receipt_token' => (string) \Illuminate\Support\Str::uuid(),
        ];
        $this->post($store, $input)->assertSessionHasErrors('allocations');
        $this->assertDatabaseCount('cheques', 0);
        $this->post($store, $input + ['confirm_credit' => 1])->assertSessionHasNoErrors();
        $payment = InvoicePayment::sole();
        $this->assertSame(80_000, $payment->unappliedAmount());
        $this->page(['link' => 'unallocated'])->assertSee('در انتظار ارجاع به فاکتور');
        $this->get(route('finance.cheques.show', $payment->cheque))->assertOk()->assertSee('تخصیص به فاکتور');
        $invoice = $this->invoice('03313');
        $args = [$this->customer, $payment];
        $version = $this->get(route('account-statements.payments.edit', $args))->assertOk()->viewData('version');
        $balance = fn () => Customer::withBalance()->findOrFail($this->customer->id)->balance;
        $before = $balance();
        $this->put(route('account-statements.payments.update', $args), [
            'operation' => 'allocate', 'allocation_mode' => 'manual', 'version' => $version,
            'allocations' => [$invoice->id => 80_000], 'reason' => 'ارجاع چک پس از صدور فاکتور',
        ])->assertSessionHasNoErrors();
        $this->assertSame(0, $payment->fresh()->unappliedAmount());
        $this->assertSame(20_000, $invoice->fresh()->remaining_amount);
        $this->assertSame($before, $balance());
        $this->assertDatabaseCount('invoice_payments', 1);
        $this->assertDatabaseCount('cheques', 1);
        $this->assertSame(1, DB::table('customer_ledgers')->where('type', 'credit')->count());
        $this->page(['link' => 'unallocated'])->assertViewHas('results', fn ($r) => $r->total() === 0);
        $this->page(['q' => '۰۳۳۱۳'])->assertViewHas('results', fn ($r) => $r->sole()->id === $payment->cheque->id);
    }
}
