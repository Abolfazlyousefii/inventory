<?php

namespace Tests\Feature;

use App\Models\AccessPermission;
use App\Models\Customer;
use App\Models\CustomerFollowup;
use App\Models\CustomerSatisfaction;
use App\Models\Invoice;
use App\Models\User;
use App\Services\CustomerSatisfactionImport;
use App\Support\PermissionCatalog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class CustomerSatisfactionTest extends TestCase
{
    use RefreshDatabase;

    private function support(): User
    {
        PermissionCatalog::syncToDatabase();
        $u = User::factory()->create(['is_active' => true, 'can_access_erp' => true]);
        $u->permissions()->attach(AccessPermission::where('key', 'commercial.satisfaction.manage')->sole()->id);

        return $u;
    }

    public function test_unprivileged_account_cannot_read_or_write(): void
    {
        $u = User::factory()->create(['is_active' => true, 'can_access_erp' => true]);
        $this->actingAs($u)->get('/commercial/satisfaction')->assertForbidden();
        $this->post('/commercial/satisfaction', [])->assertForbidden();
        $this->get('/commercial/satisfaction/customers')->assertForbidden();
    }

    public function test_support_sees_other_sellers_and_inactive_customers(): void
    {
        $u = $this->support();
        $seller = User::factory()->create();
        $c = Customer::factory()->create(['name' => 'Other seller customer', 'is_active' => false]);
        $c->assignment()->create(['seller_id' => $seller->id]);
        $this->actingAs($u)->get('/commercial/satisfaction/customers?q=Other')->assertOk()->assertSee('Other seller customer');
        $this->get('/commercial/satisfaction/create?customer='.$c->id)->assertOk()->assertSee($seller->name);
    }

    public function test_repeated_submit_is_idempotent_and_does_not_change_owner(): void
    {
        $u = $this->support();
        $c = Customer::factory()->create();
        $seller = User::factory()->create();
        $c->assignment()->create(['seller_id' => $seller->id]);
        $data = ['request_key' => (string) Str::uuid(), 'customer_id' => $c->id, 'purchase_status' => 'not_purchased', 'no_purchase_reason' => 'price', 'description' => '<script>test</script>'];
        $this->actingAs($u)->post('/commercial/satisfaction', $data)->assertRedirect();
        $this->post('/commercial/satisfaction', $data)->assertRedirect();
        $this->assertDatabaseCount('customer_satisfactions', 1);
        $this->assertSame($seller->id, $c->assignment->seller_id);
        $form = CustomerSatisfaction::sole();
        $this->get('/commercial/satisfaction/'.$form->id)->assertOk()->assertSee('&lt;script&gt;test&lt;/script&gt;', false)->assertDontSee('<script>test</script>', false);
    }

    public function test_buyer_requires_scores_and_boolean_answers(): void
    {
        $u = $this->support();
        $c = Customer::factory()->create();
        $data = ['request_key' => (string) Str::uuid(), 'customer_id' => $c->id, 'purchase_status' => 'purchased'];
        $this->actingAs($u)->postJson('/commercial/satisfaction', $data)->assertUnprocessable();
        foreach (CustomerSatisfaction::QUESTIONS as $key => $label) {
            $data[$key] = str_ends_with($key, '_score') ? 5 : 'yes';
        }$this->post('/commercial/satisfaction', $data)->assertRedirect();
        $this->assertDatabaseCount('customer_satisfactions', 1);
    }

    public function test_import_preserves_legacy_data_and_can_be_repeated(): void
    {
        $snapshot = ['users' => ['41' => 'Legacy support'], 'rows' => [['id' => 1, 'customer_id' => null, 'created_by_user_id' => 41, 'customer_name' => 'Legacy', 'customer_family' => 'Customer', 'submitted_at' => '2025-01-02', 'purchase_status' => null, 'description' => 'Original text', 'created_at' => '2025-01-02 10:00:00', 'updated_at' => '2025-01-02 10:00:00']]];
        $service = app(CustomerSatisfactionImport::class);
        $this->assertSame(1, $service->run($snapshot)['imported']);
        $this->assertSame(0, $service->run($snapshot)['imported']);
        $f = CustomerSatisfaction::sole();
        $this->assertNull($f->customer_id);
        $this->assertSame('Original text', $f->answers['description']);
        $this->assertSame($snapshot['rows'][0], $f->legacy_payload);
    }

    public function test_customer_context_is_scoped_and_excludes_cancelled_sales(): void
    {
        $u = $this->support();
        $c = Customer::factory()->create();
        $other = Customer::factory()->create();
        foreach ([[$c->id, null, 100, 'visible-invoice'], [$c->id, now(), 900, 'cancelled-invoice'], [$other->id, null, 300, 'private-other-invoice']] as [$customer,$cancelled,$amount,$code]) {
            Invoice::create(['uuid' => $code, 'customer_id' => $customer, 'customer_name' => 'Test', 'cancelled_at' => $cancelled, 'total' => $amount, 'status' => 'shipped']);
        }
        $this->actingAs($u)->get('/commercial/satisfaction/create?customer='.$c->id)->assertOk()->assertViewHas('purchaseCount', 1)->assertViewHas('purchaseTotal', 100)->assertSee('visible-invoice')->assertDontSee('cancelled-invoice')->assertDontSee('private-other-invoice');
    }

    public function test_followup_is_atomic_idempotent_and_only_assignee_can_close(): void
    {
        $u = $this->support();
        $c = Customer::factory()->create();
        $data = ['request_key' => (string) Str::uuid(), 'customer_id' => $c->id, 'purchase_status' => 'not_purchased', 'no_purchase_reason' => 'price', 'followup_title' => 'Call again', 'due_date' => '1405/09/20', 'due_time' => '11:30'];
        $this->actingAs($u)->post('/commercial/satisfaction', $data)->assertRedirect();
        $this->post('/commercial/satisfaction', $data)->assertRedirect();
        $f = CustomerSatisfaction::sole();
        $this->assertNotNull($f->followup_id);
        $this->assertDatabaseCount('customer_followups', 1);
        $this->assertSame($u->id, $f->followup->assigned_to);
        $other = $this->support();
        $this->actingAs($other)->post('/commercial/satisfaction/'.$f->id.'/followup', ['version' => $f->followup->version, 'result' => 'Done'])->assertForbidden();
        $this->actingAs($u)->from('/commercial/satisfaction/'.$f->id)->post('/commercial/satisfaction/'.$f->id.'/followup', ['version' => $f->followup->version, 'result' => 'Customer contacted'])->assertRedirect();
        $this->assertSame('done', $f->followup->fresh()->status);
        $this->post('/commercial/satisfaction/'.$f->id.'/followup', ['version' => $f->followup->version, 'result' => 'Again'])->assertConflict();
        $this->get('/commercial/satisfaction/archive?followup=done')->assertOk()->assertSee($c->display_name);
    }

    public function test_invalid_followup_date_does_not_save_form(): void
    {
        $u = $this->support();
        $c = Customer::factory()->create();
        $this->actingAs($u)->postJson('/commercial/satisfaction', ['request_key' => (string) Str::uuid(), 'customer_id' => $c->id, 'purchase_status' => 'not_purchased', 'no_purchase_reason' => 'price', 'followup_title' => 'Call', 'due_date' => 'bad', 'due_time' => '10:30'])->assertUnprocessable();
        $this->assertDatabaseCount('customer_satisfactions', 0);
        $this->assertDatabaseCount('customer_followups', 0);
    }

    public function test_live_desk_refuses_unauthorized_data_and_writes(): void
    {
        $u = User::factory()->create(['is_active' => true, 'can_access_erp' => true]);
        foreach (['/queue', '/reports', '/records', '/context/1'] as $path) {
            $this->actingAs($u)->getJson('/commercial/satisfaction/desk'.$path)->assertForbidden();
        }
        $this->postJson('/commercial/satisfaction/desk/calls', [])->assertForbidden();
    }

    public function test_unanswered_is_a_call_and_not_a_survey_and_is_idempotent(): void
    {
        $u = $this->support();
        $c = Customer::factory()->create();
        $payload = ['request_key' => (string) Str::uuid(), 'customer_id' => $c->id, 'result' => 'no_answer', 'description' => 'No answer'];
        $this->actingAs($u)->postJson('/commercial/satisfaction/desk/calls', $payload)->assertOk();
        $this->postJson('/commercial/satisfaction/desk/calls', $payload)->assertOk();
        $this->assertDatabaseCount('customer_survey_calls', 1);
        $this->assertDatabaseCount('customer_satisfactions', 0);
        $this->assertDatabaseCount('customer_interactions', 1);
        $this->postJson('/commercial/satisfaction/desk/calls', array_replace($payload, ['description' => 'changed']))->assertConflict();
        $this->getJson('/commercial/satisfaction/desk/queue')->assertOk()->assertJsonPath('stats.calls', 1)->assertJsonPath('stats.completed', 0)->assertJsonPath('stats.unique', 1);
        $this->getJson('/commercial/satisfaction/desk/reports')->assertOk()->assertJsonPath('surveys', 0)->assertJsonPath('calls.no_answer', 1);
    }

    public function test_answered_call_creates_survey_atomically_and_real_report(): void
    {
        $u = $this->support();
        $c = Customer::factory()->create();
        $payload = ['request_key' => (string) Str::uuid(), 'customer_id' => $c->id, 'result' => 'answered', 'purchase_status' => 'not_purchased', 'no_purchase_reason' => 'price', 'purchase_timing' => 'week', 'purchase_needs' => 'Price list'];
        $this->actingAs($u)->postJson('/commercial/satisfaction/desk/calls', $payload)->assertOk();
        $this->postJson('/commercial/satisfaction/desk/calls', $payload)->assertOk();
        $this->assertDatabaseCount('customer_survey_calls', 1);
        $this->assertDatabaseCount('customer_satisfactions', 1);
        $this->assertSame('Price list', CustomerSatisfaction::sole()->answers['purchase_needs']);
        $this->getJson('/commercial/satisfaction/desk/reports')->assertOk()->assertJsonPath('surveys', 1)->assertJsonPath('non_buyers', 1)->assertJsonPath('reasons.price', 1);
        $this->getJson('/commercial/satisfaction/desk/records')->assertOk()->assertJsonCount(1, 'surveys');
    }

    public function test_invalid_buyer_answers_roll_back_call(): void
    {
        $u = $this->support();
        $c = Customer::factory()->create();
        $this->actingAs($u)->postJson('/commercial/satisfaction/desk/calls', ['request_key' => (string) Str::uuid(), 'customer_id' => $c->id, 'result' => 'answered', 'purchase_status' => 'purchased'])->assertUnprocessable();
        $this->assertDatabaseCount('customer_survey_calls', 0);
        $this->assertDatabaseCount('customer_satisfactions', 0);
    }

    public function test_scheduled_retry_requires_jalali_date_and_can_be_closed_only_by_assignee(): void
    {
        $u = $this->support();
        $c = Customer::factory()->create();
        $payload = ['request_key' => (string) Str::uuid(), 'customer_id' => $c->id, 'result' => 'retry'];
        $this->actingAs($u)->postJson('/commercial/satisfaction/desk/calls', $payload)->assertUnprocessable();
        $payload += ['due_date' => '1405/09/20', 'due_time' => '12:40'];
        $id = $this->postJson('/commercial/satisfaction/desk/calls', $payload)->assertOk()->json('id');
        $task = CustomerFollowup::sole();
        $this->assertSame($u->id, $task->assigned_to);
        $other = $this->support();
        $this->actingAs($other)->postJson('/commercial/satisfaction/desk/calls/'.$id.'/close', ['result' => 'Called', 'version' => $task->version])->assertForbidden();
        $this->actingAs($u)->postJson('/commercial/satisfaction/desk/calls/'.$id.'/close', ['result' => 'Called', 'version' => $task->version])->assertOk();
        $this->assertSame('done', $task->fresh()->status);
    }

    public function test_context_does_not_mix_customer_purchases_and_excludes_cancelled(): void
    {
        $u = $this->support();
        $a = Customer::factory()->create();
        $b = Customer::factory()->create();
        foreach ([[$a->id, 100, null], [$a->id, 500, now()], [$b->id, 300, null]] as [$id,$total,$cancelled]) {
            Invoice::create(['uuid' => (string) Str::uuid(), 'customer_id' => $id, 'total' => $total, 'cancelled_at' => $cancelled, 'status' => 'shipped']);
        }
        $this->actingAs($u)->getJson('/commercial/satisfaction/desk/context/'.$a->id)->assertOk()->assertJsonPath('count',1)->assertJsonPath('total','100');
        $this->getJson('/commercial/satisfaction/desk/reports?from=1405/09/30&to=1405/09/01')->assertUnprocessable();
    }
    public function test_live_desk_uses_main_shell_and_sales_sidebar():void {
        $u=$this->support();$this->actingAs($u)->get('/commercial/satisfaction')->assertOk()->assertSee('id="sidebarCloseBtn"',false)->assertSee('data-accordion-section="sales"',false)->assertSee('ثبت رضایت مشتریان')->assertSee('customer-survey-desk.css')->assertDontSee('بازگشت به نرم‌افزار ←');
    }

}
