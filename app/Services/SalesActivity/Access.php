<?php

namespace App\Services\SalesActivity;

use App\Models\Customer;
use App\Models\CustomerFollowup;
use App\Models\CustomerInteraction;
use App\Models\User;
use App\Services\CustomerWorkspace;
use App\Services\Personnel\OrganizationHierarchy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/** A monitoring grant never grants ownership of a customer or edit rights to sales documents. */
class Access
{
    public const VIEW = 'commercial.sales_activity.view';
    public const REVIEW = 'commercial.sales_activity.review';
    public const ALL = 'commercial.sales_activity.all';

    public function __construct(private readonly OrganizationHierarchy $hierarchy, private readonly CustomerWorkspace $workspace) {}

    public function canView(User $user): bool
    {
        return $user->is_active && $user->can_access_erp && $user->hasPermission(self::VIEW);
    }

    public function canReview(User $user): bool
    {
        return $this->canView($user) && $user->hasPermission(self::REVIEW);
    }

    public function allCompany(User $user): bool
    {
        // Do not let User::hasPermission's administrator/wildcard shortcut turn a team grant into a global grant.
        return $this->canView($user) && ($user->permissions()->where('key',self::ALL)->exists() || $user->getAllPermissions()->contains('key',self::ALL));
    }

    public function members(User $manager): Collection
    {
        abort_unless($this->canView($manager),403);
        $people = User::query()->get(['id','name','manager_id','is_active','can_access_erp','is_seller']);
        $all = $this->allCompany($manager);
        // Inactive sellers remain visible for historical reporting; no write privileges are granted.
        return $people->filter(fn ($person) => (int)$person->id !== (int)$manager->id && $person->is_seller && ($all || $this->hierarchy->isInTeamFrom($manager,$person,$people)))->sortBy('name')->values();
    }

    public function teamIds(User $manager, ?int $seller = null): array
    {
        $ids = $this->members($manager)->pluck('id')->map(fn ($id)=>(int)$id)->all();
        if ($seller !== null) {
            abort_unless(in_array($seller,$ids,true),403);
            return [$seller];
        }
        return $ids;
    }

    public function ownsCustomer(User $user, int $customerId): bool
    {
        return $user->is_active && $user->can_access_erp && Customer::whereKey($customerId)->whereHas('assignment',fn ($q)=>$q->where('seller_id',$user->id))->exists();
    }

    public function ownCustomerQuery(User $user): Builder
    {
        $this->workspace->authorize($user);
        return Customer::query()->whereHas('assignment',fn ($q)=>$q->where('seller_id',$user->id));
    }

    public function authorizeOwnReport(User $user, CustomerInteraction $report): void
    {
        $this->workspace->authorize($user);
        abort_unless((int)$report->author_id === (int)$user->id && $this->ownsCustomer($user,(int)$report->customer_id),404);
    }

    public function authorizeReport(User $user, CustomerInteraction $report): void
    {
        if ($this->canView($user) && in_array((int)$report->author_id,$this->teamIds($user),true)) return;
        abort_unless((int)$report->author_id === (int)$user->id,404);
        $this->authorizeOwnReport($user,$report);
    }

    public function authorizeReview(User $user, CustomerInteraction $report): void
    {
        abort_unless($this->canReview($user),403);
        abort_unless(in_array((int)$report->author_id,$this->teamIds($user),true),404);
    }

    public function ownTasks(User $user): Builder
    {
        $this->workspace->authorize($user);
        return CustomerFollowup::query()->where('assigned_to',$user->id)->whereHas('customer.assignment',fn ($q)=>$q->where('seller_id',$user->id));
    }

    public function authorizeTask(User $user, CustomerFollowup $task, bool $team): void
    {
        if ($team) {
            abort_unless(in_array((int)$task->assigned_to,$this->teamIds($user),true),404);
        } else {
            $this->workspace->authorize($user);
            abort_unless((int)$task->assigned_to === (int)$user->id && $this->ownsCustomer($user,(int)$task->customer_id),404);
        }
    }
}
