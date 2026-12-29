<?php

namespace Tests\Feature;

use App\Models\AccessPermission;
use App\Models\Customer;
use App\Models\CustomerSatisfaction;
use App\Models\User;
use App\Services\CallReferrals;
use App\Services\SalesActivity\Access;
use App\Support\JalaliDate;
use App\Support\PermissionCatalog;
use App\Support\SalesActivityFormat;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class CallReferralTest extends TestCase
{
    use RefreshDatabase;

    private const DESK = '/commercial/satisfaction';

    private const BOARD = '/commercial/sales-activity?tab=leads';

    private User $operator;

    private User $manager;

    private User $seller;

    private User $peer;

    private User $outside;

    private Customer $customer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(now()->setDate(2026, 12, 29)->setTime(10, 0));
        PermissionCatalog::syncToDatabase();
        $this->operator = $this->user(['commercial.satisfaction.manage']);
        $this->manager = $this->user([Access::VIEW, Access::REVIEW]);
        $this->seller = $this->user([], ['manager_id' => $this->manager->id, 'is_seller' => true]);
        $this->peer = $this->user();
        $this->outside = $this->user([Access::VIEW, 'commercial.satisfaction.manage'], ['is_seller' => true]);
        $this->customer = Customer::factory()->create([
            'mobile' => '09123456781', 'name' => 'خریدار نمونه', 'is_active' => true,
            'created_at' => today()->subDays(100),
        ]);
        $this->customer->assignment()->create(['seller_id' => $this->outside->id, 'version' => 1]);
        config(['call_referrals.manager_id' => $this->manager->id, 'call_referrals.operator_ids' => [$this->operator->id]]);
    }

    private function user(array $permissions = [], array $fields = []): User
    {
        $user = User::factory()->create($fields + [
            'is_active' => true, 'can_access_erp' => true, 'show_in_organization_chart' => true, 'is_seller' => false,
        ]);
        $user->permissions()->attach(AccessPermission::whereIn('key', [...$permissions, 'dashboard.view'])->pluck('id'));

        return $user;
    }

    private function callPayload(array $override = []): array
    {
        return $override + [
            'request_key' => (string) Str::uuid(), 'customer_id' => $this->customer->id,
            'result' => 'interested', 'description' => 'نیاز به خرید کابل', 'sales_lead' => true,
        ];
    }

    private function colleague(): array
    {
        return ['referral_to' => $this->peer->id, 'referral_note' => 'پیگیری کد مرسوله',
            'referral_due' => SalesActivityFormat::date(today())];
    }

    private function prospect(): array
    {
        return ['request_key' => (string) Str::uuid(), 'phone' => '۰۹۱۲۳۴۵۶۷۸۹', 'name' => 'مشتری تازه', 'note' => 'لیست قیمت گلس'];
    }

    public function test_one_call_two_distinct_actions_and_private_results_without_ownership_change(): void
    {
        $ownership = $this->customer->assignment->getRawOriginal();
        $this->actingAs($this->operator)->get(self::DESK)->assertOk()->assertSee('id="salesLead"', false);
        $row = $this->postJson(self::DESK.'/desk/plan')->assertOk()->json('customers.0');
        $this->assertSame($this->customer->id, $row['id']);
        $data = $this->callPayload(['plan_id' => $row['plan_id']] + $this->colleague());
        $id = $this->postJson(self::DESK.'/desk/calls', $data)->assertOk()->json('id');
        $this->postJson(self::DESK.'/desk/calls', $data)->assertOk()->assertJsonPath('id', $id);
        $this->postJson(self::DESK.'/desk/calls', ['sales_lead' => false] + $data)->assertConflict();
        $this->assertDatabaseCount(CallReferrals::TABLE, 2);
        $this->assertDatabaseCount('customer_survey_calls', 1);
        $this->assertDatabaseCount('customer_interactions', 1);
        $this->assertDatabaseCount('customer_followups', 0);
        $this->getJson(self::DESK.'/referrals/sent')->assertOk()->assertJsonCount(2, 'data');
        $lead = DB::table(CallReferrals::TABLE)->where('kind', 'lead')->sole();
        $task = DB::table(CallReferrals::TABLE)->where('kind', 'task')->sole();
        $this->assertSame($id, $lead->call_id);
        $this->assertSame($id, $task->call_id);
        $this->actingAs($this->manager)->get(self::BOARD)->assertOk()->assertSee('نیاز به خرید کابل')
            ->assertDontSee('پیگیری کد مرسوله')->assertViewHas('daily', fn ($d) => count($d) === 1
                && $d[0]['completed'] === 1 && $d[0]['target'] === 50 && $d[0]['interested'] === 1 && $d[0]['leads'] === 1);
        $this->get('/dashboard')->assertOk()->assertSee('wp-call-tasks')->assertSee('dashboard-call-tasks.js');
        $this->getJson(self::DESK.'/referrals/mine')->assertJsonPath('data.0.status', 'new');
        $this->postJson(self::DESK."/referrals/{$lead->id}/finish", ['result' => 'بدون واگذاری'])->assertConflict();
        $assign = ['seller_id' => $this->seller->id, 'due_date' => SalesActivityFormat::date(today()->addDay())];
        $this->postJson(self::DESK."/leads/{$lead->id}/assign", $assign)->assertOk()->assertJsonPath('ok', true);
        $this->postJson(self::DESK."/leads/{$lead->id}/assign", $assign)->assertConflict();
        $this->getJson(self::DESK.'/referrals/mine')->assertJsonPath('open_count', 0);
        $this->actingAs($this->peer)->getJson(self::DESK.'/referrals/mine')->assertJsonPath('data.0.summary', 'پیگیری کد مرسوله')
            ->assertJsonPath('data.0.phone', null)->assertJsonMissing(['summary' => $data['description']]);
        $this->postJson(self::DESK."/referrals/{$lead->id}/finish", ['result' => 'غیرمجاز'])->assertNotFound();
        $this->postJson(self::DESK."/referrals/{$task->id}/finish", ['result' => '  '])->assertUnprocessable();
        $this->postJson(self::DESK."/referrals/{$task->id}/finish", ['result' => 'کد ارسال شد'])->assertOk();
        $this->getJson(self::DESK.'/referrals/mine?closed=1')->assertJsonPath('data.0.result', 'کد ارسال شد');
        $this->postJson(self::DESK."/referrals/{$task->id}/finish", ['result' => 'جایگزین'])->assertConflict();
        $this->actingAs($this->seller)->getJson(self::DESK.'/referrals/mine')->assertJsonPath('data.0.phone', '09123456781')
            ->assertJsonPath('data.0.status', 'assigned')->assertJsonPath('data.0.originator', $this->manager->name);
        $this->postJson(self::DESK."/referrals/{$lead->id}/finish", ['result' => 'پیش‌فاکتور خواست'])->assertOk();
        $this->actingAs($this->operator)->getJson(self::DESK.'/referrals/sent')
            ->assertJsonFragment(['result' => 'پیش‌فاکتور خواست'])->assertJsonFragment(['result' => 'کد ارسال شد']);
        $this->actingAs($this->manager)->get(self::BOARD.'&lead='.$lead->id)->assertOk()->assertSee('پیش‌فاکتور خواست');
        $this->assertSame($ownership, $this->customer->fresh()->assignment->getRawOriginal());
    }

    public function test_new_lead_cannot_create_customer_or_call_and_is_safe_to_retry(): void
    {
        $data = $this->prospect();
        $this->actingAs($this->operator)->postJson(self::DESK.'/leads', ['phone' => 'abc123'] + $data)->assertUnprocessable();
        $this->postJson(self::DESK.'/leads', $data)->assertOk();
        $this->postJson(self::DESK.'/leads', $data)->assertOk();
        $this->postJson(self::DESK.'/leads', ['note' => 'متن جدید'] + $data)->assertConflict();
        $this->assertDatabaseCount('customers', 1);
        $this->assertDatabaseCount('customer_call_plan_entries', 0);
        $this->assertDatabaseCount('customer_survey_calls', 0);
        $this->assertDatabaseCount('customer_satisfactions', 0);
        $this->assertDatabaseCount(CallReferrals::TABLE, 1);
        $this->assertDatabaseHas(CallReferrals::TABLE, ['contact_phone' => '09123456789', 'customer_id' => null, 'call_id' => null]);
        $this->actingAs($this->manager)->get(self::BOARD)->assertOk()->assertSee('مشتری تازه')
            ->assertViewHas('daily', fn ($rows) => $rows[0]['total'] === 0 && $rows[0]['leads'] === 1);
    }

    public function test_old_surveys_are_unchanged_new_survey_is_atomic_with_opt_in_and_explicit_private_note(): void
    {
        $this->actingAs($this->operator);
        $original = $this->callPayload(['result' => 'answered', 'sales_lead' => false, 'purchase_status' => 'not_purchased',
            'no_purchase_reason' => 'price', 'description' => 'پاسخ قدیمی']);
        $this->postJson(self::DESK.'/desk/calls', $original)->assertOk();
        $historical = CustomerSatisfaction::sole()->getRawOriginal();
        $this->assertDatabaseCount(CallReferrals::TABLE, 0);
        $data = ['request_key' => (string) Str::uuid(), 'description' => '', 'sales_lead' => true, 'purchase_timing' => 'seller_call',
            'purchase_needs' => 'درخواست تماس فروشنده'] + $this->colleague() + $original;
        $this->postJson(self::DESK.'/desk/calls', ['referral_due' => JalaliDate::date(today()->subDay())] + $data)->assertUnprocessable();
        $this->assertDatabaseCount(CallReferrals::TABLE, 0);
        $this->assertDatabaseCount('customer_survey_calls', 1);
        $this->assertDatabaseCount('customer_satisfactions', 1);
        $this->postJson(self::DESK.'/desk/calls', $data)->assertOk();
        $this->postJson(self::DESK.'/desk/calls', $data)->assertOk();
        $this->assertDatabaseCount('customer_satisfactions', 2);
        $this->assertSame($historical, CustomerSatisfaction::find($historical['id'])->getRawOriginal());
        $this->assertDatabaseHas(CallReferrals::TABLE, ['summary' => 'درخواست تماس فروشنده', 'kind' => 'lead']);
        $this->assertDatabaseCount(CallReferrals::TABLE, 2);
        $answers = CustomerSatisfaction::latest('id')->first()->answers;
        $this->assertArrayNotHasKey('sales_lead', $answers);
        $this->assertArrayNotHasKey('referral_note', $answers);
        $this->get(self::DESK.'/archive')->assertOk()->assertSee('خریدار نمونه');
    }

    public function test_scoped_permissions_cannot_be_bypassed_by_a_second_operator_or_manager(): void
    {
        $this->actingAs($this->outside)->get(self::DESK)->assertOk()->assertDontSee('id="salesLead"', false);
        $this->postJson(self::DESK.'/desk/calls', $this->callPayload())->assertForbidden();
        $this->postJson(self::DESK.'/leads', $this->prospect())->assertForbidden();
        $this->getJson(self::DESK.'/referrals/sent')->assertForbidden();
        $this->get(self::BOARD)->assertForbidden();
        $this->postJson(self::DESK.'/desk/calls', $this->callPayload(['sales_lead' => false, 'description' => 'private-outside']))->assertOk();
        $id = $this->actingAs($this->operator)->postJson(self::DESK.'/leads', $this->prospect())->assertOk()->json('id');
        $payload = ['seller_id' => $this->seller->id, 'due_date' => JalaliDate::date(today())];
        $url = self::DESK."/leads/{$id}/assign";
        $this->actingAs($this->outside)->postJson($url, $payload)->assertForbidden();
        $this->getJson(self::DESK.'/referrals/mine')->assertJsonCount(0, 'data');
        $this->actingAs($this->manager)->get(self::BOARD)->assertOk()->assertDontSee('private-outside');
        $this->postJson($url, ['seller_id' => $this->outside->id] + $payload)->assertUnprocessable();
        $this->postJson($url, ['due_date' => JalaliDate::date(today()->subDay())] + $payload)->assertUnprocessable();
        $this->seller->update(['is_active' => false]);
        $this->postJson($url, $payload)->assertUnprocessable();
        $this->assertDatabaseHas(CallReferrals::TABLE, ['id' => $id, 'status' => 'new']);
    }

    public function test_invalid_hand_off_cannot_save_partial_data_or_block_plain_calls(): void
    {
        $this->actingAs($this->operator);
        $this->postJson(self::DESK.'/desk/calls', $this->callPayload(['result' => 'no_answer']))->assertUnprocessable();
        $this->postJson(self::DESK.'/desk/calls', $this->callPayload(['description' => '  ']))->assertUnprocessable();
        $this->postJson(self::DESK.'/desk/calls', $this->callPayload(['referral_to' => $this->peer->id]))->assertUnprocessable();
        $this->peer->update(['show_in_organization_chart' => false]);
        $this->postJson(self::DESK.'/desk/calls', $this->callPayload($this->colleague()))->assertUnprocessable();
        $this->manager->update(['is_active' => false]);
        $this->postJson(self::DESK.'/desk/calls', $this->callPayload())->assertUnprocessable();
        $this->assertDatabaseCount('customer_survey_calls', 0);
        $this->assertDatabaseCount(CallReferrals::TABLE, 0);
        $this->assertDatabaseCount('customer_interactions', 0);
        $this->postJson(self::DESK.'/desk/calls', $this->callPayload(['sales_lead' => false]))->assertOk();
    }

    public function test_tasks_are_ordered_by_deadline_paginated_and_hidden_when_unrelated(): void
    {
        $this->actingAs($this->operator);
        foreach ([4, 2, 0, 3, 1] as $days) {
            $data = ['sales_lead' => false, 'result' => 'not_now', 'referral_due' => JalaliDate::date(today()->addDays($days))] + $this->colleague();
            $this->postJson(self::DESK.'/desk/calls', $this->callPayload($data))->assertOk();
        }
        $this->assertDatabaseCount(CallReferrals::TABLE, 5);
        $this->travel(1)->days();
        $this->actingAs($this->peer)->getJson(self::DESK.'/referrals/mine')->assertJsonPath('open_count', 5)
            ->assertJsonCount(3, 'data')->assertJsonPath('data.0.overdue', true)->assertJsonPath('data.1.overdue', false);
        $this->getJson(self::DESK.'/referrals/mine?page=2')->assertJsonCount(2, 'data');
        $this->actingAs($this->outside)->get('/dashboard')->assertOk()->assertSee('wp-call-tasks')
            ->assertSee('فعلاً کاری برای پیگیری ندارید')->assertDontSee('پیگیری کد مرسوله')
            ->assertViewHas('callTasks', fn ($tasks) => $tasks['open_count'] === 0 && $tasks['data'] === []);
    }

    public function test_dashboard_permission_is_required_and_task_does_not_replace_a_personal_callback(): void
    {
        $data = $this->callPayload(['sales_lead' => false, 'result' => 'retry',
            'due_date' => JalaliDate::date(today()->addDays(2)), 'due_time' => '14:00'] + $this->colleague());
        $this->actingAs($this->operator)->postJson(self::DESK.'/desk/calls', $data)->assertOk();
        $task = DB::table(CallReferrals::TABLE)->sole();
        $this->peer->permissions()->detach();
        $this->actingAs($this->peer->fresh())->getJson(self::DESK.'/referrals/mine')->assertForbidden();
        $this->postJson(self::DESK."/referrals/{$task->id}/finish", ['result' => 'غیرمجاز'])->assertForbidden();
        $this->peer->permissions()->attach(AccessPermission::where('key', 'dashboard.view')->sole()->id);
        $this->actingAs($this->peer->fresh())->postJson(self::DESK."/referrals/{$task->id}/finish", ['result' => 'پیگیری شد'])->assertOk();
        $this->assertDatabaseHas('customer_followups', ['assigned_to' => $this->operator->id, 'status' => 'open']);
        $this->travel(1)->days();
        $this->actingAs($this->manager)->get(self::BOARD)->assertOk()
            ->assertViewHas('daily', fn ($d) => $d[0]['total'] === 0 && $d[0]['calls'] === []);
    }

    public function test_suggestions_are_optional_can_be_overridden_and_cannot_bypass_the_chart(): void
    {
        config(['call_referrals.suggestions' => [
            'shipping' => ['label' => 'ارسال', 'id' => $this->seller->id],
            'it' => ['label' => 'پشتیبانی', 'id' => $this->operator->id],
        ]]);
        $this->actingAs($this->operator)->get(self::DESK)->assertOk()
            ->assertSee('value="shipping"', false)->assertDontSee('value="it"', false);
        $data = $this->callPayload(['sales_lead' => false] + $this->colleague());
        $this->postJson(self::DESK.'/desk/calls', $data + ['referral_category' => 'it'])
            ->assertUnprocessable()->assertJsonValidationErrors('referral_category');
        $this->assertDatabaseCount('customer_survey_calls', 0);
        $this->postJson(self::DESK.'/desk/calls', $data + ['referral_category' => 'shipping'])->assertOk();
        $this->actingAs($this->seller)->getJson(self::DESK.'/referrals/mine')->assertJsonPath('open_count', 0);
        $this->actingAs($this->peer)->getJson(self::DESK.'/referrals/mine')->assertJsonPath('data.0.category_label', 'ارسال');
    }

    public function test_manager_can_close_only_new_leads_and_reason_reaches_the_operator(): void
    {
        $id = $this->actingAs($this->operator)->postJson(self::DESK.'/leads', $this->prospect())->assertOk()->json('id');
        $url = self::DESK."/leads/{$id}/close";
        $reason = ['result' => 'درخواست تکراری بود'];
        $this->postJson($url, $reason)->assertForbidden();
        $this->actingAs($this->manager)->postJson($url, ['result' => '  '])->assertUnprocessable();
        $this->postJson($url, $reason)->assertOk()->assertJsonPath('ok', true);
        $this->postJson($url, $reason)->assertConflict();
        $this->postJson(self::DESK."/leads/{$id}/assign", ['seller_id' => $this->seller->id, 'due_date' => JalaliDate::date(today())])->assertConflict();
        $this->get(self::BOARD)->assertOk()->assertSee($reason['result']);
        $this->actingAs($this->operator)->getJson(self::DESK.'/referrals/sent')
            ->assertJsonPath('data.0.closed_by_manager', true)->assertJsonPath('data.0.result', $reason['result']);
        $this->assertDatabaseCount('customer_survey_calls', 0);
    }

    public function test_scheduled_task_returns_on_its_day_with_history_and_private_reminders(): void
    {
        $id = $this->actingAs($this->operator)->postJson(self::DESK.'/leads', $this->prospect())->assertOk()->json('id');
        $url = self::DESK."/referrals/{$id}/reschedule";
        $later = ['due_date' => SalesActivityFormat::date(today()->addDay()), 'result' => 'درخواست تماس در روز بعد'];
        $this->actingAs($this->manager)->postJson($url, $later)->assertConflict();
        $this->postJson(self::DESK."/leads/{$id}/assign", ['seller_id' => $this->seller->id, 'due_date' => JalaliDate::date(today())])->assertOk();
        $this->postJson(self::DESK."/leads/{$id}/close", ['result' => 'بستن'])->assertConflict();
        $this->actingAs($this->peer)->postJson($url, $later)->assertNotFound();
        $this->getJson(route('notifications.unread-count'))->assertOk()->assertJsonPath('call_tasks.open_count', 0);
        $this->actingAs($this->seller)->getJson(route('notifications.unread-count'))->assertOk()->assertJsonPath('call_tasks.today_count', 1);
        $this->postJson($url, ['due_date' => JalaliDate::date(today())] + $later)->assertUnprocessable();
        $this->postJson($url, ['result' => ''] + $later)->assertUnprocessable();
        $this->postJson($url, $later)->assertOk();
        $this->postJson($url, $later)->assertConflict();
        $this->getJson(self::DESK.'/referrals/mine')->assertJsonPath('open_count', 0)->assertJsonPath('upcoming_count', 1);
        $this->getJson(self::DESK.'/referrals/mine?upcoming=1')->assertJsonPath('data.0.history.0.note', $later['result']);
        $this->actingAs($this->manager)->get(self::BOARD)->assertSee($later['result']);
        $this->actingAs($this->operator)->getJson(self::DESK.'/referrals/sent')->assertJsonPath('data.0.rescheduled', true);
        $this->travel(1)->days();
        $this->actingAs($this->seller)->getJson(self::DESK.'/referrals/mine')->assertJsonPath('open_count', 1)
            ->assertJsonPath('today_count', 1)->assertJsonPath('upcoming_count', 0);
        $this->travel(1)->days();
        $this->getJson(route('notifications.unread-count'))->assertJsonPath('call_tasks.overdue_count', 1);
        $this->postJson(self::DESK."/referrals/{$id}/finish", ['result' => 'انجام شد'])->assertOk();
        $this->getJson(self::DESK.'/referrals/mine?closed=1')->assertJsonPath('data.0.history.0.note', $later['result']);
        $this->getJson(route('notifications.unread-count'))->assertJsonPath('call_tasks.open_count', 0);
        $this->postJson($url, ['due_date' => JalaliDate::date(today()->addDay())] + $later)->assertConflict();
        $this->assertDatabaseCount('customer_call_referral_followups', 1);
        $this->assertDatabaseCount('customer_followups', 0);
    }

    public function test_page_permission_and_new_deadlines_work_without_losing_previous_steps(): void
    {
        $this->peer->permissions()->sync(AccessPermission::where('key', 'page.dashboard')->pluck('id'));
        $this->outside->permissions()->detach();
        $this->actingAs($this->operator);
        $data = $this->callPayload(['sales_lead' => false] + $this->colleague());
        $this->postJson(self::DESK.'/desk/calls', ['referral_to' => $this->outside->id] + $data)
            ->assertUnprocessable()->assertJsonValidationErrors('referral_to');
        $this->postJson(self::DESK.'/desk/calls', $data)->assertOk();
        $id = DB::table(CallReferrals::TABLE)->sole()->id;
        $url = self::DESK."/referrals/{$id}/reschedule";
        $this->actingAs($this->peer->fresh())->getJson(route('notifications.unread-count'))
            ->assertOk()->assertJsonPath('call_tasks.today_count', 1);
        $this->postJson($url, ['due_date' => JalaliDate::date(today()->addDay()), 'result' => 'گزارش اول'])->assertOk();
        $next = ['due_date' => JalaliDate::date(today()->addDays(3)), 'result' => 'گزارش دوم', 'history_count' => 1];
        $this->postJson($url, $next)->assertOk();
        $this->postJson($url, $next)->assertConflict();
        $this->getJson(self::DESK.'/referrals/mine?upcoming=1')->assertJsonCount(2, 'data.0.history')
            ->assertJsonPath('data.0.history.0.note', 'گزارش دوم')->assertJsonPath('data.0.history.1.note', 'گزارش اول');
    }

    public function test_demo_cards_are_identified_without_inflating_the_daily_report(): void
    {
        $id = $this->actingAs($this->operator)->postJson(self::DESK.'/leads', $this->prospect())->assertOk()->json('id');
        DB::table(CallReferrals::TABLE)->where('id', $id)->update(['demo_key' => 'test-only']);
        $this->getJson(self::DESK.'/referrals/sent')->assertJsonPath('data.0.demo', true);
        $this->actingAs($this->manager)->get(self::BOARD)->assertOk()->assertSee('دمو')
            ->assertViewHas('daily', fn ($d) => $d[0]['leads'] === 0 && $d[0]['total'] === 0);
        $this->getJson(self::DESK.'/referrals/mine')->assertJsonPath('data.0.demo', true);
    }

    public function test_unconfigured_installation_preserves_the_original_screens_and_call_flow(): void
    {
        config(['call_referrals.manager_id' => 0, 'call_referrals.operator_ids' => []]);
        $this->actingAs($this->operator)->get(self::DESK)->assertOk()->assertDontSee('id="newLead"', false);
        $this->postJson(self::DESK.'/desk/calls', $this->callPayload(['sales_lead' => false]))->assertOk();
        $this->actingAs($this->manager)->get('/commercial/sales-activity')->assertOk()->assertDontSee('فرصت‌های فروش');
        $this->get(self::BOARD)->assertForbidden();
        $this->assertDatabaseCount(CallReferrals::TABLE, 0);
    }
}
