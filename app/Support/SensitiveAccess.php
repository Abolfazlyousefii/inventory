<?php

namespace App\Support;

use App\Models\User;

/** Limits on interactive operations, checked before role, wildcard and direct grants. */
final class SensitiveAccess
{
    private static function excluded(User $user, string $scope): bool
    {
        return config('sensitive_access.enabled') === true
            && ! in_array((int) $user->getKey(), config("sensitive_access.$scope", []), true);
    }

    public static function restrictFinance(User $user): bool
    {
        return self::excluded($user, 'finance');
    }

    public static function deniesPermission(User $user, string $permission): bool
    {
        if (in_array($permission, ['page.roles', 'page.users'], true)
            || str_starts_with($permission, 'users.')
            || str_starts_with($permission, 'roles.')
            || str_starts_with($permission, 'permissions.')) {
            return self::excluded($user, 'staff');
        }

        return AccountStatementAccess::deniesPermission($user, $permission);
    }

    public static function deniesRoute(User $user, ?string $route): bool
    {
        $route ??= '';
        if (in_array($route, ['users.index', 'users.sync', 'admin.personnel.organization.update'], true)
            || str_starts_with($route, 'admin.personnel.accounts.')
            || str_starts_with($route, 'admin.permissions.')
            || str_starts_with($route, 'admin.roles.')) {
            return self::excluded($user, 'staff');
        }
        if (str_starts_with($route, 'admin.invoice-payment-settings.')) {
            return self::excluded($user, 'bank');
        }

        return AccountStatementAccess::deniesRoute($user, $route);
    }
}
