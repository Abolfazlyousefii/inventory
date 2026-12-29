<?php

namespace App\Models;

use App\Support\ArchivedUsers;
use Illuminate\Database\Eloquent\Model;

class CommercialTransferDocument extends Model
{
    protected $guarded = [];

    protected $casts = ['version' => 'integer', 'number' => 'integer', 'registered_at' => 'datetime', 'cancelled_at' => 'datetime'];

    public function getFromNameAttribute(?string $value): ?string
    {
        return ArchivedUsers::display($this->from_id, $value);
    }

    public function getToNameAttribute(?string $value): ?string
    {
        return ArchivedUsers::display($this->to_id, $value);
    }

    public function getActorNameAttribute(?string $value): ?string
    {
        return ArchivedUsers::display($this->created_by, $value);
    }

    public function items()
    {
        return $this->hasMany(CommercialTransferItem::class, 'document_id')->orderBy('target_id');
    }

    public function events()
    {
        return $this->hasMany(CommercialTransferEvent::class, 'document_id')->orderBy('id');
    }
}
