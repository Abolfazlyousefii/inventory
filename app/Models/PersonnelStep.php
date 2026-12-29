<?php

namespace App\Models;

use App\Support\ArchivedUsers;
use Illuminate\Database\Eloquent\Model;

class PersonnelStep extends Model
{
    protected $guarded = ['id'];

    protected $casts = ['decided_at' => 'datetime', 'viewed_at' => 'datetime'];

    public function getApproverNameAttribute(?string $value): ?string
    {
        return ArchivedUsers::display($this->approver_id, $value);
    }

    public function approver()
    {
        return $this->belongsTo(User::class, 'approver_id');
    }
}
