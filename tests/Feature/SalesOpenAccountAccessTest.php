<?php

use App\Models\{Customer, CustomerLedger, User};
use App\Support\{DiamondCustomers, OpenAccountAccess, PageAccessCatalog};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->withoutVite();
    $this->managers = User::factory()->count(2)->create(['is_active' => true, 'can_access_erp' => true]);
    $this->admin = User::factory()->create(['is_active' => true, 'can_access_erp' => true]);
    $admin = Role::findOrCreate('Admin', 'web');
    foreach ([...$this->managers, $this->admin] as $user) {
        $user->assignRole($admin);
    }
    config([
        'sales_workflow.enabled' => true,
        'sales_workflow.open_account_manager_ids' => $this->managers->modelKeys(),
    ]);
    $this->customer = Customer::factory()->create(['is_active' => true, 'opening_balance' => 93000]);
    $this->show = route('account-statements.show', $this->customer);
    $this->url = route('account-statements.open-account.update', $this->customer);
});

function useLegacyStatementGrantSchema(): void
{
    expect(DB::connection()->getDatabaseName())->toBe(':memory:');
    (require database_path('migrations/2026_12_27_180000_add_manager_note_to_sales_credit_policies.php'))->down();
    expect(DiamondCustomers::ready())->toBeFalse();
}

it('blocks direct grants and revocations from statements once Diamond settings are available', function () {
    expect(DiamondCustomers::ready())->toBeTrue();
    $actor = $this->managers[0];
    $this->actingAs($actor)->get($this->show)->assertOk()->assertDontSee('openAccountPermissionModal');
    $this->putJson($this->url, ['allowed' => 1, 'version' => 0])->assertForbidden();
    $this->assertDatabaseCount('sales_open_account_permissions', 0);

    OpenAccountAccess::setAllowed($this->customer, $actor, true);
    $grant = DB::table('sales_open_account_permissions')->sole();
    $this->get($this->show)->assertOk()->assertDontSee('openAccountPermissionModal');
    $this->putJson($this->url, ['allowed' => 0, 'version' => $grant->id])->assertForbidden();
    $this->assertDatabaseCount('sales_open_account_permissions', 1);
    expect(OpenAccountAccess::allowed($this->customer->id))->toBeTrue()
        ->and($this->customer->refresh()->balance)->toBe(93000)
        ->and(CustomerLedger::count())->toBe(0);
});

it('keeps an explicit audited grant per customer without posting financial entries', function () {
    useLegacyStatementGrantSchema();
    $other = Customer::factory()->create(['is_active' => true]);
    expect(OpenAccountAccess::allowed($this->customer->id))->toBeFalse();
    $this->actingAs($this->managers[0])->get($this->show)->assertOk()->assertSeeText('فعال‌سازی حساب‌باز');
    $this->put($this->url, ['allowed' => 1, 'version' => 0])->assertRedirect($this->show)->assertSessionHasNoErrors();
    $grant = DB::table('sales_open_account_permissions')->sole();
    expect(OpenAccountAccess::allowed($this->customer->id, true))->toBeTrue()
        ->and(OpenAccountAccess::allowed($other->id))->toBeFalse()
        ->and($grant->changed_by)->toBe($this->managers[0]->id);
    $this->actingAs($this->managers[1])->get($this->show)->assertOk()->assertSeeText('لغو مجوز حساب‌باز')
        ->assertSeeText($this->managers[0]->name);
    $this->put($this->url, ['allowed' => 0, 'version' => $grant->id])->assertRedirect($this->show)->assertSessionHasNoErrors();
    $this->putJson($this->url, ['allowed' => 1, 'version' => 0])->assertUnprocessable()->assertJsonValidationErrors('version');
    expect(OpenAccountAccess::allowed($this->customer->id))->toBeFalse()
        ->and(DB::table('sales_open_account_permissions')->orderBy('id')->pluck('changed_by')->all())->toEqual($this->managers->modelKeys())
        ->and($this->customer->refresh()->balance)->toBe(93000)
        ->and(CustomerLedger::count())->toBe(0);
});

it('denies non-designated administrators and never accepts an actor or a customer override', function () {
    useLegacyStatementGrantSchema();
    expect(PageAccessCatalog::userCanRoute($this->admin, 'account-statements.open-account.update'))->toBeFalse();
    $this->actingAs($this->admin)->get($this->show)->assertOk()->assertDontSee('openAccountPermissionModal');
    $this->putJson($this->url, ['allowed' => 1, 'version' => 0, 'changed_by' => $this->managers[0]->id])->assertForbidden();
    $other = Customer::factory()->create(['is_active' => true]);
    $this->actingAs($this->managers[0])->putJson($this->url, ['allowed' => 1])->assertUnprocessable();
    $this->put($this->url, ['allowed' => 1, 'version' => 0, 'customer_id' => $other->id, 'changed_by' => $this->admin->id])
        ->assertRedirect($this->show)->assertSessionHasNoErrors();
    expect(OpenAccountAccess::allowed($other->id))->toBeFalse()
        ->and(DB::table('sales_open_account_permissions')->sole()->changed_by)->toBe($this->managers[0]->id);
    $this->actingAs($this->admin)->putJson($this->url, ['allowed' => 0, 'version' => 1])->assertForbidden();
    expect(OpenAccountAccess::allowed($this->customer->id))->toBeTrue();
});

it('rejects inactive accounts and grants, and allows revocation after a customer becomes inactive', function () {
    useLegacyStatementGrantSchema();
    $actor = $this->managers[0];
    $this->customer->update(['is_active' => false]);
    $this->actingAs($actor)->putJson($this->url, ['allowed' => 1, 'version' => 0])->assertUnprocessable();
    $this->customer->update(['is_active' => true]);
    OpenAccountAccess::setAllowed($this->customer, $actor, true);
    OpenAccountAccess::setAllowed($this->customer, $actor, true);
    $grant = DB::table('sales_open_account_permissions')->sole();
    $this->customer->update(['is_active' => false]);
    expect(OpenAccountAccess::allowed($this->customer->id))->toBeFalse();
    $this->put($this->url, ['allowed' => 0, 'version' => $grant->id])->assertSessionHasNoErrors();
    $this->customer->update(['is_active' => true]);
    expect(OpenAccountAccess::allowed($this->customer->id))->toBeFalse();
    $actor->update(['is_active' => false]);
    expect(OpenAccountAccess::canManage($actor))->toBeFalse();
});

it('fails closed outside the new workflow and before its migration runs', function () {
    $actor = $this->managers[0];
    OpenAccountAccess::setAllowed($this->customer, $actor, true);
    config(['sales_workflow.enabled' => false]);
    expect(OpenAccountAccess::allowed($this->customer->id))->toBeFalse()
        ->and(OpenAccountAccess::canManage($actor))->toBeFalse();
    $this->actingAs($actor)->putJson($this->url, ['allowed' => 0, 'version' => 1])->assertForbidden();
    config(['sales_workflow.enabled' => true]);
    Schema::rename('sales_open_account_permissions', 'old_open_account_permissions');
    expect(OpenAccountAccess::allowed($this->customer->id))->toBeFalse()
        ->and(OpenAccountAccess::canManage($actor))->toBeFalse();
});
