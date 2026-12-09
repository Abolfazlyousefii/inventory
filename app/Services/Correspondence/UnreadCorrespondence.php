<?php

namespace App\Services\Correspondence;

use App\Models\Letter;
use App\Models\SystemNotification;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;

/** One read-only projection for the dashboard, sidebar and correspondence inbox. */
final class UnreadCorrespondence
{
    private function notices(User $user): Builder
    {
        // Correspondence notifications are always personal, never role-wide.
        return SystemNotification::query()->unreadFor($user)
            ->where('notifications.user_id', $user->id)
            ->where('notifications.type', 'correspondence')
            ->where('notifications.notifiable_type', Letter::class);
    }

    public function letters(User $user): Builder
    {
        $query = Letter::visibleTo($user)->whereNotNull('letters.sent_at');
        if (!Eligibility::allows($user)) {
            return $query->whereRaw('1 = 0');
        }

        // Reading the bell alone is not the same as opening the letter.
        // Replies and reminders on already-viewed letters also need attention.
        return $query->where(function (Builder $pending) use ($user) {
            $pending->whereHas('mailboxes', fn (Builder $mail) => $mail
                ->where('user_id', $user->id)->whereNull('read_at'))
                ->orWhereIn('letters.id', $this->notices($user)->select('notifications.notifiable_id'));
        });
    }

    public function count(User $user): int
    {
        return Eligibility::allows($user) ? $this->letters($user)->count() : 0;
    }

    public function snapshot(User $user): array
    {
        if (!Eligibility::allows($user)) {
            return ['items' => collect(), 'count' => 0, 'latestNoticeId' => 0, 'latestLetterId' => 0];
        }

        $letters = $this->letters($user);
        $summary = (clone $letters)->selectRaw('COUNT(*) AS total, MAX(letters.id) AS latest_letter_id')->first();
        $latestNotice = $this->notices($user)->whereColumn('notifications.notifiable_id', 'letters.id')
            ->orderByDesc('notifications.id');
        $items = $letters->select('letters.id', 'letters.subject', 'letters.number', 'letters.sent_at', 'letters.updated_at', 'letters.relation_type')
            ->selectSub((clone $latestNotice)->select('notifications.id')->limit(1), 'latest_notice_id')
            ->selectSub((clone $latestNotice)->select('notifications.title')->limit(1), 'notice_title')
            ->selectSub((clone $latestNotice)->select('notifications.created_at')->limit(1), 'notice_created_at')
            ->withCasts(['notice_created_at' => 'datetime'])
            ->orderByDesc('latest_notice_id')->orderByDesc('letters.id')->limit(5)->get();

        return [
            'items' => $items,
            'count' => (int) $summary->total,
            'latestNoticeId' => (int) $items->max('latest_notice_id'),
            'latestLetterId' => (int) $summary->latest_letter_id,
        ];
    }

}
