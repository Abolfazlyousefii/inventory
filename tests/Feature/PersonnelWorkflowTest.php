<?php

namespace Tests\Feature;

use App\Http\Middleware\ProtectPersonnelCsrf;
use App\Models\AccessPermission;
use App\Models\PersonnelEntry;
use App\Models\User;
use App\Support\PageAccessCatalog;
use App\Support\PermissionCatalog;
use App\Http\Controllers\PersonnelWorkflowController;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Session\TokenMismatchException;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Morilog\Jalali\Jalalian;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class PersonnelWorkflowTest extends TestCase
{
    use RefreshDatabase;

    private function person(array $fields = [], array $permissions = []): User
    {
        PermissionCatalog::syncToDatabase();
        $user = User::factory()->create($fields + ['is_active' => true, 'can_access_erp' => true]);
        foreach ($permissions as $key) {
            $user->permissions()->attach(AccessPermission::where('key', $key)->value('id'));
        }

        return $user;
    }

    private function team(): array
    {
        $executive = $this->person(['department' => 'عملیات', 'organization_level' => 'executive_manager'], ['personnel.leaves.review', 'personnel.reports.review']);
        $internal = $this->person(['department' => 'عملیات', 'manager_id' => $executive->id, 'organization_level' => 'internal_manager'], ['personnel.leaves.review', 'personnel.reports.review']);
        $supervisor = $this->person(['department' => 'فروش', 'manager_id' => $internal->id, 'organization_level' => 'supervisor'], ['personnel.leaves.review', 'personnel.reports.review']);
        $staff = $this->person(['department' => 'فروش', 'manager_id' => $supervisor->id], ['personnel.leaves.use', 'personnel.reports.use']);
        $substitute = $this->person(['department' => 'فروش', 'manager_id' => $supervisor->id], ['personnel.leaves.use']);

        return [$staff, $substitute, $supervisor, $internal, $executive];
    }

    public function test_direct_manager_can_be_substitute_with_one_manager_approval(): void
    {
        [$staff,,$supervisor,$internal,$executive] = $this->team();
        $supervisor->permissions()->attach(AccessPermission::where('key', 'personnel.leaves.use')->value('id'));
        $this->actingAs($staff)->postJson('/personnel/leaves', $this->leave($supervisor))->assertCreated();
        $entry = PersonnelEntry::firstOrFail();
        $this->assertSame([$supervisor->id,$internal->id,$executive->id], $entry->steps()->pluck('approver_id')->all());
        $this->assertSame('supervisor', $entry->steps()->first()->stage);
        $this->actingAs($supervisor)->postJson('/personnel/leaves/'.$entry->id.'/decision', ['action'=>'approve','version'=>1])->assertOk();
        $this->assertSame($internal->id, $entry->steps()->where('status','pending')->value('approver_id'));
    }

    private function leave(User $substitute): array
    {
        return ['submission_key' => (string) Str::uuid(), 'leave_type' => 'استحقاقی', 'leave_unit' => 'روزانه', 'start_date' => Jalalian::fromCarbon(now()->addDays(4))->format('Y/m/d'), 'end_date' => Jalalian::fromCarbon(now()->addDays(4))->format('Y/m/d'), 'substitute_user_id' => $substitute->id, 'reason' => 'درخواست آزمایشی'];
    }

    public function test_daily_entitlement_notice_uses_two_calendar_days_not_48_hours(): void
    {
        [$staff, $substitute] = $this->team();
        $this->travelTo(\Carbon\Carbon::parse('2026-11-30 23:59:00', config('app.timezone')));
        $data = $this->leave($substitute);
        $date = Jalalian::fromCarbon(now()->addDays(2))->format('Y/m/d');
        $data['start_date'] = $data['end_date'] = $date;
        $this->actingAs($staff)->postJson('/personnel/leaves', $data)->assertCreated();
        $this->assertSame('2026-12-02', PersonnelEntry::firstOrFail()->start_date->toDateString());

        foreach ([0, 1] as $days) {
            $date = Jalalian::fromCarbon(now()->addDays($days))->format('Y/m/d');
            $data['submission_key'] = (string) Str::uuid();
            $data['start_date'] = $data['end_date'] = $date;
            $this->postJson('/personnel/leaves', $data)->assertUnprocessable()->assertJsonValidationErrors('start_date');
        }
        // After midnight the minimum date advances, even though only one minute passed.
        $this->travelTo(now()->addMinute());
        $data['submission_key'] = (string) Str::uuid();
        $data['start_date'] = $data['end_date'] = '1405/09/11';
        $this->postJson('/personnel/leaves', $data)->assertUnprocessable()->assertJsonValidationErrors('start_date');
    }

    public function test_leave_snapshots_route_and_only_current_approver_can_decide_once(): void
    {
        [$staff,$substitute,$supervisor,$internal,$executive] = $this->team();
        $data = $this->leave($substitute);
        $this->actingAs($staff)->postJson('/personnel/leaves', $data)->assertCreated();
        $entry = PersonnelEntry::firstOrFail();
        $this->assertSame([$substitute->id, $supervisor->id, $internal->id, $executive->id], $entry->steps()->pluck('approver_id')->all());
        $this->postJson('/personnel/leaves', $data)->assertOk();
        $this->assertSame(1, PersonnelEntry::count());
        $url = '/personnel/leaves/'.$entry->id.'/decision';
        $this->actingAs($supervisor)->postJson($url, ['action' => 'approve', 'version' => 1])->assertForbidden();
        $this->actingAs($substitute)->postJson($url, ['action' => 'approve', 'version' => 1])->assertOk();
        $this->postJson($url, ['action' => 'approve', 'version' => 1])->assertStatus(409);
        $staff->update(['manager_id' => $executive->id]);
        $this->actingAs($supervisor)->postJson($url, ['action' => 'approve', 'version' => 2])->assertOk();
        $this->actingAs($internal)->postJson($url, ['action' => 'approve', 'version' => 3])->assertOk();
        $this->actingAs($executive)->postJson($url, ['action' => 'approve', 'version' => 4])->assertOk();
        $this->assertSame('approved', $entry->fresh()->status);
        $this->assertSame(5, $entry->events()->count());
    }

    public function test_leave_rules_overlap_invalid_substitute_and_no_self_approval(): void
    {
        [$staff,$substitute] = $this->team();
        $data = $this->leave($substitute);
        $this->actingAs($staff)->postJson('/personnel/leaves', $data + ['ignored' => 'x'])->assertCreated();
        $data['submission_key'] = (string) Str::uuid();
        $this->postJson('/personnel/leaves', $data)->assertUnprocessable()->assertJsonValidationErrors('start_date');
        $data['substitute_user_id'] = $staff->id;
        $this->postJson('/personnel/leaves', $data)->assertUnprocessable()->assertJsonValidationErrors('substitute_user_id');
        $data['substitute_user_id'] = $substitute->id;
        $data['leave_type'] = 'اضطراری';
        $this->postJson('/personnel/leaves', $data)->assertUnprocessable()->assertJsonValidationErrors('leave_unit');
        $outsider = $this->person(['department' => 'انبار']);
        $data['substitute_user_id'] = $outsider->id;
        $data['leave_type'] = 'استحقاقی';
        $this->postJson('/personnel/leaves', $data)->assertUnprocessable()->assertJsonValidationErrors('substitute_user_id');
    }

    public function test_report_draft_submission_scope_private_attachment_feedback_and_revision(): void
    {
        Storage::fake('local');
        [$staff,,$supervisor,$internal,$executive] = $this->team();
        $outsider = $this->person([], ['personnel.reports.review']);
        $data = ['submission_key' => (string) Str::uuid(), 'title' => 'گزارش تست', 'description' => 'فعالیت روزانه', 'action' => 'draft', 'attachments' => [UploadedFile::fake()->create('report.pdf', 10, 'application/pdf')]];
        $this->actingAs($staff)->postJson('/personnel/reports', $data)->assertCreated();
        $entry = PersonnelEntry::firstOrFail();
        $attachment = $entry->attachments()->firstOrFail();
        $url = '/personnel/reports/'.$entry->id;
        $this->actingAs($supervisor)->getJson($url)->assertForbidden();
        $this->actingAs($staff)->putJson($url, ['version' => 1, 'title' => 'گزارش تست', 'description' => 'فعالیت روزانه', 'action' => 'submit'])->assertOk();
        $this->assertSame([$supervisor->id, $internal->id, $executive->id], $entry->steps()->pluck('approver_id')->all());
        $this->actingAs($executive)->getJson($url)->assertOk();
        $this->actingAs($outsider)->getJson($url)->assertForbidden();
        $fileUrl = '/personnel/attachments/'.$attachment->id;
        $this->get($fileUrl)->assertForbidden();
        $this->get('/personnel/reports?tab=team')->assertOk()->assertDontSee('گزارش تست');
        $this->actingAs($supervisor)->get($fileUrl)->assertOk();
        $this->postJson($url.'/feedback', ['version' => 2, 'action' => 'revision', 'body' => 'جزئیات را تکمیل کنید'])->assertOk();
        $this->actingAs($staff)->putJson($url, ['version' => 3, 'title' => 'گزارش تست', 'description' => 'فعالیت تکمیل شده', 'action' => 'submit'])->assertOk();
        $this->actingAs($internal)->postJson($url.'/feedback', ['version' => 4, 'action' => 'read', 'body' => 'بررسی شد', 'rating' => 4])->assertOk();
        $this->assertSame('read', $entry->fresh()->status);
        $this->assertSame(5, $entry->events()->count());
        Storage::disk('local')->assertExists($attachment->path);
    }

    public function test_access_is_not_granted_by_organizational_title_or_user_management_permission(): void
    {
        $user = $this->person(['organization_level' => 'executive_manager'], ['page.roles']);
        $this->actingAs($user)->get('/personnel/leaves')->assertForbidden();
        $this->get('/personnel/reports')->assertForbidden();
    }

    public function test_forms_render_and_substitute_inbox_does_not_reveal_other_requests(): void
    {
        [$staff,$substitute,,$internal] = $this->team();
        $this->actingAs($staff)->get('/personnel/leaves/create')->assertOk()->assertSee('جایگزین هم‌واحد');
        $this->get('/personnel/reports/create')->assertOk()->assertSee('ذخیره پیش‌نویس');
        $this->postJson('/personnel/leaves', $this->leave($substitute))->assertCreated();
        $entry = PersonnelEntry::firstOrFail();
        $this->actingAs($substitute)->get('/personnel/leaves?tab=team')->assertOk()->assertSee('استحقاقی روزانه');
        $this->get('/personnel/leaves/'.$entry->id)->assertOk()->assertSee('تأیید این مرحله');
        $this->get('/personnel/reports/'.$entry->id)->assertNotFound();
        $this->actingAs($internal)->get('/personnel/leaves?tab=team')->assertOk()->assertSee('استحقاقی روزانه');
    }

    public function test_emergency_quota_is_jalali_monthly_and_cancelled_requests_do_not_consume_it(): void
    {
        [$staff,$substitute] = $this->team();
        $data = $this->leave($substitute);
        $data['leave_type'] = 'اضطراری';
        $data['leave_unit'] = 'ساعتی';
        $data['start_time'] = '08:00';
        $data['end_time'] = '12:01';
        $this->actingAs($staff)->postJson('/personnel/leaves', $data)->assertUnprocessable()->assertJsonValidationErrors('end_time');
        $data['end_time'] = '12:00';
        foreach ([10, 11, 12] as $day) {
            $data['submission_key'] = (string) Str::uuid();
            $data['start_date'] = $data['end_date'] = '1405/10/'.$day;
            $this->postJson('/personnel/leaves', $data)->assertCreated();
        }
        $data['submission_key'] = (string) Str::uuid();
        $data['start_date'] = $data['end_date'] = '1405/10/13';
        $this->postJson('/personnel/leaves', $data)->assertUnprocessable()->assertJsonValidationErrors('leave_type');
        $entry = PersonnelEntry::firstOrFail();
        $this->postJson('/personnel/leaves/'.$entry->id.'/decision', ['version' => 1, 'action' => 'cancel'])->assertOk();
        $this->postJson('/personnel/leaves', $data)->assertCreated();
    }

    public function test_reports_reject_unchanged_revision_duplicate_daily_submit_and_unsafe_attachment(): void
    {
        Storage::fake('local');
        [$staff,,$supervisor] = $this->team();
        $data = ['submission_key' => (string) Str::uuid(), 'description' => 'گزارش اولیه', 'action' => 'submit'];
        $this->actingAs($staff)->postJson('/personnel/reports', $data)->assertCreated();
        $entry = PersonnelEntry::firstOrFail();
        $data['submission_key'] = (string) Str::uuid();
        $this->postJson('/personnel/reports', $data)->assertUnprocessable()->assertJsonValidationErrors('description');
        $data['action'] = 'draft';
        $data['attachments'] = [UploadedFile::fake()->create('bad.php', 1, 'application/x-php')];
        $this->postJson('/personnel/reports', $data)->assertUnprocessable()->assertJsonValidationErrors('attachments.0');
        $url = '/personnel/reports/'.$entry->id;
        $this->actingAs($supervisor)->postJson($url.'/feedback', ['version' => 1, 'action' => 'revision', 'body' => 'تکمیل شود'])->assertOk();
        $this->actingAs($staff)->putJson($url, ['version' => 2, 'description' => 'گزارش اولیه', 'action' => 'submit'])->assertUnprocessable();
        $this->putJson($url, ['version' => 2, 'description' => 'متن جدید', 'action' => 'draft'])->assertOk();
        $this->putJson($url, ['version' => 3, 'description' => 'متن جدید', 'action' => 'submit'])->assertOk();
        $this->assertSame(1, PersonnelEntry::count());
    }

    public function test_leave_rejection_requires_reason_and_missing_or_unprivileged_path_rolls_back(): void
    {
        [$staff,$substitute,$supervisor] = $this->team();
        $this->actingAs($staff)->postJson('/personnel/leaves', $this->leave($substitute))->assertCreated();
        $entry = PersonnelEntry::firstOrFail();
        $url = '/personnel/leaves/'.$entry->id.'/decision';
        $this->actingAs($substitute)->postJson($url, ['action' => 'reject', 'version' => 1])->assertUnprocessable();
        $this->assertSame('pending', $entry->steps()->first()->status);
        $this->postJson($url, ['action' => 'reject', 'version' => 1, 'body' => 'امکان جایگزینی ندارم'])->assertOk();
        $this->actingAs($staff)->get('/personnel/leaves')->assertOk()->assertSee('علت رد:')->assertSee('امکان جایگزینی ندارم');
        $this->assertSame('rejected', $entry->fresh()->status);
        $this->actingAs($supervisor)->postJson($url, ['action' => 'approve', 'version' => 2])->assertForbidden();
        $supervisor->permissions()->detach();
        $this->actingAs($staff)->postJson('/personnel/leaves', $this->leave($substitute))->assertUnprocessable()->assertJsonValidationErrors('organization');
        $this->assertSame(1, PersonnelEntry::count());
        $this->assertSame(4, $entry->steps()->count());
    }

    public function test_personnel_permissions_can_be_managed_through_roles_without_widening_team_scope(): void
    {
        $admin = $this->person();
        $admin->assignRole(Role::findOrCreate('Admin', 'web'));
        $role = Role::findOrCreate('PersonnelTest', 'web');
        $permission = AccessPermission::where('key', 'personnel.reports.review')->firstOrFail();
        $this->actingAs($admin)->get('/admin/roles/'.$role->id.'/edit')->assertOk()->assertSee('data-permission-key="personnel.reports.review"', false);
        $this->put('/admin/roles/'.$role->id, ['name' => $role->name, 'permissions' => [$permission->id]])->assertRedirect();
        $this->assertTrue($role->fresh()->permissions->contains('key', 'personnel.reports.review'));
    }

    public function test_leaves_and_reports_use_one_unit_manager_then_internal_and_executive(): void
    {
        [$staff,$substitute,$supervisor,$internal,$executive] = $this->team();
        $unitManager = $this->person(['manager_id' => $internal->id, 'organization_level' => 'department_manager'], ['personnel.leaves.review', 'personnel.reports.review']);
        $supervisor->update(['manager_id' => $unitManager->id]);
        $this->actingAs($staff)->postJson('/personnel/leaves', $this->leave($substitute))->assertCreated();
        $this->assertSame([$substitute->id, $supervisor->id, $internal->id, $executive->id], PersonnelEntry::where('kind', 'leave')->firstOrFail()->steps()->pluck('approver_id')->all());
        $this->postJson('/personnel/reports', ['submission_key' => (string) Str::uuid(), 'description' => 'گزارش زنجیره', 'action' => 'submit'])->assertCreated();
        $this->assertSame([$supervisor->id, $internal->id, $executive->id], PersonnelEntry::where('kind', 'report')->firstOrFail()->steps()->pluck('approver_id')->all());
        foreach (Route::getRoutes() as $route) {
            if ($route->getControllerClass() === PersonnelWorkflowController::class) {
                $this->assertContains($route->getName(), PageAccessCatalog::authenticatedRouteAllowlist());
            }
        }
    }

    public function test_personnel_csrf_protection_ignores_the_legacy_global_exemption(): void
    {
        $middleware = new class(app(), app('encrypter')) extends ProtectPersonnelCsrf
        {
            protected function runningUnitTests()
            {
                return false;
            }

            protected function addCookieToResponse($request, $response)
            {
                return $response;
            }
        };
        $session = app('session')->driver();
        $session->start();
        $session->regenerateToken();
        $request = Request::create('/personnel/reports', 'POST');
        $request->setLaravelSession($session);
        try {
            $middleware->handle($request, fn () => response('unsafe'));
            $this->fail('Missing token accepted');
        } catch (TokenMismatchException) {
            $this->assertTrue(true);
        }
        $request->request->set('_token', $session->token());
        $this->assertSame('safe', $middleware->handle($request, fn () => response('safe'))->getContent());
    }

    public function test_leave_exports_share_list_scope_filters_and_escape_spreadsheet_formulas(): void
    {
        [$staff,$substitute,$supervisor] = $this->team();
        $staff->update(['name' => '=FORMULA()']);
        $this->actingAs($staff)->postJson('/personnel/leaves', $this->leave($substitute))->assertCreated();
        $entry = PersonnelEntry::firstOrFail();
        $entry->update(['start_date' => '2026-12-22', 'end_date' => '2026-12-24', 'status' => 'approved', 'description' => '=HYPERLINK("bad")']);
        $outsider = $this->person([], ['personnel.leaves.use', 'personnel.leaves.review']);
        $other = PersonnelEntry::create(['kind' => 'leave', 'user_id' => $outsider->id, 'submission_key' => (string) Str::uuid(), 'title' => 'محرمانه خارج تیم', 'start_date' => '2026-12-22', 'end_date' => '2026-12-24', 'status' => 'approved', 'payload' => ['leave_type' => 'استحقاقی', 'leave_unit' => 'روزانه']]);
        $url = '/personnel/leaves/export?tab=team&status=approved&from=1405/10/02&to=1405/10/02';
        $csv = $this->actingAs($supervisor)->get($url)->assertOk()->assertDownload()->streamedContent();
        $this->assertStringContainsString("'=FORMULA()", $csv);
        $this->assertStringContainsString("'=HYPERLINK", $csv);
        $this->assertStringNotContainsString('محرمانه خارج تیم', $csv);
        $this->assertStringContainsString('1405/10/01', $csv);
        $this->get('/personnel/leaves/print?tab=team&status=approved&from=1405/10/02&to=1405/10/02')->assertOk()->assertSee('=FORMULA()')->assertDontSee('محرمانه خارج تیم')->assertSee('۱۴۰۵');
        $empty = $this->get('/personnel/leaves/export?tab=team&status=rejected')->assertOk()->streamedContent();
        $this->assertStringNotContainsString('FORMULA', $empty);
        $own = $this->actingAs($outsider)->get('/personnel/leaves/export?tab=team')->assertOk()->streamedContent();
        $this->assertStringNotContainsString('FORMULA', $own);
        $this->getJson('/personnel/leaves/export?from=1405/10/10&to=1405/10/01')->assertUnprocessable();
        $this->actingAs($this->person())->get('/personnel/leaves/export')->assertForbidden();
    }
    public function test_registration_forms_load_inside_the_list_workspace(): void
    {
        $user = $this->person([], ['personnel.leaves.use', 'personnel.reports.use']);
        foreach (['leaves', 'reports'] as $module) {
            $this->actingAs($user)->get('/personnel/'.$module)->assertOk()->assertSee('data-hr-compose', false)->assertSee('id="hrComposeDialog"', false);
            $this->get('/personnel/'.$module.'/create', ['X-Requested-With' => 'XMLHttpRequest'])
                ->assertOk()->assertSee('data-hr-save', false)->assertSee('name="submission_key"', false)
                ->assertDontSee('<html', false)->assertDontSee('id="hrDateDialog"', false);
        }
        $this->actingAs($this->person())->get('/personnel/leaves/create', ['X-Requested-With' => 'XMLHttpRequest'])->assertForbidden();
    }


    public function test_hourly_leave_is_emergency_only_and_medical_daily_requires_private_certificate(): void
    {
        Storage::fake('local');
        [$staff,$substitute] = $this->team();
        $data = $this->leave($substitute);
        foreach (['استحقاقی','استعلاجی'] as $type) {
            $this->actingAs($staff)->postJson('/personnel/leaves', array_replace($data,['leave_type'=>$type,'leave_unit'=>'ساعتی','start_time'=>'08:00','end_time'=>'09:00']))->assertUnprocessable()->assertJsonValidationErrors('leave_type');
        }
        $data['leave_type']='استعلاجی';
        $data['start_date']=$data['end_date']=Jalalian::fromCarbon(today())->format('Y/m/d');
        $this->postJson('/personnel/leaves',$data)->assertUnprocessable()->assertJsonValidationErrors('attachments');
        $data['attachments']=[UploadedFile::fake()->create('doctor.pdf',10,'application/pdf')];
        $this->postJson('/personnel/leaves',$data)->assertCreated();
        $entry=PersonnelEntry::firstOrFail();
        $this->assertSame('pending',$entry->status);
        Storage::disk('local')->assertExists($entry->attachments()->firstOrFail()->path);
        $this->actingAs($this->person([],['personnel.leaves.use']))->get('/personnel/attachments/'.$entry->attachments()->first()->id)->assertForbidden();
    }

    public function test_mission_requires_destination_subject_and_uses_the_same_approval_chain(): void
    {
        [$staff,$substitute,$supervisor,$internal,$executive]=$this->team();
        $data=array_replace($this->leave($substitute),['leave_type'=>'ماموریت','leave_unit'=>'ساعتی','start_time'=>'08:00','end_time'=>'10:00']);
        $this->actingAs($staff)->postJson('/personnel/leaves',$data)->assertUnprocessable()->assertJsonValidationErrors(['mission_destination','mission_subject']);
        $this->postJson('/personnel/leaves',$data+['mission_destination'=>'شعبه انبار','mission_subject'=>'تحویل کالا'])->assertCreated();
        $entry=PersonnelEntry::firstOrFail();
        $this->assertSame('شعبه انبار',$entry->payload['mission_destination']);
        $this->assertSame(120,$entry->payload['minutes']);
        $this->assertSame([$substitute->id,$supervisor->id,$internal->id,$executive->id],$entry->steps()->pluck('approver_id')->all());
    }

    public function test_current_approver_gets_inline_actions_in_list_and_notification_but_next_manager_does_not(): void
    {
        [$staff,$substitute,$supervisor]=$this->team();
        $this->actingAs($staff)->postJson('/personnel/leaves',$this->leave($substitute))->assertCreated();
        $entry=PersonnelEntry::firstOrFail();
        $notification=\App\Models\SystemNotification::create(['user_id'=>$substitute->id,'type'=>'personnel.workflow','title'=>'تأیید جایگزینی','message'=>'درخواست مرخصی','notifiable_type'=>PersonnelEntry::class,'notifiable_id'=>$entry->id]);
        $this->actingAs($substitute)->get('/personnel/leaves?tab=team')->assertOk()->assertSee('data-personnel-decision',false)->assertSee('رد با توضیح');
        $this->getJson('/notifications/latest')->assertOk()->assertJsonPath('items.0.decision.entry_id',$entry->id)->assertJsonPath('items.0.decision.version',1);
        $this->actingAs($supervisor)->get('/personnel/leaves?tab=team')->assertOk()->assertDontSee('data-personnel-decision',false);
        $this->actingAs($substitute)->postJson('/personnel/leaves/'.$entry->id.'/decision',['action'=>'approve','version'=>1])->assertOk();
        $this->getJson('/notifications/latest')->assertOk()->assertJsonPath('items.0.decision',null);
        $this->actingAs($supervisor)->get('/personnel/leaves?tab=team')->assertOk()->assertSee('data-personnel-decision',false);
    }

    public function test_leave_sidebar_badge_counts_unseen_current_approvals_and_opening_leave_page_marks_them_seen(): void
    {
        $this->withoutVite();
        [$staff, $substitute, $supervisor, $internal] = $this->team();

        $this->actingAs($staff)
            ->postJson('/personnel/leaves', $this->leave($substitute))
            ->assertCreated();

        $secondStaff = $this->person(
            ['department' => 'فروش', 'manager_id' => $supervisor->id],
            ['personnel.leaves.use']
        );
        $secondLeave = $this->leave($substitute);
        $secondDate = Jalalian::fromCarbon(now()->addDays(6))->format('Y/m/d');
        $secondLeave['start_date'] = $secondLeave['end_date'] = $secondDate;
        $this->actingAs($secondStaff)
            ->postJson('/personnel/leaves', $secondLeave)
            ->assertCreated();

        $entries = PersonnelEntry::where('kind', 'leave')->orderBy('id')->get();
        $this->assertCount(2, $entries);

        $sidebarBeforeView = $this->actingAs($substitute)
            ->get('/notifications')
            ->assertOk()
            ->assertSee('data-personnel-total-badge', false)
            ->assertSee('data-personnel-leave-badge', false)
            ->assertSee('data-count="2"', false)
            ->assertDontSee('sidebar-leave-icon', false)
            ->getContent();

        $this->assertStringContainsString('data-personnel-total-badge data-count="2"', $sidebarBeforeView);
        $this->assertStringContainsString('data-personnel-leave-badge data-count="2"', $sidebarBeforeView);

        $this->getJson(route('notifications.unread-count'))
            ->assertOk()
            ->assertJsonPath('unseen_leave_count', 2);

        // Visiting the leave workspace acknowledges the assigned inbox as a whole,
        // even when the user lands on "my leaves"; no row click or decision is required.
        $leavePage = $this->get('/personnel/leaves?tab=mine')
            ->assertOk()
            ->assertSee('data-personnel-leave-badge', false)
            ->getContent();

        $this->assertMatchesRegularExpression(
            '/<span\b(?=[^>]*data-personnel-leave-badge)(?=[^>]*data-count="0")(?=[^>]*\shidden(?:\s|>))[^>]*>/',
            $leavePage
        );

        foreach ($entries as $entry) {
            $step = $entry->steps()->where('approver_id', $substitute->id)->firstOrFail()->fresh();
            $this->assertNotNull($step->viewed_at);
            $this->assertSame('pending', $step->status);
            $this->assertSame('pending', $entry->fresh()->status);
        }

        $this->getJson(route('notifications.unread-count'))
            ->assertOk()
            ->assertJsonPath('unseen_leave_count', 0);

        // A newly active approval step is unseen for its new approver.
        $this->postJson('/personnel/leaves/'.$entries[0]->id.'/decision', ['action' => 'approve', 'version' => 1])
            ->assertOk();

        $this->actingAs($supervisor)
            ->getJson(route('notifications.unread-count'))
            ->assertOk()
            ->assertJsonPath('unseen_leave_count', 1);

        $this->get('/personnel/leaves?tab=team')->assertOk();

        $this->getJson(route('notifications.unread-count'))
            ->assertOk()
            ->assertJsonPath('unseen_leave_count', 0);

        $this->postJson('/personnel/leaves/'.$entries[0]->id.'/decision', ['action' => 'approve', 'version' => 2])
            ->assertOk();

        $this->actingAs($internal)
            ->getJson(route('notifications.unread-count'))
            ->assertOk()
            ->assertJsonPath('unseen_leave_count', 1);
    }

}
