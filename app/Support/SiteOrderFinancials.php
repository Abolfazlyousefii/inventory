<?php

namespace App\Support;

use InvalidArgumentException;

/** Explicit source-side settlement evidence; never infer a receipt from a sale total. */
final class SiteOrderFinancials
{
    public const MAX_AMOUNT = 1_000_000_000_000_000;

    public static function factor(mixed $currency): int
    {
        return match ($currency) {
            'IRR', 'rial' => 1,
            'IRT', 'toman' => 10,
            default => throw new InvalidArgumentException('Invalid or missing currency.'),
        };
    }

    public static function rial(mixed $value, int $factor): int
    {
        if ((! is_int($value) && ! is_string($value)) || ! preg_match('/^\d+$/D', (string) $value)
            || strlen((string) $value) > 16 || (int) $value > intdiv(self::MAX_AMOUNT, $factor)) {
            throw new InvalidArgumentException('Invalid integer monetary amount.');
        }
        return (int) $value * $factor;
    }

    /** @return array{credit_used:int, receipts:array, unallocated:int} */
    public static function normalize(mixed $financial, int $invoiceTotal): array
    {
        if (! is_array($financial) || ! isset($financial['credit_used'], $financial['receipts'])
            || ! is_array($financial['receipts']) || ! array_is_list($financial['receipts'])
            || count($financial['receipts']) > 100) {
            throw new InvalidArgumentException('Explicit settlement breakdown required.');
        }
        $factor = self::factor($financial['currency'] ?? null);
        $credit = self::rial($financial['credit_used'], $factor);
        $allocated = $credit;
        $unallocated = 0;
        $receipts = [];
        $seen = [];
        foreach ($financial['receipts'] as $row) {
            if (! is_array($row) || ($row['status'] ?? null) !== 'success'
                || ! is_string($row['reference'] ?? null)
                || ! preg_match('/^[A-Za-z0-9][A-Za-z0-9._:-]{0,189}$/D', $row['reference'])) {
                throw new InvalidArgumentException('Successful new receipt with stable reference required.');
            }
            $reference = $row['reference'];
            $key = strtolower($reference);
            if (isset($seen[$key])) throw new InvalidArgumentException('Duplicate receipt reference.');
            $seen[$key] = true;
            $amount = self::rial($row['amount'] ?? null, $factor);
            $applied = self::rial($row['allocated_amount'] ?? null, $factor);
            $date = $row['paid_at'] ?? null;
            if ($amount <= 0 || $applied > $amount || ! is_string($date)
                || ! preg_match('/^\d{4}-\d{2}-\d{2}$/D', $date)
                || ! checkdate((int) substr($date, 5, 2), (int) substr($date, 8, 2), (int) substr($date, 0, 4))) {
                throw new InvalidArgumentException('Invalid receipt amount, allocation or payment date.');
            }
            $allocated += $applied;
            $unallocated += $amount - $applied;
            if ($allocated > self::MAX_AMOUNT || $unallocated > self::MAX_AMOUNT) {
                throw new InvalidArgumentException('Settlement exceeds monetary limit.');
            }
            $receipts[] = ['reference' => $reference, 'amount' => $amount, 'allocated_amount' => $applied, 'paid_at' => $date];
        }
        if ($allocated !== $invoiceTotal) {
            throw new InvalidArgumentException('Credit and receipt allocations must equal the full invoice total.');
        }
        return ['credit_used' => $credit, 'receipts' => $receipts, 'unallocated' => $unallocated];
    }
}
