<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class LetterRecipient extends Model
{
    protected $fillable = ['user_id','kind'];
    public $timestamps = false;

    public function letter() { return $this->belongsTo(Letter::class); }
    public function user() { return $this->belongsTo(User::class, 'user_id'); }
}
