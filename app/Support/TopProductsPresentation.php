<?php

namespace App\Support;

final class TopProductsPresentation
{
    public static function metric(string $metric): string
    {
        return match ($metric) {
            'revenue' => 'مبلغ فروش',
            'velocity' => 'سرعت فروش',
            'buyers' => 'تعداد مشتریان',
            'days_sold' => 'روزهای ارسال',
            'coverage' => 'روزهای پوشش موجودی',
            default => 'تعداد فروش',
        };
    }

    public static function title(array $filters): string
    {
        return match ($filters['sales'] ?? 'sold') {
            'unsold' => 'بدون فروش',
            'insufficient' => 'سابقهٔ ناکافی',
            'supply' => 'نیازمند تأمین',
            'stagnant' => 'موجودی راکد',
            default => ($filters['metric'] ?? 'quantity') === 'velocity'
                ? (($filters['ranking'] ?? 'most') === 'least' ? 'کندگردش' : 'سریع‌گردش')
                : 'فروش دوره',
        };
    }

    public static function scope(array $filters): string
    {
        return ($filters['scope'] ?? 'active') === 'all' ? 'همهٔ وضعیت‌ها' : 'فقط فروش فعال';
    }

    public static function order(array $filters): string
    {
        return in_array($filters['sales'] ?? 'sold', ['unsold', 'stagnant', 'insufficient'], true)
            ? 'موجودی آزاد از زیاد به کم'
            : self::metric($filters['metric']).(($filters['ranking'] ?? 'most') === 'least' ? ' از کم به زیاد' : ' از زیاد به کم');
    }

    public static function monitoring(array $filters): string
    {
        $days = (int) ($filters['observed_days'] ?? 0);
        if ($days === 0) {
            return 'برای این بازه هنوز روز کامل پایش موجودی ثبت نشده است.';
        }

        $through = JalaliDate::date($filters['through'] ?? null, '');

        return $days.' روز کامل پایش موجودی'.($through !== '' ? ' تا '.$through : '')
            .(isset($filters['history_complete']) && ! $filters['history_complete'] ? ' · پوشش بخشی از بازه' : '');
    }
}
