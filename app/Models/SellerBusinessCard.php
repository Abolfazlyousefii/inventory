<?php

namespace App\Models;

use App\Support\PhoneNormalizer;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class SellerBusinessCard extends Model
{
    protected $fillable = ['public_key', 'work_phone', 'is_published'];

    protected $casts = ['is_published' => 'boolean'];

    public static function accountPhone(User $seller): ?string
    {
        $phone = PhoneNormalizer::normalize((string) $seller->profileContactPhone());

        return preg_match('/^09[0-9]{9}$/D', $phone) ? $phone : null;
    }

    public function publishedPhone(User $seller): ?string
    {
        $phone = self::accountPhone($seller);

        // work_phone records the account number confirmed for public display.
        return $this->is_published && $phone === $this->work_phone ? $phone : null;
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function leads(): HasMany
    {
        return $this->hasMany(SellerBusinessCardLead::class);
    }
}
