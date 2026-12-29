<?php

namespace App\Services;

use App\Models\Letter;
use App\Models\LetterEvent;
use App\Models\PersonnelEntry;
use App\Models\User;
use App\Support\ArchivedUsers;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/** Present saved notifications without changing their stored wording or read state. */
final class ArchivedNoticeNames
{
    public static function mask(Collection $notices, User $recipient): void
    {
        if (! ArchivedUsers::ids()) return;

        $personal = $notices->where('user_id', $recipient->id);
        $letters = $personal->where('type', 'correspondence')->where('notifiable_type', Letter::class);
        $keys = self::letterKeys($letters->pluck('notifiable_id'), $recipient);
        foreach ($letters as $notice) {
            if (isset($keys[$notice->unique_key])) {
                $notice->title = self::letterTitle($notice->title);
            }
        }

        $entries = $personal->where('type', 'personnel.workflow')->where('notifiable_type', PersonnelEntry::class);
        if ($entries->isEmpty()) return;
        $leaves = PersonnelEntry::whereIn('id', $entries->pluck('notifiable_id'))
            ->where('kind', 'leave')->whereIn('user_id', ArchivedUsers::ids())->pluck('id')->flip();
        foreach ($entries as $notice) {
            if (! $leaves->has($notice->notifiable_id)) continue;
            if (str_starts_with($notice->title, 'تأیید جایگزینی برای ')) {
                $notice->title = 'تأیید جایگزینی برای '.ArchivedUsers::LABEL;
            }
            if (str_contains((string) $notice->message, ' · ')) {
                $notice->message = ArchivedUsers::LABEL.' · '.Str::after($notice->message, ' · ');
            }
        }
    }

    public static function maskPopup(Collection $letters, User $recipient): void
    {
        $keys = self::letterKeys($letters->whereNotNull('latest_notice_id')->pluck('id'), $recipient);
        foreach ($letters as $letter) {
            if (isset($keys[$letter->notice_key])) {
                $letter->notice_title = self::letterTitle($letter->notice_title);
            }
            unset($letter->notice_key);
        }
    }

    private static function letterTitle(string $title): string
    {
        return str_contains($title, ' از ') ? Str::before($title, ' از ').' از '.ArchivedUsers::LABEL : $title;
    }

    // The sender of a reply is not necessarily the author of the original letter.
    // Match that exact event, including older unscoped notification keys.
    private static function letterKeys(Collection $letterIds, User $recipient): array
    {
        if (! ArchivedUsers::ids() || $letterIds->isEmpty()) return [];
        $events = LetterEvent::whereIn('letter_id', $letterIds->unique())
            ->whereIn('user_id', ArchivedUsers::ids())
            ->whereIn('type', ['sent', 'reply', 'related', 'recipients_updated'])
            ->get(['id', 'letter_id', 'type', 'data->related_letter_id as related_id']);
        $keys = [];
        foreach ($events as $event) {
            $action = match ($event->type) {
                'sent' => 'sent',
                'reply' => 'reply-'.$event->id,
                'related' => 'related-'.$event->related_id,
                'recipients_updated' => 'recipients-'.$event->id,
            };
            $key = "letter:{$event->letter_id}:{$action}:{$recipient->id}";
            $keys[$key] = $keys[NotificationService::scopedEventKey('user:'.$recipient->id, $key)] = true;
        }
        return $keys;
    }
}
