<?php

namespace Tests\Feature;

use App\Models\AccessPermission;
use App\Models\PersonnelEntry;
use App\Models\User;
use App\Services\Personnel\OrganizationHierarchy;
use App\Support\PermissionCatalog;
use DomainException;
use Illuminate\Console\Scheduling\CallbackEvent;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class DailyReportReminderTest extends TestCase
{
    use RefreshDatabase;

    private const COMMAND = 'reports:send-reminder';

    private const ENDPOINT = 'https://console.melipayamak.com/api/send/shared/test-token';

    private const REST_ENDPOINT = 'https://rest.payamak-panel.com/api/SendSMS/BaseServiceNumber';

    private ?int $managerId = null;

    private ?string $rejectedPhone = null;

    private ?User $lateAuthor = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(now('Asia/Tehran')->setDate(2026, 12, 28)->setTime(21, 0));
        config([
            'sms.default' => 'melipayamak',
            'services.melipayamak.token' => 'test-token',
            'report-reminders.pattern' => '533252',
            'report-reminders.excluded_user_ids' => [],
        ]);
        Http::fake([
            self::ENDPOINT => function (Request $request) {
                if ($this->lateAuthor) {
                    $this->entry($this->lateAuthor, ['submitted_at' => now()]);
                    $this->lateAuthor = null;
                }

                return Http::response(['recId' => $request['to'] === $this->rejectedPhone ? 0 : 123456789]);
            },
            self::REST_ENDPOINT => Http::response(['RetStatus' => 1, 'Value' => '123456789']),
        ]);

        PermissionCatalog::syncToDatabase();
        foreach (['executive_manager', 'internal_manager', 'supervisor'] as $level) {
            $this->managerId = $this->person(['organization_level' => $level], 'review')->id;
        }
    }

    public function test_schedule_is_in_process_and_due_only_at_2100_tehran(): void
    {
        $event = collect(app(Schedule::class)->events())->sole(
            fn ($event) => $event->description === 'personnel-daily-report-sms'
        );
        $this->assertInstanceOf(CallbackEvent::class, $event);
        $this->assertSame('0 21 * * *', $event->expression);
        $this->assertSame('Asia/Tehran', $event->timezone);
        $this->assertTrue($event->withoutOverlapping);
        $this->person();
        $this->assertTrue($event->isDue(app()));
        // Run only this callback. Other INV schedules have unrelated external integrations.
        $this->assertTrue($event->run(app()));
        Http::assertSentCount(1);
        $this->travelTo(now()->addMinute());
        $this->assertFalse($event->isDue(app()));
        $this->person();
        $this->artisan(self::COMMAND)->assertSuccessful();
        Http::assertSentCount(1);
    }

    private function person(array $fields = [], ?string $access = 'use'): User
    {
        $user = User::factory()->create($fields + [
            'manager_id' => $this->managerId, 'organization_level' => 'staff',
            'is_active' => true, 'can_access_erp' => true, 'show_in_organization_chart' => true,
        ]);
        if ($access !== null) {
            $user->permissions()->attach(AccessPermission::where('key', 'personnel.reports.'.$access)->value('id'));
        }

        return $user;
    }

    private function entry(User $author, array $fields): void
    {
        PersonnelEntry::create($fields + [
            'user_id' => $author->id, 'submission_key' => (string) Str::uuid(),
            'kind' => 'report', 'status' => 'submitted', 'submitted_at' => today(),
        ]);
    }

    public function test_preview_does_not_consume_a_send_and_normalized_phone_only_receives_one_sms_per_day(): void
    {
        $recipient = $this->person(['name' => 'علی رضایی', 'phone' => '+۹۸۹۱۲۱۲۳۴۵۶۷']);
        $this->person(['name' => 'علی رضایی', 'phone' => '00989121234567']);

        $this->artisan(self::COMMAND, ['--dry-run' => true])
            ->expectsOutput('Eligible INV user IDs (1): '.$recipient->id)->assertSuccessful();
        Http::assertNothingSent();
        $this->artisan(self::COMMAND)->assertSuccessful();
        $this->artisan(self::COMMAND)->assertSuccessful();
        Http::assertSentCount(1);
        Http::assertSent(fn (Request $request) => $request->url() === self::ENDPOINT
            && $request->data() === ['bodyId' => 533252, 'to' => '09121234567', 'args' => ['علی رضایی']]);

        $this->travelTo(now()->addDay());
        $this->artisan(self::COMMAND)->assertSuccessful();
        Http::assertSentCount(2);
    }

    public function test_today_uses_submission_time_and_the_personnel_leave_rules(): void
    {
        foreach (['submitted', 'read', 'needs_revision'] as $status) {
            $this->entry($this->person(), ['status' => $status, 'submitted_at' => today()]);
        }
        $this->entry($this->person(['phone' => '09120000001']), ['submitted_at' => today()->subSecond()]);
        $this->entry($this->person(['phone' => '09120000002']), ['status' => 'draft', 'submitted_at' => null]);
        $this->entry($this->person(['phone' => '09120000003']), ['status' => 'cancelled']);
        foreach ([
            ['09120000004', 'approved', 'ساعتی', 'استحقاقی'],
            ['09120000005', 'approved', 'روزانه', 'ماموریت'],
            ['09120000006', 'pending', 'روزانه', 'استحقاقی'],
            ['09120000007', 'approved', 'روزانه', 'استحقاقی'],
        ] as [$phone, $status, $unit, $type]) {
            $this->entry($this->person(['phone' => $phone]), [
                'kind' => 'leave', 'status' => $status, 'start_date' => today()->subDay(), 'end_date' => today(),
                'payload' => ['leave_unit' => $unit, 'leave_type' => $type],
            ]);
        }

        $this->artisan(self::COMMAND)->assertSuccessful();
        $this->assertEqualsCanonicalizing(
            ['09120000001', '09120000002', '09120000003', '09120000004', '09120000005', '09120000006'],
            Http::recorded()->map(fn ($pair) => $pair[0]['to'])->all()
        );
    }

    public function test_access_and_exclusions_distinguish_legacy_ids_from_local_ids(): void
    {
        $eligible = $this->person(['phone' => '09120000001']);
        $local = $this->person();
        config([
            'report-reminders.excluded_crm_ids' => [(string) $eligible->id, '17', '43'],
            'report-reminders.excluded_user_ids' => [(string) $local->id],
        ]);
        $this->person(['crm_user_id' => '17']);
        $this->person(['external_crm_id' => 43]);
        $this->person(['is_active' => false]);
        $this->person(['can_access_erp' => false]);
        $this->person(['show_in_organization_chart' => false]);
        $this->person(['phone' => '123']);
        $this->person([], null);
        $this->person([], 'review');

        $this->artisan(self::COMMAND)->assertSuccessful();
        Http::assertSentCount(1);
        Http::assertSent(fn (Request $request) => $request['to'] === $eligible->phone);
    }

    public function test_early_run_log_driver_and_invalid_pattern_do_not_send_or_consume_the_reminder(): void
    {
        $this->person();
        $this->travelTo(today()->setTime(20, 59, 59));
        $this->artisan(self::COMMAND)->assertSuccessful();
        $this->travelTo(today()->setTime(21, 0));
        config(['sms.default' => 'log']);
        $this->artisan(self::COMMAND)->assertSuccessful();
        config(['sms.default' => 'melipayamak', 'report-reminders.pattern' => '']);
        $this->artisan(self::COMMAND)->assertSuccessful();
        config(['report-reminders.pattern' => 'invalid']);
        $this->artisan(self::COMMAND)->assertFailed();
        Http::assertNothingSent();

        config(['report-reminders.pattern' => '533252']);
        $this->artisan(self::COMMAND)->assertSuccessful();
        Http::assertSentCount(1);
    }

    public function test_reminders_include_staff_reporting_directly_to_an_executive_or_without_a_manager(): void
    {
        $executive = User::where('organization_level', 'executive_manager')->sole();
        $direct = $this->person(['manager_id' => $executive->id, 'phone' => '09120000001']);
        $unassigned = $this->person(['manager_id' => null, 'phone' => '09120000002']);

        // The ordinary submission workflow still requires an internal manager.
        $this->assertThrows(fn () => app(OrganizationHierarchy::class)->workflowChain($direct), DomainException::class);
        $this->artisan(self::COMMAND, ['--dry-run' => true])
            ->expectsOutput('Eligible INV user IDs (2): '.$direct->id.', '.$unassigned->id)->assertSuccessful();
        Http::assertNothingSent();

        $this->artisan(self::COMMAND)->assertSuccessful();
        Http::assertSentCount(2);
        foreach ([$direct, $unassigned] as $author) {
            Http::assertSent(fn (Request $request) => $request->url() === self::ENDPOINT && $request['to'] === $author->phone);
        }
    }

    public function test_role_based_report_access_is_enough_even_if_the_manager_loses_review_access(): void
    {
        $role = Role::findOrCreate('Local team', 'web');
        $role->givePermissionTo(Permission::where('key', 'personnel.reports.use')->firstOrFail());
        $author = $this->person(['phone' => '09120000001'], null);
        $author->assignRole($role);
        User::findOrFail($this->managerId)->permissions()->detach();
        $this->travelTo(today()->setTime(12, 0));
        $this->artisan(self::COMMAND, ['--dry-run' => true])
            ->expectsOutput('Eligible INV user IDs (1): '.$author->id)->assertSuccessful();
        Http::assertNothingSent();

        $this->travelTo(today()->setTime(21, 0));
        $this->artisan(self::COMMAND)->assertSuccessful();
        Http::assertSentCount(1);
        Http::assertSent(fn (Request $request) => $request['to'] === $author->phone);
    }

    public function test_a_rejected_recipient_does_not_prevent_the_next_send(): void
    {
        $this->rejectedPhone = '09120000001';
        $this->person(['phone' => $this->rejectedPhone]);
        $this->person(['phone' => '09120000002']);

        $this->artisan(self::COMMAND)->assertFailed();
        $this->artisan(self::COMMAND)->assertSuccessful();
        Http::assertSentCount(2);
        Http::assertSent(fn (Request $request) => $request['to'] === '09120000002');
    }

    public function test_a_report_entered_while_sending_prevents_the_later_sms(): void
    {
        $this->person(['phone' => '09120000001']);
        $this->lateAuthor = $this->person(['phone' => '09120000002']);

        $this->artisan(self::COMMAND)->assertSuccessful();
        Http::assertSentCount(1);
        Http::assertSent(fn (Request $request) => $request['to'] === '09120000001');
    }

    public function test_inv_rest_credentials_use_one_name_parameter_and_a_separate_pattern(): void
    {
        config([
            'services.melipayamak.token' => '',
            'services.melipayamak.username' => 'test-user',
            'services.melipayamak.password' => 'test-password',
            'services.melipayamak.body_id' => '111111',
            'report-reminders.pattern' => '654321',
        ]);
        $this->person(['phone' => '09120000001', 'name' => "علی;\nرضایی"]);

        $this->artisan(self::COMMAND)->assertSuccessful();
        Http::assertSentCount(1);
        Http::assertSent(fn (Request $request) => $request->url() === self::REST_ENDPOINT
            && $request['bodyId'] === '654321' && $request['to'] === '09120000001'
            && $request['text'] === 'علی رضایی');
    }
}
