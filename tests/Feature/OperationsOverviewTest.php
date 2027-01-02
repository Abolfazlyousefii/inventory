<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Purchase;
use App\Models\Supplier;
use App\Models\User;
use App\Support\PageAccessCatalog;
use App\Support\PermissionCatalog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class OperationsOverviewTest extends TestCase
{
    use RefreshDatabase;

    private const TABS = ['purchases', 'shipping', 'returns', 'suppliers'];

    protected function setUp(): void
    {
        parent::setUp();
        PermissionCatalog::syncToDatabase();
    }

    private function grant(User $user, array $tabs): void
    {
        $keys = array_map(fn ($tab) => 'page.finance.oversight.'.$tab, $tabs);
        $user->permissions()->attach(Permission::whereIn('key', $keys)->pluck('id'));
        $user->unsetRelation('permissions');
    }

    public function test_existing_finance_role_does_not_grant_access_or_change_when_adding_individual_view_permissions(): void
    {
        $role = Role::findOrCreate('Accountant', 'web');
        $role->givePermissionTo(Permission::where('key', 'page.finance.accounts')->firstOrFail());
        $user = User::factory()->create();
        $user->assignRole($role);
        $existing = [
            'stock_in.view', 'stock_in.create', 'stock_in.export',
            'sales_returns.view', 'sales_returns.create', 'sales_returns.apply',
            'suppliers.view', 'suppliers.create',
        ];
        $user->permissions()->attach(Permission::whereIn('key', $existing)->pluck('id'));
        $other = User::factory()->create();
        $other->assignRole($role);
        $before = $role->permissions()->pluck('key')->all();
        $this->actingAs($user)->get(route('finance.oversight.index'))->assertForbidden();
        foreach (self::TABS as $tab) {
            $this->get(route('finance.oversight.'.$tab))->assertForbidden();
        }
        $this->grant($user, self::TABS);
        $this->actingAs($user->fresh())->get(route('finance.oversight.index'))
            ->assertRedirect(route('finance.oversight.purchases'));
        foreach (self::TABS as $tab) {
            $this->get(route('finance.oversight.'.$tab))->assertOk()->assertSee('فقط مشاهده')
                ->assertSee(route('finance.oversight.index'))->assertSee('تأمین‌کنندگان')
                ->assertHeader('Cache-Control', 'no-store, private');
            $this->post(route('finance.oversight.'.$tab))->assertStatus(405);
        }
        $this->assertSame($before, $role->fresh()->permissions()->pluck('key')->all());
        $this->assertTrue(PageAccessCatalog::userCan($user->fresh(), 'page.finance.accounts'));
        $this->assertCount(count($existing) + 4, $user->permissions()->get());
        foreach ($existing as $key) {
            $this->assertTrue($user->fresh()->hasPermission($key), $key);
        }
        $this->assertFalse(PageAccessCatalog::userCanRoute($user->fresh(), 'warehouse.shipping.ship'));
        $this->actingAs($other)->get(route('finance.oversight.index'))->assertForbidden();
    }

    public function test_all_four_tabs_alone_do_not_grant_operational_permissions(): void
    {
        $role = Role::findOrCreate('ReviewOnly', 'web');
        $role->givePermissionTo(Permission::whereIn('key', array_map(
            fn ($tab) => 'page.finance.oversight.'.$tab, self::TABS
        ))->get());
        $user = User::factory()->create();
        $user->assignRole($role);
        $this->actingAs($user);
        foreach (self::TABS as $tab) {
            $this->get(route('finance.oversight.'.$tab))->assertOk();
        }
        foreach (['purchases.create', 'suppliers.store', 'warehouse.shipping.index',
            'warehouse.shipping.ship', 'vouchers.return-from-sale.create'] as $route) {
            $this->assertNotNull(app('router')->getRoutes()->getByName($route), $route);
            $this->assertFalse(PageAccessCatalog::userCanRoute($user, $route), $route);
        }
    }

    public function test_read_only_shipping_does_not_open_warehouse_or_other_tabs_or_their_partial_views(): void
    {
        $user = User::factory()->create();
        $this->grant($user, ['shipping']);
        $this->actingAs($user)->get(route('finance.oversight.index'))->assertRedirect(route('finance.oversight.shipping'));
        $this->get(route('finance.oversight.shipping'))->assertOk()->assertSee(route('finance.oversight.index'))
            ->assertDontSee(route('finance.oversight.purchases'))->assertDontSee(route('finance.oversight.suppliers'));
        $this->get(route('warehouse.shipping.index'))->assertForbidden();
        $this->assertFalse(PageAccessCatalog::userCanRoute($user, 'warehouse.shipping.ship'));
        foreach (['purchases', 'returns', 'suppliers'] as $otherTab) {
            $this->get(route('finance.oversight.'.$otherTab, ['detail'=>1]), ['X-Overview-Detail'=>'1'])->assertForbidden();
        }
    }

    public function test_detail_links_need_both_permissions_and_filters_survive_the_round_trip(): void
    {
        $supplier = Supplier::create(['name'=>'آزمایش 721', 'phone'=>'09120000000']);
        $purchase = Purchase::create(['supplier_id'=>$supplier->id, 'purchased_at'=>now(), 'total_amount'=>1850000]);
        $user = User::factory()->create();
        $this->grant($user, ['suppliers']);
        $details = route('finance.oversight.suppliers', ['detail'=>$supplier->id]);
        $header = ['X-Overview-Detail'=>'1'];
        $this->actingAs($user)->get($details, $header)->assertOk()->assertSee('op-doc-title')
            ->assertDontSee('op-tabs')->assertDontSee(route('finance.oversight.purchases'))->assertSee('۱٬۸۵۰٬۰۰۰');
        $this->grant($user, ['purchases']);
        $this->actingAs($user->fresh())->get($details, $header)->assertOk()
            ->assertSee(route('finance.oversight.purchases', ['detail'=>$purchase->id]));
        $this->get(route('finance.oversight.purchases', ['q'=>'۷۲۱', 'from'=>'۱۴۰۰/۰۱/۰۱']))
            ->assertOk()->assertSee('آزمایش ۷۲۱')->assertSee('۱٬۸۵۰٬۰۰۰');
        $this->get(route('finance.oversight.purchases', ['q'=>'721','detail'=>$purchase->id]))
            ->assertOk()->assertSee(route('finance.oversight.purchases', ['q'=>'721']))->assertSee('بازگشت به فهرست');
        $this->get(route('finance.oversight.purchases', ['detail'=>99999]), $header)->assertNotFound();
    }

    public function test_rejects_invalid_ranges_status_and_non_scalar_query_parameters(): void
    {
        $user = User::factory()->create();
        $this->grant($user, ['returns']);
        $this->actingAs($user);
        foreach ([['from'=>'۱۴۰۴/۰۲/۱۳','to'=>'۱۴۰۴/۰۲/۱۲'], ['to'=>'۱۴۰۴/۰۹/۳۱'],
            ['status'=>'unknown'], ['q'=>['x']], ['detail'=>0], ['page'=>-1]] as $params) {
            $this->get(route('finance.oversight.returns', $params))->assertStatus(422)->assertSee('op-alert');
        }
    }
}
