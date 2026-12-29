<?php

namespace App\Services\Tracking;

use App\Models\Letter;
use App\Support\ArchivedUsers;
use App\Support\JalaliDate;
use App\Support\ProductFinderSearchNormalizer;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/** Company-wide management metadata, intentionally separate from personal letter content access. */
final class HallCorrespondence
{
    private function flow()
    {
        $mail = DB::table('letter_mailboxes as m')->join('letters as owner', 'owner.id', '=', 'm.letter_id')
            ->whereColumn('m.user_id', '!=', 'owner.sender_id')->groupBy('m.letter_id')
            ->selectRaw("m.letter_id, SUM(CASE WHEN m.status='pending' THEN 1 ELSE 0 END) pending, SUM(CASE WHEN m.status='reviewing' THEN 1 ELSE 0 END) reviewing, SUM(CASE WHEN m.status='answered' THEN 1 ELSE 0 END) answered, SUM(CASE WHEN m.status='completed' THEN 1 ELSE 0 END) completed");
        $referrals = DB::table('letter_referrals')->groupBy('letter_id')->selectRaw("letter_id, SUM(CASE WHEN status='pending' THEN 1 ELSE 0 END) pending, SUM(CASE WHEN status='reviewing' THEN 1 ELSE 0 END) reviewing, SUM(CASE WHEN status='answered' THEN 1 ELSE 0 END) answered, SUM(CASE WHEN status='completed' THEN 1 ELSE 0 END) completed, SUM(CASE WHEN status IN ('pending','reviewing') AND due_at < ? THEN 1 ELSE 0 END) late", [now()]);
        $query = DB::table('letters as l')->leftJoinSub(ArchivedUsers::names(), 'sender', 'sender.id', '=', 'l.sender_id')
            ->leftJoinSub($mail, 'm', 'm.letter_id', '=', 'l.id')->leftJoinSub($referrals, 'r', 'r.letter_id', '=', 'l.id')
            ->leftJoin('letter_events as e', fn ($j) => $j->on('e.letter_id', '=', 'l.id')->whereRaw('e.id = (SELECT le.id FROM letter_events le WHERE le.letter_id=l.id ORDER BY le.created_at DESC, le.id DESC LIMIT 1)'))
            ->leftJoinSub(ArchivedUsers::names(), 'actor', 'actor.id', '=', 'e.user_id')->whereNotNull('l.sent_at')
            ->select('l.id', 'l.number', 'l.subject', 'l.priority', 'l.due_at', 'l.sent_at', 'l.closed_at', 'l.sender_id', 'sender.name as sender', 'e.type as event_type', 'actor.name as event_actor')
            ->selectRaw("COALESCE(e.created_at,l.sent_at) activity_at, CASE WHEN l.closed_at IS NOT NULL THEN 'closed' WHEN COALESCE(m.pending,0)+COALESCE(r.pending,0)>0 THEN 'pending' WHEN COALESCE(m.reviewing,0)+COALESCE(r.reviewing,0)>0 THEN 'reviewing' WHEN COALESCE(m.answered,0)+COALESCE(r.answered,0)>0 THEN 'answered' WHEN COALESCE(m.completed,0)+COALESCE(r.completed,0)>0 THEN 'completed' ELSE 'sent' END state")
            ->selectRaw('CASE WHEN l.closed_at IS NULL AND (COALESCE(r.late,0)>0 OR (l.due_at < ? AND COALESCE(m.pending,0)+COALESCE(m.reviewing,0)+COALESCE(r.pending,0)+COALESCE(r.reviewing,0)>0)) THEN 1 ELSE 0 END overdue', [now()]);

        return DB::query()->fromSub($query, 'flow');
    }

    public function snapshot(array $filters): array
    {
        return DB::transaction(function () use ($filters) {
            $base = $this->flow();
            $summary = (clone $base)->selectRaw("COUNT(*) total, COALESCE(SUM(CASE WHEN closed_at IS NOT NULL THEN 1 ELSE 0 END),0) closed, COALESCE(SUM(CASE WHEN closed_at IS NULL THEN 1 ELSE 0 END),0) open, COALESCE(SUM(CASE WHEN state='pending' THEN 1 ELSE 0 END),0) pending, COALESCE(SUM(CASE WHEN state='answered' THEN 1 ELSE 0 END),0) answered, COALESCE(SUM(overdue),0) overdue")->first();
            $query = clone $base;
            if ($filters['status'] === 'open') {
                $query->whereNull('closed_at');
            } elseif ($filters['status'] === 'overdue') {
                $query->where('overdue', 1);
            } elseif ($filters['status'] !== 'all') {
                $query->where('state', $filters['status']);
            }
            if (! empty($filters['priority'])) {
                $query->where('priority', $filters['priority']);
            }
            if (! empty($filters['owner'])) {
                $query->whereIn('id', DB::query()->fromSub($this->assignments(), 'work')->where('user_id', $filters['owner'])->select('letter_id'));
            }
            $search = ProductFinderSearchNormalizer::normalize($filters['q'] ?? '');
            foreach (array_filter(explode(' ', $search)) as $word) {
                $query->where(function ($q) use ($word) {
                    foreach (ProductFinderSearchNormalizer::databaseVariants($word) as $term) {
                        $like = '%'.$term.'%';
                        $q->orWhere('subject', 'like', $like)->orWhere('number', 'like', $like)->orWhere('sender', 'like', $like)
                            ->orWhereExists(fn ($p) => $p->selectRaw('1')->from('letter_mailboxes as pm')->joinSub(ArchivedUsers::names(), 'pu', 'pu.id', '=', 'pm.user_id')->whereColumn('pm.letter_id', 'flow.id')->where('pu.name', 'like', $like));
                    }
                });
            }
            $page = $query->orderByDesc('activity_at')->orderByDesc('id')->paginate(20, ['*'], 'page', $filters['page'] ?? 1);
            $items = $this->present($page->getCollection());

            return ['updated_at' => now()->toIso8601String(), 'scope' => 'company', 'summary_scope' => 'تمام نامه‌های ارسال‌شده شرکت؛ مستقل از فیلترها',
                'overview' => $this->overview(), 'summary' => array_map('intval', (array) $summary), 'items' => $items, 'total' => $page->total(), 'page' => $page->currentPage(), 'has_more' => $page->hasMorePages()];
        });
    }

    private function present($rows): array
    {
        $ids = $rows->pluck('id');
        $people = DB::table('letter_mailboxes as m')->leftJoinSub(ArchivedUsers::names(), 'u', 'u.id', '=', 'm.user_id')->whereIn('m.letter_id', $ids)->orderBy('m.id')->get(['m.letter_id', 'm.user_id', 'm.status', 'u.name'])->groupBy('letter_id');
        $assigned = DB::table('letter_referrals as r')->leftJoinSub(ArchivedUsers::names(), 'u', 'u.id', '=', 'r.to_user_id')->whereIn('r.letter_id', $ids)->whereIn('r.status', ['pending', 'reviewing'])->orderBy('r.id')->get(['r.letter_id', 'r.to_user_id as user_id', 'u.name'])->groupBy('letter_id');

        return $rows->map(function ($row) use ($people, $assigned) {
            $participants = $people->get($row->id, collect());
            $waiting = $participants->filter(fn ($p) => (int) $p->user_id !== (int) $row->sender_id && in_array($p->status, ['pending', 'reviewing'], true))
                ->concat($assigned->get($row->id, collect()))->unique('user_id')->map(fn ($p) => $p->name ?: 'کاربر حذف‌شده')->values()->all();

            return ['id' => (int) $row->id, 'number' => $row->number, 'subject' => $row->subject, 'sender' => $row->sender ?: 'کاربر حذف‌شده',
                'state' => $row->state, 'state_label' => Letter::STATUSES[$row->state] ?? 'ارسال شده', 'priority' => $row->priority, 'priority_label' => Letter::PRIORITIES[$row->priority] ?? 'عادی',
                'sent_at' => JalaliDate::dateTime($row->sent_at), 'due_at' => $row->due_at ? JalaliDate::dateTime($row->due_at) : null, 'overdue' => (bool) $row->overdue,
                'activity_at' => JalaliDate::dateTime($row->activity_at), 'activity' => Letter::EVENTS[$row->event_type] ?? 'ارسال نامه', 'actor' => $row->event_actor ?: $row->sender,
                'waiting_on' => $row->closed_at ? [] : $waiting, 'participants' => $participants->map(fn ($p) => ['name' => $p->name ?: 'کاربر حذف‌شده', 'state' => Letter::STATUSES[$p->status] ?? 'ارسال شده'])->values()->all()];
        })->all();

    }

    /** One open assignment per letter and person, even when both mailbox and referrals exist. */
    private function assignments()
    {
        $mail = DB::table('letter_mailboxes as m')->join('letters as l', 'l.id', '=', 'm.letter_id')
            ->whereNotNull('l.sent_at')->whereNull('l.closed_at')->whereColumn('m.user_id', '!=', 'l.sender_id')
            ->whereIn('m.status', ['pending', 'reviewing'])->select('m.letter_id', 'm.user_id')
            ->selectRaw('CASE WHEN l.due_at < ? THEN 1 ELSE 0 END late', [now()]);
        $referrals = DB::table('letter_referrals as r')->join('letters as l', 'l.id', '=', 'r.letter_id')
            ->whereNotNull('l.sent_at')->whereNull('l.closed_at')->whereIn('r.status', ['pending', 'reviewing'])
            ->select('r.letter_id', 'r.to_user_id as user_id')
            ->selectRaw('CASE WHEN r.due_at < ? OR l.due_at < ? THEN 1 ELSE 0 END late', [now(), now()]);

        return DB::query()->fromSub($mail->unionAll($referrals), 'assignments')->groupBy('letter_id', 'user_id')
            ->select('letter_id', 'user_id')->selectRaw('MAX(late) late');
    }

    private function overview(): array
    {
        $distribution = $this->flow()->groupBy('state')->select('state')->selectRaw('COUNT(*) count')->get()
            ->map(fn ($r) => ['state' => $r->state, 'label' => Letter::STATUSES[$r->state] ?? 'ارسال شده', 'count' => (int) $r->count])->all();
        $owners = DB::query()->fromSub($this->assignments(), 'work')->leftJoinSub(ArchivedUsers::names(), 'u', 'u.id', '=', 'work.user_id')
            ->whereNotIn('work.user_id', ArchivedUsers::ids())->groupBy('work.user_id', 'u.name')->select('work.user_id as id', 'u.name')->selectRaw('COUNT(*) count, SUM(work.late) overdue')
            ->orderByDesc('count')->orderByDesc('overdue')->orderBy('work.user_id')->limit(8)->get()
            ->map(fn ($r) => ['id' => (int) $r->id, 'name' => $r->name ?: 'کاربر حذف‌شده', 'count' => (int) $r->count, 'overdue' => (int) $r->overdue])->all();
        $attentionRows = $this->flow()->whereIn('state', ['pending', 'reviewing'])->orderByDesc('overdue')
            ->orderByRaw("CASE WHEN priority='urgent' THEN 0 WHEN priority='directive' THEN 1 WHEN priority='important' THEN 2 ELSE 3 END")
            ->orderBy('sent_at')->orderBy('id')->limit(5)->get();
        $letters = $this->present($attentionRows);
        $attention = $attentionRows->values()->map(fn ($r, $i) => ['letter' => $letters[$i],
            'age_days' => max(0, (int) Carbon::parse($r->sent_at)->diffInDays(now(), false))])->all();
        $events = DB::table('letter_events as e')->join('letters as l', 'l.id', '=', 'e.letter_id')
            ->leftJoinSub(ArchivedUsers::names(), 'u', 'u.id', '=', 'e.user_id')->whereNotNull('l.sent_at')
            ->whereIn('e.type', ['sent', 'referred', 'referral_status', 'reply', 'status', 'closed'])
            ->orderByDesc('e.created_at')->orderByDesc('e.id')->limit(6)->get(['e.letter_id', 'e.type', 'e.created_at', 'u.name']);
        $recentLetters = collect($this->present($this->flow()->whereIn('id', $events->pluck('letter_id')->unique())->get()))->keyBy('id');
        $recent = $events->map(fn ($e) => ['letter' => $recentLetters[$e->letter_id], 'action' => Letter::EVENTS[$e->type] ?? 'رویداد ثبت‌شده',
            'actor' => $e->name ?: 'کاربر حذف‌شده', 'at' => JalaliDate::dateTime($e->created_at)])->all();

        return compact('distribution', 'owners', 'attention', 'recent');
    }

    public function history(int $id, int $page): array
    {
        abort_unless(DB::table('letters')->where('id', $id)->whereNotNull('sent_at')->exists(), 404);
        $events = DB::table('letter_events as e')->leftJoinSub(ArchivedUsers::names(), 'u', 'u.id', '=', 'e.user_id')->where('e.letter_id', $id)
            ->orderByDesc('e.created_at')->orderByDesc('e.id')->select('e.id', 'e.type', 'e.data', 'e.created_at', 'u.name')->paginate(20, ['*'], 'page', $page);
        $data = $events->getCollection()->mapWithKeys(fn ($e) => [$e->id => json_decode($e->data ?? '{}', true) ?: []]);
        $targets = DB::query()->fromSub(ArchivedUsers::names(), 'staff')->whereIn('id', $data->pluck('target_id')->filter()->all())->pluck('name', 'id');
        $referrals = DB::table('letter_referrals as r')->leftJoinSub(ArchivedUsers::names(), 'u', 'u.id', '=', 'r.to_user_id')->where('r.letter_id', $id)
            ->whereIn('r.id', $data->pluck('referral_id')->filter()->all())->pluck('u.name', 'r.id');

        return ['items' => $events->getCollection()->map(function ($e) use ($data, $targets, $referrals) {
            $safe = $data[$e->id];
            $detail = [];
            if ($e->type === 'referred' && isset($safe['target_id']) && isset($targets[$safe['target_id']])) {
                $detail[] = 'ارجاع به '.$targets[$safe['target_id']];
            }
            if ($e->type === 'referral_status' && isset($safe['referral_id']) && isset($referrals[$safe['referral_id']])) {
                $detail[] = 'ارجاع مربوط به '.$referrals[$safe['referral_id']];
            }
            if (in_array($e->type, ['status', 'referral_status'], true) && isset($safe['status']) && isset(Letter::STATUSES[$safe['status']])) {
                $detail[] = Letter::STATUSES[$safe['status']];
            }

            return ['id' => $e->id, 'action' => Letter::EVENTS[$e->type] ?? 'رویداد ثبت‌شده', 'detail' => implode(' · ', $detail), 'actor' => $e->name ?: 'کاربر حذف‌شده', 'at' => JalaliDate::dateTime($e->created_at)];
        }), 'page' => $events->currentPage(), 'has_more' => $events->hasMorePages(), 'total' => $events->total()];
    }
}
