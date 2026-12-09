<?php

namespace App\Services\Correspondence;

use App\Models\Letter;
use App\Models\User;
use App\Policies\LetterPolicy;

final class Access
{
    public static function authorize(User $user, string $ability, ?Letter $letter = null): void
    {
        // Do not use the legacy global Gate::before administrator wildcard here.
        $policy = app(LetterPolicy::class);
        abort_unless($letter ? $policy->{$ability}($user, $letter) : $policy->{$ability}($user), 403);
    }
}
