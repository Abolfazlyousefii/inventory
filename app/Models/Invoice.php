<?php

namespace App\Models;

use App\Services\InvoiceReturnCredit;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use App\Support\SalesDocumentTotals;
use App\Support\SiteInvoiceSeller;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

class Invoice extends Model
{
    public const STOCK_DEDUCTED = 'deducted';
    public const STOCK_NOT_DEDUCTED = 'not_deducted';

    public const STATUS_PENDING_WAREHOUSE_APPROVAL = 'pending_warehouse_approval';
    public const STATUS_COLLECTING = 'collecting';
    public const STATUS_CHECKING_DISCREPANCY = 'checking_discrepancy';
    public const STATUS_FINAL_CHECK = 'final_check';
    public const STATUS_PACKING = 'packing';
    public const STATUS_SHIPPED = 'shipped';
    public const STATUS_NOT_SHIPPED = 'not_shipped';
    public const STATUS_PENDING_COLLECTION = 'pending_collection';
    public const STATUS_WAREHOUSE_RECEIVED = 'warehouse_received';
    public const STATUS_PENDING_FINANCE_REAPPROVAL = 'pending_finance_reapproval';
    public const STATUS_READY_TO_SHIP = 'ready_to_ship';
    public const STATUS_RETURNED_TO_SALES_AFTER_COLLECTION = 'returned_to_sales_after_collection';

    protected $fillable = [
        'uuid','customer_id','preinvoice_order_id','seller_id',
        'document_date',
        'customer_name','customer_mobile','customer_address',
        'province_id','city_id','shipping_id','shipping_price',
        'shipping_method_id','shipping_cost','sales_increase',
        'discount_amount','discount_breakdown','invoice_discount_type','invoice_discount_value','invoice_discount_amount','product_discount_amount','discount_allocation_mode','subtotal','total','status','status_changed_at','status_changed_by'
        ,'shipping_status','shipped_at','shipped_by','shipping_note',
        'external_order_id', 'items_updated_at', 'items_updated_by',
        'warehouse_received_at', 'warehouse_received_by', 'collection_started_at',
        'collection_started_by', 'collected_at', 'collected_by', 'collection_note',
        'cancelled_at', 'cancelled_by', 'cancellation_reason', 'cancellation_note'
    ];

    protected $casts = [
        'sales_increase' => 'integer',
        'document_date' => 'datetime',
        'shipping_status' => 'string',
        'shipping_cost' => 'integer',
        'discount_breakdown' => 'array',
        'invoice_discount_value' => 'decimal:2',
        'invoice_discount_amount' => 'integer',
        'product_discount_amount' => 'integer',
        'shipped_at' => 'datetime',
        'shipped_by' => 'integer',
        'shipping_note' => 'string',
        'warehouse_received_at' => 'datetime',
        'warehouse_received_by' => 'integer',
        'collection_started_at' => 'datetime',
        'collection_started_by' => 'integer',
        'collected_at' => 'datetime',
        'collected_by' => 'integer',
        'collection_note' => 'string',
        'cancelled_at' => 'datetime',
        'cancelled_by' => 'integer',
        'cancellation_reason' => 'string',
        'cancellation_note' => 'string',
        'items_updated_at' => 'datetime',
        'items_updated_by' => 'integer',
    ];


    protected static function booted(): void
    {
        static::updating(function (Invoice $invoice): void {
            if ($invoice->exists && $invoice->isDirty('uuid')) {
                Log::warning('Blocked attempt to change immutable invoice number.', [
                    'invoice_id' => $invoice->id,
                    'original_uuid' => $invoice->getOriginal('uuid'),
                    'attempted_uuid' => $invoice->uuid,
                ]);

                throw ValidationException::withMessages([
                    'uuid' => 'شماره فاکتور پس از صدور قابل تغییر نیست.',
                ]);
            }
        });
    }

    public function getDisplayDocumentDateAttribute()
    {
        return $this->document_date ?? $this->created_at;
    }

    /** SQL equivalent of the canonical seller ownership rule used by reports. */
    public static function effectiveSellerSql(
        string $invoiceAlias = 'invoices',
        string $preinvoiceAlias = 'preinvoice_orders'
    ): string {
        return "COALESCE({$invoiceAlias}.seller_id, {$preinvoiceAlias}.seller_id, {$preinvoiceAlias}.created_by)";
    }

    public function getEffectiveSellerIdAttribute(mixed $value = null): ?int
    {
        $sellerId = $value
            ?? $this->seller_id
            ?? $this->preinvoiceOrder?->seller_id
            ?? $this->preinvoiceOrder?->created_by;

        return $sellerId !== null ? (int) $sellerId : null;
    }

    public function isUnassignedSiteSale(): bool
    {
        return (int) $this->external_order_id > 0
            && SiteInvoiceSeller::matches((int) $this->external_order_id, $this->effective_seller_id);
    }

    public function sellerDisplayName(): ?string
    {
        return $this->isUnassignedSiteSale()
            ? SiteInvoiceSeller::LABEL
            : $this->effectiveSeller()?->displayStaffName();
    }

    public function siteResponsibility(): \Illuminate\Database\Eloquent\Relations\HasOne
    {
        return $this->hasOne(SiteInvoiceResponsibility::class);
    }

    // Responsibility is independent of the customer owner, recorded seller and commissions.
    // A transfer supersedes it, and cancelling that transfer restores it automatically.
    public function siteResponsibleId(): ?int
    {
        return $this->seller_id && $this->isUnassignedSiteSale() ? $this->siteResponsibility?->user_id : null;
    }

    public function siteResponsibleName(): ?string
    {
        return $this->siteResponsibleId() ? $this->siteResponsibility->user?->displayStaffName() : null;
    }

    public function scopeUnderSiteResponsibility(Builder $query, int $userId): Builder
    {
        return $query->where('invoices.external_order_id', '>', 0)
            ->where('invoices.seller_id', SiteInvoiceSeller::serviceAccountId() ?? 0)
            ->whereHas('siteResponsibility', fn ($link) => $link->where('user_id', $userId));
    }

    public function effectiveSeller(): ?User
    {
        $this->loadMissing(['seller', 'preinvoiceOrder.seller', 'preinvoiceOrder.creator']);

        return $this->seller
            ?? $this->preinvoiceOrder?->seller
            ?? $this->preinvoiceOrder?->creator;
    }

    /**
     * Resolve the user who is entitled to commission for this invoice.
     *
     * seller_id fields represent explicit sales ownership. created_by is the
     * internal operator and is accepted only for legacy records where that
     * operator is still explicitly classified as an active ERP seller.
     * Customer ownership is deliberately not part of this resolution.
     */
    public function commissionSellerId(): ?int
    {
        if ($this->siteResponsibleId() !== null) {
            return null;
        }

        $this->loadMissing(['seller', 'preinvoiceOrder.seller', 'preinvoiceOrder.creator']);

        if ($this->seller_id !== null) {
            return $this->seller?->is_seller ? (int) $this->seller->id : null;
        }

        if ($this->preinvoiceOrder?->seller_id !== null) {
            return $this->preinvoiceOrder->seller?->is_seller
                ? (int) $this->preinvoiceOrder->seller->id
                : null;
        }

        $creator = $this->preinvoiceOrder?->creator;
        if (! $creator?->is_seller || ! $creator->is_active || ! $creator->can_access_erp) {
            return null;
        }

        return (int) $creator->id;
    }

    public function recalculateSnapshotTotals(): void
    {
        $this->loadMissing('items');

        foreach ($this->items as $item) {
            $item->assertValidSnapshotPrice();
        }

        $documentDiscount = (int) ($this->invoice_discount_amount ?? 0);
        if ($documentDiscount <= 0 && (int) ($this->product_discount_amount ?? 0) <= 0) {
            $documentDiscount = max((int) ($this->discount_amount ?? 0) - (int) $this->items->sum(fn (InvoiceItem $item) => SalesDocumentTotals::lineDiscount($item)), 0);
        }
        $totals = SalesDocumentTotals::calculate($this->items, $documentDiscount, (int) $this->shipping_price, ['discount_allocation_mode' => $this->discount_allocation_mode, 'sales_increase' => (int) $this->sales_increase]);

        $this->forceFill([
            'subtotal' => (int) $totals['subtotal_before_discount'],
            'discount_amount' => (int) $totals['total_discount'],
            'invoice_discount_amount' => (int) $totals['invoice_discount'],
            'product_discount_amount' => (int) $totals['items_discount'],
            'discount_breakdown' => SalesDocumentTotals::canonicalBreakdown($this, $totals),
            'total' => (int) $totals['grand_total'],
        ])->save();
    }

    public function hasZeroPriceItems(): bool
    {
        return $this->items->contains(fn (InvoiceItem $item) => (int) $item->quantity > 0 && (int) $item->price <= 0);
    }

    public function hasTotalMismatch(): bool
    {
        $this->loadMissing('items');
        $documentDiscount = (int) ($this->invoice_discount_amount ?? 0);
        if ($documentDiscount <= 0 && (int) ($this->product_discount_amount ?? 0) <= 0) {
            $documentDiscount = max((int) ($this->discount_amount ?? 0) - (int) $this->items->sum(fn (InvoiceItem $item) => SalesDocumentTotals::lineDiscount($item)), 0);
        }
        $totals = SalesDocumentTotals::calculate($this->items, $documentDiscount, (int) $this->shipping_price, ['discount_allocation_mode' => $this->discount_allocation_mode, 'sales_increase' => (int) $this->sales_increase]);

        return (int) $this->subtotal !== (int) $totals['subtotal_before_discount'] || (int) $this->total !== (int) $totals['grand_total'];
    }

    public function items() { return $this->hasMany(InvoiceItem::class)->orderBy('sort_order')->orderBy('id'); }
    public function payments() { return $this->hasMany(InvoicePayment::class); }

    public function sharedPayments()
    {
        return $this->belongsToMany(InvoicePayment::class, 'invoice_payment_allocations')
            ->whereNull('invoice_payments.invoice_id')->withPivot('amount');
    }

    public function appliedPayments()
    {
        return InvoicePayment::supportsAllocations()
            ? $this->payments->concat($this->sharedPayments)
            : $this->payments;
    }
    public function notes() { return $this->hasMany(InvoiceNote::class)->latest(); }
    public function attachments() { return $this->hasMany(InvoiceAttachment::class)->latest(); }
    public function preinvoiceOrder() { return $this->belongsTo(PreinvoiceOrder::class); }
    public function seller() { return $this->belongsTo(User::class, 'seller_id'); }
    /**
     * Keep the invoice's original delivery address when one was recorded.
     * Older invoices with no address snapshot may display the customer's
     * address from the people registry without rewriting accounting records.
     */
    public function getDisplayCustomerAddressAttribute(): string
    {
        $snapshot = trim((string) ($this->customer_address ?? ''));
        if ($snapshot !== '') {
            return $snapshot;
        }

        return trim((string) ($this->customer?->address ?? ''));
    }

    public function customer() { return $this->belongsTo(Customer::class); }
    public function shippingMethod() { return $this->belongsTo(ShippingMethod::class, 'shipping_id'); }
    public function dispatchShippingMethod() { return $this->belongsTo(ShippingMethod::class, 'shipping_method_id'); }
    public function dispatchReceipt() { return $this->hasOne(DispatchReceipt::class); }

    /** The approval survives disabling the workflow for future orders. */
    public function hasApprovedSalesTerms(): bool
    {
        return $this->preinvoiceOrder?->sales_stage === 'completed';
    }

    /** Older agreements may already include freight in their approved payment plan. */
    public function usesDispatchFreight(): bool
    {
        return $this->hasApprovedSalesTerms()
            && ($this->preinvoiceOrder->sales_terms['shipping_at_dispatch'] ?? false) === true;
    }

    /** Do not reprice an old sale which included freight in its cheque agreement. */
    public function canProposeCollectionChange(): bool
    {
        return $this->hasApprovedSalesTerms() && ! $this->external_order_id
            && (int) $this->shipping_price === 0 && (int) $this->shipping_cost === 0
            && ! $this->shipped_at && ! $this->cancelled_at;
    }

    /** The part of the invoice added after the cash and cheque plan was agreed. */
    public function dispatchFreightAmount(): int
    {
        if ($this->usesDispatchFreight()) {
            return (int) $this->shipping_price;
        }

        // Older agreements without a freight clause may now be shipped with a new collect charge.
        if ($this->shipped_at && $this->shipping_price > 0 && $this->dispatchReceipt?->method_type === 'collect') {
            return (int) $this->dispatchReceipt->charged;
        }

        return 0;
    }
    public function statusChangedByUser() { return $this->belongsTo(User::class, 'status_changed_by'); }
    public function canceller() { return $this->belongsTo(User::class, 'cancelled_by'); }
    public function shippedBy() { return $this->belongsTo(User::class, 'shipped_by'); }
    public function warehouseReceivedBy() { return $this->belongsTo(User::class, 'warehouse_received_by'); }
    public function collectionStartedBy() { return $this->belongsTo(User::class, 'collection_started_by'); }
    public function collectedBy() { return $this->belongsTo(User::class, 'collected_by'); }
    public function histories() { return $this->hasMany(SalesHavalehHistory::class)->latest('done_at'); }
    public function activityLogs() { return $this->morphMany(ActivityLog::class, 'subject')->latest('occurred_at'); }

    public static function cancelledStatuses(): array
    {
        return [
            self::STATUS_NOT_SHIPPED,
        ];
    }

    public function scopeActive($query)
    {
        return $query->whereNotIn('status', self::cancelledStatuses());
    }

    public function scopeCancelled($query)
    {
        return $query->whereIn('status', self::cancelledStatuses());
    }

    public function isCancelled(): bool
    {
        return in_array((string) $this->status, self::cancelledStatuses(), true);
    }

    public function assertNotCancelled(): void
    {
        if ($this->isCancelled()) {
            throw ValidationException::withMessages(['invoice' => 'این فاکتور لغو شده است و امکان انجام عملیات جدید روی آن وجود ندارد.']);
        }
    }

    public function assertFinanciallyMutable(): void
    {
        $this->assertNotCancelled();
    }

    /**
     * Only an explicit non-deduction may skip the cancellation stock return.
     * Unknown status does not prove stock was never deducted.
     */
    public function stockWasNotDeducted(): bool
    {
        return $this->stock_deduction_status === self::STOCK_NOT_DEDUCTED;
    }

    /**
     * A site-originated invoice may restore stock only when its original
     * deduction (or previously deducted stock hold) was verified. Historical
     * internal invoices with NULL remain subject to their existing workflow;
     * a NULL status must never be treated as verification for a site invoice.
     */
    public function assertStockDeducted(): void
    {
        $status = $this->stock_deduction_status;

        if ($status === self::STOCK_DEDUCTED) {
            return;
        }

        if ($status === null && (int) ($this->external_order_id ?? 0) <= 0) {
            return;
        }

        throw ValidationException::withMessages([
            'invoice' => 'کسر موجودی اولیه این فاکتور تأیید نشده است؛ ورود موجودی نیاز به بررسی انبار دارد.',
        ]);
    }

    public static function statusLabels(): array
    {
        return [
            self::STATUS_PENDING_WAREHOUSE_APPROVAL => 'در انتظار تایید انبار',
            self::STATUS_COLLECTING => 'در حال جمع‌آوری',
            self::STATUS_CHECKING_DISCREPANCY => 'در حال مغایرت و بررسی',
            self::STATUS_FINAL_CHECK => 'در حال چک نهایی',
            self::STATUS_PACKING => 'در حال بسته‌بندی',
            self::STATUS_SHIPPED => 'ارسال شده',
            self::STATUS_NOT_SHIPPED => 'کنسل شده',
            self::STATUS_PENDING_COLLECTION => 'در صف جمع‌آوری',
            self::STATUS_WAREHOUSE_RECEIVED => 'دریافت‌شده توسط انبار',
            self::STATUS_PENDING_FINANCE_REAPPROVAL => 'در انتظار تایید مجدد مالی',
            self::STATUS_READY_TO_SHIP => 'آماده ارسال',
            self::STATUS_RETURNED_TO_SALES_AFTER_COLLECTION => 'ارجاع‌شده به اپراتور پس از اصلاح انبار',
        ];
    }

    public function getPaidAmountAttribute(): int
    {
        return (int) $this->payments()->sum('amount') + $this->sharedPaymentAmount();
    }

    private function sharedPaymentAmount(): int
    {
        if (!InvoicePayment::supportsAllocations()) return 0;
        return $this->relationLoaded('sharedPayments')
            ? (int) $this->sharedPayments->sum('pivot.amount')
            : (int) $this->sharedPayments()->sum('invoice_payment_allocations.amount');
    }

    public function getSiteAccountAllocationAttribute(): int
    {
        if (!$this->external_order_id || !$this->customer_id || in_array($this->status, self::cancelledStatuses(), true)) {
            return 0;
        }
        $rows = $this->relationLoaded('siteAccountAllocationRows') ? $this->getRelation('siteAccountAllocationRows') : CustomerLedger::query()->whereIn('reference_type', [CustomerLedger::SITE_ACCOUNT_ALLOCATION, CustomerLedger::SITE_SHIPPING_INVOICED])
            ->where('reference_id', $this->external_order_id)->where('customer_id', $this->customer_id)->where('type', 'debit')->get(['reference_type', 'amount']);
        return (int) $rows->groupBy('reference_type')->sum(fn ($group) => $group->count() === 1 ? (int) $group->first()->amount : 0);
    }

    public static function supportsCustomerCredits(): bool
    {
        return once(fn () => Schema::hasTable('invoice_customer_credits'));
    }

    /** Existing receipts are counted via their shares, never through this allocation. */
    public function getCustomerCreditAmountAttribute(mixed $value = null): int
    {
        if (!$this->exists || !$this->customer_id || $this->isCancelled() || $this->cancelled_at) {
            return 0;
        }
        if ($value !== null && !$this->isDirty('customer_id')) {
            return (int) $value;
        }
        if (!self::supportsCustomerCredits()) {
            return 0;
        }

        return (int) $this->getConnection()->table('invoice_customer_credits')
            ->where('invoice_id', $this->getKey())->where('customer_id', $this->customer_id)
            ->value('amount');
    }

    public function getAccountAllocationAttribute(): int
    {
        return $this->site_account_allocation + $this->customer_credit_amount;
    }

    /** Informational only: these shares are already included in registered receipts. */
    public function creditIncludedInReceipts(): int
    {
        $credit = $this->preinvoiceOrder?->sales_terms['customer_credit'] ?? null;
        if ($this->isCancelled() || $this->cancelled_at || !is_array($credit)
            || ($credit['invoice_id'] ?? null) !== (int) $this->id
            || ($credit['customer_id'] ?? null) !== (int) $this->customer_id
            || !is_array($credit['receipt_shares'] ?? null) || !$credit['receipt_shares']) {
            return 0;
        }

        return (int) $this->appliedPayments()->sum(function (InvoicePayment $payment) use ($credit) {
            $amount = $credit['receipt_shares'][$payment->id] ?? 0;
            return (int) $payment->customer_id === (int) $this->customer_id && $payment->invoiceShare() === $amount
                ? $amount : 0;
        });
    }

    public function scopeWithCustomerCredit(Builder $query): Builder
    {
        if ($query->getQuery()->columns === null) {
            $query->select('invoices.*');
        }

        return $query->selectRaw(self::customerCreditSql().' AS customer_credit_amount');
    }

    private static function customerCreditSql(): string
    {
        if (!self::supportsCustomerCredits()) {
            return '0';
        }
        $cancelled = implode("', '", self::cancelledStatuses());
        return "COALESCE((SELECT ic.amount FROM invoice_customer_credits ic
            WHERE ic.invoice_id = invoices.id AND ic.customer_id = invoices.customer_id
                AND invoices.cancelled_at IS NULL
                AND COALESCE(invoices.status, '') NOT IN ('{$cancelled}')), 0)";
    }

    public function getApprovedLedgerAmountAttribute(): ?int
    {
        if (!in_array($this->status, [self::STATUS_PENDING_FINANCE_REAPPROVAL, self::STATUS_RETURNED_TO_SALES_AFTER_COLLECTION], true)) {
            return (int) $this->total;
        }
        $rows = $this->relationLoaded('approvedDebitRows') ? $this->getRelation('approvedDebitRows') : CustomerLedger::query()->where('reference_type', self::class)->where('reference_id', $this->id)
            ->where('customer_id', $this->customer_id)->where('type', 'debit')->get(['amount']);
        return $rows->count() === 1 ? (int) $rows->first()->amount : null;
    }

    public function getSettledAmountAttribute(): int
    {
        $receipts = $this->relationLoaded('payments')
            ? (int) $this->payments->sum('amount') + $this->sharedPaymentAmount()
            : (int) $this->paid_amount;
        return $receipts + $this->account_allocation;
    }

    /**
     * Total amount already allocated to this invoice: registered receipts plus
     * any customer-account allocation. Several existing controllers use
     * this method when calculating invoice collection and webhook totals.
     */
    public function allocatedPaymentTotal(): int
    {
        return (int) $this->settled_amount;
    }

    /** SQL equivalent of allocatedPaymentTotal() for invoice lists and reports.
     * Allocation is not a new receipt; ignore ambiguous and cancelled allocations.
     */
    public static function allocatedPaymentSql(): string
    {
        $shared = InvoicePayment::supportsAllocations()
            ? 'COALESCE((SELECT SUM(pa.amount) FROM invoice_payment_allocations pa WHERE pa.invoice_id = invoices.id), 0)'
            : '0';
        $account = self::accountAllocationSql();
        return "(COALESCE((SELECT SUM(ip.amount) FROM invoice_payments ip
            WHERE ip.invoice_id = invoices.id), 0) + {$shared} + {$account})";
    }

    public static function accountAllocationSql(): string
    {
        $allocation = CustomerLedger::SITE_ACCOUNT_ALLOCATION;
        $shipping = CustomerLedger::SITE_SHIPPING_INVOICED;
        $cancelled = implode("', '", self::cancelledStatuses());
        $customerCredit = self::customerCreditSql();

        return "({$customerCredit} + CASE WHEN COALESCE(invoices.external_order_id, 0) > 0
                AND COALESCE(invoices.customer_id, 0) > 0
                AND COALESCE(invoices.status, '') NOT IN ('{$cancelled}')
                THEN COALESCE((SELECT CASE WHEN COUNT(*) = 1 THEN SUM(cl.amount) ELSE 0 END
                    FROM customer_ledgers cl
                    WHERE cl.reference_type = '{$allocation}'
                    AND cl.reference_id = invoices.external_order_id
                    AND cl.customer_id = invoices.customer_id
                    AND cl.type = 'debit'), 0)
                    + COALESCE((SELECT CASE WHEN COUNT(*) = 1 THEN SUM(cl.amount) ELSE 0 END
                    FROM customer_ledgers cl
                    WHERE cl.reference_type = '{$shipping}'
                    AND cl.reference_id = invoices.external_order_id
                    AND cl.customer_id = invoices.customer_id
                    AND cl.type = 'debit'), 0)
                ELSE 0 END)";
    }

    /** Used by list filters after withAppliedReturns(). Never deduct from the stored sale. */
    public const NET_AFTER_RETURNS_SQL = '(CASE WHEN invoices.total > COALESCE(returns_by_sale.return_credit, 0)
        THEN invoices.total - COALESCE(returns_by_sale.return_credit, 0) ELSE 0 END)';

    public function scopeWithAppliedReturns(Builder $query, ?array $invoiceIds = null): Builder
    {
        if ($query->getQuery()->columns === null) {
            $query->select('invoices.*');
        }

        return $query->leftJoinSub(InvoiceReturnCredit::totals($invoiceIds), 'returns_by_sale',
            'returns_by_sale.returned_invoice_id', '=', 'invoices.id')
            ->selectRaw('COALESCE(returns_by_sale.return_credit, 0) AS applied_return_amount');
    }

    public function getAppliedReturnAmountAttribute($value): int
    {
        if ($value !== null || !$this->exists || !$this->customer_id || $this->isCancelled()) {
            return (int) $value;
        }

        return (int) InvoiceReturnCredit::totals([$this->id])->first()?->return_credit;
    }

    public function getNetReceivableAttribute(): ?int
    {
        $approved = $this->approved_ledger_amount;

        return $approved === null ? null : max(0, $approved - $this->applied_return_amount);
    }

    public function getRemainingAmountAttribute(): int
    {
        return max((int) ($this->net_receivable ?? $this->total) - $this->settled_amount, 0);
    }

}
