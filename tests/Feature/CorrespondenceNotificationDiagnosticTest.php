<?php

namespace Tests\Feature;

use App\Models\Letter;
use App\Models\SystemNotification;
use App\Models\User;
use App\Services\NotificationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\DB;
use App\Services\Correspondence\UnreadCorrespondence;
use App\Services\Correspondence\LetterService;
use App\Http\Controllers\CorrespondenceController;
use App\Http\Controllers\NotificationController;
use Tests\TestCase;

class CorrespondenceNotificationDiagnosticTest extends TestCase
{
    use RefreshDatabase;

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

    public function test_diagnose_cc_letter_open_notification_read(): void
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
        $this->actingAs($cc);
        $snapshot = function () use ($cc, $recipient, $letter) {
            return [
                'authenticated_user_id' => auth()->id(),
                'expected_cc_id' => $cc->id,
                'mailboxes' => $letter->mailboxes()->whereIn('user_id', [$cc->id, $recipient->id])
                    ->orderBy('user_id')->get(['user_id', 'read_at'])->toArray(),
                'cc_visible_unread' => SystemNotification::query()->forUser($cc)->unreadFor($cc)
                    ->get(['id', 'user_id', 'type', 'notifiable_type', 'notifiable_id'])->toArray(),
                'cc_correspondence_count' => app(UnreadCorrespondence::class)->count($cc),
                'notification_reads' => DB::table('notification_reads')->whereIn('user_id', [$cc->id, $recipient->id])
                    ->orderBy('user_id')->orderBy('notification_id')->get()->toArray(),
            ];
        };
        $before = $snapshot();
        DB::flushQueryLog();
        DB::enableQueryLog();
        try {
            $this->get(route('correspondence.show', $letter))->assertOk();
            $queries = DB::getQueryLog();
        } finally {
            DB::disableQueryLog();
            DB::flushQueryLog();
        }
        $after = $snapshot();
        $response = $this->getJson(route('notifications.unread-count'))->assertOk();
        $files = [];
        foreach ([LetterService::class, SystemNotification::class, CorrespondenceController::class, NotificationController::class, UnreadCorrespondence::class] as $class) {
            $path = (new \ReflectionClass($class))->getFileName();
            $files[$class] = ['path' => $path, 'sha256' => hash_file('sha256', $path)];
        }
        $relevantQueries = array_values(array_filter($queries, function ($query) {
            $sql = strtolower($query['query']);
            return (str_contains($sql, 'notification_reads') && str_starts_with(ltrim($sql), 'insert'))
                || (str_contains($sql, 'letter_mailboxes') && str_starts_with(ltrim($sql), 'update'))
                || (str_contains($sql, 'notifications') && str_contains($sql, 'max('))
                || (str_contains($sql, 'notifications') && str_contains($sql, 'notifiable_type') && str_contains($sql, 'select'));
        }));
        fwrite(STDERR, PHP_EOL.'CORRESPONDENCE_DIAGNOSTIC_BEGIN'.PHP_EOL.json_encode([
            'database_driver' => DB::connection()->getDriverName(),
            'database' => DB::connection()->getDatabaseName(),
            'letter_id' => $letter->id,
            'cc_notification_id' => $copy->id,
            'before' => $before,
            'after' => $after,
            'api' => $response->json(),
            'api_authenticated_user_id' => auth()->id(),
            'opening_queries' => $relevantQueries,
            'loaded_files' => $files,
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE).PHP_EOL.'CORRESPONDENCE_DIAGNOSTIC_END'.PHP_EOL);
        $this->assertSame($cc->id, auth()->id(), 'Wrong authenticated account after opening');
        $this->assertNotNull($letter->mailboxes()->where('user_id', $cc->id)->value('read_at'), 'CC mailbox was not marked read');
        $this->assertDatabaseHas('notification_reads', ['notification_id' => $copy->id, 'user_id' => $cc->id]);
        $response->assertJsonPath('count', 0)->assertJsonPath('correspondence_count', 0);
        $this->get(route('notifications.open', $copy))->assertRedirect(route('correspondence.show', $letter));
        $this->getJson(route('notifications.unread-count'))->assertJsonPath('count', 0);
        $this->actingAs($outsider)->postJson(route('notifications.read', $notice))->assertForbidden();
        $this->get(route('notifications.open', $notice))->assertForbidden();
    }

}
