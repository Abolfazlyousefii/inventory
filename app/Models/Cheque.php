<?php

namespace App\Models;

use App\Services\ChequeTrackingStart;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Schema;

class Cheque extends Model
{
    protected $fillable = [
        'invoice_payment_id',
        'bank_name',
        'branch_name',
        'cheque_number',
        'amount',
        'due_date',
        'received_at',
        'customer_name',
        'customer_code',
        'account_number',
        'account_holder',
        'image',
        'status',
        'collection_state',
        'collection_date',
    ];

    protected $casts = [
        'amount' => 'integer',
        'due_date' => 'date',
        'received_at' => 'date',
        'collection_date' => 'date',
        'collection_revision' => 'integer',
    ];

    public static function tracksCollection(): bool
    {
        return once(fn () => Schema::hasColumn('cheques', 'collection_state'));
    }

    public static function newReceiptState(): array
    {
        return self::tracksCollection() ? ['collection_state' => 'in_hand'] : [];
    }

    public function hasRegisteredDetails(bool $lock = false): bool
    {
        if (!Schema::hasTable('received_cheque_details')) return false;

        return $this->getConnection()->table('received_cheque_details')->where('cheque_id', $this->getKey())
            ->when($lock, fn ($query) => $query->lockForUpdate())->first(['cheque_id']) !== null;
    }

    public function isReturned(): bool
    {
        // The bank returned this physical cheque even when the customer
        // subsequently settled it with another instrument or cash.
        return in_array($this->status, ['returned', 'bounced'], true)
            || in_array($this->collection_state, ['bounced', 'replaced', 'cash_settled'], true);
    }

    public function scopeCurrentInstrument($query)
    {
        if (self::tracksCollection()) {
            $query->where(fn ($q) => $q->whereNull('cheques.collection_state')
                ->orWhere('cheques.collection_state', '<>', 'replaced'));
        }
        return $query;
    }

    public function scopeReturned($query)
    {
        return $query->where(function ($q) {
            $q->whereIn('cheques.status', ['returned', 'bounced']);
            if (self::tracksCollection()) {
                $q->orWhere('cheques.collection_state', 'bounced');
            }
        });
    }

    public function scopeAwaitingCollection($query)
    {
        $query->where('cheques.id', '>', ChequeTrackingStart::lastChequeId());
        $query->where(fn ($q) => $q->whereNull('cheques.status')->orWhereNotIn('cheques.status', ['cleared', 'bounced', 'returned']));
        if (self::tracksCollection()) {
            $query->where(fn ($q) => $q->whereNull('cheques.collection_state')->orWhereNotIn('cheques.collection_state', ['cleared', 'bounced', 'replaced', 'cash_settled']));
        }
        return $query;
    }

    public function depositEntry()
    {
        return $this->hasOne(SaeidianChequeEntry::class)->where('kind', 'deposit');
    }

    public function payment()
    {
        return $this->belongsTo(InvoicePayment::class, 'invoice_payment_id');
    }
}
