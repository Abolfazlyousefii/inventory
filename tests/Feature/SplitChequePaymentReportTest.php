<?php

namespace Tests\Feature;

use App\Exports\PaymentReportExport;
use App\Models\{Cheque, Customer, Invoice, InvoicePayment, User};
use App\Services\{PaymentRegistrationService, PaymentReportService, ReceivedChequeCollection};
use App\Support\SalesActivityFormat as Fmt;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

final class SplitChequePaymentReportTest extends TestCase
{
    use RefreshDatabase;

    private InvoicePayment $payment;
    private PaymentReportService $service;
    private array $filters;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->travelTo(now('Asia/Tehran')->setDate(2026, 12, 27)->setTime(12, 0));
        $actor = User::factory()->create();
        $this->actingAs($actor->assignRole(Role::findOrCreate('Admin', 'web')));
        $this->payment = app(PaymentRegistrationService::class)->registerForInvoice(null, [
            'method'=>'cheque', 'amount'=>100_000, 'cheque_number'=>'001022', 'cheque_bank_name'=>'ملی',
            'cheque_status'=>'registered', 'received_at'=>'2026-12-01', 'due_date'=>'2026-12-24',
        ], Customer::factory()->create()->id, $actor->id);
        $this->service = app(PaymentReportService::class);
        $this->filters = ['from'=>'2026-12-01', 'to'=>'2026-12-01', 'customer'=>null, 'method'=>null, 'bank'=>null];
    }

    private function split(Cheque $parent, int $cash, array $new): void
    {
        $parent->forceFill(['collection_state'=>'bounced', 'collection_date'=>today(), 'collection_revision'=>1])->save();
        $this->postJson(route('finance.cheques.resolution', $parent), [
            'kind'=>'split', 'date'=>Fmt::date(today()), 'confirmed'=>1, 'version'=>ReceivedChequeCollection::version($parent->fresh()),
            'cash_amount'=>$cash, 'cash_reference'=>$cash ? 'R0007' : null,
            'replacements'=>array_map(fn ($row) => [
                'number'=>$row[0], 'bank'=>$row[1], 'amount'=>$row[2], 'due_date'=>Fmt::date(today()->addDays($row[3])),
            ], $new),
        ])->assertOk();
    }

    private function snapshot(): array
    {
        return collect(['customer_ledgers', 'invoice_payments', 'invoice_payment_allocations', 'invoices', 'customers'])
            ->mapWithKeys(fn ($table) => [$table=>DB::table($table)->get()->toJson()])->all();
    }

    public function test_combined_receipt_is_not_reposted_and_due_details_only_show_each_cheques_own_invoice_shares(): void
    {
        $invoices = collect(['03411', '03412'])->map(fn ($uuid) => Invoice::create([
            'uuid'=>$uuid, 'customer_id'=>$this->payment->customer_id, 'customer_name'=>'نمونه',
            'total'=>100_000, 'subtotal'=>100_000, 'status'=>Invoice::STATUS_PENDING_COLLECTION,
            'document_date'=>today()->subMonth(),
        ]));
        $this->payment->allocatedInvoices()->attach([
            $invoices[1]->id=>['amount'=>35_000], $invoices[0]->id=>['amount'=>55_000],
        ]);
        $before = $this->snapshot();
        $this->split($this->payment->cheque, 20_000, [
            ['0041', 'ملت', 45_000, 1], ['0042', 'سپه', 35_000, 6],
        ]);

        $report = $this->service->report($this->filters);
        $this->assertSame(['count'=>1,'amount'=>100_000], $report['totals']['cheque']);
        $this->assertSame(['count'=>0,'amount'=>0], $report['totals']['cash']);
        $this->assertSame('2026-12-01', $report['trend'][0]['day']);
        $this->assertSame(0, $report['duplicate_cheque_payments']);
        $week = collect($report['due'])->firstWhere('key', 'week');
        $this->assertSame(2, $week['count']);
        $this->assertSame(80_000, $week['amount']);
        $summary = $this->service->rows($this->service->received($this->filters))->get();
        $this->service->attachAllocations($summary);
        $this->assertSame('001022', $summary->sole()->cheque_number);
        $this->assertSame('split', $summary->sole()->collection_status);
        $this->assertSame(10_000, $summary->sole()->unallocated_amount);
        $this->assertCount(2, $summary->sole()->allocations);
        $rows = $this->service->rows($this->service->dueQuery($this->filters, 'week'))->get();
        $this->service->attachAllocations($rows);
        $this->assertSame(['0041', '0042'], $rows->pluck('cheque_number')->all());
        $this->assertSame([45_000, 35_000], $rows->pluck('amount')->map(fn ($a) => (int) $a)->all());
        $this->assertSame(35_000, collect($rows[0]->allocations)->firstWhere('invoice_id', $invoices[0]->id)->amount);
        $this->assertSame(10_000, collect($rows[0]->allocations)->firstWhere('invoice_id', $invoices[1]->id)->amount);
        $this->assertSame(0, $rows[0]->unallocated_amount);
        $this->assertSame(25_000, collect($rows[1]->allocations)->sole()->amount);
        $this->assertSame(10_000, $rows[1]->unallocated_amount);
        $this->assertSame(80_000, array_sum(array_column((new PaymentReportExport($rows))->array(), 4)));
        $this->getJson(route('finance.reports.receipts.detail', ['scope'=>'due', 'bucket'=>'week', 'bank'=>'سپه']))
            ->assertOk()->assertJsonPath('total', 1)->assertJsonPath('rows.0.cheque_number', '0042')
            ->assertJsonPath('rows.0.allocations.0.amount', 25_000);
        $this->assertSame($before, $this->snapshot());
    }

    public function test_nested_split_has_separate_maturities_and_reconciles_invalid_children_as_one_conflict(): void
    {
        $before = $this->snapshot();
        $this->split($this->payment->cheque, 0, [['101', 'ملت', 40_000, 0], ['102', 'سپه', 60_000, 10]]);
        $this->split(Cheque::where('cheque_number', '101')->sole(), 15_000, [['103', 'ملت', 25_000, 0]]);
        $data = $this->service->report($this->filters);
        $due = collect($data['due'])->keyBy('key');
        $this->assertSame(100_000, $data['totals']['cheque']['amount']);
        $this->assertSame(25_000, $due['today']['amount']);
        $this->assertSame(60_000, $due['later']['amount']);
        $this->assertSame(0, $due['review']['count']);
        $this->assertSame('103', $this->service->rows($this->service->dueQuery($this->filters, 'today'))->sole()->cheque_number);
        $this->assertSame('102', $this->service->rows($this->service->dueQuery($this->filters, 'later'))->sole()->cheque_number);
        Cheque::where('cheque_number', '102')->update(['collection_state'=>'cleared']);
        $this->assertSame(25_000, collect($this->service->report($this->filters)['due'])->sum('amount'));
        Cheque::where('cheque_number', '103')->update(['amount'=>29_000]);
        $invalid = $this->service->report($this->filters);
        $this->assertSame(1, $invalid['duplicate_cheque_payments']);
        $this->assertSame(100_000, collect($invalid['due'])->firstWhere('key', 'review')['amount']);
        $this->assertSame(1, collect($invalid['due'])->sum('count'));
        $this->assertSame('conflict', $this->service->rows($this->service->dueQuery($this->filters, 'review'))->sole()->collection_status);
        $this->assertSame($before, $this->snapshot());
    }
}
