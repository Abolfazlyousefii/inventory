<?php

namespace Tests\Feature;

use App\Models\Letter;
use App\Models\User;
use App\Policies\LetterPolicy;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class HallCorrespondenceTest extends TestCase
{
    use RefreshDatabase;

    public function test_overview_handles_an_empty_company_and_attributes_late_referrals_only_to_their_owner(): void
    {
        $this->unlock()->getJson('/hall/correspondence')->assertOk()->assertJsonPath('summary.total', 0)->assertJsonCount(0, 'overview.distribution')->assertJsonCount(0, 'overview.owners')->assertJsonCount(0, 'overview.attention')->assertJsonCount(0, 'overview.recent');
        $letter = $this->letter();
        $assignee = User::factory()->create();
        $letter->referrals()->create(['from_user_id' => $this->recipient->id, 'to_user_id' => $assignee->id, 'status' => 'pending', 'note' => 'PRIVATE-NOTE', 'due_at' => now()->subHour()]);
        $data = $this->getJson('/hall/correspondence')->assertOk()->json('overview.owners');
        $byId = collect($data)->keyBy('id');
        $this->assertSame(0, $byId[$this->recipient->id]['overdue']);
        $this->assertSame(1, $byId[$assignee->id]['overdue']);
        $this->assertSame(2, array_sum(array_column($data, 'count')));
    }

    public function test_management_overview_uses_all_letters_and_deduplicates_open_work_per_person(): void
    {
        $late = $this->letter('نامه قدیمی', 'pending', ['sent_at' => now()->subDays(5), 'due_at' => now()->subDay()]);
        $late->referrals()->create(['from_user_id' => $this->sender->id, 'to_user_id' => $this->recipient->id, 'status' => 'pending', 'note' => 'PRIVATE-NOTE', 'due_at' => now()->subDay()]);
        $closed = $this->letter('مختومه', 'pending', ['closed_at' => now()]);
        $this->letter('پاسخ', 'answered');
        $this->letter('PRIVATE-DRAFT', 'pending', ['sent_at' => null]);
        $before = $this->fingerprint();
        $data = $this->unlock()->getJson('/hall/correspondence?q=ناموجود')->assertOk()->assertJsonPath('total', 0)
            ->assertJsonPath('summary.closed', 1)->assertDontSee('PRIVATE-NOTE')->assertDontSee('PRIVATE-BODY')->assertDontSee('PRIVATE-DRAFT')->json();
        $this->assertSame(3, array_sum(array_column($data['overview']['distribution'], 'count')));
        $this->assertSame(1, $data['overview']['owners'][0]['count']);
        $this->assertSame(1, $data['overview']['owners'][0]['overdue']);
        $this->assertSame($late->id, $data['overview']['attention'][0]['letter']['id']);
        $this->assertSame(5, $data['overview']['attention'][0]['age_days']);
        $this->assertSame($before, $this->fingerprint());
        $this->getJson('/hall/correspondence?status=all&owner='.$this->recipient->id)->assertOk()->assertJsonPath('total', 1)->assertJsonPath('items.0.id', $late->id);
        $this->getJson('/hall/correspondence?owner=-1')->assertUnprocessable();
    }

    private User $sender;

    private User $recipient;

    public function test_archived_participants_are_masked_in_the_dashboard_and_events_without_dropping_letters(): void
    {
        $letter = $this->letter();
        $before = $this->fingerprint();
        config(['personnel.archived_user_ids'=>[$this->sender->id, $this->recipient->id]]);
        $this->unlock()->getJson('/hall/correspondence')->assertOk()
            ->assertJsonPath('summary.total', 1)->assertJsonCount(0, 'overview.owners')
            ->assertJsonPath('items.0.sender', 'همکار سابق')
            ->assertJsonPath('items.0.waiting_on.0', 'همکار سابق')
            ->assertJsonPath('overview.recent.0.actor', 'همکار سابق');
        $this->getJson('/hall/correspondence/'.$letter->id.'/history')->assertOk()
            ->assertJsonPath('items.0.actor', 'همکار سابق');
        $this->assertSame($before, $this->fingerprint());
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(now('Asia/Tehran')->setDate(2026, 12, 10)->setTime(12, 0));
        config(['hall_display.access_key' => 'hall-company-test', 'hall_display.correspondence_enabled' => true]);
        $this->sender = User::factory()->create(['name' => 'فرستنده تست', 'is_active' => true, 'can_access_erp' => true]);
        $this->recipient = User::factory()->create(['name' => 'گیرنده تست', 'is_active' => true, 'can_access_erp' => true]);
    }

    private function unlock(): static
    {
        return $this->withCredentials()->withCookie('hall_management_access', hash_hmac('sha256', 'hall-management-v1', 'hall-company-test'));
    }

    private function letter(string $subject = 'موضوع تست', string $status = 'pending', array $extra = []): Letter
    {
        $letter = Letter::create(array_replace(['sender_id' => $this->sender->id, 'submission_key' => (string) Str::uuid(), 'number' => 'TEST-'.uniqid(), 'subject' => $subject, 'body' => 'PRIVATE-BODY', 'priority' => 'normal', 'sent_at' => now()->subHour()], $extra));
        $letter->mailboxes()->create(['user_id' => $this->sender->id, 'status' => 'sent', 'read_at' => now()]);
        $letter->mailboxes()->create(['user_id' => $this->recipient->id, 'status' => $status]);
        $letter->recipients()->create(['user_id' => $this->recipient->id, 'kind' => 'to']);
        $letter->events()->create(['user_id' => $this->sender->id, 'type' => 'sent', 'data' => ['body' => 'PRIVATE-EVENT-BODY'], 'created_at' => now()->subHour()]);

        return $letter;
    }

    private function fingerprint(): string
    {
        return hash('sha256', json_encode(array_map(fn ($t) => DB::table($t)->orderBy('id')->get()->toArray(), ['letters', 'letter_mailboxes', 'letter_events', 'letter_referrals', 'notifications'])));
    }

    public function test_private_display_key_and_explicit_feature_flag_are_required(): void
    {
        $this->getJson('/hall/correspondence')->assertForbidden();
        $this->getJson('/hall/correspondence/1/history')->assertForbidden();
        $this->actingAs($this->sender)->getJson('/hall/correspondence')->assertForbidden();
        config(['hall_display.correspondence_enabled' => false]);
        $this->unlock()->getJson('/hall/correspondence')->assertNotFound();
        $this->get('/hall')->assertOk()->assertDontSee('data-hall-tab=', false);
        config(['hall_display.correspondence_enabled' => true]);
        $this->get('/hall')->assertOk()->assertSee('جریان مکاتبات')->assertSee('data-hall-tab="orders"', false)->assertSee('id="hall-letters-panel"', false);
    }

    public function test_company_metadata_excludes_drafts_and_never_grants_full_letter_access_or_marks_read(): void
    {
        $letter = $this->letter();
        $draft = $this->letter('PRIVATE-DRAFT', 'pending', ['sent_at' => null]);
        $other = User::factory()->create(['is_active' => true, 'can_access_erp' => true]);
        $this->assertFalse(app(LetterPolicy::class)->view($other, $letter));
        $before = $this->fingerprint();
        $this->actingAs($other)->unlock()->getJson('/hall/correspondence')->assertOk()->assertJsonPath('scope', 'company')
            ->assertJsonPath('total', 1)->assertJsonPath('items.0.subject', 'موضوع تست')->assertJsonPath('summary.pending', 1)
            ->assertJsonMissingPath('items.0.body')->assertDontSee('PRIVATE-BODY')->assertDontSee('PRIVATE-DRAFT')->assertDontSee('PRIVATE-EVENT-BODY')
            ->assertHeader('Cache-Control', 'max-age=0, no-store, private');
        $this->getJson('/hall/correspondence/'.$letter->id.'/history')->assertOk()->assertJsonPath('items.0.action', 'ارسال نامه')->assertDontSee('PRIVATE-EVENT-BODY');
        $this->getJson('/hall/correspondence/'.$draft->id.'/history')->assertNotFound();
        $this->assertSame($before, $this->fingerprint());
        $this->assertNull($letter->mailboxes()->where('user_id', $this->recipient->id)->value('read_at'));
    }

    public function test_partial_answers_and_cc_do_not_hide_pending_work(): void
    {
        $letter = $this->letter('چند گیرنده', 'answered');
        $pending = User::factory()->create();
        $cc = User::factory()->create();
        $letter->mailboxes()->create(['user_id' => $pending->id, 'status' => 'pending']);
        $letter->mailboxes()->create(['user_id' => $cc->id, 'status' => 'sent']);
        $this->unlock()->getJson('/hall/correspondence')->assertOk()->assertJsonPath('items.0.state', 'pending')->assertJsonCount(1, 'items.0.waiting_on');
        $letter->mailboxes()->where('user_id', $pending->id)->update(['status' => 'completed']);
        $this->getJson('/hall/correspondence')->assertOk()->assertJsonPath('items.0.state', 'answered');
    }

    public function test_open_referrals_contribute_to_action_and_overdue_state_and_closed_letters_are_not_overdue(): void
    {
        $letter = $this->letter('ارجاع', 'answered', ['due_at' => now()->subDays(2)]);
        $person = User::factory()->create(['name' => 'مسئول ارجاع']);
        $referral = $letter->referrals()->create(['from_user_id' => $this->recipient->id, 'to_user_id' => $person->id, 'note' => 'PRIVATE-NOTE', 'status' => 'pending', 'due_at' => now()->subHour()]);
        $this->unlock()->getJson('/hall/correspondence?status=overdue')->assertOk()->assertJsonPath('total', 1)->assertJsonPath('items.0.state', 'pending')->assertJsonPath('items.0.waiting_on.0', 'مسئول ارجاع')->assertDontSee('PRIVATE-NOTE');
        $referral->update(['status' => 'completed']);
        $this->getJson('/hall/correspondence?status=overdue')->assertOk()->assertJsonPath('total', 0);
        $letter->update(['closed_at' => now()]);
        $this->getJson('/hall/correspondence')->assertOk()->assertJsonPath('total', 0);
        $this->getJson('/hall/correspondence?status=closed')->assertOk()->assertJsonPath('total', 1)->assertJsonPath('items.0.state', 'closed')->assertJsonPath('items.0.overdue', false);
    }

    public function test_search_filters_keep_company_summary_independent_and_paginate_results(): void
    {
        $this->letter('کابل ویژه', 'pending', ['priority' => 'urgent']);
        for ($i = 0; $i < 21; $i++) {
            $this->letter('نامه '.$i, 'reviewing');
        }
        $this->unlock()->getJson('/hall/correspondence?q=كابل&priority=urgent&status=pending')->assertOk()->assertJsonPath('total', 1)->assertJsonPath('summary.total', 22);
        $first = $this->getJson('/hall/correspondence?status=all')->assertOk()->assertJsonCount(20, 'items')->assertJsonPath('has_more', true)->json('items');
        $second = $this->getJson('/hall/correspondence?status=all&page=2')->assertOk()->assertJsonCount(2, 'items')->assertJsonPath('has_more', false)->json('items');
        $this->assertSame([], array_values(array_intersect(array_column($first, 'id'), array_column($second, 'id'))));
        $this->getJson('/hall/correspondence?status=invalid')->assertUnprocessable();
        $this->getJson('/hall/correspondence?page=-1')->assertUnprocessable();
    }

    public function test_history_pages_only_real_events_and_uses_event_time_instead_of_insert_order(): void
    {
        $letter = $this->letter();
        for ($i = 0; $i < 21; $i++) {
            $letter->events()->create(['user_id' => $this->recipient->id, 'type' => 'status', 'data' => ['body' => 'PRIVATE-RESULT'], 'created_at' => now()->subMinutes($i)]);
        }
        $letter->events()->create(['user_id' => $this->recipient->id, 'type' => 'read', 'data' => [], 'created_at' => now()->subDays(3)]);
        $this->unlock()->getJson('/hall/correspondence')->assertOk()->assertJsonPath('items.0.activity', 'تغییر وضعیت اقدام');
        $this->getJson('/hall/correspondence/'.$letter->id.'/history')->assertOk()->assertJsonCount(20, 'items')->assertJsonPath('has_more', true)->assertDontSee('PRIVATE-RESULT');
        $this->getJson('/hall/correspondence/'.$letter->id.'/history?page=2')->assertOk()->assertJsonCount(3, 'items')->assertJsonPath('has_more', false);
    }

    public function test_history_exposes_referral_target_and_status_without_private_notes_or_results(): void
    {
        $letter = $this->letter();
        $referral = $letter->referrals()->create(['from_user_id' => $this->sender->id, 'to_user_id' => $this->recipient->id, 'status' => 'answered', 'note' => 'PRIVATE-NOTE']);
        $letter->events()->create(['user_id' => $this->sender->id, 'type' => 'referred', 'data' => ['target_id' => $this->recipient->id, 'note' => 'PRIVATE-NOTE'], 'created_at' => now()->subMinute()]);
        $letter->events()->create(['user_id' => $this->recipient->id, 'type' => 'referral_status', 'data' => ['referral_id' => $referral->id, 'status' => 'answered', 'result' => 'PRIVATE-RESULT'], 'created_at' => now()]);
        $this->unlock()->getJson('/hall/correspondence/'.$letter->id.'/history')->assertOk()
            ->assertJsonPath('items.0.detail', 'ارجاع مربوط به گیرنده تست · پاسخ داده شده')
            ->assertJsonPath('items.1.detail', 'ارجاع به گیرنده تست')->assertDontSee('PRIVATE-NOTE')->assertDontSee('PRIVATE-RESULT');
    }
}
