<?php

namespace Tests\Feature;

use App\Models\AccessPermission;
use App\Models\PersonnelEntry;
use App\Models\User;
use App\Support\PermissionCatalog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

class PersonnelPaymentRequestTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        PermissionCatalog::syncToDatabase();
    }

    private function person(string $level, ?User $manager, array $actions): User
    {
        $person = User::factory()->create([
            'organization_level' => $level,
            'manager_id' => $manager?->id,
            'show_in_organization_chart' => true,
            'is_active' => true,
            'can_access_erp' => true,
        ]);
        $keys = array_map(fn (string $action) => 'personnel.payment-requests.'.$action, $actions);
        $person->permissions()->attach(AccessPermission::whereIn('key', $keys)->pluck('id'));

        return $person;
    }

    private function requestData(): array
    {
        return [
            'submission_key' => (string) Str::uuid(),
            'amount_toman' => '۲٬۵۰۰٬۰۰۰',
            'payment_date' => '۱۴۰۵/۰۹/۲۲',
            'description' => 'خرید ملزومات انبار',
            'beneficiary' => 'شرکت نمونه',
        ];
    }

    public function test_expense_passes_through_all_three_approvers_and_is_printable_after_approval(): void
    {
        Storage::fake('local');
        $executive = $this->person('executive_manager', null, ['review']);
        $internal = $this->person('internal_manager', $executive, ['review']);
        $supervisor = $this->person('supervisor', $internal, ['review']);
        $staff = $this->person('staff', $supervisor, ['use']);
        $otherStaff = $this->person('staff', $supervisor, ['use']);
        $data = $this->requestData() + ['request_kind' => 'expense'];

        $this->actingAs($staff)->get('/personnel/payments')->assertOk()->assertSee('مساعده و هزینه');
        $this->get('/personnel/payments/create', ['X-Requested-With' => 'XMLHttpRequest'])
            ->assertOk()->assertSee('نوع درخواست')->assertSee('مبلغ به تومان')->assertSee('در وجه');
        $this->get('/correspondence')->assertOk()->assertSee('تأییدیه پرداخت')->assertSee('مساعده');
        $this->get('/correspondence/expenses/create')->assertOk()->assertSee('درخواست تأییدیه پرداخت')->assertDontSee('name="subject"', false);
        $this->postJson('/correspondence/expenses', $data + [
            'attachments' => [UploadedFile::fake()->create('cost.pdf', 24, 'application/pdf')],
        ])->assertCreated();
        $this->postJson('/personnel/payments', $data)->assertOk();
        $entry = PersonnelEntry::sole();
        $this->assertSame(25000000, $entry->payload['amount_rial']);
        $this->assertSame('2026-12-13', $entry->start_date->toDateString());
        $this->assertSame([$supervisor->id, $internal->id, $executive->id], $entry->steps()->pluck('approver_id')->all());
        $this->get('/personnel/payments')->assertOk()->assertSee($data['description'])->assertSee('نزد '.$supervisor->name);

        $url = '/correspondence/expenses/'.$entry->id;
        $file = $entry->attachments()->sole();
        $download = route('personnel.attachments.download', $file->id);
        $this->actingAs($otherStaff)->get('/personnel/payments')->assertOk()->assertDontSee($data['description']);
        $this->get($url)->assertForbidden();
        $this->actingAs($internal)->get('/personnel/payments?tab=team')->assertOk()->assertDontSee($data['description']);
        $this->get($url)->assertForbidden();
        $this->get($url.'/print')->assertForbidden();
        $this->get($download)->assertForbidden();
        $this->postJson($url.'/decision', ['action' => 'approve', 'version' => 1])->assertForbidden();

        $this->actingAs($supervisor)->get('/correspondence/expenses?tab=team')->assertOk()
            ->assertSee('ارجاع‌شده به من')->assertSee($data['description']);
        $this->get($download)->assertDownload('cost.pdf');
        $this->get($url)->assertOk()->assertSee('شرکت نمونه')->assertSee('2,500,000 تومان')->assertSee('چاپ فرم درخواست');
        $this->postJson($url.'/decision', ['action' => 'approve', 'version' => 1])->assertOk();
        $this->postJson($url.'/decision', ['action' => 'approve', 'version' => 1])->assertConflict();
        $this->assertSame('pending', $entry->fresh()->status);
        $this->actingAs($staff)->get('/personnel/payments')->assertOk()->assertSee('نزد '.$internal->name);
        $this->actingAs($internal)->postJson($url.'/decision', ['action' => 'approve', 'version' => 2])->assertOk();
        $this->actingAs($executive)->get('/personnel/payments?tab=team')->assertOk()->assertSee($data['description']);
        $this->postJson($url.'/decision', ['action' => 'approve', 'version' => 3])->assertOk();
        $this->assertSame('approved', $entry->fresh()->status);
        $this->actingAs($staff)->get($url.'/print')->assertOk()
            ->assertSee('25,000,000 ریال')->assertSee('شرکت نمونه')->assertSee('تأیید ثبت‌شده در سامانه');
    }

    public function test_supervisor_advance_starts_at_internal_manager_in_correspondence(): void
    {
        $executive = $this->person('executive_manager', null, ['review']);
        $internal = $this->person('internal_manager', $executive, ['review']);
        $manager = $this->person('department_manager', $internal, ['review']);
        $supervisor = $this->person('supervisor', $manager, ['use']);

        $this->actingAs($supervisor)->get('/correspondence/advances/create')->assertOk()
            ->assertSee($supervisor->name)->assertDontSee('name="subject"', false);
        $this->postJson('/correspondence/advances', $this->requestData())->assertCreated();
        $entry = PersonnelEntry::sole();
        $this->assertSame([$internal->id, $executive->id], $entry->steps()->pluck('approver_id')->all());
        $this->assertSame($supervisor->name, $entry->payload['beneficiary']);
        $this->actingAs($manager)->get('/correspondence/advances/'.$entry->id)->assertForbidden();
    }

    public function test_executive_advance_uses_own_name_and_is_reviewed_by_the_ceo(): void
    {
        $ceo = $this->person('ceo', null, ['review']);
        $executive = $this->person('executive_manager', $ceo, ['use', 'review']);

        $this->actingAs($executive)->get('/personnel/advances/create')->assertOk()->assertSee($executive->name);
        $this->postJson('/personnel/payments', $this->requestData() + ['request_kind' => 'advance'])->assertCreated();
        $entry = PersonnelEntry::sole();
        $this->assertSame($executive->name, $entry->payload['beneficiary']);
        $this->assertSame($ceo->id, $entry->steps()->sole()->approver_id);

        $url = '/personnel/advances/'.$entry->id;
        $this->postJson($url.'/decision', ['action' => 'approve', 'version' => 1])->assertForbidden();
        $this->actingAs($ceo)->postJson($url.'/decision', ['action' => 'reject', 'version' => 1])
            ->assertUnprocessable()->assertJsonValidationErrors('body');
        $this->assertSame('pending', $entry->fresh()->status);
        $this->postJson($url.'/decision', ['action' => 'reject', 'version' => 1, 'body' => 'نیاز به اصلاح مبلغ'])
            ->assertOk();
        $this->actingAs($executive)->get('/personnel/payments?status=rejected')->assertOk()
            ->assertSee('مساعده پرسنل')->assertSee('نیاز به اصلاح مبلغ');
    }

    public function test_invalid_or_unroutable_requests_leave_no_document(): void
    {
        $staff = $this->person('staff', null, ['use']);
        $url = '/personnel/expenses';
        $data = $this->requestData();
        $this->actingAs($staff)->postJson($url, array_replace($data, ['amount_toman' => '۰', 'beneficiary' => '']))
            ->assertUnprocessable()->assertJsonValidationErrors(['amount_toman', 'beneficiary']);
        $this->postJson($url, array_replace($data, ['amount_toman' => '۲٬۵']))
            ->assertUnprocessable()->assertJsonValidationErrors('amount_toman');
        $this->postJson($url, array_replace($data, ['payment_date' => '۱۴۰۵/۱۳/۲۲']))
            ->assertUnprocessable()->assertJsonValidationErrors('payment_date');
        $this->postJson($url, $data)->assertUnprocessable()->assertJsonValidationErrors('organization');
        $this->postJson('/personnel/payments', $data + ['request_kind' => 'leave'])
            ->assertUnprocessable()->assertJsonValidationErrors('request_kind');
        $this->assertDatabaseCount('personnel_entries', 0);

        $viewer = $this->person('staff', null, []);
        $this->actingAs($viewer)->get($url)->assertForbidden();
        $this->postJson($url, $data)->assertForbidden();
    }
}
