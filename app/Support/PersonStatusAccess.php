<?php

namespace App\Support;

use App\Models\User;

final class PersonStatusAccess
{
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

    public static function allows(?User $user): bool
    {
        if (! $user || ! $user->is_active || ! $user->can_access_erp) {
            return false;
        }

        $approvedRole = $user->isAdministrator() || $user->hasAnyRole(self::APPROVED_ROLES);

        return $approvedRole && $user->hasPermission('customers.status.manage');
    }
}
