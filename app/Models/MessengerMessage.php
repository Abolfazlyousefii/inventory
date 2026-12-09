<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class MessengerMessage extends Model
{
    protected $fillable = ['sender_id', 'recipient_id', 'client_id', 'body', 'read_at', 'image_key', 'image_mime', 'image_size', 'image_width', 'image_height', 'image_hash', 'group_id', 'edited_at', 'deleted_at', 'revision', 'send_hash', 'reply_to_id', 'forwarded', 'forwarded_from_name'];

    protected $casts = ['read_at' => 'datetime', 'edited_at' => 'datetime', 'deleted_at' => 'datetime', 'revision' => 'integer', 'forwarded' => 'boolean'];

    public function scopeVisibleTo(Builder $query, int $user): Builder
    {
        return $query->whereNotExists(fn ($q) => $q->selectRaw('1')->from('messenger_hidden_messages')->whereColumn('message_id', 'messenger_messages.id')->where('user_id', $user));
    }

    public function scopeForUser(Builder $query, int $user): Builder
    {
        return $query->whereNull('group_id')->where(fn (Builder $q) => $q->where('sender_id', $user)->orWhere('recipient_id', $user));
    }

    public function scopeBetween(Builder $query, int $user, int $peer): Builder
    {
        return $query->whereNull('group_id')->where(fn (Builder $q) => $q->where(fn (Builder $pair) => $pair->where('sender_id', $user)->where('recipient_id', $peer))
            ->orWhere(fn (Builder $pair) => $pair->where('sender_id', $peer)->where('recipient_id', $user)));
    }
}
