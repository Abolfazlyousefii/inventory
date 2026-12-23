<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\PermissionRegistrar;

return new class extends Migration
{
    private const PERMISSION_KEY = 'customers.status.manage';

    private const APPROVED_ROLES = [
        'system_admin',
        'ITManager',
        'ITUser',
        'finance_manager',
        'accountant',
        'Accountant',
        'finance',
        'Finance',
    ];

    public function up(): void
    {
        foreach (['permissions', 'roles', 'role_has_permissions'] as $table) {
            if (! Schema::hasTable($table)) {
                throw new RuntimeException("Required permission table [{$table}] is missing.");
            }
        }

        foreach (['key', 'group', 'guard_name'] as $column) {
            if (! Schema::hasColumn('permissions', $column)) {
                throw new RuntimeException("Required permission column [permissions.{$column}] is missing.");
            }
        }

        $now = now();
        $permissionId = DB::table('permissions')
            ->where('key', self::PERMISSION_KEY)
            ->where('guard_name', 'web')
            ->value('id');

        if (! $permissionId) {
            $permissionId = DB::table('permissions')->insertGetId([
                'name' => 'فعال و غیرفعال‌سازی حساب مشتری',
                'key' => self::PERMISSION_KEY,
                'group' => 'مشتریان',
                'guard_name' => 'web',
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        } else {
            DB::table('permissions')->where('id', $permissionId)->update([
                'name' => 'فعال و غیرفعال‌سازی حساب مشتری',
                'group' => 'مشتریان',
                'updated_at' => $now,
            ]);
        }

        $customersViewPermissionId = DB::table('permissions')
            ->where('key', 'customers.view')
            ->where('guard_name', 'web')
            ->value('id');

        if (! $customersViewPermissionId) {
            throw new RuntimeException('The existing customers.view permission is missing.');
        }

        $roleIds = DB::table('roles')
            ->where('guard_name', 'web')
            ->whereIn('name', self::APPROVED_ROLES)
            ->pluck('id');

        foreach ($roleIds as $roleId) {
            foreach ([$customersViewPermissionId, $permissionId] as $grantId) {
                DB::table('role_has_permissions')->updateOrInsert([
                    'role_id' => $roleId,
                    'permission_id' => $grantId,
                ]);
            }
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        // This is an additive access grant. Keep permission assignments on rollback
        // so a code rollback cannot silently revoke existing operational access.
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
};
