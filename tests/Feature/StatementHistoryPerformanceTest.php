<?php

use App\Models\ActivityLog;
use App\Models\Customer;
use App\Models\User;
use App\Services\CustomerAdjustmentHistory;
use App\Services\Sync\SiteCustomersSyncService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

it('keeps customer sync timestamps and real changes without logging an automatic heartbeat as an edit', function () {
    config(['services.site.base_url' => 'https://store.test']);
    $customer = ['id' => 999, 'username' => '09123456879', 'first_name' => 'سارا'];
    $response = fn ($row) => ['success' => true, 'result' => ['data' => [$row]]];
    Http::fake(['store.test/*' => Http::sequence()
        ->push($response($customer))
        ->push($response($customer))
        ->push($response([...$customer, 'last_name' => 'امیری']))]);
    $service = app(SiteCustomersSyncService::class);
    expect($service->syncAll()['created'])->toBe(1);
    $person = Customer::where('site_customer_id', '999')->sole();
    $synced = $person->synced_at;
    $events = ActivityLog::where('subject_type', Customer::class)->where('subject_id', $person->id);
    expect((clone $events)->where('action', 'created')->count())->toBe(1);
    $this->travel(1)->minute();
    expect($service->syncAll()['updated'])->toBe(1)
        ->and($person->refresh()->synced_at->gt($synced))->toBeTrue()
        ->and((clone $events)->where('action', 'updated')->count())->toBe(0);
    $this->travel(1)->minute();
    expect($service->syncAll()['updated'])->toBe(1)
        ->and((clone $events)->where('action', 'updated')->sole()->properties['changes']['last_name'])->toBe('امیری');
    $this->actingAs(User::factory()->create());
    $person->refresh()->update(['synced_at' => now()->addMinute()]);
    expect((clone $events)->where('action', 'updated')->count())->toBe(2);
});

it('reuses only historical ids, keeps edits and late inserts visible and preserves customer scope and pagination', function () {
    $customer = Customer::factory()->create();
    $other = Customer::factory()->create();
    $log = ['subject_type' => Customer::class, 'subject_id' => $customer->id, 'action' => 'updated',
        'description' => 'sync', 'occurred_at' => now()];
    for ($i = 0; $i < 10; $i++) {
        DB::table('activity_logs')->insert(array_fill(0, 100, $log));
    }
    $row = [...$log, 'action' => 'customer_balance_adjusted'];
    foreach (range(1, 12) as $i) {
        DB::table('activity_logs')->insert(['id' => 2000 + $i, ...$row]);
    }
    DB::table('activity_logs')->insert(['id' => 5000, ...$log]);
    DB::table('activity_logs')->insert(['id' => 100001, ...$row, 'subject_id' => $other->id]);
    $service = app(CustomerAdjustmentHistory::class);
    $page = $service->forCustomer($customer);
    expect($page->total())->toBe(12)->and($page->modelKeys())->toBe(range(2012, 2003));
    $doc = ActivityLog::findOrFail(2012);
    $doc->update(['properties' => ['deleted_at' => '2026-12-30']]);
    DB::table('activity_logs')->insert(['id' => 100002, ...$row]);
    DB::enableQueryLog();
    DB::flushQueryLog();
    $page = $service->forCustomer($customer);
    $queries = collect(DB::getQueryLog())->pluck('query');
    DB::disableQueryLog();
    expect($page->total())->toBe(13)->and($page->modelKeys())->toBe([100002, ...range(2012, 2004)])
        ->and($page[1]->properties['deleted_at'])->toBe('2026-12-30')
        ->and($queries->contains(fn ($sql) => str_contains($sql, 'action') && str_contains($sql, '<=')))->toBeFalse();
    DB::table('activity_logs')->insert(['id' => 3000, ...$row]);
    expect($service->forCustomer($customer)->total())->toBe(14);
    request()->query->set('adjustments_page', 2);
    $next = $service->forCustomer($customer);
    expect($next->currentPage())->toBe(2)->and($next->modelKeys())->toBe([2004, 2003, 2002, 2001]);
    DB::table('activity_logs')->where('id', 2002)->delete();
    Cache::shouldReceive('get')->andThrow(new RuntimeException('Cache offline'));
    expect($service->forCustomer($customer)->modelKeys())->toBe([2004, 2003, 2001]);
});

it('does not load hidden adjustment history for the printable statement', function () {
    $this->withoutVite();
    $actor = User::factory()->create();
    $actor->assignRole(Role::findOrCreate('Owner', 'web'));
    $customer = Customer::factory()->create();
    $this->actingAs($actor)->get(route('account-statements.show', [$customer, 'print' => 1]))
        ->assertOk()->assertViewIs('account-statements.print')->assertViewHas('adjustments', fn ($value) => $value === null);
});

it('defers a large panel without delaying or hiding the ledger, and checks access on every read', function () {
    $this->withoutVite();
    $customer = Customer::factory()->create(['opening_balance' => 13500]);
    $other = Customer::factory()->create();
    $row = ['subject_type' => Customer::class, 'subject_id' => $customer->id, 'action' => 'updated',
        'description' => 'sync', 'occurred_at' => now()];
    for ($i = 0; $i < 10; $i++) {
        DB::table('activity_logs')->insert(array_fill(0, 100, $row));
    }
    foreach ([$customer, $other] as $person) {
        ActivityLog::create([...$row, 'subject_id' => $person->id, 'action' => 'customer_balance_adjusted',
            'properties' => ['reason' => $person->is($customer) ? 'نمونه اصلاح حساب هدف' : 'سند حساب دیگر']]);
    }
    $url = route('account-statements.show', $customer);
    $headers = ['X-Statement-Section' => 'adjustments'];
    $this->getJson($url, $headers)->assertUnauthorized();
    $owner = User::factory()->create();
    $owner->assignRole(Role::findOrCreate('Owner', 'web'));
    $this->actingAs($owner);
    DB::enableQueryLog();
    DB::flushQueryLog();
    $this->get($url)->assertOk()->assertViewHas('netBalance', 13500)
        ->assertSee('data-adjustments-placeholder', false)->assertSee('adjustments_page=1')
        ->assertDontSee('نمونه اصلاح حساب هدف')->assertSee('id="balanceAdjustmentModal"', false);
    $historyScans = collect(DB::getQueryLog())->filter(fn ($query) =>
        in_array('customer_balance_adjusted', $query['bindings'], true) && !str_contains($query['query'], '0 = 1'));
    DB::disableQueryLog();
    expect($historyScans)->toBeEmpty();
    $fragment = $this->getJson($url.'?adjustments_page=1', $headers)->assertOk()->assertJsonPath('count', 1);
    expect($fragment->json('html'))->toContain('نمونه اصلاح حساب هدف', 'ویرایش / حذف')
        ->not->toContain('سند حساب دیگر', 'balanceAdjustmentModal');
    $this->get($url.'?adjustments_page=1')->assertOk()->assertSee('نمونه اصلاح حساب هدف')
        ->assertDontSee('data-adjustments-placeholder', false);
    $reader = User::factory()->create();
    $role = Role::findOrCreate('Org:finance.account_statements_readonly', 'web');
    $role->givePermissionTo(\Spatie\Permission\Models\Permission::where('key', 'page.finance.account_statements_readonly')->firstOrFail());
    $reader->assignRole($role);
    $html = $this->actingAs($reader)->getJson($url, $headers)->assertOk()->json('html');
    expect($html)->toContain('نمونه اصلاح حساب هدف')->not->toContain('ویرایش / حذف', 'سند حساب دیگر');
});
