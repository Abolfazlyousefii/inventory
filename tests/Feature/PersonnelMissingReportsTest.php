<?php

namespace Tests\Feature;

use App\Models\{AccessPermission, PersonnelEntry, User};
use App\Services\Personnel\MissingWorkReports;
use App\Support\PermissionCatalog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class PersonnelMissingReportsTest extends TestCase
{
    use RefreshDatabase;

    private function person(string $name, ?User $manager = null, array $fields = [], array $permissions = ['personnel.reports.use']): User
    {
        $user = User::factory()->create($fields + ['name' => $name, 'manager_id' => $manager?->id, 'is_active' => true, 'can_access_erp' => true, 'show_in_organization_chart' => true]);
        foreach ($permissions as $key) $user->permissions()->attach(AccessPermission::where('key', $key)->value('id'));
        return $user;
    }

    protected function setUp(): void
    {
        parent::setUp();
        PermissionCatalog::syncToDatabase();
        $this->travelTo(now()->setDate(2026, 11, 28)->setTime(10, 0));
    }

    private function entry(User $user, array $fields): void
    {
        PersonnelEntry::create($fields + ['user_id' => $user->id, 'kind' => 'report', 'status' => 'submitted', 'submission_key' => (string) Str::uuid()]);
    }

    public function test_previous_day_uses_all_descendants_but_never_an_unrelated_branch(): void
    {
        $boss = $this->person('اجرایی', null, [], ['personnel.reports.review']);
        $manager = $this->person('مدیر داخلی', $boss, [], ['personnel.reports.use', 'personnel.reports.review']);
        $lead = $this->person('یوسفی', $manager, [], ['personnel.reports.use', 'personnel.reports.review']);
        $staff = $this->person('علیزاده', $lead);
        $this->person('شاخه دیگر');
        $service = app(MissingWorkReports::class);
        $this->assertEqualsCanonicalizing([$manager->id, $lead->id, $staff->id], $service->forManager($boss, today()->subDay())['missing']->pluck('id')->all());
        $this->assertSame([$staff->id], $service->forManager($lead, today()->subDay())['missing']->pluck('id')->all());
        $this->actingAs($boss)->get('/personnel/reports')->assertOk()->assertViewHas('reportMissing', fn ($data) => $data['date']->toDateString() === '2026-11-27')->assertSee('data-hr-report-missing', false)->assertSee('علیزاده');
    }

    public function test_submitted_time_boundaries_drafts_leave_and_ineligible_accounts(): void
    {
        $boss = $this->person('مدیر', null, [], ['personnel.reports.review']);
        $cancelled = $this->person('لغوشده', $boss);
        $draft = $this->person('پیش نویس', $boss); $today = $this->person('ارسال امروز', $boss);
        $sent = $this->person('ارسال دیروز', $boss); $read = $this->person('بررسی شده', $boss);
        $leave = $this->person('مرخصی روزانه', $boss); $hourly = $this->person('مرخصی ساعتی', $boss);
        $mission = $this->person('ماموریت', $boss); $pending = $this->person('مرخصی در انتظار', $boss);
        $this->person('غیرفعال', $boss, ['is_active' => false]);
        $this->person('خارج چارت', $boss, ['show_in_organization_chart' => false]);
        $this->person('ورود بسته', $boss, ['can_access_erp' => false]);
        $this->person('بدون تکلیف', $boss, [], []);
        $this->entry($draft, ['status' => 'draft', 'submitted_at' => null]);
        $this->entry($cancelled, ['status' => 'cancelled', 'submitted_at' => today()->subDay()]);
        $this->entry($today, ['submitted_at' => today()]);
        $this->entry($sent, ['submitted_at' => today()->subDay()]);
        $this->entry($sent, ['status' => 'read', 'submitted_at' => today()->subDay()->addHour()]);
        $this->entry($read, ['status' => 'needs_revision', 'submitted_at' => today()->subSecond()]);
        foreach ([[$leave,'روزانه','استحقاقی','approved'],[$hourly,'ساعتی','اضطراری','approved'],[$mission,'روزانه','ماموریت','approved'],[$pending,'روزانه','استحقاقی','pending']] as [$u,$unit,$type,$status]) {
            $this->entry($u, ['kind' => 'leave', 'status' => $status, 'start_date' => today()->subDays(2), 'end_date' => today(), 'payload' => ['leave_unit' => $unit, 'leave_type' => $type]]);
        }
        $result = app(MissingWorkReports::class)->forManager($boss, today()->subDay());
        $this->assertEqualsCanonicalizing([$draft->id,$today->id,$hourly->id,$mission->id,$pending->id,$cancelled->id], $result['missing']->pluck('id')->all());
        $this->assertSame([$leave->id], $result['on_leave']->pluck('id')->all());
        $this->assertSame(2, $result['submitted_count']);
    }

    public function test_permission_legacy_date_ignored_ajax_refresh_and_cycles(): void
    {
        $boss = $this->person('مدیر', null, [], ['personnel.reports.review']);
        $staff = $this->person('نیرو', $boss);
        $this->assertNull(app(MissingWorkReports::class)->forManager($staff, today()->subDay()));
        $boss->update(['manager_id' => $staff->id]);
        $this->assertSame([$staff->id], app(MissingWorkReports::class)->forManager($boss, today()->subDay())['missing']->pluck('id')->all());
        $this->actingAs($boss);
        foreach (['invalid', \App\Services\Personnel\PersonnelDates::display(today()->subDays(2)), \App\Services\Personnel\PersonnelDates::display(today())] as $oldDate) {
            $this->get('/personnel/reports?report_day='.$oldDate, ['X-Requested-With' => 'XMLHttpRequest'])->assertOk()
                ->assertViewHas('reportMissing', fn ($data) => $data['date']->isSameDay(today()->subDay()))
                ->assertSee('data-hr-report-missing', false)->assertSee('hrEntryList')
                ->assertSee('گزارش‌های ارسال‌نشده روز قبل')->assertDontSee('name="report_day"', false);
        }
        $this->actingAs($staff)->get('/personnel/reports')->assertOk()->assertDontSee('data-hr-report-missing', false);
    }

    public function test_responsive_card_escapes_names_and_refreshes_after_submission(): void
    {
        $boss = $this->person('مدیر اجرایی', null, [], ['personnel.reports.use', 'personnel.reports.review']);
        $lead = $this->person('ابوالفضل یوسفی', $boss, [], ['personnel.reports.use', 'personnel.reports.review']);
        $staff = $this->person('امیرحسین علیزاده', $lead);
        for ($i = 1; $i <= 6; $i++) $this->person('همکار آزمایشی '.$i, $lead);
        $this->person('<script>alert(1)</script>', $lead);
        $response = $this->actingAs($boss)->get('/personnel/reports')->assertOk()->assertSee('&lt;script&gt;alert(1)&lt;/script&gt;', false)->assertDontSee('<script>alert(1)</script>', false);
        if ($directory = getenv('HR_MISSING_FIXTURES')) {
            if (! is_dir($directory)) mkdir($directory, 0700, true);
            file_put_contents($directory.'/reports.html', $response->getContent());
            file_put_contents($directory.'/results.html', $this->get('/personnel/reports', ['X-Requested-With' => 'XMLHttpRequest'])->getContent());
        }
        $this->entry($staff, ['submitted_at' => today()->subDay()->setTime(16, 0)]);
        $this->get('/personnel/reports', ['X-Requested-With' => 'XMLHttpRequest'])->assertOk()->assertViewHas('reportMissing', fn ($data) => ! $data['missing']->contains('id', $staff->id) && $data['submitted_count'] === 1);
    }

    public function test_compact_list_preserves_order_and_duplicate_names_and_handles_counts(): void
    {
        $boss = $this->person('مدیر', null, [], ['personnel.reports.use', 'personnel.reports.review']);
        $this->actingAs($boss)->get('/personnel/reports')->assertOk()->assertDontSee('data-hr-report-missing', false);

        $first = $this->person('آزمایشی الف', $boss);
        $second = $this->person('آزمایشی الف', $boss);
        $long = $this->person(trim(str_repeat('نام‌طولانی ', 12)), $boss);
        $response = $this->get('/personnel/reports')->assertOk()->assertSee('مشاهده همه (3 نفر)');
        $this->assertCompactNames($response->getContent(), 2, 1, app(MissingWorkReports::class)->forManager($boss, today()->subDay())['missing']->pluck('name')->all());

        $this->entry($long, ['submitted_at' => today()->subDay()]);
        $response = $this->get('/personnel/reports')->assertOk()->assertDontSee('class="hr-missing-details"', false);
        $this->assertCompactNames($response->getContent(), 2, 0, [$first->name, $second->name]);
        $this->entry($second, ['submitted_at' => today()->subDay()]);
        $this->assertCompactNames($this->get('/personnel/reports')->assertOk()->getContent(), 1, 0, [$first->name]);
        $this->entry($first, ['submitted_at' => today()->subDay()]);
        $response = $this->get('/personnel/reports')->assertOk()->assertSee('همه پرسنل موظف، گزارش روز قبل را ارسال کرده‌اند.');
        $this->assertCompactNames($response->getContent(), 0, 0, []);
        if ($directory = getenv('HR_MISSING_FIXTURES')) {
            if (! is_dir($directory)) mkdir($directory, 0700, true);
            file_put_contents($directory.'/zero.html', $response->getContent());
        }
    }

    private function assertCompactNames(string $html, int $previewCount, int $remainingCount, array $names): void
    {
        $dom = new \DOMDocument;
        $dom->loadHTML('<?xml encoding="UTF-8">'.$html, LIBXML_NOERROR | LIBXML_NOWARNING);
        $xpath = new \DOMXPath($dom);
        $base = '//*[@data-hr-report-missing]';
        $this->assertSame($previewCount, $xpath->query($base.'/ul/li')->length);
        $this->assertSame($remainingCount, $xpath->query($base.'/details/ul/li')->length);
        $actual = [];
        foreach ($xpath->query($base.'//ul/li') as $li) $actual[] = trim($li->textContent);
        $this->assertSame($names, $actual);
    }

    public function test_all_exempt_is_not_reported_as_all_submitted_and_no_date_controls(): void
    {
        $boss = $this->person('مدیر', null, [], ['personnel.reports.review']);
        $staff = $this->person('نیرو', $boss);
        $this->entry($staff, ['kind' => 'leave', 'status' => 'approved', 'start_date' => today()->subDays(2), 'end_date' => today()->subDay(), 'payload' => ['leave_unit' => 'روزانه', 'leave_type' => 'استحقاقی']]);
        $this->actingAs($boss)->get('/personnel/reports')->assertOk()
            ->assertSee('هیچ‌یک از پرسنل روز قبل موظف به ارسال گزارش نبوده‌اند.')
            ->assertDontSee('همه پرسنل موظف، گزارش روز قبل را ارسال کرده‌اند.')
            ->assertDontSee('تغییر تاریخ')->assertDontSee('name="report_day"', false);
        $response = $this->get('/personnel/reports?report_day=1405/09/01', ['X-Requested-With' => 'XMLHttpRequest'])->assertOk()
            ->assertSee('گزارش‌های ارسال‌نشده روز قبل')->assertDontSee('گزارش‌های ارسال‌نشده در تاریخ انتخابی');
        $dom = new \DOMDocument;
        $dom->loadHTML('<?xml encoding="UTF-8">'.$response->getContent(), LIBXML_NOERROR | LIBXML_NOWARNING);
        $xpath = new \DOMXPath($dom);
        $this->assertSame(0, $xpath->query('//*[@data-hr-report-missing]//time | //*[@data-hr-report-missing]//form')->length);
    }
}
