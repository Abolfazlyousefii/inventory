<?php

namespace App\Services\SalesActivity;

use App\Models\User;
use App\Services\SalesQuotaAccess;
use App\Services\SalesQuotaApprovalService;

/** Scoped quota requests for the sales manager queue. */
final class QuotaInbox
{
    public const FILTERS = [
        'quota_q' => 'nullable|string|max:100',
        'quota_seller' => 'nullable|integer|min:1',
        'quota_request' => 'nullable|uuid',
        'quota_from' => 'nullable|string|max:10',
        'quota_to' => 'nullable|string|max:10',
        'quota_status' => 'nullable|in:pending,approved,rejected,expired,cancelled,stale,consumed,all',
    ];

    public function __construct(
        private readonly SalesQuotaAccess $access,
        private readonly SalesQuotaApprovalService $service,
    ) {}

    public function panel(User $user, array $filters): array
    {
        abort_unless($this->access->canApprove($user), 403);
        $status = $filters['quota_status'] ?? 'pending';
        $rows = $this->service->inbox($user, $status);
        $unfiltered = $status === 'pending' && !request()->anyFilled([
            'quota_q', 'quota_seller', 'quota_from', 'quota_to', 'quota_request',
        ]);

        return [
            'members' => $this->access->inboxSellers($user),
            'quotaRequests' => $rows,
            'quotaPendingCount' => $unfiltered ? $rows->total() : $this->service->pendingCount($user),
        ];
    }
}
