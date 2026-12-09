<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class MessengerProfile extends Model
{
    protected $primaryKey = 'user_id';
    public $incrementing = false;
    protected $fillable = ['user_id', 'display_name', 'image_key', 'image_mime', 'image_size'];
}
