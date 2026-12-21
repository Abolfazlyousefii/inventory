<?php

namespace App\Support;

use App\Models\User;

final class SellerReturnsAccess
{
    public const REPORT = 'finance.reports.seller-returns';

    public const EXPORT = self::REPORT.'.export';

    /** This restriction also applies to administrators. Normal finance permissions still apply. */
    public static function deniesRoute(User $user, ?string $route): bool
    {
        return in_array($route, [self::REPORT, self::EXPORT], true)
            && (! $user->is_active || ! $user->can_access_erp
                || ! in_array($user->getKey(), config('seller_returns.user_ids', []), true));
    }
}
