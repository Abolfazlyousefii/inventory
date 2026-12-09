<?php

namespace App\Services;

use App\Models\MessengerMessage;
use App\Models\SystemNotification;
use App\Models\User;
use App\Support\MessengerAccess;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Native notification batches. Notification reads and message reads deliberately differ. */
class MessengerNotificationService
{
    public const TYPE = 'messenger';

    /** Acquire conversation participant locks before assigning a message ID.
     * Group membership is already locked by the caller; notification reads use the same user lock.
     */
    public function lockParticipants(int $sender, int $peer): void
    {
        $participants = User::query();
        if ($peer < 0) {
            $participants->where(fn ($q) => $q->whereKey($sender)->orWhereIn('id', DB::table('messenger_group_members')
                ->where('group_id', -$peer)->select('user_id')));
        } else {
            $participants->whereIn('id', [$sender, $peer]);
        }
        $users = $participants->orderBy('id')->lockForUpdate()->get(['id', 'is_active', 'can_access_erp'])->keyBy('id');
        abort_unless(MessengerAccess::allows($users->get($sender)), 403);
        if ($peer > 0) abort_unless(MessengerAccess::allows($users->get($peer)), 403);
    }

    /** Called in the same transaction as the first successful insert of a message. */
    public function record(MessengerMessage $message): void
    {
        if (! MessengerAccess::enabled()) return;
        $sender = (int) $message->sender_id;
        $group = (int) $message->group_id;
        $targets = User::activeErpUsers()->where('id', '!=', $sender);
        if ($group) {
            $targets->whereIn('id', DB::table('messenger_group_members')->where('group_id', $group)
                ->where('joined_after_id', '<', $message->id)->select('user_id'));
        } else {
            $targets->whereKey($message->recipient_id);
        }
        // Serialize batching with the normal read/read-all operations for each recipient.
        // Do not put chat contents in the generic notification table.
        foreach ($targets->orderBy('id')->lockForUpdate()->get() as $recipient) {
            $peer = $group ? -$group : $sender;
            $pending = SystemNotification::query()->where('notifications.user_id', $recipient->id)
                ->where('notifications.type', self::TYPE)->unreadFor($recipient)
                ->whereExists(function ($q) use ($group, $sender, $recipient) {
                    $q->selectRaw('1')->from('messenger_messages as latest')
                        ->whereColumn('latest.id', 'notifications.notifiable_id');
                    if ($group) {
                        $q->where('latest.group_id', $group)->whereExists(fn ($m) => $m->selectRaw('1')
                            ->from('messenger_group_members as member')->where('member.group_id', $group)
                            ->where('member.user_id', $recipient->id)->whereColumn('member.joined_after_id', '<', 'latest.id'));
                    } else {
                        $q->whereNull('latest.group_id')->where('latest.sender_id', $sender)->where('latest.recipient_id', $recipient->id);
                    }
                })->orderByDesc('notifications.id')->lockForUpdate()->first();

            if ($pending) {
                // Preserve a stable card ID, sort by the newest arrival, and avoid regressing
                // the range if concurrent message transactions acquire the lock out of order.
                $data = $pending->data ?? [];
                $data['peer'] = $peer;
                $data['first_id'] = min((int) ($data['first_id'] ?? $pending->notifiable_id), (int) $message->id);
                if ($message->id > $pending->notifiable_id) {
                    $pending->notifiable_id = $message->id;
                }
                $pending->data = $data;
                if ($message->created_at->gt($pending->created_at)) $pending->created_at = $message->created_at;
                $pending->save();
            } else {
                app(NotificationService::class)->notifyUser($recipient, [
                    'type' => self::TYPE, 'title' => 'پیام جدید', 'message' => null,
                    'notifiable_type' => MessengerMessage::class, 'notifiable_id' => $message->id,
                    'data' => ['peer' => $peer, 'first_id' => (int) $message->id],
                    'unique_key' => 'messenger:'.(int) $message->id,
                ]);
            }
        }
    }

    /** Apply the same membership and ERP access rules to the native inbox, count and reads. */
    public static function restrict(Builder $query, User $user): void
    {
        $query->where(function (Builder $scope) use ($user) {
            $scope->where('notifications.type', '!=', self::TYPE);
            if (!MessengerAccess::allows($user)) return;
            $scope->orWhere(function (Builder $chat) use ($user) {
                $chat->where('notifications.type', self::TYPE)->where('notifications.user_id', $user->id)
                    ->whereExists(function ($q) use ($user) {
                        $q->selectRaw('1')->from('messenger_messages as latest')
                            ->whereColumn('latest.id', 'notifications.notifiable_id')
                            ->where('latest.sender_id', '!=', $user->id)
                            ->where(function ($visibility) use ($user) {
                                $visibility->where(function ($private) use ($user) {
                                    $private->whereNull('latest.group_id')->where('latest.recipient_id', $user->id)
                                        ->whereIn('latest.sender_id', User::activeErpUsers()->select('id'));
                                })->orWhereExists(fn ($group) => $group->selectRaw('1')->from('messenger_group_members as member')
                                    ->whereColumn('member.group_id', 'latest.group_id')->where('member.user_id', $user->id)
                                    ->whereColumn('member.joined_after_id', '<', 'latest.id'));
                            });
                    });
            });
        });
    }

    /** Resolve current authorized content, not a snapshot of possibly deleted private data. */
    public function presentation(SystemNotification $notice, User $user): ?array
    {
        if ($notice->type !== self::TYPE || (int) $notice->user_id !== (int) $user->id || !MessengerAccess::allows($user)) return null;
        $latest = MessengerMessage::find($notice->notifiable_id);
        if (!$latest || (int) $latest->sender_id === (int) $user->id) return null;
        $me = (int) $user->id;
        $group = (int) $latest->group_id;
        $first = (int) ($notice->data['first_id'] ?? $latest->id);
        $query = MessengerMessage::visibleTo($me)->whereNull('deleted_at')->where('sender_id', '!=', $me)
            ->whereBetween('id', [$first, $latest->id]);
        if ($group) {
            $member = DB::table('messenger_group_members as member')->join('messenger_groups as g', 'g.id', '=', 'member.group_id')
                ->where('member.user_id', $me)->where('member.group_id', $group)->first(['g.name', 'member.joined_after_id']);
            if (!$member || $latest->id <= $member->joined_after_id) return null;
            $query->where('group_id', $group)->where('id', '>', $member->joined_after_id);
            $person = ['id' => -$group, 'group_id' => $group, 'name' => $member->name];
        } else {
            if ((int) $latest->recipient_id !== $me) return null;
            $sender = User::activeErpUsers()->find($latest->sender_id);
            if (!$sender) return null;
            $query->whereNull('group_id')->where('recipient_id', $me)->where('sender_id', $sender->id);
            $person = ['id' => (int) $sender->id, 'name' => $sender->name];
        }
        $count = (clone $query)->count();
        if (!$count) {
            // Preserve the notification's history without exposing removed message content.
            $text = 'پیام دیگر در دسترس نیست.';
        } elseif ($count > 2) {
            $text = $count.($group ? ' پیام جدید در ' : ' پیام جدید از ').$person['name'];
        } else {
            $rows = $query->orderBy('id')->limit(2)->get();
            $senders = $group ? User::whereIn('id', $rows->pluck('sender_id'))->pluck('name', 'id') : collect();
            $text = $rows->map(function ($row) use ($group, $senders) {
                $body = Str::squish((string) $row->body);
                return ($group ? Str::limit($senders->get($row->sender_id) ?? 'کاربر', 40).': ' : '')
                    .($body !== '' ? Str::limit($body, 50, '…') : ($row->image_key ? 'تصویر' : 'پیام'));
            })->implode("\n");
        }
        return ['chat' => $person, 'title' => $person['name'], 'message' => $text];
    }
}
