<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class LetterVersion extends Model
{
    protected $fillable = ['user_id','version','snapshot','created_at'];
    protected $casts = ['snapshot'=>'array','created_at'=>'datetime'];
    public $timestamps = false;

    public function letter() { return $this->belongsTo(Letter::class); }
    public function user() { return $this->belongsTo(User::class, 'user_id'); }

    protected static function booted(): void
    {
        static::updating(fn () => false);
        static::deleting(fn () => false);
    }
}
