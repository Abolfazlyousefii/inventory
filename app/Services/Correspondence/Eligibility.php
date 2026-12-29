<?php

namespace App\Services\Correspondence;

use App\Models\User;
use Illuminate\Database\Eloquent\Builder;

final class Eligibility
{
    public static function users(): Builder
    {
        return User::query()->activeErpUsers();
    }

    public static function allows(?User $user): bool
    {
        return $user !== null && $user->is_active && $user->can_access_erp
            && ! \App\Support\ArchivedUsers::contains($user->getKey());
    }
}
