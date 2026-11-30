<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class CustomerLedger extends Model
{
    /**
     * Ledgers that are effective in customer balance calculations.
     * Debit rows generated from cancelled/not-shipped invoices are kept for audit,
     * but ignored everywhere a balance is calculated.
     */
    public function scopeEffectiveForBalance($query)
    {
        [$sql, $bindings] = self::effectiveCondition();
        return $query->whereRaw($sql, $bindings);
    }

    /** Shared by Eloquent balances and the unified person-statement query. */
    public static function effectiveCondition(string $alias = 'customer_ledgers'): array
    {
        $statuses = Invoice::cancelledStatuses();
        $placeholders = implode(',', array_fill(0, count($statuses), '?'));
        return [
            "({$alias}.reference_type IS NULL OR {$alias}.reference_type <> ? OR EXISTS (SELECT 1 FROM invoices WHERE invoices.id = {$alias}.reference_id AND invoices.status NOT IN ({$placeholders})))",
            [Invoice::class, ...$statuses],
        ];
    }

    protected $fillable = [
        'customer_id','type','amount','reference_type','reference_id','note'
    ];

    public function customer()
    {
        return $this->belongsTo(Customer::class);
    }
}
