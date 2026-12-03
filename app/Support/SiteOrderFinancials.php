<?php

namespace App\Support;

use InvalidArgumentException;

/** Strict unit conversion at the Site/ERP import boundary. */
final class SiteOrderFinancials
{
    public static function factor(mixed $unit): int
    {
        return match ($unit) {
            'IRR', 'rial' => 1,
            'IRT', 'toman' => 10,
            default => throw new InvalidArgumentException('Unsupported order currency.'),
        };
    }

    public static function rial(mixed $value, int $factor): int
    {
        if (!in_array($factor, [1, 10], true) || (!is_int($value) && !is_string($value))
            || !preg_match('/^\d+$/D', (string) $value)) {
            throw new InvalidArgumentException('Invalid integer money amount.');
        }
        $amount = filter_var($value, FILTER_VALIDATE_INT);
        if ($amount === false || $amount < 0 || $amount > intdiv(1_000_000_000_000_000, $factor)) {
            throw new InvalidArgumentException('Money amount outside supported range.');
        }
        return $amount * $factor;
    }
}
