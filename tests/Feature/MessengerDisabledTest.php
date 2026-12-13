<?php

namespace Tests\Feature;

use App\Models\Letter;
use App\Models\MessengerMessage;
use App\Models\MessengerProfile;
use App\Models\SystemNotification;
use App\Models\User;
use App\Services\NotificationService;
use App\Support\MessengerAccess;
use App\Support\PermissionCatalog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class MessengerDisabledTest extends TestCase
{
    use RefreshDatabase;

    private function person(): User
    {
        return User::factory()->create([
            'is_active'=>true, 'can_access_erp'=>true,
            'organization_level'=>'staff','department'=>'فروش','show_in_organization_chart'=>true,
        ]);
    }

    public function test_messenger_is_disabled_by_default_for_staff_and_administrators(): void
    {
        $staff = $this->person();
        $owner = $this->person();
        $owner->assignRole(Role::findOrCreate('Owner','web'));

        $this->assertFalse(MessengerAccess::enabled());
        $this->assertNotContains('messenger.use', PermissionCatalog::activeKeys());
        foreach ([$staff,$owner] as $actor) {
            $this->assertFalse(MessengerAccess::allows($actor));
            $this->assertFalse($actor->hasPermission('messenger.use'));
            $this->actingAs($actor)->get(route('correspondence.index'))->assertOk()
                ->assertDontSee('<div id="erp-messenger"',false)
                ->assertDontSee('css/messenger.css',false)
                ->assertDontSee('data-em="launch"',false)
                ->assertDontSee('پیام‌رسان موقتاً در دسترس نیست');
            $this->get(route('profile.edit'))->assertOk()->assertSee('id="profile-photo"',false);

            $endpoints = [
                ['GET','messenger.sync',[]], ['GET','messenger.people',[]],
                ['POST','messenger.send',[$staff->id]], ['POST','messenger.read',[$staff->id]],
                ['POST','messenger.edit',[1]], ['POST','messenger.delete',[1]],
                ['POST','messenger.forward',[1]], ['POST','messenger.pin',[1]],
                ['POST','messenger.conversation.delete',[$staff->id]],
                ['POST','messenger.groups.create',[]], ['GET','messenger.groups.info',[1]],
                ['POST','messenger.groups.manage',[1]], ['POST','messenger.groups.image.update',[1]],
                ['GET','messenger.groups.image',[1]], ['GET','messenger.image',[1]],
                ['GET','messenger.profile',[]], ['POST','messenger.profile.update',[]],
                ['GET','messenger.profile.image',[$actor->id]],
            ];
            foreach ($endpoints as [$method,$name,$params]) {
                $this->json($method,route($name,$params))->assertForbidden();
            }
        }
        $this->assertDatabaseCount('messenger_messages',0);
        $this->assertDatabaseCount('messenger_groups',0);
    }

    public function test_retired_chat_notifications_are_hidden_without_deleting_history_or_affecting_letters(): void
    {
        $sender = $this->person();
        $reader = $this->person();

        // Explicit opt-in is only for generating genuine historical fixtures in this test.
        config(['messenger.enabled'=>true]);
        $messageId = $this->actingAs($sender)->postJson(route('messenger.send',$reader), [
            'client_id'=>(string) Str::uuid(), 'body'=>'Historical private chat',
        ])->assertCreated()->json('message.id');
        $chat = SystemNotification::where('type','messenger')->sole();
        config(['messenger.enabled'=>false]);

        $this->post('/correspondence', [
            'submission_key'=>(string) Str::uuid(), 'intent'=>'send',
            'subject'=>'Official letter','body'=>'Still available','priority'=>'normal','to'=>[$reader->id],
        ])->assertRedirect();
        $letter = Letter::sole();
        $notice = SystemNotification::where('type','correspondence')->sole();
        $ordinary = app(NotificationService::class)->notifyUser($reader,['title'=>'Ordinary ERP alert']);

        $this->actingAs($reader)->getJson(route('notifications.unread-count'))
            ->assertOk()->assertJsonPath('count',2)->assertJsonPath('correspondence_count',1);
        $this->getJson(route('notifications.latest',['filter'=>'all']))->assertOk()
            ->assertJsonPath('total',2)->assertJsonMissing(['id'=>$chat->id])
            ->assertJsonFragment(['id'=>$notice->id])->assertJsonFragment(['id'=>$ordinary->id]);
        $this->get(route('notifications.open',$chat))->assertForbidden();
        $this->postJson(route('notifications.read',$chat))->assertForbidden();
        $this->postJson(route('notifications.read-all'))->assertOk()->assertJsonPath('count',0);
        $this->assertDatabaseMissing('notification_reads',['notification_id'=>$chat->id,'user_id'=>$reader->id]);
        $this->get(route('correspondence.show',$letter))->assertOk()->assertSee('Official letter');
        $this->getJson(route('notifications.unread-count'))->assertJsonPath('correspondence_count',0);
        $this->assertDatabaseHas('messenger_messages',['id'=>$messageId,'body'=>'Historical private chat','read_at'=>null]);
        $this->assertDatabaseHas('notifications',['id'=>$chat->id,'type'=>'messenger']);
    }

    public function test_profile_photo_remains_independent_of_disabled_chat(): void
    {
        $user = $this->person();
        $other = $this->person();
        config(['filesystems.disks.messenger_s3.bucket'=>'profile-test','filesystems.disks.arvan.bucket'=>'public-test']);
        Storage::fake('messenger_s3');
        $this->actingAs($user)->get(route('profile.edit'))->assertOk()
            ->assertSee(route('profile.photo.update'),false);
        $this->post(route('profile.photo.update'), [
            'image'=>UploadedFile::fake()->image('photo.png',32,32), 'user_id'=>$other->id,
        ])->assertRedirect(route('profile.edit').'#profile-photo');
        $profile = MessengerProfile::findOrFail($user->id);
        $this->assertNull(MessengerProfile::find($other->id));
        Storage::disk('messenger_s3')->assertExists($profile->image_key);
        $this->get(route('profile.photo.image',$user->id))->assertOk();
        $this->actingAs($other)->get(route('profile.photo.image',$user->id))->assertForbidden();
        $this->actingAs($user)->post(route('profile.photo.update'),['remove_image'=>true])
            ->assertRedirect(route('profile.edit').'#profile-photo');
        $this->assertNull($profile->fresh()->image_key);
        Storage::disk('messenger_s3')->assertMissing($profile->image_key);
    }

    public function test_account_photo_uses_its_private_profile_disk_without_a_bucket(): void
    {
        config(['filesystems.disks.messenger_s3.bucket' => null]);
        Storage::fake('profile_photos');
        $user = $this->person();
        $other = $this->person();
        $this->actingAs($user)->post(route('profile.photo.update'), ['image' => UploadedFile::fake()->image('photo.png', 32, 32)])
            ->assertRedirect(route('profile.edit').'#profile-photo');

        $profile = MessengerProfile::findOrFail($user->id);
        $this->assertStringStartsWith('profiles/', $profile->image_key);
        Storage::disk('profile_photos')->assertExists($profile->image_key);
        $this->get(route('profile.photo.image', $user->id))->assertOk()->assertHeader('Cross-Origin-Resource-Policy', 'same-origin');
        $this->actingAs($other)->get(route('profile.photo.image', $user->id))->assertForbidden();
        $this->actingAs($user)->post(route('profile.photo.update'), ['remove_image' => true])->assertRedirect();
        Storage::disk('profile_photos')->assertMissing($profile->image_key);
    }
}
