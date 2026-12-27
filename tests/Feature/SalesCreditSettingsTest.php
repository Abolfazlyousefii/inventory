<?php

use App\Models\{Customer, CustomerLedger, User};
use App\Support\OpenAccountAccess;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->withoutVite();
    $this->actor = User::factory()->create(['is_active' => true, 'can_access_erp' => true]);
    $this->other = User::factory()->create(['is_active' => true, 'can_access_erp' => true]);
    $role = Role::findOrCreate('Admin', 'web');
    $this->actor->assignRole($role);
    $this->other->assignRole($role);
    config(['sales_workflow.enabled' => true, 'sales_workflow.open_account_manager_ids' => [$this->actor->id]]);
    $this->customer = Customer::factory()->create(['name' => 'فروشگاه آزمايشي', 'is_active' => true, 'opening_balance' => 93000]);
    $this->url = route('sales-credit.update', $this->customer);
    $this->form = [
        'version' => 0, 'revision' => 0, 'allowed' => 1,
        'limit_rial' => '۲۰٬۰۰۰٬۰۰۰٬۰۰۰', 'rate' => '۲٫۵', 'months' => '۲',
        'include_pending_cheques' => 1, 'fee_mode' => 'compound',
    ];
    $this->actingAs($this->actor);
});

it('limits the directory and credit settings to designated accounts, including for admins', function () {
    $this->actingAs($this->other)->get(route('sales-credit.index'))->assertForbidden()
        ->assertSeeText('حساب فعلی')->assertSeeText($this->other->name)
        ->assertSeeText('کد '.\App\Support\SalesActivityFormat::fa($this->other->id))
        ->assertSeeText('خروج برای تغییر حساب')->assertDontSeeText($this->customer->name);
    $this->assertAuthenticatedAs($this->other);
    $this->get('/finance/sales-credit/pending')->assertRedirect(route('preinvoice.draft.index'));
    $this->getJson(route('sales-credit.search', ['q' => 'آزمایشی']))->assertForbidden();
    $this->get(route('sales-credit.edit', $this->customer))->assertForbidden();
    $this->putJson($this->url, $this->form)->assertForbidden();
    config(['sales_workflow.enabled' => false]);
    $this->actingAs($this->actor)->putJson($this->url, $this->form)->assertForbidden();
    $this->assertDatabaseCount('sales_credit_policies', 0);
    $this->assertDatabaseCount('sales_open_account_permissions', 0);
});

it('finds customers with Persian variants and saves precise rial terms without posting money', function () {
    $this->get('/finance/sales-credit')->assertRedirect(route('sales-credit.index'));
    $this->get(route('sales-credit.index', ['q' => 'آزمایشی']))->assertOk()
        ->assertSeeText('افزودن مشتری')->assertDontSeeText($this->customer->name)
        ->assertDontSeeText('تنظیم اعتبار')->assertDontSee(route('sales-credit.edit', $this->customer));
    $this->getJson(route('sales-credit.search'))->assertExactJson(['results' => []]);
    $this->getJson(route('sales-credit.search', ['q' => 'آزمایشی']))->assertOk()
        ->assertJsonPath('results.0.url', route('sales-credit.edit', $this->customer))
        ->assertJsonPath('results.0.member', false);
    $this->get(route('sales-credit.edit', $this->customer))->assertOk()->assertSeeText('سقف بدهی');
    $this->put($this->url, $this->form + ['changed_by' => $this->other->id])
        ->assertRedirect(route('sales-credit.index'))->assertSessionHasNoErrors();
    $policy = DB::table('sales_credit_policies')->sole();
    expect($policy->limit_rial)->toBe(20000000000)
        ->and((float) $policy->rate)->toBe(2.5)
        ->and($policy->months)->toBe(2)
        ->and($policy->fee_mode)->toBe('compound')
        ->and($policy->changed_by)->toBe($this->actor->id)
        ->and(OpenAccountAccess::allowed($this->customer->id))->toBeTrue()
        ->and($this->customer->fresh()->balance)->toBe(93000)
        ->and(CustomerLedger::count())->toBe(0);
    $this->get(route('sales-credit.edit', $this->customer))->assertOk()->assertSeeText($this->actor->name);
    $this->get(route('sales-credit.index'))->assertOk()->assertSeeText('۲.۵٪')
        ->assertSeeText($this->customer->name)->assertSeeText('ویرایش');
    $this->assertDatabaseCount('sales_credit_changes', 1);
});

it('keeps only selected customers, blocks duplicate grants and archives the note on removal', function () {
    $customer = $this->customer;
    $another = Customer::factory()->create(['name' => 'خریدار عادی', 'is_active' => true]);
    $note = 'فقط برای بررسی مدیر فروش';
    $form = $this->form + ['manager_note' => $note, 'group_id' => 'new', 'group_name' => 'گروه نمونه'];
    $this->putJson($this->url, ['manager_note' => str_repeat('الف', 1001)] + $form)
        ->assertUnprocessable()->assertJsonValidationErrors('manager_note');
    $this->put($this->url, $form)->assertRedirect(route('sales-credit.index'));
    $this->putJson($this->url, $form)->assertUnprocessable();
    $grant = DB::table('sales_open_account_permissions')->sole();
    $this->get(route('sales-credit.index'))->assertOk()->assertSeeText($customer->name)
        ->assertDontSeeText($another->name)->assertDontSeeText($note);
    $this->getJson(route('sales-credit.search', ['q' => 'آزمایشی']))->assertOk()
        ->assertJsonPath('results.0.member', true)->assertDontSee($note);
    $this->get(route('sales-credit.edit', $customer))->assertOk()->assertSeeText($note);
    $remove = ['allowed' => 0, 'version' => $grant->id, 'revision' => 1];
    $this->put($this->url, $remove)->assertRedirect(route('sales-credit.index'));
    $this->putJson($this->url, $remove)->assertUnprocessable();
    $this->get(route('sales-credit.index'))->assertOk()->assertDontSeeText($customer->name);
    $this->get(route('sales-credit.edit', $customer))->assertOk()->assertDontSeeText($note);
    expect(\App\Support\DiamondCustomers::forSalesManager($customer->id))->toBeNull()
        ->and(app(\App\Services\SalesWorkflow\SalesCredit::class)->policy($customer->id))->toBeNull()
        ->and(OpenAccountAccess::allowed($customer->id))->toBeFalse()
        ->and(DB::table('sales_credit_policies')->sole()->group_id)->toBeNull()
        ->and(DB::table('sales_credit_groups')->sole()->revision)->toBe(2);
    $version = DB::table('sales_open_account_permissions')->max('id');
    $this->put($this->url, ['version' => $version, 'revision' => 2] + $this->form)->assertSessionHasNoErrors();
    expect(\App\Support\DiamondCustomers::forSalesManager($customer->id))->toBe(['note' => null])
        ->and($customer->refresh()->balance)->toBe(93000);
    $this->assertDatabaseCount('sales_credit_policies', 1);
    $this->assertDatabaseCount('customer_ledgers', 0);
});

it('rejects stale permissions and concurrent policy edits without partially changing a grant', function () {
    $this->put($this->url, $this->form)->assertSessionHasNoErrors();
    $grant = DB::table('sales_open_account_permissions')->sole();
    $this->putJson($this->url, ['allowed' => 0, 'version' => $grant->id] + $this->form)
        ->assertUnprocessable()->assertJsonValidationErrors('revision');
    $this->putJson($this->url, ['allowed' => 0, 'revision' => 1] + $this->form)
        ->assertUnprocessable()->assertJsonValidationErrors('version');
    expect(OpenAccountAccess::allowed($this->customer->id))->toBeTrue();
    $this->put($this->url, ['allowed' => 0, 'version' => $grant->id, 'revision' => 1] + $this->form)
        ->assertSessionHasNoErrors();
    expect(OpenAccountAccess::allowed($this->customer->id))->toBeFalse();
    $this->assertDatabaseCount('sales_credit_changes', 2);
    $this->assertDatabaseCount('customer_ledgers', 0);
});

it('requires a valid limit and term and rolls back an invalid grant', function () {
    foreach (['rate' => '۱۰۰٫۰۱', 'months' => '۰', 'limit_rial' => '۰', 'fee_mode' => 'invalid'] as $field => $value) {
        $this->putJson($this->url, [$field => $value] + $this->form)->assertUnprocessable()->assertJsonValidationErrors($field);
    }
    $this->customer->update(['is_active' => false]);
    $this->putJson($this->url, $this->form)->assertUnprocessable()->assertJsonValidationErrors('allowed');
    $this->assertDatabaseCount('sales_credit_policies', 0);
    $this->assertDatabaseCount('sales_open_account_permissions', 0);
});

it('shares a single ceiling across members but keeps rates individual and confirms group changes', function () {
    $this->put($this->url, ['group_id' => 'new', 'group_name' => 'گروه آزمایشی'] + $this->form)->assertSessionHasNoErrors();
    $group = DB::table('sales_credit_groups')->sole();
    $second = Customer::factory()->create(['is_active' => true]);
    $join = [
        'group_id' => $group->id, 'group_revision' => 1,
        'rate' => 0, 'months' => 0, 'fee_mode' => 'simple',
        'revision' => 0, 'version' => 0, 'allowed' => 1,
    ];
    $this->put(route('sales-credit.update', $second), $join)->assertSessionHasNoErrors();
    expect(DB::table('sales_credit_policies')->whereNull('limit_rial')->where('group_id', $group->id)->count())->toBe(2)
        ->and((float) DB::table('sales_credit_policies')->where('customer_id', $second->id)->value('rate'))->toBe(0.0);
    $grant = DB::table('sales_open_account_permissions')->where('customer_id', $this->customer->id)->sole();
    $edit = ['version' => $grant->id, 'revision' => 1, 'group_id' => $group->id,
        'group_revision' => 2, 'limit_rial' => '۵۰۰٬۰۰۰'] + $this->form;
    $this->putJson($this->url, ['change_group' => 1, 'group_revision' => 1] + $edit)
        ->assertUnprocessable()->assertJsonValidationErrors('group_revision');
    $this->putJson($this->url, $edit)->assertUnprocessable()->assertJsonValidationErrors('change_group');
    expect(DB::table('sales_credit_groups')->sole()->limit_rial)->toBe(20000000000);
    $this->put($this->url, ['change_group' => 1] + $edit)->assertSessionHasNoErrors();
    expect(DB::table('sales_credit_groups')->sole()->limit_rial)->toBe(500000);
    $this->get(route('sales-credit.edit', $second))->assertOk()->assertSeeText('گروه آزمایشی')->assertSee('value="500000"', false);
    $this->assertDatabaseCount('sales_credit_changes', 3);
    $this->assertDatabaseCount('customer_ledgers', 0);
});
