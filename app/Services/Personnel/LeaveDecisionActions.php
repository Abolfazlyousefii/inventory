<?php

namespace App\Services\Personnel;

use App\Models\PersonnelEntry;
use App\Models\User;
use Illuminate\Support\Collection;

class LeaveDecisionActions
{
    public function forEntry(PersonnelEntry $entry, User $user): ?array
    {
        if ($entry->kind !== 'leave' || $entry->status !== 'pending' || ! app(PersonnelAccess::class)->decide($user, $entry)) return null;
        return ['entry_id' => $entry->id, 'version' => $entry->version, 'url' => route('personnel.leaves.decision', $entry->id, false)];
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
