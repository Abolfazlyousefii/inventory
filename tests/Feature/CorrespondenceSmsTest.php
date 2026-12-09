<?php

namespace Tests\Feature;

use App\Models\Letter;
use App\Models\SystemNotification;
use App\Models\User;
use App\Services\Correspondence\LetterService;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\TestCase;

class CorrespondenceSmsTest extends TestCase
{
    private const ENDPOINT = 'https://console.melipayamak.com/api/send/shared/test-token';
    private const REST_ENDPOINT = 'https://rest.payamak-panel.com/api/SendSMS/BaseServiceNumber';
    private ?string $rejectedPhone = null;

    protected function setUp(): void
    {
        parent::setUp();

        // The base TestCase enforces SQLite :memory:. Real commits are necessary
        // to prove SMS is not sent from an uncommitted or rolled-back transaction.
        $this->artisan('migrate:fresh', ['--force' => true])->assertExitCode(0);
        config([
            'sms.default' => 'melipayamak',
            'services.melipayamak.token' => 'test-token',
            'services.melipayamak.correspondence_body_id' => '48222',
        ]);
        Http::fake([
            self::ENDPOINT => fn (Request $request) => $request['to'] === $this->rejectedPhone
                ? Http::response(['recId' => 0], 200)
                : Http::response(['recId' => 123456789], 200),
            self::REST_ENDPOINT => Http::response(['RetStatus' => 1, 'Value' => '123456789'], 200),
        ]);
    }

    private function person(string $name, ?string $phone): User
    {
        return User::factory()->create([
            'name' => $name, 'phone' => $phone, 'is_active' => true,
            'can_access_erp' => true, 'organization_level' => 'staff',
            'department' => 'فروش', 'show_in_organization_chart' => true,
        ]);
    }

    private function payload(User $recipient, array $extra = []): array
    {
        return $extra + [
            'submission_key' => (string) Str::uuid(), 'intent' => 'send',
            'subject' => 'Private subject', 'body' => 'Private body',
            'priority' => 'normal', 'to' => [$recipient->id],
        ];
    }

    private function send(User $actor, array $payload): Letter
    {
        $this->actingAs($actor)->post(route('correspondence.store'), $payload)->assertRedirect();
        return Letter::where('submission_key', $payload['submission_key'])->sole();
    }

    private function assertSms(string $phone, string $kind, string $sender): void
    {
        Http::assertSent(fn (Request $request) => $request->url() === self::ENDPOINT
            && $request->data() === ['bodyId' => 48222, 'to' => $phone, 'args' => [$kind, $sender]]);
    }

    public function test_directive_uses_existing_sms_pattern_and_notifies_only_authorized_recipients(): void
    {
        $manager = $this->person('Manager', '09120000001');
        $manager->update(['organization_level' => 'department_manager']);
        $recipient = $this->person('Recipient', '09120000002');
        $recipient->update(['manager_id' => $manager->id]);

        $letter = $this->send($manager, $this->payload($recipient, ['priority' => 'directive']));
        $this->assertSame('directive', $letter->priority);
        Http::assertSentCount(1);
        $this->assertSms('09120000002', 'نامه جدید', 'Manager');

        $this->actingAs($recipient)->post(route('correspondence.store'), $this->payload($manager, [
            'priority' => 'directive',
        ]))->assertSessionHasErrors('priority');
        Http::assertSentCount(1);
        $this->assertSame(1, Letter::count());
    }

    public function test_new_letter_draft_and_duplicate_submission_use_one_sms_per_recipient(): void
    {
        $sender = $this->person('Alice', '09120000001');
        $recipient = $this->person('Bob', '+989120000002');
        $cc = $this->person('Carol', '09120000003');
        $missing = $this->person('Missing', null);
        $this->person('Outsider', '09120000004');

        $draft = $this->send($sender, $this->payload($recipient, ['intent' => 'draft']));
        Http::assertNothingSent();
        $payload = $this->payload($recipient, ['cc' => [$cc->id, $missing->id]]);
        $this->send($sender, $payload);
        $this->send($sender, $payload);
        Http::assertSentCount(2);
        $this->assertSms('09120000002', 'نامه جدید', 'Alice');
        $this->assertSms('09120000003', 'نامه جدید', 'Alice');
        $this->assertSame(3, SystemNotification::where('type', 'correspondence')->count());

        // Edits to an existing sent letter and viewing it do not send a new SMS.
        $letter = Letter::where('submission_key', $payload['submission_key'])->sole();
        $this->actingAs($sender)->put(route('correspondence.update', $letter), [
            'intent' => 'update', 'subject' => 'Edited', 'body' => 'Edited body', 'priority' => 'normal',
        ])->assertRedirect();
        $this->actingAs($recipient)->get(route('correspondence.show', $letter))->assertOk();
        Http::assertSentCount(2);

        // Sending the saved draft is a real first send.
        $this->actingAs($sender)->put(route('correspondence.update', $draft), [
            'intent' => 'send', 'subject' => 'Draft subject', 'body' => 'Draft body',
            'priority' => 'normal', 'to' => [$recipient->id],
        ])->assertRedirect();
        Http::assertSentCount(3);
    }

    public function test_linked_reply_notifies_direct_recipients_but_not_parent_only_participants(): void
    {
        $sender = $this->person('Alice', '09120000001');
        $recipient = $this->person('Bob', '09120000002');
        $cc = $this->person('Carol', '09120000003');
        $parent = $this->send($sender, $this->payload($recipient, ['cc' => [$cc->id]]));
        Http::assertSentCount(2);
        $payload = $this->payload($sender, ['related_letter_id' => $parent->id, 'relation_type' => 'reply']);
        $reply = $this->send($recipient, $payload);
        $this->send($recipient, $payload);
        Http::assertSentCount(3);
        $this->assertSms('09120000001', 'پاسخ به نامه', 'Bob');
        $this->assertSame(1, SystemNotification::where('type', 'correspondence')
            ->where('user_id', $sender->id)->where('notifiable_id', $reply->id)->count());
        $this->assertSame(2, SystemNotification::where('type', 'correspondence')->where('user_id', $cc->id)->count());
    }

    public function test_legacy_reply_reuses_the_same_listener_and_respects_current_eligibility(): void
    {
        $sender = $this->person('Alice', '09120000001');
        $recipient = $this->person('Bob', '09120000002');
        $cc = $this->person('Carol', '09120000003');
        $inactive = $this->person('Inactive', '09120000004');
        $revoked = $this->person('Revoked', '09120000005');
        $parent = $this->send($sender, $this->payload($recipient, ['cc' => [$cc->id, $inactive->id, $revoked->id]]));
        Http::assertSentCount(4);
        $inactive->update(['is_active' => false]);
        $revoked->update(['can_access_erp' => false]);
        $this->actingAs($recipient)->post(route('correspondence.reply', $parent), ['body' => 'Blocked reply'])->assertSessionHasErrors('body');
        Http::assertSentCount(4);
        $this->assertSame(0, $parent->events()->where('type', 'reply')->count());
        $inactive->update(['is_active' => true]);
        $revoked->update(['can_access_erp' => true]);
        $this->post(route('correspondence.reply', $parent), ['body' => 'Private reply'])->assertRedirect();
        Http::assertSentCount(8);
        $this->assertSms('09120000001', 'پاسخ به نامه', 'Bob');
        $this->assertSms('09120000003', 'پاسخ به نامه', 'Bob');
        $this->assertSms('09120000004', 'پاسخ به نامه', 'Bob');
        $this->assertSms('09120000005', 'پاسخ به نامه', 'Bob');
    }

    public function test_rollback_discards_event_and_commit_dispatches_it_once(): void
    {
        $sender = $this->person('Alice', '09120000001');
        $recipient = $this->person('Bob', '09120000002');
        $service = app(LetterService::class);

        try {
            DB::transaction(function () use ($service, $sender, $recipient): void {
                $service->save($sender, $this->payload($recipient));
                Http::assertNothingSent();
                throw new RuntimeException('Intentional rollback');
            });
            $this->fail('Expected rollback exception.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Intentional rollback', $exception->getMessage());
        }
        Http::assertNothingSent();
        $this->assertSame(0, Letter::count());
        $this->assertSame(0, SystemNotification::where('type', 'correspondence')->count());

        DB::transaction(function () use ($service, $sender, $recipient): void {
            $service->save($sender, $this->payload($recipient));
            Http::assertNothingSent();
        });
        Http::assertSentCount(1);
    }

    public function test_gateway_failure_does_not_rollback_the_letter_or_stop_other_recipients(): void
    {
        $sender = $this->person('Alice', '09120000001');
        $recipient = $this->person('Bob', '09120000002');
        $cc = $this->person('Carol', '09120000003');
        $this->rejectedPhone = '09120000002';
        $letter = $this->send($sender, $this->payload($recipient, ['cc' => [$cc->id]]));
        Http::assertSentCount(2);
        $this->assertNotNull($letter->fresh()->sent_at);
        $this->assertSame(2, SystemNotification::where('type', 'correspondence')->count());
        $this->assertSms('09120000003', 'نامه جدید', 'Alice');
    }

    public function test_existing_username_password_driver_uses_the_same_ordered_pattern_parameters(): void
    {
        config([
            'services.melipayamak.token' => null,
            'services.melipayamak.username' => 'test-user',
            'services.melipayamak.password' => 'test-password',
        ]);
        $sender = $this->person('Ali; Reza', '09120000001');
        $recipient = $this->person('Bob', '09120000002');
        $this->send($sender, $this->payload($recipient));
        Http::assertSentCount(1);
        Http::assertSent(fn (Request $request) => $request->url() === self::REST_ENDPOINT
            && $request['username'] === 'test-user'
            && $request['password'] === 'test-password'
            && $request['to'] === '09120000002'
            && (string) $request['bodyId'] === '48222'
            && $request['text'] === 'نامه جدید;Ali Reza');
    }

    public function test_missing_pattern_disables_only_sms_and_preserves_internal_notifications(): void
    {
        config(['services.melipayamak.correspondence_body_id' => null]);
        $sender = $this->person('Alice', '09120000001');
        $recipient = $this->person('Bob', '09120000002');
        $this->send($sender, $this->payload($recipient));
        Http::assertNothingSent();
        $this->assertSame(1, SystemNotification::where('type', 'correspondence')->count());
    }
}
