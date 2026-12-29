<?php

namespace App\Http\Controllers;

use App\Models\SystemNotification;
use App\Models\User;
use App\Services\ArchivedNoticeNames;
use App\Services\MessengerNotificationService;
use App\Services\Personnel\LeaveDecisionActions;
use App\Services\Correspondence\UnreadCorrespondence;
use Illuminate\Support\Facades\DB;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\View\View;

class NotificationController extends Controller
{
    public function index(Request $request): View
    {
        $user = $request->user();
        $filter = $this->filter($request);
        $notifications = $this->listing($user, $filter)->paginate(20)->withQueryString();
        ArchivedNoticeNames::mask($notifications->getCollection(), $user);
        $notifications->getCollection()->each(fn (SystemNotification $notice) => $this->present($notice, $user));
        $unreadCount = $this->countFor($user);

        return view('notifications.index', compact('notifications', 'filter', 'unreadCount'));
    }

    public function latest(Request $request): JsonResponse
    {
        $user = $request->user();
        $filter = $this->filter($request);
        $perPage = max(1, min(50, $request->integer('per_page', 6)));
        $page = max(1, $request->integer('page', 1));
        $notifications = $this->listing($user, $filter)->paginate($perPage, ['*'], 'page', $page);
        if ($page > $notifications->lastPage()) {
            $notifications = $this->listing($user, $filter)->paginate($perPage, ['*'], 'page', $notifications->lastPage());
        }

        ArchivedNoticeNames::mask($notifications->getCollection(), $user);
        $personnelNotifications = $notifications->getCollection()
            ->where('type', 'personnel.workflow')->where('user_id', $user->id);
        $decisions = $personnelNotifications->isEmpty() ? []
            : app(LeaveDecisionActions::class)->forNotifications($personnelNotifications, $user);

        return $this->json([
            'items' => $notifications->getCollection()->map(function (SystemNotification $notification) use ($user, $decisions) {
                $chat = $this->present($notification, $user);
                return [
                'id' => $notification->id,
                'title' => $notification->title,
                'message' => $chat ? $notification->message : Str::limit(Str::squish((string) $notification->message), 180),
                'chat' => $chat,
                'decision' => $decisions[$notification->id] ?? null,
                'open_url' => route('notifications.open', $notification, false),
                'read_url' => route('notifications.read', $notification, false),
                'read_at' => $notification->readTimestamp()?->toIso8601String(),
                'created_at' => $notification->created_at?->toIso8601String(),
                'created_at_human' => $notification->created_at?->locale('fa')->diffForHumans(),
                'category' => $notification->categoryLabel(),
                ];
            })->values(),
            'count' => $this->countFor($user),
            'correspondence_count' => app(UnreadCorrespondence::class)->count($user),
            'sales_quota_pending_count' => app(\App\Services\SalesQuotaApprovalService::class)->pendingCount($user),
            'unseen_leave_count' => app(LeaveDecisionActions::class)->unseenCount($user),
            'call_tasks' => app(\App\Services\CallReferrals::class)->reminders($user),
            'total' => $notifications->total(),
            'page' => $notifications->currentPage(),
            'last_page' => $notifications->lastPage(),
        ]);
    }

    public function unreadCount(Request $request): JsonResponse
    {
        $user = $request->user();

        return $this->json([
            'count' => $this->countFor($user),
            'correspondence_count' => app(UnreadCorrespondence::class)->count($user),
            'sales_quota_pending_count' => app(\App\Services\SalesQuotaApprovalService::class)->pendingCount($user),
            'unseen_leave_count' => app(LeaveDecisionActions::class)->unseenCount($user),
            'call_tasks' => app(\App\Services\CallReferrals::class)->reminders($user),
        ]);
    }

    public function read(Request $request, SystemNotification $notification): JsonResponse
    {
        $user = $request->user();
        $notification = $this->markRead($user, $notification);
        $chat = $this->present($notification, $user);

        return $this->json(['ok' => true, 'count' => $this->countFor($user), 'url' => $this->destination($notification), 'chat' => $chat]);
    }

    public function readAll(Request $request): JsonResponse|RedirectResponse
    {
        DB::transaction(function () use ($request) {
            User::whereKey($request->user()->id)->lockForUpdate()->firstOrFail();
            SystemNotification::markAllAsReadFor($request->user());
        }, 3);

        return $request->expectsJson()
            ? $this->json(['ok' => true, 'count' => $this->countFor($request->user())])
            : redirect()->route('notifications.index');
    }

    public function open(Request $request, SystemNotification $notification): RedirectResponse
    {
        $notification = $this->markRead($request->user(), $notification);
        $this->present($notification, $request->user());

        return redirect()->to($this->destination($notification));
    }

    private function markRead(User $user, SystemNotification $notification): SystemNotification
    {
        return DB::transaction(function () use ($user, $notification) {
            // Serialize with messenger batch updates: a new message must not be lost in a read race.
            User::whereKey($user->id)->lockForUpdate()->firstOrFail();
            $current = SystemNotification::query()->forUser($user)->whereKey($notification->id)->lockForUpdate()->first();
            abort_unless($current, 403);
            $current->markAsReadFor($user);
            return $current;
        }, 3);
    }

    private function present(SystemNotification $notification, User $user): ?array
    {
        if ($notification->type !== MessengerNotificationService::TYPE) return null;
        $item = app(MessengerNotificationService::class)->presentation($notification, $user);
        if (!$item) return null;
        // These are request-local attributes, not persisted snapshots of chat content.
        $notification->title = $item['title'];
        $notification->message = $item['message'];
        $notification->link = route('dashboard', ['messenger_peer' => $item['chat']['id']], false);
        $notification->setAttribute('chat_target', $item['chat']);
        return $item['chat'];
    }

    private function countFor(User $user): int
    {
        return SystemNotification::query()->forUser($user)->unreadFor($user)->count();
    }

    private function filter(Request $request): string
    {
        $filter = $request->query('filter', 'unread');

        return in_array($filter, ['unread', 'read', 'all'], true) ? $filter : 'unread';
    }

    private function listing(User $user, string $filter): Builder
    {
        $query = SystemNotification::query()->forUser($user)->withReadState($user)->newestFirst();

        return match ($filter) {
            'unread' => $query->unreadFor($user),
            'read' => $query->readFor($user),
            default => $query,
        };
    }

    private function destination(SystemNotification $notification): string
    {
        $fallback = route('notifications.index');
        $link = $notification->link;
        if (! $link || preg_match('/[\\\\\x00-\x20\x7f]/', $link)) {
            return $fallback;
        }
        if (str_starts_with($link, '/') && ! str_starts_with($link, '//')) {
            return $link;
        }
        $target = parse_url($link);
        $origin = parse_url(url('/'));
        if ($target && $origin && isset($target['scheme'], $target['host'])
            && in_array(strtolower($target['scheme']), ['http', 'https'], true)
            && strcasecmp($target['scheme'], $origin['scheme']) === 0
            && strcasecmp($target['host'], $origin['host']) === 0
            && ($target['port'] ?? null) === ($origin['port'] ?? null)
            && ! isset($target['user']) && ! isset($target['pass'])) {
            return $link;
        }

        return $fallback;
    }

    private function json(array $payload): JsonResponse
    {
        return response()->json($payload)->header('Cache-Control', 'private, no-store');
    }
}
