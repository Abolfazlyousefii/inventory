<?php

namespace Tests\Feature;

use App\Models\MessengerMessage;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

class MessengerForwardPinTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        // Keep the dormant implementation covered; production defaults to off.
        config(['messenger.enabled'=>true]);
    }

    private function user(): User { return User::factory()->create(['is_active' => true, 'can_access_erp' => true]); }
    private function uuid(): string { return (string) Str::uuid(); }

    public function test_forwarding_is_idempotent_authorized_and_obeys_group_policy_in_both_directions(): void
    {
        $a = $this->user(); $b = $this->user(); $c = $this->user(); $outside = $this->user();
        $id = $this->actingAs($a)->postJson(route('messenger.send', $b), ['body' => 'private text', 'client_id' => $this->uuid()])->assertCreated()->json('message.id');
        $group = $this->postJson(route('messenger.groups.create'), ['name' => 'Team', 'members' => [$b->id, $c->id]])->assertCreated()->json('group');
        $url = route('messenger.forward', $id); $payload = ['peer' => $group['id'], 'client_id' => $this->uuid()];
        $this->actingAs($outside)->postJson($url, $payload)->assertNotFound();
        $forwarded = $this->actingAs($b)->postJson($url, $payload)->assertCreated()->assertJsonPath('message.forwarded', true)->assertJsonPath('message.forwarded_from_name', $a->name)->assertJsonPath('message.body', 'private text')->json('message.id');
        $this->postJson($url, $payload)->assertOk()->assertJsonPath('message.id', $forwarded);
        $this->postJson($url, array_replace($payload, ['peer' => $c->id]))->assertConflict();
        $this->actingAs($c)->getJson(route('messenger.sync', ['peer' => $group['id']]))->assertJsonPath('messages.0.forwarded', true)->assertJsonPath('messages.0.forwarded_from_name', $a->name);
        $this->postJson(route('messenger.forward', $forwarded), ['peer' => $a->id, 'client_id' => $this->uuid()])->assertCreated()->assertJsonPath('message.body', 'private text')->assertJsonPath('message.forwarded_from_name', $a->name);
        $settings = route('messenger.groups.manage', $group['group_id']);
        $this->postJson($settings, ['action' => 'settings', 'allow_forward' => false, 'members_can_pin' => false])->assertForbidden();
        $this->actingAs($a)->postJson($settings, ['action' => 'settings', 'allow_forward' => false, 'members_can_pin' => false])->assertOk();
        $this->actingAs($b)->postJson($url, ['peer' => $group['id'], 'client_id' => $this->uuid()])->assertForbidden();
        $this->postJson(route('messenger.forward', $forwarded), ['peer' => $c->id, 'client_id' => $this->uuid()])->assertForbidden();
    }

    public function test_pins_are_shared_but_never_expose_hidden_or_pre_membership_messages(): void
    {
        $a = $this->user(); $b = $this->user(); $late = $this->user();
        $id = $this->actingAs($a)->postJson(route('messenger.send', $b), ['body' => 'pin me', 'client_id' => $this->uuid()])->assertCreated()->json('message.id');
        $this->postJson(route('messenger.pin', $id), ['pinned' => true])->assertOk()->assertJsonPath('pinned.id', $id);
        $this->actingAs($b)->getJson(route('messenger.sync', ['peer' => $a->id]))->assertJsonPath('pinned.id', $id);
        $this->postJson(route('messenger.pin', $id), ['pinned' => false])->assertOk()->assertJsonPath('pinned', null);
        $group = $this->actingAs($a)->postJson(route('messenger.groups.create'), ['name' => 'Team', 'members' => [$b->id]])->assertCreated()->json('group');
        $gid = $this->postJson(route('messenger.send', ['peer' => $group['id']]), ['body' => 'group pin', 'client_id' => $this->uuid()])->assertCreated()->json('message.id');
        $this->actingAs($b)->postJson(route('messenger.pin', $gid), ['pinned' => true])->assertForbidden();
        $this->actingAs($a)->postJson(route('messenger.pin', $gid), ['pinned' => true])->assertOk();
        $settings = route('messenger.groups.manage', $group['group_id']);
        $this->postJson($settings, ['action' => 'add', 'user_id' => $late->id])->assertOk();
        $this->actingAs($late)->getJson(route('messenger.sync', ['peer' => $group['id']]))->assertJsonPath('pinned', null);
        $this->actingAs($b)->postJson(route('messenger.delete', $gid), ['scope' => 'me'])->assertOk();
        $this->getJson(route('messenger.sync', ['peer' => $group['id']]))->assertJsonPath('pinned', null);
        $this->actingAs($a)->getJson(route('messenger.sync', ['peer' => $group['id']]))->assertJsonPath('pinned.id', $gid);
        $this->postJson(route('messenger.delete', $gid), ['scope' => 'everyone'])->assertOk();
        $this->getJson(route('messenger.sync', ['peer' => $group['id']]))->assertJsonPath('pinned', null);
        $this->postJson($settings, ['action' => 'settings', 'allow_forward' => true, 'members_can_pin' => true])->assertOk();
        $new = $this->postJson(route('messenger.send', ['peer' => $group['id']]), ['body' => 'new', 'client_id' => $this->uuid()])->assertCreated()->json('message.id');
        $this->actingAs($b)->postJson(route('messenger.pin', $new), ['pinned' => true])->assertOk()->assertJsonPath('pinned.id', $new);
    }

    public function test_forwarded_images_use_independent_private_objects(): void
    {
        config(['filesystems.disks.messenger_s3.bucket' => 'chat-test', 'filesystems.disks.arvan.bucket' => 'public-test']);
        Storage::fake('messenger_s3');
        $a = $this->user(); $b = $this->user(); $c = $this->user();
        $photo = UploadedFile::fake()->createWithContent('photo.png', base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+j1ioAAAAASUVORK5CYII='));
        $id = $this->actingAs($a)->post(route('messenger.send', $b), ['client_id' => $this->uuid(), 'image' => $photo], ['Accept' => 'application/json'])->assertCreated()->json('message.id');
        $forward = $this->actingAs($b)->postJson(route('messenger.forward', $id), ['peer' => $c->id, 'client_id' => $this->uuid()])->assertCreated()->json('message.id');
        $original = MessengerMessage::findOrFail($id); $copy = MessengerMessage::findOrFail($forward);
        $this->assertNotSame($original->image_key, $copy->image_key);
        $this->assertSame(Storage::disk('messenger_s3')->get($original->image_key), Storage::disk('messenger_s3')->get($copy->image_key));
        $this->actingAs($a)->postJson(route('messenger.delete', $id))->assertOk();
        Storage::disk('messenger_s3')->assertExists($copy->image_key);
        $this->actingAs($c)->get(route('messenger.image', $forward))->assertOk();
        $this->actingAs($a)->get(route('messenger.image', $forward))->assertNotFound();
    }
    public function test_group_sender_receipt_requires_all_original_remaining_recipients_and_updates_polling(): void
    {
        $a = $this->user(); $b = $this->user(); $c = $this->user(); $late = $this->user();
        $group = $this->actingAs($a)->postJson(route('messenger.groups.create'), ['name' => 'Team', 'members' => [$b->id, $c->id]])->assertCreated()->json('group');
        $peer = $group['id'];
        $id = $this->postJson(route('messenger.send', $peer), ['body' => 'Read by everyone', 'client_id' => $this->uuid()])->assertCreated()->assertJsonPath('message.read_at', null)->json('message.id');
        $sync = route('messenger.sync', ['peer' => $peer]);
        $poll = route('messenger.sync', ['peer' => $peer, 'after' => $id, 'known' => "$id:0:0"]);
        $read = route('messenger.read', $peer);
        $this->actingAs($b)->postJson($read, ['ids' => [$id]])->assertOk();
        $this->getJson($sync)->assertJsonPath('messages.0.read_at', fn ($value) => $value !== null);
        $this->actingAs($a)->getJson($sync)->assertJsonPath('messages.0.read_at', null);
        $this->getJson($poll)->assertJsonCount(0, 'updates');
        $this->postJson(route('messenger.groups.manage', $group['group_id']), ['action' => 'add', 'user_id' => $late->id])->assertOk();
        $this->actingAs($c)->postJson($read, ['ids' => [$id]])->assertOk();
        $this->actingAs($a)->getJson($poll)->assertJsonPath('updates.0.id', $id)->assertJsonPath('updates.0.read_at', fn ($value) => $value !== null);
        $this->getJson($sync)->assertJsonPath('messages.0.read_at', fn ($value) => $value !== null);
        $this->actingAs($late)->getJson($sync)->assertJsonCount(0, 'messages');
    }

    public function test_edit_deadline_is_seven_days_for_private_and_group_messages(): void
    {
        $a = $this->user(); $b = $this->user();
        $group = $this->actingAs($a)->postJson(route('messenger.groups.create'), ['name' => 'Team', 'members' => [$b->id]])->assertCreated()->json('group');
        foreach ([$b->id, $group['id']] as $peer) {
            $id = $this->postJson(route('messenger.send', $peer), ['body' => 'original', 'client_id' => $this->uuid()])->assertCreated()->json('message.id');
            MessengerMessage::whereKey($id)->update(['created_at' => now()->subDays(7)->addMinute()]);
            $this->postJson(route('messenger.edit', $id), ['body' => 'valid edit', 'revision' => 0])->assertOk();
            MessengerMessage::whereKey($id)->update(['created_at' => now()->subDays(7)]);
            $this->postJson(route('messenger.edit', $id), ['body' => 'expired edit', 'revision' => 1])->assertForbidden();
            $this->assertDatabaseHas('messenger_messages', ['id' => $id, 'body' => 'valid edit', 'revision' => 1]);
        }
    }
}
