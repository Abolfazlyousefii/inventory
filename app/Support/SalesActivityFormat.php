<?php
namespace App\Support;

final class SalesActivityFormat
{
    public static function fa(mixed $value): string
    {
        return strtr((string)$value,array_combine(str_split('0123456789'),['۰','۱','۲','۳','۴','۵','۶','۷','۸','۹']));
    }
    public static function number(mixed $value): string { return self::fa(number_format($value)); }
    public static function date(mixed $value): string { return self::fa(JalaliDate::date($value)); }
    public static function dateTime(mixed $value): string { return self::fa(JalaliDate::dateTime($value)); }
}
