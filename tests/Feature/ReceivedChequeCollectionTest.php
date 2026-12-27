<?php

namespace Tests\Feature;

use App\Models\{ActivityLog, Cheque, Customer, CustomerLedger, Invoice, InvoicePayment, SaeidianChequeEntry, User};
use App\Services\{InvoiceChequeSettlement as Settlement, PaymentRegistrationService, ReceivedChequeCollection as Collection};
use App\Support\{AccountStatementAccess, SalesActivityFormat};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

final class ReceivedChequeCollectionTest extends TestCase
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
            'method' => 'cheque', 'amount' => 80_000, 'cheque_number' => '003851',
            'cheque_bank_name' => 'ملی', 'cheque_status' => 'registered',
            'received_at' => today()->subDays(10)->toDateString(), 'due_date' => today()->subDays(2)->toDateString(),
        ], Customer::factory()->create()->id, $user->id);
        $this->cheque = $this->payment->cheque;
        $this->url = route('finance.cheques.collection', $this->cheque);
    }

    private function invoice(): Invoice
    {
        return Invoice::create([
            'uuid' => (string) Str::uuid(), 'customer_id' => $this->payment->customer_id,
            'customer_name' => 'آزمایشی', 'total' => 100_000, 'subtotal' => 100_000,
            'status' => Invoice::STATUS_PENDING_COLLECTION, 'document_date' => today()->subMonth(),
        ]);
    }

    private function input(string $state = 'cleared'): array
    {
        return [
            'version' => Collection::version($this->cheque->fresh()), 'collection_state' => $state,
            'collection_date' => SalesActivityFormat::date(now('Asia/Tehran')),
        ];
    }

    public function test_unallocated_payment_changes_only_the_cheque_and_its_audit_trail(): void
    {
        $ledger = CustomerLedger::all()->toArray();
        $payment = $this->payment->fresh()->getAttributes();
        $this->assertTrue(Collection::canManage(auth()->user(), $this->cheque));
        $this->patchJson($this->url, $this->input('bounced'))->assertUnprocessable()->assertJsonValidationErrors('collection');
        $input = $this->input('bounced') + ['reason' => 'کسری موجودی', 'status' => 'unregistered', 'amount' => 100];
        $this->patchJson($this->url, $input)->assertOk()->assertJsonPath('message', Collection::SAVED);
        $this->patchJson($this->url, $input)->assertUnprocessable();
        $cheque = $this->cheque->fresh();
        $this->assertSame('bounced', Settlement::state($cheque));
        $this->assertSame('registered', $cheque->status);
        $this->assertSame(80_000, $cheque->amount);
        $this->assertTrue(Settlement::protectsReceipt($cheque));
        $this->assertSame('bounced', Settlement::state($cheque->forceFill(['collection_revision' => 0])));
        $log = ActivityLog::where('action', 'cheque.collection_changed')->sole();
        $this->assertSame('in_hand', $log->properties['before']);
        $this->assertSame('bounced', $log->properties['after']);
        $this->assertSame('کسری موجودی', $log->properties['reason']);
        $this->assertSame(1, $log->properties['revision']);
        $this->assertSame(auth()->id(), $log->user_id);
        $this->assertSame($this->cheque->id, $log->subject_id);
        $this->assertSame([], $log->properties['invoice_ids']);
        $this->assertSame(now('Asia/Tehran')->toDateString(), $log->properties['date']);

        $this->patchJson($this->url, $this->input('in_hand'))->assertUnprocessable();
        $this->patch($this->url, $this->input('in_hand') + ['reason' => 'اصلاح ثبت اشتباه'])
            ->assertRedirect()->assertSessionHas('cheque_saved', Collection::SAVED);
        $this->assertSame('in_hand', Settlement::state($this->cheque->fresh()));
        $this->assertSame($ledger, CustomerLedger::all()->toArray());
        $this->assertSame($payment, $this->payment->fresh()->getAttributes());
        $this->assertDatabaseCount('invoice_payment_allocations', 0);
        $this->assertDatabaseCount('saeidian_cheque_entries', 0);
    }

    public function test_invoice_and_cheque_forms_share_the_version_guard_and_require_a_reason_for_undo(): void
    {
        $invoice = $this->invoice();
        $this->payment->update(['invoice_id' => $invoice->id]);
        $invoiceUrl = route('invoices.cheques.collection', [$invoice->uuid, $this->cheque]);
        $invoiceInput = fn (string $state) => [
            'version' => app(Settlement::class)->summary($invoice->fresh())['rows']->first()['version'],
        ] + $this->input($state);
        $stale = $invoiceInput('in_hand');
        $this->patchJson($this->url, $this->input('bounced') + ['reason' => 'عدم پرداخت'])->assertOk();
        $this->patch($invoiceUrl, $stale + ['reason' => 'اصلاح ثبت اشتباه'])->assertSessionHasErrors('collection');
        $this->patch($invoiceUrl, $invoiceInput('in_hand'))->assertSessionHasErrors('collection');
        $this->patch($invoiceUrl, $invoiceInput('in_hand') + ['reason' => 'اصلاح ثبت اشتباه'])->assertSessionHasNoErrors();
        $this->patch($invoiceUrl, $invoiceInput('bounced'))->assertSessionHasErrors('collection');
        $this->assertSame(2, $this->cheque->fresh()->collection_revision);
        $this->assertSame('in_hand', Settlement::state($this->cheque->fresh()));
    }

    public function test_shared_cheque_rechecks_all_invoices_and_allocations_before_changing_state(): void
    {
        $first = $this->invoice();
        $second = $this->invoice();
        $this->payment->allocatedInvoices()->attach([$first->id => ['amount' => 35_000], $second->id => ['amount' => 40_000]]);
        $before = $this->input();
        $this->payment->allocatedInvoices()->updateExistingPivot($second->id, ['amount' => 30_000]);
        $this->patchJson($this->url, $before)->assertUnprocessable();
        $this->patchJson($this->url, $this->input('deposited'))->assertOk();
        $this->assertSame(15_000, $this->payment->fresh()->unappliedAmount());
        $before = $this->input();
        $second->update(['status' => Invoice::STATUS_PENDING_FINANCE_REAPPROVAL]);
        $this->patchJson($this->url, $before)->assertUnprocessable();
        $this->payment->allocatedInvoices()->updateExistingPivot($second->id, ['amount' => 50_000]);
        $this->assertConflict();
        $this->payment->allocatedInvoices()->updateExistingPivot($second->id, ['amount' => 30_000]);
        $second->update(['customer_id' => Customer::factory()->create()->id]);
        $this->assertConflict();
        $second->update(['customer_id' => $this->payment->customer_id, 'cancelled_at' => now()]);
        $this->assertConflict();
        $this->assertSame(1, $this->cheque->fresh()->collection_revision);
    }

    public function test_ambiguous_or_inconsistent_receipts_fail_closed(): void
    {
        $stale = $this->input();
        $this->payment->update(['payment_identifier' => '1003']);
        $this->patchJson($this->url, $stale)->assertUnprocessable();
        $this->payment->update(['method' => 'cash']);
        $this->assertConflict();
        $this->payment->update(['method' => 'cheque', 'amount' => 85_000]);
        $this->assertConflict();
        $this->payment->update(['amount' => 80_000, 'invoice_id' => $this->invoice()->id]);
        $this->payment->allocatedInvoices()->attach($this->invoice()->id, ['amount' => 100]);
        $this->assertConflict();
        $this->payment->allocatedInvoices()->detach();
        $this->cheque->update(['status' => 'returned']);
        $this->assertConflict();
        $this->cheque->update(['status' => 'registered']);
        $this->cheque->replicate()->save();
        $this->assertConflict();
        $this->assertSame(0, $this->cheque->fresh()->collection_revision);
    }

    private function assertConflict(): void
    {
        $this->assertFalse(Collection::canManage(auth()->user(), $this->cheque->fresh()));
        $this->patchJson($this->url, $this->input())->assertUnprocessable()->assertJsonValidationErrors('collection');
    }

    public function test_invalid_dates_and_concurrent_calendar_changes_do_not_write_anything(): void
    {
        $entry = SaeidianChequeEntry::create([
            'kind' => 'deposit', 'cheque_id' => $this->cheque->id, 'amount' => 80_000,
            'effective_date' => today(), 'party' => 'آزمایشی', 'created_by' => auth()->id(), 'status' => 'active',
        ]);
        $stale = $this->input();
        $entry->update(['status' => 'settled']);
        $this->patchJson($this->url, $stale)->assertUnprocessable();
        foreach (['', '۱۴۰۵/۱۳/۴۱', SalesActivityFormat::date(now()->addDays(2)), SalesActivityFormat::date(now()->subDays(30))] as $date) {
            $this->patchJson($this->url, ['collection_date' => $date, 'reason' => 'کسری موجودی'] + $this->input('bounced'))->assertUnprocessable();
        }
        $this->assertSame(0, $this->cheque->fresh()->collection_revision);
        $this->assertSame(0, ActivityLog::where('action', 'cheque.collection_changed')->count());
        $this->patchJson($this->url, $this->input('bounced') + ['reason' => 'کسری موجودی'])->assertOk();
        $this->assertSame('settled', $entry->fresh()->status);
    }

    public function test_read_only_and_non_finance_users_cannot_post(): void
    {
        $reader = User::factory()->create();
        $reader->assignRole(Role::findOrCreate('Accountant', 'web'), Role::findOrCreate(AccountStatementAccess::ROLE, 'web'));
        $this->assertTrue(AccountStatementAccess::deniesRoute($reader, 'finance.cheques.details'));
        $this->assertTrue(AccountStatementAccess::deniesRoute($reader, 'finance.cheques.collection'));
        foreach ([$reader, User::factory()->create()] as $user) {
            $this->assertFalse(Collection::canManage($user, $this->cheque));
            $this->actingAs($user)->patchJson($this->url, $this->input())->assertForbidden();
        }
        $this->assertSame(0, $this->cheque->fresh()->collection_revision);
    }
}
