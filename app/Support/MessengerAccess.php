<?php

namespace App\Support;

use App\Models\User;

class MessengerAccess
{
    public const PERMISSION = 'messenger.use';

    public static function enabled(): bool
    {
        return config('messenger.enabled', false) === true;
    }

    public static function allows(?User $user): bool
    {
        return self::enabled() && self::allowsProfile($user);
    }

    // Account photos are independent of the retired messenger.
    public static function allowsProfile(?User $user): bool
    {
        return $user !== null && $user->is_active && $user->can_access_erp;
    }
}
