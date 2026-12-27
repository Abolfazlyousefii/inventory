<?php

namespace Tests\Feature;

use App\Models\AccessPermission;
use App\Models\SalesQuotaApproval;
use App\Models\User;
use App\Services\SalesActivity\Access;
use App\Services\SalesQuotaAccess;
use App\Support\PermissionCatalog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class SalesQuotaAccessTest extends TestCase
{
    use RefreshDatabase;

    private SalesQuotaAccess $access;

    protected function setUp(): void
    {
        parent::setUp();
        PermissionCatalog::syncToDatabase();
        $this->access = app(SalesQuotaAccess::class);
    }

    private function person(array $attributes = [], array $grants = []): User
    {
        $user = User::factory()->create($attributes + [
            'is_active' => true, 'can_access_erp' => true, 'profile_contact_phone' => null,
        ]);
        if ($grants) {
            $user->permissions()->attach(AccessPermission::whereIn('key', $grants)->pluck('id')->all());
        }

        return $user->fresh();
    }

    public function test_only_active_erp_user_with_explicit_direct_permission_and_activity_access_can_approve(): void
    {
        $manager = $this->person(['phone' => '09120000000']);
        $this->assertFalse($this->access->canApprove($manager));
        $manager->permissions()->attach(AccessPermission::where('key', SalesQuotaAccess::APPROVE_PERMISSION)->firstOrFail()->id);
        $this->assertFalse($this->access->canApprove($manager->fresh()));
        $manager->permissions()->attach(AccessPermission::where('key', Access::VIEW)->firstOrFail()->id);
        $this->assertTrue($this->access->canApprove($manager->fresh()));

        $manager->update(['can_access_erp' => false]);
        $this->assertFalse($this->access->canApprove($manager->fresh()));
        $manager->update(['can_access_erp' => true, 'is_active' => false]);
        $this->assertFalse($this->access->canApprove($manager->fresh()));
    }

    public function test_role_only_approval_grant_is_insufficient_even_for_an_activity_viewer(): void
    {
        $viewer = $this->person([], [Access::VIEW]);
        $role = Role::findOrCreate('QuotaTestRole', 'web');
        $role->givePermissionTo(Permission::where('key', SalesQuotaAccess::APPROVE_PERMISSION)->firstOrFail());
        $viewer->assignRole($role);

        $this->assertTrue($viewer->fresh()->hasPermission(SalesQuotaAccess::APPROVE_PERMISSION));
        $this->assertFalse($this->access->canApprove($viewer->fresh()));
    }

    public function test_approver_list_excludes_accounts_without_activity_view_or_a_valid_mobile_number(): void
    {
        $grants = [SalesQuotaAccess::APPROVE_PERMISSION, Access::VIEW];
        $valid = $this->person(['phone' => '09120000000'], $grants);
        $invalid = $this->person(['phone' => null], $grants);
        $noView = $this->person([], [SalesQuotaAccess::APPROVE_PERMISSION]);

        $ids = $this->access->approvers()->pluck('id')->all();
        $this->assertContains($valid->id, $ids);
        $this->assertNotContains($invalid->id, $ids);
        $this->assertNotContains($noView->id, $ids);
    }

    public function test_assigned_manager_can_review_nested_requesters_but_never_self_or_an_outside_party(): void
    {
        $manager = $this->person([], [Access::VIEW, Access::ALL, SalesQuotaAccess::APPROVE_PERMISSION]);
        $supervisor = $this->person(['manager_id' => $manager->id]);
        $operator = $this->person(['manager_id' => $supervisor->id, 'is_seller' => false], ['page.sales.preinvoices']);
        $seller = $this->person(['manager_id' => $manager->id, 'is_seller' => true]);
        $outsider = $this->person(['is_seller' => true]);

        $this->assertTrue($this->access->canRequest($operator));
        $this->assertFalse($this->access->canRequest($outsider));
        $this->assertTrue($this->access->covers($manager, $operator->id, null));
        $this->assertTrue($this->access->covers($manager, $operator->id, $seller->id));
        $this->assertFalse($this->access->covers($manager, $manager->id, $seller->id));
        $this->assertFalse($this->access->covers($manager, $operator->id, $manager->id));
        $this->assertFalse($this->access->covers($manager, $outsider->id, $seller->id));
        $this->assertFalse($this->access->covers($manager, $operator->id, $outsider->id));

        $approval = new SalesQuotaApproval([
            'approver_id' => $manager->id, 'requester_id' => $operator->id, 'seller_id' => $seller->id,
        ]);
        $this->assertTrue($this->access->canReviewRequest($manager, $approval));
        $approval->approver_id = $supervisor->id;
        $this->assertFalse($this->access->canReviewRequest($manager, $approval));
        $approval->approver_id = $manager->id;
        $supervisor->update(['manager_id' => $outsider->id]);
        $this->assertFalse($this->access->canReviewRequest($manager, $approval));
    }
}
