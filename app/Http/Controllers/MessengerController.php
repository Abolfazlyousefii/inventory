<?php

namespace App\Http\Controllers;

use App\Models\MessengerMessage;
use App\Models\User;
use App\Support\MessengerAccess;
use App\Services\MessengerImageStorage;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

class MessengerController extends Controller
{
    public function sync(Request $request): JsonResponse
    {
        $me = $this->actor($request);
        $data = $request->validate(['list' => 'sometimes|boolean', 'peer' => 'sometimes|integer|min:1', 'after' => 'sometimes|integer|min:0', 'before' => 'sometimes|integer|min:1']);
        $result = ['count' => $this->unread($me)];
        if ($request->boolean('list')) {
            $result['conversations'] = $this->conversations($me);
        }
        if (isset($data['peer'])) {
            $peer = $this->peer($me, (int) $data['peer']);
            $query = MessengerMessage::between($me, $peer->id);
            $after = $data['after'] ?? null;
            $before = $data['before'] ?? null;
            abort_if($after !== null && $before !== null, 422);
            if ($after !== null) {
                $query->where('id', '>', $after)->orderBy('id');
            } else {
                if ($before !== null) $query->where('id', '<', $before);
                $query->orderByDesc('id');
            }
            $rows = $query->limit(51)->get();
            $result['has_more'] = $rows->count() > 50;
            $result['messages'] = $rows->take(50)->sortBy('id')->values()->map(fn ($message) => $this->message($message, $me));
            if ($after !== null) {
                $result['receipts'] = MessengerMessage::where('sender_id', $me)->where('recipient_id', $peer->id)->whereNotNull('read_at')->orderByDesc('id')->limit(100)->pluck('read_at', 'id');
            }
            $result['peer'] = $this->person($peer) + ['can_send' => MessengerAccess::allows($peer)];
        }
        return $this->json($result);
    }

    public function people(Request $request): JsonResponse
    {
        $me = $this->actor($request);
        $data = $request->validate(['q' => 'nullable|string|max:100', 'page' => 'sometimes|integer|min:1']);
        $term = trim($data['q'] ?? '');
        $query = User::activeErpUsers()->where('id', '!=', $me);
        if ($term !== '') {
            $query->where(fn ($q) => $q->where('name', 'like', '%'.$term.'%')->orWhere('position', 'like', '%'.$term.'%'));
        }
        $page = $query->orderBy('name')->orderBy('id')->simplePaginate(50, ['id', 'name', 'position'], 'page', $data['page'] ?? 1);
        return $this->json([
            'people' => $page->getCollection()->map(fn (User $user) => $this->person($user))->values(),
            'has_more' => $page->hasMorePages(),
        ]);
    }

    public function send(Request $request, int $peer, MessengerImageStorage $images): JsonResponse
    {
        $me = $this->actor($request);
        $target = $this->peer($me, $peer);
        abort_unless(MessengerAccess::allows($target), 403);
        $data = $request->validate([
            'body' => 'nullable|string|max:4000', 'client_id' => 'required|uuid',
            'image' => 'nullable|file|image|mimes:jpg,jpeg,png,webp,gif|max:8192',
        ]);
        $body = trim($data['body'] ?? '');
        $file = $request->file('image');
        abort_if($body === '' && !$file, 422, 'متن پیام یا تصویر لازم است.');
        $metadata = $file ? $images->metadata($file) : [];
        $identity = ['sender_id' => $me, 'client_id' => $data['client_id']];
        $key = null;
        try {
            $message = MessengerMessage::where($identity)->first();
            if (!$message) {
                // Random per-attempt key: concurrent retries cannot overwrite or delete the winner's image.
                if ($file) $key = $images->store($file, $metadata);
                $message = MessengerMessage::firstOrCreate($identity, ['recipient_id' => $peer, 'body' => $body, 'image_key' => $key] + $metadata);
            }
        } catch (Throwable) {
            // Do not log exception bindings or S3 credentials. If the DB outcome is uncertain,
            // leave the private object rather than risk deleting a committed message's image.
            if ($key !== null) {
                try {
                    if (!MessengerMessage::where('image_key', $key)->exists()) $images->discard($key);
                } catch (Throwable) { /* Preserve the object on an ambiguous DB failure. */ }
            }
            abort(503, 'ذخیره پیام ناموفق بود. دوباره تلاش کنید.');
        }
        if ($key !== null && $message->image_key !== $key) $images->discard($key);
        abort_unless((int) $message->recipient_id === $peer && $message->body === $body
            && $message->image_hash === ($metadata['image_hash'] ?? null), 409);
        return $this->json(['message' => $this->message($message, $me)], $message->wasRecentlyCreated ? 201 : 200);
    }

    public function image(Request $request, int $message, MessengerImageStorage $images): StreamedResponse
    {
        $me = $this->actor($request);
        $row = MessengerMessage::forUser($me)->findOrFail($message);
        $this->peer($me, (int) ($row->sender_id == $me ? $row->recipient_id : $row->sender_id));
        abort_unless($row->image_key && in_array($row->image_mime, ['image/jpeg', 'image/png', 'image/webp', 'image/gif'], true), 404);
        try { $stream = $images->stream($row->image_key); }
        catch (Throwable) { abort(503, 'دریافت تصویر ناموفق بود.'); }
        return response()->stream(static function () use ($stream) {
            try { fpassthru($stream); } finally { fclose($stream); }
        }, 200, [
            'Content-Type' => $row->image_mime, 'Content-Length' => (string) $row->image_size,
            'Content-Disposition' => 'inline', 'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store', 'Referrer-Policy' => 'no-referrer',
            'Cross-Origin-Resource-Policy' => 'same-origin',
        ]);
    }

    public function read(Request $request, int $peer): JsonResponse
    {
        $me = $this->actor($request);
        $this->peer($me, $peer);
        $data = $request->validate(['ids' => 'required|array|min:1|max:100', 'ids.*' => 'required|integer|min:1|distinct']);
        $query = MessengerMessage::query()->where('recipient_id', $me)->where('sender_id', $peer)->whereIn('id', $data['ids']);
        abort_unless((clone $query)->count() === count($data['ids']), 403);
        $query->whereNull('read_at')->update(['read_at' => now()]);
        return $this->json(['count' => $this->unread($me)]);
    }

    private function actor(Request $request): int
    {
        abort_unless(MessengerAccess::allows($request->user()), 403);
        return (int) $request->user()->id;
    }

    private function peer(int $me, int $id): User
    {
        abort_if($me === $id, 403);
        $peer = User::activeErpUsers()->find($id);
        abort_unless($peer, 403);
        return $peer;
    }

    private function unread(int $me): int
    {
        return MessengerMessage::where('recipient_id', $me)->whereNull('read_at')
            ->whereIn('sender_id', User::activeErpUsers()->select('id'))->count();
    }

    private function conversations(int $me): array
    {
        $eligible = User::activeErpUsers()->select('id');
        $summary = MessengerMessage::forUser($me)
            ->whereIn('sender_id', clone $eligible)->whereIn('recipient_id', clone $eligible)
            ->selectRaw('CASE WHEN sender_id = ? THEN recipient_id ELSE sender_id END AS peer_id, MAX(id) AS latest_id, SUM(CASE WHEN recipient_id = ? AND read_at IS NULL THEN 1 ELSE 0 END) AS unread', [$me, $me])
            ->groupBy('peer_id')->orderByDesc('latest_id')->get();
        $users = User::activeErpUsers()->whereIn('id', $summary->pluck('peer_id'))->get()->keyBy('id');
        $messages = MessengerMessage::whereIn('id', $summary->pluck('latest_id'))->get()->keyBy('id');
        return $summary->filter(fn ($row) => $users->has($row->peer_id) && $messages->has($row->latest_id))->map(function ($row) use ($users, $messages) {
            $person = $users->get($row->peer_id);
            $message = $messages->get($row->latest_id);
            return $this->person($person) + ['last_message' => Str::limit($message->body !== '' ? $message->body : 'تصویر', 180), 'last_at' => $message->created_at->toIso8601String(), 'unread' => (int) $row->unread];
        })->values()->all();
    }

    private function person(User $user): array
    {
        return ['id' => (int) $user->id, 'name' => $user->name, 'position' => $user->position];
    }

    private function message(MessengerMessage $message, int $me): array
    {
        return ['id' => (int) $message->id, 'body' => $message->body, 'mine' => (int) $message->sender_id === $me, 'created_at' => $message->created_at->toIso8601String(), 'read_at' => $message->read_at?->toIso8601String(), 'image' => $message->image_key ? ['url' => route('messenger.image', ['message' => $message->id], false), 'width' => (int) $message->image_width, 'height' => (int) $message->image_height] : null];
    }

    private function json(array $data, int $status = 200): JsonResponse
    {
        return response()->json($data, $status)->header('Cache-Control', 'private, no-store');
    }
}
