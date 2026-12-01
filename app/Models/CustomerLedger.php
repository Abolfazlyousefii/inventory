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
    public const SITE_ACCOUNT_ALLOCATION = 'site_order_account_allocation';
    public const INVOICE_REFERENCE = 'App\\Models\\Invoice';

    public function scopeEffectiveForBalance($query)
    {
        return $query->where(function ($q) {
            $q->where('reference_type', '!=', self::INVOICE_REFERENCE)
                ->orWhereNull('reference_type')
                ->orWhereExists(function ($sub) {
                    $sub->selectRaw('1')->from('invoices')
                        ->whereColumn('invoices.id', 'customer_ledgers.reference_id')
                        ->whereNotIn('invoices.status', Invoice::cancelledStatuses());
                });
        })->where(function ($q) {
            $q->where('reference_type', '!=', self::SITE_ACCOUNT_ALLOCATION)
                ->orWhereNull('reference_type')
                ->orWhereNotExists(function ($sub) {
                    // Once a sale has an invoice, even a cancelled invoice, only
                    // the invoice can represent its debit. The original reservation
                    // remains available as audit evidence, not as a second sale.
                    $sub->selectRaw('1')->from('invoices')
                        ->whereColumn('invoices.external_order_id', 'customer_ledgers.reference_id')
                        ->whereColumn('invoices.customer_id', 'customer_ledgers.customer_id');
                });
        });
    }

    protected $fillable = [
        'customer_id','type','amount','reference_type','reference_id','note'
    ];

    public function customer()
    {
        return $this->belongsTo(Customer::class);
    }
}
