<?php
namespace Tests\Feature;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;
class PersonnelAttendanceDemoTest extends TestCase {
    use RefreshDatabase;
    public function test_demo_and_clock_require_active_administrator(): void {
        $this->get('/personnel/attendance-demo')->assertRedirect('/login');
        $u=User::factory()->create(['is_active'=>true,'can_access_erp'=>true]);
        $this->actingAs($u)->get('/personnel/attendance-demo')->assertForbidden();
        $this->getJson('/personnel/attendance-demo/clock')->assertForbidden();
        $u->assignRole(Role::findOrCreate('Admin','web'));
        $response=$this->get('/personnel/attendance-demo')->assertOk()->assertSee('تطبیق چهره و تشخیص زنده‌بودن فعال نیست');
        if (getenv('ATTENDANCE_DEMO_FIXTURE')) file_put_contents(getenv('ATTENDANCE_DEMO_FIXTURE'), $response->getContent());
        $this->getJson('/personnel/attendance-demo/clock')->assertOk()->assertJsonStructure(['time']);
        $u->update(['is_active'=>false]);
        $this->get('/personnel/attendance-demo')->assertRedirect('/login');
    }
}
