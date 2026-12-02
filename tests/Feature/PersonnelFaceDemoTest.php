<?php
namespace Tests\Feature;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\{Http,Storage};
use Illuminate\Http\UploadedFile;
use Spatie\Permission\Models\Role;
use Tests\TestCase;
class PersonnelFaceDemoTest extends TestCase {
 use RefreshDatabase;
 private function admin(): User {$u=User::factory()->create(['is_active'=>true,'can_access_erp'=>true]);$u->assignRole(Role::findOrCreate('Admin','web'));return $u;}
 private function image(): string {return 'data:image/png;base64,'.base64_encode(UploadedFile::fake()->image('face.png',320,320)->getContent());}
 private function challenge(string $purpose): string {$this->withSession(['_token'=>'face-demo-test-token']);return $this->getJson('/personnel/attendance-demo/challenge?purpose='.$purpose)->assertOk()->json('nonce');}
 private function setupFace(): void {Storage::fake('local');config(['attendance_face.url'=>'http://127.0.0.1:8012','attendance_face.key'=>'test-key']);$this->actingAs($this->admin());Http::preventStrayRequests();}
 public function test_non_admin_cannot_enroll_verify_or_request_challenge():void {$this->actingAs(User::factory()->create());$this->getJson('/personnel/attendance-demo/challenge?purpose=enroll')->assertForbidden();$this->postJson('/personnel/attendance-demo/enroll',[])->assertForbidden();$this->postJson('/personnel/attendance-demo/verify',[])->assertForbidden();$this->deleteJson('/personnel/attendance-demo/reference')->assertForbidden();}
 public function test_enrollment_is_private_and_verification_is_one_time_and_fail_closed():void {$this->setupFace();$image=$this->image();Http::fake(['*/inspect'=>Http::response(['live'=>true,'faces'=>1]),'*/verify'=>Http::response(['live'=>true,'matched'=>true,'faces'=>1])]);
 $this->postJson('/personnel/attendance-demo/enroll',['nonce'=>$this->challenge('enroll'),'image'=>$image,'consent'=>true])->assertOk();$path='attendance-demo/'.auth()->id().'/reference.enc';Storage::disk('local')->assertExists($path);$this->assertStringNotContainsString(base64_decode(explode(',',$image)[1]),Storage::disk('local')->get($path));
 $nonce=$this->challenge('verify');$this->postJson('/personnel/attendance-demo/verify',['nonce'=>$nonce,'image'=>$image,'latitude'=>35.7,'longitude'=>51.4,'accuracy'=>20])->assertOk()->assertJsonPath('verified',true)->assertJsonPath('direction','in');
 $this->postJson('/personnel/attendance-demo/verify',['nonce'=>$nonce,'image'=>$image,'latitude'=>35.7,'longitude'=>51.4,'accuracy'=>20])->assertUnprocessable();
 Http::swap(new \Illuminate\Http\Client\Factory());Http::fake(['*/verify'=>Http::response(['live'=>true,'matched'=>false,'faces'=>1])]);$this->postJson('/personnel/attendance-demo/verify',['nonce'=>$this->challenge('verify'),'image'=>$image,'latitude'=>35.7,'longitude'=>51.4,'accuracy'=>20])->assertUnprocessable();$this->getJson('/personnel/attendance-demo/state')->assertJsonCount(1,'entries');
 $this->deleteJson('/personnel/attendance-demo/reference')->assertOk();Storage::disk('local')->assertMissing($path);$this->getJson('/personnel/attendance-demo/state')->assertJsonCount(0,'entries');}
 public function test_spoof_service_failure_and_disabled_service_never_enroll():void {$this->setupFace();Http::fake(['*/inspect'=>Http::response(['live'=>false,'faces'=>1])]);$this->postJson('/personnel/attendance-demo/enroll',['nonce'=>$this->challenge('enroll'),'image'=>$this->image(),'consent'=>true])->assertUnprocessable();Storage::disk('local')->assertMissing('attendance-demo/'.auth()->id().'/reference.enc');config(['attendance_face.url'=>null]);$this->postJson('/personnel/attendance-demo/enroll',['nonce'=>$this->challenge('enroll'),'image'=>$this->image(),'consent'=>true])->assertStatus(503);}
}
