<?php

namespace App\Services\SalesWorkflow;

use App\Models\{City, Invoice, Province, ShippingMethod};
use App\Services\WarehouseCollectionService;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

final class DispatchGuard
{
    public function __construct(
        private readonly WarehouseCollectionService $warehouse,
        private readonly DispatchFreight $freight,
        private readonly DispatchReview $review,
        private readonly SaleDiscrepancy $discrepancy,
    ) {}

    public function methods(bool $lock = false): Collection
    {
        return ShippingMethod::query()->orderBy('id')->when($lock, fn ($q) => $q->sharedLock())
            ->get(['id', 'name', 'price', 'dispatch_type']);
    }

    /** Include the last transition, even if a round trip changed neither the amount nor the second. */
    public function version(Invoice $invoice, ?Collection $methods = null): string
    {
        return hash('sha256', json_encode([
            'dispatch-collect-debit-v1', // Require a fresh preview under the current billing policy.
            $this->warehouse->collectionVersion($invoice),
            $invoice->only(['customer_name','customer_mobile','customer_address','collection_note','collected_at','collected_by']),
            $invoice->customer?->only(['mobile','address','province_id','city_id','city']),
            $invoice->preinvoiceOrder?->only(['sales_stage','sales_terms','province_id','city_id']),
            ($methods ?? $this->methods())->sortBy('id')->values()->map->only(['id','name','price','dispatch_type']),
        ], JSON_THROW_ON_ERROR));
    }

    public function verify(Invoice $invoice, mixed $version): Collection
    {
        $invoice->setRelation('preinvoiceOrder', $invoice->preinvoiceOrder()->lockForUpdate()->first());
        $invoice->setRelation('items', $invoice->items()->orderBy('id')->lockForUpdate()->get());
        $invoice->setRelation('customer', $invoice->customer()->sharedLock()->first());
        $methods = $this->methods(true);
        if (!is_string($version) || !hash_equals($this->version($invoice, $methods), $version)) {
            throw ValidationException::withMessages([
                'version' => 'فاکتور، نشانی یا روش‌های ارسال تغییر کرده‌اند. اطلاعات تازه را دوباره بررسی کنید.',
            ]);
        }
        return $methods;
    }

    public function destination(Invoice $invoice): array
    {
        $destination = $invoice->display_customer_address;
        $addressSource = filled($invoice->customer_address) ? 'invoice' : (filled($destination) ? 'profile' : 'missing');
        $source = $addressSource === 'invoice' ? $invoice->preinvoiceOrder : $invoice->customer;
        $province = $source?->province_id ? Province::whereKey($source->province_id)->value('name') : null;
        $city = $source?->city_id ? City::whereKey($source->city_id)->value('name') : null;
        $parts = collect([$province, $city ?: $source?->getRawOriginal('city')])->filter()->unique();
        $location = $parts->implode('، ');
        // The text the dispatcher approves is the complete, printable destination.
        if ($destination !== '' && $location !== '') {
            $prefix = $parts->reject(fn ($part) => str_contains($destination, $part))->implode('، ');
            if ($prefix !== '') $destination = $prefix.'، '.$destination;
            $location = '';
        }
        return compact('destination', 'addressSource', 'location');
    }

    /** Preview is advisory. The final transaction checks the original documents under lock. */
    public function warnings(Invoice $invoice): array
    {
        $dispatchWarning = null;
        $canReferPayment = false;
        if ($invoice->hasApprovedSalesTerms()) {
            try {
                $this->discrepancy->assertApprovedDocument($invoice);
                $this->freight->check($invoice);
                $canReferPayment = true;
                $this->review->assertReceipts($invoice, false);
            } catch (ValidationException $e) {
                if (isset($e->errors()['deferred_receipts'])) {
                    $dispatchWarning = 'منتظر تکمیل دریافت‌ها';
                    $canReferPayment = false;
                } else {
                    $dispatchWarning = $canReferPayment
                        ? 'دریافت‌های این فاکتور نیاز به بررسی مالی دارند. از بخش ارجاع، فاکتور را به مالی برگردانید.'
                        : 'اصل سند با تأیید مالی تطابق ندارد. ارسال متوقف است. شمارهٔ فاکتور را برای بررسی سند به واحد مالی اعلام کنید.';
                }
            }
        }
        // A legacy order may allow company-paid delivery but not another customer charge.
        $collectWarning = null;
        if (! $dispatchWarning && ! $invoice->usesDispatchFreight()) {
            try {
                $this->freight->check($invoice, charging: true);
            } catch (ValidationException $e) {
                $collectWarning = $e->errors()['shipping_cost'][0];
            }
        }
        return compact('dispatchWarning', 'canReferPayment', 'collectWarning');
    }
}
