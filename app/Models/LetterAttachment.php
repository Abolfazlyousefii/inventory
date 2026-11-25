<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class LetterAttachment extends Model
{
    protected $fillable = ['path','name','size','removed_at'];
    protected $casts = ['removed_at'=>'datetime'];

    public function letter() { return $this->belongsTo(Letter::class); }
}
