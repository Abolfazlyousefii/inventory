<?php

namespace Tests\Feature;

use App\Models\AccessPermission;
use App\Models\User;
use App\Services\DashboardWorkspaceService;
use App\Services\MobileWorkspaceNavigation;
use App\Support\PermissionCatalog;
use App\Support\WarehouseVoucherAccess;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

final class MobileWorkspaceNavigationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        PermissionCatalog::syncToDatabase();
        config([
            'sales_workflow.enabled' => true,
            'sales_workflow.separate_queues' => true,
            'sales_workflow.queue_assignments' => [],
            'sales_workflow.queue_supervisors' => [],
            'call_referrals.operator_ids' => [],
            'call_referrals.manager_id' => 0,
            'personnel.archived_user_ids' => [],
        ]);
    }

    private function staff(array $permissions = [], array $fields = []): User
    {
        $user = User::factory()->create($fields + [
            'is_active' => true, 'can_access_erp' => true, 'is_seller' => false,
        ]);
        $ids = AccessPermission::whereIn('key', $permissions)->pluck('id');
        $this->assertCount(count($permissions), $ids);
        $user->permissions()->attach($ids);

        return $user;
    }

    private function items(User $user, string $route = 'dashboard'): array
    {
        return app(MobileWorkspaceNavigation::class)->forUser($user, $route);
    }

    private function path(string $url): string
    {
        return (string) parse_url($url, PHP_URL_PATH);
    }

    public function test_seller_can_open_all_five_destinations_and_the_primary_action_is_centered(): void
    {
        $user = $this->staff(['dashboard.view', 'preinvoices.create', 'preinvoices.own.view'], ['is_seller' => true]);
        $this->actingAs($user);
        $items = $this->items($user, 'preinvoice.create');
        $this->assertSame(['home', 'customers', 'create', 'orders', 'tasks'], array_column($items, 'key'));
        $this->assertSame([false, false, true, false, false], array_column($items, 'primary'));
        $this->assertSame([false, false, true, false, false], array_column($items, 'active'));
        $this->assertSame('wp-call-tasks', parse_url($items[4]['url'], PHP_URL_FRAGMENT));

        $routes = ['dashboard', 'commercial.customers.index', 'preinvoice.create', 'preinvoice.my.index', 'dashboard'];
        foreach ($items as $index => $item) {
            $this->assertSame(route($routes[$index], [], false), $this->path($item['url']));
            $this->assertNotEmpty($item['label']);
            $this->assertNotEmpty($item['icon']);
        }
        foreach (array_unique($routes) as $name) {
            $response = $this->get(route($name))->assertOk()->assertSee('id="mobile-work-nav"', false);
            foreach ($items as $item) {
                $response->assertSee('data-mobile-key="'.$item['key'].'"', false);
            }
            if ($name === 'dashboard') {
                $response->assertSee('id="wp-call-tasks"', false);
            }
        }
        $this->assertDatabaseCount('user_dashboard_preferences', 0);
    }

    public function test_dashboard_only_uses_the_same_legacy_and_page_permissions_and_hides_revoked_links(): void
    {
        $user = $this->staff(['page.dashboard', 'preinvoices.create', 'preinvoices.own.view'], ['is_seller' => true]);
        $this->actingAs($user);
        $this->assertContains('create', array_column($this->items($user), 'key'));
        $user->permissions()->detach(AccessPermission::whereIn('key', ['preinvoices.create', 'preinvoices.own.view'])->pluck('id'));
        $user = $user->fresh();
        $this->actingAs($user);
        $items = $this->items($user);
        $this->assertSame(['home', 'inbox', 'tasks'], array_column($items, 'key'));
        $this->assertSame(route('correspondence.index', [], false), $this->path($items[1]['url']));
        $this->get(route('dashboard'))->assertOk()
            ->assertSee('data-mobile-key="tasks"', false)
            ->assertDontSee('data-mobile-key="create"', false)
            ->assertDontSee('data-mobile-key="customers"', false);
        $this->get(route('preinvoice.create'))->assertForbidden();
        $this->get(route('commercial.customers.index'))->assertForbidden();
    }

    public function test_no_dashboard_access_and_inactive_accounts_cannot_receive_personal_work_links(): void
    {
        $user = $this->staff();
        $keys = array_column($this->items($user), 'key');
        $this->assertEmpty(array_intersect(['home', 'tasks', 'customers', 'create', 'orders', 'finance', 'collection', 'shipping', 'calls'], $keys));
        $this->actingAs($user)->get(route('dashboard'))->assertForbidden();
        foreach (['is_active', 'can_access_erp'] as $field) {
            $inactive = $this->staff(['dashboard.view', 'preinvoices.create'], [$field => false]);
            $this->assertSame([], $this->items($inactive));
        }
        $archived = $this->staff(['dashboard.view', 'preinvoices.create']);
        config(['personnel.archived_user_ids' => [$archived->id]]);
        $this->assertSame([], $this->items($archived));
    }

    public function test_operational_queues_follow_personal_grants_and_cannot_leak_across_roles(): void
    {
        $queues = [
            'page.sales.manager_review' => 'sales-workflow.index',
            'page.sales.preinvoice_finance_review' => 'preinvoice.draft.index',
            'page.warehouse.collection' => 'vouchers.sales.queue',
            'page.warehouse.shipping' => 'warehouse.shipping.index',
        ];
        foreach ($queues as $grant => $route) {
            $user = $this->staff(['dashboard.view']);
            config(['sales_workflow.queue_assignments' => [$grant => [$user->id]]]);
            $this->actingAs($user);
            $items = $this->items($user, $route);
            $destinations = array_map(fn ($item) => $this->path($item['url']), $items);
            foreach ($queues as $name) {
                $this->assertSame($route === $name, in_array(route($name, [], false), $destinations, true), "$grant / $name");
            }
            $this->assertNotContains('create', array_column($items, 'key'));
            $this->get(route($route))->assertOk();
        }
        $other = $this->staff();
        $other->assignRole(Role::findOrCreate('Admin', 'web'));
        $this->actingAs($other);
        $urls = array_map(fn ($item) => $this->path($item['url']), $this->items($other));
        foreach ($queues as $name) {
            $this->assertNotContains(route($name, [], false), $urls);
        }
    }

    public function test_support_sees_the_contact_desk_and_cannot_inherit_sales_or_warehouse_actions(): void
    {
        $operator = $this->staff(['dashboard.view', 'commercial.satisfaction.manage']);
        config(['call_referrals.operator_ids' => [$operator->id]]);
        $this->actingAs($operator);
        $items = array_column($this->items($operator, 'commercial.satisfaction.index'), null, 'key');
        $this->assertArrayHasKey('calls', $items);
        $this->assertTrue($items['calls']['active']);
        $this->assertSame(route('commercial.satisfaction.index', [], false), $this->path($items['calls']['url']));
        $this->assertEmpty(array_intersect(['create', 'finance', 'shipping', 'collection'], array_keys($items)));
        $this->get(route('commercial.satisfaction.index'))->assertOk()->assertSee('data-mobile-key="calls"', false);
        $this->assertDatabaseCount('customer_call_plan_entries', 0);
    }

    public function test_non_sales_warehouse_restriction_overrides_a_queue_assignment(): void
    {
        $user = $this->staff(['dashboard.view']);
        $user->assignRole(Role::findOrCreate(WarehouseVoucherAccess::ROLE, 'web'));
        config(['sales_workflow.queue_assignments' => ['page.warehouse.collection' => [$user->id]]]);
        $this->actingAs($user);
        $this->assertNotContains('collection', array_column($this->items($user), 'key'));
        $this->get(route('vouchers.sales.queue'))->assertForbidden();
    }

    public function test_operational_responsibilities_take_priority_over_an_old_seller_flag(): void
    {
        $sales = ['dashboard.view', 'preinvoices.create', 'preinvoices.own.view'];
        $support = $this->staff([...$sales, 'commercial.satisfaction.manage'], ['is_seller' => true]);
        $dispatch = $this->staff($sales, ['department' => 'انبار', 'is_seller' => true]);
        $finance = $this->staff($sales, ['department' => 'مالی', 'is_seller' => true]);
        config([
            'call_referrals.operator_ids' => [$support->id],
            'sales_workflow.queue_assignments' => [
                'page.warehouse.shipping' => [$dispatch->id],
                'page.sales.preinvoice_finance_review' => [$finance->id],
            ],
        ]);
        foreach (['calls' => $support, 'shipping' => $dispatch, 'finance' => $finance] as $expected => $staff) {
            $this->actingAs($staff);
            $items = $this->items($staff);
            $this->assertSame([$expected], array_column(array_filter($items, fn ($item) => $item['primary']), 'key'));
            $this->assertSame($expected, $items[intdiv(count($items), 2)]['key']);
            $layout = app(DashboardWorkspaceService::class)->layout($staff);
            $this->assertSame($items[intdiv(count($items), 2)]['route'], $layout['selected'][0]);
        }
        $this->actingAs($support)
            ->putJson(route('dashboard.preferences.update'), ['shortcuts' => ['commercial.customers.index', 'commercial.satisfaction.index']])
            ->assertOk();
        $this->assertSame(['commercial.customers.index', 'commercial.satisfaction.index'],
            app(DashboardWorkspaceService::class)->layout($support)['selected']);
        $this->actingAs($dispatch)
            ->putJson(route('dashboard.preferences.update'), ['shortcuts' => ['commercial.satisfaction.index']])
            ->assertUnprocessable();
    }

    public function test_assigned_finance_reviewer_without_department_keeps_finance_first_even_with_general_admin_access(): void
    {
        $user = $this->staff(['dashboard.view', 'commercial.sales_activity.view'], ['department' => null]);
        $user->assignRole(Role::findOrCreate('Admin', 'web'));
        config(['sales_workflow.queue_assignments' => ['page.sales.preinvoice_finance_review' => [$user->id]]]);
        $this->actingAs($user);
        $this->assertSame('finance', collect($this->items($user))->firstWhere('primary', true)['key']);
        config(['sales_workflow.queue_assignments' => []]);
        $this->assertNotContains('finance', array_column($this->items($user), 'key'));
    }
}
