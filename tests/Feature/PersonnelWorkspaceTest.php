<?php

namespace Tests\Feature;

use App\Models\User;
use App\Support\PermissionCatalog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class PersonnelWorkspaceTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        PermissionCatalog::syncToDatabase();
        $user=User::factory()->create();$user->assignRole(Role::findOrCreate('Admin','web'));
        return $user;
    }

    public function test_inactive_people_are_hidden_by_default_without_hiding_their_active_team(): void
    {
        $admin=$this->admin();
        $manager=User::factory()->create(['name'=>'مدیر غیرفعال نمونه','is_active'=>false]);
        $staff=User::factory()->create(['name'=>'نیروی فعال نمونه','manager_id'=>$manager->id,'is_active'=>true,'can_access_erp'=>true]);
        User::factory()->create(['name'=>'ورود بسته نمونه','is_active'=>true,'can_access_erp'=>false]);
        $headers=['X-Requested-With'=>'XMLHttpRequest'];
        $this->actingAs($admin)->get('/users',$headers)->assertOk()->assertSee('نیروی فعال نمونه')->assertDontSee('مدیر غیرفعال نمونه')->assertDontSee('ورود بسته نمونه');
        $this->get('/users?show_inactive=1',$headers)->assertOk()->assertSee('مدیر غیرفعال نمونه')->assertSee('ورود بسته نمونه')->assertSee('نیروی فعال نمونه');
        $this->get('/users?q=نیروی',$headers)->assertOk()->assertSee('نیروی فعال نمونه')->assertDontSee('مدیر غیرفعال نمونه');
        $this->assertSame($manager->id,$staff->fresh()->manager_id);
    }

    public function test_archived_accounts_are_not_listed_even_in_inactive_results_and_their_staff_remain_visible(): void
    {
        $this->actingAs($this->admin());
        $archived = User::factory()->create(['name'=>'مدیر بایگانی شده', 'is_active'=>false, 'can_access_erp'=>false]);
        $outside = User::factory()->create(['name'=>'حساب قدیمی خارج چارت', 'is_active'=>false, 'can_access_erp'=>false, 'show_in_organization_chart'=>false]);
        $staff = User::factory()->create(['name'=>'نیروی فعال مدیر قبلی', 'manager_id'=>$archived->id]);
        $inactive = User::factory()->create(['name'=>'غیرفعال موقت', 'is_active'=>false]);
        config(['personnel.archived_user_ids'=>[$archived->id, $outside->id]]);

        $this->get('/users?show_inactive=1')->assertOk()->assertSee($staff->name)->assertSee($inactive->name)
            ->assertDontSee('مدیر بایگانی شده')->assertDontSee('data-staff-node="'.$archived->id.'"', false);
        $this->get('/users?directory_tab=accounts&status=inactive', ['X-Requested-With'=>'XMLHttpRequest'])
            ->assertOk()->assertDontSee('حساب قدیمی خارج چارت')->assertSee('data-account-count="0"', false);
        $this->getJson('/users?draw=1&length=25&start=0')->assertOk()
            ->assertJsonMissing(['id'=>$archived->id])->assertJsonMissing(['id'=>$outside->id])
            ->assertJsonFragment(['name'=>$staff->name])->assertJsonMissing(['manager_name'=>'مدیر بایگانی شده']);
        $this->get('/admin/permissions?user_id='.$archived->id)->assertOk()
            ->assertViewHas('requestedUserMissing', true)->assertDontSee('مدیر بایگانی شده')->assertDontSee('حساب قدیمی خارج چارت');
        $this->get('/admin/permissions?panel=1&user_id='.$outside->id)->assertOk()->assertDontSee('data-staff-editor', false);
        $this->get('/admin/permissions?panel=1&user_id='.$staff->id)->assertOk()
            ->assertDontSee('مدیر بایگانی شده')->assertSee('value="unchanged"', false);
        $this->putJson(route('admin.personnel.organization.update', $staff), [
            'manager_id'=>'unchanged', 'department'=>'انبار',
            'organization_version'=>\App\Services\Personnel\OrganizationManagement::version($staff),
        ])->assertOk();
        $this->assertSame($archived->id, $staff->fresh()->manager_id);
    }

    public function test_archived_accounts_cannot_be_reactivated_or_edited_from_saved_links(): void
    {
        $this->actingAs($this->admin()->fresh());
        $target = User::factory()->create(['name'=>'نام ثبتی اولیه', 'is_active'=>false, 'can_access_erp'=>false]);
        config(['personnel.archived_user_ids'=>[$target->id]]);
        $this->putJson(route('admin.personnel.accounts.status', $target), [
            'is_active'=>1, 'account_version'=>\App\Services\Personnel\PersonnelAccounts::version($target),
        ])->assertNotFound();
        $this->putJson(route('admin.personnel.organization.update', $target), [
            'name'=>'تغییر غیرمجاز', 'organization_version'=>\App\Services\Personnel\OrganizationManagement::version($target),
        ])->assertNotFound();
        $this->putJson(route('admin.permissions.update', $target), [
            'user_id'=>$target->id, 'roles_changed'=>1, 'roles'=>['Admin'], 'direct_permissions_changed'=>0,
            'access_version'=>\App\Services\Personnel\PersonnelAccessSnapshot::version($target),
        ])->assertNotFound();
        $this->assertDatabaseHas('users', ['id'=>$target->id, 'name'=>'نام ثبتی اولیه', 'is_active'=>false, 'can_access_erp'=>false]);
        $this->assertFalse($target->fresh()->isAdministrator());
    }

    public function test_ajax_tree_retains_ancestors_and_every_member_of_a_legacy_cycle(): void
    {
        $admin=$this->admin();$manager=User::factory()->create(['name'=>'مدیر آزمایشی']);
        $staff=User::factory()->create(['name'=>'نیروی مورد جستجو','manager_id'=>$manager->id]);
        $a=User::factory()->create(['name'=>'چرخه اول']);$b=User::factory()->create(['name'=>'چرخه دوم','manager_id'=>$a->id]);$a->update(['manager_id'=>$b->id]);
        $this->actingAs($admin)->get('/users?q=نیروی',['X-Requested-With'=>'XMLHttpRequest'])->assertOk()->assertSee('مدیر آزمایشی')->assertSee('نیروی مورد جستجو')->assertDontSee('چرخه اول');
        $response=$this->get('/users',['X-Requested-With'=>'XMLHttpRequest'])->assertOk()->assertSee('چرخه اول')->assertSee('چرخه دوم');
        $this->assertSame(User::where('is_active',true)->where('can_access_erp',true)->count(),substr_count($response->getContent(),'data-staff-node='));
        $all=$this->get('/users?show_inactive=1',['X-Requested-With'=>'XMLHttpRequest'])->assertOk();
        $this->assertSame(User::count(),substr_count($all->getContent(),'data-staff-node='));
    }

    public function test_editor_is_a_scoped_partial_and_cannot_be_loaded_without_permission(): void
    {
        $admin=$this->admin();$target=User::factory()->create();
        $url='/admin/permissions?panel=1&user_id='.$target->id;
        $this->actingAs(User::factory()->create())->get($url)->assertForbidden();
        $this->actingAs($admin)->get($url)->assertOk()->assertSee('data-staff-editor',false)->assertSee('مدیر مستقیم')->assertSee('دسترسی‌ها')->assertDontSee('<html',false);
    }

    public function test_json_access_updates_preserve_unedited_permissions_and_reject_stale_snapshot(): void
    {
        $admin=$this->admin();$target=User::factory()->create();$role=Role::findOrCreate('Sales','web');
        $snapshot=\App\Services\Personnel\PersonnelAccessSnapshot::version($target);
        $data=['user_id'=>$target->id,'roles_changed'=>1,'roles_submitted'=>1,'roles'=>[$role->name],'direct_permissions_changed'=>0,'access_version'=>$snapshot];
        $url='/admin/permissions/'.$target->id;
        $this->actingAs($admin)->putJson($url,$data)->assertOk()->assertJsonPath('ok',true);
        $data['roles']=[];
        $this->putJson($url,$data)->assertUnprocessable()->assertJsonValidationErrors('access_version');
        $this->assertTrue($target->fresh()->hasRole($role));
    }

    public function test_people_viewers_cannot_open_editor_and_permission_managers_can_use_the_single_entry(): void
    {
        PermissionCatalog::syncToDatabase();
        $viewer=User::factory()->create();$editor=User::factory()->create();$target=User::factory()->create();
        $viewer->permissions()->attach(\App\Models\AccessPermission::where('key','page.users')->value('id'));
        $editor->permissions()->attach(\App\Models\AccessPermission::where('key','page.roles')->value('id'));
        $this->actingAs($viewer)->get('/users')->assertOk()->assertDontSee('data-edit-staff=',false);
        $this->get('/admin/permissions?panel=1&user_id='.$target->id)->assertForbidden();
        $this->actingAs($editor)->get('/users')->assertOk()->assertSee('data-edit-staff=',false);
    }
}
