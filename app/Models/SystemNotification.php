<?php

namespace App\Models;

use App\Services\Correspondence\Eligibility;
use App\Services\MessengerNotificationService;
use App\Services\SalesQuotaAccess;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class SystemNotification extends Model
{
    protected $table = 'notifications';

    protected $fillable = [
        'user_id','role','type','level','priority','title','message','link','data',
        'notifiable_type','notifiable_id','unique_key','read_at',
    ];

    protected $casts = ['read_at' => 'datetime', 'recipient_read_at' => 'datetime', 'data' => 'array'];

    public function scopeUnread(Builder $query): Builder
    {
        return $query->whereNull('notifications.read_at');
    }

    public function scopeForUser(Builder $query, User $user): Builder
    {
        $roles = $user->getRoleNames()->map(fn ($role) => strtolower((string) $role))->unique()->values()->all();
        $eligible = Eligibility::allows($user);

        // Official correspondence is personal and remains hidden after access is revoked.
        $query->where(function (Builder $scope) use ($user, $eligible) {
            $scope->where('notifications.type', '!=', 'correspondence');
            if ($eligible) {
                $scope->orWhere(fn (Builder $personal) => $personal
                    ->where('notifications.type', 'correspondence')->where('notifications.user_id', $user->id)
                    ->where(fn (Builder $notice) => $notice->whereNull('notifications.notifiable_type')
                        ->orWhere('notifications.notifiable_type', '!=', Letter::class)
                        ->orWhereIn('notifications.notifiable_id', Letter::visibleTo($user)->select('letters.id'))));
            }
        });

        MessengerNotificationService::restrict($query, $user);
        app(SalesQuotaAccess::class)->restrictNotifications($query, $user);

        // A private notification is never exposed merely because the viewer is an administrator.
        return $query->where(function (Builder $scope) use ($user, $roles) {
            $scope->where('notifications.user_id', $user->id);
            if ($roles !== []) {
                $scope->orWhere(function (Builder $shared) use ($roles) {
                    $shared->whereNull('notifications.user_id')->where(function (Builder $target) use ($roles) {
                        $target->whereExists(function ($sub) use ($roles) {
                            $sub->selectRaw('1')->from('notification_role_targets')
                                ->whereColumn('notification_role_targets.notification_id', 'notifications.id')
                                ->whereIn(DB::raw('LOWER(notification_role_targets.role)'), $roles);
                        })->orWhere(function (Builder $legacy) use ($roles) {
                            $legacy->whereIn(DB::raw('LOWER(notifications.role)'), $roles)
                                ->whereNotExists(function ($sub) {
                                    $sub->selectRaw('1')->from('notification_role_targets')
                                        ->whereColumn('notification_role_targets.notification_id', 'notifications.id');
                                });
                        });
                    });
                });
            }
        });
    }

    private static function recipientReadQuery(User $user)
    {
        return DB::table('notification_reads')->whereColumn('notification_reads.notification_id', 'notifications.id')
            ->where('notification_reads.user_id', $user->id);
    }

    public function scopeUnreadFor(Builder $query, User $user): Builder
    {
        return $query->whereNull('notifications.read_at')->whereNotExists(static::recipientReadQuery($user)->selectRaw('1'));
    }

    public function scopeReadFor(Builder $query, User $user): Builder
    {
        return $query->where(fn (Builder $scope) => $scope->whereNotNull('notifications.read_at')
            ->orWhereExists(static::recipientReadQuery($user)->selectRaw('1')));
    }

    public function scopeWithReadState(Builder $query, User $user): Builder
    {
        return $query->select('notifications.*')->selectSub(static::recipientReadQuery($user)->select('read_at'), 'recipient_read_at');
    }

    public function scopeNewestFirst(Builder $query): Builder
    {
        return $query->orderByDesc('notifications.created_at')->orderByDesc('notifications.id');
    }

    public function readTimestamp(): ?Carbon
    {
        return $this->recipient_read_at ?? $this->read_at;
    }

    public function markAsReadFor(User $user): void
    {
        if ($this->read_at === null && static::query()->forUser($user)->whereKey($this->getKey())->exists()) {
            DB::table('notification_reads')->insertOrIgnore([
                'notification_id' => $this->getKey(), 'user_id' => $user->id, 'read_at' => now(),
            ]);
        }
    }

    public static function markAllAsReadFor(User $user, Letter|PersonnelEntry|null $subject = null): void
    {
        $at = now();
        $query = static::query()->forUser($user);
        if ($subject !== null) {
            $query->where('notifications.user_id', $user->id)
                ->where('notifications.type', $subject instanceof Letter ? 'correspondence' : 'personnel.workflow')
                ->where('notifications.notifiable_type', $subject::class)
                ->where('notifications.notifiable_id', $subject->id);
        }
        // Snapshot the upper ID so notifications arriving during this operation stay unread.
        $lastId = (clone $query)->max('notifications.id');
        if ($lastId === null) {
            return;
        }
        $query->unreadFor($user)->where('notifications.id', '<=', $lastId)
            ->select('notifications.id')->chunkById(500, function ($rows) use ($user, $at) {
                DB::table('notification_reads')->insertOrIgnore($rows->map(fn ($row) => [
                    'notification_id' => $row->id, 'user_id' => $user->id, 'read_at' => $at,
                ])->all());
            }, 'notifications.id', 'id');
    }

    public function categoryLabel(): string
    {
        $type = strtolower((string) $this->type);
        return match (true) {
            $type === 'correspondence' => 'مکاتبات',
            $type === MessengerNotificationService::TYPE => 'پیام‌رسان',
            str_contains($type, 'personnel') => 'پرسنل',
            (bool) preg_match('/finance|payment/', $type), $type === 'preinvoice_submitted' => 'مالی',
            (bool) preg_match('/warehouse|inventory|ship|collection|stock/', $type) => 'انبار',
            (bool) preg_match('/invoice|customer|sales/', $type) => 'فروش',
            default => 'عمومی',
        };
    }

    // Retain the legacy method for older callers; the notification center uses per-user reads.
    public function markAsRead(): void
    {
        if ($this->read_at === null) {
            $this->update(['read_at' => now()]);
        }
    }
}
