<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Schema;
use LogicException;

/** Snapshot of the initial follow-up owner. Sales ownership stays on the invoice. */
final class SiteInvoiceResponsibility extends Model
{
    public const UPDATED_AT = null;

    protected $primaryKey = 'invoice_id';
    public $incrementing = false;
    protected $fillable = ['invoice_id', 'user_id'];
    protected $casts = ['invoice_id' => 'integer', 'user_id' => 'integer'];

    protected static function booted(): void
    {
        static::updating(static function (): void {
            throw new LogicException('The initial website invoice responsibility cannot be changed.');
        });
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public static function assignDefault(Invoice $invoice): ?self
    {
        $configured = config('services.site_orders.responsible_user_id');
        if (! is_int($configured) && ! is_string($configured)) {
            return null;
        }
        $userId = filter_var($configured, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($userId === false || ! $invoice->exists || (int) $invoice->external_order_id <= 0
            || ! $invoice->seller_id || $invoice->cancelled_at || $invoice->isCancelled() || ! $invoice->isUnassignedSiteSale()) {
            return null;
        }

        if (! Schema::hasTable((new self)->getTable())
            || ! User::query()->activeErpUsers()->whereKey($userId)->exists()) {
            return null;
        }

        $link = self::query()->firstOrCreate(['invoice_id' => $invoice->getKey()], ['user_id' => $userId]);
        $invoice->setRelation('siteResponsibility', $link);

        return $link;
    }
}
