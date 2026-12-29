<?php

namespace App\Services\Correspondence;

use App\Models\Letter;
use App\Models\SystemNotification;
use App\Models\User;
use App\Services\ArchivedNoticeNames;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/** One read-only projection for the dashboard, sidebar and correspondence inbox. */
final class UnreadCorrespondence
{
    public function __construct(private MailboxPayments $mailbox) {}

    public function payments(User $user): Builder
    {
        return $this->mailbox->query($user, 'search', ['attention' => 1]);
    }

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
        if (! Eligibility::allows($user)) {
            return 0;
        }

        return $this->letters($user)->count()
            + ($this->mailbox->canList($user, 'search') ? $this->payments($user)->count() : 0);
    }

    public function snapshot(User $user): array
    {
        if (!Eligibility::allows($user)) {
            return ['items' => collect(), 'count' => 0, 'latestNoticeId' => 0, 'latestLetterId' => 0, 'latestPaymentEventId' => 0, 'paymentCount' => 0];
        }

        $letters = $this->letters($user);
        $summary = (clone $letters)->selectRaw('COUNT(*) AS total, MAX(letters.id) AS latest_letter_id')->first();
        $latestNotice = $this->notices($user)->whereColumn('notifications.notifiable_id', 'letters.id')
            ->orderByDesc('notifications.id');
        $items = $letters->select('letters.id', 'letters.subject', 'letters.number', 'letters.sent_at', 'letters.updated_at', 'letters.relation_type')
            ->selectSub((clone $latestNotice)->select('notifications.id')->limit(1), 'latest_notice_id')
            ->selectSub((clone $latestNotice)->select('notifications.title')->limit(1), 'notice_title')
            ->selectSub((clone $latestNotice)->select('notifications.unique_key')->limit(1), 'notice_key')
            ->selectSub((clone $latestNotice)->select('notifications.created_at')->limit(1), 'notice_created_at')
            ->withCasts(['notice_created_at' => 'datetime'])
            ->orderByDesc('latest_notice_id')->orderByDesc('letters.id')->limit(5)->get();

        ArchivedNoticeNames::maskPopup($items, $user);
        $latestNoticeId = (int) $items->max('latest_notice_id');
        $paymentCount = $latestPaymentEventId = 0;
        if ($this->mailbox->canList($user, 'search')) {
            $payments = $this->payments($user);
            $paymentCount = (clone $payments)->count();
            if ($paymentCount) {
                $latestPaymentEventId = (int) DB::table('personnel_events')
                    ->whereIn('personnel_entry_id', (clone $payments)->select('personnel_entries.id'))->max('id');
                $requests = $payments->select(['id','kind','status','title','updated_at','user_id'])
                    ->with('user:id,name')->latest('updated_at')->latest('id')->limit(5)->get();
                // Letter and request primary keys can overlap. Keep both records.
                $items = $items->toBase()->concat($requests)
                    ->sortByDesc(fn ($item) => ($item->notice_created_at ?? $item->updated_at ?? $item->sent_at)?->getTimestamp())
                    ->take(5)->values();
            }
        }

        return [
            'items' => $items,
            'count' => (int) $summary->total + $paymentCount,
            'paymentCount' => $paymentCount,
            'latestPaymentEventId' => $latestPaymentEventId,
            'latestNoticeId' => $latestNoticeId,
            'latestLetterId' => (int) $summary->latest_letter_id,
        ];
    }

}
