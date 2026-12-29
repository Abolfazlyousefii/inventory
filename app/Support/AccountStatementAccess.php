<?php

namespace App\Support;

use App\Models\User;

/** A local read-only constraint overrides broad inherited finance permissions. */
final class AccountStatementAccess
{
    public const ROLE = 'Org:finance.account_statements_readonly';

    private const WRITE_ROUTES = [
        'account-statements.payments.store', 'account-statements.payments.edit',
        'account-statements.payments.update', 'account-statements.payments.destroy',
        'account-statements.adjustments.store', 'invoices.payments.store', 'cheques.store', 'invoices.cheques.collection',
        'finance.cheques.collection', 'finance.cheques.details', 'finance.cheques.resolution',
        'finance.saeidian-cheques.store', 'finance.saeidian-cheques.update', 'finance.saeidian-cheques.status',
        'account-statements.adjustments.edit', 'account-statements.adjustments.update', 'account-statements.adjustments.destroy',
        'persons.supplier-transactions.store',
        'account-statements.financial-documents.store', 'persons.financial-documents.store',
        'account-statements.personnel-link.store', 'account-statements.personnel-link.destroy',
        'financial-documents.edit', 'financial-documents.update', 'financial-documents.destroy',
    ];

    private const WRITE_PERMISSIONS = [
        'account_statements.adjust', 'account_statements.payments.create',
        'payments.create', 'payments.edit', 'payments.delete', 'cheques.create',
    ];

    public static function readOnly(User $user): bool
    {
        return ! $user->isAdministrator() && $user->hasRole(self::ROLE);
    }

    /** Manual posting is independent of assigned sales reviews and Diamond management. */
    public static function cannotPost(User $user): bool
    {
        return SensitiveAccess::restrictFinance($user) || self::readOnly($user);
    }

    public static function canManagePersonnelLinks(User $user): bool
    {
        return ! self::cannotPost($user)
            && PageAccessCatalog::userCan($user, 'page.finance.accounts')
            && PermissionCatalog::userHasPermission($user, 'account_statements.adjust');
    }

    public static function deniesRoute(User $user, ?string $route): bool
    {
        return in_array($route, self::WRITE_ROUTES, true) && self::cannotPost($user);
    }

    public static function deniesPermission(User $user, string $key): bool
    {
        return in_array($key, self::WRITE_PERMISSIONS, true) && self::cannotPost($user);
    }
}
