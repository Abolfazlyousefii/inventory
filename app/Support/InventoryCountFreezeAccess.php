<?php

namespace App\Support;

use App\Models\User;

final class InventoryCountFreezeAccess
{
    public const PERMISSION = 'inventory.count.freeze.manage';

    public static function allows(?User $user): bool
    {
        return $user && $user->is_active && $user->can_access_erp
            && ($user->isAdministrator() || $user->permissions()->where('key', self::PERMISSION)->exists());
    }
}
