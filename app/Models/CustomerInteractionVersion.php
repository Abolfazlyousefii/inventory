<?php
namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class CustomerInteractionVersion extends Model
{
    protected $fillable = ['interaction_id','version','snapshot'];
    protected $casts = ['version'=>'integer','snapshot'=>'array'];
}
