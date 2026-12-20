<?php

namespace Tests\Feature;

use App\Models\AccessPermission;
use App\Models\Customer;
use App\Models\Letter;
use App\Models\PersonnelAccountLink;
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
            'amount_rial' => '۲۵٬۰۰۰٬۰۰۰',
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
            ->assertOk()->assertSee('نوع درخواست')->assertSee('مبلغ به ریال')->assertSee('در وجه');
        $this->get('/correspondence')->assertOk()->assertSee('پیگیری پرداخت و هزینه')->assertSee('مساعده')
            ->assertSee(route('correspondence.choose-type'));
        $this->get(route('correspondence.choose-type'))->assertOk()
            ->assertSee(route('correspondence.create'))
            ->assertSee(route('correspondence.advances.create'))
            ->assertSee(route('correspondence.expenses.create'))
            ->assertDontSee('name="subject"', false);
        $this->get('/correspondence/expenses/create')->assertOk()->assertSee('ثبت پیگیری پرداخت و هزینه')->assertDontSee('name="subject"', false)
            ->assertSee('name="amount_rial"', false)->assertSee('مبلغ به ریال')->assertDontSee('name="amount_toman"', false);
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
        $this->get('/correspondence?box=sent')->assertOk()->assertSee($data['description']);
        $this->get('/correspondence?box=inbox&entry_kind=expense')->assertOk()->assertDontSee($data['description']);
        $this->get('/correspondence?box=archive')->assertOk()->assertDontSee($data['description']);
        $this->actingAs($otherStaff)->get('/personnel/payments')->assertOk()->assertDontSee($data['description']);
        $this->get($url)->assertForbidden();
        $this->actingAs($internal)->get('/personnel/payments?tab=team')->assertOk()->assertDontSee($data['description']);
        $this->get('/correspondence?entry_kind=expense')->assertOk()->assertDontSee($data['description']);
        $this->get($url)->assertForbidden();
        $this->get($url.'/print')->assertForbidden();
        $this->get($download)->assertForbidden();
        $this->postJson($url.'/decision', ['action' => 'approve', 'version' => 1])->assertForbidden();

        $this->actingAs($supervisor)->get('/correspondence/expenses?tab=team')
            ->assertRedirect(route('correspondence.index', ['box'=>'inbox','entry_kind'=>'expense']));
        $this->get('/correspondence?box=inbox&entry_kind=expense')->assertOk()->assertSee($data['description']);
        $this->get($download)->assertDownload('cost.pdf');
        $this->get($url)->assertOk()->assertSee('شرکت نمونه')->assertSee('25,000,000 ریال')->assertSee('چاپ فرم درخواست');
        $this->postJson($url.'/decision', ['action' => 'approve', 'version' => 1])->assertOk();
        $this->postJson($url.'/decision', ['action' => 'approve', 'version' => 1])->assertConflict();
        $this->assertSame('pending', $entry->fresh()->status);
        $this->actingAs($staff)->get('/personnel/payments')->assertOk()->assertSee('نزد '.$internal->name);
        $this->actingAs($internal)->postJson($url.'/decision', ['action' => 'approve', 'version' => 2])->assertOk();
        $this->actingAs($executive)->get('/personnel/payments?tab=team')->assertOk()->assertSee($data['description']);
        $this->postJson($url.'/decision', ['action' => 'approve', 'version' => 3])->assertOk();
        $this->assertSame('awaiting_payment', $entry->fresh()->status);
        $paid = ['action'=>'paid', 'version'=>4, 'payment_confirmed'=>1];
        $this->get('/correspondence?box=archive')->assertOk()->assertDontSee($data['description']);
        $this->get($url.'/print')->assertOk()->assertSee('تأیید ثبت‌شده در سامانه')->assertSee($executive->name);
        $this->postJson($url.'/decision', $paid)->assertForbidden();
        $this->actingAs($staff)->get('/correspondence?box=sent')->assertOk()->assertSee($data['description']);
        $this->postJson($url.'/decision', $paid)->assertForbidden();
        $this->actingAs($supervisor)->get('/correspondence')->assertOk()->assertDontSee($data['description']);
        $this->actingAs($internal)->get('/correspondence?box=inbox&status=awaiting_payment')
            ->assertOk()->assertSee($data['description'])->assertSee('در انتظار واریز');
        $this->get($url)->assertOk()->assertSee('ثبت واریز و بایگانی')->assertDontSee('value="approve"', false);
        $this->postJson($url.'/decision', ['action'=>'approve','version'=>4])->assertForbidden();
        $this->postJson($url.'/decision', ['action'=>'paid','version'=>4])->assertJsonValidationErrors('payment_confirmed');
        $this->postJson($url.'/decision', $paid)->assertOk();
        $this->postJson($url.'/decision', $paid)->assertConflict();
        $this->postJson($url.'/decision', array_replace($paid, ['version'=>5]))->assertForbidden();
        $this->assertSame('paid', $entry->fresh()->status);
        $this->assertSame($internal->id, $entry->events()->where('action', 'paid')->sole()->actor_id);
        $this->assertSame(['approved','approved','approved','paid'], $entry->steps()->pluck('status')->all());
        $this->get('/correspondence?box=inbox')->assertOk()->assertDontSee($data['description']);
        $this->get('/correspondence?box=archive&status=paid')->assertOk()->assertSee($data['description']);
        $this->get($url.'/print')->assertOk()->assertSee('ثبت واریز توسط')->assertSee($executive->name);
        $this->actingAs($executive);
        $this->get('/correspondence')->assertOk()->assertDontSee($data['description']);
        $this->get('/correspondence?box=archive&entry_kind=expense')->assertOk()->assertSee($data['description'])
            ->assertSee('۲۵٬۰۰۰٬۰۰۰ ریال');
        $this->actingAs($supervisor)->get('/correspondence?box=archive')->assertOk()->assertSee($data['description']);
        $this->actingAs($otherStaff)->get('/correspondence?box=archive')->assertOk()->assertDontSee($data['description']);
        $this->actingAs($staff)->get('/correspondence?box=sent')->assertOk()->assertDontSee($data['description']);
        $this->get('/correspondence?box=archive')->assertOk()->assertSee($data['description']);
        $this->get('/correspondence?box=archive&entry_kind=advance')->assertOk()->assertDontSee($data['description']);
        $this->actingAs($staff)->get($url.'/print')->assertOk()
            ->assertSee('25,000,000 ریال')->assertSee('شرکت نمونه')->assertSee('تأیید ثبت‌شده در سامانه');
    }

    public function test_combined_mailbox_paginates_letters_and_both_payment_kinds_together(): void
    {
        $executive = $this->person('executive_manager', null, ['review']);
        $internal = $this->person('internal_manager', $executive, ['review']);
        $supervisor = $this->person('supervisor', $internal, ['review']);
        $staff = $this->person('staff', $supervisor, ['use']);
        $link = PersonnelAccountLink::create([
            'user_id' => $staff->id, 'customer_id' => Customer::factory()->create()->id, 'linked_by' => $executive->id,
        ]);
        $this->actingAs($staff);

        $this->travelTo(now()->subMinutes(3));
        $this->postJson('/correspondence/expenses', array_replace($this->requestData(), ['description'=>'Old expense']))->assertCreated();
        $this->travelBack();
        $this->travelTo(now()->subMinutes(2));
        for ($i = 1; $i <= 19; $i++) {
            $letter = Letter::create([
                'sender_id'=>$staff->id, 'submission_key'=>(string) Str::uuid(), 'number'=>'MAIL-'.$i,
                'subject'=>'Sent letter '.$i, 'body'=>'Sample', 'priority'=>'normal', 'sent_at'=>now(),
            ]);
            $letter->recipients()->create(['user_id'=>$supervisor->id, 'kind'=>'to']);
            $letter->mailboxes()->create(['user_id'=>$staff->id, 'status'=>'sent']);
            $letter->mailboxes()->create(['user_id'=>$supervisor->id, 'status'=>'pending']);
        }
        $this->travelBack();
        $this->postJson('/correspondence/advances', array_replace($this->requestData(), ['description'=>'Recent advance']))->assertCreated();

        foreach (['sent'=>$staff, 'inbox'=>$supervisor] as $box=>$viewer) {
            $this->actingAs($viewer)->get('/correspondence?box='.$box)->assertOk()
                ->assertViewHas('letters', fn ($page) => $page->total() === 21 && $page->count() === 20)
                ->assertSeeInOrder(['Recent advance','Sent letter 19','Sent letter 1'])
                ->assertDontSee('Old expense');
            $this->get('/correspondence?box='.$box.'&page=2')->assertOk()->assertSee('Old expense')->assertDontSee('Recent advance');
            $this->get('/correspondence?box='.$box.'&entry_kind=advance')->assertOk()
                ->assertSee('Recent advance')->assertDontSee('Old expense')->assertDontSee('Sent letter');
            $this->get('/correspondence?box='.$box.'&entry_kind=letter')->assertOk()
                ->assertSee('Sent letter')->assertDontSee('Recent advance');
        }
        $this->get('/correspondence?box=inbox&recipient_kind=to')->assertOk()
            ->assertViewHas('inboxKindCounts', ['all'=>21,'to'=>19,'cc'=>0])
            ->assertDontSee('Recent advance');
        $this->get('/correspondence?box=inbox&entry_kind=expense&subject=Old+expense')->assertOk()
            ->assertSee('Old expense')->assertDontSee('Recent advance');

        foreach (PersonnelEntry::all() as $payment) {
            $decision = route(PersonnelEntry::inboxRoutePrefix($payment->kind).'.decision', $payment);
            foreach ([$supervisor, $internal, $executive] as $stage => $approver) {
                $this->actingAs($approver)->postJson($decision, ['action'=>'approve','version'=>$stage + 1])->assertOk();
            }
            $payload = ['action'=>'paid','version'=>4,'payment_confirmed'=>1];
            if ($payment->kind === 'advance') $payload['advance_account_link_id'] = $link->id;
            $this->actingAs($internal)->postJson($decision, $payload)->assertOk();
        }
        $this->actingAs($staff)->post(route('correspondence.archive', $letter))->assertRedirect();
        $this->get('/correspondence?box=archive')->assertOk()->assertViewHas('letters', fn ($page) => $page->total() === 3)
            ->assertSee('Old expense')->assertSee('Recent advance')->assertSee('Sent letter 19');
        $this->get('/correspondence?box=archive&entry_kind=letter')->assertOk()
            ->assertSee('Sent letter 19')->assertDontSee('Old expense')->assertDontSee('Recent advance');
    }

    public function test_internal_manager_can_record_own_advance_only_after_final_approval(): void
    {
        $executive = $this->person('executive_manager', null, ['review']);
        $internal = $this->person('internal_manager', $executive, ['use', 'review']);
        $link = PersonnelAccountLink::create([
            'user_id' => $internal->id, 'customer_id' => Customer::factory()->create()->id, 'linked_by' => $executive->id,
        ]);
        $data = $this->requestData();
        $this->actingAs($internal)->postJson('/correspondence/advances', $data)->assertCreated();
        $entry = PersonnelEntry::sole();
        $url = '/correspondence/advances/'.$entry->id;
        $this->get($url)->assertOk()->assertDontSee('ثبت واریز و بایگانی');
        $this->postJson($url.'/decision', ['action'=>'approve','version'=>1])->assertForbidden();
        $this->postJson($url.'/decision', ['action'=>'paid','version'=>1,'payment_confirmed'=>1])->assertForbidden();
        $internal->update(['is_active'=>false]);
        $this->actingAs($executive)->postJson($url.'/decision', ['action'=>'approve','version'=>1])
            ->assertJsonValidationErrors('organization');
        $this->assertSame('pending', $entry->steps()->sole()->status);
        $internal->update(['is_active'=>true]);
        $this->postJson($url.'/decision', ['action'=>'approve','version'=>1])->assertOk();
        $this->assertSame('awaiting_payment', $entry->fresh()->status);
        $this->assertSame($internal->id, $entry->steps()->where('stage','payout')->sole()->approver_id);
        $this->assertFalse(app(\App\Services\Personnel\PersonnelRoutingReconciliation::class)->reconcile($entry, $executive));
        $this->actingAs($internal)->get('/correspondence?box=inbox&entry_kind=advance')->assertOk()->assertSee($data['description']);
        $this->get($url)->assertOk()->assertSee('ثبت واریز و بایگانی');
        $this->postJson($url.'/decision', [
            'action'=>'paid','version'=>2,'payment_confirmed'=>1,'advance_account_link_id'=>$link->id,
        ])->assertOk();
        $this->assertSame($link->customer_id, $entry->advanceDocument()->sole()->customer_id);
        $this->get('/correspondence?box=inbox')->assertOk()->assertDontSee($data['description']);
        $this->get('/correspondence?box=archive')->assertOk()->assertSee($data['description']);
    }

    public function test_supervisor_advance_starts_at_internal_manager_in_correspondence(): void
    {
        $executive = $this->person('executive_manager', null, ['review']);
        $internal = $this->person('internal_manager', $executive, ['review']);
        $manager = $this->person('department_manager', $internal, ['review']);
        $supervisor = $this->person('supervisor', $manager, ['use']);

        $this->actingAs($supervisor)->get('/correspondence/advances/create')->assertOk()
            ->assertSee($supervisor->name)->assertDontSee('name="subject"', false)
            ->assertSee('مبلغ به ریال')->assertSee('name="amount_rial"', false)->assertSee('data-rial-display="fa"', false);
        $this->postJson('/correspondence/advances', array_replace($this->requestData(), ['amount_rial' => '۱٬۲۳۴٬۵۶۷']))->assertCreated();
        $entry = PersonnelEntry::sole();
        $this->assertSame(1234567, $entry->payload['amount_rial']);
        $this->get('/personnel/payments')->assertOk()->assertSee('1,234,567 ریال');
        $this->get('/correspondence?box=sent')->assertOk()->assertSee('۱٬۲۳۴٬۵۶۷ ریال');
        $this->get('/correspondence/advances/'.$entry->id)->assertOk()->assertSee('1,234,567 ریال');
        $this->get('/correspondence/advances/'.$entry->id.'/print')->assertOk()->assertSee('1,234,567 ریال');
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

    public function test_stale_toman_forms_cannot_submit_an_ambiguous_amount(): void
    {
        $ceo = $this->person('ceo', null, ['review']);
        $executive = $this->person('executive_manager', $ceo, ['use']);
        $data = $this->requestData() + ['amount_toman' => '۲٬۵۰۰٬۰۰۰'];
        $this->actingAs($executive)->postJson('/correspondence/expenses', $data)
            ->assertUnprocessable()->assertJsonValidationErrors('amount_rial');
        unset($data['amount_rial']);
        $this->postJson('/correspondence/advances', $data)
            ->assertUnprocessable()->assertJsonValidationErrors('amount_rial')
            ->assertJsonPath('errors.amount_rial.0', 'واحد مبلغ به ریال تغییر کرده است. صفحه را تازه کنید و مبلغ را به ریال وارد کنید.');
        $this->assertDatabaseCount('personnel_entries', 0);
    }

    public function test_invalid_or_unroutable_requests_leave_no_document(): void
    {
        $staff = $this->person('staff', null, ['use']);
        $url = '/personnel/expenses';
        $data = $this->requestData();
        $this->actingAs($staff)->postJson($url, array_replace($data, ['amount_rial' => '۰', 'beneficiary' => '']))
            ->assertUnprocessable()->assertJsonValidationErrors(['amount_rial', 'beneficiary']);
        $this->postJson($url, array_replace($data, ['amount_rial' => '۲٬۵']))
            ->assertUnprocessable()->assertJsonValidationErrors('amount_rial');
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
