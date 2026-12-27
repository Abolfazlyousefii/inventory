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
    // Persisted cross-application references use Inventory's canonical namespace.
    public const ARCHIVED_SALE = 'legacy_sale_archive';
    public const SITE_ACCOUNT_ALLOCATION = 'site_order_account_allocation';
    public const SITE_SHIPPING_CHARGE = 'site_order_shipping_cost';
    public const SITE_SHIPPING_INVOICED = 'site_order_shipping_cost_invoiced';
    public const INVOICE_REFERENCE = 'App\\Models\\Invoice';

    public function scopeEffectiveForBalance($query)
    {
        [$sql, $bindings] = self::effectiveCondition();
        return $query->whereRaw($sql, $bindings);
    }

    /** Shared by Eloquent balances and the unified person-statement query. */
    public static function effectiveCondition(string $alias = 'customer_ledgers'): array
    {
        // The alias is an internal SQL identifier, never user-provided SQL.
        if (! preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/D', $alias)) {
            throw new \InvalidArgumentException('Invalid customer ledger alias.');
        }

        $statuses = Invoice::cancelledStatuses();
        $placeholders = implode(',', array_fill(0, count($statuses), '?'));

        // The invoice supersedes the provisional website allocation even when
        // cancelled. A legacy Order reference is not automatically reclassified.
        return [
            "({$alias}.reference_type IS NULL OR {$alias}.reference_type <> ? OR EXISTS (SELECT 1 FROM invoices WHERE invoices.id = {$alias}.reference_id AND invoices.status NOT IN ({$placeholders})))"
            ." AND ({$alias}.reference_type IS NULL OR {$alias}.reference_type <> ? OR NOT EXISTS (SELECT 1 FROM invoices WHERE invoices.external_order_id = {$alias}.reference_id AND invoices.customer_id = {$alias}.customer_id))"
            ." AND ({$alias}.reference_type IS NULL OR {$alias}.reference_type <> ? OR {$alias}.type <> 'debit')",
            [self::INVOICE_REFERENCE, ...$statuses, self::SITE_ACCOUNT_ALLOCATION, self::SITE_SHIPPING_INVOICED],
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
