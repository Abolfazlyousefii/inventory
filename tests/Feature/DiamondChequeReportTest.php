<?php

namespace Tests\Feature;

use App\Models\{Cheque, Customer, Invoice, InvoicePayment, SaeidianChequeEntry, User};
use App\Services\SalesWorkflow\DiamondChequeReport;
use App\Support\ActivityLogger;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class DiamondChequeReportTest extends TestCase
{
    use RefreshDatabase;

    private Customer $customer;
    private User $actor;
    private DiamondChequeReport $service;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(now('Asia/Tehran')->setDate(2026, 12, 29)->setTime(12, 0));
        $this->actor = User::factory()->create();
        $this->customer = Customer::factory()->create(['name' => 'مشتری آزمایشی']);
        $this->service = app(DiamondChequeReport::class);
    }

    private function cheque(int $amount, ?string $state, string $number, ?string $due = '2026-12-28', ?Customer $owner = null): Cheque
    {
        $payment = InvoicePayment::create([
            'method' => 'cheque', 'amount' => $amount, 'customer_id' => ($owner ?? $this->customer)->id,
            'paid_at' => today()->subMonth(), 'created_by' => $this->actor->id,
        ]);

        return $payment->cheque()->create([
            'cheque_number' => $number, 'amount' => $amount, 'status' => 'registered',
            'collection_state' => $state, 'due_date' => $due,
        ]);
    }

    private function deposit(string $number, int $amount, array $fields = []): SaeidianChequeEntry
    {
        return SaeidianChequeEntry::create($fields + [
            'kind' => 'deposit', 'cheque_number' => $number, 'amount' => $amount, 'status' => 'active',
            'effective_date' => '2026-12-28', 'created_by' => $this->actor->id, 'party' => 'مشتری آزمایشی',
            'notes' => 'ورود مستند از خروجی حسابداری نمونه؛ کد ۱۲؛ مشتری ERP '.$this->customer->id.'؛ وضعیت مبدأ: نزد بانک؛ سایر توضیحات',
        ]);
    }

    public function test_totals_separate_unverified_and_bounced_papers_and_count_each_instrument_once(): void
    {
        $id = $this->customer->id;
        $empty = Customer::factory()->create();
        $this->cheque(501, null, '111111');
        $archive = $this->cheque(340, null, '123045', '1405-09-14');
        $this->deposit('123045', 340, ['cheque_id' => $archive->id]);
        DB::table('cheque_tracking_start')->update(['last_cheque_id' => $archive->id,
            'last_payment_id' => $archive->invoice_payment_id]);
        $shared = $this->cheque(1000, 'in_hand', '۱۲۳۴۵۶');
        foreach (['00671' => 400, '00672' => 600] as $number => $share) {
            $invoice = Invoice::create([
                'uuid' => $number, 'customer_id' => $id, 'customer_name' => 'مشتری آزمایشی',
                'total' => 1500, 'subtotal' => 1500, 'status' => Invoice::STATUS_PENDING_COLLECTION,
                'document_date' => today()->subMonth(),
            ]);
            $shared->payment->allocatedInvoices()->attach($invoice->id, ['amount' => $share]);
        }
        $this->cheque(60, 'deposited', '909909', '2026-12-29');
        $this->cheque(200, 'in_hand', '909120', null);
        $this->cheque(43, 'bounced', '909212');
        $this->cheque(10, 'in_hand', '909505')->update(['amount' => 11]);
        foreach (['cleared', 'cash_settled', 'replaced'] as $state) {
            $this->cheque(9000, $state, '123011')->update(['status' => 'returned']);
        }
        $this->cheque(9000, 'in_hand', '909505', null, Customer::factory()->create());

        $snapshot = static fn () => collect(['cheques', 'invoice_payments', 'invoice_payment_allocations',
            'customer_ledgers', 'customers', 'saeidian_cheque_entries'])
            ->mapWithKeys(fn ($table) => [$table => DB::table($table)->get()->toJson()]);
        $before = $snapshot();
        $report = $this->service->forCustomers([$id, $empty->id, $id]);
        $this->assertEquals($before, $snapshot());
        $this->assertCount(2, $report);
        $this->assertSame([], $report[$empty->id]['items']);
        $row = $report[$id];
        $this->assertSame(1200, $row['in_hand']);
        $this->assertSame(400, $row['deposited']);
        $this->assertSame(1340, $row['overdue']);
        $this->assertSame(43, $row['bounced']);
        $this->assertSame(512, $row['unknown']);
        $this->assertCount(7, $row['items']);
        $this->assertSame([
            'state' => 'deposited', 'amount' => 340, 'due_on' => '2026-12-05',
            'source' => 'archive', 'id' => $archive->id, 'suffix' => '3045',
        ], $row['items'][0]);
        $this->assertContains('3456', array_column($row['items'], 'suffix'));
        $this->assertNull(last($row['items'])['due_on']);
        $shared->update(['collection_state' => 'cleared']);
        $this->assertSame(200, $this->service->forCustomers([$id])[$id]['in_hand']);
    }

    public function test_bank_imports_use_specific_customer_data_and_do_not_reopen_or_duplicate_receipts(): void
    {
        $id = $this->customer->id;
        $other = Customer::factory()->create(['name' => 'مشتری آزمایشی']);
        $this->cheque(400, 'cleared', '009876');
        $copy = $this->deposit('۸۷/۹۸۷۶', 400);
        $this->deposit('805123', 200, ['notes' => 'مشتری آزمایشی']);
        $closed = $this->deposit('805124', 100, ['status' => 'settled']);
        $this->deposit('805125', 150, ['notes' => 'ورود مستند از خروجی حسابداری نمونه؛ مشتری ERP '.$id.'؛ وضعیت مبدأ: خرج شده؛']);
        $issued = $this->deposit('805126', 120, ['kind' => 'issued']);
        $bank = $this->deposit('805127', 50);
        $repeat = $this->deposit('123/0805127', 50);
        $this->deposit('805130', 800); // Editable notes alone cannot assign a deposit.
        $entry = $this->deposit('805128', 500);
        $spent = $this->deposit('805129', 300);
        foreach ([$entry, $spent, $copy, $closed, $issued, $bank, $repeat] as $record) {
            ActivityLogger::logForActor($this->actor->id, 'saeidian_cheque.created', $record, 'ورود از حسابداری', [
                'source' => 'accounting_excel_20261205', 'customer_id' => $record === $entry ? $other->id : $id,
                'external_cheque' => true, 'source_status' => $record === $spent ? 'خرج شده' : 'نزد بانک', 'amount' => $record->amount,
                'due_date' => '2026-12-28',
            ]);
        }
        $rows = $this->service->forCustomers([$id, $other->id]);
        $this->assertSame(50, $rows[$id]['deposited']);
        $this->assertSame(500, $rows[$other->id]['deposited']);
        $this->assertSame(500, $rows[$other->id]['overdue']);
        $this->assertSame('calendar', $rows[$other->id]['items'][0]['source']);
        $this->assertSame('5128', $rows[$other->id]['items'][0]['suffix']);
        $entry->update(['status' => 'settled']);
        $this->assertSame([], $this->service->forCustomers([$other->id])[$other->id]['items']);
        $this->assertSame([], $this->service->forCustomers([]));
    }
}
