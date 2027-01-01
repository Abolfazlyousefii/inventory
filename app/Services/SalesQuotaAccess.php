<?php

namespace App\Services;

use App\Models\SalesQuotaApproval;
use App\Models\User;
use App\Services\Personnel\OrganizationHierarchy;
use App\Services\SalesActivity\Access as ActivityAccess;
use App\Support\PageAccessCatalog;
use App\Support\PhoneNormalizer;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Schema;

final class SalesQuotaAccess
{
    public const APPROVE_PERMISSION = 'commercial.sales_quota.approve';
    public const APPROVER_SETTING = 'override_approver_user_id';

    public function usesAllSellersScope(): bool
    {
        return config('sales-quota.all_sellers_approver_id') !== null
            || config('sales-quota.all_sellers_approver_phone') !== null;
    }

    private function isSystemReviewer(User $user): bool
    {
        return $this->usesAllSellersScope() && (int) $user->id > 0
            && in_array((int) $user->id, config('sales-quota.system_reviewer_ids', []), true)
            && (int) $user->id !== (int) config('sales-quota.all_sellers_approver_id')
            && (int) $user->id !== (int) config('sales-quota.executive_user_id');
    }

    public function isEmergencyReviewer(User $user): bool
    {
        $id = config('sales-quota.emergency_reviewer_id');
        return (is_int($id) || is_string($id)) && (string) $id === (string) $user->id
            && $this->isSystemReviewer($user) && $this->canApprove($user);
    }

    /** An explicit final approval only. Never grant general executive or rejection rights. */
    public function canApproveEmergency(User $user, SalesQuotaApproval $approval): bool
    {
        if (!$approval->executive_id || !$approval->requiresExecutive()
            || !$this->isEmergencyReviewer($user) || !$this->canReviewRequest($user, $approval)) {
            return false;
        }

        $executive = $this->executiveFor((int) $approval->requester_id, (int) $approval->seller_id, (int) $approval->approver_id);
        return $executive && $this->canAct($executive, $approval);
    }

    private function isDelegate(User $user): bool
    {
        return $this->isSystemReviewer($user) || ($this->usesAllSellersScope() && (int) $user->id > 0
            && (string) $user->id === (string) config('sales-quota.delegate_id')
            && (string) $user->id !== (string) config('sales-quota.all_sellers_approver_id')
            && (string) $user->id !== (string) config('sales-quota.executive_user_id'));
    }

    private function queueOwnerId(User $user): int
    {
        return $this->isDelegate($user) ? (int) config('sales-quota.all_sellers_approver_id') : (int) $user->id;
    }

    public function delegatesFor(SalesQuotaApproval $approval): Collection
    {
        $ids = array_filter([(int) config('sales-quota.delegate_id'), ...config('sales-quota.system_reviewer_ids', [])]);
        if (!$ids || $approval->executive_id || !$this->usesAllSellersScope()) return collect();
        return User::query()->activeErpUsers()->whereKey(array_values(array_unique($ids)))->get()
            ->filter(fn (User $user) => $this->isDelegate($user) && $this->canReviewRequest($user, $approval));
    }

    // Keep the configured identity and the notification destination paired.
    public function approverPhone(User $manager): ?string
    {
        if ($this->isSystemReviewer($manager)) return null;
        $phone = $this->normalizedPhone($manager);
        if (!$this->usesAllSellersScope()) return $phone;

        $id = config('sales-quota.all_sellers_approver_id');
        $pin = config('sales-quota.all_sellers_approver_phone');
        if ($this->isDelegate($manager)) {
            $delegatePin = config('sales-quota.delegate_phone');
            return $phone && $phone === $delegatePin && $phone !== $pin ? $phone : null;
        }
        if ((!is_string($id) && !is_int($id)) || (int) $manager->id <= 0
            || (string) $id !== (string) $manager->id || !is_string($pin)
            || !preg_match('/^09[0-9]{9}$/D', $pin)) return null;

        return $phone === $pin ? $phone : null;
    }

    public function canApprove(?User $user): bool
    {
        if (!$user || !$user->is_active || !$user->can_access_erp) return false;
        if (!$this->isSystemReviewer($user) && $this->approverPhone($user) === null) return false;

        // Delegation cannot bypass a disabled manager, a changed contact number, or a revoked grant.
        if ($this->isDelegate($user)) {
            $owner = User::query()->activeErpUsers()->find($this->queueOwnerId($user));
            if (!$owner || $owner->is($user) || !$this->canApprove($owner)) return false;
        }

        // Deliberately require a direct grant; administrator/role wildcards never authorize a decision.
        return $user->permissions()->where('key', self::APPROVE_PERMISSION)->exists()
            && $user->hasPermission(ActivityAccess::VIEW);
    }

    public function isExecutive(?User $user): bool
    {
        return $user && $user->is_active && $user->can_access_erp
            && (int) $user->id > 0 && (string) $user->id === (string) config('sales-quota.executive_user_id')
            && $user->hasPermission(ActivityAccess::VIEW) && $this->executivePhone($user) !== null;
    }

    public function executiveFor(int $requesterId, int $sellerId, int $managerId): ?User
    {
        $id = (int) config('sales-quota.executive_user_id');
        if (!$id || in_array($id, [$requesterId, $sellerId, $managerId], true)) return null;
        $user = User::query()->activeErpUsers()->find($id);
        return $this->isExecutive($user) ? $user : null;
    }

    // Use the registered account number for request notifications.
    private function executivePhone(User $user): ?string
    {
        $phone = PhoneNormalizer::normalize((string) $user->phone);
        return preg_match('/^09[0-9]{9}$/D', $phone) ? $phone : null;
    }

    public function reviewPhone(User $user): ?string
    {
        return $this->isExecutive($user) ? $this->executivePhone($user) : $this->approverPhone($user);
    }

    public function canAct(User $user, SalesQuotaApproval $approval): bool
    {
        if (!$approval->executive_id) return $this->canReviewRequest($user, $approval);
        return $this->isExecutive($user) && $approval->requiresExecutive()
            && (int) $approval->executive_id === (int) $user->id
            && $approval->forwarded_at && (int) $approval->forwarded_by === $approval->managerReviewerId()
            && !in_array((int) $user->id, [(int) $approval->approver_id, $approval->managerReviewerId(),
                (int) $approval->requester_id, (int) $approval->seller_id], true);
    }

    public function reviewQueue(User $user): Builder
    {
        if (!$this->isExecutive($user)) {
            $assigned = $this->assignedRequests($user);
            if (!$this->isEmergencyReviewer($user)) return $assigned->whereNull('executive_id');

            $executiveId = (int) config('sales-quota.executive_user_id');
            return $assigned->where(fn ($scope) => $scope->whereNull('executive_id')
                ->orWhere(fn ($forwarded) => $forwarded->where('executive_id', $executiveId)
                    ->whereNotNull('forwarded_at')->whereRaw('forwarded_by = COALESCE(manager_delegate_id, approver_id)')
                    ->where('forwarded_by', '!=', $executiveId)->where('requester_id', '!=', $executiveId)
                    ->where(fn ($q) => $q->whereNull('seller_id')->orWhere('seller_id', '!=', $executiveId))));
        }
        return SalesQuotaApproval::query()->where('executive_id', $user->id)
            ->whereNotNull('forwarded_at')->whereRaw('forwarded_by = COALESCE(manager_delegate_id, approver_id)')
            ->where('forwarded_by', '!=', $user->id)
            ->where('approver_id', '!=', $user->id)->where('requester_id', '!=', $user->id)
            ->where(fn ($q) => $q->whereNull('seller_id')->orWhere('seller_id', '!=', $user->id));
    }

    public function canRequest(User $actor): bool
    {
        return $actor->is_active && $actor->can_access_erp
            && PageAccessCatalog::userCanRoute($actor, 'preinvoice.create');
    }

    // Use the canonical manager chain even for users who can read company-wide sales reports.
    // The preinvoice permission, rather than is_seller, determines who can request.
    private function teamIds(User $manager): array
    {
        $people = User::query()->get(['id', 'manager_id']);
        // If this manager's own chain is broken or cyclic, no descendant has a valid chain.
        try {
            app(OrganizationHierarchy::class)->managerChainFrom($manager, $people);
        } catch (\DomainException) {
            return [];
        }
        $children = $people->groupBy('manager_id');
        $ids = [];
        $queue = [(int) $manager->id];
        $seen = [$queue[0] => true];
        while ($queue) {
            $id = array_pop($queue);
            foreach ($children->get($id, []) as $child) {
                $childId = (int) $child->id;
                if (isset($seen[$childId])) continue;
                $seen[$childId] = true;
                $ids[] = $queue[] = $childId;
            }
        }
        return $ids;
    }

    public function covers(User $manager, int $requesterId, ?int $sellerId): bool
    {
        if (!$this->canApprove($manager)) return false;
        $sellerId = $sellerId ?: $requesterId;
        if ($this->usesAllSellersScope()) {
            return $requesterId > 0 && $sellerId > 0
                && !in_array($requesterId, [(int) $manager->id, $this->queueOwnerId($manager)], true)
                && !in_array($sellerId, [(int) $manager->id, $this->queueOwnerId($manager)], true);
        }
        $ids = $this->teamIds($manager);
        return in_array($requesterId, $ids, true) && in_array($sellerId, $ids, true);
    }

    public function canReviewRequest(User $manager, SalesQuotaApproval $approval): bool
    {
        return (int) $approval->approver_id === $this->queueOwnerId($manager)
            && $this->covers($manager, (int) $approval->requester_id, (int) $approval->seller_id);
    }

    public function assignedRequests(User $manager): Builder
    {
        abort_unless($this->canApprove($manager), 403);
        $ownerId = $this->queueOwnerId($manager);
        $assigned = SalesQuotaApproval::query()->where('approver_id', $ownerId);
        if ($this->usesAllSellersScope()) {
            // Same exclusions as covers(), including when someone else entered the manager's sale.
            $excluded = array_unique([$ownerId, (int) $manager->id]);
            return $assigned->where('requester_id', '>', 0)->whereNotIn('requester_id', $excluded)
                ->where(fn ($q) => $q->whereNull('seller_id')
                    ->orWhere(fn ($s) => $s->where('seller_id', '>', 0)->whereNotIn('seller_id', $excluded)));
        }
        $ids = $this->teamIds($manager);
        return $assigned->whereIntegerInRaw('requester_id', $ids)
            ->where(fn ($query) => $query->whereNull('seller_id')->orWhereIn('seller_id', $ids));
    }

    public function inboxSellers(User $manager): Collection
    {
        // Only disclose names that occur in the manager's own quota inbox.
        return User::query()->withoutArchived()->whereIn('id', $this->assignedRequests($manager)
            ->selectRaw('COALESCE(seller_id, requester_id)'))->orderBy('name')->get(['id', 'name']);
    }

    /** Keep personal quota notices under the same current access checks as the linked request. */
    public function restrictNotifications(Builder $query, User $user): void
    {
        $query->where(function (Builder $scope) use ($user) {
            $scope->where(fn (Builder $other) => $other
                ->whereNotIn('notifications.type', ['sales_quota_request', 'sales_quota_approved', 'sales_quota_rejected'])
                ->where(fn (Builder $subject) => $subject->whereNull('notifications.notifiable_type')
                    ->orWhere('notifications.notifiable_type', '!=', SalesQuotaApproval::class)));

            if (!Schema::hasTable('warehouse_sales_limit_approvals')) return;
            // Both lookups use approval indexes. Skip team and page checks for unrelated bell traffic.
            $hasAssignments = SalesQuotaApproval::query()->where('approver_id', $this->queueOwnerId($user))->exists();
            $own = SalesQuotaApproval::query()->where('requester_id', $user->id);
            $hasRequests = $own->exists();
            if ($this->isExecutive($user)) {
                $active = $user->fresh();
                if ($this->isExecutive($active)) {
                    $scope->orWhere(fn (Builder $notice) => $notice
                        ->where('notifications.user_id', $user->id)->where('notifications.type', 'sales_quota_request')
                        ->where('notifications.notifiable_type', SalesQuotaApproval::class)
                        ->whereIn('notifications.notifiable_id', $this->reviewQueue($active)->select('id')));
                }
            }
            if (!$hasAssignments && !$hasRequests) return;

            $viewer = $user->fresh();
            if (!$viewer) return;

            if ($hasAssignments && $this->canApprove($viewer)) {
                $scope->orWhere(fn (Builder $notice) => $notice
                    ->where('notifications.user_id', $viewer->id)
                    ->where('notifications.type', 'sales_quota_request')
                    ->where('notifications.notifiable_type', SalesQuotaApproval::class)
                    ->whereIn('notifications.notifiable_id', $this->assignedRequests($viewer)->select('id')));
            }

            if ($hasRequests && $this->canRequest($viewer) && PageAccessCatalog::userCanRoute($viewer, 'preinvoice.draft.edit')) {
                $own->whereHas('order', fn (Builder $order) => $order->where('created_by', $viewer->id)
                    ->whereColumn('preinvoice_orders.uuid', 'warehouse_sales_limit_approvals.preinvoice_uuid'));
                $scope->orWhere(fn (Builder $notice) => $notice
                    ->where('notifications.user_id', $viewer->id)
                    ->whereIn('notifications.type', ['sales_quota_approved', 'sales_quota_rejected'])
                    ->where('notifications.notifiable_type', SalesQuotaApproval::class)
                    ->whereIn('notifications.notifiable_id', $own->select('id')));
            }
        });
    }

    public function approvers(): Collection
    {
        return User::query()->activeErpUsers()
            ->whereHas('permissions', fn ($query) => $query->where('key', self::APPROVE_PERMISSION))
            ->orderBy('name')->get()
            ->filter(fn (User $user) => !$this->isDelegate($user) && $this->approverPhone($user) !== null && $user->hasPermission(ActivityAccess::VIEW))->values();
    }

    public function approverId(array $settings): int
    {
        return (int) ($settings[self::APPROVER_SETTING] ?? $settings['approver_user_id'] ?? 0);
    }

    public function assignedApprover(array $settings): ?User
    {
        $id = $this->approverId($settings);
        if ($id <= 0) return null;
        $user = User::query()->activeErpUsers()->whereKey($id)->first();
        return $user && !$this->isDelegate($user) && $this->canApprove($user) ? $user : null;
    }

    public function normalizedPhone(User $user): ?string
    {
        $phone = PhoneNormalizer::normalize((string) ($user->profileContactPhone() ?? ''));
        return preg_match('/^09\d{9}$/', $phone) ? $phone : null;
    }
}
