<?php

namespace App\Services\Personnel;

use App\Models\PersonnelEntry;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class LeaveDecisionActions
{
    public function forEntry(PersonnelEntry $entry, User $user): ?array
    {
        if ($entry->kind !== 'leave' || $entry->status !== 'pending' || ! app(PersonnelAccess::class)->decide($user, $entry)) return null;
        return ['entry_id' => $entry->id, 'version' => $entry->version, 'url' => route('personnel.leaves.decision', $entry->id, false)];
    }

    public function unseenCount(User $user): int
    {
        return $this->pendingEntriesFor($user, true)
            ->get()
            ->filter(fn (PersonnelEntry $entry): bool => $this->forEntry($entry, $user) !== null)
            ->count();
    }

    /**
     * Opening the leave workspace acknowledges the current inbox for this user.
     * It never changes the request or approval-step status.
     */
    public function markPendingAsViewed(User $user): void
    {
        $entries = $this->pendingEntriesFor($user, true)->get();
        $stepIds = $entries
            ->filter(fn (PersonnelEntry $entry): bool => $this->forEntry($entry, $user) !== null)
            ->flatMap(fn (PersonnelEntry $entry) => $entry->steps
                ->where('status', 'pending')
                ->where('approver_id', $user->id)
                ->pluck('id'))
            ->unique()
            ->values();

        if ($stepIds->isEmpty()) {
            return;
        }

        DB::table('personnel_steps')
            ->whereIn('id', $stepIds->all())
            ->where('approver_id', $user->id)
            ->where('status', 'pending')
            ->whereNull('viewed_at')
            ->update(['viewed_at' => now(), 'updated_at' => now()]);
    }

    private function pendingEntriesFor(User $user, bool $unseenOnly): Builder
    {
        $access = app(PersonnelAccess::class);
        $query = PersonnelEntry::query()
            ->where('kind', 'leave')
            ->where('status', 'pending')
            ->where('user_id', '!=', $user->id);

        if (! PersonnelAccess::active($user)
            || (! $access->canReview($user, 'leave') && ! $access->canUse($user, 'leave'))) {
            return $query->whereRaw('1 = 0')->with('steps');
        }

        return $query
            ->whereHas('steps', function ($steps) use ($user, $unseenOnly) {
                $steps->where('approver_id', $user->id)->where('status', 'pending');
                if ($unseenOnly) {
                    $steps->whereNull('viewed_at');
                }
            })
            ->with('steps');
    }

    public function forNotifications(Collection $notifications, User $user): array
    {
        $ids = $notifications->where('notifiable_type', PersonnelEntry::class)->pluck('notifiable_id')->filter()->unique();
        $entries = PersonnelEntry::with('steps')->where('kind', 'leave')->where('status', 'pending')->whereIn('id', $ids)->get()->keyBy('id');
        $actions = [];
        foreach ($notifications as $notification) {
            $entry = $notification->notifiable_type === PersonnelEntry::class ? $entries->get($notification->notifiable_id) : null;
            $actions[$notification->id] = $entry ? $this->forEntry($entry, $user) : null;
        }
        return $actions;
    }
}
