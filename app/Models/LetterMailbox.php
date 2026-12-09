<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class LetterMailbox extends Model
{
    protected $fillable = ['user_id','read_at','archived_at','status'];
    protected $casts = ['read_at'=>'datetime','archived_at'=>'datetime'];
    public $timestamps = false;

    public function letter() { return $this->belongsTo(Letter::class); }
    public function user() { return $this->belongsTo(User::class, 'user_id'); }
}
