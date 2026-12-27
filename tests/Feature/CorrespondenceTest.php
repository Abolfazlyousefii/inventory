<?php

namespace Tests\Feature;

use App\Models\Letter;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

class CorrespondenceTest extends TestCase
{
    use RefreshDatabase;

    private function person(string $level = 'department_manager', string $department = 'واحد آزمایشی'): User
    {
        return User::factory()->create([
            'organization_level' => $level,
            'department' => $department,
            'show_in_organization_chart' => true,
            'is_active' => true,
            'can_access_erp' => true,
        ]);
    }

    private function payload(array $recipients, array $extra = []): array
    {
        return $extra + ['submission_key' => (string) Str::uuid(), 'intent' => 'send', 'subject' => 'Test letter', 'body' => 'Official text', 'priority' => 'normal', 'to' => $recipients];
    }


    public function test_inbox_exposes_all_mailboxes_and_collapses_advanced_filters(): void
    {
        $actor = $this->person();
        $boxes = ['inbox', 'sent', 'drafts', 'received', 'referred', 'archive'];

        foreach ($boxes as $active) {
            $response = $this->actingAs($actor)->get(route('correspondence.index', ['box' => $active]));
            $response->assertOk()->assertViewHas('box', $active);
            $html = $response->getContent();
            $this->assertSame(1, preg_match('~<nav class="ci-nav"[^>]*>(.*?)</nav>~s', $html, $nav));
            $this->assertStringNotContainsString('<details', $nav[1]);
            $this->assertStringNotContainsString('<summary', $nav[1]);
            foreach ($boxes as $box) {
                $this->assertStringContainsString('data-ci-box="'.$box.'"', $nav[1]);
                $this->assertStringContainsString(route('correspondence.index', ['box' => $box]), $nav[1]);
            }
            $this->assertSame(1, substr_count($nav[1], 'aria-current="page"'));
            $this->assertMatchesRegularExpression('~data-ci-box="'.preg_quote($active, '~').'"\s+aria-current="page"~', $nav[1]);
            $this->assertStringContainsString('name="box" value="'.$active.'"', $html);
            $this->assertStringNotContainsString('<select name="box"', $html);
            $this->assertSame(1, preg_match('~<details class="ci-filter-disclosure"[^>]*>(.*?)</details>~s', $html, $filters));
            $this->assertMatchesRegularExpression('~<details class="ci-filter-disclosure"\\s*>~', $html);
            $this->assertStringContainsString('<summary class="co-button ci-filter-toggle">', $filters[1]);
            $this->assertStringContainsString('class="ci-filter-options"', $filters[1]);
            foreach (['number', 'sender', 'priority', 'status', 'read', 'from', 'until'] as $name) {
                $this->assertStringContainsString('name="'.$name.'"', $filters[1]);
            }
        }

        $this->get(route('correspondence.index', [
            'box' => 'search', 'subject' => 'Sample', 'number' => '1405-M-001',
            'sender' => 'Alice', 'priority' => 'urgent', 'status' => 'pending',
            'read' => 'no', 'from' => '2026-12-01', 'until' => '2026-12-09', 'near' => 1,
        ]))->assertOk()->assertViewHas('filters', fn ($filters) =>
            $filters['subject'] === 'Sample' && $filters['number'] === '1405-M-001'
            && $filters['sender'] === 'Alice' && $filters['priority'] === 'urgent'
            && $filters['status'] === 'pending' && $filters['read'] === 'no'
            && $filters['from'] === '2026-12-01' && $filters['until'] === '2026-12-09'
            && (string) $filters['near'] === '1')
            ->assertSee('name="near" value="1"', false)
            ->assertSee('value="1405-M-001"', false)
            ->assertSee('value="Alice"', false)
            ->assertSee('name="box" value="search"', false)
            ->assertSee('class="ci-filter-count"', false)
            ->assertSee('class="ci-filter-clear"', false);
    }

    public function test_inbox_separates_direct_and_copy_recipients_for_the_current_user(): void
    {
        $sender = $this->person();
        $reader = $this->person();
        $other = $this->person();
        $outsider = $this->person();

        $this->actingAs($sender)->post('/correspondence', $this->payload([$reader->id], [
            'cc' => [$other->id], 'subject' => 'Topic direct',
        ]))->assertRedirect();
        $direct = Letter::where('subject', 'Topic direct')->firstOrFail();
        $this->post('/correspondence', $this->payload([$other->id], [
            'cc' => [$reader->id], 'subject' => 'Topic copy', 'priority' => 'important',
        ]))->assertRedirect();
        $copy = Letter::where('subject', 'Topic copy')->firstOrFail();
        $this->post('/correspondence', $this->payload([$outsider->id], [
            'subject' => 'Private hidden letter',
        ]))->assertRedirect();
        $this->post('/correspondence', $this->payload([$reader->id], [
            'intent' => 'draft', 'subject' => 'Unsent hidden draft',
        ]))->assertRedirect();
        $this->post('/correspondence', $this->payload([$other->id], [
            'subject' => 'Referral only',
        ]))->assertRedirect();
        $referral = Letter::where('subject', 'Referral only')->firstOrFail();
        $this->actingAs($other)->post('/correspondence/'.$referral->id.'/refer', [
            'targets' => [$reader->id], 'note' => 'For review',
        ])->assertRedirect();

        $this->actingAs($reader)->get('/correspondence?box=inbox')
            ->assertOk()->assertViewHas('inboxKindCounts', ['all'=>2, 'to'=>1, 'cc'=>1])
            ->assertViewHas('letters', fn ($letters) => $letters->total() === 2
                && $letters->getCollection()->every(fn ($letter) =>
                    $letter->relationLoaded('recipients') && $letter->recipients->count() === 1
                    && (int) $letter->recipients->first()->user_id === (int) $reader->id))
            ->assertSee('Topic direct')->assertSee('Topic copy')
            ->assertDontSee('Private hidden letter')->assertDontSee('Unsent hidden draft')
            ->assertDontSee('Referral only')
            ->assertSee('<nav class="ci-kind-nav"', false)
            ->assertSee('data-ci-kind-filter="all"', false)
            ->assertSee('data-ci-kind-filter="to"', false)
            ->assertSee('data-ci-recipient-kind="to"', false)
            ->assertSee('data-ci-recipient-kind="cc"', false)
            ->assertSee('class="ci-copy-label"', false);

        $this->get('/correspondence?box=inbox&recipient_kind=to')
            ->assertOk()->assertViewHas('letters', fn ($letters) => $letters->total() === 1 && $letters->first()->is($direct))
            ->assertSee('Topic direct')->assertDontSee('Topic copy')->assertDontSee('class="ci-copy-label"', false);
        $this->get('/correspondence?box=inbox&recipient_kind=cc')
            ->assertOk()->assertViewHas('letters', fn ($letters) => $letters->total() === 1 && $letters->first()->is($copy))
            ->assertSee('Topic copy')->assertDontSee('Topic direct')
            ->assertSee('name="recipient_kind" value="cc"', false)
            ->assertSee('class="ci-copy-label"', false);
        $this->get('/correspondence?box=inbox&recipient_kind=cc&subject=Topic&priority=important')
            ->assertOk()->assertViewHas('inboxKindCounts', ['all'=>1, 'to'=>0, 'cc'=>1])
            ->assertSee('Topic copy')->assertDontSee('Topic direct');
        $this->get('/correspondence?box=inbox&recipient_kind=to&subject=Topic&priority=important')
            ->assertOk()->assertViewHas('letters', fn ($letters) => $letters->total() === 0)
            ->assertViewHas('inboxKindCounts', ['all'=>1, 'to'=>0, 'cc'=>1]);
        $this->get('/correspondence?box=received&recipient_kind=cc')
            ->assertOk()->assertViewHas('letters', fn ($letters) => $letters->total() === 1 && $letters->first()->is($referral))
            ->assertViewHas('inboxKindCounts', fn ($counts) => $counts === null)
            ->assertViewHas('recipientKind', fn ($kind) => $kind === null)
            ->assertDontSee('<nav class="ci-kind-nav"', false);
        $this->getJson('/correspondence?box=inbox&recipient_kind=invalid')->assertUnprocessable();
        $this->assertNull($copy->mailboxes()->where('user_id', $reader->id)->value('read_at'));

        $this->post('/correspondence/'.$copy->id.'/archive')->assertRedirect();
        $this->get('/correspondence?box=inbox')
            ->assertOk()->assertViewHas('inboxKindCounts', ['all'=>1, 'to'=>1, 'cc'=>0])
            ->assertDontSee('Topic copy');
        $this->get('/correspondence?box=archive')->assertOk()->assertSee('Topic copy')
            ->assertViewHas('inboxKindCounts', fn ($counts) => $counts === null)
            ->assertViewHas('recipientKind', fn ($kind) => $kind === null)
            ->assertDontSee('<nav class="ci-kind-nav"', false);

        // A copy for one user is a direct letter for its original addressee.
        $this->actingAs($other)->get('/correspondence?box=inbox&recipient_kind=cc')
            ->assertOk()->assertViewHas('letters', fn ($letters) => $letters->total() === 1 && $letters->first()->is($direct));
        $this->get('/correspondence?box=inbox&recipient_kind=to')
            ->assertOk()->assertSee('Topic copy')->assertDontSee('Topic direct');
    }

    public function test_inbox_recipient_filter_and_counts_apply_before_pagination(): void
    {
        $sender = $this->person();
        $reader = $this->person();
        $other = $this->person();

        // Historical fixtures exercise the inbox projection without sending notifications.
        for ($i = 1; $i <= 23; $i++) {
            $letter = Letter::create([
                'sender_id' => $sender->id, 'submission_key' => (string) Str::uuid(),
                'subject' => 'Pagination example '.$i, 'body' => 'Body',
                'priority' => 'normal', 'sent_at' => now(),
            ]);
            $kind = $i <= 21 ? 'cc' : 'to';
            $letter->recipients()->create(['user_id'=>$reader->id, 'kind'=>$kind]);
            $letter->recipients()->create(['user_id'=>$other->id, 'kind'=>'to']);
            $letter->mailboxes()->create(['user_id'=>$reader->id, 'status'=>$kind === 'cc' ? 'sent' : 'pending']);
        }

        $this->actingAs($reader)->get('/correspondence?box=inbox&recipient_kind=cc&subject=Pagination')
            ->assertOk()->assertViewHas('inboxKindCounts', ['all'=>23, 'to'=>2, 'cc'=>21])
            ->assertViewHas('letters', fn ($letters) => $letters->total() === 21
                && $letters->count() === 20
                && str_contains($letters->nextPageUrl(), 'recipient_kind=cc')
                && str_contains($letters->nextPageUrl(), 'subject=Pagination'));
        $this->get('/correspondence?box=inbox&recipient_kind=cc&subject=Pagination&page=2')
            ->assertOk()->assertViewHas('inboxKindCounts', ['all'=>23, 'to'=>2, 'cc'=>21])
            ->assertViewHas('letters', fn ($letters) => $letters->total() === 21
                && $letters->count() === 1 && $letters->currentPage() === 2);
    }

    public function test_send_read_edit_archive_and_access_are_independent(): void
    {
        $sender = $this->person(); $first = $this->person('supervisor'); $second = $this->person(); $other = $this->person();
        $payload = $this->payload([$first->id, $second->id]);
        $this->actingAs($sender)->post('/correspondence', $payload)->assertRedirect();
        $letter = Letter::firstOrFail(); $url = '/correspondence/'.$letter->id;
        $this->post('/correspondence', $payload)->assertRedirect();
        $this->assertSame(1, Letter::count());
        $this->actingAs($other)->get($url)->assertForbidden();
        $this->actingAs($first)->get($url)->assertOk();
        $this->assertNotNull($letter->mailboxes()->where('user_id', $first->id)->value('read_at'));
        $this->assertNull($letter->mailboxes()->where('user_id', $second->id)->value('read_at'));
        $this->post($url.'/archive')->assertRedirect();
        $this->assertNull($letter->mailboxes()->where('user_id', $second->id)->value('archived_at'));
        $this->actingAs($sender)->delete($url)->assertForbidden();
        $this->put($url, ['subject'=>'Tampered','body'=>'Changed','priority'=>'normal','intent'=>'update','to'=>[$other->id]])->assertSessionHasErrors('to');
        $this->travel(10)->minutes();
        $this->put($url, ['subject'=>'Updated','body'=>'Changed','priority'=>'urgent','intent'=>'update'])->assertRedirect();
        $this->assertSame(2, $letter->versions()->count());
        $this->travel(5)->minutes();
        $this->put($url, ['subject'=>'Late','body'=>'Late','priority'=>'normal','intent'=>'update'])->assertForbidden();
        $this->assertSame('Updated', $letter->fresh()->subject);
    }

    public function test_referral_chain_reply_and_closure_preserve_original(): void
    {
        $a=$this->person(); $b=$this->person(); $c=$this->person('staff'); $d=$this->person('staff');
        $c->update(['manager_id' => $b->id]);
        $d->update(['manager_id' => $c->id]);
        $this->actingAs($a)->post('/correspondence', $this->payload([$b->id]))->assertRedirect();
        $letter=Letter::firstOrFail(); $url='/correspondence/'.$letter->id;
        $this->actingAs($b)->post($url.'/refer', ['targets'=>[$c->id],'note'=>'Review'])->assertRedirect();
        $parent=$letter->referrals()->firstOrFail();
        $this->actingAs($c)->post($url.'/refer', ['targets'=>[$d->id],'note'=>'Check','parent_referral_id'=>$parent->id])->assertRedirect();
        $child=$letter->referrals()->where('to_user_id',$d->id)->firstOrFail();
        $this->assertEquals($parent->id,$child->parent_referral_id);
        $this->actingAs($b)->post($url.'/referrals/'.$child->id, ['status'=>'completed','result'=>'Unauthorized'])->assertForbidden();
        $this->actingAs($d)->post($url.'/referrals/'.$child->id, ['status'=>'answered','result'=>'Done'])->assertRedirect();
        $this->actingAs($c)->post($url.'/referrals/'.$child->id, ['status'=>'completed'])->assertRedirect();
        $this->post($url.'/referrals/'.$parent->id, ['status'=>'answered','result'=>'Done'])->assertRedirect();
        $this->actingAs($b)->post($url.'/referrals/'.$parent->id, ['status'=>'completed'])->assertRedirect();
        $this->post($url.'/reply', ['body'=>'Text reply'])->assertRedirect();
        $this->post('/correspondence', $this->payload([$a->id], ['related_letter_id'=>$letter->id,'relation_type'=>'reply']))->assertRedirect();
        $this->assertSame(2, Letter::count());
        $this->assertEquals($letter->id, Letter::latest('id')->first()->related_letter_id);
        $this->actingAs($a)->post($url.'/close')->assertRedirect();
        $this->assertNotNull($letter->fresh()->closed_at);
        $this->assertGreaterThan(5, $letter->events()->count());
    }

    public function test_discussion_and_recipient_changes_preserve_the_body_and_enforce_current_access(): void
    {
        $sender = $this->person();
        $direct = $this->person();
        $copy = $this->person();
        $added = $this->person();
        $outsider = $this->person('staff', 'واحد دیگر');
        $this->actingAs($sender)->post('/correspondence', $this->payload([$direct->id], ['cc' => [$copy->id]]))->assertRedirect();
        $letter = Letter::sole();
        $url = route('correspondence.show', $letter);
        $changeUrl = route('correspondence.recipients.update', $letter);
        $discussion = route('correspondence.discussion.store', $letter);
        $this->actingAs($direct)->post($discussion, ['discussion_body'=>'First shared answer'])->assertRedirect();
        $this->actingAs($sender)->post($discussion, ['discussion_body'=>'Second shared answer'])->assertRedirect();
        $this->actingAs($copy)->get($url)->assertOk()->assertSeeInOrder(['First shared answer','Second shared answer']);
        $this->actingAs($direct)->post('/correspondence', $this->payload([$sender->id], [
            'subject'=>'Private historical answer','related_letter_id'=>$letter->id,'relation_type'=>'reply',
        ]))->assertRedirect();
        $private = Letter::where('related_letter_id',$letter->id)->sole();

        $this->travel(16)->minutes();
        $change = ['recipient_version'=>$letter->recipientVersion(), 'to'=>[$direct->id], 'cc'=>[$added->id]];
        $this->actingAs($direct)->putJson($changeUrl, $change)->assertForbidden();
        $this->actingAs($sender)->putJson($changeUrl, $change + ['body'=>'Late change'])->assertUnprocessable();
        $this->putJson($changeUrl, array_replace($change, ['cc'=>[$outsider->id]]))->assertUnprocessable();
        $this->put($changeUrl,$change)->assertRedirect($url);
        $this->putJson($changeUrl,$change)->assertConflict();
        $this->assertSame('Official text',$letter->fresh()->body);
        $this->assertSame(1,$letter->versions()->count());
        $this->assertSame(1,$letter->events()->where('type','recipients_updated')->count());

        $this->actingAs($added)->get($url)->assertOk()->assertSeeInOrder(['First shared answer','Second shared answer'])
            ->assertDontSee('Private historical answer');
        $this->get(route('correspondence.show',$private))->assertForbidden();
        $this->actingAs($copy)->get($url)->assertForbidden();
        $this->post($discussion,['discussion_body'=>'No longer a participant'])->assertForbidden();
        $this->assertFalse(\App\Models\SystemNotification::forUser($copy)->where('notifiable_type', Letter::class)
            ->where('notifiable_id', $letter->id)->exists());
    }

    public function test_populated_mailboxes_eager_load_only_the_current_users_mailbox(): void
    {
        $sender = $this->person();
        $recipient = $this->person('supervisor');
        $other = $this->person();

        $this->actingAs($sender)->post('/correspondence', $this->payload([], [
            'intent' => 'draft', 'subject' => 'My private draft',
        ]))->assertRedirect();
        $draft = Letter::where('subject', 'My private draft')->firstOrFail();
        $this->actingAs($other)->post('/correspondence', $this->payload([], [
            'intent' => 'draft', 'subject' => "Someone else's private draft",
        ]))->assertRedirect();

        $this->actingAs($sender)->get('/correspondence?box=drafts')
            ->assertOk()
            ->assertSee('My private draft')
            ->assertDontSee("Someone else's private draft")
            ->assertViewHas('letters', fn ($letters) => $letters->total() === 1
                && $letters->first()->is($draft)
                && $letters->first()->relationLoaded('mailboxes'));

        $this->post('/correspondence', $this->payload([$recipient->id], [
            'cc' => [$other->id], 'subject' => 'Sent mailbox regression',
        ]))->assertRedirect();
        $sent = Letter::where('subject', 'Sent mailbox regression')->firstOrFail();

        $assertPersonalMailbox = fn (User $user) => fn ($letters) => $letters->total() === 1
            && $letters->first()->is($sent)
            && $letters->first()->relationLoaded('mailboxes')
            && $letters->first()->mailboxes->count() === 1
            && (int) $letters->first()->mailboxes->first()->user_id === (int) $user->id;

        $this->get('/correspondence?box=sent')->assertOk()
            ->assertViewHas('letters', $assertPersonalMailbox($sender));
        $this->actingAs($recipient)->get('/correspondence?box=inbox')->assertOk()
            ->assertViewHas('letters', $assertPersonalMailbox($recipient));
    }

    public function test_drafts_eligibility_and_private_files(): void
    {
        Storage::fake('local');
        config(['filesystems.disks.messenger_s3.bucket' => 'private-correspondence-test', 'filesystems.disks.arvan.bucket' => 'public-test']);
        Storage::fake('messenger_s3');
        $a=$this->person(); $b=$this->person('staff'); $staff=$this->person('staff');
        $b->update(['manager_id' => $a->id]);
        $site = $this->person('staff'); $site->update(['can_access_erp' => false]);
        $inactive = $this->person(); $inactive->update(['is_active' => false]);
        $expected = app(\App\Services\Correspondence\RecipientPolicy::class)->availableTo($a)->pluck('id')->sort()->values()->all();
        $this->actingAs($a)->get('/correspondence/create')->assertOk()
            ->assertViewHas('people', fn ($people) => $people->pluck('id')->sort()->values()->all() === $expected);
        foreach ([$site, $inactive, $a] as $excluded) {
            $this->post('/correspondence', $this->payload([$excluded->id]))->assertSessionHasErrors('to');
        }
        $this->assertFalse(\App\Services\Correspondence\Eligibility::allows($site));
        $this->assertFalse(\App\Services\Correspondence\Eligibility::allows($inactive));
        $this->actingAs($a);
        $this->post('/correspondence', $this->payload([], ['intent'=>'draft']))->assertRedirect();
        $draft=Letter::firstOrFail();
        $this->actingAs($b)->get('/correspondence/'.$draft->id)->assertForbidden();
        $this->actingAs($a)->delete('/correspondence/'.$draft->id)->assertRedirect();
        $this->assertSame(0,Letter::count());
        $this->post('/correspondence', $this->payload([$b->id], ['attachments'=>[UploadedFile::fake()->create('note.pdf', 10, 'application/pdf')]]))->assertRedirect();
        $letter=Letter::firstOrFail(); $file=$letter->attachments()->firstOrFail();
        $url='/correspondence/'.$letter->id.'/attachments/'.$file->id;
        $this->assertStringStartsWith('correspondence/s3/', $file->path);
        Storage::disk('messenger_s3')->assertExists($file->path);
        Storage::disk('local')->assertMissing($file->path);
        $this->actingAs($staff)->get($url)->assertForbidden();
        $this->actingAs($b)->get($url)->assertOk();
        Storage::disk('local')->put('correspondence/legacy.pdf', 'legacy content');
        $legacy = $letter->attachments()->create(['path'=>'correspondence/legacy.pdf','name'=>'legacy.pdf','size'=>14]);
        $legacyUrl = '/correspondence/'.$letter->id.'/attachments/'.$legacy->id;
        $this->get($legacyUrl)->assertOk();
        $this->actingAs($staff)->get($legacyUrl)->assertForbidden();
        $this->actingAs($b);
        $this->post('/correspondence', $this->payload([$a->id]))->assertRedirect();
        $this->assertSame(2, Letter::count());
    }
    public function test_correspondence_is_nested_under_personnel_for_eligible_users_only(): void
    {
        $manager = $this->person('department_manager');
        $staff = $this->person('staff');
        $this->actingAs($manager)
            ->view('layouts.sidebar')
            ->assertSeeInOrder([
                'data-accordion-section="personnel"',
                '<div class="sidebar-accordion-panel" data-accordion-panel><div class="sidebar-submenu">',
                '<a class="sidebar-sublink',
                'href="'.route('correspondence.index').'">',
                'مکاتبات اداری</a>',
                '<a class="sidebar-correspondence-badge sidebar-correspondence-badge--child"',
                'href="'.e(route('correspondence.index',['box'=>'search','attention'=>1])).'"',
            ], false)
            ->assertDontSee('href="'.route('correspondence.index').'" title="مکاتبات اداری"', false);

        $this->actingAs($staff)
            ->view('layouts.sidebar')
            ->assertSee('مکاتبات اداری');
    }

    public function test_active_erp_users_are_eligible_regardless_of_roles_or_organization_level(): void
    {
        // Organizational level and legacy roles no longer restrict correspondence.
        $manager = User::factory()->create([
            'organization_level' => 'staff',
            'is_active' => true,
            'can_access_erp' => true,
        ]);
        $manager->assignRole(\Spatie\Permission\Models\Role::findOrCreate('SaleManager', 'web'));

        $this->assertTrue(\App\Services\Correspondence\Eligibility::allows($manager));
        $this->assertTrue(\App\Services\Correspondence\Eligibility::users()->whereKey($manager->id)->exists());
        $this->actingAs($manager)->get('/correspondence')->assertOk();
        $this->actingAs($manager)->view('layouts.sidebar')->assertSee('مکاتبات اداری');

        $systemAdmin = User::factory()->create([
            'organization_level' => null,
            'is_active' => true,
            'can_access_erp' => true,
        ]);
        $systemAdmin->assignRole(\Spatie\Permission\Models\Role::findOrCreate('admin', 'web'));

        $this->actingAs($systemAdmin)->get('/correspondence')->assertOk();
        $this->actingAs($systemAdmin)->view('layouts.sidebar')->assertSee('مکاتبات اداری');
    }

    public function test_admin_wildcard_cannot_read_letters_or_personal_notifications(): void
    {
        $sender=$this->person(); $target=$this->person(); $admin=$this->person('staff');
        $admin->assignRole(\Spatie\Permission\Models\Role::findOrCreate('admin','web'));
        $this->actingAs($sender)->post('/correspondence',$this->payload([$target->id],['priority'=>'urgent']))->assertRedirect();
        $letter=Letter::firstOrFail();
        $this->actingAs($admin)->get('/correspondence')->assertOk();
        $this->get('/correspondence/'.$letter->id)->assertForbidden();
        $this->assertSame(0,\App\Models\SystemNotification::query()->forUser($admin)->where('type','correspondence')->count());
        $this->assertSame(1,\App\Models\SystemNotification::query()->forUser($target)->where('type','correspondence')->count());
        $admin->update(['organization_level'=>'department_manager']);
        $this->actingAs($admin->fresh())->get('/correspondence/'.$letter->id)->assertForbidden();
    }

    public function test_numbering_cc_and_deadline_reminders(): void
    {
        $sender=$this->person(); $target=$this->person(); $cc=$this->person('staff');
        $cc->update(['manager_id' => $sender->id]);
        $this->actingAs($sender)->post('/correspondence',$this->payload([$target->id],['cc'=>[$cc->id],'due_at'=>now()->addHours(2)->format('Y-m-d H:i:s')]))->assertRedirect();
        $this->post('/correspondence',$this->payload([$target->id]))->assertRedirect();
        $letters=Letter::orderBy('id')->get();
        $this->assertNotSame($letters[0]->number,$letters[1]->number);
        $this->assertMatchesRegularExpression('/^\d{4}-M-\d{6,}$/',$letters[0]->number);
        $this->assertSame('cc',$letters[0]->recipients()->where('user_id',$cc->id)->value('kind'));
        // NotificationService hashes event keys. Identify reminders by their actual
        // notification type, related letter and title rather than the legacy key format.
        $reminders = \App\Models\SystemNotification::query()
            ->where('type', 'correspondence')
            ->where('notifiable_type', Letter::class)
            ->where('notifiable_id', $letters[0]->id)
            ->where('title', 'نزدیک شدن مهلت اقدام نامه');
        $this->assertSame(0, (clone $reminders)->count());
        $this->artisan('correspondence:remind')->assertSuccessful();
        $this->assertSame(1, (clone $reminders)->where('user_id', $target->id)->count());
        $this->artisan('correspondence:remind')->assertSuccessful();
        $this->assertSame(1, (clone $reminders)->where('user_id', $target->id)->count());
        $this->assertSame(0, (clone $reminders)->where('user_id', $cc->id)->count());
        $this->assertSame(1, (clone $reminders)->count());
        $this->actingAs($cc)->get('/correspondence/'.$letters[0]->id)->assertOk();
    }

    public function test_new_correspondence_compose_uses_card_sections_and_keeps_primary_recipients_collapsed_by_default(): void
    {
        $sender = $this->person();
        $recipient = $this->person('staff');
        $recipient->update(['manager_id' => $sender->id]);

        $response = $this->actingAs($sender)
            ->get(route('correspondence.create'))
            ->assertOk();

        $html = $response->getContent();

        $response->assertSee('co-compose-card--recipients', false)
            ->assertSee('co-compose-card--content', false)
            ->assertSee('co-compose-card--settings', false)
            ->assertSee('co-compose-card--attachments', false)
            ->assertSee('co-compose-actions', false)
            ->assertSee('data-co-picker', false);

        $this->assertMatchesRegularExpression(
            '/<details class="co-picker" data-co-picker\s*>\s*<summary>[\s\S]*?<strong>گیرندگان اصلی<\/strong>/',
            $html
        );
        $this->assertDoesNotMatchRegularExpression(
            '/<details class="co-picker" data-co-picker[^>]*\bopen\b[^>]*>\s*<summary>[\s\S]*?<strong>گیرندگان اصلی<\/strong>/',
            $html
        );
    }

    public function test_correspondence_compose_has_polished_heading_fields_and_accessible_attachment_picker(): void
    {
        $sender = $this->person();
        $response = $this->actingAs($sender)->get(route('correspondence.create'))->assertOk();

        $response->assertSee('co-compose-hero', false)
            ->assertSee('co-compose-field--subject', false)
            ->assertSee('co-compose-field--body', false)
            ->assertSee('co-section-step', false)
            ->assertSee('co-picker-symbol', false)
            ->assertSee('co-upload-zone', false)
            ->assertSee('co-upload-input', false)
            ->assertSee('aria-describedby="co-attachment-help"', false);

        $this->assertMatchesRegularExpression(
            '/<input[^>]*type="file"[^>]*name="attachments\\[\\]"[^>]*multiple[^>]*data-co-files/',
            $response->getContent()
        );
    }


    public function test_new_document_type_page_uses_distinct_cards_and_respects_payment_request_access(): void
    {
        $staff = $this->person('staff');

        $this->actingAs($staff)
            ->get(route('correspondence.choose-type'))
            ->assertOk()
            ->assertSee('co-type-grid', false)
            ->assertSee('co-type-card--letter', false)
            ->assertSee(route('correspondence.create'), false)
            ->assertSee('شروع مکاتبه')
            ->assertDontSee('<a class="co-type-card co-type-card--advance"', false)
            ->assertDontSee('<a class="co-type-card co-type-card--expense"', false);

        $admin = $this->person('internal_manager');
        $admin->assignRole(\Spatie\Permission\Models\Role::findOrCreate('admin', 'web'));

        $this->actingAs($admin)
            ->get(route('correspondence.choose-type'))
            ->assertOk()
            ->assertSee('<a class="co-type-card co-type-card--letter"', false)
            ->assertSee('<a class="co-type-card co-type-card--advance"', false)
            ->assertSee('<a class="co-type-card co-type-card--expense"', false)
            ->assertSee('href="'.route('correspondence.advances.create').'"', false)
            ->assertSee('href="'.route('correspondence.expenses.create').'"', false)
            ->assertSee('--co-type-accent: #23677f', false)
            ->assertSee('--co-type-accent: #16815d', false)
            ->assertSee('--co-type-accent: #b96a2d', false);
    }


    public function test_compose_emoji_picker_is_accessible_and_letter_body_preserves_emoji(): void
    {
        $sender = $this->person();
        $recipient = $this->person('staff');
        $recipient->update(['manager_id' => $sender->id]);

        $this->actingAs($sender)
            ->get(route('correspondence.create'))
            ->assertOk()
            ->assertSee('data-co-emoji-picker', false)
            ->assertSee('data-co-emoji-toggle', false)
            ->assertSee('aria-expanded="false"', false)
            ->assertSee('data-co-emoji-panel', false)
            ->assertSee('aria-controls="co-emoji-panel"', false)
            ->assertSee('data-co-letter-body', false)
            ->assertSee('data-co-emoji="🙏"', false);

        $body = 'با سلام 😊🙏✨';

        $this->post(route('correspondence.store'), $this->payload([$recipient->id], ['body' => $body]))
            ->assertRedirect();

        $letter = Letter::where('subject', 'Test letter')->firstOrFail();

        $this->assertSame($body, $letter->fresh()->body);

        $this->actingAs($recipient)
            ->get(route('correspondence.show', $letter))
            ->assertOk()
            ->assertSee($body);
    }


    public function test_letter_detail_has_distinct_phase_one_document_and_action_regions(): void
    {
        $sender = $this->person();
        $recipient = $this->person();

        $this->actingAs($sender)->post('/correspondence', $this->payload(
            [$recipient->id],
            ['subject' => 'Phase one detail presentation']
        ))->assertRedirect();

        $letter = Letter::where('subject', 'Phase one detail presentation')->firstOrFail();

        $response = $this->actingAs($sender)
            ->get(route('correspondence.show', $letter))
            ->assertOk();

        $html = $response->getContent();

        foreach ([
            'cw-letter-overview',
            'cw-letter-title-wrap',
            'cw-letter-status',
            'cw-meta-card--to',
            'cw-meta-card--cc',
            'cw-meta-card--due',
            'cw-meta-card--status',
            'cw-body-card',
            'cw-side-state',
            'cw-action-primary',
        ] as $hook) {
            $this->assertStringContainsString($hook, $html, "Missing phase-one detail design hook: {$hook}");
        }
    }



    public function test_shared_reply_composer_has_a_searchable_emoji_editor_and_distinguishes_own_messages(): void
    {
        $sender = $this->person();
        $recipient = $this->person();

        $this->actingAs($sender)->post('/correspondence', $this->payload(
            [$recipient->id],
            ['subject' => 'Phase two conversation editor']
        ))->assertRedirect();

        $letter = Letter::where('subject', 'Phase two conversation editor')->firstOrFail();

        $this->actingAs($recipient)
            ->get(route('correspondence.show', $letter))
            ->assertOk()
            ->assertSee('cw-reply-composer', false)
            ->assertSee('data-co-discussion-body', false)
            ->assertSee('data-co-emoji-picker', false)
            ->assertSee('data-co-emoji-search', false)
            ->assertSee('data-co-emoji-keywords="تشکر', false)
            ->assertSee('id="co-discussion-emoji-panel"', false)
            ->assertSee('data-co-emoji-empty', false)
            ->assertSee('ارسال پاسخ', false);

        $this->post(route('correspondence.discussion.store', $letter), [
            'discussion_body' => 'پاسخ من 😊',
        ])->assertRedirect();

        $this->get(route('correspondence.show', $letter))
            ->assertOk()
            ->assertSee('cw-legacy-row is-mine', false)
            ->assertSee('پاسخ من 😊');
    }



    public function test_emoji_picker_popovers_align_inside_the_right_to_left_correspondence_content(): void
    {
        $sender = $this->person();
        $recipient = $this->person();

        $this->actingAs($sender)->post('/correspondence', $this->payload(
            [$recipient->id],
            ['subject' => 'Emoji picker layout regression']
        ))->assertRedirect();

        $letter = Letter::where('subject', 'Emoji picker layout regression')->firstOrFail();

        $html = $this->actingAs($sender)
            ->get(route('correspondence.show', $letter))
            ->assertOk()
            ->getContent();

        $this->assertMatchesRegularExpression(
            '/\\.co \\.co-emoji-panel\\s*\\{(?=[^}]*inset-inline-start\\s*:\\s*0\\s*;)(?=[^}]*inset-inline-end\\s*:\\s*auto\\s*;)[^}]*\\}/s',
            $html,
            'The shared emoji picker must open leftward from its right-aligned trigger in RTL layouts.'
        );

        $this->assertMatchesRegularExpression(
            '/\\.co\\.cw \\.cw-reply-tools \\.co-emoji-panel\\s*\\{(?=[^}]*inset-inline-start\\s*:\\s*0\\s*;)(?=[^}]*inset-inline-end\\s*:\\s*auto\\s*;)[^}]*\\}/s',
            $html,
            'The shared-reply emoji picker must not extend underneath the fixed right sidebar.'
        );
    }



    public function test_inbox_navigation_and_filter_controls_have_distinct_muted_color_variants(): void
    {
        $actor = $this->person();
        $boxes = ['inbox', 'sent', 'drafts', 'received', 'referred', 'archive'];

        foreach ($boxes as $box) {
            $html = $this->actingAs($actor)
                ->get(route('correspondence.index', ['box' => $box]))
                ->assertOk()
                ->getContent();

            $this->assertStringContainsString('ci-heading--'.$box, $html);
            $this->assertStringContainsString('ci-tab--'.$box, $html);
        }

        $html = $this->get(route('correspondence.index', ['box' => 'inbox']))
            ->assertOk()
            ->getContent();

        foreach (['unread', 'urgent', 'pending', 'near'] as $filter) {
            $this->assertStringContainsString('ci-quick-link--'.$filter, $html);
        }

        foreach (['all', 'letter', 'to', 'cc'] as $kind) {
            $this->assertStringContainsString('ci-kind-link--'.$kind, $html);
        }

        foreach ([
            '--ci-blue-soft',
            '--ci-violet-soft',
            '--ci-green-soft',
            '--ci-amber-soft',
            '--ci-slate-soft',
            '.ci-tab--inbox.is-active',
            '.ci-tab--drafts.is-active',
            '.ci-quick-link--urgent',
            '.ci-kind-link--cc.is-active',
        ] as $designHook) {
            $this->assertStringContainsString($designHook, $html);
        }
    }



    public function test_correspondence_inbox_loads_more_rows_as_json_without_visible_pagination(): void
    {
        $sender = $this->person();
        $reader = $this->person();
        $other = $this->person();

        for ($i = 1; $i <= 23; $i++) {
            $letter = Letter::create([
                'sender_id' => $sender->id,
                'submission_key' => (string) Str::uuid(),
                'subject' => 'Infinite scroll example '.$i,
                'body' => 'Body',
                'priority' => 'normal',
                'sent_at' => now()->subSeconds($i),
            ]);

            $letter->recipients()->create(['user_id' => $reader->id, 'kind' => 'to']);
            $letter->recipients()->create(['user_id' => $other->id, 'kind' => 'to']);
            $letter->mailboxes()->create(['user_id' => $reader->id, 'status' => 'pending']);
        }

        $this->actingAs($reader)
            ->get(route('correspondence.index', ['box' => 'inbox', 'subject' => 'Infinite']))
            ->assertOk()
            ->assertSee('data-co-infinite-scroll', false)
            ->assertSee('data-co-infinite-sentinel', false)
            ->assertSee('data-co-load-more', false)
            ->assertDontSee('class="co-pagination"', false)
            ->assertSee('data-co-row-key="letter:', false);

        $response = $this->getJson(route('correspondence.index', [
            'box' => 'inbox',
            'subject' => 'Infinite',
            'page' => 2,
        ]));

        $response->assertOk()
            ->assertJsonStructure(['html', 'next_page_url', 'has_more', 'current_page', 'per_page'])
            ->assertJsonPath('has_more', false)
            ->assertJsonPath('current_page', 2)
            ->assertJsonPath('per_page', 20);

        $html = $response->json('html');
        $this->assertSame(3, substr_count($html, 'class="co-mail-item'));
        $this->assertStringContainsString('data-co-row-key="letter:', $html);
        $this->assertStringNotContainsString('co-pagination', $html);
    }



    public function test_inbox_statuses_use_distinct_semantic_badges_and_drafts_have_their_own_state(): void
    {
        $sender = $this->person();
        $reader = $this->person();
        $statuses = ['pending', 'reviewing', 'answered', 'completed', 'sent', 'closed'];

        foreach ($statuses as $index => $status) {
            $letter = Letter::create([
                'sender_id' => $sender->id,
                'submission_key' => (string) Str::uuid(),
                'subject' => 'Status badge '.$status,
                'body' => 'Body',
                'priority' => 'normal',
                'sent_at' => now()->subSeconds($index + 1),
                'closed_at' => $status === 'closed' ? now() : null,
            ]);

            $letter->recipients()->create(['user_id' => $reader->id, 'kind' => 'to']);
            $letter->mailboxes()->create([
                'user_id' => $reader->id,
                'status' => $status === 'closed' ? 'pending' : $status,
            ]);
        }

        $inboxHtml = $this->actingAs($reader)
            ->get(route('correspondence.index', ['box' => 'inbox']))
            ->assertOk()
            ->getContent();

        foreach ($statuses as $status) {
            $this->assertStringContainsString('co-status-'.$status, $inboxHtml);
        }

        Letter::create([
            'sender_id' => $reader->id,
            'submission_key' => (string) Str::uuid(),
            'subject' => 'Draft status badge',
            'body' => 'Draft body',
            'priority' => 'normal',
        ]);

        $draftHtml = $this->get(route('correspondence.index', ['box' => 'drafts']))
            ->assertOk()
            ->getContent();

        $this->assertStringContainsString('co-status-draft', $draftHtml);
    }

    public function test_filtered_empty_mailbox_explains_no_results_and_offers_to_clear_filters(): void
    {
        $reader = $this->person();

        $html = $this->actingAs($reader)
            ->get(route('correspondence.index', ['box' => 'inbox', 'subject' => 'No matching subject']))
            ->assertOk()
            ->getContent();

        $this->assertStringContainsString('data-co-empty-state', $html);
        $this->assertStringContainsString('نتیجه‌ای پیدا نشد', $html);
        $this->assertStringContainsString('پاک کردن فیلترها', $html);
        $this->assertStringContainsString('ci-empty-action', $html);
    }

    public function test_single_page_inbox_shows_the_end_state_and_uses_mobile_mail_cards(): void
    {
        $sender = $this->person();
        $reader = $this->person();
        $letter = Letter::create([
            'sender_id' => $sender->id,
            'submission_key' => (string) Str::uuid(),
            'subject' => 'Single page end state',
            'body' => 'Body',
            'priority' => 'normal',
            'sent_at' => now(),
        ]);
        $letter->recipients()->create(['user_id' => $reader->id, 'kind' => 'to']);
        $letter->mailboxes()->create(['user_id' => $reader->id, 'status' => 'pending']);

        $html = $this->actingAs($reader)
            ->get(route('correspondence.index', ['box' => 'inbox']))
            ->assertOk()
            ->getContent();

        $this->assertStringContainsString('data-co-infinite-end', $html);
        $this->assertStringNotContainsString('data-co-infinite-end hidden', $html);
        $this->assertStringContainsString('ci-mobile-mail-card', $html);
        $this->assertStringContainsString('.co .ci-mobile-mail-card', $html);
    }


}
