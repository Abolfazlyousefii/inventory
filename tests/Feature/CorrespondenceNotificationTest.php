<?php

namespace Tests\Feature;

use App\Models\Letter;
use App\Models\SystemNotification;
use App\Models\User;
use App\Services\NotificationService;
use App\Support\OtpPasswordSetup;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\TracksBrowserSession;
use Tests\TestCase;

class CorrespondenceNotificationTest extends TestCase
{
    use RefreshDatabase, TracksBrowserSession;

    private function person(string $name): User
    {
        return User::factory()->create([
            'name' => $name, 'is_active' => true, 'can_access_erp' => true,
            'organization_level' => 'staff',
            'department' => 'فروش',
            'show_in_organization_chart' => true,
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
        $this->getJson(route('notifications.unread-count'))->assertJsonPath('count', 0)->assertJsonPath('correspondence_count', 0);
        $this->get(route('notifications.open', $copy))->assertRedirect(route('correspondence.show', $letter));
        $this->getJson(route('notifications.unread-count'))->assertJsonPath('count', 0);
        $this->actingAs($outsider)->postJson(route('notifications.read', $notice))->assertForbidden();
        $this->get(route('notifications.open', $notice))->assertForbidden();
    }

    public function test_dashboard_popup_reminds_daily_and_auto_opens_for_new_events_or_login(): void
    {
        $sender = $this->person('Alice');
        $recipient = $this->person('Bob');
        $outsider = $this->person('Other');
        $role = \Spatie\Permission\Models\Role::findOrCreate('Owner', 'web');
        $recipient->assignRole($role);
        $outsider->assignRole($role);

        $this->actingAs($sender)->post('/correspondence', $this->payload($recipient))->assertRedirect();
        $letter = Letter::sole();
        $notice = $this->notices($recipient)->sole();
        app(NotificationService::class)->notifyUser($recipient, ['title' => 'Unrelated stock alert']);
        $this->actingAs($outsider)->get(route('dashboard'))->assertOk()
            ->assertDontSee('id="dashboardCorrespondencePopup"', false)->assertDontSee('Warehouse report');

        $this->actingAs($recipient)->get(route('dashboard'))->assertOk()
            ->assertSee('data-correspondence-auto-open="1"', false)
            ->assertSee('Warehouse report')->assertSee(route('correspondence.show', $letter, false), false)
            ->assertSee('sidebar-correspondence-badge--parent" data-correspondence-badge data-count="1"', false)
            ->assertSee('sidebar-correspondence-badge--child" data-correspondence-badge data-count="1"', false)
            ->assertDontSee('Unrelated stock alert');
        $this->get(route('dashboard'))->assertOk()->assertSee('data-correspondence-auto-open="0"', false);
        $this->assertSame(1, SystemNotification::query()->forUser($recipient)->unreadFor($recipient)->whereKey($notice->id)->count());
        $this->assertNull($letter->mailboxes()->where('user_id', $recipient->id)->value('read_at'));

        $this->travel(1)->days();
        $this->get(route('dashboard'))->assertOk()->assertSee('data-correspondence-auto-open="1"', false);
        $this->get(route('dashboard'))->assertOk()->assertSee('data-correspondence-auto-open="0"', false);

        // A fresh login rotates the session CSRF token, even if other session data survives.
        $this->withSession(['_token' => Str::random(40)])->get(route('dashboard'))->assertOk()
            ->assertSee('data-correspondence-auto-open="1"', false);
        $this->get(route('notifications.open', $notice))->assertRedirect(route('correspondence.show', $letter));
        $this->get(route('correspondence.show', $letter))->assertOk();
        $this->assertNotNull($letter->mailboxes()->where('user_id', $recipient->id)->value('read_at'));
        $this->get(route('dashboard'))->assertOk()->assertDontSee('id="dashboardCorrespondencePopup"', false);

        $this->actingAs($sender)->post(route('correspondence.reply', $letter), ['body' => 'A new reply'])->assertRedirect();
        $this->actingAs($recipient)->get(route('dashboard'))->assertOk()
            ->assertSee('data-correspondence-auto-open="1"', false)->assertSee('پاسخ جدید از Alice');
    }

    public static function otpPasswordSetupActions(): array
    {
        return [
            'save' => [['password' => 'Synthetic-New-Password-27', 'password_confirmation' => 'Synthetic-New-Password-27']],
            'skip' => [['skip' => '1']],
        ];
    }

    #[DataProvider('otpPasswordSetupActions')]
    public function test_optional_otp_password_setup_takes_priority_without_consuming_correspondence_reminder(array $payload): void
    {
        $sender = $this->person('Alice');
        $recipient = $this->person('Bob');
        $recipient->assignRole(\Spatie\Permission\Models\Role::findOrCreate('Owner', 'web'));
        $this->actingAs($sender)->post('/correspondence', $this->payload($recipient))->assertRedirect();
        $this->post(route('logout'))->assertRedirect();
        $this->trackBrowserSession();
        $fake = new class implements \App\Contracts\OtpSender {
            public ?string $code = null;
            public function send(string $phone, string $code): void { $this->code = $code; }
        };
        $this->app->instance(\App\Contracts\OtpSender::class, $fake);
        $this->post(route('login.otp.request'), ['phone' => $recipient->phone])->assertRedirect();
        $this->post(route('login.otp.verify'), ['challenge' => session('user_otp_challenge.id'), 'code' => $fake->code])
            ->assertRedirect(route('dashboard'))->assertSessionHasNoErrors();
        $this->assertAuthenticatedAs($recipient, 'web');
        $this->assertTrue(OtpPasswordSetup::recent(request(), $recipient), 'OTP proof must exist before the dashboard redirect.');
        $this->reloadPersistedBrowserSession();
        $page = $this->get(route('dashboard'))->assertOk();
        $this->assertAuthenticatedAs($recipient, 'web');
        $this->assertTrue(OtpPasswordSetup::recent(request(), $recipient), 'OTP proof must survive the dashboard redirect.');
        $this->assertTrue(str_contains($page->getContent(), 'otp-password-setup-dialog'),
            'Dashboard must present password setup before correspondence.');
        $this->assertFalse(str_contains($page->getContent(), 'data-erp-auth-required'),
            'Password setup must be optional after OTP login.');
        $this->assertTrue(str_contains($page->getContent(), 'data-erp-auth-dismiss'),
            'The optional password setup dialog must expose a dismiss action.');
        $this->assertTrue(str_contains($page->getContent(), 'data-correspondence-auto-open="0"'),
            'Correspondence must not auto-open over the password setup offer.');
        $this->get(route('dashboard'))->assertOk()->assertSee('otp-password-setup-dialog')
            ->assertSee('data-correspondence-auto-open="0"', false);
        $this->put(route('password.otp-setup'), $payload)->assertRedirect(route('dashboard'))->assertSessionHasNoErrors();
        $this->reloadPersistedBrowserSession();
        $this->get(route('dashboard'))->assertOk()->assertDontSee('otp-password-setup-dialog')
            ->assertSee('data-correspondence-auto-open="1"', false);
        $this->assertNull(Letter::sole()->mailboxes()->where('user_id', $recipient->id)->value('read_at'));
    }

    public function test_dashboard_popup_is_bounded_and_newest_first_without_marking_other_alerts_read(): void
    {
        $sender = $this->person('Alice');
        $recipient = $this->person('Bob');
        $recipient->assignRole(\Spatie\Permission\Models\Role::findOrCreate('Owner', 'web'));
        $this->actingAs($sender);
        for ($i = 1; $i <= 7; $i++) {
            $this->post('/correspondence', $this->payload($recipient, ['subject' => 'Popup subject '.$i]))->assertRedirect();
        }
        $this->actingAs($recipient)->get(route('dashboard'))->assertOk()
            ->assertSeeInOrder(['Popup subject 7', 'Popup subject 6', 'Popup subject 5', 'Popup subject 4', 'Popup subject 3'])
            ->assertDontSee('Popup subject 2')->assertDontSee('Popup subject 1')->assertSee('همه نامه‌های نیازمند مشاهده');
        $this->assertSame(7, SystemNotification::query()->forUser($recipient)->unreadFor($recipient)->where('type', 'correspondence')->count());
    }

    public function test_sidebar_and_popup_count_distinct_letters_even_after_bell_is_cleared(): void
    {
        $sender = $this->person('Alice');
        $recipient = $this->person('Bob');
        $outsider = $this->person('Other');
        $role = \Spatie\Permission\Models\Role::findOrCreate('Owner', 'web');
        $recipient->assignRole($role);
        $outsider->assignRole($role);
        $this->actingAs($sender)->post('/correspondence', $this->payload($recipient, ['subject' => 'First private letter']))->assertRedirect();
        $first = Letter::sole();
        $this->post('/correspondence', $this->payload($recipient, ['subject' => 'Second private letter']))->assertRedirect();
        $second = Letter::where('id', '!=', $first->id)->sole();
        $this->post(route('correspondence.reply', $first), ['body' => 'Follow up'])->assertRedirect();
        $this->post(route('correspondence.reply', $first), ['body' => 'Another follow up'])->assertRedirect();
        $this->actingAs($recipient)->getJson(route('notifications.unread-count'))->assertOk()
            ->assertJsonPath('count', 4)->assertJsonPath('correspondence_count', 2);
        $this->getJson(route('notifications.latest'))->assertOk()->assertJsonPath('correspondence_count', 2);
        $this->postJson(route('notifications.read-all'))->assertOk()->assertJsonPath('count', 0);
        $this->getJson(route('notifications.unread-count'))->assertJsonPath('correspondence_count', 2);
        $this->get(route('dashboard'))->assertOk()->assertSee('data-correspondence-auto-open="1"', false)
            ->assertSee('First private letter')->assertSee('Second private letter');
        $this->get(route('correspondence.index', ['box'=>'search', 'attention'=>1]))->assertOk()
            ->assertSee('First private letter')->assertSee('Second private letter');
        $this->get(route('correspondence.show', $first))->assertOk();
        $this->getJson(route('notifications.unread-count'))->assertJsonPath('correspondence_count', 1);
        $this->get(route('correspondence.index', ['box'=>'search', 'attention'=>1]))->assertOk()
            ->assertDontSee('First private letter')->assertSee('Second private letter');
        $this->get(route('correspondence.show', $second))->assertOk();
        $this->getJson(route('notifications.unread-count'))->assertJsonPath('correspondence_count', 0);
        $this->travel(1)->days();
        $this->get(route('dashboard'))->assertOk()->assertDontSee('id="dashboardCorrespondencePopup"', false);
        $this->actingAs($outsider)->getJson(route('notifications.unread-count'))->assertJsonPath('correspondence_count', 0);
        $this->get(route('correspondence.index', ['box'=>'search', 'attention'=>1]))->assertOk()
            ->assertDontSee('First private letter')->assertDontSee('Second private letter');
    }

    public function test_each_reply_revalidates_participants_and_notifies_others_with_a_short_preview(): void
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
        // A legacy reply is visible to all mailbox participants. Block it atomically
        // if any participant is no longer eligible, even if notifications would be filtered.
        $this->actingAs($recipient)->post($url, ['body' => 'Blocked reply'])->assertSessionHasErrors('body');
        $this->assertSame(0, $letter->events()->where('type', 'reply')->count());
        $this->assertSame(0, $this->notices($sender)->count());
        $this->assertSame(1, $this->notices($cc)->count());
        $this->assertSame(1, $this->notices($revoked)->count());
        $this->assertSame(1, $this->notices($site)->count());
        $revoked->update(['is_active' => true]);
        $site->update(['can_access_erp' => true]);
        $this->post($url, ['body' => 'Reply '.str_repeat('x', 300)])->assertRedirect();
        $notice = $this->notices($sender)->sole();
        $this->assertSame('پاسخ جدید از Bob', $notice->title);
        $this->assertStringContainsString('Reply '.str_repeat('x', 44).'…', $notice->message);
        $this->assertStringNotContainsString(str_repeat('x', 45), $notice->message);
        $this->assertSame(2, $this->notices($cc)->count());
        $this->assertSame(1, $this->notices($recipient)->count());
        $this->assertSame(2, $this->notices($revoked)->count());
        $this->assertSame(2, $this->notices($site)->count());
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
