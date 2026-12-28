<?php

namespace App\Services\Personnel;

use App\Models\PersonnelEntry;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Collection;

class MissingWorkReports
{
    public function __construct(private PersonnelAccess $access) {}

    /** Current-chart attendance summary only; historical report authority stays unchanged. */
    public function forManager(User $manager, Carbon $day): ?array
    {
        if (! $this->access->canReview($manager, 'report')) return null;

        $people = User::with(['permissions', 'roles.permissions'])->get(['id', 'name', 'manager_id', 'department', 'is_active', 'can_access_erp', 'show_in_organization_chart'])->keyBy('id');
        $children = $people->groupBy('manager_id');
        $seen = [(int) $manager->id => true];
        $queue = [(int) $manager->id];
        $team = collect();
        // Walk once, including through hidden/inactive intermediate nodes, with cycle protection.
        for ($i = 0; $i < count($queue); $i++) {
            foreach ($children->get($queue[$i], collect()) as $person) {
                if (isset($seen[$person->id])) continue;
                $seen[$person->id] = true;
                $queue[] = (int) $person->id;
                if ($this->isReporter($person)) $team->push($person);
            }
        }
        if ($team->isEmpty()) return null;

        $attendance = $this->forDay($team, $day);
        $label = fn (User $person) => ['id' => $person->id, 'name' => $person->name, 'manager' => $people->get($person->manager_id)?->name ?? 'بدون مدیر', 'department' => $person->department];
        $missing = $attendance['missing']->sortBy('name')->map($label)->values();

        return ['date' => $day->copy()->startOfDay(), 'missing' => $missing, 'groups' => $missing->groupBy('manager'),
            'on_leave' => $attendance['on_leave']->sortBy('name')->map($label)->values(),
            'submitted_count' => $attendance['submitted_count'], 'total' => $team->count()];
    }

    public function isReporter(User $person): bool
    {
        return $person->show_in_organization_chart && $this->access->canUse($person, 'report');
    }

    /** The caller supplies the authorized team. Both the dashboard and SMS use submission time. */
    public function forDay(Collection $team, Carbon $day): array
    {
        $start = $day->copy()->startOfDay();
        $end = $start->copy()->addDay();
        $ids = $team->pluck('id');
        $submitted = PersonnelEntry::where('kind', 'report')->whereIn('user_id', $ids)
            ->whereNotIn('status', ['draft', 'cancelled'])->where('submitted_at', '>=', $start)
            ->where('submitted_at', '<', $end)->distinct()->pluck('user_id');
        $onLeave = PersonnelEntry::where('kind', 'leave')->where('status', 'approved')->whereIn('user_id', $ids)
            ->whereDate('start_date', '<=', $start)->whereDate('end_date', '>=', $start)->get(['user_id', 'payload'])
            ->filter(fn ($entry) => ($entry->payload['leave_unit'] ?? null) === 'روزانه' && ($entry->payload['leave_type'] ?? null) !== 'ماموریت')
            ->pluck('user_id')->unique()->diff($submitted);

        return [
            'missing' => $team->whereNotIn('id', $submitted)->whereNotIn('id', $onLeave),
            'on_leave' => $team->whereIn('id', $onLeave),
            'submitted_count' => $submitted->count(),
        ];
    }
}
