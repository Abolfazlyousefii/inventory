<?php

namespace App\Support;

use App\Models\User;

class MessengerAccess
{
    public const PERMISSION = 'messenger.use';

    public static function allows(?User $user): bool
    {
        return $user !== null && $user->is_active && $user->can_access_erp;
    }
}
