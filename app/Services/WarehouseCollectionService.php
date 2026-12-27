<?php

namespace App\Services;

use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\ProductVariant;
use App\Models\WarehouseStock;
use App\Models\User;
use App\Support\SalesDocumentTotals;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;

class WarehouseCollectionService
{
    public function __construct(
        private readonly SalesHavalehHistoryService $historyService,
        private readonly CustomerLedgerService $customerLedgerService,
        private readonly WarehouseInboundService $warehouseInbound,
        private readonly InvoiceSalesQuota $quota,
    ) {}

    public function receiveInvoice(Invoice $invoice, User $user): Invoice
    {
        return DB::transaction(function () use ($invoice, $user) {
            $invoice = Invoice::query()->whereKey($invoice->id)->lockForUpdate()->firstOrFail();
            app(InventoryCountFreezeService::class)->assertInvoice($invoice);
            $invoice->assertNotCancelled();
            $invoice->assertStockDeducted();

            if ($invoice->status === Invoice::STATUS_PENDING_WAREHOUSE_APPROVAL) {
                throw ValidationException::withMessages(['status' => 'این فاکتور مربوط به روند قدیمی است و از صف جمع‌آوری جدید قابل دریافت نیست.']);
            }
            if ($invoice->status === Invoice::STATUS_PENDING_FINANCE_REAPPROVAL && $invoice->hasApprovedSalesTerms()) {
                throw ValidationException::withMessages(['status' => 'این فاکتور در انتظار تطبیق مجدد مالی است و امکان دریافت آن در انبار وجود ندارد.']);
            }

            $this->assertStatus($invoice, [Invoice::STATUS_PENDING_COLLECTION]);
            return $this->mark($invoice, Invoice::STATUS_WAREHOUSE_RECEIVED, [
                'warehouse_received_at' => now(),
                'warehouse_received_by' => $user->id,
            ], 'warehouse_received', $user->id, 'فاکتور توسط انبار دریافت شد.');
        });
    }

    public function startCollection(Invoice $invoice, User $user): Invoice
    {
        return DB::transaction(function () use ($invoice, $user) {
            $invoice = Invoice::query()->whereKey($invoice->id)->lockForUpdate()->firstOrFail();
            app(InventoryCountFreezeService::class)->assertInvoice($invoice);
            $invoice->assertNotCancelled();
            $invoice->assertStockDeducted();
            $this->assertStatus($invoice, [Invoice::STATUS_PENDING_COLLECTION, Invoice::STATUS_WAREHOUSE_RECEIVED]);
            return $this->mark($invoice, Invoice::STATUS_COLLECTING, [
                'collection_started_at' => now(),
                'collection_started_by' => $user->id,
            ], 'collection_started', $user->id, 'جمع‌آوری فاکتور شروع شد.');
        });
    }

    public function collectionVersion(Invoice $invoice): string
    {
        // A finance round-trip can return to collecting in the same second with unchanged quantities.
        $lastTransition = $invoice->histories()->where('field_name', 'status')->reorder()->max('id');

        return hash('sha256', json_encode([
            $lastTransition,
            $invoice->only([
                'id', 'status', 'customer_id', 'preinvoice_order_id', 'collection_started_at',
                'collection_started_by', 'items_updated_at', 'total', 'invoice_discount_amount',
                'sales_increase', 'shipping_price', 'shipping_cost',
            ]),
            $invoice->items->sortBy('id')->values()->map->only([
                'id', 'product_id', 'variant_id', 'source_warehouse_id', 'quantity', 'price',
                'line_discount_amount', 'line_total', 'bundle_components_snapshot',
            ]),
        ], JSON_THROW_ON_ERROR));
    }

    /** @param array<int, int> $quantities Actual counts keyed by invoice item id, including split warehouse rows. */
    public function finishVerified(Invoice $invoice, User $user, string $version, array $quantities, ?string $note = null): Invoice
    {
        return DB::transaction(function () use ($invoice, $user, $version, $quantities, $note) {
            $invoice = Invoice::query()->whereKey($invoice->id)->lockForUpdate()->firstOrFail();
            if ($invoice->status !== Invoice::STATUS_COLLECTING || $invoice->shipped_at || $invoice->cancelled_at) {
                throw ValidationException::withMessages([
                    'status' => 'فقط فاکتور در حال جمع‌آوری قابل تأیید است. وضعیت فعلی را در صف بررسی کنید.',
                ]);
            }
            $invoice->assertStockDeducted();
            $invoice->setRelation('items', $invoice->items()->lockForUpdate()->get());
            if (! hash_equals($this->collectionVersion($invoice), $version)) {
                throw ValidationException::withMessages([
                    'version' => 'فاکتور تغییر کرده است. صفحه را تازه کنید و اقلام را دوباره بررسی کنید.',
                ]);
            }
            if ($invoice->items->isEmpty() || $invoice->items->count() !== count($quantities)) {
                throw ValidationException::withMessages(['quantities_json' => 'همهٔ ردیف‌های فاکتور را بررسی کنید.']);
            }
            foreach ($invoice->items as $item) {
                if ((int) $item->quantity < 1 || ($quantities[$item->id] ?? null) !== (int) $item->quantity) {
                    throw ValidationException::withMessages([
                        'quantities_json' => 'تعداد جمع‌آوری‌شده با فاکتور یکسان نیست. مغایرت را ثبت کنید.',
                    ]);
                }
            }
            app(InventoryCountFreezeService::class)->assertInvoice($invoice);

            return $this->mark($invoice, Invoice::STATUS_READY_TO_SHIP, [
                'collected_at' => now(),
                'collected_by' => $user->id,
                'collection_note' => $note,
            ], 'collection_completed_without_changes', $user->id, $note ?: 'جمع‌آوری فاکتور نهایی شد و به صف ارسال بار منتقل شد.');
        }, 3);
    }

    /** Trusted internal callers only. Web requests must submit the counts and version they reviewed. */
    public function completeWithoutChanges(Invoice $invoice, User $user, ?string $note = null): Invoice
    {
        $current = Invoice::query()->with('items')->findOrFail($invoice->id);

        return $this->finishVerified(
            $current, $user, $this->collectionVersion($current),
            $current->items->pluck('quantity', 'id')->map(fn ($quantity) => (int) $quantity)->all(), $note
        );
    }

    public function completeCollection(Invoice $invoice, User $user, ?string $note = null): Invoice
    {
        return $this->completeWithoutChanges($invoice, $user, $note);
    }

    public function updateCollectedItems(Invoice $invoice, array $items, User $user, ?string $note = null, bool $canEditPrices = false, ?string $reason = null, ?string $openedAt = null): Invoice
    {
        $webhookPayload = null;

        $updatedInvoice = DB::transaction(function () use ($invoice, $items, $user, $note, $canEditPrices, $reason, $openedAt, &$webhookPayload) {
            $rule = $this->quota->lockRule();
            app(InventoryCountFreezeService::class)->assertInvoice($invoice);
            $invoice = Invoice::query()->with(['payments'])->whereKey($invoice->id)->lockForUpdate()->firstOrFail();
            $invoice->assertNotCancelled();
            $invoice->assertStockDeducted();
            $this->assertLegacyItemChangesAllowed($invoice);
            $lockedItems = InvoiceItem::query()->with(['product', 'variant'])->where('invoice_id', $invoice->id)->orderBy('id')->lockForUpdate()->get();
            $invoice->setRelation('items', $lockedItems);
            $this->assertStatus($invoice, [
                Invoice::STATUS_WAREHOUSE_RECEIVED,
                Invoice::STATUS_COLLECTING,
                Invoice::STATUS_READY_TO_SHIP,
                Invoice::STATUS_PENDING_FINANCE_REAPPROVAL,
            ]);

            $currentStamp = optional($invoice->items_updated_at ?: $invoice->updated_at)->toJSON();
            if ($openedAt && $currentStamp && Carbon::parse($openedAt)->ne(Carbon::parse($currentStamp))) {
                throw ValidationException::withMessages(['opened_at' => 'این فاکتور توسط کاربر دیگری تغییر کرده است. صفحه را مجدداً بارگذاری و تغییرات را بررسی کنید.']);
            }

            $oldTotal = (int) $invoice->total;
            $oldByVariant = $invoice->items->groupBy(fn($item) => $item->variant_id.':'.((int)($item->source_warehouse_id ?? 0)))->map(fn ($rows) => (int) $rows->sum('quantity'));
            $existingById = $invoice->items->keyBy('id');
            $normalized = [];
            $revisionRows = [];

            foreach ($items as $row) {
                $deleteRequested = filter_var($row['_delete'] ?? false, FILTER_VALIDATE_BOOLEAN);
                $qty = $deleteRequested ? 0 : (int) $row['quantity'];
                $itemId = (int) ($row['invoice_item_id'] ?? $row['id'] ?? 0);
                $existing = $itemId > 0 ? $existingById->get($itemId) : null;
                if (! $existing && $qty <= 0) {
                    continue;
                }
                if ($itemId > 0 && ! $existing) {
                    throw ValidationException::withMessages(['items' => 'آیتم انتخاب‌شده متعلق به این فاکتور نیست.']);
                }
                if ($existing && $qty <= 0) {
                    continue;
                }

                $variantId = $existing ? (int) $existing->variant_id : (int) $row['variant_id'];
                $productId = $existing ? (int) $existing->product_id : (int) $row['product_id'];
                $variant = ProductVariant::query()->with('product')->whereKey($variantId)->where('product_id', $productId)->lockForUpdate()->first();
                if (! $variant) {
                    throw ValidationException::withMessages(['items' => 'تنوع انتخاب‌شده برای محصول معتبر نیست.']);
                }
                if (! $existing && ! $variant->is_active) {
                    throw ValidationException::withMessages(['items' => 'تنوع کالای انتخاب‌شده فعال نیست.']);
                }

                $requestedPrice = array_key_exists('price', $row) ? (int) $row['price'] : null;
                $requestedDiscount = array_key_exists('line_discount_amount', $row) ? (int) $row['line_discount_amount'] : null;
                if (! $canEditPrices && $existing && (($requestedPrice !== null && $requestedPrice !== (int) $existing->price) || ($requestedDiscount !== null && $requestedDiscount !== (int) ($existing->line_discount_amount ?? 0)))) {
                    throw ValidationException::withMessages(['price' => 'شما مجاز به تغییر قیمت یا تخفیف فاکتور نیستید.']);
                }
                if (! $canEditPrices && ! $existing && (($requestedPrice !== null && $requestedPrice !== (int) $variant->sell_price) || ($requestedDiscount !== null && $requestedDiscount !== 0))) {
                    throw ValidationException::withMessages(['price' => 'شما مجاز به تغییر قیمت یا تخفیف فاکتور نیستید.']);
                }

                $price = $canEditPrices && $requestedPrice !== null ? $requestedPrice : ($existing ? (int) $existing->price : (int) $variant->sell_price);
                $discount = $canEditPrices && $requestedDiscount !== null ? $requestedDiscount : ($existing ? (int) ($existing->line_discount_amount ?? 0) : 0);
                if ($existing && $qty !== (int) $existing->quantity && (! $canEditPrices || $requestedDiscount === null)) {
                    $discount = SalesDocumentTotals::proportionalLineDiscount(
                        (int) $existing->quantity,
                        (int) ($existing->line_discount_amount ?? 0),
                        $qty,
                        $price,
                    );
                }
                if ($qty > 0 && $price <= 0) {
                    throw ValidationException::withMessages(['price' => 'قیمت واحد باید بزرگ‌تر از صفر باشد.']);
                }
                if ($discount < 0 || $discount > ($qty * $price)) {
                    throw ValidationException::withMessages(['line_discount_amount' => 'تخفیف ردیف معتبر نیست.']);
                }

                $stockKey = $variantId.':'.((int)($existing?->source_warehouse_id ?? 0));
                $normalized[] = compact('stockKey', 'itemId', 'existing', 'variant', 'variantId', 'productId', 'qty', 'price', 'discount');
            }

            if (collect($normalized)->sum('qty') <= 0) {
                throw ValidationException::withMessages(['items' => 'فاکتور باید حداقل یک قلم کالا داشته باشد.']);
            }

            $pendingInboundLines = $this->inboundLinesForReducedItems(
                $invoice->items,
                $normalized,
                $reason ?: 'invoice_correction'
            );

            $newByVariant = collect($normalized)->groupBy('stockKey')->map(fn ($rows) => (int) collect($rows)->sum('qty'));
            $this->quota->check($rule, $invoice, $oldByVariant, $newByVariant);
            $variantIds = $oldByVariant->keys()->merge($newByVariant->keys())->unique()->values();

            foreach ($variantIds as $variantId) {
                $delta = (int) ($newByVariant[$variantId] ?? 0) - (int) ($oldByVariant[$variantId] ?? 0);
                if ($delta <= 0) {
                    continue;
                }
                $variant = ProductVariant::query()->whereKey((int) $variantId)->lockForUpdate()->firstOrFail();
                $available = $this->sourceAvailableStockForUpdate($invoice, (int) $variant->product_id, (int) $variantId, (string)$variantId);
                if ($available < $delta) {
                    $variant = ProductVariant::query()->with('product')->findOrFail((int) $variantId);
                    $name = trim(($variant->product?->name ?? 'کالا') . ' / ' . ($variant->variant_name ?: $variant->variety_name ?: ('#' . $variant->id)));
                    throw ValidationException::withMessages(['items' => "موجودی کافی برای {$name} وجود ندارد. موجودی قابل فروش: {$available}، تعداد اضافه‌شده: {$delta}"]);
                }
            }

            foreach ($variantIds as $variantId) {
                $delta = (int) ($newByVariant[$variantId] ?? 0) - (int) ($oldByVariant[$variantId] ?? 0);
                if ($delta <= 0) { continue; }
                $variant = ProductVariant::query()->whereKey((int) $variantId)->lockForUpdate()->firstOrFail();
                WarehouseStockService::change($this->sourceWarehouseForVariant($invoice, $variantId), (int) $variant->product_id, -$delta, (int) $variant->id);
            }

            $seen = [];
            foreach ($normalized as $row) {
                $existing = $row['existing'];
                $old = $existing ? [
                    'quantity' => (int) $existing->quantity,
                    'price' => (int) $existing->price,
                    'discount' => (int) ($existing->line_discount_amount ?? 0),
                    'line_total' => (int) $existing->line_total,
                ] : null;

                if ($existing) {
                    $seen[] = (int) $existing->id;
                    $existing->update(['quantity' => (int) $row['qty'], 'price' => (int) $row['price'], 'line_discount_amount' => (int) $row['discount'], 'line_total' => max(((int) $row['qty'] * (int) $row['price']) - (int) $row['discount'], 0)]);
                    $changed = $old['quantity'] !== (int) $row['qty'] || $old['price'] !== (int) $row['price'] || $old['discount'] !== (int) $row['discount'];
                    if ($changed) {
                        $revisionRows[] = $this->revisionItemPayload($existing->fresh(['product','variant']), $old, 'multiple_changes');
                    }
                    continue;
                }

                $created = InvoiceItem::query()->create(['invoice_id' => $invoice->id, 'product_id' => $row['productId'], 'variant_id' => $row['variantId'], 'quantity' => (int) $row['qty'], 'price' => (int) $row['price'], 'line_discount_amount' => (int) $row['discount'], 'line_total' => max(((int) $row['qty'] * (int) $row['price']) - (int) $row['discount'], 0)]);
                $seen[] = (int) $created->id;
                $revisionRows[] = $this->revisionItemPayload($created->fresh(['product','variant']), null, 'added');
            }

            foreach ($invoice->items as $item) {
                if (! in_array((int) $item->id, $seen, true)) {
                    $revisionRows[] = $this->revisionItemPayload($item, ['quantity' => (int) $item->quantity, 'price' => (int) $item->price, 'discount' => (int) ($item->line_discount_amount ?? 0), 'line_total' => (int) $item->line_total], 'removed', true);
                    $item->delete();
                }
            }

            $invoice->refresh()->load('items');
            $documentDiscount = (int) ($invoice->invoice_discount_amount ?? 0);
            if ($documentDiscount <= 0 && (int) ($invoice->product_discount_amount ?? 0) <= 0) {
                $documentDiscount = max((int) ($invoice->discount_amount ?? 0) - (int) $invoice->items->sum(fn (InvoiceItem $item) => SalesDocumentTotals::lineDiscount($item)), 0);
            }
            $totals = SalesDocumentTotals::fromDocument($invoice);
            $subtotal = (int) $totals['subtotal_before_discount'];
            $discount = (int) $totals['total_discount'];
            $total = (int) $totals['grand_total'];
            // Overpayment is valid here.
            // If warehouse changes reduce the invoice below the already-paid amount,
            // keep existing payments unchanged. The debit is synced to the new total,
            // so the difference naturally remains as customer credit.

            $oldStatus = (string) $invoice->status;
            $invoice->update(['subtotal' => $subtotal, 'product_discount_amount' => (int) $totals['items_discount'], 'invoice_discount_amount' => (int) $totals['invoice_discount'], 'discount_amount' => $discount, 'discount_breakdown' => SalesDocumentTotals::canonicalBreakdown($invoice, $totals), 'total' => $total, 'status' => Invoice::STATUS_PENDING_FINANCE_REAPPROVAL, 'status_changed_at' => now(), 'status_changed_by' => $user->id, 'items_updated_at' => now(), 'items_updated_by' => $user->id, 'collection_note' => trim((string) ($reason ? $reason . ' - ' : '') . (string) $note)]);
            // Do not change the customer's financial balance before Finance approves
            // the warehouse correction. financeReapproveInvoice() performs the final
            // invoice-debit sync after approval.
            $revisionId = $this->storeCollectionRevision($invoice, $oldTotal, $total, (string) $reason, $note, $user->id, $revisionRows);

            $this->warehouseInbound->queueInvoiceAdjustment(
                $invoice->fresh(),
                $pendingInboundLines,
                (int) $user->id,
                $reason ?: 'invoice_correction'
            );
            $this->historyService->log($invoice, 'collection_items_updated', 'status', $oldStatus, Invoice::STATUS_PENDING_FINANCE_REAPPROVAL, $note ?: 'اقلام توسط انبار تغییر کرد و نیازمند تایید مجدد مالی شد.', $user->id);

            $webhookPayload = [
                'invoice_id' => $invoice->id,
                'external_order_id' => $invoice->external_order_id,
                'crm_customer_id' => $invoice->customer?->crm_customer_id,
                'revision_id' => $revisionId,
                'old_total' => (int) $oldTotal,
                'new_total' => (int) $total,
                'difference' => (int) $total - (int) $oldTotal,
            ];

            return $invoice->fresh(['items.product', 'items.variant']);
        });

        // Sent only after the transaction has committed: a webhook dispatched inside
        // the transaction would announce an item change that a later rollback undoes,
        // and its own log row would be rolled back with it.
        if ($webhookPayload !== null) {
            InventoryWebhookService::send('invoice.items.updated', $webhookPayload);
        }

        return $updatedInvoice;
    }

    private function revisionItemPayload(InvoiceItem $item, ?array $old, string $type, bool $removed = false): array
    {
        return [
            'invoice_item_id' => $removed ? null : $item->id,
            'product_id' => $item->product_id,
            'product_variant_id' => $item->variant_id,
            'change_type' => $type,
            'product_name_snapshot' => $item->product?->name,
            'variant_name_snapshot' => $item->variant?->variant_name ?: $item->variant?->variety_name,
            'sku_snapshot' => $item->variant?->variant_code ?: $item->variant?->variety_code,
            'old_quantity' => $old['quantity'] ?? null,
            'new_quantity' => $removed ? null : (int) $item->quantity,
            'old_price' => $old['price'] ?? null,
            'new_price' => $removed ? null : (int) $item->price,
            'old_discount' => $old['discount'] ?? null,
            'new_discount' => $removed ? null : (int) ($item->line_discount_amount ?? 0),
            'old_line_total' => $old['line_total'] ?? null,
            'new_line_total' => $removed ? null : (int) $item->line_total,
            'created_at' => now(),
            'updated_at' => now(),
        ];
    }

    private function storeCollectionRevision(Invoice $invoice, int $oldTotal, int $newTotal, string $reason, ?string $note, int $userId, array $items): ?int
    {
        if (! DB::getSchemaBuilder()->hasTable('invoice_collection_revisions')) {
            return null;
        }
        $revisionNumber = ((int) DB::table('invoice_collection_revisions')->where('invoice_id', $invoice->id)->max('revision_number')) + 1;
        $revisionId = DB::table('invoice_collection_revisions')->insertGetId(['invoice_id' => $invoice->id, 'revision_number' => $revisionNumber, 'old_total' => $oldTotal, 'new_total' => $newTotal, 'reason_type' => $reason, 'reason_note' => $note, 'changed_by' => $userId, 'created_at' => now(), 'updated_at' => now()]);
        foreach ($items as $item) {
            $item['invoice_collection_revision_id'] = $revisionId;
            DB::table('invoice_collection_revision_items')->insert($item);
        }

        return (int) $revisionId;
    }

    public function updateInvoiceItemsInPlace(Invoice $invoice, array $items, User $user, bool $canEditPrices = false, ?string $reason = null, ?string $note = null, bool $deferLedgerSync = false): Invoice
    {
        $webhookPayload = null;

        $updatedInvoice = DB::transaction(function () use ($invoice, $items, $user, $canEditPrices, $reason, $note, $deferLedgerSync, &$webhookPayload) {
            $rule = $this->quota->lockRule();
            app(InventoryCountFreezeService::class)->assertInvoice($invoice);
            $invoice = Invoice::query()
                ->with([
                    'items' => fn ($q) => $q->orderBy('id')->lockForUpdate(),
                    'items.product', 'items.variant', 'payments', 'customer',
                ])
                ->whereKey($invoice->id)
                ->lockForUpdate()
                ->firstOrFail();
            $invoice->assertStockDeducted();

            if ((string) $invoice->status === Invoice::STATUS_SHIPPED) {
                throw ValidationException::withMessages(['status' => 'فاکتور ارسال‌شده قابل تغییر اقلام نیست.']);
            }
            $this->assertLegacyItemChangesAllowed($invoice);

            $oldTotal = (int) $invoice->total;
            $oldStatus = (string) $invoice->status;
            $revisionReason = trim((string) $reason) !== '' ? (string) $reason : 'invoice_correction';

            $oldByVariant = $invoice->items->groupBy(fn($item) => $item->variant_id.':'.((int)($item->source_warehouse_id ?? 0)))->map(fn ($rows) => (int) $rows->sum('quantity'));
            $existingById = $invoice->items->keyBy('id');
            $normalized = [];
            $revisionRows = [];

            foreach ($items as $row) {
                $qty = (int) $row['quantity'];
                $itemId = (int) ($row['invoice_item_id'] ?? $row['id'] ?? 0);
                $existing = $itemId > 0 ? $existingById->get($itemId) : null;

                if ($itemId > 0 && ! $existing) {
                    throw ValidationException::withMessages(['items' => 'آیتم انتخاب‌شده متعلق به این فاکتور نیست.']);
                }

                if (! $existing && $qty <= 0 && empty($row['variant_id'])) {
                    continue;
                }

                $variantId = $existing ? (int) $existing->variant_id : (int) $row['variant_id'];
                $productId = $existing ? (int) $existing->product_id : (int) $row['product_id'];
                $variant = ProductVariant::query()->with('product')->whereKey($variantId)->where('product_id', $productId)->lockForUpdate()->first();
                if (! $variant) {
                    throw ValidationException::withMessages(['items' => 'تنوع انتخاب‌شده برای محصول معتبر نیست.']);
                }
                if (! $existing && ! $variant->is_active) {
                    throw ValidationException::withMessages(['items' => 'تنوع کالای انتخاب‌شده فعال نیست.']);
                }
                if (! $existing && $qty > 0 && (int) $variant->sell_price <= 0) {
                    $name = trim(($variant->product?->name ?? 'نامشخص') . ' / ' . ($variant->variant_name ?: $variant->variety_name ?: ('#' . $variant->id)));
                    throw ValidationException::withMessages(['price' => "قیمت کالا/تنوع {$name} صفر است و امکان ثبت فاکتور وجود ندارد."]);
                }

                $requestedPrice = array_key_exists('price', $row) ? (int) $row['price'] : null;
                $requestedDiscount = array_key_exists('line_discount_amount', $row) ? (int) $row['line_discount_amount'] : null;

                if (! $canEditPrices && (($existing && ($requestedPrice !== null && $requestedPrice !== (int) $existing->price)) || ($existing && ($requestedDiscount !== null && $requestedDiscount !== (int) ($existing->line_discount_amount ?? 0))))) {
                    throw ValidationException::withMessages(['price' => 'شما مجاز به تغییر قیمت یا تخفیف فاکتور نیستید.']);
                }

                $price = $canEditPrices && $requestedPrice !== null ? $requestedPrice : ($existing ? (int) $existing->price : (int) $variant->sell_price);
                $discount = $canEditPrices && $requestedDiscount !== null ? $requestedDiscount : ($existing ? (int) ($existing->line_discount_amount ?? 0) : 0);
                if ($existing && $qty !== (int) $existing->quantity && (! $canEditPrices || $requestedDiscount === null)) {
                    $discount = SalesDocumentTotals::proportionalLineDiscount(
                        (int) $existing->quantity,
                        (int) ($existing->line_discount_amount ?? 0),
                        $qty,
                        $price,
                    );
                }

                if ($qty > 0 && $price <= 0) {
                    throw ValidationException::withMessages(['price' => 'قیمت واحد باید بزرگ‌تر از صفر باشد.']);
                }
                if ($discount < 0) {
                    throw ValidationException::withMessages(['line_discount_amount' => 'تخفیف ردیف نمی‌تواند منفی باشد.']);
                }
                if ($discount > ($qty * $price)) {
                    throw ValidationException::withMessages(['line_discount_amount' => 'تخفیف ردیف نباید بیشتر از جمع ردیف باشد.']);
                }

                $priceChanged = $existing && ((int) $existing->price !== $price || (int) ($existing->line_discount_amount ?? 0) !== $discount);
                if ($priceChanged && trim((string) ($reason ?: $note)) === '') {
                    throw ValidationException::withMessages(['change_note' => 'برای تغییر قیمت یا تخفیف، توضیح تغییر الزامی است.']);
                }

                $stockKey = $variantId.':'.((int)($existing?->source_warehouse_id ?? 0));
                $normalized[] = compact('stockKey', 'itemId', 'existing', 'variant', 'variantId', 'productId', 'qty', 'price', 'discount', 'priceChanged');
            }

            if (collect($normalized)->sum('qty') <= 0) {
                throw ValidationException::withMessages(['items' => 'فاکتور باید حداقل یک قلم کالا داشته باشد.']);
            }

            $pendingInboundLines = $this->inboundLinesForReducedItems(
                $invoice->items,
                $normalized,
                $revisionReason
            );

            $newByVariant = collect($normalized)->groupBy('stockKey')->map(fn ($rows) => (int) collect($rows)->sum('qty'));
            $this->quota->check($rule, $invoice, $oldByVariant, $newByVariant);
            foreach ($oldByVariant->keys()->merge($newByVariant->keys())->unique() as $variantId) {
                $delta = (int) ($newByVariant[$variantId] ?? 0) - (int) ($oldByVariant[$variantId] ?? 0);
                if ($delta === 0) {
                    continue;
                }
                $variant = ProductVariant::query()->with('product')->whereKey((int) $variantId)->lockForUpdate()->firstOrFail();
                if ($delta > 0) {
                    $available = $this->sourceAvailableStockForUpdate($invoice, (int) $variant->product_id, (int) $variant->id, (string)$variantId);
                    if ($available < $delta) {
                        $name = trim(($variant->product?->name ?? 'کالا') . ' / ' . ($variant->variant_name ?: $variant->variety_name ?: ('#' . $variant->id)));
                        throw ValidationException::withMessages(['items' => "موجودی کافی برای {$name} وجود ندارد. موجودی قابل فروش: {$available}، تعداد اضافه‌شده: {$delta}"]);
                    }
                }
                if ($delta > 0) {
                    WarehouseStockService::change($this->sourceWarehouseForVariant($invoice, $variantId), (int) $variant->product_id, -$delta, (int) $variant->id);
                }
            }

            $aggregated = collect($normalized)->groupBy('stockKey')->map(function ($rows) {
                $first = $rows->first();
                $existingRow = $rows->first(fn ($row) => $row['existing'] !== null);
                $existing = $existingRow['existing'] ?? null;
                $qty = (int) $rows->sum('qty');
                $subtotal = (int) $rows->sum(fn ($row) => (int) $row['qty'] * (int) $row['price']);
                $discount = (int) $rows->sum('discount');
                $price = $qty > 0 ? intdiv($subtotal, $qty) : (int) $first['price'];

                return array_merge($first, [
                    'existing' => $existing,
                    'itemId' => $existing ? (int) $existing->id : 0,
                    'qty' => $qty,
                    'price' => $price,
                    'discount' => min($discount, max($qty * $price, 0)),
                ]);
            })->values()->all();

            $priceChangeLogs = [];
            $seen = [];

            foreach ($aggregated as $row) {
                $existing = $row['existing'];
                $qty = (int) $row['qty'];

                if ($existing && $qty <= 0) {
                    $seen[] = (int) $existing->id;
                    $revisionRows[] = $this->revisionItemPayload(
                        $existing,
                        [
                            'quantity' => (int) $existing->quantity,
                            'price' => (int) $existing->price,
                            'discount' => (int) ($existing->line_discount_amount ?? 0),
                            'line_total' => (int) $existing->line_total,
                        ],
                        'removed',
                        true
                    );
                    $existing->delete();
                    continue;
                }

                if ($existing) {
                    $seen[] = (int) $existing->id;
                    $old = [
                        'quantity' => (int) $existing->quantity,
                        'price' => (int) $existing->price,
                        'discount' => (int) ($existing->line_discount_amount ?? 0),
                        'line_total' => (int) $existing->line_total,
                    ];

                    if (((int) $existing->price !== (int) $row['price'] || (int) ($existing->line_discount_amount ?? 0) !== (int) $row['discount']) && trim((string) ($reason ?: $note)) === '') {
                        throw ValidationException::withMessages(['change_note' => 'برای تغییر قیمت یا تخفیف، توضیح تغییر الزامی است.']);
                    }
                    if ((int) $row['discount'] > $qty * (int) $row['price']) {
                        throw ValidationException::withMessages(['line_discount_amount' => 'تخفیف ردیف نباید بیشتر از جمع ردیف باشد.']);
                    }

                    if ((int) $existing->price !== (int) $row['price'] || (int) ($existing->line_discount_amount ?? 0) !== (int) $row['discount']) {
                        $priceChangeLogs[] = [
                            'product' => $existing->product?->name ?? ('#' . $existing->product_id),
                            'variant' => $existing->variant?->variant_name ?: $existing->variant?->variety_name ?: ($existing->variant_id ? ('#' . $existing->variant_id) : '—'),
                            'old_price' => (int) $existing->price,
                            'new_price' => (int) $row['price'],
                            'old_discount' => (int) ($existing->line_discount_amount ?? 0),
                            'new_discount' => (int) $row['discount'],
                        ];
                    }

                    $existing->update([
                        'quantity' => $qty,
                        'price' => (int) $row['price'],
                        'line_discount_amount' => (int) $row['discount'],
                        'line_total' => max($qty * (int) $row['price'] - (int) $row['discount'], 0),
                    ]);

                    $changed = $old['quantity'] !== $qty
                               || $old['price'] !== (int) $row['price']
                               || $old['discount'] !== (int) $row['discount'];

                    if ($changed) {
                        $revisionRows[] = $this->revisionItemPayload(
                            $existing->fresh(['product', 'variant']),
                            $old,
                            'multiple_changes'
                        );
                    }

                    continue;
                }

                if ($qty <= 0) {
                    continue;
                }

                $created = InvoiceItem::query()->create([
                    'invoice_id' => $invoice->id,
                    'product_id' => $row['productId'],
                    'variant_id' => $row['variantId'],
                    'quantity' => $qty,
                    'price' => (int) $row['price'],
                    'line_discount_amount' => (int) $row['discount'],
                    'line_total' => max($qty * (int) $row['price'] - (int) $row['discount'], 0),
                ]);
                $seen[] = (int) $created->id;
                $revisionRows[] = $this->revisionItemPayload($created->fresh(['product', 'variant']), null, 'added');
            }

            foreach ($invoice->items as $item) {
                if (! in_array((int) $item->id, $seen, true)) {
                    $revisionRows[] = $this->revisionItemPayload(
                        $item,
                        [
                            'quantity' => (int) $item->quantity,
                            'price' => (int) $item->price,
                            'discount' => (int) ($item->line_discount_amount ?? 0),
                            'line_total' => (int) $item->line_total,
                        ],
                        'removed',
                        true
                    );
                    $item->delete();
                }
            }

            $invoice->refresh()->load(['items', 'customer']);
            $documentDiscount = (int) ($invoice->invoice_discount_amount ?? 0);
            if ($documentDiscount <= 0 && (int) ($invoice->product_discount_amount ?? 0) <= 0) {
                $documentDiscount = max((int) ($invoice->discount_amount ?? 0) - (int) $invoice->items->sum(fn (InvoiceItem $item) => SalesDocumentTotals::lineDiscount($item)), 0);
            }

            $totals = SalesDocumentTotals::fromDocument($invoice);
            $subtotal = (int) $totals['subtotal_before_discount'];
            $discount = (int) $totals['total_discount'];
            $total = (int) $totals['grand_total'];
            $hasItemChanges = $revisionRows !== [];

            // Any item/price/discount change on an active invoice must be reviewed by finance again,
            // regardless of whether the edit came from finance, warehouse, sales, or the general invoice editor.
            // Terminal invoices remain terminal and are not revived by an edit.
            $needsFinanceReapproval = $hasItemChanges && ! in_array($oldStatus, [
                    Invoice::STATUS_SHIPPED,
                    Invoice::STATUS_NOT_SHIPPED,
                ], true);

            $invoiceUpdate = [
                'subtotal' => $subtotal,
                'product_discount_amount' => (int) $totals['items_discount'],
                'invoice_discount_amount' => (int) $totals['invoice_discount'],
                'discount_amount' => $discount,
                'discount_breakdown' => SalesDocumentTotals::canonicalBreakdown($invoice, $totals),
                'total' => $total,
                'items_updated_at' => now(),
                'items_updated_by' => $user->id,
                'collection_note' => $note,
            ];

            if ($needsFinanceReapproval) {
                $invoiceUpdate['status'] = Invoice::STATUS_PENDING_FINANCE_REAPPROVAL;
                if ($oldStatus !== Invoice::STATUS_PENDING_FINANCE_REAPPROVAL) {
                    $invoiceUpdate['status_changed_at'] = now();
                    $invoiceUpdate['status_changed_by'] = $user->id;
                }
            }

            $invoice->update($invoiceUpdate);

            // Material item/price changes require Finance approval before they
            // affect the customer's ledger. Non-reapproval edits may still sync.
            if (! $needsFinanceReapproval && ! $deferLedgerSync) {
                $this->customerLedgerService->syncInvoiceDebit($invoice->fresh());
            }

            $revisionId = null;
            if ($hasItemChanges) {
                $revisionId = $this->storeCollectionRevision(
                    $invoice,
                    $oldTotal,
                    $total,
                    $revisionReason,
                    $note,
                    $user->id,
                    $revisionRows
                );
            }

            $this->warehouseInbound->queueInvoiceAdjustment(
                $invoice->fresh(),
                $pendingInboundLines,
                (int) $user->id,
                $revisionReason
            );

            $description = trim(($revisionReason ? 'دلیل: ' . $revisionReason . ' - ' : '') . ($note ?: 'تغییر اقلام فاکتور ثبت شد.'));
            $this->historyService->log($invoice, 'invoice_items_updated', 'items', null, null, $description, $user->id);

            if ($needsFinanceReapproval && $oldStatus !== Invoice::STATUS_PENDING_FINANCE_REAPPROVAL) {
                $this->historyService->log(
                    $invoice,
                    'invoice_items_reapproval',
                    'status',
                    $oldStatus,
                    Invoice::STATUS_PENDING_FINANCE_REAPPROVAL,
                    'اقلام فاکتور تغییر کرد و فاکتور برای تأیید مجدد به مالی ارجاع شد.',
                    $user->id
                );
            }

            foreach ($priceChangeLogs as $logRow) {
                $this->historyService->log(
                    $invoice,
                    'invoice_price_discount_changed',
                    'price_discount',
                    json_encode(['price' => $logRow['old_price'], 'discount' => $logRow['old_discount']], JSON_UNESCAPED_UNICODE),
                    json_encode(['price' => $logRow['new_price'], 'discount' => $logRow['new_discount']], JSON_UNESCAPED_UNICODE),
                    trim('کالا: ' . $logRow['product'] . ' / تنوع: ' . $logRow['variant'] . ' / قیمت قبلی: ' . $logRow['old_price'] . ' / قیمت جدید: ' . $logRow['new_price'] . ' / تخفیف قبلی: ' . $logRow['old_discount'] . ' / تخفیف جدید: ' . $logRow['new_discount'] . ' / کاربر: ' . $user->id . ' / زمان: ' . now()->toDateTimeString() . ($revisionReason ? ' / دلیل: ' . $revisionReason : '') . ($note ? ' / توضیح: ' . $note : '')),
                    $user->id
                );
            }

            if ($revisionId !== null) {
                $webhookPayload = [
                    'invoice_id' => $invoice->id,
                    'external_order_id' => $invoice->external_order_id,
                    'crm_customer_id' => $invoice->customer?->crm_customer_id,
                    'revision_id' => $revisionId,
                    'old_total' => $oldTotal,
                    'new_total' => $total,
                    'difference' => $total - $oldTotal,
                ];
            }

            return $invoice->fresh(['items.product', 'items.variant', 'preinvoiceOrder']);
        });

        if ($webhookPayload !== null) {
            InventoryWebhookService::send('invoice.items.updated', $webhookPayload);
        }

        return $updatedInvoice;
    }

    private function sourceWarehouseForVariant(Invoice $invoice, int|string $variantId): int
    {
        // The key is built from locked invoice items, never from posted warehouse fields.
        if (is_string($variantId) && str_contains($variantId, ':')) return (int)explode(':',$variantId)[1] ?: WarehouseStockService::centralWarehouseId();
        return $invoice->items->firstWhere('variant_id', $variantId)?->source_warehouse_id
            ?: WarehouseStockService::centralWarehouseId();
    }

    private function sourceAvailableStockForUpdate(Invoice $invoice, int $productId, int $variantId, ?string $stockKey = null): int
    {
        app(PreinvoiceBundleStockService::class)->assertErpIncrease($productId, $variantId);
        $warehouse = $this->sourceWarehouseForVariant($invoice, $stockKey ?? $variantId);
        if ($warehouse === WarehouseStockService::centralWarehouseId()) {
            return $this->centralAvailableStockForUpdate($productId, $variantId);
        }
        SalesWarehouseSource::assertReservable($productId, $variantId, $warehouse);
        return (int) WarehouseStock::where('warehouse_id', $warehouse)->where('product_id', $productId)
            ->where('product_variant_id', $variantId)->lockForUpdate()->value('quantity');
    }

    private function centralAvailableStockForUpdate(int $productId, int $variantId): int
    {
        $stock = WarehouseStock::query()
            ->where('warehouse_id', WarehouseStockService::centralWarehouseId())
            ->where('product_id', $productId)
            ->where('product_variant_id', $variantId)
            ->lockForUpdate()
            ->first();

        return max(0, (int) ($stock?->quantity ?? 0));
    }

    /** Finance has locked and approved a proposal. No stock is added until physical receipt. */
    public function applyApprovedReduction(Invoice $invoice, array $proposal, User $actor): void
    {
        if (DB::transactionLevel() < 1 || $invoice->status !== Invoice::STATUS_PENDING_FINANCE_REAPPROVAL
            || ! $invoice->canProposeCollectionChange()
            || ($invoice->preinvoiceOrder->sales_terms['review_request']['id'] ?? null) !== $proposal['id']) {
            throw ValidationException::withMessages(['invoice' => 'اصلاح تأییدشدهٔ فاکتور پیدا نشد.']);
        }
        $rows = [];
        $incoming = [];
        foreach ($invoice->items as $item) {
            $qty = $proposal['quantities'][$item->id];
            $oldQty = (int) $item->quantity;
            if ($qty === $oldQty) continue;
            if (!is_int($qty) || $qty < 0 || $qty > $oldQty) {
                throw ValidationException::withMessages(['invoice' => 'تعداد اصلاحی معتبر نیست.']);
            }
            $short = $proposal['kind'] === 'physical_shortage';
            $incoming[] = $this->warehouseInbound->invoiceItemLine(
                $item, $oldQty - $qty, null, $proposal['reason'],
                $short ? 'physical_shortage' : ($qty ? 'quantity_decreased' : 'item_removed'),
                ['old_quantity'=>$oldQty, 'new_quantity'=>$qty, 'change_reason'=>$proposal['kind']]
            );
            $old = ['quantity'=>$oldQty, 'price'=>(int) $item->price, 'discount'=>0, 'line_total'=>(int) $item->line_total];
            if ($qty === 0) {
                $rows[] = $this->revisionItemPayload($item, $old, 'removed', true);
                $item->delete();
            } else {
                $item->forceFill(['quantity'=>$qty, 'line_total'=>$qty * $item->price])->save();
                $rows[] = $this->revisionItemPayload($item, $old, 'quantity_changed');
            }
        }
        $invoice->load('items');
        $invoice->forceFill([
            'invoice_discount_amount'=>$proposal['discount'], 'invoice_discount_value'=>$proposal['discount'],
            'invoice_discount_type'=>$proposal['discount'] ? 'amount' : null,
            'discount_amount'=>$proposal['discount'], 'items_updated_by'=>$actor->id, 'items_updated_at'=>now(),
        ]);
        $invoice->recalculateSnapshotTotals();
        if ($invoice->items->isEmpty() || (int) $invoice->total !== $proposal['total'] || SalesDocumentTotals::integrityIssues($invoice)) {
            throw ValidationException::withMessages(['invoice' => 'مبلغ اصلاحی با جمع اقلام تطبیق ندارد.']);
        }
        $this->storeCollectionRevision($invoice, $proposal['old_total'], $proposal['total'],
            $proposal['kind'], $proposal['reason'], $actor->id, $rows);
        $this->warehouseInbound->queueInvoiceAdjustment($invoice, $incoming, $actor->id,
            $proposal['kind'], 'review-'.$proposal['id']);
    }

    private function inboundLinesForReducedItems($existingItems, array $normalized, string $reason): array
    {
        $newQuantityByItem = collect($normalized)
            ->filter(fn (array $row) => (int) ($row['itemId'] ?? 0) > 0)
            ->groupBy(fn (array $row) => (int) $row['itemId'])
            ->map(fn ($rows) => (int) collect($rows)->sum('qty'));
        $centralWarehouseId = WarehouseStockService::centralWarehouseId();
        $queueReason = $reason === 'physical_shortage' ? 'physical_shortage' : 'quantity_decreased';

        return $existingItems->map(function (InvoiceItem $item) use ($newQuantityByItem, $centralWarehouseId, $queueReason, $reason) {
            $oldQuantity = (int) $item->quantity;
            $newQuantity = (int) ($newQuantityByItem[(int) $item->id] ?? 0);
            $quantity = max($oldQuantity - $newQuantity, 0);
            if ($quantity <= 0) {
                return null;
            }

            return $this->warehouseInbound->invoiceItemLine(
                $item,
                $quantity,
                $centralWarehouseId,
                $queueReason === 'physical_shortage' ? 'کسری فیزیکی هنگام جمع‌آوری فاکتور' : 'کاهش/حذف کالا هنگام اصلاح فاکتور',
                $newQuantity === 0 && $queueReason !== 'physical_shortage' ? 'item_removed' : $queueReason,
                ['old_quantity' => $oldQuantity, 'new_quantity' => $newQuantity, 'change_reason' => $reason]
            );
        })->filter()->values()->all();
    }

    private function assertStatus(Invoice $invoice, array $allowed): void
    {
        if ($invoice->shipped_at || $invoice->cancelled_at || ! in_array((string) $invoice->status, $allowed, true)) {
            throw ValidationException::withMessages(['status' => 'وضعیت فعلی فاکتور برای این عملیات مجاز نیست.']);
        }
    }

    private function assertLegacyItemChangesAllowed(Invoice $invoice): void
    {
        if ($invoice->hasApprovedSalesTerms()) {
            throw ValidationException::withMessages([
                'items' => 'مبلغ و روش پرداخت این فاکتور تأیید شده است. برای تطبیق مجدد مالی از «اعلام مغایرت» در صف جمع‌آوری استفاده کنید.',
            ]);
        }
    }

    private function mark(Invoice $invoice, string $status, array $extra, string $action, int $userId, string $description): Invoice
    {
        $oldStatus = (string) $invoice->status;
        $invoice->update(array_merge($extra, [
            'status' => $status,
            'status_changed_at' => now(),
            'status_changed_by' => $userId,
        ]));
        $this->historyService->log($invoice, $action, 'status', $oldStatus, $status, $description, $userId);
        return $invoice->fresh();
    }
}
