<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\Storage;
use Illuminate\Http\UploadedFile;
use App\Models\MessengerMessage;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class MessengerTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        // Keep the dormant implementation covered; production defaults to off.
        config(['messenger.enabled'=>true]);
    }

    private function participant(bool $erp = true): User
    {
        return User::factory()->create(['is_active' => true, 'can_access_erp' => $erp]);
    }

    public function test_private_messages_are_idempotent_and_read_only_when_explicitly_marked(): void
    {
        $sender = $this->participant();
        $recipient = $this->participant();
        $other = $this->participant();
        $payload = ['body' => '<script>test</script>', 'client_id' => (string) Str::uuid()];
        $this->actingAs($sender)->postJson(route('messenger.send', $recipient), $payload)->assertCreated();
        $message = $this->postJson(route('messenger.send', $recipient), $payload)->assertSuccessful()->json('message');
        $this->assertDatabaseCount('messenger_messages', 1);
        $this->actingAs($recipient)->getJson(route('messenger.sync', ['list' => 1]))->assertJsonPath('count', 1)->assertJsonPath('conversations.0.unread', 1);
        $this->getJson(route('messenger.sync', ['peer' => $sender->id]))->assertJsonPath('messages.0.body', $payload['body'])->assertJsonPath('count', 1);
        $this->actingAs($other)->postJson(route('messenger.read', $sender), ['ids' => [$message['id']]])->assertForbidden();
        $this->getJson(route('messenger.sync', ['peer' => $sender->id]))->assertJsonCount(0, 'messages');
        $this->actingAs($recipient)->postJson(route('messenger.read', $sender), ['ids' => [$message['id']]])->assertOk()->assertJsonPath('count', 0);
        $this->postJson(route('messenger.read', $sender), ['ids' => [$message['id']]])->assertOk()->assertJsonPath('count', 0);
        $this->getJson(route('messenger.sync', ['peer' => $sender->id]))->assertJsonCount(1, 'messages');
        $this->actingAs($sender)->getJson(route('messenger.sync', ['peer' => $recipient->id]))->assertJsonPath('messages.0.id', $message['id'])->assertJsonStructure(['messages' => [['read_at']]]);
        $this->assertNotNull(\App\Models\MessengerMessage::findOrFail($message['id'])->read_at);
    }

    public function test_all_active_inv_users_can_message_without_a_special_role(): void
    {
        $sender = $this->participant();
        $siteOnly = $this->participant(false);
        $peer = $this->participant();
        $peer->assignRole(Role::findOrCreate('staff', 'web'));
        $this->getJson(route('messenger.sync'))->assertUnauthorized();
        $this->assertFalse(\App\Support\MessengerAccess::allows($siteOnly));
        $this->assertFalse(\App\Support\PermissionCatalog::userHasPermission($siteOnly, 'messenger.use'));
        $this->assertTrue(\App\Support\PermissionCatalog::userHasPermission($sender, 'messenger.use'));
        $this->actingAs($sender)->getJson(route('messenger.people'))->assertJsonPath('people.0.id', $peer->id)->assertJsonCount(1, 'people');
        $this->postJson(route('messenger.send', $siteOnly), ['body' => 'hello', 'client_id' => (string) Str::uuid()])->assertForbidden();
        $this->getJson(route('messenger.sync', ['peer' => $siteOnly->id]))->assertForbidden();
        $this->postJson(route('messenger.send', $sender), ['body' => 'hello', 'client_id' => (string) Str::uuid()])->assertForbidden();
        $this->postJson(route('messenger.send', $peer), ['body' => '  ', 'client_id' => (string) Str::uuid()])->assertUnprocessable();
        $this->postJson(route('messenger.send', $peer), ['body' => 'hello', 'client_id' => (string) Str::uuid()])->assertCreated();
        $this->actingAs($peer)->getJson(route('messenger.sync', ['peer' => $sender->id]))->assertJsonPath('messages.0.body', 'hello');
    }

    public function test_customer_portal_session_cannot_access_inv_messenger(): void
    {
        $customer = \App\Models\Customer::factory()->create();
        $this->actingAs($customer, 'customer')->getJson(route('messenger.people'))->assertUnauthorized();
    }

    public function test_directory_includes_every_eligible_user_through_pagination_and_search(): void
    {
        $me = $this->participant();
        $users = User::factory()->count(55)->create(['is_active' => true, 'can_access_erp' => true, 'name' => 'Directory User']);
        User::factory()->create(['is_active' => true, 'can_access_erp' => false, 'name' => 'Directory User']);
        User::factory()->create(['is_active' => false, 'can_access_erp' => true, 'name' => 'Directory User']);
        $this->actingAs($me);
        $first = $this->getJson(route('messenger.people', ['q' => 'Directory']))->assertOk()->assertJsonCount(50, 'people')->assertJsonPath('has_more', true)->json('people');
        $second = $this->getJson(route('messenger.people', ['q' => 'Directory', 'page' => 2]))->assertOk()->assertJsonCount(5, 'people')->assertJsonPath('has_more', false)->json('people');
        $this->assertEqualsCanonicalizing($users->modelKeys(), array_column(array_merge($first, $second), 'id'));
    }

    public function test_revoked_erp_access_hides_conversation_without_deleting_history(): void
    {
        $sender = $this->participant();
        $recipient = $this->participant();
        $this->actingAs($sender)->postJson(route('messenger.send', $recipient), ['body' => 'history', 'client_id' => (string) Str::uuid()])->assertCreated();
        $sender->update(['can_access_erp' => false]);
        $this->actingAs($recipient)->getJson(route('messenger.sync', ['list' => 1]))->assertJsonPath('count', 0)->assertJsonCount(0, 'conversations');
        $this->getJson(route('messenger.sync', ['peer' => $sender->id]))->assertForbidden();
        $this->assertDatabaseCount('messenger_messages', 1);
        $sender->update(['can_access_erp' => true]);
        $this->getJson(route('messenger.sync', ['list' => 1]))->assertJsonPath('count', 1)->assertJsonCount(1, 'conversations');
    }

    public function test_admin_cannot_read_another_users_private_message_and_inactive_accounts_are_hidden(): void
    {
        $sender = $this->participant();
        $recipient = $this->participant();
        $admin = $this->participant();
        $admin->assignRole(Role::findOrCreate('admin', 'web'));
        $inactive = $this->participant();
        $inactive->update(['is_active' => false]);
        $id = $this->actingAs($sender)->postJson(route('messenger.send', $recipient), ['body' => 'private', 'client_id' => (string) Str::uuid()])->assertCreated()->json('message.id');
        $this->actingAs($admin)->getJson(route('messenger.sync', ['list' => 1]))->assertJsonCount(0, 'conversations')->assertJsonPath('count', 0);
        $this->postJson(route('messenger.read', $sender), ['ids' => [$id]])->assertForbidden();
        $this->getJson(route('messenger.people'))->assertJsonMissing(['id' => $inactive->id]);
        $this->postJson(route('messenger.send', $inactive), ['body' => 'private', 'client_id' => (string) Str::uuid()])->assertForbidden();
    }

    public function test_incremental_sync_and_read_do_not_mark_unseen_messages(): void
    {
        $sender = $this->participant();
        $recipient = $this->participant();
        $this->actingAs($sender);
        $first = $this->postJson(route('messenger.send', $recipient), ['body' => 'one', 'client_id' => (string) Str::uuid()])->json('message.id');
        $second = $this->postJson(route('messenger.send', $recipient), ['body' => 'two', 'client_id' => (string) Str::uuid()])->json('message.id');
        $this->actingAs($recipient)->getJson(route('messenger.sync', ['peer' => $sender->id, 'after' => $first]))->assertJsonCount(1, 'messages')->assertJsonPath('messages.0.id', $second);
        $this->postJson(route('messenger.read', $sender), ['ids' => [$first]])->assertJsonPath('count', 1);
        $this->getJson(route('messenger.sync', ['list' => 1]))->assertJsonPath('conversations.0.unread', 1)->assertJsonPath('conversations.0.last_message', 'two');
    }

    private function photo(): UploadedFile
    {
        return UploadedFile::fake()->createWithContent('photo.png', base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+j1ioAAAAASUVORK5CYII='));
    }

    private function fakeMessengerStorage(): void
    {
        config(['filesystems.disks.messenger_s3.bucket' => 'private-chat-test', 'filesystems.disks.arvan.bucket' => 'public-product-test']);
        Storage::fake('messenger_s3');
        Storage::fake('arvan');
        Storage::fake('local');
        Storage::fake('public');
    }

    public function test_image_only_messages_use_private_s3_and_are_idempotent_and_authorized(): void
    {
        $this->fakeMessengerStorage();
        // Local fake disks use OS permissions, not S3 ACLs. Windows cannot
        // reliably represent private/public POSIX modes. Assert the actual
        // upload options on every platform while keeping real fake-disk I/O.
        $fake = Storage::disk('messenger_s3');
        $disk = \Mockery::mock($fake);
        $disk->shouldReceive('putFileAs')->once()->withArgs(function ($path, $file, $name, $options) {
            return $path === 'messenger/images' && ($options['visibility'] ?? null) === 'private'
                && ($options['ContentType'] ?? null) === 'image/png';
        })->andReturnUsing(fn ($path, $file, $name, $options) => $fake->putFileAs($path, $file, $name, $options));
        Storage::set('messenger_s3', $disk);
        $sender = $this->participant(); $recipient = $this->participant(); $other = $this->participant();
        $clientId = (string) Str::uuid();
        $this->actingAs($sender)->post(route('messenger.send', $recipient), ['client_id' => $clientId, 'image' => $this->photo()], ['Accept' => 'application/json'])->assertCreated()->assertJsonPath('message.body', '');
        $row = MessengerMessage::sole();
        $this->assertStringStartsWith('messenger/images/', $row->image_key);
        Storage::disk('messenger_s3')->assertExists($row->image_key);
        if (PHP_OS_FAMILY !== 'Windows') {
            $this->assertSame('private', $fake->getVisibility($row->image_key));
        }
        $this->assertSame([], Storage::disk('arvan')->allFiles());
        $this->assertSame([], Storage::disk('local')->allFiles());
        $this->assertSame([], Storage::disk('public')->allFiles());
        $this->post(route('messenger.send', $recipient), ['client_id' => $clientId, 'image' => $this->photo()], ['Accept' => 'application/json'])->assertOk();
        $this->assertDatabaseCount('messenger_messages', 1);
        $this->assertCount(1, Storage::disk('messenger_s3')->allFiles());
        $this->postJson(route('messenger.send', $recipient), ['client_id' => $clientId, 'body' => 'different'])->assertConflict();
        $url = route('messenger.image', $row->id);
        $this->get($url)->assertOk()->assertHeader('Content-Type', 'image/png');
        $this->actingAs($other)->get($url)->assertNotFound();
        $this->actingAs($recipient)->getJson(route('messenger.sync', ['list' => 1, 'peer' => $sender->id]))->assertJsonPath('count', 1)->assertJsonPath('conversations.0.last_message', 'تصویر')->assertJsonPath('messages.0.image.url', route('messenger.image', $row->id, false))->assertJsonMissingPath('messages.0.image_key');
        $response = $this->get($url)->assertOk()->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->assertSame(Storage::disk('messenger_s3')->get($row->image_key), $response->streamedContent());
        $this->postJson(route('messenger.read', $sender), ['ids' => [$row->id]])->assertOk()->assertJsonPath('count', 0);
        Storage::disk('messenger_s3')->assertExists($row->image_key);
        $sender->update(['can_access_erp' => false]);
        $this->get($url)->assertForbidden();
    }

    public function test_invalid_images_and_site_users_are_rejected_without_upload(): void
    {
        $this->fakeMessengerStorage();
        $sender = $this->participant(); $recipient = $this->participant(); $site = $this->participant(false);
        $this->actingAs($sender)->post(route('messenger.send', $recipient), ['client_id' => (string) Str::uuid(), 'image' => UploadedFile::fake()->createWithContent('fake.png', '<svg onload="alert(1)"/>')], ['Accept' => 'application/json'])->assertUnprocessable();
        $this->post(route('messenger.send', $site), ['client_id' => (string) Str::uuid(), 'image' => $this->photo()], ['Accept' => 'application/json'])->assertForbidden();
        $this->assertDatabaseCount('messenger_messages', 0);
        $this->assertSame([], Storage::disk('messenger_s3')->allFiles());
    }

    public function test_upload_failure_does_not_create_message_and_caption_is_preserved_on_retry(): void
    {
        $this->fakeMessengerStorage();
        $sender = $this->participant(); $recipient = $this->participant();
        $clientId = (string) Str::uuid();
        config(['filesystems.disks.messenger_s3.bucket' => null]);
        $this->actingAs($sender)->post(route('messenger.send', $recipient), ['client_id' => $clientId, 'body' => 'caption', 'image' => $this->photo()], ['Accept' => 'application/json'])->assertStatus(503);
        $this->assertDatabaseCount('messenger_messages', 0);
        config(['filesystems.disks.messenger_s3.bucket' => 'private-chat-test']);
        $this->post(route('messenger.send', $recipient), ['client_id' => $clientId, 'body' => 'caption', 'image' => $this->photo()], ['Accept' => 'application/json'])->assertCreated()->assertJsonPath('message.body', 'caption');
        $this->assertDatabaseCount('messenger_messages', 1);
    }
}
