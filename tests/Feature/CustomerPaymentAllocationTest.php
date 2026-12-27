<?php

namespace Tests\Feature;

use App\Models\ActivityLog;
use App\Models\Customer;
use App\Models\CustomerLedger;
use App\Models\Invoice;
use App\Models\InvoicePayment;
use App\Models\User;
use App\Services\SalesHavalehService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class CustomerPaymentAllocationTest extends TestCase
{
    use RefreshDatabase;

    private Customer $customer;
    private Invoice $newer;
    private Invoice $older;
    private string $storeUrl;

    protected function setUp(): void
    {
        parent::setUp();

        $user = User::factory()->create();
        $user->assignRole(Role::findOrCreate('Owner', 'web'));
        $user->assignRole(Role::findOrCreate('Admin', 'web'));
        $this->actingAs($user);

        $this->customer = Customer::factory()->create();
        // The invoice with the lower id has the later document date.
        $this->newer = $this->invoice($this->customer, 'A-002', '2026-09-10');
        $this->older = $this->invoice($this->customer, 'A-001', '2026-09-01');
        $this->storeUrl = route('account-statements.payments.store', $this->customer);
    }

    private function invoice(Customer $customer, string $number, string $date): Invoice
    {
        return Invoice::create([
            'uuid' => $number, 'document_date' => $date,
            'customer_id' => $customer->id, 'customer_name' => $customer->display_name,
            'total' => 10_000_000, 'status' => Invoice::STATUS_PENDING_COLLECTION,
        ]);
    }

    private function receipt(array $shares, int $amount = 12_000_000): array
    {
        return [
            'receipt_token' => (string) Str::uuid(),
            'method' => 'cash', 'payment_date' => '2026-09-20',
            'amount' => $amount, 'allocation_mode' => 'manual', 'allocations' => $shares,
        ];
    }

    private function assertApplied(Invoice $invoice, int $amount): void
    {
        $fresh = $invoice->fresh();
        $this->assertSame($amount, $fresh->allocatedPaymentTotal());
        $this->assertSame($amount, $invoice->fresh(['payments', 'sharedPayments'])->allocatedPaymentTotal());
        $this->assertSame(10_000_000 - $amount, $fresh->remaining_amount);
        $row = Invoice::query()->whereKey($invoice->id)
            ->selectRaw(Invoice::allocatedPaymentSql().' AS applied_total')->firstOrFail();
        $this->assertSame($amount, (int) $row->applied_total);
    }

    private function assertNoReceipt(): void
    {
        $this->assertDatabaseCount('invoice_payments', 0);
        $this->assertDatabaseCount('invoice_payment_allocations', 0);
        $this->assertDatabaseCount('cheques', 0);
        $this->assertDatabaseMissing('customer_ledgers', ['reference_type' => InvoicePayment::class]);
    }

    private function assertSingleCredit(InvoicePayment $payment, int $amount): CustomerLedger
    {
        $ledger = CustomerLedger::where('reference_type', InvoicePayment::class)->sole();
        $this->assertSame('credit', $ledger->type);
        $this->assertSame($this->customer->id, (int) $ledger->customer_id);
        $this->assertSame($payment->id, (int) $ledger->reference_id);
        $this->assertSame($amount, (int) $ledger->amount);

        return $ledger;
    }

    public function test_malformed_amounts_cannot_silently_change_value_and_a_cheque_must_match_the_receipt(): void
    {
        foreach (['-۴۰۰۰', '۳.۵', '۰٫۲', '۱۲٬۳۴', true, 1.5] as $invalid) {
            $this->post($this->storeUrl, [
                'invoice_id' => $this->older->id, 'method' => 'cash', 'amount' => $invalid,
            ])->assertSessionHasErrors('amount');
            $this->post($this->storeUrl, $this->receipt([$this->older->id => $invalid], 5000))
                ->assertSessionHasErrors('allocations.'.$this->older->id);
        }
        $this->post($this->storeUrl, [
            'method' => 'cheque', 'bank_name' => 'ملی', 'cheque_number' => '00499',
            'cheque_amount' => '۴٬۵۰۰', 'received_date' => '2026-09-20', 'due_date' => '2026-10-25',
        ] + $this->receipt([$this->older->id => 5000], 5000))->assertSessionHasErrors('cheque_amount');
        $this->assertNoReceipt();
    }

    public function test_a_stale_redistribution_must_show_current_shares_instead_of_resubmitting_previous_values(): void
    {
        $this->post($this->storeUrl, $this->receipt([$this->older->id => 8000000, $this->newer->id => 4000000]))
            ->assertSessionHasNoErrors();
        $payment = InvoicePayment::sole();
        $args = [$this->customer, $payment];
        $edit = route('account-statements.payments.edit', $args);
        $update = route('account-statements.payments.update', $args);
        $input = [
            'version' => $this->get($edit)->assertOk()->viewData('version'),
            'operation' => 'allocate', 'allocation_mode' => 'manual',
            '_payment_form' => 'receipt-'.$payment->id, 'reason' => 'اصلاح سهم فاکتورها',
        ];
        $this->from($edit)->put($update, $input + [
            'allocations' => [$this->older->id => 5000000, $this->newer->id => 7000000],
        ])->assertSessionHasNoErrors();
        $this->from($edit)->put($update, $input + [
            'allocations' => [$this->older->id => 8500000, $this->newer->id => 3500000],
        ])->assertSessionHasErrors('version');
        $this->get($edit)->assertOk()->assertSee('value="5000000"', false)->assertDontSee('value="8500000"', false);
        $this->assertSingleCredit($payment, 12000000);
        $this->assertApplied($this->older, 5000000);
        $this->assertApplied($this->newer, 7000000);
    }

    public function test_one_cheque_covers_two_invoices_with_one_receipt_and_one_credit_even_on_resubmit(): void
    {
        $shares = [$this->newer->id => 4_000_000, $this->older->id => 8_000_000];
        $payload = array_replace($this->receipt($shares), [
            'method' => 'cheque', 'bank_name' => 'ملی', 'cheque_number' => '00371',
            'received_date' => '2026-09-21', 'due_date' => '2026-10-25',
            'cheque_status' => 'registered',
        ]);
        $this->post($this->storeUrl, $payload)->assertRedirect()->assertSessionHasNoErrors();
        $this->post($this->storeUrl, $payload)->assertRedirect();

        $payment = InvoicePayment::query()->sole();
        $this->assertNull($payment->invoice_id);
        $this->assertSame($this->customer->id, (int) $payment->customer_id);
        $this->assertSame(12_000_000, (int) $payment->amount);
        $this->assertSame('2026-09-21', $payment->paid_at);
        $this->assertSame($shares, $payment->shares());
        $this->assertSame(0, $payment->unappliedAmount());
        $this->assertDatabaseCount('invoice_payment_allocations', 2);
        $this->assertDatabaseCount('cheques', 1);
        $this->assertDatabaseHas('cheques', [
            'invoice_payment_id' => $payment->id, 'cheque_number' => '00371',
            'amount' => 12_000_000, 'status' => 'registered',
        ]);
        $this->assertSame('2026-10-25', $payment->cheque->due_date->toDateString());
        $this->assertSingleCredit($payment, 12_000_000);
        $this->assertApplied($this->newer, 4_000_000);
        $this->assertApplied($this->older, 8_000_000);

        $this->get(route('finance.cheques.index'))->assertOk()
            ->assertSee('A-۰۰۱')->assertSee('A-۰۰۲')->assertSee('۰۰۳۷۱')
            ->assertSee(route('account-statements.documents.payments.show', $payment), false);
        $this->get(route('account-statements.documents.payments.show', $payment))->assertOk()
            ->assertSee('A-۰۰۱')->assertSee('A-۰۰۲')->assertSee('ثبت‌شده');
        foreach ([[$this->older, 8_000_000], [$this->newer, 4_000_000]] as [$invoice, $applied]) {
            $this->get(route('invoices.show', $invoice->uuid))->assertOk()
                ->assertViewHas('paidTotal', $applied)->assertViewHas('remainingAmount', 10_000_000 - $applied)
                ->assertSee('سهم از دریافت')->assertSee('سررسید');
        }
    }

    public function test_oldest_first_uses_document_date_and_accounts_for_previous_and_site_payments(): void
    {
        $this->older->update(['external_order_id' => 45721]);
        CustomerLedger::create([
            'customer_id' => $this->customer->id, 'type' => 'debit', 'amount' => 3_000_000,
            'reference_type' => CustomerLedger::SITE_ACCOUNT_ALLOCATION, 'reference_id' => 45721,
        ]);
        $this->post($this->storeUrl, [
            'invoice_id' => $this->older->id, 'method' => 'cash', 'amount' => 2_000_000,
        ])->assertRedirect()->assertSessionHasNoErrors();
        $payload = $this->receipt([$this->older->id => 5_000_000, $this->newer->id => 7_000_000]);
        $payload['allocation_mode'] = 'oldest';
        $this->post($this->storeUrl, $payload)->assertRedirect()->assertSessionHasNoErrors();

        $this->assertDatabaseCount('invoice_payments', 2);
        $this->assertDatabaseCount('invoice_payment_allocations', 2);
        $this->assertApplied($this->older, 10_000_000);
        $this->assertApplied($this->newer, 7_000_000);
    }

    public function test_replaying_cash_is_blocked_even_when_both_invoices_still_have_room(): void
    {
        $payload = $this->receipt([$this->older->id => '۱٬۰۰۰٬۰۰۰', $this->newer->id => '۲٬۰۰۰٬۰۰۰'], 3_000_000);
        $this->post($this->storeUrl, $payload)->assertRedirect()->assertSessionHasNoErrors();
        $this->post($this->storeUrl, $payload)->assertSessionHasErrors('receipt_token');
        $this->assertSingleCredit(InvoicePayment::query()->sole(), 3_000_000);
        $this->assertApplied($this->older, 1_000_000);
        $this->assertApplied($this->newer, 2_000_000);
    }

    public function test_a_new_token_cannot_repeat_the_same_cheque_as_a_single_invoice_receipt(): void
    {
        $cheque = [
            'method' => 'cheque', 'bank_name' => 'ملی', 'cheque_number' => '00371',
            'received_date' => '2026-09-21', 'due_date' => '2026-10-25', 'amount' => 3_000_000,
        ];
        $payload = $cheque + $this->receipt([$this->newer->id => 1_000_000, $this->older->id => 2_000_000]);
        $this->post($this->storeUrl, $payload)->assertRedirect()->assertSessionHasNoErrors();
        $cheque['cheque_number'] = '۰۰۳۷۱';
        $this->post($this->storeUrl, $cheque + [
            'receipt_token' => (string) Str::uuid(), 'invoice_id' => $this->newer->id,
        ])->assertSessionHasErrors();
        $this->assertDatabaseCount('cheques', 1);
        $this->assertSingleCredit(InvoicePayment::query()->sole(), 3_000_000);
    }

    public function test_the_familiar_single_invoice_form_keeps_only_the_excess_as_unallocated_credit(): void
    {
        $this->post($this->storeUrl, [
            'method' => 'cash', 'invoice_id' => $this->older->id, 'amount' => 12_000_000,
        ])->assertRedirect()->assertSessionHasNoErrors();
        $payment = InvoicePayment::query()->sole();
        $this->assertSame(2_000_000, $payment->unappliedAmount());
        $this->assertSingleCredit($payment, 12_000_000);
        $this->assertApplied($this->older, 10_000_000);
        $this->assertApplied($this->newer, 0);
    }

    public function test_single_cheque_overpayment_needs_confirmation_for_the_exact_excess_on_both_entry_points(): void
    {
        $payload = [
            'method' => 'cheque', 'cheque_number' => '00042', 'bank_name' => 'ملی',
            'amount' => '۱۲٬۰۰۰٬۰۰۰', 'received_date' => '2026-09-20', 'due_date' => '2026-10-25',
            'receipt_token' => (string) Str::uuid(),
        ];
        $direct = route('invoices.payments.store', $this->older->uuid);
        $this->get(route('invoices.show', $this->older->uuid))->assertOk()
            ->assertSee('data-cheque-credit', false)->assertSee('data-remaining="10000000"', false);
        foreach ([$direct => $payload, $this->storeUrl => $payload + ['invoice_id' => $this->older->id]] as $url => $data) {
            $this->post($url, $data)->assertSessionHasErrors('confirmed_cheque_credit');
            $this->post($url, $data + ['confirm_credit' => 1])->assertSessionHasErrors('confirmed_cheque_credit');
            $this->post($url, $data + ['confirmed_cheque_credit' => 1_000_000])->assertSessionHasErrors('confirmed_cheque_credit');
            $this->assertNoReceipt();
        }

        $this->post($direct, $payload + ['confirmed_cheque_credit' => '۲٬۰۰۰٬۰۰۰'])->assertSessionHasNoErrors();
        $payment = InvoicePayment::sole();
        $this->assertDatabaseCount('cheques', 1);
        $this->assertSame(2_000_000, $payment->unappliedAmount());
        $this->assertApplied($this->older, 10_000_000);
        $this->assertSingleCredit($payment, 12_000_000);
    }

    public function test_another_receipt_invalidates_an_earlier_cheque_confirmation_even_if_the_invoice_is_now_settled(): void
    {
        $invoiceId = $this->older->id;
        $data = [
            'method' => 'cheque', 'invoice_id' => $invoiceId, 'amount' => 12_000_000, 'cheque_number' => 'CHK-51',
            'received_date' => '2026-09-20', 'due_date' => '2026-10-25',
        ];
        $this->post($this->storeUrl, ['method' => 'cash', 'invoice_id' => $invoiceId, 'amount' => 10_000_000])
            ->assertSessionHasNoErrors();
        $this->post($this->storeUrl, $data + ['confirmed_cheque_credit' => 2_000_000])
            ->assertSessionHasErrors('confirmed_cheque_credit');
        $this->post($this->storeUrl, $data)->assertSessionHasErrors('confirmed_cheque_credit');
        $this->assertDatabaseCount('cheques', 0);
        $this->post($this->storeUrl, $data + ['confirmed_cheque_credit' => 12_000_000])->assertSessionHasNoErrors();
        $this->assertSame(12_000_000, InvoicePayment::latest('id')->first()->unappliedAmount());
        $this->assertApplied($this->older, 10_000_000);
    }

    public function test_no_cheque_confirmation_is_reused_when_the_excess_disappears_or_when_splitting(): void
    {
        $data = [
            'method' => 'cheque', 'amount' => 5_000_000, 'cheque_number' => 'CHK-53',
            'received_date' => '2026-09-20', 'due_date' => '2026-10-25',
            'confirmed_cheque_credit' => 2_000_000,
        ];
        $this->post($this->storeUrl, $data + ['invoice_id' => $this->older->id])->assertSessionHasErrors('confirmed_cheque_credit');
        $this->post($this->storeUrl, $data + $this->receipt([]))->assertSessionHasErrors('allocations');
        $this->assertNoReceipt();
        unset($data['confirmed_cheque_credit']);
        $this->post($this->storeUrl, $data + $this->receipt([]) + ['confirm_credit' => 1])->assertSessionHasNoErrors();
        $payment = InvoicePayment::sole();
        $this->assertSame(5_000_000, $payment->unappliedAmount());
        $this->assertSingleCredit($payment, 5_000_000);
    }

    public function test_a_new_earlier_invoice_invalidates_the_oldest_first_preview_without_redirecting_money(): void
    {
        $payload = $this->receipt([$this->older->id => 10_000_000, $this->newer->id => 2_000_000]);
        $payload['allocation_mode'] = 'oldest';
        $this->invoice($this->customer, 'A-000', '2026-08-31');
        $this->post($this->storeUrl, $payload)->assertSessionHasErrors('allocations');
        $this->assertNoReceipt();
    }

    public function test_a_foreign_or_cancelled_invoice_rejects_the_whole_transaction(): void
    {
        $foreign = $this->invoice(Customer::factory()->create(), 'B-001', '2026-09-15');
        $this->older->update(['status' => Invoice::STATUS_NOT_SHIPPED, 'cancelled_at' => now()]);
        foreach ([$foreign, $this->older] as $invalid) {
            $payload = $this->receipt([$this->newer->id => 7_000_000, $invalid->id => 5_000_000]);
            $this->post($this->storeUrl, $payload)->assertSessionHasErrors('allocations');
            $this->assertNoReceipt();
        }
    }

    public function test_no_share_may_exceed_invoice_balance_and_the_sum_may_not_exceed_the_receipt(): void
    {
        foreach ([[10_000_001, 1_999_999], [8_000_000, 4_000_001]] as [$first, $second]) {
            $payload = $this->receipt([$this->newer->id => $first, $this->older->id => $second]);
            $this->post($this->storeUrl, $payload + ['confirm_credit' => 1])->assertSessionHasErrors('allocations');
            $this->assertNoReceipt();
        }
    }

    public function test_unapplied_credit_requires_confirmation_and_is_not_counted_again_on_any_invoice(): void
    {
        $payload = $this->receipt([$this->older->id => 9_000_000]);
        $this->post($this->storeUrl, $payload)->assertSessionHasErrors();
        $this->assertNoReceipt();
        $this->post($this->storeUrl, $payload + ['confirm_credit' => 1])->assertRedirect()->assertSessionHasNoErrors();

        $payment = InvoicePayment::query()->sole();
        $this->assertSame(3_000_000, $payment->unappliedAmount());
        $this->assertSingleCredit($payment, 12_000_000);
        $this->assertApplied($this->older, 9_000_000);
        $this->assertApplied($this->newer, 0);
    }

    public function test_an_unapplied_receipt_can_be_assigned_later_without_reposting_the_ledger(): void
    {
        $payload = $this->receipt([]) + ['confirm_credit' => 1];
        unset($payload['allocations']);
        $this->post($this->storeUrl, $payload)->assertRedirect()->assertSessionHasNoErrors();
        $payment = InvoicePayment::query()->sole();
        $this->assertSame(12_000_000, $payment->unappliedAmount());
        $ledger = $this->assertSingleCredit($payment, 12_000_000);
        $this->assertDatabaseCount('invoice_payment_allocations', 0);
        $args = [$this->customer, $payment];
        $version = $this->get(route('account-statements.payments.edit', $args))->assertOk()->viewData('version');
        $url = route('account-statements.payments.update', $args);
        $change = [
            'operation' => 'allocate', 'version' => $version, 'reason' => 'تخصیص اعتبار به دو فاکتور',
            'allocation_mode' => 'manual', 'allocations' => [$this->newer->id => 4_000_000, $this->older->id => 8_000_000],
        ];
        $this->put($url, $change)->assertRedirect()->assertSessionHasNoErrors();
        $change['allocations'] = [$this->newer->id => 6_000_000, $this->older->id => 6_000_000];
        $this->put($url, $change)->assertSessionHasErrors();
        $this->assertDatabaseCount('invoice_payments', 1);
        $this->assertSame($ledger->id, $this->assertSingleCredit($payment, 12_000_000)->id);
        $this->assertSame(0, $payment->fresh()->unappliedAmount());
        $this->assertApplied($this->newer, 4_000_000);
        $this->assertApplied($this->older, 8_000_000);
    }

    public function test_a_new_single_receipt_can_be_redistributed_and_cannot_be_edited_below_its_shares(): void
    {
        $this->post($this->storeUrl, [
            'method' => 'cash', 'receipt_token' => (string) Str::uuid(),
            'invoice_id' => $this->older->id, 'amount' => 9_000_000,
        ])->assertRedirect()->assertSessionHasNoErrors();
        $payment = InvoicePayment::query()->sole();
        $this->assertSame($this->older->id, (int) $payment->invoice_id);
        $ledger = $this->assertSingleCredit($payment, 9_000_000);
        $args = [$this->customer, $payment];
        $edit = route('account-statements.payments.edit', $args);
        $update = route('account-statements.payments.update', $args);
        $version = $this->get($edit)->assertOk()->viewData('version');
        $this->put($update, [
            'operation' => 'allocate', 'version' => $version, 'reason' => 'اصلاح سهم فاکتورها',
            'allocation_mode' => 'manual', 'allocations' => [$this->newer->id => 2_000_000, $this->older->id => 7_000_000],
        ])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertNull($payment->fresh()->invoice_id);
        $version = $this->get($edit)->assertOk()->viewData('version');
        $this->put($update, [
            'version' => $version, 'reason' => 'اصلاح مبلغ رسید',
            'method' => 'cash', 'amount' => 8_999_999, 'payment_date' => '2026-09-20',
        ])->assertSessionHasErrors('amount');

        $this->assertSame($payment->id, InvoicePayment::query()->sole()->id);
        $this->assertSame($ledger->id, $this->assertSingleCredit($payment, 9_000_000)->id);
        $this->assertApplied($this->newer, 2_000_000);
        $this->assertApplied($this->older, 7_000_000);
    }

    public function test_cancellation_releases_only_that_invoices_share_without_reversing_receipt(): void
    {
        $this->older->forceFill(['stock_deduction_status' => Invoice::STOCK_NOT_DEDUCTED])->save();
        $payload = $this->receipt([$this->newer->id => 4_000_000, $this->older->id => 8_000_000]);
        $this->post($this->storeUrl, $payload)->assertRedirect()->assertSessionHasNoErrors();
        $payment = InvoicePayment::query()->sole();
        $ledger = $this->assertSingleCredit($payment, 12_000_000);

        app(SalesHavalehService::class)->cancelAndRestore($this->older, 'لغو فاکتور آزمایشی', auth()->id());
        $this->assertTrue($this->older->fresh()->isCancelled());
        $this->assertSame([$this->newer->id => 4_000_000], $payment->fresh()->shares());
        $this->assertSame(8_000_000, $payment->fresh()->unappliedAmount());
        $this->assertSame($ledger->id, $this->assertSingleCredit($payment, 12_000_000)->id);
        $this->assertApplied($this->newer, 4_000_000);
    }

    public function test_edit_and_delete_of_a_shared_cheque_keep_the_ledger_shares_and_history_consistent(): void
    {
        $shares = [$this->newer->id => 4_000_000, $this->older->id => 8_000_000];
        $cheque = [
            'method' => 'cheque', 'bank_name' => 'ملت', 'cheque_number' => '02149',
            'received_date' => '2026-09-20', 'due_date' => '2026-10-25',
        ];
        $this->post($this->storeUrl, $cheque + $this->receipt($shares))->assertRedirect()->assertSessionHasNoErrors();
        $payment = InvoicePayment::query()->sole();
        $chequeId = $payment->cheque->id;
        $ledger = $this->assertSingleCredit($payment, 12_000_000);
        $args = [$this->customer, $payment];
        $edit = route('account-statements.payments.edit', $args);
        $delete = route('account-statements.payments.destroy', $args);
        $original = $this->get($edit)->assertOk()->viewData('version');
        $cheque['due_date'] = '2026-10-30';
        $this->put(route('account-statements.payments.update', $args), $cheque + [
            'version' => $original, 'amount' => 13_000_000, 'reason' => 'اصلاح مبلغ و سررسید چک',
        ])->assertRedirect(route('account-statements.show', $this->customer))->assertSessionHasNoErrors();
        $this->assertDatabaseCount('cheques', 1);
        $this->assertSame($chequeId, $payment->fresh()->cheque->id);
        $this->assertSame(13_000_000, $payment->fresh()->cheque->amount);
        $this->assertSame('2026-10-30', $payment->fresh()->cheque->due_date->toDateString());
        $this->assertSame($ledger->id, $this->assertSingleCredit($payment, 13_000_000)->id);
        $this->assertSame(1_000_000, $payment->fresh()->unappliedAmount());
        $this->assertSame($shares, $payment->fresh()->shares());

        $reason = 'حذف دریافت آزمایشی';
        $this->delete($delete, ['version' => $original, 'reason' => $reason])->assertSessionHasErrors('version');
        $this->assertDatabaseCount('invoice_payment_allocations', 2);
        $version = $this->get($edit)->assertOk()->viewData('version');
        $this->delete($delete, ['version' => $version, 'reason' => $reason])
            ->assertRedirect(route('account-statements.show', $this->customer))->assertSessionHasNoErrors();
        $this->assertNoReceipt();
        $this->assertApplied($this->older, 0);
        $this->assertApplied($this->newer, 0);
        $log = ActivityLog::where('action', 'invoice_payment_deleted')->sole();
        $this->assertSame($shares, $log->properties['before']['allocations']);
        $this->assertSame($reason, $log->properties['reason']);
    }
}
