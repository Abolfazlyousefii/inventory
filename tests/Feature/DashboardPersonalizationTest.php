<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\DashboardWorkspaceService;
use App\Support\PermissionCatalog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class DashboardPersonalizationTest extends TestCase
{
    use RefreshDatabase;

    private function owner(): User
    {
        $user = User::factory()->create(['is_active' => true, 'can_access_erp' => true]);
        $user->assignRole(Role::findOrCreate('Owner', 'web'));
        return $user;
    }

    public function test_order_and_empty_selection_persist_only_for_the_authenticated_user(): void
    {
        $a = $this->owner(); $b = $this->owner();
        $ids = ['products.index', 'preinvoice.create'];
        $this->actingAs($a)->putJson(route('dashboard.preferences.update'), ['shortcuts' => $ids])->assertOk()->assertJsonPath('selected', $ids);
        $this->assertSame($ids, app(DashboardWorkspaceService::class)->layout($a->fresh())['selected']);
        $this->assertNotSame($ids, app(DashboardWorkspaceService::class)->layout($b)['selected']);
        $this->actingAs($a)->get(route('dashboard'))->assertOk()->assertViewHas('workspaceLayout', fn ($layout) => $layout['selected'] === $ids);
        $this->putJson(route('dashboard.preferences.update'), ['shortcuts' => []])->assertOk();
        $this->assertSame([], app(DashboardWorkspaceService::class)->layout($a->fresh())['selected']);
        $this->assertDatabaseCount('user_dashboard_preferences', 1);
    }

    public function test_tampering_duplicates_and_invalid_payloads_do_not_overwrite_preferences(): void
    {
        $a = $this->owner(); $b = $this->owner();
        $this->actingAs($a)->putJson(route('dashboard.preferences.update'), ['shortcuts' => ['products.index']])->assertOk();
        foreach ([['shortcuts' => ['products.index', 'products.index']], ['shortcuts' => ['not.a.real.route']],
            ['shortcuts' => ['products.index'], 'user_id' => $b->id], ['shortcuts' => null], [], ['shortcuts' => ['bad' => 'products.index']]] as $payload) {
            $this->putJson(route('dashboard.preferences.update'), $payload)->assertUnprocessable();
        }
        $this->assertSame(['products.index'], app(DashboardWorkspaceService::class)->layout($a)['selected']);
        $this->assertDatabaseMissing('user_dashboard_preferences', ['user_id' => $b->id]);
    }

    public function test_revoked_permissions_are_filtered_from_existing_settings_and_cannot_be_saved(): void
    {
        PermissionCatalog::syncToDatabase();
        $user = User::factory()->create(['is_active' => true, 'can_access_erp' => true]);
        $role = Role::findOrCreate('PersonalWorkspaceReader', 'web');
        $role->givePermissionTo(Permission::whereIn('key', ['page.dashboard', 'page.products'])->get());
        $user->assignRole($role);
        $this->actingAs($user)->putJson(route('dashboard.preferences.update'), ['shortcuts' => ['products.index']])->assertOk();
        $this->putJson(route('dashboard.preferences.update'), ['shortcuts' => ['finance.reports.index']])->assertUnprocessable();
        $role->revokePermissionTo(Permission::where('key', 'page.products')->firstOrFail());
        $user = $user->fresh();
        $this->assertSame([], app(DashboardWorkspaceService::class)->layout($user)['selected']);
        $this->actingAs($user)->putJson(route('dashboard.preferences.update'), ['shortcuts' => ['products.index']])->assertUnprocessable();
    }

    public function test_guest_and_user_without_dashboard_access_cannot_save(): void
    {
        $this->putJson(route('dashboard.preferences.update'), ['shortcuts' => []])->assertUnauthorized();
        $this->actingAs(User::factory()->create())->putJson(route('dashboard.preferences.update'), ['shortcuts' => []])->assertForbidden();
        $this->assertDatabaseCount('user_dashboard_preferences', 0);
    }

    public function test_catalog_preserves_special_calendar_and_personnel_authorization(): void
    {
        $owner = $this->owner();
        $service = app(DashboardWorkspaceService::class);
        $owner->assignRole(Role::findOrCreate('finance', 'web'));
        $this->assertContains('finance.saeidian-cheques.index', array_column($service->catalog($owner), 'route'));
        $staff = User::factory()->create(['is_active' => true, 'can_access_erp' => true]);
        $this->assertNotContains('finance.saeidian-cheques.index', array_column($service->catalog($staff), 'route'));
        $this->assertNotContains('personnel.leaves.index', array_column($service->catalog($staff), 'route'));
    }

    public function test_defaults_reset_and_rendered_fixture_use_real_accessible_destinations(): void
    {
        $this->withoutVite();
        $owner = $this->owner();$owner->assignRole(Role::findOrCreate('finance', 'web'));
        $service = app(DashboardWorkspaceService::class);
        $defaults = $service->layout($owner)['defaults'];
        $this->actingAs($owner)->putJson(route('dashboard.preferences.update'), ['shortcuts' => []])->assertOk();
        $this->putJson(route('dashboard.preferences.update'), ['shortcuts' => $defaults])->assertOk();
        $response = $this->get(route('dashboard'))->assertOk()->assertSee('شخصی‌سازی')->assertSee('id="wp-drawer"', false);
        foreach ($service->catalog($owner) as $card) {
            $this->assertNotEmpty($card['url']);
        }
        file_put_contents(base_path('tmp/personal-workspace-fixture.html'), $response->getContent());
        $this->assertSame($defaults, $service->layout($owner)['selected']);
    }
}
