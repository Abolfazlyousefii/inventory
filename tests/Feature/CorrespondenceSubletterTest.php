<?php

namespace Tests\Feature;

use App\Models\Letter;
use App\Models\User;
use App\Services\Correspondence\UnreadCorrespondence;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class CorrespondenceSubletterTest extends TestCase
{
    use RefreshDatabase;

    private function person(string $name): User
    {
        return User::factory()->create(['name'=>$name,'is_active'=>true,'can_access_erp'=>true,'organization_level'=>'staff','department'=>'فروش','show_in_organization_chart'=>true]);
    }

    private function sendLetter(User $from, User $to, string $subject, array $extra = []): Letter
    {
        $key = (string) Str::uuid();
        $this->actingAs($from)->post(route('correspondence.store'), $extra + [
            'submission_key'=>$key,'intent'=>'send','subject'=>$subject,'body'=>'Body '.$subject,
            'priority'=>'normal','to'=>[$to->id],
        ])->assertRedirect();
        return Letter::where('submission_key',$key)->sole();
    }

    public function test_reply_form_fixes_the_original_author_and_server_rejects_recipient_substitution(): void
    {
        $sender = $this->person('Original author');
        $reader = $this->person('Reader');
        $colleague = $this->person('Optional copy');
        $outsider = $this->person('Other unit');
        $outsider->update(['department'=>'مالی']);
        $parent = $this->sendLetter($sender, $reader, 'Original');

        $this->actingAs($reader)->get(route('correspondence.create',['related'=>$parent->id,'type'=>'reply']))
            ->assertOk()->assertSee('data-co-fixed-recipient', false)
            ->assertSee('type="hidden" name="to[]" value="'.$sender->id.'"', false)
            ->assertDontSee('type="checkbox" name="to[]"', false)
            ->assertDontSee('type="checkbox" name="cc[]" value="'.$sender->id.'"', false)
            ->assertSee('type="checkbox" name="cc[]" value="'.$colleague->id.'"', false)
            ->assertDontSee('type="checkbox" name="cc[]" value="'.$outsider->id.'"', false);

        $payload = [
            'submission_key'=>(string) Str::uuid(), 'intent'=>'send',
            'subject'=>'Reply', 'body'=>'Reply body', 'priority'=>'normal',
            'related_letter_id'=>$parent->id, 'relation_type'=>'reply',
        ];
        foreach ([[$colleague->id], [$sender->id,$colleague->id], []] as $wrong) {
            $this->post(route('correspondence.store'), $payload + ['to'=>$wrong])
                ->assertSessionHasErrors('to');
        }
        $this->post(route('correspondence.store'), $payload + ['cc'=>[$sender->id]])
            ->assertSessionHasErrors('cc');
        $this->post(route('correspondence.store'), $payload + ['cc'=>[$outsider->id]])
            ->assertSessionHasErrors('cc');
        $this->assertSame(1, Letter::count());

        // The server can derive To even when no recipient input is submitted.
        $this->post(route('correspondence.store'), $payload + ['cc'=>[$colleague->id]])
            ->assertRedirect();
        $reply = Letter::where('related_letter_id',$parent->id)->sole();
        $this->assertSame([$sender->id], $reply->recipients()->where('kind','to')->pluck('user_id')->all());
        $this->assertSame([$colleague->id], $reply->recipients()->where('kind','cc')->pluck('user_id')->all());
        $this->assertNotSame($parent->number,$reply->number);

        // A sender must use the existing correction flow instead of replying to themselves.
        $this->actingAs($sender)->get(route('correspondence.show',$parent))->assertOk()
            ->assertDontSee('<a class="co-button co-primary" data-co-reply-action href="', false);
        $this->get(route('correspondence.create',['related'=>$parent->id,'type'=>'reply']))
            ->assertOk()->assertSee('data-co-reply-blocked', false);
        $this->post(route('correspondence.store'), array_replace($payload, ['submission_key'=>(string) Str::uuid()]))
            ->assertSessionHasErrors('to');
        $this->assertSame(2, Letter::count());
        $this->get(route('correspondence.create',['related'=>$parent->id,'type'=>'correction']))
            ->assertOk()->assertSee('type="checkbox" name="to[]"', false);
        $this->get(route('correspondence.create'))->assertOk()
            ->assertSee('type="checkbox" name="to[]"', false);
    }

    public function test_reply_draft_keeps_its_parent_and_revalidates_current_author_eligibility(): void
    {
        $sender = $this->person('Author');
        $reader = $this->person('Reader');
        $colleague = $this->person('Colleague');
        $parent = $this->sendLetter($sender,$reader,'Parent');
        $other = $this->sendLetter($colleague,$reader,'Other parent');

        $this->actingAs($reader)->post(route('correspondence.store'), [
            'submission_key'=>(string) Str::uuid(), 'intent'=>'draft',
            'subject'=>'Draft reply', 'body'=>'Body', 'priority'=>'normal',
            'related_letter_id'=>$parent->id, 'relation_type'=>'reply',
        ])->assertRedirect();
        $draft = Letter::where('related_letter_id',$parent->id)->sole();
        $this->assertNull($draft->sent_at);
        $this->assertSame([$sender->id],$draft->recipients()->where('kind','to')->pluck('user_id')->all());
        $this->get(route('correspondence.edit',$draft))->assertOk()
            ->assertSee('data-co-fixed-recipient',false)
            ->assertDontSee('type="checkbox" name="to[]"',false);

        $send = ['intent'=>'send','subject'=>'Draft reply','body'=>'Body','priority'=>'normal'];
        $this->put(route('correspondence.update',$draft),$send + ['to'=>[$colleague->id]])
            ->assertSessionHasErrors('to');
        $this->put(route('correspondence.update',$draft),$send + [
            'related_letter_id'=>$other->id,'relation_type'=>'reply',
        ])->assertSessionHasErrors('related_letter_id');
        $this->put(route('correspondence.update',$draft),$send + [
            'related_letter_id'=>$parent->id,'relation_type'=>'correction',
        ])->assertSessionHasErrors('relation_type');

        $sender->update(['is_active'=>false]);
        $this->get(route('correspondence.edit',$draft))->assertOk()
            ->assertSee('data-co-reply-blocked',false)->assertDontSee('data-co-fixed-recipient',false);
        $this->put(route('correspondence.update',$draft),$send)->assertSessionHasErrors('to');
        $this->assertNull($draft->fresh()->sent_at);

        $sender->update(['is_active'=>true]);
        $this->put(route('correspondence.update',$draft),$send)->assertRedirect();
        $this->assertNotNull($draft->fresh()->sent_at);
        $this->assertSame($parent->id,$draft->fresh()->related_letter_id);
        $this->assertSame([$sender->id],$draft->recipients()->where('kind','to')->pluck('user_id')->all());
    }

    public function test_new_replies_are_independent_letters_with_owners_counts_popup_and_read_receipts(): void
    {
        $sender = $this->person('Parent author');
        $recipient = $this->person('Reply author');
        $cc = $this->person('Parent copy');
        $outsider = $this->person('Outsider');
        $sender->assignRole(Role::findOrCreate('Owner','web'));
        $parent = $this->sendLetter($sender,$recipient,'Original topic',['cc'=>[$cc->id]]);
        $this->actingAs($recipient)->get(route('correspondence.show',$parent))->assertOk()
            ->assertSee('data-co-reply-action href="',false)
            ->assertSee('action="'.route('correspondence.discussion.store',$parent).'"',false)
            ->assertDontSee('action="'.route('correspondence.reply',$parent).'"',false);
        $this->get(route('correspondence.create',['related'=>$parent->id,'type'=>'reply']))->assertOk()
            ->assertSee('name="related_letter_id" value="'.$parent->id.'"',false)
            ->assertSee('name="relation_type" value="reply"',false)
            ->assertSee('پاسخ: Original topic');

        $first = $this->sendLetter($recipient,$sender,'First private subletter',['related_letter_id'=>$parent->id,'relation_type'=>'reply']);
        $second = $this->sendLetter($recipient,$sender,'Second private subletter',['related_letter_id'=>$parent->id,'relation_type'=>'reply']);
        $this->assertNotSame($first->number,$second->number);
        $this->assertSame([$sender->id],$first->recipients()->pluck('user_id')->all());
        $this->assertNull($first->mailboxes()->where('user_id',$sender->id)->value('read_at'));
        $this->actingAs($sender)->getJson(route('notifications.unread-count'))->assertJsonPath('correspondence_count',2);
        $this->get(route('correspondence.index',['box'=>'inbox']))->assertOk()
            ->assertSee('data-co-unread-count="2"',false)->assertSee('data-co-reply-id="'.$first->id.'"',false)
            ->assertSee('First private subletter')->assertSee('Second private subletter');
        $this->get(route('dashboard'))->assertOk()->assertSee('data-correspondence-auto-open="1"',false)
            ->assertSee('First private subletter')->assertSee('Second private subletter')
            ->assertSee('sidebar-correspondence-badge--child" data-correspondence-badge data-count="2"',false);
        $this->get(route('correspondence.show',$parent))->assertOk()->assertSee('data-co-linked-reply="'.$first->id.'"',false)
            ->assertSee('First private subletter')->assertSee('Second private subletter');
        $this->getJson(route('notifications.unread-count'))->assertJsonPath('correspondence_count',2);
        $this->postJson(route('notifications.read-all'))->assertOk();
        $this->getJson(route('notifications.unread-count'))->assertJsonPath('correspondence_count',2);
        $this->travel(1)->days();
        $this->get(route('dashboard'))->assertOk()->assertSee('data-correspondence-auto-open="1"',false)->assertSee('پاسخ خوانده‌نشده')->assertSee('مشاهده پاسخ');
        $this->get(route('correspondence.show',$first))->assertOk()->assertSee('نامه مبنا')->assertSee('Original topic');
        $this->getJson(route('notifications.unread-count'))->assertJsonPath('correspondence_count',1);
        $this->assertNotNull($first->mailboxes()->where('user_id',$sender->id)->value('read_at'));
        $this->assertNull($second->mailboxes()->where('user_id',$sender->id)->value('read_at'));
        $this->actingAs($recipient)->get(route('correspondence.show',$first))->assertOk();
        $this->assertNotNull($first->readReceipts()->firstOrFail()->opened_at);
        $this->actingAs($cc)->get(route('correspondence.show',$parent))->assertOk()
            ->assertDontSee('First private subletter')->assertDontSee('Second private subletter');
        $this->get(route('correspondence.show',$first))->assertForbidden();
        $this->actingAs($outsider)->get(route('correspondence.show',$first))->assertForbidden();
        $this->actingAs($sender)->get(route('correspondence.show',$second))->assertOk();
        $this->getJson(route('notifications.unread-count'))->assertJsonPath('correspondence_count',0);
        $this->get(route('dashboard'))->assertOk()->assertDontSee('id="dashboardCorrespondencePopup"',false);
    }

    public function test_legacy_text_reply_remains_visible_and_attention_matches_shared_count(): void
    {
        $sender = $this->person('Legacy author');
        $recipient = $this->person('Legacy recipient');
        $parent = $this->sendLetter($sender,$recipient,'Legacy topic');
        $this->actingAs($recipient)->get(route('correspondence.show',$parent))->assertOk();
        $this->actingAs($sender)->post(route('correspondence.reply',$parent),['body'=>'Old text reply history'])->assertRedirect();
        $this->assertSame(1,app(UnreadCorrespondence::class)->count($recipient));
        $this->actingAs($recipient)->get(route('correspondence.index',['box'=>'search','attention'=>1]))->assertOk()
            ->assertSee('data-co-unread-count="1"',false)->assertSee('data-co-attention="1"',false);
        $this->get(route('correspondence.show',$parent))->assertOk()->assertSee('Old text reply history');
        $this->getJson(route('notifications.unread-count'))->assertJsonPath('correspondence_count',0);
    }
}
