<?php

namespace App\Support;

use App\Services\SalesQuotaAccess;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/** Keep bookmarks from both former quota tabs pointing at the same request. */
final class LegacySalesQuotaLink
{
    public static function redirect(Request $request): RedirectResponse
    {
        $user = $request->user();
        $access = app(SalesQuotaAccess::class);
        abort_unless(($access->canApprove($user) || $access->isExecutive($user))
            && PageAccessCatalog::userCanRoute($user, 'commercial.special-sales.index'), 403);

        $filters = $request->validate([
            'quota_request' => 'nullable|uuid',
            'quota_status' => 'nullable|in:pending,approved,rejected,expired,cancelled,stale,consumed,all',
            'quota_q' => 'nullable|string|max:100',
            'page' => 'nullable|integer|min:1',
        ]);

        return redirect()->route('commercial.special-sales.index', [
            'request' => $filters['quota_request'] ?? null,
            'history' => ($filters['quota_status'] ?? 'pending') === 'pending' ? null : 1,
            'q' => isset($filters['quota_q']) ? mb_substr($filters['quota_q'], 0, 80) : null,
            'page' => $filters['page'] ?? null,
        ])->header('Cache-Control', 'private, no-store');
    }
}
