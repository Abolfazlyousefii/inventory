<?php

use App\Models\{ActivityLog, Customer, CustomerLedger, PersonnelAccountDocument, PersonnelEntry, User};
use App\Support\AccountStatementAccess;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->withoutVite();
    $this->finance = User::factory()->create(['is_active' => true, 'can_access_erp' => true, 'is_seller' => false]);
    $this->finance->permissions()->attach(DB::table('permissions')->where('key', 'page.finance.accounts')->value('id'));
    $this->actingAs($this->finance->fresh());
    $this->employee = User::factory()->create([
        'name' => 'همکار آزمایشی واجد شرایط', 'is_active' => true, 'can_access_erp' => true,
        'show_in_organization_chart' => true, 'organization_level' => 'staff',
    ]);
    $this->customer = Customer::factory()->create(['is_active' => true, 'opening_balance' => 1000]);
    $this->statement = route('account-statements.show', $this->customer);
    $this->storeLink = route('account-statements.personnel-link.store', $this->customer);
    $this->removeLink = route('account-statements.personnel-link.destroy', $this->customer);
    $this->linkData = ['user_id' => $this->employee->id, 'link_confirmed' => 1];
});

it('audits linking and unlinking without posting old advances or moving existing ledger entries', function () {
    $paid = PersonnelEntry::create([
        'kind' => 'advance', 'user_id' => $this->employee->id, 'submission_key' => (string) Str::uuid(),
        'status' => 'paid', 'payload' => ['amount_rial' => 90000], 'submitted_at' => now()->subDay(),
    ]);
    $doc = PersonnelAccountDocument::create([
        'customer_id' => $this->customer->id, 'type' => 'credit', 'amount' => 200,
        'description' => 'حقوق دوره قبل', 'document_date' => today()->subDay()->toDateString(),
        'created_by' => $this->finance->id, 'submission_token' => (string) Str::uuid(),
    ]);
    $row = CustomerLedger::create([
        'customer_id' => $this->customer->id, 'type' => 'credit', 'amount' => 200,
        'reference_type' => PersonnelAccountDocument::class, 'reference_id' => $doc->id, 'note' => 'حقوق دوره قبل',
    ]);
    $paid->refresh();
    $doc->refresh();
    $row->refresh();
    $assertHistoryIntact = function () use ($paid, $doc, $row) {
        expect(PersonnelEntry::sole()->getRawOriginal())->toEqual($paid->getRawOriginal())
            ->and(PersonnelAccountDocument::sole()->getRawOriginal())->toEqual($doc->getRawOriginal())
            ->and(CustomerLedger::sole()->getRawOriginal())->toEqual($row->getRawOriginal())
            ->and($this->customer->fresh()->balance)->toBe(800);
    };
    $this->post($this->storeLink, $this->linkData)->assertRedirect($this->statement)->assertSessionHasNoErrors();
    $link = DB::table('personnel_account_links')->sole();
    $this->assertDatabaseHas('personnel_account_links', [
        'user_id' => $this->employee->id, 'customer_id' => $this->customer->id, 'linked_by' => $this->finance->id,
    ]);
    $assertHistoryIntact();
    $reason = 'اصلاح اتصال پرونده پرسنلی';
    $this->delete($this->removeLink, ['link_id' => $link->id, 'reason' => $reason])
        ->assertRedirect($this->statement)->assertSessionHasNoErrors();
    $this->assertDatabaseCount('personnel_account_links', 0);
    $assertHistoryIntact();

    foreach (['personnel_account_link_created', 'personnel_account_link_removed'] as $action) {
        $audit = ActivityLog::where('action', $action)->where('subject_type', Customer::class)
            ->where('subject_id', $this->customer->id)->sole();
        expect((int) $audit->user_id)->toBe($this->finance->id)
            ->and($audit->properties)->toMatchArray([
                'link_id' => $link->id, 'customer_id' => $this->customer->id, 'user_id' => $this->employee->id,
            ]);
        if ($action === 'personnel_account_link_removed') {
            expect($audit->properties['reason'])->toBe($reason);
        }
    }
});

it('only offers active chart members in the finance form and requires deliberate confirmation', function () {
    $ineligible = [
        User::factory()->create(['is_active' => false]),
        User::factory()->create(['can_access_erp' => false]),
        User::factory()->create(['show_in_organization_chart' => false]),
    ];
    $page = $this->get($this->statement)->assertOk()->assertSee('id="personnelAccountLinkModal"', false)
        ->assertSee('id="personnelAccountUser"', false)->assertSee($this->employee->name)
        ->assertSee('name="link_confirmed"', false);
    foreach ($ineligible as $user) {
        $page->assertDontSee($user->name);
        $this->postJson($this->storeLink, ['user_id' => $user->id, 'link_confirmed' => 1])
            ->assertUnprocessable()->assertJsonValidationErrors('user_id');
    }
    $this->postJson($this->storeLink, ['user_id' => $this->employee->id])
        ->assertUnprocessable()->assertJsonValidationErrors('link_confirmed');
    $this->get($this->statement.'?print=1')->assertOk()->assertDontSee('personnelAccountLinkModal')
        ->assertDontSee($this->employee->name);
    $this->customer->update(['is_active' => false]);
    $this->get($this->statement)->assertOk()->assertDontSee('id="personnelAccountUser"', false);
    $this->postJson($this->storeLink, $this->linkData)->assertUnprocessable()->assertJsonValidationErrors('customer_id');
    $this->assertDatabaseCount('personnel_account_links', 0);
});

it('prevents duplicate and conflicting assignments in both directions', function () {
    $other = Customer::factory()->create(['is_active' => true]);
    $second = User::factory()->create(['is_active' => true, 'can_access_erp' => true, 'show_in_organization_chart' => true]);
    $this->post($this->storeLink, $this->linkData)->assertRedirect($this->statement)->assertSessionHasNoErrors();
    $before = DB::table('personnel_account_links')->sole();
    $this->postJson($this->storeLink, $this->linkData)->assertUnprocessable()->assertJsonValidationErrors('user_id');
    $this->postJson($this->storeLink, ['user_id' => $second->id, 'link_confirmed' => 1])
        ->assertUnprocessable()->assertJsonValidationErrors('user_id');
    $this->postJson(route('account-statements.personnel-link.store', $other), $this->linkData)
        ->assertUnprocessable()->assertJsonValidationErrors('user_id');
    $this->get(route('account-statements.show', $other))->assertOk()->assertSee($second->name)
        ->assertDontSee($this->employee->name);
    expect(DB::table('personnel_account_links')->sole())->toEqual($before)
        ->and(ActivityLog::where('action', 'personnel_account_link_created')->count())->toBe(1);
});

it('allows finance to release an existing link after an account is deactivated', function () {
    $this->post($this->storeLink, $this->linkData)->assertSessionHasNoErrors();
    $link = DB::table('personnel_account_links')->sole();
    $this->customer->update(['is_active' => false]);
    $this->get($this->statement)->assertOk()->assertSee('قطع اتصال')->assertDontSee('id="personnelAccountUser"', false);
    $this->delete($this->removeLink, ['link_id' => $link->id, 'reason' => 'حساب غیرفعال شد'])
        ->assertRedirect($this->statement)->assertSessionHasNoErrors();
    $this->assertDatabaseCount('personnel_account_links', 0);
    $this->postJson($this->storeLink, $this->linkData)->assertJsonValidationErrors('customer_id');
});

it('requires a removal reason and rejects a different account or stale confirmation after re-linking', function () {
    $this->post($this->storeLink, $this->linkData)->assertSessionHasNoErrors();
    $id = DB::table('personnel_account_links')->sole()->id;
    $this->deleteJson($this->removeLink, ['link_id' => $id, 'reason' => '  '])
        ->assertUnprocessable()->assertJsonValidationErrors('reason');
    $removal = ['link_id' => $id, 'reason' => 'اصلاح اتصال'];
    $other = Customer::factory()->create(['is_active' => true]);
    $this->deleteJson(route('account-statements.personnel-link.destroy', $other), $removal)
        ->assertUnprocessable()->assertJsonValidationErrors('link_id');
    $this->delete($this->removeLink, $removal)->assertRedirect($this->statement)->assertSessionHasNoErrors();
    $this->post($this->storeLink, $this->linkData)->assertSessionHasNoErrors();
    $current = DB::table('personnel_account_links')->sole();
    $this->deleteJson($this->removeLink, $removal)->assertUnprocessable()->assertJsonValidationErrors('link_id');
    expect(DB::table('personnel_account_links')->sole())->toEqual($current)
        ->and(ActivityLog::where('action', 'personnel_account_link_removed')->count())->toBe(1);
});

it('denies both mutations to an ordinary seller, an outsider and a reader with broad finance permissions', function () {
    $this->post($this->storeLink, $this->linkData)->assertSessionHasNoErrors();
    $link = DB::table('personnel_account_links')->sole();
    $other = Customer::factory()->create(['is_active' => true]);
    $candidate = User::factory()->create(['is_active' => true, 'can_access_erp' => true, 'show_in_organization_chart' => true]);
    $reader = User::factory()->create();
    $reader->assignRole(Role::findOrCreate(AccountStatementAccess::ROLE, 'web'));
    $seller = User::factory()->create(['is_seller' => true]);
    $reader->permissions()->attach(DB::table('permissions')->whereIn('key', ['page.finance.accounts', 'account_statements.adjust'])->pluck('id'));
    $this->actingAs($reader->fresh())->get(route('account-statements.show', $other))->assertOk()
        ->assertDontSee('id="personnelAccountLinkModal"', false)->assertDontSee($candidate->name);
    $this->get($this->statement)->assertOk()->assertDontSee('name="link_id"', false);
    foreach ([$reader, $seller, User::factory()->create()] as $user) {
        $this->actingAs($user->fresh())->postJson(route('account-statements.personnel-link.store', $other), [
            'user_id' => $candidate->id, 'link_confirmed' => 1,
        ])->assertForbidden();
        $this->deleteJson($this->removeLink, ['link_id' => $link->id, 'reason' => 'درخواست غیرمجاز'])->assertForbidden();
    }
    expect(DB::table('personnel_account_links')->sole())->toEqual($link)
        ->and(ActivityLog::where('action', 'personnel_account_link_removed')->count())->toBe(0);
});

it('allows an active finance-authorized seller and blocks access after deactivation', function () {
    $this->finance->update(['is_seller' => true]);
    $this->actingAs($this->finance->fresh())->post($this->storeLink, $this->linkData)
        ->assertRedirect($this->statement)->assertSessionHasNoErrors();
    $this->assertDatabaseHas('personnel_account_links', [
        'user_id' => $this->employee->id, 'customer_id' => $this->customer->id, 'linked_by' => $this->finance->id,
    ]);
    $link = DB::table('personnel_account_links')->sole();
    $this->finance->update(['is_active' => false]);
    $this->actingAs($this->finance->fresh())->delete($this->removeLink, [
        'link_id' => $link->id, 'reason' => 'تلاش پس از غیرفعال شدن',
    ])->assertRedirect(route('login'));
    expect(DB::table('personnel_account_links')->sole())->toEqual($link);
});
