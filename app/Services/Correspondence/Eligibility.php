<?php

namespace App\Services\Correspondence;

use App\Models\User;
use Illuminate\Database\Eloquent\Builder;

final class Eligibility
{
    public const LEVELS = ['ceo', 'executive_manager', 'internal_manager', 'department_manager', 'supervisor'];

    /**
     * Legacy role names still present on accounts migrated from the previous
     * role system. A recognised manager role remains valid even when an old
     * organization_level value (for example, "staff") has not been corrected.
     * System-administrator roles are intentionally not included here.
     */
    public const LEGACY_ROLES = [
        'manager', 'Manager', 'مدیر',
        'supervisor', 'Supervisor', 'سرپرست',
        'sales_manager', 'SaleManager', 'مدیر فروش',
        'warehouse_manager', 'StorageManager', 'مدیر انبار',
        'finance_manager', 'FinanceManager', 'مدیر مالی',
    ];

    public static function users(): Builder
    {
        return User::query()
            ->activeErpUsers()
            ->where(function (Builder $query) {
                $query->whereIn('organization_level', self::LEVELS)
                    ->orWhereHas('roles', fn ($roles) => $roles
                        ->where('guard_name', 'web')
                        ->whereIn('name', self::LEGACY_ROLES));
            });
    }

    public static function allows(?User $user): bool
    {
        if ($user === null || ! $user->is_active || ! $user->can_access_erp) {
            return false;
        }

        return in_array($user->organization_level, self::LEVELS, true)
            || $user->hasAnyRole(self::LEGACY_ROLES);
    }
}
