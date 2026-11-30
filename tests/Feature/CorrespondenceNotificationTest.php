<?php

namespace Tests\Feature;

use App\Models\Letter;
use App\Models\SystemNotification;
use App\Models\User;
use App\Services\NotificationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class CorrespondenceNotificationTest extends TestCase
{
    use RefreshDatabase;

    private function person(string $name): User
    {
        return User::factory()->create([
            'name' => $name, 'is_active' => true, 'can_access_erp' => true,
            'organization_level' => 'staff',
        ]);
    }

    private function payload(User $recipient, array $extra = []): array
    {
        return $extra + [
            'submission_key' => (string) Str::uuid(), 'intent' => 'send',
            'subject' => 'Warehouse report', 'body' => 'Check inventory today',
            'priority' => 'normal', 'to' => [$recipient->id],
        ];
    }

    private function notices(User $user)
    {
        return SystemNotification::query()->where('type', 'correspondence')->where('user_id', $user->id);
    }

    public function test_sent_letters_use_the_native_bell_and_read_state_for_all_active_recipients(): void
    {
        $sender = $this->person('Alice');
        $recipient = $this->person('Bob');
        $cc = $this->person('Carol');
        $outsider = $this->person('Other');
        $this->assertFalse($recipient->hasPermission('page.dashboard'));
        $ordinary = app(NotificationService::class)->notifyUser($recipient, ['title' => 'Existing ERP alert']);
        $this->travel(1)->seconds();

        $this->actingAs($sender)->post('/correspondence', $this->payload($recipient, ['intent' => 'draft']))->assertRedirect();
        $this->assertSame(0, $this->notices($recipient)->count());
        $payload = $this->payload($recipient, ['cc' => [$cc->id]]);
        $this->post('/correspondence', $payload)->assertRedirect();
        $this->post('/correspondence', $payload)->assertRedirect();
        $letter = Letter::whereNotNull('sent_at')->sole();
        $notice = $this->notices($recipient)->sole();
        $copy = $this->notices($cc)->sole();
        $this->assertSame(0, $this->notices($sender)->count());
        $this->assertSame(0, $this->notices($outsider)->count());
        $this->assertSame('نامه جدید از Alice', $notice->title);
        $this->assertStringContainsString('Warehouse report', $notice->message);
        $this->assertStringContainsString('Check inventory today', $notice->message);
        $this->assertSame(route('correspondence.show', $letter, false), $notice->link);

        $this->actingAs($recipient)->getJson(route('notifications.unread-count'))->assertOk()->assertJsonPath('count', 2);
        $this->getJson(route('notifications.latest'))->assertOk()->assertJsonPath('items.0.id', $notice->id)
            ->assertJsonPath('items.0.category', 'مکاتبات')->assertJsonPath('items.1.id', $ordinary->id);
        $this->postJson(route('notifications.read', $notice))->assertOk()->assertJsonPath('count', 1)
            ->assertJsonPath('url', route('correspondence.show', $letter, false));
        $this->assertNull($letter->mailboxes()->where('user_id', $recipient->id)->value('read_at'));
        $this->actingAs($cc)->get(route('correspondence.show', $letter))->assertOk();
        $this->getJson(route('notifications.unread-count'))->assertJsonPath('count', 1);
        $this->get(route('notifications.open', $copy))->assertRedirect(route('correspondence.show', $letter));
        $this->getJson(route('notifications.unread-count'))->assertJsonPath('count', 0);
        $this->actingAs($outsider)->postJson(route('notifications.read', $notice))->assertForbidden();
        $this->get(route('notifications.open', $notice))->assertForbidden();
    }

    public function test_each_reply_notifies_only_other_active_participants_with_a_short_preview(): void
    {
        $sender = $this->person('Alice');
        $recipient = $this->person('Bob');
        $cc = $this->person('Carol');
        $revoked = $this->person('Inactive');
        $site = $this->person('Site only');
        $outsider = $this->person('Other');
        $this->actingAs($sender)->post('/correspondence', $this->payload($recipient, ['cc' => [$cc->id, $revoked->id, $site->id]]))->assertRedirect();
        $letter = Letter::sole();
        $revoked->update(['is_active' => false]);
        $site->update(['can_access_erp' => false]);
        $url = route('correspondence.reply', $letter);
        $this->actingAs($recipient)->post($url, ['body' => 'Reply '.str_repeat('x', 300)])->assertRedirect();
        $notice = $this->notices($sender)->sole();
        $this->assertSame('پاسخ جدید از Bob', $notice->title);
        $this->assertStringContainsString('Reply '.str_repeat('x', 44).'…', $notice->message);
        $this->assertStringNotContainsString(str_repeat('x', 45), $notice->message);
        $this->assertSame(2, $this->notices($cc)->count());
        $this->assertSame(1, $this->notices($recipient)->count());
        $this->assertSame(1, $this->notices($revoked)->count());
        $this->assertSame(1, $this->notices($site)->count());
        $this->assertSame(0, $this->notices($outsider)->count());
        $this->post($url, ['body' => 'Second reply'])->assertRedirect();
        $this->assertSame(2, $this->notices($sender)->count());
        $this->assertSame(3, $this->notices($cc)->count());
        $this->actingAs($outsider)->post($url, ['body' => 'Forbidden'])->assertForbidden();
        $this->assertSame(2, $this->notices($sender)->count());
        $this->actingAs($sender)->postJson(route('notifications.read-all'))->assertOk()->assertJsonPath('count', 0);
    }

    public function test_related_reply_letter_does_not_notify_a_recipient_twice_or_leak_its_content(): void
    {
        $sender = $this->person('Alice');
        $recipient = $this->person('Bob');
        $cc = $this->person('Carol');
        $this->actingAs($sender)->post('/correspondence', $this->payload($recipient, ['cc' => [$cc->id]]))->assertRedirect();
        $original = Letter::sole();
        $payload = $this->payload($sender, [
            'related_letter_id' => $original->id, 'relation_type' => 'reply',
            'subject' => 'Private new subject', 'body' => 'Private new content',
        ]);
        $this->actingAs($recipient)->post('/correspondence', $payload)->assertRedirect();
        $this->post('/correspondence', $payload)->assertRedirect();
        $new = Letter::where('related_letter_id', $original->id)->sole();
        $notice = $this->notices($sender)->sole();
        $this->assertSame((int) $new->id, (int) $notice->notifiable_id);
        $this->assertSame('نامه پاسخ جدید از Bob', $notice->title);
        $related = $this->notices($cc)->orderByDesc('id')->firstOrFail();
        $this->assertSame(2, $this->notices($cc)->count());
        $this->assertSame((int) $original->id, (int) $related->notifiable_id);
        $this->assertStringNotContainsString('Private new', $related->message);
        $this->assertSame(1, $this->notices($recipient)->count());
        $this->actingAs($cc)->get(route('correspondence.show', $new))->assertForbidden();
    }
}
