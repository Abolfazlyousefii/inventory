<?php

namespace App\Services;

use App\Models\CustomerAssignment;
use App\Models\User;
use App\Support\ArchivedUsers;
use App\Support\JalaliDate;
use App\Support\SalesActivityFormat as Fmt;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/** Read models restricted to the already-scoped inbox, outbox or manager queue. */
final class CallReferralReports
{
    public function rows(Collection $rows, bool $managerView = false, bool $inbox = false): Collection
    {
        if ($rows->isEmpty()) {
            return collect();
        }
        $people = ArchivedUsers::names()->whereIn('id', $rows->pluck('operator_id')
            ->merge($rows->pluck('assignee_id'))->merge($rows->pluck('manager_id'))->filter()->unique())
            ->pluck('name', 'id');
        $owners = $managerView ? CustomerAssignment::whereIn('customer_id', $rows->pluck('customer_id')->filter())
            ->pluck('seller_id', 'customer_id') : collect();
        $today = today()->toDateString();

        $callbacks = DB::table('customer_call_referral_followups')->whereIn('referral_id', $rows->pluck('id'))
            ->orderByDesc('id')->get()->groupBy('referral_id');

        return $rows->map(function ($row) use ($people, $owners, $inbox, $managerView, $today, $callbacks) {
            $from = $inbox && $row->manager_id && $row->assigned_at ? $row->manager_id : $row->operator_id;
            $values = [
                'id' => (int) $row->id, 'kind' => $row->kind, 'status' => $row->status,
                'name' => $row->contact_name, 'summary' => $row->summary,
                'originator' => $people->get($from, 'همکار سابق'),
                'recipient' => $people->get($row->assignee_id, 'همکار سابق'),
                'created' => Fmt::dateTime($row->created_at), 'due' => Fmt::date($row->due_date),
                'overdue' => $row->status !== 'done' && $row->due_date < $today,
                'result' => $row->result,
                'demo' => $row->demo_key !== null,
                'category_label' => config('call_referrals.suggestions')[$row->referral_category]['label'] ?? null,
                'closed_by_manager' => $row->kind === 'lead' && $row->status === 'done' && ! $row->assigned_at,
                'rescheduled' => $row->status === 'assigned' && $row->rescheduled_at !== null,
                'history' => $callbacks->get($row->id, collect())->map(fn ($entry) => [
                    'date' => Fmt::dateTime($entry->created_at), 'note' => $entry->note, 'due' => Fmt::date($entry->due_date),
                ])->all(),
            ];
            if ($managerView || $inbox) {
                $values['phone'] = $row->contact_phone;
            }
            if ($managerView) {
                $values['owner_id'] = $owners->get($row->customer_id);
            }

            return $values;
        });
    }

    /** Only the designated desk operators, including those outside the manager's seller tree.
     * Never prepare a plan, count a new prospect as a call, or join in past survey imports here.
     */
    public function daily(User $manager): array
    {
        $operators = User::activeErpUsers()->whereIn('id', config('call_referrals.operator_ids'))
            ->orderBy('name')->get(['id', 'name']);
        $start = today();
        $end = $start->copy()->addDay();
        $done = DB::table('customer_call_plan_entries')->whereIn('operator_id', $operators->pluck('id'))
            ->where('plan_date', $start->toDateString())->whereNotNull('call_id')
            ->selectRaw('operator_id, count(*) as n')->groupBy('operator_id')->pluck('n', 'operator_id');
        $leads = DB::table(CallReferrals::TABLE)->where('manager_id', $manager->id)
            ->whereNull('demo_key')
            ->where('kind', 'lead')->where('created_at', '>=', $start)->where('created_at', '<', $end)
            ->selectRaw('operator_id, count(*) as n')->groupBy('operator_id')->pluck('n', 'operator_id');
        $calls = DB::table('customer_survey_calls as c')->leftJoin('customers as p', 'p.id', '=', 'c.customer_id')
            ->whereIn('c.operator_id', $operators->pluck('id'))
            ->where('c.created_at', '>=', $start)->where('c.created_at', '<', $end)
            ->orderByDesc('c.created_at')->orderByDesc('c.id')
            ->get(['c.operator_id', 'c.result', 'c.note', 'c.created_at', 'p.name', 'p.first_name', 'p.last_name'])
            ->groupBy('operator_id');

        $reports = [];
        foreach ($operators as $operator) {
            $rows = $calls->get($operator->id, collect());
            if ($operator->id === $manager->id && $rows->isEmpty() && ! $leads->has($operator->id)) {
                continue;
            }
            $counts = $rows->countBy('result');
            $reports[] = [
                'name' => $operator->name, 'completed' => (int) $done->get($operator->id, 0),
                'target' => CustomerCallPlan::TARGET, 'total' => $rows->count(),
                'interested' => $counts->get('interested', 0), 'leads' => (int) $leads->get($operator->id, 0),
                'outcomes' => $counts->mapWithKeys(fn ($count, $key) => [CustomerCallPlan::OUTCOMES[$key] ?? 'سایر' => $count])->all(),
                'calls' => $rows->map(fn ($row) => [
                    'name' => $row->name ?: trim($row->first_name.' '.$row->last_name) ?: 'مشتری',
                    'time' => Fmt::fa(JalaliDate::format($row->created_at, 'H:i')),
                    'result' => CustomerCallPlan::OUTCOMES[$row->result] ?? 'سایر', 'note' => $row->note,
                ])->all(),
            ];
        }

        return $reports;
    }
}
