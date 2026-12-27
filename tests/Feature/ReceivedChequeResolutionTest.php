<?php

namespace Tests\Feature;

use App\Models\{Cheque, Customer, Invoice, InvoicePayment, User};
use App\Services\{InvoiceChequeSettlement as Settlement, PaymentRegistrationService, PaymentReportService, ReceivedChequeCollection, ReceivedChequeRegister, ReceivedChequeReport};
use App\Support\{AccountStatementAccess, SalesActivityFormat as Fmt};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

final class ReceivedChequeResolutionTest extends TestCase
{
    use RefreshDatabase;

    private InvoicePayment $payment;
    private Cheque $cheque;
    private string $url;

    protected function setUp(): void
    {
        parent::setUp();
        $user = User::factory()->create();
        $user->assignRole(Role::findOrCreate('Admin', 'web'));
        $this->actingAs($user);
        $this->payment = app(PaymentRegistrationService::class)->registerForInvoice(null, [
            'method'=>'cheque', 'amount'=>80_000, 'cheque_number'=>'003851', 'cheque_bank_name'=>'ملی',
            'cheque_status'=>'registered', 'received_at'=>today()->subDays(10)->toDateString(),
            'due_date'=>today()->subDays(4)->toDateString(),
        ], Customer::factory()->create()->id, $user->id);
        $this->cheque = $this->payment->cheque;
        $this->cheque->forceFill(['collection_state'=>'bounced', 'collection_date'=>today()->subDays(3),
            'collection_revision'=>1, 'image'=>'original.png'])->save();
        $this->url = route('finance.cheques.resolution', $this->cheque);
    }

    private function input(string $kind): array
    {
        return [
            'version'=>ReceivedChequeCollection::version($this->cheque->fresh()), 'kind'=>$kind, 'confirmed'=>1,
            'date'=>Fmt::date(today('Asia/Tehran')), 'note'=>'پیگیری آزمایشی',
        ] + match ($kind) {
            'replace'=>['bank'=>'ملت','number'=>'۰۰۲۸۹۳','due_date'=>Fmt::date(today('Asia/Tehran')->addDays(4))],
            'cash'=>['cash_reference'=>'۰۸۹۱'],
            default=>[],
        };
    }

    private function snapshot(): array
    {
        return collect(['customer_ledgers', 'invoice_payments', 'invoice_payment_allocations', 'invoices', 'customers'])
            ->mapWithKeys(fn ($table) => [$table=>DB::table($table)->get()->toJson()])->all();
    }

    private function invoice(): Invoice
    {
        return Invoice::create(['uuid'=>(string)Str::uuid(), 'customer_id'=>$this->payment->customer_id,
            'customer_name'=>'آزمایشی', 'total'=>100_000, 'subtotal'=>100_000,
            'status'=>Invoice::STATUS_PENDING_COLLECTION, 'document_date'=>today()->subMonth()]);
    }

    private function splitInput(): array
    {
        $base = ['bank'=>'ملت', 'due_date'=>Fmt::date(today('Asia/Tehran')->addDays(2))];
        return $this->input('split') + [
            'cash_amount'=>'۲۰٬۰۰۰', 'cash_reference'=>'۰۹۵۵',
            'replacements'=>[
                $base + ['amount'=>'۳۰,۰۰۰', 'number'=>'۰۰۴۴۰۱'],
                $base + ['amount'=>30_000, 'number'=>'004402'],
            ],
        ];
    }

    public function test_combined_settlement_slices_each_invoice_without_duplicate_credit_and_locks_each_branch(): void
    {
        $one = $this->invoice();
        $two = $this->invoice();
        $this->payment->allocatedInvoices()->attach([$two->id=>['amount'=>40_000], $one->id=>['amount'=>35_000]]);
        $before = $this->snapshot();
        $input = $this->splitInput();
        $ids = $this->postJson($this->url, $input)->assertOk()->json('replacement_ids');
        $this->postJson($this->url, $input)->assertUnprocessable();
        $this->assertCount(2, $ids);
        $this->assertDatabaseCount('cheque_resolution_parts', 3);
        $this->assertSame(2, Cheque::awaitingCollection()->count());
        $this->assertSame(1, InvoicePayment::count());
        $this->assertSame(5000, (int) app(ReceivedChequeRegister::class)->current()->sum('unallocated'));
        $matching = fn ($filter) => app(ReceivedChequeRegister::class)->current($filter)->orderBy('id')->pluck('id')->all();
        $this->assertSame([$ids[0]], $matching(['q'=>$one->uuid]));
        $this->assertSame($ids, $matching(['q'=>$two->uuid]));
        $this->assertSame([$ids[0]], $matching(['link'=>'shared']));
        $this->get(route('finance.cheques.index', ['link'=>'unallocated']))->assertOk()
            ->assertViewHas('results', fn ($rows) => $rows->total() === 1);
        $this->get(route('finance.cheques.show', $ids[1]))->assertOk()->assertSee('۰۰۴۴۰۱')->assertSee('۰۹۵۵')
            ->assertSee('۲۵,۰۰۰')->assertDontSee('۳۵,۰۰۰');
        $this->get(route('account-statements.documents.payments.show', $this->payment))->assertOk()
            ->assertSee('۰۰۴۴۰۱')->assertSee('۰۰۴۴۰۲')->assertSee('۰۹۵۵');
        $this->get(route('account-statements.show', $this->payment->customer_id))->assertOk()->assertSee('۵,۰۰۰');
        $panel = fn ($invoice) => app(Settlement::class)->summary($invoice->fresh());
        $this->assertSame(20_000, $panel($one)['totals']['cash_settled']['amount']);
        $this->assertSame(15_000, $panel($one)['unconfirmed']);
        $this->assertSame(80_000, $panel($one)['outstanding']);
        $this->assertSame(40_000, $panel($two)['unconfirmed']);
        $this->assertSame(40_000, $panel($two)['rows']->sum('share'));
        $this->get(route('invoices.show', $one->uuid))->assertOk()->assertSee('بخش نقدی')->assertSee('۰۰۴۴۰۱')
            ->assertDontSee('۰۰۴۴۰۲');
        $this->patchJson(route('invoices.cheques.collection', [$one->uuid, $ids[0]]), [
            'version'=>$panel($one)['rows']->firstWhere('state','in_hand')['version'],
            'collection_state'=>'cleared', 'collection_date'=>Fmt::date(today('Asia/Tehran')),
        ])->assertRedirect(route('invoices.show', $one->uuid).'#invoice-cheques');
        $this->assertSame(65_000, $panel($one)['outstanding']);
        $this->assertSame(85_000, $panel($two)['outstanding']);
        $this->assertSame(25_000, $panel($two)['unconfirmed']);
        $this->assertSame($before, $this->snapshot());
    }

    public function test_invalid_split_fails_atomically_even_if_a_later_cheque_is_invalid(): void
    {
        $before = $this->snapshot();
        $valid = $this->splitInput();
        foreach ([
            ['cash_amount'=>'۲۰۰۰۱'], ['cash_amount'=>-1], ['cash_reference'=>' '], ['cash_amount'=>true],
            ['replacements'=>[]], ['replacements'=>[$valid['replacements'][0]]],
            ['replacements'=>[1=>['number'=>'004401']]], ['replacements'=>[1=>['amount'=>-1]]],
            ['replacements'=>[1=>['amount'=>'۳۰٫۰۰۰']]], ['replacements'=>[1=>['amount'=>'3e4']]],
            ['replacements'=>[1=>['due_date'=>Fmt::date(today()->subDays(2))]]],
            ['replacements'=>[1=>['number'=>'۰۰۳۸۵۱', 'bank'=>'ملي']]],
            ['replacements'=>[1=>['bank'=>'', 'sayad_status'=>'bad']]],
        ] as $invalid) {
            $input = array_replace_recursive($valid, $invalid);
            if (isset($invalid['replacements']) && !isset($invalid['replacements'][1])) $input['replacements'] = $invalid['replacements'];
            $this->postJson($this->url, $input)->assertUnprocessable();
            $this->assertDatabaseCount('cheques', 1);
            $this->assertDatabaseCount('cheque_resolution_parts', 0);
            $this->assertDatabaseCount('cheque_resolutions', 0);
            $this->assertSame('bounced', $this->cheque->fresh()->collection_state);
        }
        $this->assertSame($before, $this->snapshot());
    }

    public function test_split_receipt_can_be_assigned_later_but_not_edited_or_reassigned_while_bounced(): void
    {
        $invoice = $this->invoice();
        $input = $this->splitInput();
        $input['cash_amount'] = 0;
        $input['replacements'][1]['amount'] = 50_000;
        $ids = $this->postJson($this->url, $input)->assertOk()->json('replacement_ids');
        $payment = $this->payment;
        $args = [$payment->customer_id, $payment];
        $edit = route('account-statements.payments.edit', $args);
        $update = route('account-statements.payments.update', $args);
        $before = DB::table('customer_ledgers')->get()->toJson();
        $assign = ['operation'=>'allocate', 'allocation_mode'=>'manual', 'allocations'=>[$invoice->id=>80_000], 'reason'=>'ارجاع دریافت به فاکتور'];
        $first = $this->get($edit)->assertOk()->assertViewHas('canAllocate', true)
            ->assertViewHas('collectionProtected', true)->assertViewHas('managementIssue', false);
        $this->cheque = Cheque::findOrFail($ids[1]);
        $this->patchJson(route('finance.cheques.collection', $ids[1]), [
            'version'=>ReceivedChequeCollection::version($this->cheque), 'collection_state'=>'bounced',
            'reason'=>'کسری موجودی', 'collection_date'=>Fmt::date(today('Asia/Tehran')),
        ])->assertOk();
        $this->putJson($update, $assign + ['version'=>$first->viewData('version')])->assertJsonValidationErrors('version');
        $second = $this->get($edit)->assertOk()->assertViewHas('canAllocate', false);
        $this->putJson($update, $assign + ['version'=>$second->viewData('version')])->assertJsonValidationErrors('allocations');
        $this->postJson(route('finance.cheques.resolution', $ids[1]), $this->input('replace'))->assertOk();
        $third = $this->get($edit)->assertOk()->assertViewHas('canAllocate', true);
        $this->put($update, $assign + ['version'=>$third->viewData('version')])->assertSessionHasNoErrors();
        $this->assertSame(0, $payment->fresh()->unappliedAmount());
        $this->assertSame(80_000, app(Settlement::class)->summary($invoice->fresh())['unconfirmed']);
        $this->assertSame($before, DB::table('customer_ledgers')->get()->toJson());
    }

    public function test_waiting_replacement_and_cash_do_not_post_or_move_any_money(): void
    {
        $one = $this->invoice();
        $two = $this->invoice();
        $this->payment->allocatedInvoices()->attach([$one->id=>['amount'=>35_000], $two->id=>['amount'=>40_000]]);
        $before = $this->snapshot();
        $firstId = $this->cheque->id;
        $firstUrl = $this->url;
        $waiting = $this->input('waiting');
        $this->postJson($firstUrl, $waiting)->assertOk();
        $this->postJson($firstUrl, $waiting)->assertUnprocessable();
        $this->assertSame(today()->subDays(3)->toDateString(), $this->cheque->fresh()->collection_date->toDateString());
        $this->assertSame(1, app(ReceivedChequeReport::class)->summary()['bounced']['qty']);
        $this->postJson($firstUrl, array_replace($this->input('recover'), ['date'=>Fmt::date(today()->subDay())]))->assertUnprocessable();
        $input = $this->input('replace');
        $id = $this->postJson($firstUrl, $input)->assertOk()->json('replacement_id');
        $this->postJson($firstUrl, $input)->assertUnprocessable();
        $this->assertSame('original.png', $this->cheque->fresh()->image);
        $this->assertSame('replaced', Settlement::state($this->cheque->fresh()));
        $this->assertSame($before, $this->snapshot());
        $this->cheque = $this->payment->fresh()->cheque;
        $this->assertSame($id, $this->cheque->id);
        $this->assertNull($this->cheque->image);
        $this->assertSame('002893', $this->cheque->cheque_number);
        $this->assertTrue(Settlement::protectsReceipt($this->cheque));
        $this->assertSame(1, Cheque::awaitingCollection()->count());
        $this->assertSame($id, app(ReceivedChequeRegister::class)->current(['q'=>'۰۰۳۸۵۱'])->sole()->id);
        $this->get(route('finance.cheques.show', $id))->assertOk()->assertSee('۰۰۳۸۵۱')->assertSee('پیگیری آزمایشی');
        $this->get(route('finance.cheques.show', $firstId))->assertOk()->assertSee('۰۰۲۸۹۳')->assertDontSee('rc-state-form');
        $this->assertSame(35_000, app(Settlement::class)->summary($one)['totals']['in_hand']['amount']);
        $this->assertSame(40_000, app(Settlement::class)->summary($two)['totals']['in_hand']['amount']);
        $summary = app(ReceivedChequeReport::class)->summary();
        $this->assertSame(0, $summary['bounced']['qty']);
        $this->assertSame(80_000, $summary['week']['amount']);
        $report = app(PaymentReportService::class);
        $date = today()->subDays(10)->toDateString();
        $filters = ['from'=>$date, 'to'=>$date, 'method'=>'cheque', 'bank'=>null, 'customer'=>null];
        $this->assertSame('in_hand', $report->rows($report->received($filters))->sole()->collection_status);
        $this->assertSame(80_000, (int) $report->report($filters)['totals']['cheque']['amount']);
        $this->url = route('finance.cheques.resolution', $id);
        $this->postJson($this->url, $this->input('cash'))->assertUnprocessable();
        $this->patchJson(route('finance.cheques.collection', $id), [
            'collection_state'=>'bounced','collection_date'=>Fmt::date(today('Asia/Tehran')), 'reason'=>'عدم پرداخت',
            'version'=>ReceivedChequeCollection::version($this->cheque->fresh()),
        ])->assertOk();
        $this->postJson($this->url, $this->input('cash'))->assertOk();
        $this->postJson($this->url, $this->input('recover'))->assertUnprocessable();
        $this->assertSame('cash_settled', Settlement::state($this->cheque->fresh()));
        $this->assertSame(0, app(Settlement::class)->summary($two)['unconfirmed']);
        $this->assertSame(0, Cheque::awaitingCollection()->count());
        $this->assertSame(0, Cheque::returned()->count());
        $this->assertDatabaseCount('cheque_resolutions', 3);
        $this->assertDatabaseHas('cheque_resolutions', ['cheque_id'=>$id,'cash_reference'=>'0891']);
        $this->get(route('finance.cheques.show', $id))->assertOk()->assertSee('۰۸۹۱')->assertDontSee('rc-state-form')->assertSee('تخصیص به فاکتور');
        $this->get(route('finance.cheques.index'))->assertOk()->assertSee('تسویه نقدی');
        $this->assertSame($before, $this->snapshot());
    }

    public function test_bounced_payment_cannot_be_applied_until_resolved_and_cash_then_remains_allocatable(): void
    {
        $invoice = $this->invoice();
        $args = [$this->payment->customer_id, $this->payment];
        $edit = route('account-statements.payments.edit', $args);
        $update = route('account-statements.payments.update', $args);
        $before = DB::table('customer_ledgers')->get()->toJson();
        $input = ['operation'=>'allocate', 'allocation_mode'=>'manual',
            'allocations'=>[$invoice->id=>80_000], 'reason'=>'تخصیص دریافت قبلی'];
        $first = $this->get($edit)->assertOk()->assertViewHas('canAllocate', false);
        $this->putJson($update, $input + ['version'=>$first->viewData('version')])->assertJsonValidationErrors('allocations');
        $this->postJson($this->url, $this->input('cash'))->assertOk();
        $next = $this->get($edit)->assertOk()->assertViewHas('canAllocate', true)->assertViewHas('collectionProtected', true);
        $this->put($update, $input + ['version'=>$next->viewData('version')])->assertSessionHasNoErrors();
        $this->assertSame(0, $this->payment->fresh()->unappliedAmount());
        $this->assertSame($before, DB::table('customer_ledgers')->get()->toJson());
    }

    public function test_recovery_keeps_the_same_cheque_and_unallocated_balance(): void
    {
        $before = $this->snapshot();
        $data = $this->input('recover');
        $this->postJson($this->url, $data)->assertOk()->assertJsonPath('replacement_id', null);
        $this->postJson($this->url, $data)->assertUnprocessable();
        $this->assertSame('cleared', Settlement::state($this->cheque->fresh()));
        $this->assertSame(80_000, (int) app(ReceivedChequeRegister::class)->current()->sole()->unallocated);
        $this->assertDatabaseCount('cheques', 1);
        $this->assertDatabaseCount('cheque_resolutions', 1);
        $this->assertSame($before, $this->snapshot());
    }

    public function test_rejects_ambiguous_stale_or_incomplete_instructions(): void
    {
        $before = $this->snapshot();
        $data = $this->input('replace');
        foreach ([
            ['bank'=>'ملي', 'number'=>'۰۰۳۸۵۱'], ['amount'=>72], ['due_date'=>Fmt::date(today()->subDay())],
            ['date'=>Fmt::date(today()->addDay())], ['date'=>Fmt::date(today()->subDays(4))],
            ['date'=>'۱۴۰۵/۱۳/۴۵'], ['confirmed'=>0], ['bank'=>''], ['number'=>''], ['kind'=>'cash'], ['kind'=>'cleared'],
        ] as $invalid) {
            $this->postJson($this->url, array_replace($data, $invalid))->assertUnprocessable();
        }
        $this->assertSame($before, $this->snapshot());
        $invoice = $this->invoice();
        $this->payment->allocatedInvoices()->attach($invoice->id, ['amount'=>10_000]);
        $this->postJson($this->url, $data)->assertUnprocessable();
        $this->payment->update(['amount'=>80_001]);
        $this->postJson($this->url, $this->input('recover'))->assertUnprocessable();
        $this->assertDatabaseCount('cheques', 1);
        $this->assertDatabaseCount('cheque_resolutions', 0);
    }

    public function test_read_only_and_archived_cheques_cannot_be_resolved(): void
    {
        DB::table('cheque_tracking_start')->update(['last_cheque_id'=>$this->cheque->id, 'last_payment_id'=>$this->payment->id]);
        $data = $this->input('replace');
        $this->postJson($this->url, $data)->assertUnprocessable();
        $reader = User::factory()->create();
        $reader->assignRole(Role::findOrCreate('Accountant', 'web'), Role::findOrCreate(AccountStatementAccess::ROLE, 'web'));
        $this->actingAs($reader)->postJson($this->url, $data)->assertForbidden();
        $this->assertDatabaseCount('cheque_resolutions', 0);
    }
}
