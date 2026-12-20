<?php

namespace Tests\Feature;

use App\Models\AccessPermission;
use App\Models\ActivityLog;
use App\Models\Customer;
use App\Models\CustomerLedger;
use App\Models\PersonnelAccountDocument;
use App\Models\PersonnelEntry;
use App\Models\User;
use App\Support\PermissionCatalog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class PersonnelAdvancePostingTest extends TestCase
{
    use RefreshDatabase;

    private User $executive;
    private User $internal;
    private User $supervisor;
    private Customer $customer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        PermissionCatalog::syncToDatabase();
        $this->executive = $this->person('executive_manager', null, ['review']);
        $this->internal = $this->person('internal_manager', $this->executive, ['review', 'use']);
        $this->supervisor = $this->person('supervisor', $this->internal, ['use']);
        $this->customer = Customer::factory()->create(['opening_balance' => 0, 'is_active' => true]);
    }

    private function person(string $level, ?User $manager, array $actions): User
    {
        $user = User::factory()->create([
            'organization_level' => $level, 'manager_id' => $manager?->id,
            'department' => 'فروش', 'show_in_organization_chart' => true,
            'is_active' => true, 'can_access_erp' => true,
        ]);
        $keys = array_map(fn (string $action) => 'personnel.payment-requests.'.$action, $actions);
        $user->permissions()->attach(AccessPermission::whereIn('key', $keys)->pluck('id'));

        return $user;
    }

    private function linkAccount(User $user, Customer $customer): int
    {
        return DB::table('personnel_account_links')->insertGetId([
            'user_id' => $user->id, 'customer_id' => $customer->id, 'linked_by' => $this->executive->id,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function decisionUrl(PersonnelEntry $entry): string
    {
        return route(PersonnelEntry::inboxRoutePrefix($entry->kind).'.decision', $entry);
    }

    private function approveRequest(string $kind = 'advance'): PersonnelEntry
    {
        $key = (string) Str::uuid();
        $this->actingAs($this->supervisor)->postJson(route(PersonnelEntry::inboxRoutePrefix($kind).'.store'), [
            'submission_key' => $key, 'amount_rial' => '۲۵٬۰۰۰٬۰۰۰',
            'payment_date' => '۱۴۰۵/۰۹/۲۲', 'description' => 'درخواست آزمایشی', 'beneficiary' => 'شرکت نمونه',
        ])->assertCreated();
        $entry = PersonnelEntry::where('submission_key', $key)->sole();
        $this->assertNoPosting();
        foreach ([$this->internal, $this->executive] as $index => $approver) {
            $this->actingAs($approver)->postJson($this->decisionUrl($entry), [
                'action' => 'approve', 'version' => $index + 1,
            ])->assertOk();
            $this->assertNoPosting();
        }
        $this->assertAwaitingPayment($entry);

        return $entry->refresh();
    }

    private function payout(PersonnelEntry $entry, ?int $linkId = null): array
    {
        $payload = ['action' => 'paid', 'version' => $entry->version, 'payment_confirmed' => 1];
        if ($linkId !== null) {
            $payload['advance_account_link_id'] = $linkId;
        }

        return $payload;
    }

    private function assertNoPosting(): void
    {
        $this->assertDatabaseCount('personnel_account_documents', 0);
        $this->assertDatabaseCount('customer_ledgers', 0);
    }

    private function assertAwaitingPayment(PersonnelEntry $entry): void
    {
        $entry->refresh();
        $this->assertSame('awaiting_payment', $entry->status);
        $this->assertSame(3, $entry->version);
        $step = $entry->steps()->where('stage', 'payout')->sole();
        $this->assertSame('pending', $step->status);
        $this->assertNull($step->decided_at);
        $this->assertFalse($entry->events()->where('action', 'paid')->exists());
        $this->assertNoPosting();
    }

    public function test_sales_can_see_the_debit_without_the_advance_or_its_request_details(): void
    {
        $linkId = $this->linkAccount($this->supervisor, $this->customer);
        $entry = $this->approveRequest();
        $this->actingAs($this->internal)->postJson($this->decisionUrl($entry), $this->payout($entry, $linkId))->assertOk();
        $seller = User::factory()->create(['is_active' => true, 'can_access_erp' => true]);
        $seller->permissions()->attach(AccessPermission::where('key', 'preinvoices.own.view')->value('id'));
        $this->customer->assignment()->create(['seller_id' => $seller->id]);
        $document = PersonnelAccountDocument::sole();

        $this->actingAs($seller)->get('/commercial/my-customers/'.$this->customer->id.'?tab=ledger')
            ->assertOk()->assertSee('ثبت بدهکار')
            ->assertDontSee('PER-'.$document->id)->assertDontSee($document->description)
            ->assertDontSee($entry->description)->assertDontSee('ثبت‌کننده: '.$this->internal->name);
    }

    public function test_only_confirmed_payout_posts_the_saved_rial_amount_once_to_the_requesters_account(): void
    {
        $linkId = $this->linkAccount($this->supervisor, $this->customer);
        $other = Customer::factory()->create();
        $this->linkAccount($this->internal, $other);
        $entry = $this->approveRequest();
        $url = $this->decisionUrl($entry);
        $payload = $this->payout($entry, $linkId);
        $this->actingAs($this->executive)->postJson($url, $payload)->assertForbidden();
        $this->actingAs($this->internal)->postJson($url, array_replace($payload, ['payment_confirmed' => 0]))
            ->assertJsonValidationErrors('payment_confirmed');
        $this->assertAwaitingPayment($entry);

        $this->travelTo(now()->setDate(2026, 12, 20)->setTime(10, 15));
        $this->postJson($url, $payload + [
            'customer_id' => $other->id, 'amount_rial' => 1, 'amount' => 1, 'document_date' => '2025-01-01',
        ])->assertOk();
        $this->postJson($url, $payload)->assertConflict();
        $this->postJson($url, array_replace($payload, ['version' => 4]))->assertForbidden();
        $this->assertSame('paid', $entry->refresh()->status);
        $this->assertSame($this->internal->id, $entry->events()->where('action', 'paid')->sole()->actor_id);

        $document = PersonnelAccountDocument::sole();
        $this->assertSame($entry->id, $document->personnel_entry_id);
        $this->assertSame($this->customer->id, $document->customer_id);
        $this->assertSame('debit', $document->type);
        $this->assertSame(25_000_000, $document->amount);
        $this->assertSame($this->internal->id, $document->created_by);
        $this->assertSame('2026-12-20', $document->document_date->toDateString());
        $this->assertStringContainsString('مساعده', $document->description);
        $this->assertStringContainsString('درخواست شماره '.$entry->id, $document->description);

        $ledger = CustomerLedger::sole();
        $this->assertSame(PersonnelAccountDocument::class, $ledger->reference_type);
        $this->assertSame($document->id, $ledger->reference_id);
        $this->assertSame($this->customer->id, $ledger->customer_id);
        $this->assertSame('debit', $ledger->type);
        $this->assertSame(25_000_000, (int) $ledger->amount);
        $audit = ActivityLog::where('action', 'personnel_advance_posted')->sole();
        $this->assertSame($this->internal->id, $audit->user_id);
        $this->assertSame($entry->id, $audit->properties['personnel_entry_id']);
        $this->assertSame($ledger->id, $audit->properties['ledger_id']);
        $this->get(route('correspondence.advances.show', $entry))->assertOk()
            ->assertSee('PER-'.$document->id)->assertDontSee('ثبت واریز و بایگانی');
        $this->get('/correspondence?box=archive&entry_kind=advance')->assertOk()
            ->assertSee('PER-'.$document->id)->assertDontSee('واریز قبلی · بررسی مالی');
        $owner = User::factory()->create();
        $owner->assignRole(Role::findOrCreate('Owner', 'web'));
        $page = $this->actingAs($owner)->get(route('account-statements.show', $this->customer))->assertOk()
            ->assertSee('PER-'.$document->id)->assertSee($document->description);
        $this->assertSame(25_000_000, $page['netBalance']);
        $this->assertSame([$ledger->id => 25_000_000], $page['ledgerBalances']);
        $this->get(route('account-statements.show', [$this->customer, 'print' => 1]))
            ->assertOk()->assertSee('PER-'.$document->id)->assertSee($document->description)
            ->assertDontSee($entry->description);
    }

    public function test_missing_or_unrelated_account_link_keeps_the_advance_in_the_payment_queue(): void
    {
        $entry = $this->approveRequest();
        $url = $this->decisionUrl($entry);
        $otherLink = $this->linkAccount($this->internal, Customer::factory()->create());
        $this->actingAs($this->internal)->get(route('correspondence.advances.show', $entry))
            ->assertOk()->assertSee('حساب مالی فعال و متصل پیدا نشد')->assertDontSee('ثبت واریز و بایگانی');
        $this->actingAs($this->internal)->postJson($url, $this->payout($entry))->assertUnprocessable();
        $this->assertAwaitingPayment($entry);
        $this->postJson($url, $this->payout($entry, $otherLink))->assertUnprocessable();
        $this->assertAwaitingPayment($entry);

        $this->linkAccount($this->supervisor, $this->customer);
        $this->postJson($url, $this->payout($entry, $otherLink))
            ->assertUnprocessable()->assertJsonValidationErrors('advance_account_link_id');
        $this->assertAwaitingPayment($entry);
        $this->postJson($url, $this->payout($entry))->assertUnprocessable();
        $this->assertAwaitingPayment($entry);
    }

    public function test_soft_deleted_customer_cannot_receive_an_advance_debit(): void
    {
        $linkId = $this->linkAccount($this->supervisor, $this->customer);
        $entry = $this->approveRequest();
        $this->customer->delete();
        $this->assertSoftDeleted($this->customer);
        $this->actingAs($this->internal)->postJson($this->decisionUrl($entry), $this->payout($entry, $linkId))
            ->assertUnprocessable();
        $this->assertAwaitingPayment($entry);
    }

    public function test_a_changed_link_requires_a_fresh_confirmation_and_cannot_move_a_posted_advance(): void
    {
        $firstId = $this->linkAccount($this->supervisor, $this->customer);
        $entry = $this->approveRequest();
        $url = $this->decisionUrl($entry);
        $this->actingAs($this->internal)->get(route('correspondence.advances.show', $entry))
            ->assertOk()->assertSee($this->customer->display_name)->assertSee('name="advance_account_link_id"', false);
        DB::table('personnel_account_links')->where('id', $firstId)->delete();
        $other = Customer::factory()->create(['opening_balance' => -10_000_000]);
        $nextId = $this->linkAccount($this->supervisor, $other);
        $this->postJson($url, $this->payout($entry, $firstId))->assertJsonValidationErrors('advance_account_link_id');
        $this->assertAwaitingPayment($entry);
        $this->postJson($url, $this->payout($entry, $nextId))->assertOk();
        DB::table('personnel_account_links')->where('id', $nextId)->delete();
        $this->linkAccount($this->supervisor, $this->customer);
        $this->assertSame(0, $this->customer->fresh()->balance);
        $this->assertSame(15_000_000, $other->fresh()->balance);
        $this->assertSame(-10_000_000, $other->fresh()->opening_balance);
        $this->assertSame($other->id, $entry->advanceDocument()->sole()->customer_id);
    }

    public function test_requeued_old_transfer_needs_explicit_review_and_is_never_back_posted(): void
    {
        $entry = $this->approveRequest();
        $entry->update(['payload' => $entry->payload + ['payout_review_required' => true]]);
        $url = $this->decisionUrl($entry);
        $this->actingAs($this->internal)->get(route('correspondence.advances.show', $entry))
            ->assertOk()->assertSee('نتیجهٔ بررسی واریز');
        $this->postJson($url, $this->payout($entry))->assertJsonValidationErrors('advance_payout_period');
        $this->postJson($url, $this->payout($entry) + ['advance_payout_period' => 'new'])
            ->assertJsonValidationErrors('advance_account_link_id');
        $this->assertAwaitingPayment($entry);
        $this->postJson($url, $this->payout($entry) + ['advance_payout_period' => 'previous'])->assertOk();
        $this->assertSame('paid', $entry->fresh()->status);
        $this->assertSame('previous_payout_for_review', $entry->events()->where('action', 'paid')->sole()->meta['advance_posting']);
        $this->linkAccount($this->supervisor, $this->customer);
        $this->get(route('correspondence.advances.show', $entry))->assertOk()->assertSee('بدون ثبت خودکار');
        $this->get('/correspondence?box=archive&entry_kind=advance')->assertOk()->assertSee('واریز قبلی · بررسی مالی');
        $this->assertNoPosting();
    }

    public function test_only_previously_requeued_approvals_can_be_marked_as_an_old_transfer(): void
    {
        $linkId = $this->linkAccount($this->supervisor, $this->customer);
        $entry = $this->approveRequest();
        $this->actingAs($this->internal)->postJson($this->decisionUrl($entry),
            $this->payout($entry, $linkId) + ['advance_payout_period' => 'previous'])
            ->assertJsonValidationErrors('advance_payout_period');
        $this->assertAwaitingPayment($entry);
        $entry->update(['payload' => $entry->payload + ['payout_review_required' => true]]);
        $this->postJson($this->decisionUrl($entry),
            $this->payout($entry, $linkId) + ['advance_payout_period' => 'new'])->assertOk();
        $this->assertSame(25_000_000, $this->customer->fresh()->balance);
    }

    public function test_expense_payout_requires_no_account_link_and_creates_no_employee_debt(): void
    {
        $entry = $this->approveRequest('expense');
        $this->actingAs($this->internal)->postJson($this->decisionUrl($entry), $this->payout($entry))->assertOk();
        $this->assertSame('paid', $entry->refresh()->status);
        $this->assertSame('paid', $entry->steps()->where('stage', 'payout')->sole()->status);
        $this->assertNoPosting();
    }

    public function test_ledger_insert_failure_rolls_back_document_and_payout_before_a_clean_retry(): void
    {
        if (DB::connection()->getDriverName() !== 'sqlite') {
            $this->markTestSkipped('This failure injection uses a temporary SQLite trigger.');
        }
        $linkId = $this->linkAccount($this->supervisor, $this->customer);
        $entry = $this->approveRequest();
        $payload = $this->payout($entry, $linkId);
        $url = $this->decisionUrl($entry);
        DB::unprepared("CREATE TEMP TRIGGER fail_advance_ledger BEFORE INSERT ON customer_ledgers
            BEGIN SELECT RAISE(ABORT, 'advance ledger insert failed'); END");
        try {
            $response = $this->actingAs($this->internal)->postJson($url, $payload);
            $this->assertContains($response->status(), [422, 500]);
        } finally {
            DB::unprepared('DROP TRIGGER IF EXISTS fail_advance_ledger');
        }
        $this->assertAwaitingPayment($entry);
        $this->postJson($url, $payload)->assertOk();
        $this->assertSame('paid', $entry->refresh()->status);
        $this->assertSame($entry->id, PersonnelAccountDocument::sole()->personnel_entry_id);
        $this->assertSame(25_000_000, (int) CustomerLedger::sole()->amount);
    }
}
