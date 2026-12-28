<?php

namespace Tests\Feature;

use App\Models\AccessPermission;
use App\Models\Customer;
use App\Models\CustomerFollowup;
use App\Models\CustomerInteraction;
use App\Models\Invoice;
use App\Models\User;
use App\Support\PermissionCatalog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class CustomerCallPlanTest extends TestCase
{
    use RefreshDatabase;

    private const DESK = '/commercial/satisfaction/desk';

    private int $sequence = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(now('Asia/Tehran')->setDate(2026, 12, 28)->setTime(12, 0));
        PermissionCatalog::syncToDatabase();
    }

    private function operator(): User
    {
        $user = User::factory()->create(['is_active' => true, 'can_access_erp' => true]);
        $user->permissions()->attach(AccessPermission::where('key', 'commercial.satisfaction.manage')->sole()->id);

        return $user;
    }

    private function customer(array $attributes = []): Customer
    {
        $number = ++$this->sequence;

        return Customer::factory()->create($attributes + [
            'name' => 'خریدار نمونه '.$number,
            'mobile' => '0'.(9172345600 + $number),
            'is_active' => true,
            'created_at' => now()->subDays(120),
        ]);
    }

    private function purchase(Customer $customer, int $daysAgo, bool $cancelled = false): void
    {
        $day = now()->subDays($daysAgo);
        $invoice = new Invoice([
            'uuid' => (string) Str::uuid(),
            'customer_id' => $customer->id,
            'customer_name' => $customer->name,
            'document_date' => $day,
            'shipped_at' => $day,
            'status' => Invoice::STATUS_SHIPPED,
            'cancelled_at' => $cancelled ? $day : null,
            'total' => 12_500_000,
        ]);
        $invoice->created_at = $day;
        $invoice->save();
    }

    private function plan(): TestResponse
    {
        return $this->postJson(self::DESK.'/plan')->assertOk()
            ->assertJsonStructure([
                'customers' => ['*' => ['id', 'plan_id', 'segment', 'reason', 'carried']],
                'stats' => ['planned', 'done', 'remaining', 'due', 'target'],
            ])->assertJsonPath('stats.target', 50);
    }

    private function queue(): TestResponse
    {
        return $this->getJson(self::DESK.'/queue')->assertOk();
    }

    private function payload(array $row, string $result = 'interested'): array
    {
        return [
            'request_key' => (string) Str::uuid(),
            'customer_id' => $row['id'],
            'plan_id' => $row['plan_id'],
            'result' => $result,
        ];
    }

    public function test_only_authorized_operators_can_generate_a_plan(): void
    {
        $this->postJson(self::DESK.'/plan')->assertUnauthorized();
        $user = User::factory()->create(['is_active' => true, 'can_access_erp' => true]);
        $this->actingAs($user)->postJson(self::DESK.'/plan')->assertForbidden();
        $this->getJson(self::DESK.'/queue')->assertForbidden();
        $this->actingAs($this->operator());
        $this->plan()->assertJsonCount(0, 'customers')->assertJsonPath('stats.planned', 0);
    }

    public function test_daily_plan_is_capped_stable_and_only_unfinished_rows_carry_forward(): void
    {
        $this->actingAs($this->operator());
        for ($i = 0; $i < 54; $i++) {
            $this->purchase($this->customer(), 45);
        }
        $rows = $this->plan()->assertJsonCount(50, 'customers')
            ->assertJsonPath('stats.planned', 50)->assertJsonPath('stats.remaining', 50)
            ->assertJsonPath('stats.done', 0)->assertJsonPath('stats.due', 0)->json('customers');
        $this->assertCount(50, array_unique(array_column($rows, 'id')));
        $this->assertCount(50, array_unique(array_column($rows, 'plan_id')));
        foreach ($rows as $row) {
            $this->assertNotEmpty($row['reason']);
            $this->assertFalse($row['carried']);
        }
        $this->assertSame($rows, $this->queue()->json('customers'));
        $this->assertSame($rows, $this->plan()->json('customers'));

        $completed = array_shift($rows);
        $this->postJson(self::DESK.'/calls', $this->payload($completed))->assertOk();
        $left = $this->plan()->assertJsonCount(49, 'customers')
            ->assertJsonPath('stats.planned', 50)->assertJsonPath('stats.done', 1)
            ->assertJsonPath('stats.remaining', 49)->json('customers');
        $this->assertSame(array_column($rows, 'plan_id'), array_column($left, 'plan_id'));

        $this->travel(1)->day();
        $tomorrow = collect($this->plan()->assertJsonCount(50, 'customers')->json('customers'));
        $this->assertNotContains($completed['id'], $tomorrow->pluck('id'));
        $this->assertEqualsCanonicalizing(array_column($rows, 'id'), $tomorrow->where('carried', true)->pluck('id')->all());
        $this->assertCount(50, $tomorrow->unique('id'));
    }

    public function test_priority_uses_distinct_shipped_purchase_days_and_excludes_unsafe_contacts(): void
    {
        $this->actingAs($this->operator());
        $prospect = $this->customer();
        $this->purchase($prospect, 45, cancelled: true);
        $first = $this->customer();
        $this->purchase($first, 45);
        $this->purchase($first, 45);
        $repeat = $this->customer();
        $this->purchase($repeat, 90);
        $this->purchase($repeat, 45);
        $this->purchase($repeat, 1, cancelled: true);

        $this->purchase($this->customer(), 1);
        $this->purchase($this->customer(['is_active' => false]), 45);
        $this->customer(['mobile' => '123']);
        $this->customer(['notes' => 'لطفاً تماس نگیرید']);
        $this->customer()->delete();
        $this->customer(['mobile' => '09000000000']);
        $shared = $this->customer();
        $duplicate = $this->customer(['mobile' => '+98'.substr($shared->mobile, 1)]);
        $this->purchase($shared, 45);
        $this->purchase($duplicate, 45);
        $contacted = $this->customer();
        $this->purchase($contacted, 45);
        CustomerInteraction::create([
            'customer_id' => $contacted->id,
            'author_id' => User::factory()->create()->id,
            'kind' => 'call',
            'body' => 'تماس قبلی فروشنده',
            'request_key' => (string) Str::uuid(),
            'request_hash' => hash('sha256', 'seller call'),
            'created_at' => now()->subDays(7),
        ]);

        $rows = collect($this->plan()->assertJsonCount(3, 'customers')->json('customers'));
        $segments = $rows->pluck('segment', 'id');
        $this->assertSame('repeat', $segments->get($repeat->id));
        $this->assertSame('first', $segments->get($first->id));
        $this->assertSame('prospect', $segments->get($prospect->id));
        $this->assertSame([$repeat->id, $first->id, $prospect->id], $rows->pluck('id')->all());
    }

    public function test_only_owner_can_record_a_quick_result_once_without_a_survey_or_seller_transfer(): void
    {
        $owner = $this->operator();
        $other = $this->operator();
        $seller = User::factory()->create();
        $customer = $this->customer();
        $customer->assignment()->create(['seller_id' => $seller->id]);
        $this->actingAs($owner);
        $row = $this->plan()->assertJsonPath('customers.0.id', $customer->id)->json('customers.0');
        $payload = $this->payload($row);
        $this->actingAs($other);
        $this->plan()->assertJsonCount(0, 'customers');
        $this->postJson(self::DESK.'/calls', $payload)->assertForbidden();
        $this->assertDatabaseCount('customer_survey_calls', 0);
        $this->assertDatabaseCount('customer_interactions', 0);

        $id = $this->actingAs($owner)->postJson(self::DESK.'/calls', $payload)->assertOk()->json('id');
        $this->assertNotNull($id);
        $this->postJson(self::DESK.'/calls', $payload)->assertOk()->assertJsonPath('id', $id);
        $this->postJson(self::DESK.'/calls', array_replace($payload, ['result' => 'wrong']))->assertConflict();
        $this->assertDatabaseCount('customer_survey_calls', 1);
        $this->assertDatabaseHas('customer_survey_calls', [
            'customer_id' => $customer->id, 'operator_id' => $owner->id, 'result' => 'interested',
        ]);
        $this->assertDatabaseCount('customer_satisfactions', 0);
        $this->assertDatabaseCount('customer_interactions', 1);
        $this->assertSame($seller->id, $customer->fresh()->assignment->seller_id);
        $this->queue()->assertJsonCount(0, 'customers')->assertJsonPath('stats.planned', 1)
            ->assertJsonPath('stats.done', 1)->assertJsonPath('stats.remaining', 0);
    }

    public function test_no_answer_schedules_one_callback_for_the_owner_and_next_result_closes_it(): void
    {
        $owner = $this->operator();
        $other = $this->operator();
        $customer = $this->customer();
        $this->actingAs($owner);
        $payload = $this->payload($this->plan()->json('customers.0'), 'no_answer');
        $this->postJson(self::DESK.'/calls', $payload)->assertOk();
        $this->postJson(self::DESK.'/calls', $payload)->assertOk();
        $task = CustomerFollowup::sole();
        $this->assertSame($customer->id, $task->customer_id);
        $this->assertSame($owner->id, $task->assigned_to);
        $this->assertSame('open', $task->status);
        $this->assertSame('2026-12-29 10:00', $task->due_at->format('Y-m-d H:i'));
        $this->assertDatabaseHas('customer_survey_calls', ['followup_id' => $task->id, 'result' => 'no_answer']);
        $this->queue()->assertJsonCount(0, 'customers');

        $this->travel(1)->day();
        $this->actingAs($other);
        $this->plan()->assertJsonCount(0, 'customers')->assertJsonPath('stats.due', 0);
        $repeat = $this->customer();
        $this->purchase($repeat, 90);
        $this->purchase($repeat, 45);
        for ($i = 0; $i < 50; $i++) {
            $this->customer();
        }
        $this->actingAs($owner);
        $due = $this->plan()->assertJsonCount(50, 'customers')->assertJsonPath('stats.planned', 50)
            ->assertJsonPath('stats.due', 1)
            ->assertJsonPath('customers.0.id', $customer->id)->assertJsonPath('customers.0.segment', 'callback')
            ->assertJsonPath('customers.1.id', $repeat->id)->json('customers.0');
        $this->postJson(self::DESK.'/calls', $this->payload($due))->assertOk();
        $this->assertSame('done', $task->fresh()->status);
        $this->queue()->assertJsonCount(49, 'customers')->assertJsonPath('customers.0.id', $repeat->id);
        $this->assertDatabaseCount('customer_survey_calls', 2);
        $this->assertDatabaseCount('customer_satisfactions', 0);
    }

    public function test_fresh_numbers_include_prospects_even_when_there_are_enough_repeat_buyers(): void
    {
        $this->actingAs($this->operator());
        for ($i = 0; $i < 52; $i++) {
            $buyer = $this->customer();
            $this->purchase($buyer, 68);
            $this->purchase($buyer, 32);
        }
        for ($i = 0; $i < 14; $i++) {
            $this->customer();
        }
        $rows = collect($this->plan()->json('customers'));
        $this->assertCount(40, $rows->where('segment', 'repeat'));
        $this->assertCount(10, $rows->where('segment', 'prospect'));
        $this->assertSame('repeat', $rows->first()['segment']);
    }

    public function test_a_new_sale_and_a_phone_change_remove_stale_suggestions(): void
    {
        $this->actingAs($this->operator());
        $buyer = $this->customer();
        $edited = $this->customer();
        $rows = $this->plan()->assertJsonCount(2, 'customers')->json('customers');
        $this->purchase($buyer, 0);
        $edited->update(['mobile' => '09171111227']);
        $this->queue()->assertJsonCount(0, 'customers');
        foreach ($rows as $row) {
            $this->postJson(self::DESK.'/calls', $this->payload($row))->assertConflict();
        }
        $this->assertDatabaseCount('customer_survey_calls', 0);
    }

    public function test_same_day_callback_waits_behind_actionable_calls_and_cannot_be_set_in_the_past(): void
    {
        $this->actingAs($this->operator());
        $this->customer();
        $this->customer();
        $row = $this->plan()->json('customers.0');
        $body = $this->payload($row, 'retry') + ['due_date' => '۱۴۰۵/۱۰/۰۷', 'due_time' => '09:30'];
        $this->postJson(self::DESK.'/calls', $body)->assertUnprocessable();
        $body['due_time'] = '15:30';
        $this->postJson(self::DESK.'/calls', $body)->assertOk();
        $this->queue()->assertJsonPath('customers.1.id', $row['id'])->assertJsonPath('customers.1.upcoming', true);
        $this->travel(4)->hours();
        $this->queue()->assertJsonPath('customers.0.id', $row['id'])->assertJsonPath('customers.0.upcoming', false);
        $this->postJson(self::DESK.'/calls', $this->payload($row, 'not_now'))->assertOk();
        $this->assertSame('done', CustomerFollowup::sole()->status);
        $this->queue()->assertJsonPath('stats.done', 1)->assertJsonPath('stats.remaining', 1);
    }

    public function test_manual_same_day_appointment_takes_an_unworked_slot_without_losing_completed_calls(): void
    {
        $this->actingAs($this->operator());
        for ($i = 0; $i < 50; $i++) {
            $this->customer();
        }
        $rows = $this->plan()->assertJsonCount(50, 'customers')->json('customers');
        $this->postJson(self::DESK.'/calls', $this->payload($rows[49]))->assertOk();
        $manual = $this->customer();
        $body = $this->payload(['id' => $manual->id, 'plan_id' => null], 'retry')
            + ['due_date' => '۱۴۰۵/۱۰/۰۷', 'due_time' => '15:30'];
        $this->postJson(self::DESK.'/calls', $body)->assertOk();
        $this->postJson(self::DESK.'/calls', $body)->assertOk();
        $this->queue()->assertJsonPath('stats.planned', 50)->assertJsonPath('stats.done', 1)
            ->assertJsonPath('stats.due', 1)->assertJsonPath('customers.48.id', $manual->id)
            ->assertJsonPath('customers.48.upcoming', true);
        $this->postJson(self::DESK.'/calls', $this->payload($rows[48]))->assertConflict();
        $this->travel(4)->hours();
        $appointment = $this->queue()->assertJsonPath('customers.0.id', $manual->id)->json('customers.0');
        $this->postJson(self::DESK.'/calls', $this->payload($appointment))->assertOk();
        $this->assertSame('done', CustomerFollowup::sole()->status);
        $this->queue()->assertJsonPath('stats.done', 2)->assertJsonPath('stats.due', 0);
    }

    public function test_wrong_number_and_do_not_call_are_not_suggested_again(): void
    {
        $this->actingAs($this->operator());
        $this->customer();
        $this->customer();
        $rows = $this->plan()->assertJsonCount(2, 'customers')->json('customers');
        foreach (['wrong', 'do_not_call'] as $index => $result) {
            $this->postJson(self::DESK.'/calls', $this->payload($rows[$index], $result))->assertOk();
        }
        $this->assertDatabaseCount('customer_followups', 0);
        $this->travel(1)->day();
        $other = $this->customer();
        $this->plan()->assertJsonCount(1, 'customers')->assertJsonPath('customers.0.id', $other->id);
    }
}
