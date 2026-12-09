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

    public function test_new_replies_are_independent_letters_with_owners_counts_popup_and_read_receipts(): void
    {
        $sender = $this->person('Parent author');
        $recipient = $this->person('Reply author');
        $cc = $this->person('Parent copy');
        $outsider = $this->person('Outsider');
        $sender->assignRole(Role::findOrCreate('Owner','web'));
        $parent = $this->sendLetter($sender,$recipient,'Original topic',['cc'=>[$cc->id]]);
        $this->actingAs($recipient)->get(route('correspondence.show',$parent))->assertOk()
            ->assertSee('data-co-reply-action',false)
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
