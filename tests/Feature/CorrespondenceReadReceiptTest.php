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

    public function test_sender_receipts_count_original_recipients_and_preserve_first_opening(): void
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
        $this->actingAs($referralOnly)->get($url)->assertOk()->assertDontSee('data-read-receipts', false);
        $this->actingAs($sender)->get($sent)->assertOk()->assertSee('data-opened="2" data-total="3"', false);
        $this->get($url)->assertOk()->assertSee('data-opened="2" data-total="3"', false)
            ->assertDontSee('data-recipient="'.$referralOnly->id.'"', false)
            ->assertViewHas('letter', fn ($letter) => $letter->readReceipts->firstWhere('user_id', $first->id)->opened_at->equalTo($firstOpened));

        $this->travel(2)->minutes();
        $this->actingAs($first)->get($url)->assertOk();
        $this->actingAs($cc)->get($url)->assertOk();
        $this->actingAs($sender)->get($sent)->assertOk()->assertSee('data-opened="3" data-total="3"', false);
        $this->get($url)->assertOk()->assertSee('data-opened="3" data-total="3"', false)
            ->assertViewHas('letter', fn ($letter) => $letter->readReceipts->firstWhere('user_id', $first->id)->opened_at->equalTo($firstOpened));
    }

    public function test_legacy_mailbox_timestamp_is_used_without_a_read_event(): void
    {
        $sender = $this->person(); $recipient = $this->person();
        $this->actingAs($sender)->post('/correspondence', [
            'submission_key' => (string) Str::uuid(), 'intent' => 'send',
            'subject' => 'Legacy receipt', 'body' => 'Official text',
            'priority' => 'normal', 'to' => [$recipient->id],
        ])->assertRedirect();
        $letter = Letter::where('subject', 'Legacy receipt')->firstOrFail();
        $letter->mailboxes()->where('user_id', $recipient->id)->update(['read_at' => now()]);
        $this->assertFalse($letter->events()->where('type', 'read')->exists());
        $this->get('/correspondence?box=sent')->assertOk()->assertSee('data-opened="1" data-total="1"', false);
        $this->get('/correspondence/'.$letter->id)->assertOk()->assertSee('data-opened="1" data-total="1"', false);
    }
}
