<?php

namespace Tests\Feature;

use App\Models\AccessPermission;
use App\Models\Customer;
use App\Models\Letter;
use App\Models\PersonnelAccountLink;
use App\Models\PersonnelEntry;
use App\Models\SystemNotification;
use App\Models\User;
use App\Support\PermissionCatalog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class CorrespondencePaymentAttentionTest extends TestCase
{
    use RefreshDatabase;

    private User $executive;
    private User $internal;
    private User $supervisor;

    protected function setUp(): void
    {
        parent::setUp();
        PermissionCatalog::syncToDatabase();
        $this->executive = $this->person('executive_manager', null, ['review']);
        $this->internal = $this->person('internal_manager', $this->executive, ['review', 'use']);
        $this->supervisor = $this->person('supervisor', $this->internal, ['review', 'use']);
    }

    private function person(string $level, ?User $manager, array $actions): User
    {
        $user = User::factory()->create([
            'organization_level' => $level, 'manager_id' => $manager?->id,
            'department' => 'فروش', 'show_in_organization_chart' => true,
            'is_active' => true, 'can_access_erp' => true,
        ]);
        $keys = array_map(fn ($action) => 'personnel.payment-requests.'.$action, $actions);
        $user->permissions()->attach(AccessPermission::whereIn('key', $keys)->pluck('id'));

        return $user;
    }

    private function submitPayment(User $user, string $kind, string $description): PersonnelEntry
    {
        $key = (string) Str::uuid();
        $this->actingAs($user)->postJson(route(PersonnelEntry::inboxRoutePrefix($kind).'.store'), [
            'submission_key' => $key, 'amount_rial' => '۲۵٬۰۰۰٬۰۰۰',
            'payment_date' => '۱۴۰۵/۰۹/۲۲', 'description' => $description, 'beneficiary' => 'شرکت نمونه',
        ])->assertCreated();

        return PersonnelEntry::where('submission_key', $key)->sole();
    }

    private function assertAttentionCount(int $expected): void
    {
        $this->getJson(route('notifications.unread-count'))->assertOk()
            ->assertJsonPath('correspondence_count', $expected);
        $this->getJson(route('notifications.latest'))->assertOk()
            ->assertJsonPath('correspondence_count', $expected);
    }

    public function test_combined_attention_keeps_letters_and_payments_with_the_same_id_independent(): void
    {
        $staff = $this->person('staff', $this->supervisor, ['use']);
        $this->supervisor->assignRole(Role::findOrCreate('Owner', 'web'));
        $expense = $this->submitPayment($staff, 'expense', 'Office supplies reimbursement');
        $advance = $this->submitPayment($staff, 'advance', 'Payroll advance');
        $this->post('/correspondence', [
            'submission_key' => (string) Str::uuid(), 'intent' => 'send', 'subject' => 'Office letter',
            'body' => 'Please review', 'priority' => 'normal', 'to' => [$this->supervisor->id],
        ])->assertRedirect();
        $letter = Letter::sole();
        $this->assertSame($expense->id, $letter->id);
        $this->assertAttentionCount(0);
        $this->get('/correspondence?box=sent')->assertOk()
            ->assertSee($expense->description)->assertSee($advance->description)->assertSee($letter->subject);

        $this->actingAs($this->supervisor)->postJson(route('notifications.read-all'))->assertOk();
        $this->assertAttentionCount(3);
        $expenseUrl = route('correspondence.expenses.show', $expense, false);
        $this->get(route('dashboard'))->assertOk()
            ->assertSee('data-correspondence-auto-open="1"', false)
            ->assertSee('sidebar-correspondence-badge--parent" data-correspondence-badge data-count="3"', false)
            ->assertSee('sidebar-correspondence-badge--child" data-correspondence-badge data-count="3"', false)
            ->assertSee($expenseUrl, false)->assertSee(route('correspondence.advances.show', $advance, false), false)
            ->assertSee(route('correspondence.show', $letter, false), false);

        $attention = '/correspondence?box=search&attention=1';
        $this->get($attention)->assertOk()->assertViewHas('letters', fn ($page) => $page->total() === 3)
            ->assertSee('data-co-unread-count="3"', false)
            ->assertSee('href="'.e(route('correspondence.index', ['box'=>'inbox', 'attention'=>1])).'" data-ci-box="inbox"', false)
            ->assertSee('href="'.e(route('correspondence.index', ['box'=>'sent', 'attention'=>1])).'" data-ci-box="sent"', false)
            ->assertSee('href="'.e(route('correspondence.index', ['box'=>'search', 'attention'=>1, 'entry_kind'=>'expense'])).'" data-ci-kind-filter="expense"', false)
            ->assertSee($letter->subject)->assertSee($expense->description)->assertSee($advance->description);
        $this->get($attention.'&entry_kind=expense')->assertOk()->assertSee($expense->description)
            ->assertDontSee($advance->description)->assertDontSee($letter->subject);
        $this->get($attention.'&entry_kind=advance')->assertOk()->assertSee($advance->description)
            ->assertDontSee($expense->description)->assertDontSee($letter->subject);
        $this->get('/correspondence?box=inbox&read=no')->assertOk()->assertSee($expense->description)
            ->assertViewHas('paymentKindCounts', fn ($totals) => $totals['advance'] === 1 && $totals['expense'] === 1);
        $context = ['box'=>'search', 'entry_kind'=>'expense', 'attention'=>1];
        $params = ['entry'=>$expense->id, 'mailbox'=>$context];
        $show = route('correspondence.expenses.show', $params);
        $this->get(route('correspondence.index', $context))->assertOk()->assertSee($show);
        $this->get($show)->assertOk()
            ->assertSee(route('correspondence.index', $context))
            ->assertSee(route('correspondence.expenses.decision', $params));
        $this->get($expenseUrl)->assertOk();
        $this->assertAttentionCount(2);
        $this->get($attention)->assertOk()->assertDontSee($expense->description)
            ->assertSee($advance->description)->assertSee($letter->subject);
        $this->get('/correspondence?box=inbox&attention=1')->assertOk()
            ->assertViewHas('paymentKindCounts', fn ($totals) => $totals['advance'] === 1 && $totals['expense'] === 0);
        $this->get('/correspondence?box=inbox&read=yes')->assertOk()->assertSee($expense->description)
            ->assertDontSee($advance->description)->assertDontSee($letter->subject);
        $this->assertSame(1, $expense->fresh()->version);
        $this->assertSame('pending', $expense->steps()->firstOrFail()->status);
        $this->get(route('correspondence.show', $letter))->assertOk();
        $this->assertAttentionCount(1);
    }

    public function test_payout_reopens_attention_for_the_same_manager_and_status_updates_reach_the_sender(): void
    {
        $entry = $this->submitPayment($this->supervisor, 'expense', 'First aid supplies');
        $url = route('correspondence.expenses.show', $entry);
        $this->actingAs($this->executive);
        $this->assertAttentionCount(0);
        $this->get($url)->assertForbidden();
        $this->get('/correspondence?box=search&attention=1')->assertOk()->assertDontSee($entry->description);

        $context = ['box'=>'inbox', 'attention'=>1, 'entry_kind'=>'expense'];
        $params = ['entry'=>$entry->id, 'mailbox'=>$context];
        $show = route('correspondence.expenses.show', $params);
        $this->actingAs($this->internal)->get($show)->assertOk();
        $this->assertAttentionCount(0);
        $this->postJson(route('correspondence.expenses.decision', $params), ['action' => 'approve', 'version' => 1])
            ->assertOk()->assertJsonPath('url', $show);
        $this->actingAs($this->supervisor)->get('/correspondence?box=sent&attention=1')->assertOk()
            ->assertSee($entry->description);
        $this->assertAttentionCount(1);
        $this->get($url)->assertOk();
        $this->assertAttentionCount(0);
        $this->actingAs($this->executive);
        $this->assertAttentionCount(1);
        $this->postJson($url.'/decision', ['action' => 'approve', 'version' => 2])->assertOk();
        $this->assertAttentionCount(0);

        // Historical requeues also have a pending payout but no corresponding bell notice.
        SystemNotification::where('user_id', $this->internal->id)->where('notifiable_type', PersonnelEntry::class)
            ->where('notifiable_id', $entry->id)->delete();
        $this->actingAs($this->internal);
        $this->assertAttentionCount(1);
        $this->get('/correspondence?box=inbox&attention=1')->assertOk()->assertSee($entry->description);
        $this->get($url)->assertOk();
        $this->assertAttentionCount(0);
        $this->get('/correspondence?box=inbox&status=awaiting_payment')->assertOk()->assertSee($entry->description);
        $this->assertSame('awaiting_payment', $entry->fresh()->status);
        $this->assertSame(3, $entry->fresh()->version);
        $this->actingAs($this->supervisor);
        $this->assertAttentionCount(1);
        $this->actingAs($this->internal)->postJson($url.'/decision', [
            'action' => 'paid', 'version' => 3, 'payment_confirmed' => 1,
        ])->assertOk();
        $this->actingAs($this->supervisor);
        $this->assertAttentionCount(1);
        $this->get('/correspondence?box=sent&attention=1')->assertOk()->assertDontSee($entry->description);
        $this->get('/correspondence?box=archive&attention=1')->assertOk()->assertSee($entry->description);
        $this->get('/correspondence?box=search&attention=1')->assertOk()->assertSee($entry->description);
        $this->get($url)->assertOk();
        $this->assertAttentionCount(0);
    }

    public function test_author_assigned_the_payout_is_counted_once_and_only_after_executive_approval(): void
    {
        $link = PersonnelAccountLink::create([
            'user_id' => $this->internal->id, 'customer_id' => Customer::factory()->create()->id, 'linked_by' => $this->executive->id,
        ]);
        $entry = $this->submitPayment($this->internal, 'advance', 'Personal advance');
        $url = route('correspondence.advances.show', $entry);
        $this->get($url)->assertOk();
        $this->assertAttentionCount(0);
        $this->actingAs($this->executive)->postJson($url.'/decision', ['action' => 'approve', 'version' => 1])->assertOk();
        $this->actingAs($this->internal);
        $this->assertAttentionCount(1);
        $this->get('/correspondence?box=search&attention=1')->assertOk()
            ->assertViewHas('letters', fn ($page) => $page->total() === 1)->assertSee($entry->description);
        $this->get('/correspondence?box=inbox&attention=1')->assertOk()->assertSee($entry->description);
        $this->get($url)->assertOk();
        $this->assertAttentionCount(0);
        $this->get('/correspondence?box=inbox')->assertOk()->assertSee($entry->description);
        $this->postJson($url.'/decision', [
            'action' => 'paid', 'version' => 2, 'payment_confirmed' => 1, 'advance_account_link_id' => $link->id,
        ])->assertOk();
        $this->assertAttentionCount(0);
        $this->get('/correspondence?box=archive')->assertOk()->assertSee($entry->description);
    }

    public function test_return_to_an_empty_unread_page_keeps_filters_on_the_last_available_page(): void
    {
        $entry = $this->submitPayment($this->supervisor, 'advance', 'Travel advance');
        $context = ['box'=>'inbox', 'entry_kind'=>'advance', 'attention'=>1];
        $this->actingAs($this->internal)
            ->get(route('correspondence.index', $context + ['page'=>2]))
            ->assertRedirect(route('correspondence.index', $context + ['page'=>1]));
        $this->get(route('correspondence.index', $context + ['page'=>1]))->assertOk()->assertSee($entry->description);
    }

    public function test_existing_inbox_and_details_stay_available_before_the_view_table_is_installed(): void
    {
        $entry = $this->submitPayment($this->supervisor, 'advance', 'New advance');
        Schema::rename('personnel_payment_views', 'pending_payment_views');
        try {
            $this->actingAs($this->internal);
            $this->assertAttentionCount(0);
            $this->get('/correspondence?box=inbox')->assertOk()->assertSee($entry->description);
            $this->get(route('correspondence.advances.show', $entry))->assertOk();
        } finally {
            Schema::rename('pending_payment_views', 'personnel_payment_views');
        }
        $this->assertAttentionCount(1);
    }
}
