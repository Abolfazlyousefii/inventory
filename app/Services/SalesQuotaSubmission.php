<?php

namespace App\Services;

use App\Exceptions\PreinvoiceItemStockException;
use App\Http\Controllers\PreinvoiceController;
use App\Models\{PreinvoiceDraftReservation, PreinvoiceOrder, SalesQuotaApproval, User};
use App\Support\{ActivityLogger, Currency, IranLocations, ReservationSideEffects, SalesDocumentTotals, SalesWorkflow};
use DomainException;
use Illuminate\Validation\ValidationException;

/** Continue a seller's explicit submission only for the exact saved draft they authorized. */
final class SalesQuotaSubmission
{
    public function __construct(
        private readonly SalesLimitGuard $limits,
        private readonly PreinvoiceController $preinvoices,
        private readonly PreinvoiceDraftReservationService $drafts,
        private readonly CustomerSaleAuthorization $customers,
    ) {}

    /** Quota identity alone intentionally ignores the seller's note, prices and other terms. */
    public static function snapshot(PreinvoiceOrder $order, bool $lock = true): string
    {
        $items = $order->items();
        if ($lock) $items->lockForUpdate();
        $order->setRelation('items', $items->get());

        return hash('sha256', json_encode([
            SalesWorkflow::version($order), $order->seller_id, $order->province_id, $order->city_id,
            $order->is_in_person, $order->document_date, $order->draft_token, $order->submission_token,
        ], JSON_THROW_ON_ERROR));
    }

    /** Called inside the final decision transaction. A business failure rolls back only this savepoint. */
    public function submit(SalesQuotaApproval $approval, User $actor): void
    {
        if (!SalesWorkflow::enabled() || !$approval->submit_version || $approval->status !== 'approved') {
            return;
        }

        try {
            ReservationSideEffects::transaction(function () use ($approval, $actor) {
                $seller = User::query()->lockForUpdate()->find($approval->requester_id);
                $rules = $this->limits->lockRules();
                $order = PreinvoiceOrder::query()->lockForUpdate()->find($approval->preinvoice_order_id);
                $decision = SalesQuotaApproval::query()->lockForUpdate()->find($approval->id);
                if (!$order || !$seller || !$decision || $decision->status !== 'approved'
                    || (int) $decision->decided_by !== (int) $actor->id
                    || !$decision->approval_expires_at?->isFuture()
                    || (int) $decision->requester_id !== (int) $seller->id
                    || (int) $decision->preinvoice_order_id !== (int) $order->id
                    || (int) $order->created_by !== (int) $seller->id
                    || $order->status !== PreinvoiceOrder::STATUS_DRAFT || $order->external_order_id
                    || $order->sales_stage !== null || $order->sales_terms || $order->stock_frozen_until
                    || $order->invoice()->lockForUpdate()->exists() || SalesQuotaDocument::proposal($decision) !== null
                    || !hash_equals((string) $decision->submit_version, self::snapshot($order))
                    || !app(SalesQuotaAccess::class)->canRequest($seller)
                    || !app(SalesDocumentAccessService::class)->canSellerEditPreinvoiceItems($order, $seller)) {
                    return;
                }

                if (!$this->completeDraft($order) || !$this->unreservedDraft($order)) {
                    return;
                }
                $this->preinvoices->assertDraftItemsSellableForSubmission($order->items->map(fn ($item) => [
                    'id' => $item->product_id, 'variety_id' => $item->variant_id, 'price' => $item->price,
                ])->all());
                $this->customers->bind($order, $seller, null);
                if ($order->draft_token) {
                    $this->drafts->releaseTokenReservations($order->draft_token, $seller->id, 'submitted_to_manager',
                        'رزرو موقت با درخواست فروشنده پس از تأیید سهمیه آزاد شد.', $actor->id);
                }

                // This checks all independent limits as well. A rule change must never let a
                // different approval, or an order no longer requiring one, proceed automatically.
                if (!$this->limits->check($order, $rules) || $decision->refresh()->status !== 'consumed') {
                    throw ValidationException::withMessages(['sales_quota' => 'مجوز سهمیه برای این سند مصرف نشد.']);
                }
                $expires = now()->addHours(24);
                $this->preinvoices->syncPreinvoiceReservations($order, false, ['expires_at' => $expires]);
                $this->queueForManager($order, $seller, $actor, $decision, $expires);
            }, 1);
        } catch (ValidationException|PreinvoiceItemStockException|DomainException $error) {
            ActivityLogger::logForActor($actor->id, 'sales_quota_submission_deferred', $approval,
                'سهمیه تأیید شد. پیش‌نویس برای بررسی و ارسال دستی فروشنده باقی ماند.', [
                    'order_id' => $approval->preinvoice_order_id,
                    'fields' => $error instanceof ValidationException ? array_keys($error->errors()) : [class_basename($error)],
                ]);
        }
    }

    private function completeDraft(PreinvoiceOrder $order): bool
    {
        $note = trim((string) $order->payment_terms_note);
        if ($order->items->isEmpty() || $note === '' || mb_strlen($note) > 2000
            || blank($order->customer_name) || blank($order->customer_mobile)
            || mb_strlen($order->customer_name) > 255 || mb_strlen($order->customer_mobile) > 20
            || mb_strlen((string) $order->customer_address) > 1000 || mb_strlen((string) $order->description) > 2000
            || !$order->customer()->lockForUpdate()->first()?->is_active
            || ($order->province_id && !IranLocations::provinceExists($order->province_id))
            || !IranLocations::cityBelongsToProvince($order->province_id, $order->city_id)
            || ($order->shipping_id && !$order->shippingMethod()->lockForUpdate()->exists())
            || $order->shipping_price || $order->discount_amount || $order->product_discount_amount
            || $order->invoice_discount_amount || (float) $order->invoice_discount_value !== 0.0
            || !empty($order->discount_breakdown['groups'])
            || app(InventoryCountFreezeService::class)->salesWarning($order->items->pluck('product_id')->all())) {
            return false;
        }

        foreach ($order->items as $item) {
            if ($item->quantity < 1 || $item->price < 1 || $item->line_discount_amount
                || $item->line_total !== SalesDocumentTotals::lineSubtotal($item)) {
                return false;
            }
        }

        return $order->total_price === SalesDocumentTotals::fromDocument($order)['grand_total'];
    }

    private function unreservedDraft(PreinvoiceOrder $order): bool
    {
        if (PreinvoiceDraftReservation::query()->where('preinvoice_order_id', $order->id)
            ->whereNull('released_at')->whereNull('release_reason')->lockForUpdate()->exists()) {
            return false;
        }

        // A shared token could release the seller's other cart. Protect the token from
        // late browser sync requests by recording it on successful submission below.
        return !$order->draft_token || !PreinvoiceOrder::query()->where('created_by', $order->created_by)
            ->where('id', '!=', $order->id)->where(fn ($query) => $query
                ->where('draft_token', $order->draft_token)->orWhere('submission_token', $order->draft_token))
            ->lockForUpdate()->exists();
    }

    private function queueForManager(PreinvoiceOrder $order, User $seller, User $actor, SalesQuotaApproval $decision,
        \Carbon\CarbonInterface $expires): void
    {
        $note = $order->payment_terms_note;
        $order->forceFill([
            'status' => PreinvoiceOrder::STATUS_PENDING_FINANCE, 'sales_stage' => 'manager', 'sales_terms' => null,
            'is_auto_draft' => false, 'auto_saved_at' => null, 'payment_terms_note' => null,
            'warehouse_review_note' => null, 'warehouse_reject_reason' => null,
            'warehouse_reviewed_by' => null, 'warehouse_reviewed_at' => null,
            'stock_frozen_until' => $expires, 'stock_released_at' => null,
            'submission_token' => $order->submission_token ?: $order->draft_token,
        ]);
        SalesWorkflow::record($order, $actor, 'ارسال خودکار به مدیر فروش پس از تأیید سهمیه', $note,
            'به درخواست '.$seller->name.'، '.$order->items->sum('quantity').' عدد، مبلغ '.Currency::formatRialNumber($order->total_price).' ریال');
        $order->save();
        $this->customers->bind($order, $seller, null);

        $reason = 'پیش‌فاکتور به درخواست فروشنده پس از تأیید سهمیه به‌صورت خودکار برای مدیر فروش ارسال شد.';
        $items = $order->items->map(fn ($item) => $item->only([
            'product_id', 'variant_id', 'source_warehouse_id', 'quantity', 'price',
        ]) + ['item_id' => $item->id])->all();
        $order->reviews()->create([
            'user_id' => $actor->id, 'action' => 'seller_submitted_to_manager', 'reason' => $reason,
            'before_items' => $items, 'after_items' => $items,
        ]);
        ActivityLogger::logForActor($actor->id, 'preinvoice_submitted', $order, $reason, [
            'old_status' => PreinvoiceOrder::STATUS_DRAFT, 'new_status' => $order->status,
            'requester_id' => $seller->id, 'quota_approval_id' => $decision->id, 'automatic' => true,
        ]);
    }
}
