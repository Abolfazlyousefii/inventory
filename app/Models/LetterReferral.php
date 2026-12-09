<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class LetterReferral extends Model
{
    protected $fillable = ['parent_referral_id','from_user_id','to_user_id','note','result','status','due_at'];
    protected $casts = ['due_at'=>'datetime'];

    public function letter() { return $this->belongsTo(Letter::class); }
    public function fromUser() { return $this->belongsTo(User::class, 'from_user_id'); }
    public function toUser() { return $this->belongsTo(User::class, 'to_user_id'); }
}
