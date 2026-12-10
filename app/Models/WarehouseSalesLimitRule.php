<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class WarehouseSalesLimitRule extends Model
{
    protected $guarded=['id'];
    protected $casts=['settings'=>'array','snapshot'=>'array','archived_at'=>'datetime','version'=>'integer'];
}
