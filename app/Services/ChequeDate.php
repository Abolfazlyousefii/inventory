<?php

namespace App\Services;

use App\Support\JalaliDate;
use Illuminate\Support\Facades\DB;

/** Project the distinct pre-migration Jalali DATE values without rewriting historical receipts. */
final class ChequeDate
{
    private array $legacy = [];

    public static function sql(string $column = 'c.due_date'): string
    {
        if (! preg_match('/^(?:[a-zA-Z_][a-zA-Z0-9_]*\.)?(due_date|received_at)$/D', $column, $parts)) {
            throw new \InvalidArgumentException('Unsupported cheque date column.');
        }

        $key = $parts[1];
        // Reuse the map only within the current request, including in long-lived workers.
        $instance = once(fn () => new self);
        $dates = $instance->legacy[$key] ??= DB::table('cheques')->where($key, '<', '1700-01-01')
            ->distinct()->pluck($key)->mapWithKeys(static function ($old) {
                if (!preg_match('/^\d{4}-\d{2}-\d{2}(?: 00:00:00)?$/D', $old)) return [];
                $corrected = JalaliDate::toGregorianDate(substr($old, 0, 10));

                return [$old => $corrected];
            })->all();
        if (!$dates) return $column;

        $sql = "CASE $column";
        foreach ($dates as $old => $date) {
            $sql .= " WHEN '$old' THEN ".($date ? "'$date'" : 'NULL');
        }

        return "($sql ELSE $column END)";
    }
}
