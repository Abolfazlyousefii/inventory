<?php

namespace Tests\Feature;

use App\Models\{ActivityLog, Cheque, Customer, CustomerLedger, Invoice, InvoicePayment, SaeidianChequeEntry, User};
use App\Services\{InvoiceChequeSettlement, PaymentRegistrationService};
use App\Support\{AccountStatementAccess, SalesActivityFormat};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

final class InvoiceChequeSettlementTest extends TestCase
{
    use RefreshDatabase;

    private Invoice $invoice;
    private Customer $customer;
    private InvoicePayment $payment;
    private Cheque $cheque;

    protected function setUp(): void
    {
        parent::setUp();
        $user = User::factory()->create();
        $user->assignRole(Role::findOrCreate('Admin', 'web'));
        $this->actingAs($user);
        $this->customer = Customer::factory()->create();
        $this->invoice = $this->newInvoice();
        $this->payment = app(PaymentRegistrationService::class)->registerForInvoice($this->invoice, [
            'method' => 'cheque', 'amount' => 80_000, 'cheque_number' => '003851',
            'cheque_bank_name' => 'ملی', 'cheque_status' => 'registered',
            'received_at' => today()->subDays(20)->toDateString(), 'due_date' => today()->subDays(2)->toDateString(),
        ], $this->customer->id, $user->id);
        $this->cheque = $this->payment->cheque;
    }

    private function newInvoice(): Invoice
    {
        return Invoice::create([
            'uuid' => (string) Str::uuid(), 'customer_id' => $this->customer->id,
            'customer_name' => 'آزمایشی', 'total' => 100_000, 'subtotal' => 100_000,
            'status' => Invoice::STATUS_PENDING_COLLECTION, 'document_date' => today()->subMonth(),
        ]);
    }

    private function panel(?Invoice $invoice = null): ?array
    {
        return app(InvoiceChequeSettlement::class)->summary(($invoice ?? $this->invoice)->fresh());
    }

    private function url(?Invoice $invoice = null): string
    {
        return route('invoices.cheques.collection', [($invoice ?? $this->invoice)->uuid, $this->cheque]);
    }

    private function change(string $state = 'cleared'): array
    {
        return [
            'version' => $this->panel()['rows']->first()['version'], 'collection_state' => $state,
            'collection_date' => SalesActivityFormat::date(now('Asia/Tehran')),
        ];
    }

    public function test_registration_due_date_and_the_planning_calendar_are_not_bank_clearance(): void
    {
        $this->assertSame('in_hand', $this->cheque->collection_state);
        $this->assertTrue($this->panel()['rows']->first()['past']);
        $this->cheque->forceFill(['collection_state' => null, 'due_date' => '1405-09-10'])->save();
        $this->assertSame('unknown', $this->panel()['rows']->first()['state']);
        $this->assertSame('۱۴۰۵/۰۹/۱۰', SalesActivityFormat::date($this->panel()['rows']->first()['due']));
        $this->get(route('invoices.show', $this->invoice->uuid))->assertOk()->assertSee('وصول چک‌های «نیازمند بررسی»');
        $this->assertSame(100_000, $this->panel()['outstanding']);
        $this->assertSame(20_000, $this->panel()['uncovered']);
        $entry = SaeidianChequeEntry::create([
            'kind' => 'deposit', 'cheque_id' => $this->cheque->id, 'amount' => 80_000,
            'effective_date' => today(), 'party' => 'آزمایشی', 'created_by' => auth()->id(), 'status' => 'active',
        ]);
        $this->assertSame('deposited', $this->panel()['rows']->first()['state']);
        $entry->update(['status' => 'cancelled']);
        $this->assertTrue(InvoiceChequeSettlement::protectsReceipt($this->cheque->fresh()));
        $this->assertSame('unknown', $this->panel()['rows']->first()['state']);
        $entry->update(['status' => 'settled']);
        $this->assertSame('unknown', $this->panel()['rows']->first()['state']);
        $this->assertSame(100_000, $this->panel()['outstanding']);
        $this->patch($this->url(), $this->change())->assertSessionHasNoErrors();
        $this->assertSame(20_000, $this->panel()['outstanding']);
        $this->assertSame('settled', $entry->fresh()->status);
    }

    public function test_one_clearance_settles_only_each_invoices_share_without_changing_books(): void
    {
        $other = $this->newInvoice();
        $this->payment->update(['invoice_id' => null]);
        $this->payment->allocatedInvoices()->attach([
            $this->invoice->id => ['amount' => 50_000], $other->id => ['amount' => 25_000],
        ]);
        $before = CustomerLedger::all()->toArray();
        $this->assertSame(100_000, $this->panel($other)['outstanding']);
        $this->assertSame(50_000, $this->panel()['uncovered']);
        $this->get(route('invoices.show', $other->uuid))->assertOk()->assertSee('این چک مشترک است');
        $request = $this->change();
        $this->patch($this->url(), $request)->assertSessionHasNoErrors()->assertRedirect();
        $this->assertSame(50_000, $this->panel()['outstanding']);
        $this->assertSame(75_000, $this->panel($other)['outstanding']);
        $this->assertSame(25_000, $this->panel($other)['totals']['cleared']['amount']);
        $this->assertSame(5_000, $this->payment->fresh()->unappliedAmount());
        $this->assertSame('registered', $this->cheque->fresh()->status);
        $this->assertSame($before, CustomerLedger::all()->toArray());
        $this->assertDatabaseCount('invoice_payments', 1);
        $this->patch($this->url(), $request)->assertSessionHasErrors('collection');
        $this->assertSame(1, ActivityLog::where('action','cheque.collection_changed')->count());
        $this->assertFalse(Cheque::awaitingCollection()->whereKey($this->cheque->id)->exists());
    }

    public function test_site_credit_cash_and_prior_approved_amount_are_counted_once(): void
    {
        $this->invoice->update(['external_order_id' => 919, 'total' => 200_000, 'status' => Invoice::STATUS_PENDING_FINANCE_REAPPROVAL]);
        CustomerLedger::create(['customer_id' => $this->customer->id, 'type' => 'debit', 'amount' => 120_000,
            'reference_type' => Invoice::class, 'reference_id' => $this->invoice->id]);
        CustomerLedger::create(['customer_id' => $this->customer->id, 'type' => 'debit', 'amount' => 15_000,
            'reference_type' => CustomerLedger::SITE_ACCOUNT_ALLOCATION, 'reference_id' => 919]);
        app(PaymentRegistrationService::class)->registerForInvoice($this->invoice, ['method' => 'cash', 'amount' => 5_000]);
        $this->assertSame(20_000, $this->panel()['uncovered']);
        $this->assertSame(100_000, $this->panel()['outstanding']);
        $this->patch($this->url(), $this->change('deposited'))->assertSessionHasNoErrors();
        $this->assertSame(100_000, $this->panel()['outstanding']);
        $this->patch($this->url(), $this->change())->assertSessionHasNoErrors();
        $this->assertSame(20_000, $this->panel()['outstanding']);
        $this->get(route('invoices.show', $this->invoice->uuid))->assertOk()->assertViewHas('remainingAmount', 20_000);
    }

    public function test_cleared_cheque_is_protected_until_a_reasoned_correction_is_recorded(): void
    {
        $args = [$this->customer, $this->payment];
        $edit = route('account-statements.payments.edit', $args);
        $old = $this->get($edit)->assertOk()->viewData('version');
        $this->patch($this->url(), $this->change())->assertSessionHasNoErrors();
        $new = $this->get($edit)->assertOk()->assertDontSee('data-payment-delete', false)->viewData('version');
        $this->assertNotSame($old, $new);
        $this->delete(route('account-statements.payments.destroy', $args), ['version' => $new, 'reason' => 'حذف اشتباه'])
            ->assertSessionHasErrors('payment');
        $this->put(route('account-statements.payments.update', $args), [
            'version' => $new, 'reason' => 'تغییر به نقدی', 'method' => 'cash', 'payment_date' => '1405/01/01', 'amount' => 80_000,
        ])->assertSessionHasErrors('payment');
        $this->patch($this->url(), $this->change('in_hand'))->assertSessionHasErrors('collection');
        $this->patch($this->url(), $this->change('in_hand') + ['reason' => 'اشتباه در انتخاب شماره چک'])->assertSessionHasNoErrors();
        $this->assertSame('in_hand', $this->cheque->fresh()->collection_state);
        $this->assertSame(100_000, $this->panel()['outstanding']);
        $log = ActivityLog::where('action', 'cheque.collection_changed')->latest('id')->firstOrFail();
        $this->assertSame('اشتباه در انتخاب شماره چک', $log->properties['reason']);
        $this->assertSame(auth()->id(), $log->user_id);
    }

    public function test_other_invoices_cancelled_invoices_and_readonly_finance_cannot_mutate(): void
    {
        $payload = $this->change();
        $this->patch($this->url($this->newInvoice()), $payload)->assertNotFound();
        $this->invoice->update(['status' => Invoice::STATUS_NOT_SHIPPED, 'cancelled_at' => now()]);
        $this->patch($this->url(), $payload)->assertSessionHasErrors('collection');
        $this->assertNull($this->panel());
        $this->invoice->update(['status' => Invoice::STATUS_PENDING_COLLECTION, 'cancelled_at' => null]);
        $reader = User::factory()->create();
        $reader->assignRole(Role::findOrCreate('Accountant', 'web'), Role::findOrCreate(AccountStatementAccess::ROLE, 'web'));
        $this->actingAs($reader)->patch($this->url(), $payload)->assertForbidden();
        $this->assertSame(0, $this->cheque->fresh()->collection_revision);
    }

    public function test_malformed_future_or_before_receipt_dates_are_rejected(): void
    {
        foreach (['۱۴۰۵/۱۳/۴۱', SalesActivityFormat::date(now()->addDays(2)), SalesActivityFormat::date(now()->subDays(30))] as $date) {
            $this->patch($this->url(), ['collection_date' => $date] + $this->change())->assertSessionHasErrors('collection');
        }
        $this->assertSame(0, $this->cheque->fresh()->collection_revision);
    }

    public function test_conflicting_missing_or_duplicate_cheques_have_no_guessed_balance_or_actions(): void
    {
        $payload = $this->change();
        $this->cheque->update(['amount' => 90_000]);
        $this->assertNull($this->panel()['outstanding']);
        $this->patch($this->url(), $payload)->assertSessionHasErrors('collection');
        $this->cheque->update(['amount' => 80_000]);
        $this->payment->update(['method' => 'cash']);
        $this->assertSame('conflict', $this->panel()['rows']->first()['state']);
        $this->payment->update(['method' => 'cheque']);
        $this->cheque->replicate()->save();
        $this->assertFalse($this->panel()['rows']->first()['editable']);
        $this->patch($this->url(), $payload)->assertSessionHasErrors('collection');
        $this->payment->cheque()->delete();
        $this->get(route('invoices.show', $this->invoice->uuid))->assertOk()
            ->assertSee('مغایرت سند')->assertDontSee('data-collection-control', false);
        $this->payment->update(['method' => 'cash']);
        $this->assertNull($this->panel());
    }
}
