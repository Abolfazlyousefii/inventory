<?php

namespace App\Support;

use App\Models\MessengerMessage;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/** Group permissions are independent of ERP administrative roles. */
class MessengerGroups
{
    public static function membership(int $group, int $me, bool $lock = false): object
    {
        $query = DB::table('messenger_groups')->where('id', $group);
        $row = ($lock ? $query->lockForUpdate() : $query)->first();
        abort_unless($row, 403);
        $membership = DB::table('messenger_group_members')->where(['group_id' => $group, 'user_id' => $me]);
        $member = ($lock ? $membership->lockForUpdate() : $membership)->first();
        abort_unless($member, 403);
        $member->name = $row->name;
        $member->image_key = $row->image_key ?? null;
        $member->image_mime = $row->image_mime ?? null;
        $member->image_size = $row->image_size ?? null;
        $member->allow_forward = (bool) $row->allow_forward;
        $member->members_can_pin = (bool) $row->members_can_pin;
        return $member;
    }

    public static function query(object $member): Builder
    {
        return MessengerMessage::where('group_id', $member->group_id)->where('id', '>', $member->joined_after_id);
    }

    public static function unread(Builder $query, int $me): Builder
    {
        return $query->visibleTo($me)->where('sender_id', '!=', $me)->whereNull('deleted_at')
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('messenger_group_reads')->whereColumn('message_id', 'messenger_messages.id')->where('user_id', $me));
    }

    public static function memberships(int $me)
    {
        return DB::table('messenger_group_members as m')->join('messenger_groups as g', 'g.id', '=', 'm.group_id')
            ->where('m.user_id', $me)->select('m.*', 'g.name', 'g.allow_forward', 'g.members_can_pin', 'g.image_key')->get();
    }

    public static function countUnread(int $me): int
    {
        return self::unread(MessengerMessage::whereExists(fn ($q) => $q->selectRaw('1')->from('messenger_group_members as gm')
            ->whereColumn('gm.group_id', 'messenger_messages.group_id')->where('gm.user_id', $me)->whereColumn('messenger_messages.id', '>', 'gm.joined_after_id')), $me)->count();
    }

    public static function eligible(array $ids): void
    {
        abort_unless(User::activeErpUsers()->whereIn('id', $ids)->count() === count($ids), 403);
    }
}
