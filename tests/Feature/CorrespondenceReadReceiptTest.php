<?php

namespace Tests\Feature;

use App\Models\Letter;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class CorrespondenceReadReceiptTest extends TestCase
{
    use RefreshDatabase;

    private function person(): User
    {
        return User::factory()->create([
            'organization_level' => 'department_manager',
            'is_active' => true,
            'can_access_erp' => true,
        ]);
    }

    public function test_sender_receipts_include_referred_people_and_preserve_first_opening(): void
    {
        $sender = $this->person();
        $first = $this->person();
        $second = $this->person();
        $cc = $this->person();
        $referralOnly = $this->person();
        $outsider = $this->person();

        $this->actingAs($sender)->post('/correspondence', [
            'submission_key' => (string) Str::uuid(),
            'intent' => 'send', 'subject' => 'Receipt regression',
            'body' => 'Official text', 'priority' => 'normal',
            'to' => [$first->id, $second->id], 'cc' => [$cc->id],
        ])->assertRedirect();
        $letter = Letter::where('subject', 'Receipt regression')->firstOrFail();
        $url = '/correspondence/'.$letter->id;
        $sent = '/correspondence?box=sent';

        // The sender's mailbox starts read, but must not count as a receipt.
        $this->get($sent)->assertOk()
            ->assertSee('data-opened="0" data-total="3"', false)
            ->assertViewHas('letters', fn ($letters) => $letters->first()->relationLoaded('readReceipts')
                && $letters->first()->mailboxes->count() === 1);
        $this->get($url)->assertOk()->assertSee('data-opened="0" data-total="3"', false);
        $this->actingAs($outsider)->get($url)->assertForbidden();

        $this->actingAs($first)->get('/correspondence?box=inbox')->assertOk()
            ->assertDontSee('data-read-receipts', false)
            ->assertViewHas('letters', fn ($letters) => !$letters->first()->relationLoaded('readReceipts'));
        $this->get($url)->assertOk()->assertDontSee('data-read-receipts', false);
        $firstOpened = $letter->events()->where('user_id', $first->id)->where('type', 'read')->firstOrFail()->created_at;
        $this->get($url)->assertOk();
        $this->assertSame(1, $letter->events()->where('user_id', $first->id)->where('type', 'read')->count());
        $this->actingAs($sender)->get($sent)->assertOk()->assertSee('data-opened="1" data-total="3"', false);
        $this->get($url)->assertOk()->assertSee('data-opened="1" data-total="3"', false)
            ->assertSee('data-recipient="'.$first->id.'"', false)
            ->assertSee('data-recipient="'.$cc->id.'"', false)
            ->assertDontSee('data-recipient="'.$sender->id.'"', false);

        $this->actingAs($second)->get($url)->assertOk();
        $this->post($url.'/refer', ['targets'=>[$first->id, $referralOnly->id], 'note'=>'Review again'])->assertRedirect();
        $this->assertNull($letter->mailboxes()->where('user_id', $first->id)->value('read_at'));
        // A new referral adds one distinct person immediately, without marking them read.
        $this->actingAs($sender)->get($sent)->assertOk()->assertSee('data-opened="2" data-total="4"', false);
        $this->get($url)->assertOk()->assertSee('data-opened="2" data-total="4"', false)
            ->assertSee('data-recipient="'.$referralOnly->id.'" data-recipient-kind="referral"', false)
            ->assertSee('data-recipient="'.$first->id.'" data-recipient-kind="to"', false)
            ->assertSee('data-recipient="'.$cc->id.'" data-recipient-kind="cc"', false)
            ->assertViewHas('letter', fn ($letter) => $letter->readReceipts->firstWhere('user_id', $first->id)->opened_at->equalTo($firstOpened)
                && $letter->readReceipts->firstWhere('user_id', $referralOnly->id)->opened_at === null);

        $this->actingAs($referralOnly)->get($url)->assertOk()->assertDontSee('data-read-receipts', false);
        $this->actingAs($sender)->get($sent)->assertOk()->assertSee('data-opened="3" data-total="4"', false);
        $this->get($url)->assertOk()->assertSee('data-opened="3" data-total="4"', false);

        $this->travel(2)->minutes();
        $this->actingAs($first)->get($url)->assertOk();
        $this->actingAs($cc)->get($url)->assertOk();
        $this->actingAs($sender)->get($sent)->assertOk()->assertSee('data-opened="4" data-total="4"', false);
        $this->get($url)->assertOk()->assertSee('data-opened="4" data-total="4"', false)
            ->assertViewHas('letter', fn ($letter) => $letter->readReceipts->firstWhere('user_id', $first->id)->opened_at->equalTo($firstOpened));
    }

    public function test_receipts_count_unique_people_across_referral_chains_without_counting_sender(): void
    {
        $sender = $this->person();
        $first = $this->person();
        $second = $this->person();
        $third = $this->person();
        $fourth = $this->person();

        $this->actingAs($sender)->post('/correspondence', [
            'submission_key'=>(string) Str::uuid(), 'intent'=>'send',
            'subject'=>'Referral chain receipts', 'body'=>'Official text', 'priority'=>'normal',
            'to'=>[$first->id],
        ])->assertRedirect();
        $letter = Letter::sole();
        $url = '/correspondence/'.$letter->id;
        $sent = '/correspondence?box=sent';

        $this->actingAs($first)->get($url)->assertOk();
        $this->post($url.'/refer', ['targets'=>[$second->id,$third->id],'note'=>'Two new readers'])->assertRedirect();
        $this->actingAs($sender)->get($sent)->assertOk()->assertSee('data-opened="1" data-total="3"',false);

        $this->actingAs($second)->get($url)->assertOk();
        $secondOpened = $letter->events()->where('type','read')->where('user_id',$second->id)->firstOrFail()->created_at;
        $parent = $letter->referrals()->where('to_user_id',$second->id)->firstOrFail();
        $this->post($url.'/refer', [
            'targets'=>[$third->id,$fourth->id,$sender->id], 'note'=>'Chain with existing reader and sender',
            'parent_referral_id'=>$parent->id,
        ])->assertRedirect();
        $this->actingAs($sender)->get($sent)->assertOk()->assertSee('data-opened="2" data-total="4"',false);
        $this->get($url)->assertOk()->assertSee('data-opened="2" data-total="4"',false)
            ->assertDontSee('data-recipient="'.$sender->id.'"',false)
            ->assertViewHas('letter', fn ($letter) =>
                $letter->readReceipts->pluck('user_id')->sort()->values()->all() === collect([$first->id,$second->id,$third->id,$fourth->id])->sort()->values()->all());

        $this->travel(2)->minutes();
        $this->actingAs($third)->get($url)->assertOk();
        $this->post($url.'/refer', ['targets'=>[$second->id],'note'=>'Repeat already opened reader'])->assertRedirect();
        $this->assertNull($letter->mailboxes()->where('user_id',$second->id)->value('read_at'));
        $this->actingAs($sender)->get($sent)->assertOk()->assertSee('data-opened="3" data-total="4"',false);

        $this->actingAs($fourth)->get($url)->assertOk();
        $assignment = $letter->referrals()->where('to_user_id',$fourth->id)->firstOrFail();
        $this->post($url.'/referrals/'.$assignment->id, ['status'=>'answered','result'=>'Reviewed'])->assertRedirect();
        $this->post($url.'/archive')->assertRedirect();
        $this->actingAs($second)->post($url.'/referrals/'.$assignment->id, ['status'=>'completed'])->assertRedirect();

        $this->actingAs($sender)->get($sent)->assertOk()->assertSee('data-opened="4" data-total="4"',false);
        $this->get($url)->assertOk()->assertSee('data-opened="4" data-total="4"',false)
            ->assertViewHas('letter', fn ($letter) => $letter->readReceipts->firstWhere('user_id',$second->id)->opened_at->equalTo($secondOpened)
                && $letter->readReceipts->firstWhere('user_id',$fourth->id)->kind === 'referral');
    }

    public function test_legacy_mailbox_timestamp_is_used_without_a_read_event(): void
    {
        $sender = $this->person(); $recipient = $this->person(); $other = $this->person();
        $this->actingAs($sender)->post('/correspondence', [
            'submission_key' => (string) Str::uuid(), 'intent' => 'send',
            'subject' => 'Legacy receipt', 'body' => 'Official text',
            'priority' => 'normal', 'to' => [$recipient->id, $other->id],
        ])->assertRedirect();
        $letter = Letter::where('subject', 'Legacy receipt')->firstOrFail();
        $legacyOpened = now()->subMinute()->startOfSecond();
        $letter->mailboxes()->where('user_id', $recipient->id)->update(['read_at' => $legacyOpened]);
        $this->assertFalse($letter->events()->where('type', 'read')->exists());
        $this->get('/correspondence?box=sent')->assertOk()->assertSee('data-opened="1" data-total="2"', false);
        $this->get('/correspondence/'.$letter->id)->assertOk()->assertSee('data-opened="1" data-total="2"', false);

        // A referral resets the action unread flag, but must preserve a legacy first opening.
        $this->actingAs($other)->post('/correspondence/'.$letter->id.'/refer', ['targets'=>[$recipient->id],'note'=>'Legacy review'])->assertRedirect();
        $this->assertNull($letter->mailboxes()->where('user_id',$recipient->id)->value('read_at'));
        $this->actingAs($sender)->get('/correspondence?box=sent')->assertOk()->assertSee('data-opened="1" data-total="2"',false);
        $this->get('/correspondence/'.$letter->id)->assertOk()
            ->assertViewHas('letter', fn ($letter) => $letter->readReceipts->firstWhere('user_id',$recipient->id)->opened_at->equalTo($legacyOpened));
    }
}
