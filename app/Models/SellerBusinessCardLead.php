<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class SellerBusinessCardLead extends Model
{
    public const TOPICS = [
        'wholesale' => 'خرید عمده',
        'inquiry' => 'استعلام کالا',
        'partnership' => 'همکاری فروش',
    ];

    public const STATUSES = [
        'new' => 'در انتظار تماس',
        'followed' => 'پیگیری شده',
        'customer' => 'تبدیل به مشتری',
    ];

    protected $fillable = ['request_key', 'name', 'mobile', 'shop', 'city', 'topic'];

    protected $casts = ['due_at' => 'datetime', 'version' => 'integer'];
}
