<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class ShippingMethod extends Model
{
    use HasFactory;

    protected $fillable = [
        'name',
        'price',
        'dispatch_type',
    ];

    protected $casts = [
        'price' => 'integer',
    ];

    public const DISPATCH_TYPES = [
        'prepaid' => 'پیش‌کرایه',
        'collect' => 'پس‌کرایه (پرداخت به باربری)',
        'pickup' => 'تحویل حضوری',
    ];

    public static function typeFromName(string $name): ?string
    {
        $key = preg_replace('/[\p{Z}\p{Cf}\p{Mn}\s\p{Pd}_ـ]+/u', '', strtr($name, ['ك'=>'ک', 'ي'=>'ی', 'ى'=>'ی', 'ۀ'=>'ه']));
        return match (true) {
            str_contains($key, 'پسکرایه') => 'collect',
            str_contains($key, 'پیشکرایه') => 'prepaid',
            in_array($key, ['حضوری', 'تحویلحضوری', 'مراجعهحضوری'], true) => 'pickup',
            default => null,
        };
    }

    public function dispatchType(): string
    {
        return self::typeFromName($this->name) ?? $this->dispatch_type ?? 'prepaid';
    }
}
