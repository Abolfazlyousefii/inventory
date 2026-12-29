<?php

namespace App\Http\Controllers;

use App\Models\MessengerMessage;
use App\Models\MessengerProfile;
use App\Models\User;
use App\Support\MessengerAccess;
use App\Support\MessengerGroups as Groups;
use App\Services\MessengerImageStorage;
use App\Services\MessengerNotificationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

class MessengerController extends Controller
{
    private const DELETE_WINDOW_DAYS = 7;

    private function deleteUntil(MessengerMessage $message)
    {
        return $message->created_at->copy()->addDays(self::DELETE_WINDOW_DAYS);
    }

    private function ensureDeletionAllowed(MessengerMessage $message): void
    {
        abort_unless(now()->lt($this->deleteUntil($message)), 403, 'مهلت هفت روزه حذف پیام پایان یافته است.');
    }

    public function sync(Request $request): JsonResponse
    {
        $me = $this->actor($request);
        $data = $request->validate(['list' => 'sometimes|boolean', 'notifications' => 'sometimes|boolean', 'peer' => 'sometimes|integer|not_in:0', 'after' => 'sometimes|integer|min:0', 'before' => 'sometimes|integer|min:1', 'from_unread' => 'sometimes|boolean', 'known' => 'sometimes|string|max:5000|regex:/^[1-9]\d{0,18}:\d{1,10}:[01](,[1-9]\d{0,18}:\d{1,10}:[01])*$/']);
        $result = ['count' => $this->unread($me)];
        if ($request->boolean('notifications')) {
            $result['notifications'] = $result['count'] ? $this->notificationSummaries($me) : [];
            // The launcher count always comes from the same unread query as the read endpoint.
        }
        if ($request->boolean('list')) $result['conversations'] = $this->conversations($me);
        if (isset($data['peer'])) {
            $id = (int) $data['peer'];
            $member = $id < 0 ? Groups::membership(-$id, $me) : null;
            $peer = $member ? null : $this->peer($me, $id);
            $base = $member ? Groups::query($member) : MessengerMessage::between($me, $id);
            $query = (clone $base)->visibleTo($me)->whereNull('deleted_at');
            $unreadQuery = $member ? Groups::unread(clone $base, $me) : $this->privateUnread($me)->where('sender_id', $id);
            $unreadState = (clone $unreadQuery)->selectRaw('COUNT(*) AS unread_count, MIN(id) AS oldest_unread_id')->first();
            $oldestUnread = $unreadState->oldest_unread_id;
            $after = $data['after'] ?? null; $before = $data['before'] ?? null;
            if ($request->boolean('from_unread')) {
                abort_if($after !== null || $before !== null, 422);
                if ($oldestUnread !== null) $after = (int) $oldestUnread - 1;
            }
            abort_if($after !== null && $before !== null, 422);
            if ($after !== null) $query->where('id', '>', $after)->orderBy('id');
            else { if ($before !== null) $query->where('id', '<', $before); $query->orderByDesc('id'); }
            $rows = $query->limit(51)->get();
            $result['has_more'] = $rows->count() > 50;
            $result['messages'] = $this->messages($rows->take(50)->sortBy('id')->values(), $me, $member !== null);
            if (isset($data['known'])) {
                $known = [];
                foreach (explode(',', $data['known']) as $item) { [$knownId, $revision, $read] = explode(':', $item); $known[$knownId] = [(int) $revision, (bool) $read]; }
                abort_if(count($known) > 150, 422);
                $existing = (clone $base)->visibleTo($me)->whereIn('id', array_keys($known))->get(['id', 'revision', 'read_at', 'sender_id', 'group_id']);
                $result['hidden_ids'] = DB::table('messenger_hidden_messages')->where('user_id', $me)->whereIn('message_id', (clone $base)->whereIn('id', array_keys($known))->select('id'))->pluck('message_id')->map(fn ($id) => (int) $id)->values();
                $reads = $member ? $this->groupReadTimes($existing, $me) : collect();
                if ($member) {
                    $result['sender_updates'] = (object) User::with('messengerProfile')->whereIn('id', $existing->pluck('sender_id')->unique())->get()->mapWithKeys(fn (User $user) => [$user->id => $this->person($user)])->all();
                }
                $changed = $existing->filter(fn ($m) => $m->revision > $known[$m->id][0] || ($known[$m->id][1] !== ($member ? $reads->has($m->id) : $m->read_at !== null)))->pluck('id');
                $result['updates'] = $this->messages((clone $base)->visibleTo($me)->whereIn('id', $changed)->get(), $me, $member !== null);
                $result['reply_updates'] = (object) $this->replies((clone $base)->visibleTo($me)->whereIn('id', $existing->pluck('id'))->whereNotNull('reply_to_id')->get(), $me);
            }
            if ($after !== null && !$member) {
                $result['receipts'] = (clone $base)->visibleTo($me)->where('sender_id', $me)->whereNotNull('read_at')->orderByDesc('id')->limit(100)->pluck('read_at', 'id');
            }
            $result['pinned'] = $this->pinned($me, $id, $base);

            $result['peer'] = ($member ? $this->groupPerson($member) : $this->person($peer) + ['can_send' => MessengerAccess::allows($peer)])
                + ['chat_delete_until' => $this->chatDeleteUntil($base, $me), 'unread' => (int) $unreadState->unread_count, 'oldest_unread_id' => $oldestUnread === null ? null : (int) $oldestUnread];
        }
        return $this->json($result);
    }

    public function people(Request $request): JsonResponse
    {
        $me = $this->actor($request);
        $data = $request->validate(['q' => 'nullable|string|max:100', 'page' => 'sometimes|integer|min:1']);
        $term = trim($data['q'] ?? '');
        $query = User::activeErpUsers()->with('messengerProfile')->where('id', '!=', $me);
        if ($term !== '') $query->where(fn ($q) => $q->where('name', 'like', '%'.$term.'%')->orWhere('position', 'like', '%'.$term.'%'));
        $page = $query->orderBy('name')->orderBy('id')->simplePaginate(50, ['id', 'name', 'position'], 'page', $data['page'] ?? 1);
        return $this->json(['people' => $page->getCollection()->map(fn (User $user) => $this->person($user))->values(), 'has_more' => $page->hasMorePages()]);
    }

    public function send(Request $request, int $peer, MessengerImageStorage $images): JsonResponse
    {
        $me = $this->actor($request);
        abort_if($peer === 0, 403);
        if ($peer > 0) abort_unless(MessengerAccess::allows($this->peer($me, $peer)), 403);
        else Groups::membership(-$peer, $me);
        $data = $request->validate(['body' => 'nullable|string|max:4000', 'client_id' => 'required|uuid', 'image' => 'nullable|file|image|mimes:jpg,jpeg,png,webp,gif|max:8192', 'reply_to_id' => 'nullable|integer|min:1']);
        $body = trim($data['body'] ?? ''); $file = $request->file('image');
        abort_if($body === '' && !$file, 422, 'متن پیام یا تصویر لازم است.');
        $metadata = $file ? $images->metadata($file) : [];
        $identity = ['sender_id' => $me, 'client_id' => $data['client_id']]; $key = null;
        $replyId = isset($data['reply_to_id']) ? (int) $data['reply_to_id'] : null;
        $fingerprint = $this->sendFingerprint($body, $metadata['image_hash'] ?? null, $replyId);
        if ($replyId && !MessengerMessage::where($identity)->exists()) $this->validateReply($me, $peer, $replyId);
        // Upload outside the group lock; membership is checked again before committing.
        try {
            if (!MessengerMessage::where($identity)->exists() && $file) $key = $images->store($file, $metadata);
            $persist = function () use ($peer, $me, $identity, $body, $key, $metadata, $fingerprint, $replyId) {
                if ($peer < 0) Groups::membership(-$peer, $me, true);
                app(MessengerNotificationService::class)->lockParticipants($me, $peer);
                if ($replyId && !MessengerMessage::where($identity)->exists()) $this->validateReply($me, $peer, $replyId);
                $row = MessengerMessage::firstOrCreate($identity, ['recipient_id' => $peer > 0 ? $peer : null, 'group_id' => $peer < 0 ? -$peer : null, 'body' => $body, 'image_key' => $key, 'send_hash' => $fingerprint, 'reply_to_id' => $replyId] + $metadata);
                if ($row->wasRecentlyCreated) app(MessengerNotificationService::class)->record($row);
                return $row;
            };
            $message = DB::transaction($persist, 3);
        } catch (Throwable $exception) {
            if ($key !== null) { try { if (!MessengerMessage::where('image_key', $key)->exists()) $images->discard($key); } catch (Throwable) {} }
            if ($exception instanceof \Symfony\Component\HttpKernel\Exception\HttpExceptionInterface) throw $exception;
            abort(503, 'ذخیره پیام ناموفق بود. دوباره تلاش کنید.');
        }
        if ($key !== null && $message->image_key !== $key) $images->discard($key);
        abort_unless(($peer > 0 ? (int) $message->recipient_id === $peer && !$message->group_id : (int) $message->group_id === -$peer)
            && ($message->send_hash ? hash_equals($message->send_hash, $fingerprint) : ($message->body === $body && $message->image_hash === ($metadata['image_hash'] ?? null) && (int) $message->reply_to_id === (int) $replyId)), 409);
        if ($peer < 0) abort_unless($message->id > Groups::membership(-$peer, $me)->joined_after_id, 403);
        if (!MessengerMessage::visibleTo($me)->whereKey($message->id)->exists()) return $this->json(['message' => ['id' => (int) $message->id, 'hidden' => true]]);
        return $this->json(['message' => $this->message($message, $me)], $message->wasRecentlyCreated ? 201 : 200);
    }

    public function image(Request $request, int $message, MessengerImageStorage $images): StreamedResponse
    {
        $row = $this->accessibleMessage($this->actor($request), $message);
        abort_if($row->deleted_at, 404);
        return $this->streamImage($row, $images);
    }

    public function read(Request $request, int $peer): JsonResponse
    {
        $me = $this->actor($request);
        $data = $request->validate(['ids' => 'required|array|min:1|max:100', 'ids.*' => 'required|integer|min:1|distinct']);
        if ($peer < 0) {
            DB::transaction(function () use ($peer, $me, $data) {
                $member = Groups::membership(-$peer, $me, true);
                $query = Groups::query($member)->where('sender_id', '!=', $me)->whereIn('id', $data['ids']);
                abort_unless((clone $query)->count() === count($data['ids']), 403);
                $rows = $query->visibleTo($me)->whereNull('deleted_at')->pluck('id')->map(fn ($id) => ['message_id' => $id, 'user_id' => $me, 'read_at' => now()])->all();
                if ($rows) DB::table('messenger_group_reads')->insertOrIgnore($rows);
            });
        } else {
            $this->peer($me, $peer);
            $query = MessengerMessage::whereNull('group_id')->where('recipient_id', $me)->where('sender_id', $peer)->whereIn('id', $data['ids']);
            abort_unless((clone $query)->count() === count($data['ids']), 403);
            $query->visibleTo($me)->whereNull('deleted_at')->whereNull('read_at')->update(['read_at' => now()]);
        }
        $remaining = $peer < 0 ? Groups::unread(Groups::query(Groups::membership(-$peer, $me)), $me) : $this->privateUnread($me)->where('sender_id', $peer);
        $state = $remaining->selectRaw('COUNT(*) AS unread_count, MIN(id) AS oldest_unread_id')->first();
        return $this->json(['count' => $this->unread($me), 'peer_unread' => (int) $state->unread_count, 'oldest_unread_id' => $state->oldest_unread_id === null ? null : (int) $state->oldest_unread_id]);
    }

    public function editMessage(Request $request, int $message): JsonResponse
    {
        $me = $this->actor($request);
        $data = $request->validate(['body' => 'present|nullable|string|max:4000', 'revision' => 'required|integer|min:0']);
        $row = $this->mutate($me, $message, function ($row) use ($data) {
            abort_if($row->deleted_at || (int) $row->revision !== (int) $data['revision'], 409);
            abort_unless(now()->lt($this->deleteUntil($row)), 403, 'مهلت هفت روزه ویرایش پیام پایان یافته است.');
            $body = trim($data['body'] ?? ''); abort_if($body === '' && !$row->image_key, 422);
            if ($row->body !== $body) $row->forceFill(['send_hash' => $row->send_hash ?? $this->sendFingerprint($row->body, $row->image_hash, $row->reply_to_id), 'body' => $body, 'edited_at' => now(), 'revision' => $row->revision + 1])->save();
        });
        return $this->json(['message' => $this->message($row, $me)]);
    }

    public function deleteMessage(Request $request, int $message, MessengerImageStorage $images): JsonResponse
    {
        $me = $this->actor($request);
        $data = $request->validate(['scope' => 'sometimes|required|in:me,everyone']);
        if (($data['scope'] ?? 'everyone') === 'me') {
            DB::transaction(function () use ($me, $message) {
                $initial = $this->accessibleMessage($me, $message, false, true);
                if ($initial->group_id) Groups::membership((int) $initial->group_id, $me, true);
                $row = $this->accessibleMessage($me, $message, true, true);
                if (!DB::table('messenger_hidden_messages')->where(['message_id' => $row->id, 'user_id' => $me])->exists()) {
                    abort_if($row->deleted_at, 404);
                    $this->ensureDeletionAllowed($row);
                    DB::table('messenger_hidden_messages')->insertOrIgnore(['message_id' => $row->id, 'user_id' => $me]);
                }
            });
            return $this->json(['hidden_id' => $message, 'count' => $this->unread($me)]);
        }
        $row = $this->mutate($me, $message, function ($row) {
            if (!$row->deleted_at) {
                $this->ensureDeletionAllowed($row);
                $row->forceFill(['send_hash' => $row->send_hash ?? $this->sendFingerprint($row->body, $row->image_hash, $row->reply_to_id), 'body' => '', 'deleted_at' => now(), 'revision' => $row->revision + 1])->save();
            }
            DB::table('messenger_pins')->where('message_id', $row->id)->delete();
        });
        // Commit the tombstone before best-effort removal. The key is never served again.
        if ($row->image_key) $images->discard($row->image_key);
        return $this->json(['message' => $this->message($row, $me), 'count' => $this->unread($me)]);
    }

    private function chatDeleteUntil($base, int $me): ?string
    {
        $oldest = (clone $base)->visibleTo($me)->whereNull('deleted_at')->orderBy('created_at')->first(['created_at']);
        return $oldest ? $this->deleteUntil($oldest)->toIso8601String() : null;
    }

    /** Clear only this user's visible history; never remove another user's messages or S3 objects. */
    public function deleteConversation(Request $request, int $peer): JsonResponse
    {
        $me = $this->actor($request);
        abort_if($peer === 0, 403);
        DB::transaction(function () use ($me, $peer) {
            if ($peer < 0) {
                $base = Groups::query(Groups::membership(-$peer, $me, true));
            } else {
                $this->peer($me, $peer);
                $base = MessengerMessage::between($me, $peer);
            }
            $rows = $base->visibleTo($me)->whereNull('deleted_at')->orderBy('id')->lockForUpdate()->get(['id', 'created_at']);
            // Validate every row before hiding anything. A single expired message blocks the entire operation.
            foreach ($rows as $row) $this->ensureDeletionAllowed($row);
            foreach ($rows->chunk(500) as $chunk) {
                DB::table('messenger_hidden_messages')->insertOrIgnore($chunk->map(fn ($row) => ['message_id' => $row->id, 'user_id' => $me])->all());
            }
        });
        return $this->json(['count' => $this->unread($me), 'conversations' => $this->conversations($me)]);
    }

    public function forwardMessage(Request $request, int $message, MessengerImageStorage $images): JsonResponse
    {
        $me = $this->actor($request);
        $data = $request->validate(['peer' => 'required|integer|not_in:0', 'client_id' => 'required|uuid']);
        $peer = (int) $data['peer'];
        if ($peer > 0) $this->peer($me, $peer);
        $initial = $this->accessibleMessage($me, $message);
        $groups = array_unique(array_filter([(int) $initial->group_id, $peer < 0 ? -$peer : 0]));
        sort($groups, SORT_NUMERIC);
        $identity = ['sender_id' => $me, 'client_id' => $data['client_id']];
        $fingerprint = hash('sha256', 'forward:'.$message.':'.$peer);
        $key = null;
        try {
            $copy = DB::transaction(function () use ($me, $message, $peer, $groups, $identity, $fingerprint, $images, &$key) {
                // Lock groups in a consistent order; policy and membership changes serialize with forwarding.
                foreach ($groups as $group) { $member = Groups::membership($group, $me, true); abort_unless($member->allow_forward, 403); }
                app(MessengerNotificationService::class)->lockParticipants($me, $peer);
                $source = $this->accessibleMessage($me, $message, true);
                $existing = MessengerMessage::where($identity)->lockForUpdate()->first();
                if ($existing) {
                    abort_unless($existing->forwarded && $existing->send_hash && hash_equals($existing->send_hash, $fingerprint)
                        && ($peer > 0 ? !$existing->group_id && (int) $existing->recipient_id === $peer : (int) $existing->group_id === -$peer), 409);
                    if ($peer < 0) abort_unless($existing->id > Groups::membership(-$peer, $me)->joined_after_id, 403);
                    return $existing;
                }
                abort_if($source->deleted_at, 404);
                if ($peer > 0) $this->peer($me, $peer);
                if ($source->image_key) $key = $images->duplicate($source->image_key, $source->image_mime);
                $row = MessengerMessage::create($identity + [
                    'recipient_id' => $peer > 0 ? $peer : null, 'group_id' => $peer < 0 ? -$peer : null,
                    'body' => $source->body, 'forwarded' => true,
                    'forwarded_from_name' => $source->forwarded ? $source->forwarded_from_name : $this->forwardAuthor($source), 'send_hash' => $fingerprint, 'image_key' => $key,
                    'image_mime' => $source->image_mime, 'image_size' => $source->image_size, 'image_width' => $source->image_width,
                    'image_height' => $source->image_height, 'image_hash' => $source->image_hash,
                ]);
                app(MessengerNotificationService::class)->record($row);
                return $row;
            });
        } catch (Throwable $exception) {
            if ($key) { try { if (!MessengerMessage::where('image_key', $key)->exists()) $images->discard($key); } catch (Throwable) {} }
            if ($exception instanceof \Symfony\Component\HttpKernel\Exception\HttpExceptionInterface || $exception instanceof \Illuminate\Database\Eloquent\ModelNotFoundException) throw $exception;
            abort(503, 'ارسال مجدد پیام ناموفق بود. دوباره تلاش کنید.');
        }
        if (!MessengerMessage::visibleTo($me)->whereKey($copy->id)->exists()) return $this->json(['message' => ['id' => (int) $copy->id, 'hidden' => true]]);
        return $this->json(['message' => $this->message($copy, $me)], $copy->wasRecentlyCreated ? 201 : 200);
    }

    private function forwardAuthor(MessengerMessage $source): ?string
    {
        $author = User::find($source->sender_id);
        return $author ? Str::limit($author->name, 255, '') : null;
    }

    private function conversationKey(int $me, int $peer): string
    {
        return $peer < 0 ? 'g:'.(-$peer) : 'p:'.min($me, $peer).':'.max($me, $peer);
    }

    private function pinned(int $me, int $peer, $base): ?array
    {
        $id = DB::table('messenger_pins')->where('conversation_key', $this->conversationKey($me, $peer))->value('message_id');
        if (!$id) return null;
        $row = (clone $base)->visibleTo($me)->whereNull('deleted_at')->whereKey($id)->first();
        return $row ? ['id' => (int) $row->id, 'body' => Str::limit($row->body, 180), 'image' => (bool) $row->image_key] : null;
    }

    public function pinMessage(Request $request, int $message): JsonResponse
    {
        $me = $this->actor($request);
        $data = $request->validate(['pinned' => 'required|boolean']);
        $peer = DB::transaction(function () use ($me, $message, $data) {
            $initial = $this->accessibleMessage($me, $message);
            if ($initial->group_id) { $member = Groups::membership((int) $initial->group_id, $me, true); abort_unless($member->is_admin || $member->members_can_pin, 403); }
            $row = $this->accessibleMessage($me, $message, true); abort_if($row->deleted_at, 404);
            $peer = $row->group_id ? -(int) $row->group_id : (int) ($row->sender_id == $me ? $row->recipient_id : $row->sender_id);
            $key = $this->conversationKey($me, $peer);
            if ($data['pinned']) DB::table('messenger_pins')->upsert([['conversation_key' => $key, 'message_id' => $row->id]], ['conversation_key'], ['message_id']);
            else DB::table('messenger_pins')->where('conversation_key', $key)->where('message_id', $row->id)->delete();
            return $peer;
        });
        $base = $peer < 0 ? Groups::query(Groups::membership(-$peer, $me)) : MessengerMessage::between($me, $peer);
        return $this->json(['pinned' => $this->pinned($me, $peer, $base)]);
    }

    private function mutate(int $me, int $id, callable $apply): MessengerMessage
    {
        return DB::transaction(function () use ($me, $id, $apply) {
            $initial = $this->accessibleMessage($me, $id);
            if ($initial->group_id) Groups::membership((int) $initial->group_id, $me, true);
            $row = $this->accessibleMessage($me, $id, true);
            abort_unless((int) $row->sender_id === $me, 403);
            $apply($row); return $row;
        });
    }

    private function accessibleMessage(int $me, int $id, bool $lock = false, bool $includeHidden = false): MessengerMessage
    {
        $query = MessengerMessage::query()->where('id', $id)->where(function ($q) use ($me) {
            $q->where(fn ($direct) => $direct->whereNull('group_id')->where(fn ($pair) => $pair->where('sender_id', $me)->orWhere('recipient_id', $me)))
                ->orWhereExists(fn ($g) => $g->selectRaw('1')->from('messenger_group_members as gm')->whereColumn('gm.group_id', 'messenger_messages.group_id')->where('gm.user_id', $me)->whereColumn('messenger_messages.id', '>', 'gm.joined_after_id'));
        });
        if (!$includeHidden) $query->visibleTo($me);
        $row = ($lock ? $query->lockForUpdate() : $query)->firstOrFail();
        if (!$row->group_id) $this->peer($me, (int) ($row->sender_id == $me ? $row->recipient_id : $row->sender_id));
        return $row;
    }

    public function createGroup(Request $request): JsonResponse
    {
        $me = $this->actor($request);
        $data = $request->validate(['name' => 'required|string|max:100', 'members' => 'required|array|min:1|max:99', 'members.*' => 'required|integer|min:1|distinct']);
        $ids = array_map('intval', $data['members']); abort_if(in_array($me, $ids, true) || trim($data['name']) === '', 422); Groups::eligible($ids);
        $id = DB::transaction(function () use ($me, $ids, $data) {
            $id = DB::table('messenger_groups')->insertGetId(['name' => trim($data['name']), 'created_at' => now(), 'updated_at' => now()]);
            DB::table('messenger_group_members')->insert(array_map(fn ($user) => ['group_id' => $id, 'user_id' => $user, 'is_admin' => $user === $me, 'joined_after_id' => 0], [$me, ...$ids]));
            return $id;
        });
        return $this->json(['group' => $this->groupPerson(Groups::membership($id, $me))], 201);
    }

    public function groupInfo(Request $request, int $group): JsonResponse
    {
        $me = $this->actor($request); $member = Groups::membership($group, $me);
        $members = DB::table('messenger_group_members')->where('group_id', $group)->get()->keyBy('user_id');
        $users = User::withoutArchived()->with('messengerProfile')->whereIn('id', $members->keys())->orderBy('name')->get();
        return $this->json(['group' => $this->groupPerson($member), 'members' => $users->map(fn ($u) => $this->person($u) + ['admin' => (bool) $members[$u->id]->is_admin, 'self' => (int) $u->id === $me, 'active' => MessengerAccess::allows($u)])->values()]);
    }

    public function manageGroup(Request $request, int $group): JsonResponse
    {
        $me = $this->actor($request);
        $data = $request->validate(['action' => 'required|in:add,remove,promote,demote,rename,settings', 'user_id' => 'required_if:action,add,remove,promote,demote|integer|min:1', 'name' => 'required_if:action,rename|string|max:100', 'allow_forward' => 'required_if:action,settings|boolean', 'members_can_pin' => 'required_if:action,settings|boolean']);
        DB::transaction(function () use ($group, $me, $data) {
            $member = Groups::membership($group, $me, true); abort_unless($member->is_admin, 403);
            $action = $data['action'];
            if ($action === 'settings') { DB::table('messenger_groups')->where('id', $group)->update(['allow_forward' => (bool) $data['allow_forward'], 'members_can_pin' => (bool) $data['members_can_pin'], 'updated_at' => now()]); return; }
            if ($action === 'rename') { abort_if(trim($data['name']) === '', 422); DB::table('messenger_groups')->where('id', $group)->update(['name' => trim($data['name']), 'updated_at' => now()]); return; }
            $id = (int) $data['user_id']; $table = DB::table('messenger_group_members')->where('group_id', $group); $target = (clone $table)->where('user_id', $id); $row = $target->first();
            if ($action === 'add') {
                Groups::eligible([$id]); if ($row) return;
                abort_if((clone $table)->count() >= 100, 422, 'حداکثر ۱۰۰ عضو مجاز است.');
                DB::table('messenger_group_members')->insert(['group_id' => $group, 'user_id' => $id, 'is_admin' => false, 'joined_after_id' => MessengerMessage::where('group_id', $group)->max('id') ?? 0]); return;
            }
            abort_unless($row, 404);
            if ($action === 'promote') { Groups::eligible([$id]); $target->update(['is_admin' => true]); return; }
            if ($row->is_admin) abort_unless((clone $table)->where('user_id', '!=', $id)->where('is_admin', true)->whereIn('user_id', User::activeErpUsers()->select('id'))->exists(), 422, 'گروه باید حداقل یک مدیر فعال داشته باشد.');
            if ($action === 'demote') $target->update(['is_admin' => false]);
            else $target->delete();
        });
        return $this->json(['ok' => true]);
    }

    public function updateGroupImage(Request $request, int $group, MessengerImageStorage $images): JsonResponse
    {
        $me = $this->actor($request);
        abort_unless(Groups::membership($group, $me)->is_admin, 403);
        $request->validate(['image' => 'required_without:remove_image|nullable|file|image|mimes:jpg,jpeg,png,webp,gif|max:2048', 'remove_image' => 'sometimes|boolean']);
        $file = $request->file('image'); $remove = $request->boolean('remove_image');
        abort_if(($file && $remove) || (!$file && !$remove), 422);
        $metadata = $file ? $images->metadata($file) : [];
        $key = null;
        try {
            // Reuse the private profile-image namespace and its validation/storage service.
            if ($file) $key = $images->store($file, $metadata, true);
            $old = DB::transaction(function () use ($group, $me, $key, $metadata) {
                $member = Groups::membership($group, $me, true);
                abort_unless($member->is_admin, 403);
                DB::table('messenger_groups')->where('id', $group)->update([
                    'image_key' => $key, 'image_mime' => $metadata['image_mime'] ?? null,
                    'image_size' => $metadata['image_size'] ?? null, 'updated_at' => now(),
                ]);
                return $member->image_key;
            });
        } catch (Throwable $exception) {
            if ($key) { try { if (!DB::table('messenger_groups')->where('image_key', $key)->exists()) $images->discard($key); } catch (Throwable) {} }
            if ($exception instanceof \Symfony\Component\HttpKernel\Exception\HttpExceptionInterface) throw $exception;
            abort(503, 'ذخیره تصویر گروه ناموفق بود.');
        }
        if ($old && $old !== $key) $images->discard($old);
        return $this->json(['group' => $this->groupPerson(Groups::membership($group, $me))]);
    }

    public function groupImage(Request $request, int $group, MessengerImageStorage $images): StreamedResponse
    {
        $member = Groups::membership($group, $this->actor($request));
        return $this->streamImage($member, $images);
    }

    public function profile(Request $request): JsonResponse
    {
        abort_unless(MessengerAccess::allowsProfile($request->user()), 403);
        $user = $request->user()->load('messengerProfile');
        return $this->json(['profile' => $this->person($user)]);
    }

    public function updateProfile(Request $request, MessengerImageStorage $images): JsonResponse|\Illuminate\Http\RedirectResponse
    {
        abort_unless(MessengerAccess::allowsProfile($request->user()), 403);
        $me = (int) $request->user()->id;
        $request->validateWithBag('profilePhoto', ['display_name' => 'prohibited', 'image' => 'nullable|file|image|mimes:jpg,jpeg,png,webp,gif|max:2048', 'remove_image' => 'sometimes|boolean']);
        $file = $request->file('image'); abort_if($file && $request->boolean('remove_image'), 422);
        try { $metadata = $file ? $images->metadata($file) : []; }
        catch (\Illuminate\Validation\ValidationException $exception) { throw $exception->errorBag('profilePhoto'); }
        $key = null;
        try {
            if ($file) $key = $images->store($file, $metadata, true);
            $old = DB::transaction(function () use ($me, $request, $key, $metadata) {
                User::whereKey($me)->lockForUpdate()->firstOrFail();
                $profile = MessengerProfile::firstOrNew(['user_id' => $me]); $old = $profile->image_key;
                if ($key || $request->boolean('remove_image')) $profile->fill(['image_key' => $key, 'image_mime' => $metadata['image_mime'] ?? null, 'image_size' => $metadata['image_size'] ?? null]);
                $profile->save(); return $old !== $profile->image_key ? $old : null;
            });
        } catch (Throwable) {
            if ($key) { try { if (!MessengerProfile::where('image_key', $key)->exists()) $images->discard($key); } catch (Throwable) {} }
            if (!$request->expectsJson()) return redirect()->to(route('profile.edit').'#profile-photo')->withErrors(['image' => 'ذخیره تصویر نمایه ناموفق بود. دوباره تلاش کنید.'], 'profilePhoto');
            abort(503, 'ذخیره نمایه ناموفق بود.');
        }
        if ($old) $images->discard($old);
        if (!$request->expectsJson()) return redirect()->to(route('profile.edit').'#profile-photo')->with('status', 'profile-photo-updated');
        return $this->profile($request);
    }

    public function profileImage(Request $request, int $user, MessengerImageStorage $images): StreamedResponse
    {
        abort_unless(MessengerAccess::allowsProfile($request->user()), 403);
        // The general profile endpoint is self-service. Legacy messenger
        // avatars remain available to peers only if the chat is enabled.
        if ($request->routeIs('profile.photo.image')) {
            abort_unless((int) $request->user()->id === $user, 403);
        }
        abort_unless(User::activeErpUsers()->whereKey($user)->exists(), 404);
        return $this->streamImage(MessengerProfile::findOrFail($user), $images);
    }

    private function streamImage($row, MessengerImageStorage $images): StreamedResponse
    {
        abort_unless($row->image_key && in_array($row->image_mime, ['image/jpeg', 'image/png', 'image/webp', 'image/gif'], true), 404);
        try { $stream = $images->stream($row->image_key); } catch (Throwable) { abort(503, 'دریافت تصویر ناموفق بود.'); }
        return response()->stream(static function () use ($stream) { try { fpassthru($stream); } finally { fclose($stream); } }, 200, ['Content-Type' => $row->image_mime, 'Content-Length' => (string) $row->image_size, 'Content-Disposition' => 'inline', 'X-Content-Type-Options' => 'nosniff', 'Cache-Control' => 'private, no-store', 'Referrer-Policy' => 'no-referrer', 'Cross-Origin-Resource-Policy' => 'same-origin']);
    }

    private function sendFingerprint(string $body, ?string $imageHash, ?int $replyId = null): string
    {
        return hash('sha256', hash('sha256', $body).':'.($imageHash ?? '').($replyId ? ':reply:'.$replyId : ''));
    }

    private function validateReply(int $me, int $peer, int $id): void
    {
        $base = $peer < 0 ? Groups::query(Groups::membership(-$peer, $me)) : MessengerMessage::between($me, $peer);
        abort_unless($base->visibleTo($me)->whereKey($id)->whereNull('deleted_at')->exists(), 422, 'پیام مورد پاسخ در دسترس نیست.');
    }

    // Resolve quotes from current, authorized rows, never a copied snapshot of private content.
    private function replies($rows, int $me): array
    {
        $rows = $rows->filter(fn ($m) => $m->reply_to_id && !$m->deleted_at);
        if ($rows->isEmpty()) return [];
        $targets = MessengerMessage::visibleTo($me)->whereIn('id', $rows->pluck('reply_to_id'))->whereNull('deleted_at')->get()->keyBy('id');
        $memberships = Groups::memberships($me)->keyBy('group_id');
        $senders = User::with('messengerProfile')->whereIn('id', $targets->pluck('sender_id'))->get()->keyBy('id');
        $result = [];
        foreach ($rows as $row) {
            $target = $targets->get($row->reply_to_id);
            $same = $target && ($row->group_id
                ? (int) $target->group_id === (int) $row->group_id && $memberships->has($row->group_id) && $target->id > $memberships[$row->group_id]->joined_after_id
                : !$target->group_id && (($target->sender_id == $row->sender_id && $target->recipient_id == $row->recipient_id) || ($target->sender_id == $row->recipient_id && $target->recipient_id == $row->sender_id)));
            $result[$row->id] = $same ? ['id' => (int) $target->id, 'available' => true, 'name' => $target->sender_id == $me ? 'شما' : ($senders->has($target->sender_id) ? $this->person($senders[$target->sender_id])['name'] : 'کاربر'), 'body' => Str::limit($target->body, 180), 'image' => (bool) $target->image_key] : ['id' => (int) $row->reply_to_id, 'available' => false];
        }
        return $result;
    }

    private function actor(Request $request): int { abort_unless(MessengerAccess::allows($request->user()), 403); return (int) $request->user()->id; }
    private function peer(int $me, int $id): User { abort_if($me === $id, 403); $peer = User::activeErpUsers()->with('messengerProfile')->find($id); abort_unless($peer, 403); return $peer; }
    private function privateUnread(int $me): \Illuminate\Database\Eloquent\Builder
    {
        return MessengerMessage::visibleTo($me)->whereNull('group_id')->whereNull('deleted_at')
            ->where('recipient_id', $me)->where('sender_id', '!=', $me)->whereNull('read_at')
            ->whereIn('sender_id', User::activeErpUsers()->select('id'));
    }

    private function unread(int $me): int { return $this->privateUnread($me)->count() + Groups::countUnread($me); }

    /** Live, recipient-specific notifications; not copies in the system notification history. */
    private function notificationSummaries(int $me): array
    {
        $result = [];
        $private = $this->privateUnread($me);
        $summary = (clone $private)->selectRaw('sender_id, COUNT(*) AS unread_count, MAX(id) AS latest_id')->groupBy('sender_id')->get();
        $people = User::activeErpUsers()->with('messengerProfile')->whereIn('id', $summary->pluck('sender_id'))->get()->keyBy('id');
        foreach ($summary as $row) {
            $user = $people->get($row->sender_id);
            if (!$user) continue;
            $result[] = $this->notificationSummary($this->person($user) + ['can_send' => true], (clone $private)->where('sender_id', $row->sender_id), $row, false);
        }
        // Use the same join boundary and individual read receipts as the regular group unread count.
        $groupQuery = Groups::unread(MessengerMessage::whereExists(fn ($q) => $q->selectRaw('1')->from('messenger_group_members as gm')
            ->whereColumn('gm.group_id', 'messenger_messages.group_id')->where('gm.user_id', $me)
            ->whereColumn('messenger_messages.id', '>', 'gm.joined_after_id')), $me);
        $groupSummary = (clone $groupQuery)->selectRaw('group_id, COUNT(*) AS unread_count, MAX(id) AS latest_id')->groupBy('group_id')->get()->keyBy('group_id');
        if ($groupSummary->isNotEmpty()) foreach (Groups::memberships($me) as $member) {
            $row = $groupSummary->get($member->group_id);
            if ($row) $result[] = $this->notificationSummary($this->groupPerson($member), Groups::unread(Groups::query($member), $me), $row, true);
        }
        usort($result, fn ($a, $b) => $b['latest_id'] <=> $a['latest_id']);
        return $result;
    }

    private function notificationSummary(array $person, $query, object $summary, bool $group): array
    {
        $count = (int) $summary->unread_count;
        $previews = [];
        if ($count <= 2) {
            $rows = $query->where('id', '<=', $summary->latest_id)->orderByDesc('id')->limit(2)->get()->sortBy('id');
            $senders = $group ? User::whereIn('id', $rows->pluck('sender_id'))->get(['id', 'name'])->pluck('name', 'id') : collect();
            foreach ($rows as $row) {
                $body = Str::squish((string) $row->body);
                $previews[] = ['sender' => $group ? ($senders->get($row->sender_id) ?? 'کاربر') : $person['name'],
                    'text' => $body !== '' ? Str::limit($body, 50, '…') : ($row->image_key ? 'تصویر' : 'پیام')];
            }
        }
        return ['peer' => $person, 'count' => $count, 'latest_id' => (int) $summary->latest_id, 'previews' => $previews];
    }

    private function conversations(int $me): array
    {
        $eligible = User::activeErpUsers()->select('id');
        $summary = MessengerMessage::forUser($me)->visibleTo($me)->whereNull('deleted_at')->whereIn('sender_id', clone $eligible)->whereIn('recipient_id', clone $eligible)
            ->selectRaw('CASE WHEN sender_id = ? THEN recipient_id ELSE sender_id END AS peer_id, MAX(id) AS latest_id, SUM(CASE WHEN recipient_id = ? AND sender_id != ? AND read_at IS NULL AND deleted_at IS NULL THEN 1 ELSE 0 END) AS unread', [$me, $me, $me])->groupBy('peer_id')->get();
        $users = User::activeErpUsers()->with('messengerProfile')->whereIn('id', $summary->pluck('peer_id'))->get()->keyBy('id');
        $messages = MessengerMessage::whereNull('deleted_at')->whereIn('id', $summary->pluck('latest_id'))->get()->keyBy('id');
        $result = [];
        foreach ($summary as $row) if ($users->has($row->peer_id) && $messages->has($row->latest_id)) $result[] = $this->person($users[$row->peer_id]) + $this->lastMessage($messages[$row->latest_id], (int) $row->unread, $me);
        foreach (Groups::memberships($me) as $member) {
            $base = Groups::query($member)->visibleTo($me)->whereNull('deleted_at'); $latest = (clone $base)->orderByDesc('id')->first();
            // Keep membership discoverable in the new-conversation directory, even when personal history was cleared.
            $hiddenHistory = !$latest && DB::table('messenger_hidden_messages')->where('user_id', $me)
                ->whereIn('message_id', Groups::query($member)->select('id'))->exists();
            $result[] = $this->groupPerson($member) + $this->lastMessage($latest, Groups::unread($base, $me)->count(), $me) + ['hidden_chat' => $hiddenHistory];
        }
        usort($result, fn ($a, $b) => $b['latest_id'] <=> $a['latest_id']);
        return $result;
    }
    private function lastMessage(?MessengerMessage $m, int $unread, int $me): array { return ['last_message' => !$m ? 'گروه جدید' : Str::limit($m->body !== '' ? $m->body : 'تصویر', 180), 'last_at' => $m?->created_at?->toIso8601String(), 'latest_id' => $m?->id ?? 0, 'unread' => $unread, 'last_mine' => $m && (int) $m->sender_id === $me]; }
    private function groupPerson(object $member): array { return ['id' => -(int) $member->group_id, 'group_id' => (int) $member->group_id, 'name' => $member->name, 'avatar' => !empty($member->image_key) ? route('messenger.groups.image', ['group' => $member->group_id, 'v' => hash('sha256', $member->image_key)], false) : null, 'position' => 'گفتگوی گروهی', 'admin' => (bool) $member->is_admin, 'allow_forward' => (bool) $member->allow_forward, 'members_can_pin' => (bool) $member->members_can_pin, 'can_pin' => (bool) ($member->is_admin || $member->members_can_pin), 'can_send' => true]; }
    private function person(User $user): array { $profile = $user->messengerProfile; return ['id' => (int) $user->id, 'name' => $user->name, 'position' => $user->position, 'official_name' => $user->name, 'avatar' => $profile?->image_key ? route(MessengerAccess::enabled() ? 'messenger.profile.image' : 'profile.photo.image', ['user' => $user->id, 'v' => hash('sha256', $profile->image_key)], false) : null]; }
    // Incoming: this viewer's receipt. Outgoing: all remaining members who had access
    // when the message was sent. Later joiners cannot see historical messages.
    private function groupReadTimes($rows, int $me)
    {
        $incoming = $rows->filter(fn ($m) => (int) $m->sender_id !== $me)->pluck('id');
        $outgoing = $rows->filter(fn ($m) => (int) $m->sender_id === $me)->pluck('id');
        $reads = $incoming->isEmpty() ? collect() : DB::table('messenger_group_reads')
            ->where('user_id', $me)->whereIn('message_id', $incoming)->pluck('read_at', 'message_id');
        if ($outgoing->isNotEmpty()) {
            $complete = DB::table('messenger_messages as msg')
                ->join('messenger_group_members as member', function ($join) {
                    $join->on('member.group_id', '=', 'msg.group_id')
                        ->on('member.user_id', '!=', 'msg.sender_id')
                        ->on('member.joined_after_id', '<', 'msg.id');
                })
                ->leftJoin('messenger_group_reads as receipt', function ($join) {
                    $join->on('receipt.message_id', '=', 'msg.id')->on('receipt.user_id', '=', 'member.user_id');
                })
                ->whereIn('msg.id', $outgoing)->groupBy('msg.id')
                ->havingRaw('COUNT(*) = COUNT(receipt.user_id)')
                ->selectRaw('msg.id, MAX(receipt.read_at) as completed_at')->pluck('completed_at', 'id');
            // Inner membership join prevents a group with zero recipients appearing read.
            foreach ($complete as $id => $at) $reads->put($id, $at);
        }
        return $reads;
    }

    private function messages($rows, int $me, bool $group)
    {
        $senders = $group ? User::with('messengerProfile')->whereIn('id', $rows->pluck('sender_id'))->get()->keyBy('id') : collect();
        $reads = $group ? $this->groupReadTimes($rows, $me) : collect();
        $replies = $this->replies($rows, $me);
        return $rows->map(fn ($m) => $this->message($m, $me, $senders->get($m->sender_id), $reads->get($m->id), $replies))->values();
    }
    private function message(MessengerMessage $m, int $me, ?User $sender = null, $groupRead = null, ?array $replies = null): array
    {
        if ($m->group_id && !$sender) $sender = User::with('messengerProfile')->find($m->sender_id);
        if ($m->group_id && $replies === null) $groupRead = $this->groupReadTimes(collect([$m]), $me)->get($m->id);
        return ['id' => (int) $m->id, 'body' => $m->deleted_at ? '' : $m->body, 'mine' => (int) $m->sender_id === $me, 'created_at' => $m->created_at->toIso8601String(), 'delete_until' => $this->deleteUntil($m)->toIso8601String(), 'read_at' => $m->group_id ? $groupRead : $m->read_at?->toIso8601String(), 'group' => (bool) $m->group_id, 'sender' => $sender ? $this->person($sender) : null, 'forwarded' => !$m->deleted_at && (bool) $m->forwarded, 'forwarded_from_name' => !$m->deleted_at && $m->forwarded ? $m->forwarded_from_name : null, 'edited' => (bool) $m->edited_at, 'deleted' => (bool) $m->deleted_at, 'revision' => (int) $m->revision, 'reply' => ($replies ?? $this->replies(collect([$m]), $me))[$m->id] ?? null, 'image' => !$m->deleted_at && $m->image_key ? ['url' => route('messenger.image', ['message' => $m->id], false), 'width' => (int) $m->image_width, 'height' => (int) $m->image_height] : null];
    }
    private function json(array $data, int $status = 200): JsonResponse { return response()->json($data, $status)->header('Cache-Control', 'private, no-store'); }
}
