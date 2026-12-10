<?php

use App\Models\Letter;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class HallCorrespondenceFixtureTest extends TestCase
{
    use RefreshDatabase;

    public function test_render_fixture(): void
    {
        config(['hall_display.access_key' => 'browser-fixture', 'hall_display.correspondence_enabled' => true]);
        $sender = User::factory()->create(['name' => 'مدیر فروش']);
        $recipient = User::factory()->create(['name' => 'مدیر اجرایی']);
        for ($i = 1; $i <= 23; $i++) {
            $letter = Letter::create(['sender_id' => $sender->id, 'submission_key' => (string) Str::uuid(), 'number' => '۱۴۰۵-'.$i, 'subject' => ['تأمین اقلام مورد نیاز جهش فروش', 'بررسی سهمیه فروش کالاهای پرفروش', 'درخواست بررسی مغایرت برگشت از فروش'][$i % 3], 'body' => 'PRIVATE-BODY', 'priority' => $i % 2 ? 'normal' : 'urgent', 'sent_at' => now()->subMinutes($i), 'due_at' => now()->subHour()]);
            $letter->mailboxes()->create(['user_id' => $sender->id, 'status' => 'sent']);
            $letter->mailboxes()->create(['user_id' => $recipient->id, 'status' => $i % 3 ? 'pending' : 'answered']);
            for ($j = 0; $j < 23; $j++) {
                $letter->events()->create(['user_id' => $sender->id, 'type' => 'status', 'data' => ['status' => 'reviewing', 'note' => 'PRIVATE-NOTE'], 'created_at' => now()->subMinutes($j)]);
            }
        }
        for ($i = 1; $i <= 7; $i++) {
            $person = User::factory()->create(['name' => 'مسئول پیگیری واحد شماره '.$i]);
            Letter::find(1)->mailboxes()->create(['user_id' => $person->id, 'status' => 'pending']);
        }
        $this->withCredentials()->withCookie('hall_management_access', hash_hmac('sha256', 'hall-management-v1', 'browser-fixture'));
        file_put_contents(base_path('tmp/hall-letters.html'), $this->get('/hall')->assertOk()->getContent());
        foreach (['default' => '', 'page2' => '?page=2', 'empty' => '?q=ناموجود', 'urgent' => '?priority=urgent', 'closed' => '?status=closed'] as $name => $query) {
            file_put_contents(base_path('tmp/hall-letters-'.$name.'.json'), $this->getJson('/hall/correspondence'.$query)->assertOk()->getContent());
        }
        foreach ([1, 2] as $page) {
            file_put_contents(base_path('tmp/hall-history-'.$page.'.json'), $this->getJson('/hall/correspondence/1/history?page='.$page)->assertOk()->getContent());
        }
    }
}
