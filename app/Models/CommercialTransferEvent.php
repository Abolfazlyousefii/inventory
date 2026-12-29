<?php

namespace App\Models;

use App\Support\ArchivedUsers;
use Illuminate\Database\Eloquent\Model;

class CommercialTransferEvent extends Model
{
    public $timestamps = false;

    public function getActorNameAttribute(?string $value): ?string
    {
        return ArchivedUsers::display($this->actor_id, $value);
    }

    protected $guarded = [];

    protected $casts = ['created_at' => 'datetime'];
}
