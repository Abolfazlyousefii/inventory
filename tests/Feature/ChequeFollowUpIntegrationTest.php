<?php

namespace Tests\Feature;

use App\Models\{Cheque, Customer, InvoicePayment, SaeidianChequeEntry, User};
use App\Services\{ChequeCollectionProjection, ChequeCoverage, InvoiceChequeSettlement, PaymentReportService};
use App\Support\{JalaliDate, PermissionCatalog};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\{Permission, Role};
use Tests\TestCase;

class ChequeFollowUpIntegrationTest extends TestCase
{
    use RefreshDatabase;

    private User $actor;
    private Customer $customer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->actor = User::factory()->create();
        $this->actor->assignRole(Role::findOrCreate('admin', 'web'));
        $this->actingAs($this->actor);
        $this->customer = Customer::factory()->create();
    }

    private function cheque(?string $state, string $status = 'registered', int $days = -1): Cheque
    {
        $payment = InvoicePayment::create([
            'method' => 'cheque', 'amount' => 100, 'customer_id' => $this->customer->id,
            'paid_at' => now()->subDays(10), 'created_by' => $this->actor->id,
        ]);
        return $payment->cheque()->create([
            'amount' => 100, 'collection_state' => $state, 'status' => $status,
            'cheque_number' => 'TEST-'.$payment->id, 'due_date' => now('Asia/Tehran')->addDays($days)->toDateString(),
        ]);
    }

    private function deposit(Cheque $cheque, string $status): SaeidianChequeEntry
    {
        return SaeidianChequeEntry::create([
            'kind' => 'deposit', 'cheque_id' => $cheque->id, 'amount' => 100,
            'effective_date' => today(), 'party' => 'آزمایشی', 'created_by' => $this->actor->id, 'status' => $status,
        ]);
    }

    public function test_receipt_history_stays_complete_while_due_buckets_exclude_final_states_and_isolate_unknowns(): void
    {
        $this->cheque('cleared');
        $this->cheque('bounced', days: 2);
        $this->cheque(null, 'cleared');
        $this->cheque(null, 'returned');
        $this->cheque(null, 'bounced');
        $this->cheque('in_hand');
        $this->cheque(null);
        $this->deposit($this->cheque(null), 'active');
        $this->deposit($this->cheque('in_hand'), 'settled');
        $legacy = $this->cheque('deposited');
        $raw = str_replace('/', '-', JalaliDate::date(now('Asia/Tehran')->addDays(3)));
        DB::table('cheques')->where('id', $legacy->id)->update(['due_date' => $raw]);

        $filters = ['from' => today()->subMonth()->toDateString(), 'to' => today()->addDay()->toDateString(),
            'method' => null, 'customer' => null, 'bank' => null];
        $service = app(PaymentReportService::class);
        $report = $service->report($filters);
        $this->assertSame(['count' => 10, 'amount' => 1000], $report['totals']['cheque']);
        $due = collect($report['due'])->keyBy('key');
        $this->assertSame(2, $due['past']['count']);
        $this->assertSame(1, $due['week']['count']);
        $this->assertSame(2, $due['review']['count']);
        $this->assertSame(5, $due->sum('count'));
        $this->assertSame(3, Cheque::returned()->count());
        $this->assertSame(5, Cheque::awaitingCollection()->count());
        $this->assertSame($legacy->invoice_payment_id, $service->dueQuery($filters, 'week')->value('p.id'));
        $this->assertSame($raw, DB::table('cheques')->where('id', $legacy->id)->value('due_date'));

        $sqlStates = DB::table('cheques as c')->select('c.id')
            ->selectRaw(ChequeCollectionProjection::stateSql().' AS projected')->pluck('projected', 'id');
        foreach (Cheque::with('depositEntry')->get() as $cheque) {
            $this->assertSame(InvoiceChequeSettlement::state($cheque), $sqlStates[$cheque->id]);
        }
        $this->getJson(route('finance.reports.receipts.detail', ['scope' => 'due', 'bucket' => 'review']))
            ->assertOk()->assertJsonPath('total', 2)->assertJsonPath('rows.0.collection_label', 'نیازمند بررسی');
        $this->get(route('finance.reports.receipts.export', ['scope' => 'due', 'bucket' => 'review', 'format' => 'print']))
            ->assertOk()->assertSee('نیازمند بررسی');
    }

    public function test_calendar_links_require_eligibility_and_do_not_create_entries_or_change_bank_states(): void
    {
        $available = $this->cheque('in_hand');
        $returned = $this->cheque('bounced');
        $settled = $this->cheque('cleared');
        $active = $this->deposit($this->cheque('in_hand'), 'active');
        $url = route('finance.saeidian-cheques.index');
        $this->get($url.'?cheque_id='.$available->id)->assertOk()
            ->assertViewHas('cheques', fn ($list) => $list->count() === 1 && $list->first()->is($available))
            ->assertSee('const preselected', false);
        foreach ([$returned, $settled, $active->cheque] as $blocked) {
            $this->get($url.'?cheque_id='.$blocked->id)->assertOk()
                ->assertViewHas('cheques', fn ($list) => $list->isEmpty());
        }
        $this->get($url.'?month='.substr(JalaliDate::date($active->calendarDate()), 0, 7).'&entry_id='.$active->id)
            ->assertOk()->assertSee('data-entry-id="'.$active->id.'"', false)->assertSee('linkedEntry.scrollIntoView', false);
        $this->post($url, ['kind' => 'deposit', 'cheque_id' => $returned->id, 'deposited_confirmation' => 1])
            ->assertSessionHasErrors('cheque_id');
        $this->assertDatabaseCount('saeidian_cheque_entries', 1);
        $active->cheque->update(['collection_state' => 'bounced']);
        $this->assertSame(0, app(ChequeCoverage::class)->day(collect([$active]), $active->calendarDate())['incoming']);
        $this->assertSame('active', $active->fresh()->status);
    }

    public function test_management_tool_uses_existing_cheque_page_access(): void
    {
        $this->get(route('finance.operations.index'))->assertOk()->assertSee('مدیریت چک‌های دریافتی')
            ->assertSee(route('finance.cheques.index'), false);
        PermissionCatalog::syncToDatabase();
        $reader = User::factory()->create();
        $role = Role::findOrCreate('OperationsReaderOnly', 'web');
        $role->givePermissionTo(Permission::where('key', 'page.finance.accounts')->firstOrFail());
        $reader->assignRole($role);
        $this->actingAs($reader)->get(route('finance.operations.index'))->assertOk()
            ->assertDontSee('مدیریت چک‌های دریافتی');
    }
}
