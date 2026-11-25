<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class LetterEvent extends Model
{
    protected $fillable = ['user_id','type','data','created_at'];
    protected $casts = ['data'=>'array','created_at'=>'datetime'];
    public $timestamps = false;

    public function letter() { return $this->belongsTo(Letter::class); }
    public function user() { return $this->belongsTo(User::class, 'user_id'); }

    protected static function booted(): void
    {
        static::updating(fn () => false);
        static::deleting(fn () => false);
    }
}
