<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class PreinvoiceOrder extends Model
{
    use HasFactory;

    protected static function booted(): void
    {
        static::creating(function (self $order): void {
            if (! $order->document_date) {
                $order->document_date = $order->created_at ?? now();
            }
        });
    }

    public function getDisplayDocumentDateAttribute()
    {
        return $this->document_date ?? $this->created_at;
    }

    public const STATUS_DRAFT = 'draft';

    public const DRAFT_RETENTION_HOURS = 24;

    public const STATUS_TRUE_DRAFT = 'draft';

    public const STATUS_RESERVED_WAITING_WAREHOUSE = 'reserved_waiting_warehouse';

    public const STATUS_WAREHOUSE_REVIEWING = 'warehouse_reviewing';

    public const STATUS_WAREHOUSE_APPROVED_WAITING_FINANCE = 'warehouse_approved_waiting_finance';

    public const STATUS_FINANCE_REVIEWING = 'finance_reviewing';

    public const STATUS_PENDING_FINANCE = 'pending_finance';

    public const STATUS_RETURNED_TO_SALES = 'returned_to_sales';

    public const STATUS_RESERVATION_EXPIRED = 'reservation_expired';

    public const STATUS_CONVERTED_TO_INVOICE = 'converted_to_invoice';

    public const STATUS_CANCELLED_BY_WAREHOUSE = 'cancelled_by_warehouse';

    public const STATUS_CANCELLED_BY_FINANCE = 'cancelled_by_finance';

    public const STATUS_RETURNED_TO_WAREHOUSE = 'returned_to_warehouse';

    protected $fillable = [
        'uuid',
        'external_order_id',
        'created_by',
        'seller_id',
        'document_date',
        'status',
        'customer_id', // <-- این فیلد اضافه شد تا باگ ذخیره نشدن مشتری رفع شود
        'is_in_person',
        'customer_name',
        'customer_mobile',
        'customer_address',
        'description',
        'payment_terms_note',
        'province_id',
        'city_id',
        'shipping_id',
        'shipping_price',
        'discount_amount',
        'discount_breakdown',
        'invoice_discount_type',
        'invoice_discount_value',
        'invoice_discount_amount',
        'product_discount_amount',
        'discount_allocation_mode',
        'total_price',
        'warehouse_review_note',
        'warehouse_reject_reason',
        'warehouse_reviewed_by',
        'warehouse_reviewed_at',
        'stock_frozen_until',
        'stock_released_at',
        'auto_saved_at',
        'is_auto_draft',
        'draft_token',
        'submission_token',
        'items_updated_at',
        'items_updated_by',
    ];

    protected $casts = [
        'sales_history' => 'array',
        'sales_terms' => 'array',
        'customer_id' => 'integer',
        'is_in_person' => 'boolean',
        'external_order_id' => 'integer',
        'province_id' => 'integer',
        'city_id' => 'integer',
        'payment_terms_note' => 'string',
        'shipping_id' => 'integer',
        'shipping_price' => 'integer',
        'discount_amount' => 'integer',
        'discount_breakdown' => 'array',
        'invoice_discount_value' => 'decimal:2',
        'invoice_discount_amount' => 'integer',
        'product_discount_amount' => 'integer',
        'total_price' => 'integer',
        'warehouse_reviewed_by' => 'integer',
        'warehouse_reviewed_at' => 'datetime',
        'stock_frozen_until' => 'datetime',
        'stock_released_at' => 'datetime',
        'auto_saved_at' => 'datetime',
        'is_auto_draft' => 'boolean',
        'draft_token' => 'string',
        'submission_token' => 'string',
        'items_updated_at' => 'datetime',
        'items_updated_by' => 'integer',
        'document_date' => 'datetime',
    ];

    public function items()
    {
        return $this->hasMany(PreinvoiceOrderItem::class)->orderBy('sort_order')->orderBy('id');
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function seller()
    {
        return $this->belongsTo(User::class, 'seller_id');
    }

    public function warehouseReviewer()
    {
        return $this->belongsTo(User::class, 'warehouse_reviewed_by');
    }

    public function shippingMethod()
    {
        return $this->belongsTo(ShippingMethod::class, 'shipping_id');
    }

    public function customer()
    {
        return $this->belongsTo(Customer::class);
    }

    public function reviews()
    {
        return $this->hasMany(PreinvoiceOrderReview::class);
    }

    public function invoice()
    {
        return $this->hasOne(Invoice::class, 'preinvoice_order_id');
    }

    public function scopeAwaitingSalesReview(Builder $query, string $stage): Builder
    {
        return $query->where('status', self::STATUS_PENDING_FINANCE)
            ->where('sales_stage', $stage)
            ->whereNull('stock_released_at')
            ->where('stock_frozen_until', '>', now())
            ->whereDoesntHave('invoice');
    }

    public function scopeCreatedBySeller(Builder $query, int $sellerId): Builder
    {
        // seller_id is set when the creator is a designated seller; fall back to
        // created_by so records created by non-seller users (seller_id IS NULL)
        // still appear in their own drafts list.
        return $query->where(function (Builder $q) use ($sellerId): void {
            $q->where('seller_id', $sellerId)
                ->orWhere(fn (Builder $q2) => $q2->whereNull('seller_id')->where('created_by', $sellerId));
        });
    }

    public function scopeVisibleTo(Builder $query, User $user): Builder
    {
        return $user->hasAnyRole(\App\Support\PermissionCatalog::administratorRoles())
            ? $query
            : $query->where(function (Builder $q) use ($user): void {
                $q->where('seller_id', $user->id)
                    ->orWhere(fn (Builder $q2) => $q2->whereNull('seller_id')->where('created_by', $user->id));
            });
    }

    public function scopeWithoutTemporaryAutosaves(Builder $query): Builder
    {
        return $query->where(function (Builder $query): void {
            $query->where('is_auto_draft', false)
                ->orWhereNull('is_auto_draft')
                // Legacy submissions may retain the autosave flag. Only actual
                // drafts are temporary; subsequent workflow states remain visible.
                ->orWhere('status', '<>', self::STATUS_DRAFT);
        });
    }

    public function warehouseReviewSnapshots()
    {
        return $this->hasMany(WarehouseReviewSnapshot::class);
    }

    public function warehouseReviewLogs()
    {
        return $this->hasMany(WarehouseReviewLog::class);
    }

    public function warehouseReviewItemLogs()
    {
        return $this->hasMany(WarehouseReviewItemLog::class);
    }

    public function activityLogs()
    {
        return $this->morphMany(ActivityLog::class, 'subject')->latest('occurred_at');
    }

    public static function statusLabels(): array
    {
        return [
            self::STATUS_DRAFT => 'پیش‌نویس',
            self::STATUS_RESERVED_WAITING_WAREHOUSE => 'رزرو شده و در انتظار تایید انبار',
            self::STATUS_WAREHOUSE_REVIEWING => 'در حال بررسی توسط انبار',
            self::STATUS_WAREHOUSE_APPROVED_WAITING_FINANCE => 'تایید انبار و در انتظار مالی',
            self::STATUS_FINANCE_REVIEWING => 'در حال بررسی توسط مالی',
            self::STATUS_PENDING_FINANCE => 'در انتظار تایید مالی',
            self::STATUS_RETURNED_TO_SALES => 'ارجاع‌شده به فروشنده',
            self::STATUS_RESERVATION_EXPIRED => 'رزرو منقضی‌شده',
            self::STATUS_CONVERTED_TO_INVOICE => 'تبدیل‌شده به فاکتور',
            self::STATUS_CANCELLED_BY_WAREHOUSE => 'لغوشده توسط انبار',
            self::STATUS_CANCELLED_BY_FINANCE => 'لغوشده توسط مالی',
            self::STATUS_RETURNED_TO_WAREHOUSE => 'برگشت‌خورده از مالی به انبار',
        ];
    }

    public static function reservationHoldingStatuses(): array
    {
        return [
            self::STATUS_RESERVED_WAITING_WAREHOUSE,
            self::STATUS_WAREHOUSE_REVIEWING,
            self::STATUS_WAREHOUSE_APPROVED_WAITING_FINANCE,
            self::STATUS_FINANCE_REVIEWING,
            self::STATUS_PENDING_FINANCE,
            self::STATUS_RETURNED_TO_WAREHOUSE,
        ];
    }

    public function getStatusLabelAttribute(): string
    {
        if ($this->status === self::STATUS_CANCELLED_BY_FINANCE && $this->sales_stage === 'cancelled') {
            return 'لغو به درخواست مشتری';
        }
        if ($this->status === self::STATUS_PENDING_FINANCE && $this->sales_stage) {
            return match ($this->sales_stage) {
                'manager' => 'در انتظار مدیر فروش',
                'returned' => 'برگشت به ثبت‌کننده',
                default => 'در انتظار تأیید مالی',
            };
        }
        return self::statusLabels()[$this->status] ?? $this->status;
    }
}
