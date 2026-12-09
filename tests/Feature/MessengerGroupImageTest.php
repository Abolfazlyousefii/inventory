<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class MessengerGroupImageTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        // Keep the dormant implementation covered; production defaults to off.
        config(['messenger.enabled'=>true]);
    }

    private function user(): User
    {
        return User::factory()->create(['is_active' => true, 'can_access_erp' => true]);
    }

    private function photo(): UploadedFile
    {
        return UploadedFile::fake()->createWithContent('photo.png', base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+j1ioAAAAASUVORK5CYII='));
    }

    public function test_group_photo_is_private_to_members_and_editable_only_by_group_admins(): void
    {
        config(['filesystems.disks.messenger_s3.bucket' => 'chat-test', 'filesystems.disks.arvan.bucket' => 'public-test']);
        $disk = Storage::fake('messenger_s3');
        $admin = $this->user(); $member = $this->user(); $outsider = $this->user();
        $group = $this->actingAs($admin)->postJson(route('messenger.groups.create'), ['name' => 'Warehouse', 'members' => [$member->id]])
            ->assertCreated()->assertJsonPath('group.avatar', null)->json('group');
        $id = $group['group_id']; $update = route('messenger.groups.image.update', $id); $image = route('messenger.groups.image', $id);
        $this->actingAs($member)->post($update, ['image' => $this->photo()], ['Accept' => 'application/json'])->assertForbidden();
        $this->actingAs($outsider)->get($image)->assertForbidden();
        $this->postJson($update, ['remove_image' => true])->assertForbidden();
        $this->actingAs($admin)->postJson($update, ['remove_image' => false])->assertUnprocessable();
        $first = $this->post($update, ['image' => $this->photo()], ['Accept' => 'application/json'])->assertOk()->json('group.avatar');
        $this->assertNotNull($first);
        $key = DB::table('messenger_groups')->where('id', $id)->value('image_key');
        $this->assertStringStartsWith('messenger/profiles/', $key); $disk->assertExists($key);
        $this->actingAs($member)->get($image)->assertOk()->assertHeader('Content-Type', 'image/png');
        $this->getJson(route('messenger.groups.info', $id))->assertJsonPath('group.avatar', $first);
        $this->getJson(route('messenger.sync', ['peer' => -$id, 'list' => 1]))->assertJsonPath('peer.avatar', $first)->assertJsonPath('conversations.0.avatar', $first);
        $this->postJson($update, ['remove_image' => true])->assertForbidden();
        $this->actingAs($outsider)->get($image)->assertForbidden();
        $this->actingAs($admin)->post($update, ['image' => UploadedFile::fake()->create('invalid.txt', 1)], ['Accept' => 'application/json'])->assertUnprocessable();
        $disk->assertExists($key);
        $second = $this->post($update, ['image' => $this->photo()], ['Accept' => 'application/json'])->assertOk()->json('group.avatar');
        $this->assertNotSame($first, $second); $disk->assertMissing($key);
        $newKey = DB::table('messenger_groups')->where('id', $id)->value('image_key'); $disk->assertExists($newKey);
        $this->postJson($update, ['remove_image' => true])->assertOk()->assertJsonPath('group.avatar', null);
        $disk->assertMissing($newKey); $this->get($image)->assertNotFound();
        $this->assertDatabaseHas('messenger_groups', ['id' => $id, 'name' => 'Warehouse', 'image_key' => null]);
    }
}
