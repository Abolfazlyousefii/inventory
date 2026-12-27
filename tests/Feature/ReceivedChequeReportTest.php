<?php

namespace Tests\Feature;

use App\Models\{Cheque, Customer, Invoice, InvoicePayment, User};
use App\Support\{AccountStatementAccess, PermissionCatalog};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PhpOffice\PhpSpreadsheet\Cell\{Cell, DataType, DefaultValueBinder};
use PhpOffice\PhpSpreadsheet\IOFactory;
use Spatie\Permission\Models\{Permission, Role};
use Tests\TestCase;

final class ReceivedChequeReportTest extends TestCase
{
    use RefreshDatabase;

    private Customer $customer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->travelTo(now('Asia/Tehran')->setDate(2026, 12, 27)->setTime(12, 0));
        $this->actingAs(User::factory()->create()->assignRole(Role::findOrCreate('Admin', 'web')));
        $this->customer = Customer::factory()->create(['name' => 'شرکت نمونه']);
    }

    private function cheque(?int $days, int $amount, ?string $state = 'in_hand', ?Customer $customer = null): Cheque
    {
        $payment = InvoicePayment::create([
            'method' => 'cheque', 'amount' => $amount, 'customer_id' => ($customer ?? $this->customer)->id,
            'paid_at' => today()->subMonth(), 'created_by' => auth()->id(),
        ]);

        return $payment->cheque()->create([
            'cheque_number' => 'CH-'.$payment->id, 'amount' => $amount, 'status' => 'registered',
            'collection_state' => $state, 'due_date' => $days === null ? null : today('Asia/Tehran')->addDays($days),
        ]);
    }

    public function test_totals_match_drilldowns_without_counting_shared_or_old_cheques_twice(): void
    {
        $this->cheque(7, 100000);
        $old = $this->cheque(-1, 200000, 'bounced');
        DB::table('cheque_tracking_start')->update(['last_cheque_id' => $old->id, 'last_payment_id' => $old->invoice_payment_id]);
        $shared = $this->cheque(1, 1000);
        foreach (['00671' => 400, '00672' => 600] as $number => $share) {
            $invoice = Invoice::create([
                'uuid' => $number, 'customer_id' => $this->customer->id, 'customer_name' => 'شرکت نمونه',
                'total' => 1500, 'subtotal' => 1500, 'status' => Invoice::STATUS_PENDING_COLLECTION,
                'document_date' => today()->subMonth(),
            ]);
            $shared->payment->allocatedInvoices()->attach($invoice->id, ['amount' => $share]);
        }
        $this->cheque(1, 350, 'deposited');
        $this->cheque(7, 100);
        $this->cheque(8, 200);
        $this->cheque(30, 50);
        foreach ([-1, 0, 31, null] as $days) {
            $this->cheque($days, 6000);
        }
        foreach (['cleared', 'cash_settled', 'replaced', null] as $state) {
            $this->cheque(3, 5000, $state);
        }
        $this->cheque(2, 5000)->update(['amount' => 6000]);
        $this->cheque(2, 5000, 'bounced')->update(['amount' => 6000]);
        $this->cheque(-3, 200, 'bounced');
        $this->cheque(null, 900, 'bounced');
        $this->cheque(2, 500, 'bounced', Customer::factory()->create(['name' => 'شرکت نمونه']));
        $snapshot = static fn () => collect(['cheques', 'customers', 'invoice_payments', 'invoice_payment_allocations', 'customer_ledgers'])
            ->mapWithKeys(fn ($table) => [$table => DB::table($table)->get()->toJson()]);
        $before = $snapshot();
        $response = $this->get(route('finance.cheques.report'))->assertOk();
        $report = $response->viewData('report');
        $this->assertSame(['qty' => 3, 'amount' => 1450], $report['week']);
        $this->assertSame(['qty' => 5, 'amount' => 1700], $report['month']);
        $this->assertSame(['qty' => 3, 'amount' => 1600], $report['bounced']);
        $this->assertCount(4, $report['days']);
        $this->assertSame(350, (int) $report['days']->first()->deposited);
        $this->assertCount(2, $report['customers']);
        $this->assertSame(1100, (int) $report['customers']->first()->total);
        $this->assertSame($this->customer->id, (int) $report['customers']->first()->client_id);
        $week = route('finance.cheques.index', ['due' => 'upcoming', 'due_from' => '2026-12-28', 'due_to' => '2027-01-03', 'sort' => 'due']);
        $customer = route('finance.cheques.index', ['customer_id' => $this->customer->id, 'state' => 'bounced']);
        $response->assertSee($week)->assertSee($customer);
        $this->get($week)->assertOk()->assertViewHas('results', fn ($list) => $list->total() === 3 && $list->sum('amount') === 1450);
        $this->get($customer)->assertOk()->assertViewHas('results', fn ($list) => $list->total() === 2 && $list->sum('amount') === 1100);
        $this->assertEquals($before, $snapshot());
    }

    public function test_print_and_xlsx_show_the_same_summary_and_names_are_text(): void
    {
        $this->cheque(1, 2300000);
        $this->cheque(1, 5400000, 'deposited');
        $this->cheque(30, 3500000);
        $this->cheque(null, 250000, 'bounced', Customer::factory()->create(['name' => '=1+2']));
        $this->cheque(-5, 400000, 'bounced');
        $url = route('finance.cheques.report');
        $this->get($url)->assertOk()->assertSee('شرکت نمونه')->assertSee('۷,۷۰۰,۰۰۰');
        $this->get($url.'?format=print')->assertOk()->assertSee('شرکت نمونه')->assertSee('۷,۷۰۰,۰۰۰')
            ->assertDontSee('href="'.route('finance.cheques.index').'?state=', false)->assertSee('window.print()', false);
        $file = $this->get($url.'?format=xlsx')->assertDownload('received-cheques-2026-12-27.xlsx');
        // Read as a separate consumer. Other exports may leave a global text-only binder in this process.
        $prior = Cell::getValueBinder();
        try {
            Cell::setValueBinder(new DefaultValueBinder());
            $book = IOFactory::load($file->baseResponse->getFile()->getPathname());
        } finally {
            Cell::setValueBinder($prior);
        }
        $this->assertSame(DataType::TYPE_NUMERIC, $book->getSheet(0)->getCell('E3')->getDataType());
        $this->assertSame(['خلاصهٔ مدیریتی', 'تقویم سررسید', 'برگشتی‌های باز'], $book->getSheetNames());
        $this->assertTrue($book->getSheet(0)->getRightToLeft());
        $this->assertSame(7700000, $book->getSheet(0)->getCell('E3')->getValue());
        $this->assertSame(11200000, $book->getSheet(0)->getCell('E4')->getValue());
        $this->assertSame(650000, $book->getSheet(0)->getCell('E5')->getValue());
        $this->assertSame(2300000, $book->getSheet(1)->getCell('C3')->getValue());
        $this->assertSame(5400000, $book->getSheet(1)->getCell('D3')->getValue());
        $this->assertSame(DataType::TYPE_STRING, $book->getSheet(2)->getCell('A4')->getDataType());
        $this->assertSame('=1+2', $book->getSheet(2)->getCell('A4')->getValue());
        $book->disconnectWorksheets();
        $this->getJson($url.'?format=bad')->assertUnprocessable();
    }

    public function test_report_respects_cheque_visibility_and_allows_read_only_finance(): void
    {
        PermissionCatalog::syncToDatabase();
        $url = route('finance.cheques.report');
        $this->actingAs(User::factory()->create());
        foreach (['', '?format=print', '?format=xlsx'] as $query) {
            $this->getJson($url.$query)->assertForbidden();
        }
        $reader = Role::findOrCreate(AccountStatementAccess::ROLE, 'web');
        $reader->givePermissionTo(Permission::where('key', 'page.finance.payments')->firstOrFail());
        $this->actingAs(User::factory()->create()->assignRole($reader));
        $this->get($url)->assertOk()->assertSee('در این بازه چکی سررسید نمی‌شود.')->assertSee('چک برگشتی باز وجود ندارد.');
        $this->get($url.'?format=print')->assertOk();
        $this->get($url.'?format=xlsx')->assertDownload();
    }
}
