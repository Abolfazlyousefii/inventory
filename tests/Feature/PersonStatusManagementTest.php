<?php

namespace Tests\Feature;

use App\Models\ActivityLog;
use App\Models\Customer;
use App\Models\Supplier;
use App\Models\User;
use App\Support\PermissionCatalog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class PersonStatusManagementTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();

        PermissionCatalog::syncToDatabase();

        foreach (['ITManager', 'ITUser', 'finance', 'Finance', 'Accountant'] as $legacyRole) {
            Role::findOrCreate($legacyRole, 'web');
        }

        app(\Database\Seeders\RoleSeeder::class)->run();
    }

    private function actor(string $roleName, array $attributes = []): User
    {
        $user = User::factory()->create($attributes + [
            'is_active' => true,
            'can_access_erp' => true,
        ]);
        $user->assignRole(Role::findOrCreate($roleName, 'web'));

        return $user;
    }

    private function customer(array $attributes = []): Customer
    {
        return Customer::factory()->create($attributes);
    }

    private function changeStatus(User $actor, Customer $customer, string $status, string $reason = 'بررسی واحد مالی')
    {
        return $this->actingAs($actor)->patch(
            route('persons.status.update', 'customer-'.$customer->id),
            ['status' => $status, 'reason' => $reason]
        );
    }

    public function test_finance_manager_accountant_and_system_admin_can_deactivate_and_reactivate_customers_with_audit_history(): void
    {
        foreach (['finance_manager', 'accountant', 'system_admin'] as $roleName) {
            $actor = $this->actor($roleName);
            $customer = $this->customer(['first_name' => 'مشتری '.$roleName, 'is_active' => true]);

            $this->changeStatus($actor, $customer, 'inactive', 'محدودیت اعتباری')
                ->assertRedirect(route('persons.index'));

            $this->assertFalse($customer->fresh()->is_active);
            $this->assertDatabaseHas('activity_logs', [
                'user_id' => $actor->id,
                'action' => 'customer_status_changed',
                'subject_type' => Customer::class,
                'subject_id' => $customer->id,
            ]);

            $deactivation = ActivityLog::query()
                ->where('subject_type', Customer::class)
                ->where('subject_id', $customer->id)
                ->where('action', 'customer_status_changed')
                ->latest('id')
                ->firstOrFail();

            $this->assertSame('active', $deactivation->properties['old_status']);
            $this->assertSame('inactive', $deactivation->properties['new_status']);
            $this->assertSame('محدودیت اعتباری', $deactivation->properties['reason']);

            $this->changeStatus($actor, $customer->fresh(), 'active', 'تأیید مجدد واحد مالی')
                ->assertRedirect(route('persons.index'));

            $this->assertTrue($customer->fresh()->is_active);
            $this->assertSame(2, ActivityLog::query()
                ->where('subject_type', Customer::class)
                ->where('subject_id', $customer->id)
                ->where('action', 'customer_status_changed')
                ->count());
        }
    }

    public function test_legacy_finance_and_it_manager_roles_receive_the_same_status_management_capability(): void
    {
        foreach (['finance', 'Finance', 'Accountant', 'ITManager', 'ITUser'] as $roleName) {
            $actor = $this->actor($roleName);
            $customer = $this->customer();

            $this->changeStatus($actor, $customer, 'inactive')
                ->assertRedirect(route('persons.index'));

            $this->assertFalse($customer->fresh()->is_active, $roleName);
        }
    }

    public function test_sales_roles_cannot_manage_customer_status_even_with_a_direct_user_permission(): void
    {
        $actor = $this->actor('sales_user');
        $permissionId = DB::table('permissions')->where('key', 'customers.status.manage')->value('id');

        $this->assertNotNull($permissionId);
        DB::table('user_permissions')->insert([
            'user_id' => $actor->id,
            'permission_id' => $permissionId,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $customer = $this->customer(['is_active' => true]);

        $response = $this->changeStatus($actor, $customer, 'inactive');
        $this->assertContains($response->getStatusCode(), [302, 403]);

        $this->assertTrue($customer->fresh()->is_active);
        $this->assertDatabaseMissing('activity_logs', [
            'action' => 'customer_status_changed',
            'subject_type' => Customer::class,
            'subject_id' => $customer->id,
        ]);
    }

    public function test_sales_manager_can_view_customer_directory_but_does_not_see_status_controls(): void
    {
        $customer = $this->customer(['first_name' => 'مشتری فقط نمایشی']);

        $response = $this->actingAs($this->actor('sales_manager'))
            ->get(route('persons.index'))
            ->assertOk()
            ->assertSee('مشتری فقط نمایشی');

        $this->assertDoesNotMatchRegularExpression('/<button\\b[^>]*data-person-status-toggle/', $response->getContent());
    }

    public function test_finance_and_system_roles_can_open_the_directory_and_see_status_controls(): void
    {
        $customer = $this->customer(['first_name' => 'مشتری قابل مدیریت']);

        foreach (['finance_manager', 'accountant', 'system_admin'] as $roleName) {
            $response = $this->actingAs($this->actor($roleName))
                ->get(route('persons.index'))
                ->assertOk()
                ->assertSee('مشتری قابل مدیریت');

            $this->assertMatchesRegularExpression('/<button\\b[^>]*data-person-status-toggle/', $response->getContent());
        }
    }

    public function test_status_changes_require_a_reason_and_preserve_balance_and_customer_assignment(): void
    {
        $actor = $this->actor('finance_manager');
        $seller = User::factory()->create(['is_active' => true, 'can_access_erp' => true]);
        $customer = $this->customer([
            'is_active' => true,
            'opening_balance' => 987654,
        ]);
        $assignment = $customer->assignment()->create([
            'seller_id' => $seller->id,
            'version' => 4,
        ]);
        $ledgerCount = $customer->ledgers()->count();

        $this->changeStatus($actor, $customer, 'inactive', '')
            ->assertSessionHasErrors('reason');

        $this->assertTrue($customer->fresh()->is_active);
        $this->assertSame(987654, (int) $customer->fresh()->opening_balance);
        $this->assertSame($assignment->seller_id, $customer->fresh()->assignment->seller_id);
        $this->assertSame($ledgerCount, $customer->fresh()->ledgers()->count());

        $this->changeStatus($actor, $customer, 'inactive', 'محدودیت اعتباری')
            ->assertRedirect(route('persons.index'));

        $this->assertFalse($customer->fresh()->is_active);
        $this->assertSame(987654, (int) $customer->fresh()->opening_balance);
        $this->assertSame($assignment->seller_id, $customer->fresh()->assignment->seller_id);
        $this->assertSame($assignment->version, $customer->fresh()->assignment->version);
        $this->assertSame($ledgerCount, $customer->fresh()->ledgers()->count());
    }

    public function test_supplier_only_person_cannot_be_deactivated_through_customer_status_endpoint(): void
    {
        $actor = $this->actor('finance_manager');
        $supplier = Supplier::create(['name' => 'تأمین‌کننده مستقل', 'phone' => '09123456789']);

        $this->actingAs($actor)
            ->patch(route('persons.status.update', 'supplier-'.$supplier->id), [
                'status' => 'inactive',
                'reason' => 'درخواست مالی',
            ])
            ->assertNotFound();

        $this->assertModelExists($supplier->fresh());
        $this->assertDatabaseMissing('activity_logs', [
            'action' => 'customer_status_changed',
            'subject_type' => Supplier::class,
            'subject_id' => $supplier->id,
        ]);
    }

    public function test_repeating_the_current_status_is_idempotent_and_does_not_add_audit_noise(): void
    {
        $actor = $this->actor('accountant');
        $customer = $this->customer(['is_active' => false]);

        $this->changeStatus($actor, $customer, 'inactive', 'ثبت مجدد وضعیت')
            ->assertRedirect(route('persons.index'));

        $this->assertFalse($customer->fresh()->is_active);
        $this->assertSame(0, ActivityLog::query()
            ->where('subject_type', Customer::class)
            ->where('subject_id', $customer->id)
            ->where('action', 'customer_status_changed')
            ->count());
    }

    public function test_inactive_erp_users_cannot_change_status_even_if_they_have_an_allowed_role(): void
    {
        $actor = $this->actor('finance_manager', ['is_active' => false]);
        $customer = $this->customer(['is_active' => true]);

        $response = $this->changeStatus($actor, $customer, 'inactive');
        $this->assertContains($response->getStatusCode(), [302, 403]);

        $this->assertTrue($customer->fresh()->is_active);
    }

    public function test_status_management_permission_is_granted_only_to_the_approved_role_groups(): void
    {
        $permission = DB::table('permissions')->where('key', 'customers.status.manage')->first();
        $this->assertNotNull($permission);

        foreach (['system_admin', 'finance_manager', 'accountant', 'ITManager', 'ITUser', 'finance', 'Finance', 'Accountant'] as $roleName) {
            $role = Role::findByName($roleName, 'web');
            $this->assertTrue(DB::table('role_has_permissions')
                ->where('role_id', $role->id)
                ->where('permission_id', $permission->id)
                ->exists(), $roleName);
        }

        foreach (['sales_user', 'sales_manager', 'warehouse_manager', 'warehouse_operator', 'purchasing_user'] as $roleName) {
            $role = Role::findByName($roleName, 'web');
            $this->assertFalse(DB::table('role_has_permissions')
                ->where('role_id', $role->id)
                ->where('permission_id', $permission->id)
                ->exists(), $roleName);
        }
    }
    public function test_sales_users_cannot_change_status_through_the_legacy_customer_update_endpoint(): void
    {
        $actor = $this->actor('sales_user');
        $customer = $this->customer([
            'name' => 'مشتری ویرایش قدیمی',
            'is_active' => true,
        ]);
        $customer->phones()->create([
            'phone' => $customer->mobile,
            'is_primary' => true,
        ]);

        $this->actingAs($actor)->put(route('customers.update', $customer), [
            'name' => 'مشتری ویرایش‌شده',
            'phones' => [['phone' => $customer->mobile]],
            'primary_phone' => 0,
            'is_active' => '0',
        ])->assertForbidden();

        $this->assertTrue($customer->fresh()->is_active);
        $this->assertSame('مشتری ویرایش قدیمی', $customer->fresh()->name);
    }

    public function test_legacy_customer_profile_update_cannot_change_status_even_for_an_administrator(): void
    {
        $actor = $this->actor('admin');
        $customer = $this->customer([
            'name' => 'مشتری ویرایش مدیریتی',
            'is_active' => true,
        ]);
        $customer->phones()->create([
            'phone' => $customer->mobile,
            'is_primary' => true,
        ]);

        $this->actingAs($actor)->put(route('customers.update', $customer), [
            'name' => 'نام اصلاح‌شده توسط مدیر',
            'phones' => [['phone' => $customer->mobile]],
            'primary_phone' => 0,
            'is_active' => '0',
        ])->assertRedirect(route('customers.show', $customer));

        $this->assertTrue($customer->fresh()->is_active);
        $this->assertSame('نام اصلاح‌شده توسط مدیر', $customer->fresh()->name);
    }

    public function test_sales_users_cannot_create_an_inactive_customer_by_submitting_status_in_the_create_form(): void
    {
        $actor = $this->actor('sales_user');

        $this->actingAs($actor)->post(route('customers.store'), [
            'name' => 'مشتری جدید فروشنده',
            'phones' => [['phone' => '09120000091']],
            'primary_phone' => 0,
            'is_active' => '0',
        ])->assertRedirect();

        $customer = Customer::query()
            ->where('name', 'مشتری جدید فروشنده')
            ->firstOrFail();

        $this->assertTrue($customer->is_active);
    }

}
