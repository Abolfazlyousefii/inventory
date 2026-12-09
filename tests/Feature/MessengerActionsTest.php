<?php

namespace Tests\Feature;

use App\Models\MessengerMessage;
use App\Models\MessengerProfile;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

class MessengerActionsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        // Keep the dormant implementation covered; production defaults to off.
        config(['messenger.enabled'=>true]);
    }

    private function user(bool $erp = true): User
    {
        return User::factory()->create(['is_active' => true, 'can_access_erp' => $erp]);
    }

    private function sendTo(int $peer, string $body = 'original'): array
    {
        return $this->postJson(route('messenger.send', ['peer' => $peer]), ['body' => $body, 'client_id' => (string) Str::uuid()])->assertCreated()->json('message');
    }

    private function storage(): void
    {
        config(['filesystems.disks.messenger_s3.bucket' => 'chat-test', 'filesystems.disks.arvan.bucket' => 'public-test']);
        Storage::fake('messenger_s3');
    }

    private function photo(): UploadedFile
    {
        return UploadedFile::fake()->createWithContent('photo.png', base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+j1ioAAAAASUVORK5CYII='));
    }

    public function test_messenger_extension_can_resume_without_discarding_existing_data(): void
    {
        $a = $this->user(); $b = $this->user();
        $message = $this->actingAs($a)->postJson(route('messenger.send', $b), ['body' => 'keep this', 'client_id' => (string) Str::uuid()])->assertCreated()->json('message');
        $group = $this->postJson(route('messenger.groups.create'), ['name' => 'keep group', 'members' => [$b->id]])->assertCreated()->json('group');
        $migration = require database_path('migrations/2026_11_28_000003_extend_messenger_actions.php');
        $migration->up();
        $this->assertDatabaseHas('messenger_messages', ['id' => $message['id'], 'body' => 'keep this']);
        $this->assertDatabaseHas('messenger_groups', ['id' => $group['group_id'], 'name' => 'keep group']);
        $this->assertDatabaseHas('messenger_group_members', ['group_id' => $group['group_id'], 'user_id' => $b->id]);
        $this->assertTrue(Schema::hasIndex('messenger_messages', 'messenger_messages_group_id_id_index'));
    }

    public function test_only_sender_can_edit_and_delete_and_updates_reach_loaded_history(): void
    {
        $sender = $this->user(); $recipient = $this->user(); $outsider = $this->user();
        $payload = ['body' => 'original', 'client_id' => (string) Str::uuid()];
        $id = $this->actingAs($sender)->postJson(route('messenger.send', $recipient), $payload)->assertCreated()->json('message.id');
        $edit = route('messenger.edit', $id); $delete = route('messenger.delete', $id);
        $this->actingAs($recipient)->postJson($edit, ['body' => 'forged', 'revision' => 0])->assertForbidden();
        $this->postJson($delete)->assertForbidden();
        $this->actingAs($outsider)->postJson($delete)->assertNotFound();
        $this->actingAs($sender)->postJson($edit, ['body' => 'edited', 'revision' => 0])->assertOk()->assertJsonPath('message.revision', 1)->assertJsonPath('message.edited', true);
        $this->postJson($edit, ['body' => 'stale', 'revision' => 0])->assertConflict();
        $this->postJson(route('messenger.send', $recipient), $payload)->assertOk()->assertJsonPath('message.body', 'edited');
        $this->postJson(route('messenger.send', $recipient), array_replace($payload, ['body' => 'different']))->assertConflict();
        $this->actingAs($recipient)->getJson(route('messenger.sync', ['peer' => $sender->id, 'after' => $id, 'known' => "$id:0:0"]))->assertJsonPath('updates.0.body', 'edited')->assertJsonPath('count', 1);
        $this->actingAs($sender)->postJson($delete)->assertOk()->assertJsonPath('message.deleted', true)->assertJsonPath('message.body', '');
        $this->postJson($delete)->assertJsonPath('message.revision', 2);
        $this->postJson($edit, ['body' => 'resurrect', 'revision' => 2])->assertConflict();
        $this->actingAs($recipient)->getJson(route('messenger.sync', ['peer' => $sender->id, 'after' => $id, 'known' => "$id:1:0"]))->assertJsonPath('count', 0)->assertJsonPath('updates.0.deleted', true);
        $this->assertDatabaseCount('messenger_messages', 1);
    }

    public function test_deleted_messages_disappear_from_history_and_conversation_preview(): void
    {
        $a = $this->user(); $b = $this->user();
        $this->actingAs($a);
        $first = $this->sendTo($b->id, 'retained');
        $last = $this->sendTo($b->id, 'remove');
        $this->postJson(route('messenger.delete', $last['id']))->assertOk();
        $this->actingAs($b)->getJson(route('messenger.sync', ['peer' => $a->id, 'list' => 1, 'known' => $last['id'].':0:0']))
            ->assertJsonCount(1, 'messages')->assertJsonPath('messages.0.id', $first['id'])
            ->assertJsonPath('conversations.0.last_message', 'retained')->assertJsonPath('updates.0.deleted', true);
        $this->getJson(route('messenger.sync', ['peer' => $a->id, 'after' => $first['id']]))->assertJsonCount(0, 'messages');
        $this->getJson(route('messenger.sync', ['peer' => $a->id, 'before' => $last['id'] + 1]))->assertJsonCount(1, 'messages');
        $this->actingAs($a)->postJson(route('messenger.delete', $first['id']))->assertOk();
        $this->actingAs($b)->getJson(route('messenger.sync', ['peer' => $a->id, 'list' => 1]))->assertJsonCount(0, 'messages')->assertJsonCount(0, 'conversations');
    }

    public function test_seven_day_delete_limit_is_enforced_for_both_scopes_and_chat_types(): void
    {
        $a = $this->user(); $b = $this->user();
        $this->freezeTime();
        $this->actingAs($a);
        $group = $this->postJson(route('messenger.groups.create'), ['name' => 'Retention', 'members' => [$b->id]])->assertCreated()->json('group');
        foreach ([$b->id, $group['id']] as $peer) {
            $old = $this->sendTo($peer, 'old');
            MessengerMessage::whereKey($old['id'])->update(['created_at' => now()->subDays(7)]);
            $this->getJson(route('messenger.sync', ['peer' => $peer]))->assertJsonPath('messages.0.delete_until', now()->toIso8601String());
            $this->postJson(route('messenger.delete', $old['id']), ['scope' => 'everyone'])->assertForbidden();
            $this->postJson(route('messenger.delete', $old['id']), ['scope' => 'me'])->assertForbidden();
            $this->actingAs($b)->postJson(route('messenger.delete', $old['id']), ['scope' => 'me'])->assertForbidden();
            $this->assertDatabaseHas('messenger_messages', ['id' => $old['id'], 'body' => 'old', 'deleted_at' => null]);
            $this->assertDatabaseMissing('messenger_hidden_messages', ['message_id' => $old['id']]);
            $this->actingAs($a);
            $recent = $this->sendTo($peer, 'recent');
            MessengerMessage::whereKey($recent['id'])->update(['created_at' => now()->subDays(7)->addSeconds(1)]);
            $this->actingAs($b)->postJson(route('messenger.delete', $recent['id']), ['scope' => 'me'])->assertOk();
            $this->actingAs($a)->postJson(route('messenger.delete', $recent['id']), ['scope' => 'everyone'])->assertOk();
        }
    }

    public function test_group_admins_control_members_and_each_member_has_independent_unread_state(): void
    {
        $a = $this->user(); $b = $this->user(); $c = $this->user(); $site = $this->user(false); $late = $this->user();
        $this->actingAs($a)->postJson(route('messenger.groups.create'), ['name' => 'invalid', 'members' => [$site->id]])->assertForbidden();
        $group = $this->postJson(route('messenger.groups.create'), ['name' => 'Warehouse', 'members' => [$b->id, $c->id]])->assertCreated()->json('group');
        $peer = $group['id']; $url = route('messenger.groups.manage', $group['group_id']);
        $this->assertTrue($group['admin']);
        $message = $this->sendTo($peer);
        $this->actingAs($b)->getJson(route('messenger.sync', ['list' => 1, 'peer' => $peer]))->assertJsonPath('count', 1)->assertJsonPath('messages.0.id', $message['id'])->assertJsonPath('peer.admin', false);
        $this->postJson($url, ['action' => 'add', 'user_id' => $late->id])->assertForbidden();
        $this->postJson(route('messenger.read', ['peer' => $peer]), ['ids' => [$message['id']]])->assertJsonPath('count', 0);
        $this->postJson(route('messenger.read', ['peer' => $peer]), ['ids' => [$message['id']]])->assertJsonPath('count', 0);
        $this->actingAs($c)->getJson(route('messenger.sync', ['peer' => $peer]))->assertJsonPath('count', 1);
        $this->actingAs($late)->getJson(route('messenger.sync', ['peer' => $peer]))->assertForbidden();
        $this->actingAs($a)->postJson($url, ['action' => 'demote', 'user_id' => $a->id])->assertUnprocessable();
        $this->postJson($url, ['action' => 'add', 'user_id' => $site->id])->assertForbidden();
        $this->postJson($url, ['action' => 'promote', 'user_id' => $b->id])->assertOk();
        $this->actingAs($b)->postJson($url, ['action' => 'add', 'user_id' => $late->id])->assertOk();
        $this->actingAs($late)->getJson(route('messenger.sync', ['peer' => $peer]))->assertJsonCount(0, 'messages')->assertJsonPath('count', 0);
        $this->postJson(route('messenger.read', ['peer' => $peer]), ['ids' => [$message['id']]])->assertForbidden();
        $next = $this->sendTo($peer, 'new member');
        $this->actingAs($b)->postJson($url, ['action' => 'remove', 'user_id' => $late->id])->assertOk();
        $this->actingAs($late)->getJson(route('messenger.sync', ['peer' => $peer]))->assertForbidden();
        $this->postJson(route('messenger.edit', $next['id']), ['body' => 'not a member', 'revision' => 0])->assertNotFound();
        $this->actingAs($b)->postJson($url, ['action' => 'add', 'user_id' => $late->id])->assertOk();
        $this->actingAs($late)->getJson(route('messenger.sync', ['peer' => $peer]))->assertJsonCount(0, 'messages');
    }

    public function test_group_images_are_private_and_deleted_images_are_unavailable(): void
    {
        $this->storage(); $a = $this->user(); $b = $this->user(); $c = $this->user();
        $group = $this->actingAs($a)->postJson(route('messenger.groups.create'), ['name' => 'group', 'members' => [$b->id]])->json('group');
        $id = $this->post(route('messenger.send', ['peer' => $group['id']]), ['client_id' => (string) Str::uuid(), 'image' => $this->photo()], ['Accept' => 'application/json'])->assertCreated()->json('message.id');
        $row = MessengerMessage::findOrFail($id); $url = route('messenger.image', $id);
        Storage::disk('messenger_s3')->assertExists($row->image_key);
        $this->actingAs($b)->get($url)->assertOk();
        $this->actingAs($c)->get($url)->assertNotFound();
        $this->actingAs($a)->postJson(route('messenger.groups.manage', $group['group_id']), ['action' => 'add', 'user_id' => $c->id])->assertOk();
        $this->actingAs($c)->get($url)->assertNotFound();
        $this->actingAs($a)->postJson(route('messenger.delete', $id))->assertOk()->assertJsonPath('message.image', null);
        Storage::disk('messenger_s3')->assertMissing($row->image_key);
        $this->actingAs($b)->get($url)->assertNotFound();
    }

    public function test_replies_are_idempotent_scoped_and_do_not_leak_deleted_or_hidden_content(): void
    {
        $a = $this->user(); $b = $this->user(); $c = $this->user();
        $original = $this->actingAs($a)->postJson(route('messenger.send', $b), ['body' => 'original secret', 'client_id' => (string) Str::uuid()])->assertCreated()->json('message');
        $this->actingAs($b);
        $payload = ['body' => 'answer', 'client_id' => (string) Str::uuid(), 'reply_to_id' => $original['id']];
        $this->postJson(route('messenger.send', $c), $payload)->assertUnprocessable();
        $reply = $this->postJson(route('messenger.send', $a), $payload)->assertCreated()->assertJsonPath('message.reply.body', 'original secret')->json('message');
        $this->postJson(route('messenger.send', $a), $payload)->assertOk()->assertJsonPath('message.id', $reply['id']);
        $this->postJson(route('messenger.send', $a), array_merge($payload, ['reply_to_id' => $reply['id']]))->assertConflict();
        $this->postJson(route('messenger.delete', $original['id']), ['scope' => 'me'])->assertOk();
        $this->getJson(route('messenger.sync', ['peer' => $a->id, 'known' => $reply['id'].':0:0']))->assertJsonPath('messages.0.reply.available', false)->assertJsonMissing(['body' => 'original secret']);
        $this->actingAs($a)->getJson(route('messenger.sync', ['peer' => $b->id]))->assertJsonPath('messages.1.reply.body', 'original secret');
        $this->postJson(route('messenger.delete', $original['id']), ['scope' => 'everyone'])->assertOk();
        $this->getJson(route('messenger.sync', ['peer' => $b->id, 'after' => $reply['id'], 'known' => $reply['id'].':0:0']))->assertJsonPath('reply_updates.'.$reply['id'].'.available', false)->assertJsonMissing(['body' => 'original secret']);
        $this->actingAs($b)->postJson(route('messenger.send', $a), $payload)->assertOk()->assertJsonPath('message.id', $reply['id']);
    }

    public function test_new_group_member_cannot_read_or_reply_to_prejoin_message_via_quote(): void
    {
        $a = $this->user(); $b = $this->user(); $c = $this->user();
        $group = $this->actingAs($a)->postJson(route('messenger.groups.create'), ['name' => 'Quote privacy', 'members' => [$b->id]])->assertCreated()->json('group');
        $original = $this->sendTo($group['id'], 'prejoin secret');
        $this->postJson(route('messenger.groups.manage', $group['group_id']), ['action' => 'add', 'user_id' => $c->id])->assertOk();
        $this->postJson(route('messenger.send', $group['id']), ['body' => 'new reply', 'client_id' => (string) Str::uuid(), 'reply_to_id' => $original['id']])->assertCreated();
        $this->actingAs($c)->getJson(route('messenger.sync', ['peer' => $group['id']]))->assertJsonPath('messages.0.reply.available', false)->assertJsonMissing(['body' => 'prejoin secret']);
        $this->postJson(route('messenger.send', $group['id']), ['body' => 'unauthorized quote', 'client_id' => (string) Str::uuid(), 'reply_to_id' => $original['id']])->assertUnprocessable();
    }

    public function test_delete_for_me_is_private_persistent_and_does_not_delete_s3(): void
    {
        $this->storage(); $a = $this->user(); $b = $this->user(); $c = $this->user();
        $id = $this->actingAs($a)->post(route('messenger.send', $b), ['client_id' => (string) Str::uuid(), 'image' => $this->photo()], ['Accept' => 'application/json'])->assertCreated()->json('message.id');
        $key = MessengerMessage::findOrFail($id)->image_key;
        $delete = route('messenger.delete', $id); $image = route('messenger.image', $id);
        $this->actingAs($c)->postJson($delete, ['scope' => 'me'])->assertNotFound();
        $this->actingAs($b)->postJson($delete, ['scope' => 'everyone'])->assertForbidden();
        $this->postJson($delete, ['scope' => 'me'])->assertOk()->assertJsonPath('hidden_id', $id)->assertJsonPath('count', 0);
        $this->postJson($delete, ['scope' => 'me'])->assertOk();
        $this->getJson(route('messenger.sync', ['list' => 1, 'peer' => $a->id, 'known' => "$id:0:0"]))->assertJsonCount(0, 'messages')->assertJsonCount(0, 'conversations')->assertJsonPath('hidden_ids.0', $id);
        $this->get($image)->assertNotFound();
        $this->assertDatabaseHas('messenger_messages', ['id' => $id, 'deleted_at' => null]);
        Storage::disk('messenger_s3')->assertExists($key);
        $this->actingAs($a)->getJson(route('messenger.sync', ['peer' => $b->id]))->assertJsonPath('messages.0.id', $id)->assertJsonPath('messages.0.read_at', null);
        $this->get($image)->assertOk();
        $this->postJson($delete, ['scope' => 'everyone'])->assertOk()->assertJsonPath('message.deleted', true);
        Storage::disk('messenger_s3')->assertMissing($key);
        $this->actingAs($b)->getJson(route('messenger.sync', ['peer' => $a->id]))->assertJsonCount(0, 'messages');
    }

    public function test_group_delete_for_me_does_not_affect_other_members(): void
    {
        $a = $this->user(); $b = $this->user(); $c = $this->user();
        $group = $this->actingAs($a)->postJson(route('messenger.groups.create'), ['name' => 'Private hide', 'members' => [$b->id, $c->id]])->assertCreated()->json('group');
        $id = $this->sendTo($group['id'])['id'];
        $this->actingAs($b)->postJson(route('messenger.delete', $id), ['scope' => 'me'])->assertOk()->assertJsonPath('count', 0);
        $this->getJson(route('messenger.sync', ['list' => 1, 'peer' => $group['id'], 'known' => "$id:0:0"]))->assertJsonCount(0, 'messages')->assertJsonPath('hidden_ids.0', $id)->assertJsonPath('conversations.0.unread', 0);
        $this->actingAs($c)->getJson(route('messenger.sync', ['peer' => $group['id']]))->assertJsonPath('messages.0.id', $id)->assertJsonPath('count', 1);
    }

    public function test_profile_is_self_service_and_uses_private_s3_without_changing_official_name(): void
    {
        $this->storage(); $a = $this->user(); $b = $this->user(); $site = $this->user(false); $original = $a->name;
        $this->actingAs($a)->post(route('messenger.profile.update'), ['image' => $this->photo(), 'user_id' => $b->id], ['Accept' => 'application/json'])->assertOk()->assertJsonPath('profile.name', $original)->assertJsonPath('profile.official_name', $original);
        $profile = MessengerProfile::findOrFail($a->id); $this->assertStringStartsWith('messenger/profiles/', $profile->image_key);
        $this->assertSame($original, $a->fresh()->name); $this->assertNull(MessengerProfile::find($b->id));
        Storage::disk('messenger_s3')->assertExists($profile->image_key);
        $url = route('messenger.profile.image', $a->id);
        $this->actingAs($b)->getJson(route('messenger.people', ['q' => $original]))->assertJsonPath('people.0.id', $a->id);
        $this->get($url)->assertOk();
        // The existing ERP web middleware logs site-only users out before the controller.
        $this->actingAs($site)->getJson($url)->assertRedirect(route('login'));
        $this->assertGuest('web');
        $this->actingAs($a)->postJson(route('messenger.profile.update'), ['remove_image' => true])->assertOk()->assertJsonPath('profile.name', $original)->assertJsonPath('profile.avatar', null);
        Storage::disk('messenger_s3')->assertMissing($profile->image_key);
    }
    public function test_account_profile_photo_reuses_private_s3_record_and_official_name(): void
    {
        $this->storage(); $a = $this->user(); $b = $this->user();
        MessengerProfile::create(['user_id' => $a->id, 'display_name' => 'Existing alias']);
        $this->actingAs($a)->postJson(route('messenger.profile.update'), ['display_name' => 'Forged alias'])->assertUnprocessable();
        $this->getJson(route('messenger.profile'))->assertJsonPath('profile.name', $a->name);
        $this->get(route('profile.edit'))->assertOk()->assertSee('profile-photo');
        $this->post(route('messenger.profile.update'), ['image' => $this->photo(), 'user_id' => $b->id])
            ->assertRedirect(route('profile.edit').'#profile-photo');
        $row = MessengerProfile::findOrFail($a->id);
        $this->assertSame('Existing alias', $row->display_name);
        $this->actingAs($b)->getJson(route('messenger.people', ['q' => 'Existing alias']))->assertJsonCount(0, 'people');
        $this->actingAs($a);
        $this->assertNull(MessengerProfile::find($b->id));
        $this->assertStringStartsWith('messenger/profiles/', $row->image_key);
        Storage::disk('messenger_s3')->assertExists($row->image_key);
        $this->get(route('profile.edit'))->assertOk()->assertSee('profile/photo/'.$a->id.'/image');
        $group = $this->postJson(route('messenger.groups.create'), ['name' => 'Avatar group', 'members' => [$b->id]])->assertCreated()->json('group');
        $message = $this->sendTo($group['id']);
        $before = $this->actingAs($b)->getJson(route('messenger.sync', ['peer' => $group['id']]))->assertOk()->json('messages.0.sender.avatar');
        $this->actingAs($a)->post(route('messenger.profile.update'), ['image' => $this->photo()])->assertRedirect(route('profile.edit').'#profile-photo');
        $updated = MessengerProfile::findOrFail($a->id);
        $this->assertNotSame($row->image_key, $updated->image_key);
        Storage::disk('messenger_s3')->assertMissing($row->image_key);
        $after = $this->actingAs($b)->getJson(route('messenger.sync', ['peer' => $group['id'], 'known' => $message['id'].':0:0']))->assertOk()->json('sender_updates.'.$a->id.'.avatar');
        $this->assertNotNull($after); $this->assertNotSame($before, $after);
        $this->actingAs($a)->post(route('messenger.profile.update'), ['remove_image' => true])->assertRedirect(route('profile.edit').'#profile-photo');
        $this->assertSame('Existing alias', $updated->fresh()->display_name);
        $this->assertNull($updated->fresh()->image_key);
        Storage::disk('messenger_s3')->assertMissing($updated->image_key);
    }

    public function test_chat_deletion_is_personal_and_rejects_expired_history_atomically(): void
    {
        $a = $this->user(); $b = $this->user(); $c = $this->user();
        $this->freezeTime();
        $this->actingAs($a);
        $first = $this->sendTo($b->id, 'first');
        $this->sendTo($b->id, 'second');
        $url = route('messenger.conversation.delete', ['peer' => $b->id]);
        $this->getJson(route('messenger.sync', ['peer' => $b->id]))->assertJsonPath('peer.chat_delete_until', now()->addDays(7)->toIso8601String());
        MessengerMessage::whereKey($first['id'])->update(['created_at' => now()->subDays(7)]);
        $this->postJson($url)->assertForbidden();
        $this->assertDatabaseCount('messenger_hidden_messages', 0);
        MessengerMessage::whereKey($first['id'])->update(['created_at' => now()->subDays(6)]);
        $this->postJson($url)->assertOk()->assertJsonCount(0, 'conversations');
        $this->postJson($url)->assertOk();
        $this->getJson(route('messenger.sync', ['peer' => $b->id]))->assertJsonCount(0, 'messages')->assertJsonPath('peer.chat_delete_until', null);
        $this->actingAs($b)->getJson(route('messenger.sync', ['peer' => $a->id]))->assertJsonCount(2, 'messages');
        $new = $this->sendTo($a->id, 'new');
        $this->actingAs($a)->getJson(route('messenger.sync', ['peer' => $b->id, 'list' => 1]))->assertJsonCount(1, 'messages')->assertJsonPath('messages.0.id', $new['id'])->assertJsonCount(1, 'conversations');
        $this->actingAs($c)->postJson(route('messenger.conversation.delete', ['peer' => $a->id]))->assertOk();
        $this->assertDatabaseCount('messenger_hidden_messages', 2);
        $this->assertDatabaseCount('messenger_messages', 3);
    }

    public function test_group_chat_deletion_preserves_membership_and_other_users_history(): void
    {
        $a = $this->user(); $b = $this->user(); $c = $this->user();
        $this->freezeTime();
        $group = $this->actingAs($a)->postJson(route('messenger.groups.create'), ['name' => 'Group retention', 'members' => [$b->id]])->assertCreated()->json('group');
        $id = $group['id'];
        $old = $this->sendTo($id, 'old');
        $this->sendTo($id, 'new');
        $url = route('messenger.conversation.delete', ['peer' => $id]);
        $this->actingAs($c)->postJson($url)->assertForbidden();
        MessengerMessage::whereKey($old['id'])->update(['created_at' => now()->subDays(7)]);
        $this->actingAs($b)->postJson($url)->assertForbidden();
        $this->assertDatabaseCount('messenger_hidden_messages', 0);
        MessengerMessage::whereKey($old['id'])->update(['created_at' => now()->subDays(6)]);
        $this->postJson($url)->assertOk()->assertJsonPath('conversations.0.hidden_chat', true)->assertJsonPath('count', 0);
        $this->getJson(route('messenger.sync', ['peer' => $id]))->assertJsonCount(0, 'messages');
        $this->assertDatabaseCount('messenger_group_members', 2);
        $this->actingAs($a)->getJson(route('messenger.sync', ['peer' => $id]))->assertJsonCount(2, 'messages');
        $new = $this->sendTo($id, 'after clear');
        $this->actingAs($b)->getJson(route('messenger.sync', ['peer' => $id, 'list' => 1]))->assertJsonCount(1, 'messages')->assertJsonPath('messages.0.id', $new['id'])->assertJsonPath('conversations.0.hidden_chat', false);
    }

}
