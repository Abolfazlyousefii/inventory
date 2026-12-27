<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

final class DispatchReceipt extends Model
{
    public $timestamps = false;

    protected $fillable = [
        'method_name', 'method_type', 'freight', 'charged', 'recipient', 'mobile',
        'address', 'address_source', 'packages', 'tracking_code', 'operator_id',
        'operator_name', 'dispatched_at',
    ];

    protected $casts = [
        'freight' => 'integer', 'charged' => 'integer',
        'packages' => 'integer', 'dispatched_at' => 'datetime',
    ];
}
