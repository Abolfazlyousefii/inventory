<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class InvoicePayment extends Model
{
    protected $fillable = [
        'receipt_token',
        'invoice_id',
        'customer_id',
        'created_by',
        'method',
        'amount',
        'paid_at',
        'bank_name',
        'payment_identifier',
        'receipt_image',
        'note',
    ];

    public function invoice(){ return $this->belongsTo(Invoice::class); }
    public function customer(){ return $this->belongsTo(Customer::class); }
    public function creator(){ return $this->belongsTo(User::class, 'created_by'); }

    public function allocatedInvoices()
    {
        return $this->belongsToMany(Invoice::class, 'invoice_payment_allocations')->withPivot('amount');
    }

    public static function supportsAllocations(): bool
    {
        return once(fn () => Schema::hasTable('invoice_payment_allocations'));
    }

    /** Invoice-facing reports need just the share. Receipt reports use the header instead. */
    public static function appliedRows(): Builder
    {
        $columns = ['p.id', 'p.method', 'p.paid_at', 'p.customer_id', 'p.created_by'];
        $direct = DB::table('invoice_payments as p')->whereNotNull('p.invoice_id')
            ->select([...$columns, 'p.invoice_id', 'p.amount']);
        if (!self::supportsAllocations()) {
            return $direct;
        }

        return $direct->unionAll(DB::table('invoice_payments as p')
            ->join('invoice_payment_allocations as a', 'a.invoice_payment_id', '=', 'p.id')
            ->whereNull('p.invoice_id')->select([...$columns, 'a.invoice_id', 'a.amount']));
    }

    public function shares(): array
    {
        if ($this->invoice_id !== null) {
            return [(int) $this->invoice_id => (int) $this->amount];
        }

        return $this->allocatedInvoices->mapWithKeys(fn (Invoice $invoice) =>
            [$invoice->id => (int) $invoice->pivot->amount])->sortKeys()->all();
    }

    public function unappliedAmount(): int
    {
        return (int) $this->amount - array_sum($this->shares());
    }

    public function invoiceShare(): int
    {
        return (int) ($this->pivot?->amount ?? $this->amount);
    }
 

    public function currentInstruments()
    {
        return $this->hasMany(Cheque::class, 'invoice_payment_id')->currentInstrument()->orderBy('cheques.id');
    }

    public function cheque()
    {
        return $this->hasOne(Cheque::class, 'invoice_payment_id')->currentInstrument();
    }
}
