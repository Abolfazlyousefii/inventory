<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class SystemNotification extends Model
{
    protected $table = 'notifications';

    protected $fillable = [
        'user_id','role','type','level','priority','title','message','link','data',
        'notifiable_type','notifiable_id','unique_key','read_at',
    ];

    protected $casts = ['read_at' => 'datetime', 'data' => 'array'];

    public function scopeUnread(Builder $query): Builder
    {
        return $query->whereNull('read_at');
    }

    public function scopeForUser(Builder $query, User $user): Builder
    {
        // Official correspondence is personal even for administrators who can
        // otherwise see every legacy notification. Revoked access hides it too.
        $eligible = \App\Services\Correspondence\Eligibility::allows($user);
        $query->where(function (Builder $scope) use ($user, $eligible) {
            $scope->where('type', '!=', 'correspondence');
            if ($eligible) {
                $scope->orWhere(fn (Builder $personal) => $personal
                    ->where('type', 'correspondence')->where('user_id', $user->id));
            }
        });

        if ($user->hasAnyRole(['admin', 'Admin', 'super_admin', 'Manager', 'manager'])) {
            return $query;
        }

        $roles = $user->getRoleNames()
            ->flatMap(fn ($r) => [(string) $r, strtolower((string) $r), ucfirst(strtolower((string) $r))])
            ->unique()
            ->values()
            ->all();

        return $query->where(function (Builder $q) use ($user, $roles) {
            $q->where('user_id', $user->id)
                ->orWhere(function (Builder $rQ) use ($roles) {
                    $rQ->whereNull('user_id')->whereIn('role', $roles);
                });
        });
    }

    public function markAsRead(): void
    {
        if ($this->read_at === null) {
            $this->update(['read_at' => now()]);
        }
    }
}
