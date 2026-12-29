<?php

namespace App\Services;

use App\Models\Invoice;
use App\Models\SellerReassignmentAudit;
use App\Models\User;
use App\Services\Commissions\CommissionReconciliationService;
use App\Services\Finance\SellerSalesDocumentReassignmentService;
use App\Support\SiteInvoiceSeller;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class SalesDocumentSellerReassignmentService
{
    public function __construct(
        private readonly SellerSalesDocumentReassignmentService $commissionDocumentReassignmentService,
        private readonly CommissionReconciliationService $commissionReconciliationService,
    ) {}

    public function reassignInvoiceSeller(
        Invoice $invoice,
        User $newSeller,
        User $actor,
        string $reason,
        bool $syncLinkedPreinvoice = true,
        string $source = 'ui',
        ?string $operationKey = null,
    ): SellerReassignmentResult {
        $reason = trim($reason);
        if ($reason === '') {
            throw ValidationException::withMessages(['reason' => 'دلیل تغییر فروشنده الزامی است.']);
        }

        // seller_reassignment_audits.source is VARCHAR(20). Source values are
        // internal audit identifiers, so normalize them here to keep every
        // caller transaction-safe and prevent SQL 1406 on future UI/command paths.
        $source = $this->normalizeSource($source);

        return DB::transaction(function () use ($invoice, $newSeller, $actor, $reason, $syncLinkedPreinvoice, $source, $operationKey): SellerReassignmentResult {
            $locked = Invoice::query()
                ->with('preinvoiceOrder')
                ->lockForUpdate()
                ->findOrFail($invoice->id);

            // Only cancellation of a documented site transfer can restore the non-login importer.
            $restoreSite = $source === 'transfer_cancel' && (int) $locked->external_order_id > 0
                && $newSeller->id === SiteInvoiceSeller::serviceAccountId() && $locked->siteResponsibility !== null;
            if (! $restoreSite && (! $newSeller->is_active || ! $newSeller->can_access_erp)) {
                throw ValidationException::withMessages(['seller_id' => 'کاربر مقصد باید فعال و مجاز به ERP باشد.']);
            }
            if ($locked->siteResponsibleId() !== null) {
                if ($locked->cancelled_at || $locked->isCancelled() || ! User::activeSellers()->whereKey($newSeller->id)->exists()) {
                    throw ValidationException::withMessages(['seller_id' => 'برای انتقال سفارش معتبر سایت یک فروشندهٔ فعال انتخاب کنید.']);
                }
                $syncLinkedPreinvoice = false;
            }

            $oldSellerId = $locked->effective_seller_id ? (int) $locked->effective_seller_id : null;
            $preinvoiceAlreadyAligned = ! $syncLinkedPreinvoice
                || ! $locked->preinvoiceOrder
                || (int) $locked->preinvoiceOrder->seller_id === (int) $newSeller->id;

            /**
             * IMPORTANT: a same-seller request is not necessarily a real no-op.
             * Legacy/direct seller changes may have updated invoices.seller_id
             * while leaving an old seller commission document holding the
             * invoice through active_invoice_id. Always reconcile that claim
             * before returning.
             */
            if ($oldSellerId === (int) $newSeller->id && $preinvoiceAlreadyAligned) {
                $releasedClaims = $this->commissionDocumentReassignmentService->reconcile(
                    $locked,
                    $newSeller,
                    null,
                );

                return new SellerReassignmentResult(
                    $locked->id,
                    $locked->preinvoice_order_id,
                    $oldSellerId,
                    $newSeller->id,
                    false,
                    $releasedClaims > 0,
                    $releasedClaims,
                );
            }

            $locked->forceFill(['seller_id' => $newSeller->id])->save();

            if ($syncLinkedPreinvoice && $locked->preinvoiceOrder) {
                $locked->preinvoiceOrder()
                    ->lockForUpdate()
                    ->firstOrFail()
                    ->forceFill(['seller_id' => $newSeller->id])
                    ->save();
            }

            $audit = SellerReassignmentAudit::query()->create([
                'invoice_id' => $locked->id,
                'preinvoice_id' => $locked->preinvoice_order_id,
                'old_seller_id' => $oldSellerId,
                'new_seller_id' => $newSeller->id,
                'changed_by' => $actor->id,
                'reason' => $reason,
                'source' => $source,
                'changed_at' => now(),
                'operation_key' => $operationKey,
            ]);

            $releasedClaims = $this->commissionDocumentReassignmentService->reconcile(
                $locked,
                $newSeller,
                $audit,
            );

            // The newer commercial commission engine has its own correction
            // semantics and requires a real reassignment audit. Keep it tied
            // only to a real ownership transition; never fabricate an audit for
            // same-seller legacy repair.
            $this->commissionReconciliationService->reconcileSellerReassignment(
                $locked,
                $newSeller,
                $audit,
            );

            return new SellerReassignmentResult(
                $locked->id,
                $locked->preinvoice_order_id,
                $oldSellerId,
                $newSeller->id,
                true,
                $releasedClaims > 0,
                $releasedClaims,
            );
        });
    }

    /** @return list<SellerReassignmentResult> */
    public function reassignMany(
        array $invoiceIds,
        User $seller,
        User $actor,
        string $reason,
        bool $sync = true,
        string $source = 'bulk',
        ?string $operationKey = null,
    ): array {
        $ids = array_values(array_unique(array_map('intval', $invoiceIds)));
        sort($ids, SORT_NUMERIC);

        if ($ids === [] || count($ids) > 100) {
            throw ValidationException::withMessages(['invoice_ids' => 'بین ۱ تا ۱۰۰ فاکتور انتخاب کنید.']);
        }

        return DB::transaction(function () use ($ids, $seller, $actor, $reason, $sync, $source, $operationKey): array {
            // Lock in deterministic order so overlapping bulk operations are
            // much less likely to deadlock.
            $invoices = Invoice::query()
                ->whereIn('id', $ids)
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            if ($invoices->count() !== count($ids)) {
                throw ValidationException::withMessages(['invoice_ids' => 'حداقل یکی از فاکتورهای انتخاب‌شده معتبر نیست.']);
            }

            return array_map(
                fn (int $id) => $this->reassignInvoiceSeller(
                    $invoices[$id],
                    $seller,
                    $actor,
                    $reason,
                    $sync,
                    $source,
                    $operationKey,
                ),
                $ids,
            );
        });
    }

    private function normalizeSource(string $source): string
    {
        $source = trim($source);
        if ($source === '') {
            return 'ui';
        }

        return mb_substr($source, 0, 20);
    }
}
