<?php

namespace App\Http\Controllers;

use App\Events\InvoiceChangeAuditRequested;
use App\Exceptions\PreinvoiceItemStockException;
use App\Models\ActivityLog;
use App\Models\Customer;
use App\Models\CustomerLedger;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\PreinvoiceDraftReservation;
use App\Models\PreinvoiceOrder;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\ShippingMethod;
use App\Models\WarehouseStock;
use App\Support\Currency;
use App\Support\IranLocations;
use App\Support\DocumentCodeGenerator;
use App\Support\ActivityLogger;
use App\Support\ReservationSideEffects;
use App\Support\SalesWorkflow;
use App\Services\WarehouseReviewAuditService;
use App\Services\WarehousePendingRefreshService;
use App\Services\WarehouseStockService;
use App\Services\CentralInventoryService;
use App\Services\SalesDocumentAccessService;
use App\Services\SalesPrintDocumentService;
use App\Services\PaymentRegistrationService;
use App\Services\NotificationService;
use App\Services\PreinvoiceDraftReservationService;
use App\Services\PreinvoiceReservationService;
use App\Services\MySalesDocumentsService;
use App\Services\SalesWorkflow\DeferredReceiptQueue;
use App\Services\SalesWorkflow\SalesCredit;
use App\Services\FinancePreinvoiceEditorService;
use App\Services\FinanceReapprovalChangesService;
use App\Services\PreinvoiceReservationExpiryService;
use App\Services\PreinvoiceDiscountHydrator;
use App\Services\PreinvoiceDiscountService;
use App\Services\ProductDiscountAllocator;
use App\Services\SalesLimitGuard;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Log;
use App\Http\Requests\FinanceUpdatePreinvoiceRequest;
use App\Http\Requests\PreinvoiceAutosaveRequest;
use App\Support\SalesDocumentTotals;
use App\Support\PageAccessCatalog;
use App\Support\FinanceDocumentVersion;
use App\Support\SalesDiscountPayload;

class PreinvoiceController extends Controller
{
    public function __construct(
        private readonly PaymentRegistrationService $paymentService,
        private readonly NotificationService $notificationService,
        private readonly CentralInventoryService $centralInventoryService,
        private readonly SalesDocumentAccessService $accessService,
        private readonly WarehouseReviewAuditService $warehouseReviewAuditService,
        private readonly WarehousePendingRefreshService $warehousePendingRefreshService,
        private readonly PreinvoiceDraftReservationService $draftReservationService,
        private readonly PreinvoiceReservationService $reservationService,
        private readonly MySalesDocumentsService $mySalesDocumentsService,
        private readonly FinancePreinvoiceEditorService $financePreinvoiceEditorService,
        private readonly FinanceReapprovalChangesService $financeReapprovalChangesService,
        private readonly PreinvoiceReservationExpiryService $reservationExpiryService,
        private readonly PreinvoiceDiscountHydrator $preinvoiceDiscountHydrator,
        private readonly PreinvoiceDiscountService $preinvoiceDiscountService,
    ) {}

    public function create()
    {
        $this->reservationExpiryService->releaseOverdueSalesOrders();
        return view('preinvoice.create');
    }

    public function warehouseQueue()
    {
        return $this->redirectLegacyWarehouseFlow();
    }

    public function warehouseReview(string $uuid)
    {
        return $this->redirectLegacyWarehouseFlow();

        abort_unless($this->canHandleWarehouseActions(), 403);

        $order = PreinvoiceOrder::query()
            ->with([
                'items.product:id,name',
                'items.variant:id,product_id,variant_name,stock,reserved,is_active,sales_enabled',
                'creator:id,name',
                'warehouseReviewer:id,name',
                'reviews.user:id,name',
                'invoice:id,uuid,preinvoice_order_id,status,created_at',
            ])
            ->where('uuid', $uuid)
            ->firstOrFail();

        abort_if($order->status !== PreinvoiceOrder::STATUS_RESERVED_WAITING_WAREHOUSE, 403);

        ReservationSideEffects::transaction(function () use ($order) {
            $lockedOrder = PreinvoiceOrder::query()
                ->with('items')
                ->whereKey($order->id)
                ->lockForUpdate()
                ->firstOrFail();
            if ($lockedOrder->status === PreinvoiceOrder::STATUS_RESERVED_WAITING_WAREHOUSE && $this->hasActiveFreeze($lockedOrder)) {
                $this->syncPreinvoiceReservations($lockedOrder);
            }
        });

        $order->refresh()->load([
            'items.product:id,name',
            'items.variant:id,product_id,variant_name,stock,reserved,is_active,sales_enabled',
            'creator:id,name',
            'warehouseReviewer:id,name',
            'reviews.user:id,name',
            'invoice:id,uuid,preinvoice_order_id,status,created_at',
        ]);

        $products = Product::query()
            ->forErpSales()
            ->whereHas('variants', fn($q) => $q->where('is_active', true)->where('sales_enabled', true))
            ->with(['variants' => fn($q) => $q->where('is_active', true)->where('sales_enabled', true)->orderBy('variant_name')])
            ->orderBy('name')
            ->get(['id', 'name']);

        return view('preinvoice.warehouse-review', compact('order', 'products'));
    }

    public function warehouseSave(string $uuid, Request $request)
    {
        return $this->redirectLegacyWarehouseFlow();

        abort_unless($this->canHandleWarehouseActions(), 403);

        $order = PreinvoiceOrder::query()->with('items')->where('uuid', $uuid)->firstOrFail();
        abort_if($order->status !== PreinvoiceOrder::STATUS_RESERVED_WAITING_WAREHOUSE, 403);

        $data = $this->validateWarehouseReviewPayload($request);

        ReservationSideEffects::transaction(function () use ($order, $data) {
            $order = PreinvoiceOrder::query()->with('items')->whereKey($order->id)->lockForUpdate()->firstOrFail();
            abort_if($order->status !== PreinvoiceOrder::STATUS_RESERVED_WAITING_WAREHOUSE, 403);
            $this->assertWarehouseCanOnlyReduceOrDelete($order, $data['items']);
            $this->warehouseReviewAuditService->ensureBeforeSnapshot($order->fresh(['items.product', 'items.variant', 'creator', 'customer']), auth()->id());
            $this->validateWarehouseChangeReasons($order, $data);

            $before = $this->snapshotItems($order);
            $stockLocked = $this->hasActiveFreeze($order);
            $oldItems = $order->items->map(fn($it) => ['product_id' => (int) $it->product_id, 'variant_id' => (int) $it->variant_id,
                        'source_warehouse_id' => $it->source_warehouse_id, 'quantity' => (int) $it->quantity])->all();
            $this->replaceOrderItems($order, $data['items']);
            if ($stockLocked) {
                $this->syncPreinvoiceReservations($order->fresh('items'));
            }

            $order->update([
                'status' => PreinvoiceOrder::STATUS_RESERVED_WAITING_WAREHOUSE,
                'warehouse_review_note' => $data['warehouse_review_note'] ?? null,
                'warehouse_reject_reason' => null,
                'warehouse_reviewed_by' => auth()->id(),
                'warehouse_reviewed_at' => now(),
                'total_price' => $this->calculateOrderTotal($order),
            ]);

            $after = $this->snapshotItems($order->fresh('items.product', 'items.variant'));
            $order->reviews()->create([
                'user_id' => auth()->id(),
                'action' => 'warehouse_saved',
                'reason' => $data['warehouse_review_note'] ?? null,
                'before_items' => $before,
                'after_items' => $after,
            ]);
            $this->warehouseReviewAuditService->recordItemChanges($order->fresh(), $before, $after, $this->warehouseChangeReasons($data), auth()->id());
            if (!empty($data['warehouse_review_note'])) {
                $this->warehouseReviewAuditService->log($order->fresh(), \App\Models\WarehouseReviewLog::ACTION_NOTE_ADDED, auth()->id(), $order->status, $order->status, $data['warehouse_review_note']);
            }
            if (!empty($order->created_by)) {
                $this->notificationService->notifyUserAfterCommit(
                    (int)$order->created_by,
                    'preinvoice_warehouse_changed',
                    'پیش‌فاکتور شما توسط انبار اصلاح شد',
                    "آیتم‌های پیش‌فاکتور مشتری {$order->customer_name} توسط انبار اصلاح شد.",
                    route('preinvoice.my.show', $order->uuid),
                    ['level' => 'warning', 'priority' => 'urgent', 'data' => ['document_type' => 'پیش‌فاکتور', 'reason' => $data['warehouse_review_note'] ?? null], 'notifiable_type' => PreinvoiceOrder::class, 'notifiable_id' => $order->id, 'unique_key' => "operator_warehouse_changed:{$order->id}:{$order->created_by}"]
                );
            }
        });

        return back()->with('success', '✅ تغییرات انبار ذخیره شد.');
    }

    public function warehouseApprove(string $uuid, Request $request)
    {
        return $this->redirectLegacyWarehouseFlow();

        abort_unless($this->canHandleWarehouseActions(), 403);

        $order = PreinvoiceOrder::query()->with('items')->where('uuid', $uuid)->firstOrFail();
        abort_if($order->status !== PreinvoiceOrder::STATUS_RESERVED_WAITING_WAREHOUSE, 403);

        $data = $this->validateWarehouseReviewPayload($request, true);

        ReservationSideEffects::transaction(function () use ($order, $data) {
            $order = PreinvoiceOrder::query()->with('items')->whereKey($order->id)->lockForUpdate()->firstOrFail();
            abort_if($order->status !== PreinvoiceOrder::STATUS_RESERVED_WAITING_WAREHOUSE, 403);
            $this->assertWarehouseCanOnlyReduceOrDelete($order, $data['items']);
            $this->warehouseReviewAuditService->ensureBeforeSnapshot($order->fresh(['items.product', 'items.variant', 'creator', 'customer']), auth()->id());
            $this->validateWarehouseChangeReasons($order, $data);

            $before = $this->snapshotItems($order);
            $stockLocked = $this->hasActiveFreeze($order);
            $oldItems = $order->items->map(fn($it) => ['product_id' => (int) $it->product_id, 'variant_id' => (int) $it->variant_id,
                        'source_warehouse_id' => $it->source_warehouse_id, 'quantity' => (int) $it->quantity])->all();
            $this->replaceOrderItems($order, $data['items']);
            if ($stockLocked) {
                $this->syncPreinvoiceReservations($order->fresh('items'));
            }

            $order->refresh()->load('items');
            $this->assertOrderHasStock($order);

            $order->update([
                'status' => PreinvoiceOrder::STATUS_WAREHOUSE_APPROVED_WAITING_FINANCE,
                'warehouse_review_note' => $data['warehouse_review_note'] ?? null,
                'warehouse_reject_reason' => null,
                'warehouse_reviewed_by' => auth()->id(),
                'warehouse_reviewed_at' => now(),
                'total_price' => $this->calculateOrderTotal($order),
            ]);

            $after = $this->snapshotItems($order->fresh('items.product', 'items.variant'));
            $order->reviews()->create([
                'user_id' => auth()->id(),
                'action' => 'warehouse_approved',
                'reason' => $data['warehouse_review_note'] ?? null,
                'before_items' => $before,
                'after_items' => $after,
            ]);
            $this->warehouseReviewAuditService->recordItemChanges($order->fresh(), $before, $after, $this->warehouseChangeReasons($data), auth()->id());
            $this->warehouseReviewAuditService->createAfterSnapshot($order->fresh(['items.product', 'items.variant', 'creator', 'customer']), auth()->id(), $data['warehouse_review_note'] ?? null);
            $this->warehouseReviewAuditService->log($order->fresh(), \App\Models\WarehouseReviewLog::ACTION_APPROVED_TO_FINANCE, auth()->id(), PreinvoiceOrder::STATUS_RESERVED_WAITING_WAREHOUSE, PreinvoiceOrder::STATUS_WAREHOUSE_APPROVED_WAITING_FINANCE, $data['warehouse_review_note'] ?? null);
            $this->notificationService->notifyRoleAfterCommit(
                'finance',
                'preinvoice_submitted',
                'پیش‌فاکتور جدید در انتظار تایید مالی',
                "پیش‌فاکتور مشتری {$order->customer_name} توسط انبار تایید شد و آماده بررسی مالی است.",
                route('preinvoice.draft.finance', $order->uuid),
                ['level' => 'info', 'priority' => 'important', 'data' => ['document_type' => 'پیش‌فاکتور'], 'notifiable_type' => PreinvoiceOrder::class, 'notifiable_id' => $order->id, 'unique_key' => "finance_preinvoice_ready:{$order->id}"]
            );
            if (!empty($order->created_by)) {
                $this->notificationService->notifyUserAfterCommit(
                    (int)$order->created_by,
                    'preinvoice_warehouse_approved',
                    'پیش‌فاکتور شما توسط انبار تایید شد',
                    "پیش‌فاکتور مشتری {$order->customer_name} تایید انبار شد و وارد صف مالی شد.",
                    route('preinvoice.my.show', $order->uuid),
                    ['level' => 'success', 'notifiable_type' => PreinvoiceOrder::class, 'notifiable_id' => $order->id, 'unique_key' => "operator_warehouse_approved:{$order->id}:{$order->created_by}"]
                );
            }
        });

        return redirect()->route('preinvoice.warehouse.index')
            ->with('success', '✅ تایید انبار انجام شد و پیش‌فاکتور به صف مالی ارسال شد.');
    }

    public function warehouseReject(string $uuid, Request $request)
    {
        return $this->redirectLegacyWarehouseFlow();

        abort_unless($this->canHandleWarehouseActions(), 403);
        $order = PreinvoiceOrder::query()->where('uuid', $uuid)->firstOrFail();
        abort_if($order->status !== PreinvoiceOrder::STATUS_RESERVED_WAITING_WAREHOUSE, 403);

        $data = $request->validate([
            'warehouse_reject_reason' => 'required|string|max:2000',
        ]);

        ReservationSideEffects::transaction(function () use ($order, $data) {
            $order = PreinvoiceOrder::query()->with('items')->whereKey($order->id)->lockForUpdate()->firstOrFail();
            abort_if($order->status !== PreinvoiceOrder::STATUS_RESERVED_WAITING_WAREHOUSE, 403);
            $this->warehouseReviewAuditService->ensureBeforeSnapshot($order->fresh(['items.product', 'items.variant', 'creator', 'customer']), auth()->id());

            $order->update([
                'status' => PreinvoiceOrder::STATUS_CANCELLED_BY_WAREHOUSE,
                'warehouse_reject_reason' => $data['warehouse_reject_reason'],
                'warehouse_reviewed_by' => auth()->id(),
                'warehouse_reviewed_at' => now(),
            ]);
            if ($this->hasActiveFreeze($order)) {
                $this->releaseReservedStock($order);
                $order->update(['stock_released_at' => now()]);
            }
            $order->reviews()->create([
                'user_id' => auth()->id(),
                'action' => 'warehouse_rejected',
                'reason' => $data['warehouse_reject_reason'],
                'before_items' => $this->snapshotItems($order),
                'after_items' => $this->snapshotItems($order),
            ]);
            $this->warehouseReviewAuditService->createAfterSnapshot($order->fresh(['items.product', 'items.variant', 'creator', 'customer']), auth()->id(), $data['warehouse_reject_reason']);
            $this->warehouseReviewAuditService->log($order->fresh(), \App\Models\WarehouseReviewLog::ACTION_REJECTED_TO_CREATOR, auth()->id(), PreinvoiceOrder::STATUS_RESERVED_WAITING_WAREHOUSE, PreinvoiceOrder::STATUS_CANCELLED_BY_WAREHOUSE, $data['warehouse_reject_reason']);
            if (!empty($order->created_by)) {
                $this->notificationService->notifyUserAfterCommit((int)$order->created_by, 'preinvoice_warehouse_rejected', 'پیش‌فاکتور شما توسط انبار برگشت خورد', 'علت: ' . $data['warehouse_reject_reason'], route('preinvoice.my.show', $order->uuid), ['level' => 'danger', 'priority' => 'urgent', 'data' => ['document_type' => 'پیش‌فاکتور', 'reason' => $data['warehouse_reject_reason']], 'notifiable_type' => PreinvoiceOrder::class, 'notifiable_id' => $order->id, 'unique_key' => "operator_warehouse_rejected:{$order->id}:{$order->created_by}"]);
            }
        });

        return redirect()->route('preinvoice.warehouse.index')->with('success', '✅ پیش‌فاکتور رد شد.');
    }

    public function draftIndex(Request $request)
    {
        $this->reservationExpiryService->releaseOverdueSalesOrders();
        $activeTab = $request->query('tab', 'preinvoices');
        if (! in_array($activeTab, ['preinvoices', 'expired', 'reapprovals'], true)
            && ! ($activeTab === 'deferred' && SalesWorkflow::enabled())) {
            $activeTab = 'preinvoices';
        }

        $basePreinvoiceQuery = PreinvoiceOrder::query()
            ->with(['creator:id,name', 'customer:id,reservation_tier', 'items'])
            ->where('status', PreinvoiceOrder::STATUS_PENDING_FINANCE)
            ->when(SalesWorkflow::enabled() || Schema::hasColumn('preinvoice_orders', 'sales_stage'), fn ($q) => $q->where(fn ($stage) =>
                $stage->whereNull('sales_stage')->orWhere('sales_stage', 'finance')))
            ->where(function ($query) {
                $query->whereNull('stock_frozen_until')
                    ->orWhere('stock_frozen_until', '>', now());
            });

        $pendingQuery = (clone $basePreinvoiceQuery)
            ->orderByRaw('stock_frozen_until IS NULL')
            ->orderBy('stock_frozen_until')
            ->orderByDesc('id');

        $todayStart = now()->startOfDay();
        $expiredTodayQuery = PreinvoiceOrder::query()
            ->where('status', PreinvoiceOrder::STATUS_RESERVATION_EXPIRED)
            ->when(SalesWorkflow::enabled() || Schema::hasColumn('preinvoice_orders', 'sales_stage'), fn ($q) => $q
                ->where(fn ($stage) => $stage->whereNull('sales_stage')->orWhere('sales_stage', 'finance')))
            ->where('stock_released_at', '>=', $todayStart)
            ->where('stock_released_at', '<', $todayStart->copy()->addDay());

        // Arriving from an old tab after another user processed the last row
        // must not open an empty page or carry another tab's pagination along.
        $paginate = static function ($query, string $tab) use ($request, $activeTab) {
            $key = $tab.'_page';
            $total = (clone $query)->reorder()->count();
            $page = $tab === $activeTab ? filter_var($request->query($key), FILTER_VALIDATE_INT) : 1;
            $page = min(max(1, (int) $page), max(1, (int) ceil($total / 20)));

            return $query->paginate(20, ['*'], $key, $page, $total)->appends(['tab' => $tab]);
        };
        $expiredOrders = $paginate((clone $expiredTodayQuery)
            ->with(['creator:id,name', 'items:id,preinvoice_order_id,quantity'])
            ->orderByDesc('stock_released_at')
            ->orderByDesc('id'), 'expired');

        $orders = $paginate($pendingQuery, 'preinvoices');
        $creditExcesses = $activeTab === 'preinvoices' && SalesWorkflow::enabled()
            ? app(SalesCredit::class)->financeExcesses($orders->getCollection())
            : [];

        $financeReapprovalInvoices = $paginate(Invoice::query()
            ->where('status', Invoice::STATUS_PENDING_FINANCE_REAPPROVAL)
            ->with(['preinvoiceOrder.creator:id,name', 'statusChangedByUser:id,name', 'items.product', 'items.variant'])
            ->orderByDesc('items_updated_at')
            ->orderByDesc('id'), 'reapprovals');
        $financeReapprovalChanges = $activeTab === 'reapprovals'
            ? $this->financeReapprovalChangesService->forInvoices($financeReapprovalInvoices->getCollection())
            : [];

        $pendingCount = $orders->total();
        $expiredCount = $expiredOrders->total();
        $reapprovalCount = $financeReapprovalInvoices->total();
        $followUps = DeferredReceiptQueue::pending();
        $deferredCount = $followUps->count();
        $deferredRows = null;
        if ($activeTab === 'deferred') {
            $page = (int) filter_var($request->query('deferred_page'), FILTER_VALIDATE_INT);
            $page = min(max(1, $page), max(1, (int) ceil($deferredCount / 20)));
            $slice = $followUps->forPage($page, 20);
            $names = \App\Support\ArchivedUsers::names()->whereIn('id', $slice->pluck('details.approved_by')->unique())
                ->pluck('name', 'id');
            $actor = $request->user();
            $mayPost = ! \App\Support\AccountStatementAccess::cannotPost($actor)
                && ($actor->isAdministrator() || $actor->hasAnyRole(['Manager', 'manager']) || $this->accessService->isFinance($actor));
            $invoiceRoute = PageAccessCatalog::userCanRoute($actor, 'invoices.show');
            $canReceive = $mayPost && PageAccessCatalog::userCan($actor, 'page.finance.payments')
                && PageAccessCatalog::userCanRoute($actor, 'invoices.payments.store');
            $viaStatement = $mayPost && PageAccessCatalog::userCanRoute($actor, 'account-statements.show')
                && PageAccessCatalog::userCanRoute($actor, 'account-statements.payments.store');
            $rows = $slice->map(function ($row) use ($actor, $names, $invoiceRoute, $canReceive, $viaStatement) {
                $invoice = $row['invoice'];
                $view = $invoiceRoute && $this->accessService->canViewInvoiceReadonly($invoice, $actor)
                    ? route('invoices.show', $invoice->uuid) : null;
                return $row + [
                    'approver' => $names->get($row['details']['approved_by'], '—'),
                    'view' => $view,
                    'receive' => $canReceive && $view ? $view.'#register-payment' : null,
                    'statement' => $viaStatement && $invoice->customer_id
                        ? route('account-statements.show', $invoice->customer_id) : null,
                ];
            });
            $deferredRows = (new \Illuminate\Pagination\LengthAwarePaginator($rows, $deferredCount, 20, $page, [
                'path' => $request->url(), 'pageName' => 'deferred_page',
            ]))->appends(['tab' => 'deferred']);
        }
        $stats = [
            'pending_finance' => $pendingCount,
            'reservation_expired' => $expiredCount,
            'pending_reapproval' => $reapprovalCount,
            'expiring_soon' => (clone $basePreinvoiceQuery)
                ->whereNotNull('stock_frozen_until')
                ->whereBetween('stock_frozen_until', [now(), now()->addHour()])
                ->count(),
        ];

        $orders->getCollection()->each(function (PreinvoiceOrder $order) {
            $this->attachFinanceReservationMeta($order);
            $order->setAttribute('can_finance_edit', $this->canFinanceEditPreinvoice($order, auth()->user()));
        });
        $expiredOrders->getCollection()->each(fn (PreinvoiceOrder $order) => $this->attachFinanceReservationMeta($order));

        $canFinanceApprove = $this->canHandleFinanceActions();
        $filters = $request->query();

        return response()->view('preinvoice.drafts-index', compact(
            'orders',
            'creditExcesses',
            'expiredOrders',
            'financeReapprovalInvoices',
            'financeReapprovalChanges',
            'deferredCount',
            'deferredRows',
            'canFinanceApprove',
            'activeTab',
            'pendingCount',
            'expiredCount',
            'reapprovalCount',
            'stats',
            'filters'
        ))->header('Cache-Control', 'private, no-store');
    }

    private function attachFinanceReservationMeta(PreinvoiceOrder $order): void
    {
        $expiresAt = $order->stock_frozen_until;
        $isExpired = $order->status === PreinvoiceOrder::STATUS_RESERVATION_EXPIRED
                     || ($expiresAt && $expiresAt->isPast());
        $secondsRemaining = $expiresAt ? max(0, now()->diffInSeconds($expiresAt, false)) : null;

        $order->setAttribute('finance_reservation_expired', $isExpired);
        $order->setAttribute('finance_seconds_remaining', $secondsRemaining);
        $order->setAttribute('finance_reservation_label', $isExpired ? 'منقضی‌شده' : ($expiresAt ? 'فعال' : 'بدون محدودیت زمانی'));
    }

    public function allIndex(Request $request)
    {
        $status = (string) $request->query('status', '');
        $query = PreinvoiceOrder::query()->with(['creator:id,name'])->withCount('items');
        $stages = SalesWorkflow::enabled() ? MySalesDocumentsService::REVIEW_STAGES : [];
        if ($stages) {
            $visibleStages = ['completed'];
            if (SalesWorkflow::canReview($request->user(), 'finance')) {
                $visibleStages[] = 'finance';
            }
            if (SalesWorkflow::canReview($request->user(), 'manager')) {
                $visibleStages[] = 'manager';
                $visibleStages[] = 'returned';
            } else {
                $stages = [];
            }
            $query->where(fn ($q) => $q->whereNull('sales_stage')->orWhereIn('sales_stage', $visibleStages));
        }
        $statusLabels = PreinvoiceOrder::statusLabels() + array_intersect_key($this->myPreinvoiceStatusLabels(), $stages);
        if (isset($stages[$status])) {
            $query->where('status', PreinvoiceOrder::STATUS_PENDING_FINANCE)->where('sales_stage', $stages[$status]);
        } elseif ($status !== '') {
            $query->where('status', $status);
            if ($stages && $status === PreinvoiceOrder::STATUS_PENDING_FINANCE) {
                $query->where(fn ($stage) => $stage->whereNull('sales_stage')->orWhere('sales_stage', 'finance'));
            }
        }
        $orders = $query->orderByDesc('id')->paginate(30)->withQueryString();

        return view('preinvoice.all-index', compact('orders', 'status', 'statusLabels'));
    }


    public function myIndex(Request $request)
    {
        abort_unless(auth()->check(), 403);

        $this->expireOverduePreinvoicesForCurrentSeller();

        $filters = $this->mySalesDocumentsService->filters($request);
        $tabCounts = $this->mySalesDocumentsService->counts((int) auth()->id());
        $activeTab = $this->mySalesDocumentsService->defaultTab($tabCounts, $request->query('tab'));
        $bucket = $this->mySalesDocumentsService->tabToBucket($activeTab);
        $allowedStatuses = $this->mySalesDocumentsService->bucketStatuses($bucket);

        if ($filters['status'] !== '' && ! in_array($filters['status'], array_merge($allowedStatuses['preinvoice'], $allowedStatuses['invoice']), true)) {
            $filters['status'] = '';
        }

        $orders = $this->mySalesDocumentsService->paginate((int) auth()->id(), $activeTab, $filters);
        $orders->getCollection()->transform(function (PreinvoiceOrder $order) use ($bucket) {
            $order->setAttribute('current_document', $this->buildMyPreinvoiceSummary($order, $bucket));

            return $order;
        });

        $status = $filters['status'];
        $statusLabels = $this->labelsForMySalesTab($allowedStatuses);
        $allStatusLabels = array_merge($this->myPreinvoiceStatusLabels(), $this->myInvoiceStatusLabels());
        $tabs = [
            MySalesDocumentsService::TAB_ACTIVE => ['label' => 'پیش‌فاکتورهای من', 'bucket' => MySalesDocumentsService::BUCKET_ACTIVE],
            MySalesDocumentsService::TAB_DRAFTS => ['label' => 'پیش‌نویس‌ها', 'bucket' => MySalesDocumentsService::BUCKET_DRAFT],
            MySalesDocumentsService::TAB_SHIPPED => ['label' => 'فاکتورهای ارسال‌شده', 'bucket' => MySalesDocumentsService::BUCKET_SHIPPED],
            MySalesDocumentsService::TAB_NEEDS_CORRECTION => ['label' => 'نیازمند بررسی و اصلاح', 'bucket' => MySalesDocumentsService::BUCKET_NEEDS_CORRECTION],
        ];

        return view('preinvoice.my-index', compact('orders', 'status', 'statusLabels', 'allStatusLabels', 'filters', 'activeTab', 'tabCounts', 'tabs'));
    }

    private function buildMyPreinvoiceSummary(PreinvoiceOrder $order, string $bucket = MySalesDocumentsService::BUCKET_DOCUMENT): array
    {
        $invoice = $order->invoice;
        $hasInvoice = $invoice !== null;
        $statusKey = $hasInvoice ? (string) $invoice->status : (string) $order->status;
        $totalAmount = $hasInvoice ? (int) ($invoice->total ?? 0) : (int) ($order->total_price ?? 0);
        $originalTotalAmount = (int) ($order->total_price ?? 0);
        $itemsCount = $hasInvoice
            ? (int) ($invoice->items_quantity_sum ?? $invoice->items_count ?? 0)
            : (int) ($order->items_quantity_sum ?? $order->items_count ?? 0);
        $paidAmount = $hasInvoice ? (int) ($invoice->paid_total ?? 0) : null;
        $remainingAmount = $hasInvoice ? max($totalAmount - (int) $paidAmount, 0) : null;
        $paymentStatus = null;
        if ($hasInvoice) {
            $paymentStatus = $paidAmount > $totalAmount ? 'بستانکار' : ($remainingAmount === 0 ? 'تسویه‌شده' : ($paidAmount > 0 ? 'پرداخت ناقص' : 'پرداخت‌نشده'));
        }
        $hasItemsChanged = $hasInvoice && !empty($invoice->items_updated_at);

        $needsActionMeta = $this->myNeedsActionMeta($order, $invoice, $hasInvoice, $statusKey);
        $reservationExpiresAt = $order->stock_frozen_until;
        $reservationReleasedAt = $order->stock_released_at;
        $reservationIsExpired = ! $hasInvoice && (
                $statusKey === PreinvoiceOrder::STATUS_RESERVATION_EXPIRED
                || ($reservationExpiresAt && $reservationExpiresAt->isPast())
            );
        $reservationSecondsRemaining = $reservationExpiresAt && ! $reservationIsExpired
            ? max(0, now()->diffInSeconds($reservationExpiresAt, false))
            : 0;
        $showReservationTimer = ! $hasInvoice && (
                (bool) $reservationExpiresAt
                || $statusKey === PreinvoiceOrder::STATUS_RESERVATION_EXPIRED
            );
        $canEdit = $hasInvoice
            ? $statusKey === Invoice::STATUS_RETURNED_TO_SALES_AFTER_COLLECTION
              && (int) $invoice->effective_seller_id === (int) auth()->id()
            : $this->accessService->canSellerEditPreinvoiceItems($order, auth()->user());
        $primaryActionLabel = match (true) {
            $canEdit && $hasInvoice => 'اصلاح فاکتور و ارسال مجدد',
            $canEdit && $statusKey === PreinvoiceOrder::STATUS_PENDING_FINANCE && $order->sales_stage === 'returned' => 'اصلاح و ارسال مجدد',
            $canEdit && $statusKey === PreinvoiceOrder::STATUS_DRAFT => 'ادامه ویرایش',
            $canEdit && $statusKey === PreinvoiceOrder::STATUS_RETURNED_TO_SALES => 'اصلاح و ارسال مجدد',
            $canEdit && $statusKey === PreinvoiceOrder::STATUS_RESERVATION_EXPIRED => 'بررسی و ثبت مجدد',
            $hasInvoice => 'مشاهده فاکتور',
            default => 'مشاهده',
        };
        $viewUrl = $hasInvoice ? route('vouchers.sales.show', $invoice->uuid) : route('preinvoice.my.show', $order->uuid);
        $editUrl = $canEdit
            ? ($hasInvoice
                ? route('preinvoice.my.invoice-correction.edit', $invoice->uuid)
                : route('preinvoice.draft.edit', $order->uuid))
            : null;
        $disabledReason = match (true) {
            $canEdit => null,
            $hasInvoice => 'فاکتور در وضعیت فعلی قابل اصلاح توسط فروشنده نیست.',
            ! in_array((string) $order->status, [PreinvoiceOrder::STATUS_DRAFT, PreinvoiceOrder::STATUS_RETURNED_TO_SALES, PreinvoiceOrder::STATUS_RESERVATION_EXPIRED], true) => 'وضعیت فعلی سند امکان ویرایش توسط فروشنده را نمی‌دهد.',
            ! $canEdit => 'شما مالک این پیش‌فاکتور نیستید یا مجوز ویرایش آن را ندارید.',
            default => null,
        };

        return [
            'bucket' => $bucket,
            'source' => $hasInvoice ? 'invoice' : 'preinvoice',
            'document_number' => $hasInvoice ? $invoice->uuid : $order->uuid,
            'document_type' => $hasInvoice ? 'invoice' : 'preinvoice',
            'preinvoice_uuid' => $order->uuid,
            'invoice_uuid' => $invoice?->uuid,
            'invoice_number' => $invoice?->uuid,
            'status_key' => $statusKey,
            'status_label' => $hasInvoice
                ? ($this->myInvoiceStatusLabels()[$statusKey] ?? Invoice::statusLabels()[$statusKey] ?? $statusKey)
                : ($order->sales_stage ? $order->status_label : ($this->myPreinvoiceStatusLabels()[$statusKey] ?? $order->status_label)),
            'status_group' => $hasInvoice ? 'invoice' : 'preinvoice',
            'customer_name' => $invoice?->customer_name ?: $order->customer?->display_name ?: $order->customer_name,
            'customer_mobile' => $invoice?->customer_mobile ?: $order->customer?->mobile ?: $order->customer_mobile,
            'items_count' => $itemsCount,
            'total_amount' => $totalAmount,
            'original_total_amount' => $originalTotalAmount,
            'paid_amount' => $paidAmount,
            'remaining_amount' => $remainingAmount,
            'payment_status' => $paymentStatus,
            'has_invoice' => $hasInvoice,
            'reservation_expires_at' => $reservationExpiresAt,
            'reservation_released_at' => $reservationReleasedAt,
            'reservation_is_expired' => $reservationIsExpired,
            'reservation_seconds_remaining' => $reservationSecondsRemaining,
            'show_reservation_timer' => $showReservationTimer,
            'has_items_changed' => $hasItemsChanged,
            'has_total_changed' => $hasInvoice && $totalAmount !== $originalTotalAmount,
            'total_difference' => $hasInvoice ? $totalAmount - $originalTotalAmount : 0,
            'is_shipped' => $hasInvoice && $statusKey === Invoice::STATUS_SHIPPED,
            'last_changed_at' => $invoice?->shipped_at ?: $invoice?->items_updated_at ?: $invoice?->status_changed_at ?: $invoice?->updated_at ?: $order->updated_at,
            'needs_action_label' => $needsActionMeta['label'],
            'needs_action_reason' => $needsActionMeta['reason'],
            'needs_action_message' => $needsActionMeta['message'],
            'return_by' => $needsActionMeta['by'],
            'return_at' => $needsActionMeta['at'],
            'return_reason' => $needsActionMeta['return_reason'],
            'return_note' => $needsActionMeta['note'],
            'return_unit' => $needsActionMeta['unit'],
            'can_edit' => $canEdit,
            'can_submit' => $canEdit,
            'primary_action_label' => $primaryActionLabel,
            'primary_action_url' => $editUrl ?: $viewUrl,
            'secondary_action_label' => $canEdit ? 'مشاهده' : null,
            'secondary_action_url' => $canEdit ? $viewUrl : null,
            'disabled_reason' => $disabledReason,
            'next_action_label' => $canEdit && !$hasInvoice && $order->sales_stage === 'returned'
                ? 'اصلاح و ارسال مجدد' : $this->myPreinvoiceNextActionLabel($hasInvoice, $statusKey),
            'view_url' => $viewUrl,
            'edit_url' => $editUrl,
            'print_url' => $hasInvoice
                ? route('invoices.print', $invoice->uuid)
                : route('preinvoice.my.show', ['uuid' => $order->uuid, 'mode' => 'customer']),
        ];
    }

    private function expireOverduePreinvoicesForCurrentSeller(): void
    {
        PreinvoiceOrder::query()
            ->where('created_by', auth()->id())
            ->where('status', PreinvoiceOrder::STATUS_PENDING_FINANCE)
            ->whereNotNull('stock_frozen_until')
            ->where('stock_frozen_until', '<=', now())
            ->whereDoesntHave('invoice')
            ->chunkById(100, function ($orders): void {
                foreach ($orders as $order) {
                    $this->reservationExpiryService->expireIfNeeded($order, auth()->user(), 'my_sales_page');
                }
            });
    }

    private function expireSellerFacingPreinvoiceIfOverdue(PreinvoiceOrder $order): void
    {
        $order->loadMissing('invoice:id,preinvoice_order_id');

        if ($order->invoice
            || $order->status !== PreinvoiceOrder::STATUS_PENDING_FINANCE
            || $order->stock_frozen_until === null
            || $order->stock_frozen_until->isFuture()) {
            return;
        }

        $this->reservationExpiryService->expireIfNeeded($order, auth()->user(), 'seller_direct_access');
    }

    private function labelsForMySalesTab(array $allowedStatuses): array
    {
        $labels = array_merge($this->myPreinvoiceStatusLabels(), $this->myInvoiceStatusLabels());

        return collect(array_merge($allowedStatuses['preinvoice'], $allowedStatuses['invoice']))
            ->mapWithKeys(fn ($status) => [$status => $labels[$status] ?? $status])
            ->all();
    }

    private function myNeedsActionMeta(PreinvoiceOrder $order, ?Invoice $invoice, bool $hasInvoice, string $statusKey): array
    {
        $empty = ['label' => null, 'reason' => null, 'message' => null, 'by' => null, 'at' => null, 'return_reason' => null, 'note' => null, 'unit' => null];

        if (!$hasInvoice && $statusKey === PreinvoiceOrder::STATUS_PENDING_FINANCE && $order->sales_stage === 'returned') {
            $last = collect($order->sales_history)->last();
            return [
                'label' => 'نیاز به اصلاح', 'reason' => 'ارجاع مدیر فروش',
                'message' => 'سند را تا پایان مهلت رزرو اولیه اصلاح و دوباره ارسال کنید.',
                'by' => $last['actor'] ?? null, 'at' => $order->updated_at,
                'return_reason' => $last['note'] ?? null, 'note' => null, 'unit' => 'مدیر فروش',
            ];
        }

        if (! $hasInvoice && $statusKey === PreinvoiceOrder::STATUS_RETURNED_TO_SALES) {
            return [
                'label' => 'نیاز به بررسی',
                'reason' => 'ارجاع مالی',
                'message' => 'این سند برای اصلاح به شما بازگردانده شده است.',
                'by' => null,
                'at' => $order->updated_at,
                'return_reason' => $order->warehouse_reject_reason ?: null,
                'note' => $order->warehouse_review_note ?: null,
                'unit' => 'مالی',
            ];
        }

        if (! $hasInvoice && $statusKey === PreinvoiceOrder::STATUS_RETURNED_TO_WAREHOUSE) {
            return [
                'label' => 'نیاز به بررسی',
                'reason' => 'ارجاع انبار',
                'message' => 'این سند از فرایند انبار برای بررسی یا اصلاح به شما بازگردانده شده است.',
                'by' => $order->warehouseReviewer?->name,
                'at' => $order->warehouse_reviewed_at ?: $order->updated_at,
                'return_reason' => $order->warehouse_reject_reason ?: null,
                'note' => $order->warehouse_review_note ?: null,
                'unit' => 'انبار',
            ];
        }

        if (! $hasInvoice && $statusKey === PreinvoiceOrder::STATUS_RESERVATION_EXPIRED) {
            return [
                'label' => 'نیاز به بررسی',
                'reason' => 'رزرو منقضی',
                'message' => 'رزرو موجودی این سند منقضی شده و نیازمند بررسی است.',
                'by' => null,
                'at' => $order->stock_released_at ?: $order->updated_at,
                'return_reason' => 'رزرو موجودی منقضی شده',
                'note' => null,
                'unit' => 'سیستم',
            ];
        }

        if ($hasInvoice && $statusKey === Invoice::STATUS_RETURNED_TO_SALES_AFTER_COLLECTION) {
            return [
                'label' => 'نیازمند اصلاح و ثبت نهایی',
                'reason' => 'ارجاع مالی پس از جمع‌آوری',
                'message' => 'این فاکتور از مالی ارجاع شده است. آن را بررسی کنید و پس از اصلاح یا تأیید بدون تغییر، برای تأیید مجدد مالی بفرستید.',
                'by' => $invoice?->statusChangedByUser?->name,
                'at' => $invoice?->status_changed_at ?: $invoice?->updated_at,
                'return_reason' => $invoice?->collection_note ?: null,
                'note' => $invoice?->collection_note ?: null,
                'unit' => 'مالی',
            ];
        }

        return $empty;
    }

    private function myPreinvoiceStatusLabels(): array
    {
        return array_merge(PreinvoiceOrder::statusLabels(), [
            MySalesDocumentsService::MANAGER_REVIEW => 'در انتظار مدیر فروش',
            MySalesDocumentsService::MANAGER_RETURN => 'برگشت از مدیر فروش',
            PreinvoiceOrder::STATUS_DRAFT => 'پیش‌نویس',
            PreinvoiceOrder::STATUS_PENDING_FINANCE => 'در انتظار تایید مالی',
            PreinvoiceOrder::STATUS_RETURNED_TO_SALES => 'برگشت‌خورده از مالی',
            PreinvoiceOrder::STATUS_RESERVATION_EXPIRED => 'رزرو منقضی‌شده',
            PreinvoiceOrder::STATUS_CANCELLED_BY_FINANCE => 'کنسل‌شده توسط مالی',
        ]);
    }

    private function myInvoiceStatusLabels(): array
    {
        return array_merge(Invoice::statusLabels(), [
            Invoice::STATUS_PENDING_COLLECTION => 'در صف جمع‌آوری انبار',
            Invoice::STATUS_WAREHOUSE_RECEIVED => 'دریافت‌شده توسط انبار',
            Invoice::STATUS_COLLECTING => 'در حال جمع‌آوری',
            Invoice::STATUS_PENDING_FINANCE_REAPPROVAL => 'در انتظار تایید مجدد مالی',
            Invoice::STATUS_READY_TO_SHIP => 'آماده ارسال بار',
            Invoice::STATUS_SHIPPED => 'ارسال‌شده',
            Invoice::STATUS_RETURNED_TO_SALES_AFTER_COLLECTION => 'برگشت‌خورده پس از جمع‌آوری',
        ]);
    }

    private function myPreinvoiceNextActionLabel(bool $hasInvoice, string $status): string
    {
        if ($hasInvoice) {
            return $status === Invoice::STATUS_RETURNED_TO_SALES_AFTER_COLLECTION ? 'اصلاح و ثبت نهایی برای تأیید مجدد مالی' : 'مشاهده فاکتور فقط‌خواندنی';
        }

        return match ($status) {
            PreinvoiceOrder::STATUS_DRAFT => 'ویرایش / ثبت نهایی',
            PreinvoiceOrder::STATUS_RETURNED_TO_SALES => 'ویرایش و ارسال مجدد',
            PreinvoiceOrder::STATUS_RESERVATION_EXPIRED => 'ویرایش و ثبت مجدد',
            default => 'مشاهده',
        };
    }

    public function myShow(string $uuid, Request $request, SalesPrintDocumentService $printService)
    {
        abort_unless(auth()->check(), 403);

        $order = PreinvoiceOrder::query()
            ->with([
                'items.product',
                'items.variant.modelList',
                'items.variant.color',
                'creator:id,name',
                'warehouseReviewer:id,name',
                'reviews.user:id,name',
                'activityLogs.user:id,name',
                'warehouseReviewItemLogs.user:id,name',
                'invoice:id,uuid,preinvoice_order_id,status,created_at',
            ])
            ->where('uuid', $uuid)
            ->where('created_by', auth()->id())
            ->firstOrFail();

        $this->expireSellerFacingPreinvoiceIfOverdue($order);
        $order->refresh()->load([
            'items.product',
            'items.variant.modelList',
            'items.variant.color',
            'creator:id,name',
            'warehouseReviewer:id,name',
            'reviews.user:id,name',
            'activityLogs.user:id,name',
            'warehouseReviewItemLogs.user:id,name',
            'invoice:id,uuid,preinvoice_order_id,status,created_at',
        ]);

        if ($request->query('download') === 'pdf') {
            $printData = $printService->preinvoiceData($order, 'customer');
            return view('prints.preinvoice-customer-browser-pdf', compact('printData'));
        }

        if ($request->has('print') || $request->has('mode')) {
            $mode = $request->query('mode', $request->query('print'));
            $printData = $printService->preinvoiceData($order, $mode === 'warehouse' ? 'warehouse' : 'customer');

            return view('prints.invoice', compact('printData'));
        }

        $documentAction = $this->buildMyPreinvoiceSummary($order);

        $timeline = app(\App\Services\PreinvoiceTimelineService::class)->entries($order);
        return view('archive.preinvoice-show', compact('order', 'documentAction', 'timeline'));
    }
    public function saveDraft(Request $request)
    {
        abort_unless(auth()->check(), 403);

        $intent = (string) $request->input('intent', 'submit');
        if ($intent === 'draft') {
            return $this->saveTrueDraftFromRequest($request);
        }

        return $this->submitPreinvoiceFromRequest($request);
    }

    public function autosave(PreinvoiceAutosaveRequest $request)
    {
        $validated = $request->validated();
        if (SalesWorkflow::enabled()) {
            $this->assertSellerDiscountsDisabled($validated);
        }
        $editingExistingDraft = (bool) ($validated['edit_existing_draft'] ?? false);
        if ($editingExistingDraft && empty($validated['draft_uuid'])) {
            throw ValidationException::withMessages([
                'draft_uuid' => 'شناسه پیش‌نویس برای ذخیره خودکار الزامی است.',
            ]);
        }

        $order = ReservationSideEffects::transaction(function () use ($validated, $editingExistingDraft) {
            // Serialize first saves too: there may not yet be a draft row to lock.
            auth()->user()->newQuery()->whereKey(auth()->id())->lockForUpdate()->firstOrFail();
            $order = null;
            if (! empty($validated['draft_uuid'])) {
                $query = PreinvoiceOrder::query()
                    ->where('uuid', $validated['draft_uuid'])
                    ->where('created_by', auth()->id())
                    ->where('status', PreinvoiceOrder::STATUS_DRAFT);

                if (! $editingExistingDraft) {
                    $query->where('is_auto_draft', true);
                }

                $order = $query->lockForUpdate()->first();

                abort_unless($order, 409, 'پیش‌نویس دیگر قابل ذخیره خودکار نیست؛ نسخه ذخیره‌شده را بازیابی کنید.');

                if ($editingExistingDraft) {
                    $hasInvoice = $order->invoice()->exists();
                    $hasOfficialReservation = PreinvoiceDraftReservation::query()
                        ->where('preinvoice_order_id', $order->id)
                        ->where('reservation_scope', 'official')
                        ->whereNull('released_at')
                        ->whereNull('release_reason')
                        ->where('quantity', '>', 0)
                        ->exists();

                    if ($hasInvoice || $hasOfficialReservation) {
                        throw ValidationException::withMessages([
                            'preinvoice' => 'این سند دیگر یک پیش‌نویس عادی بدون رزرو رسمی نیست و ذخیره خودکار روی آن انجام نشد.',
                        ]);
                    }
                }
            }

            if (! $order) {
                $tokenAlreadyUsed = PreinvoiceOrder::query()
                    ->where('created_by', auth()->id())
                    ->where('draft_token', $validated['reservation_token'])
                    ->exists();
                abort_if($tokenAlreadyUsed, 409, 'این فرم قبلاً ذخیره شده است؛ قبل از ادامه نسخه سرور را بازیابی کنید.');
            } else {
                $order->load('items');
                if (! hash_equals($this->autosaveVersion($order), (string) ($validated['base_version'] ?? ''))) {
                    throw new HttpResponseException(response()->json([
                        'ok' => false,
                        'code' => 'draft_version_conflict',
                        'message' => 'نسخه جدیدتری از پیش‌نویس ذخیره شده است؛ برای جلوگیری از حذف اطلاعات، ابتدا آن را بازیابی کنید.',
                        'draft_uuid' => $order->uuid,
                        'server_version' => $this->autosaveVersion($order),
                        'saved_at' => optional($order->auto_saved_at ?? $order->updated_at)->toIso8601String(),
                    ], 409));
                }
            }

            $previousDraftToken = (string) ($order?->draft_token ?? '');
            $draftToken = trim($previousDraftToken);
            if ($draftToken === '') {
                $draftToken = trim((string) ($validated['reservation_token'] ?? ''));
            }

            // Omitted optional fields are not instructions to erase existing data.
            $suppliedFields = array_keys($validated);
            $validated += $order ? $order->only([
                'customer_id', 'customer_address', 'description', 'payment_terms_note',
                'province_id', 'city_id', 'shipping_id', 'shipping_price',
                'discount_amount', 'discount_breakdown', 'invoice_discount_type', 'invoice_discount_value',
            ]) : [];

            $customer = $this->resolveCustomer($validated, $order);
            $shippingId = $this->validatedShippingId($validated);
            $attrs = [
                'created_by' => auth()->id(),
                'seller_id' => auth()->user()?->is_seller ? auth()->id() : null,
                'status' => PreinvoiceOrder::STATUS_DRAFT,
                'customer_id' => $customer?->id,
                'customer_name' => $this->orderCustomerName($validated, $customer),
                'customer_mobile' => $this->orderCustomerMobile($validated, $customer),
                'customer_address' => $this->orderCustomerAddress($validated, $customer, $shippingId),
                'description' => $this->orderDescription($validated),
                'payment_terms_note' => $this->orderPaymentTermsNote($validated),
                'province_id' => $this->orderProvinceId($validated, $customer, $shippingId),
                'city_id' => $this->orderCityId($validated, $customer, $shippingId),
                'shipping_id' => $shippingId,
                'shipping_price' => $shippingId ? (int) $this->resolveShippingPrice($shippingId) : 0,
                'discount_amount' => (int) ($validated['discount_amount'] ?? 0),
                'discount_breakdown' => $this->decodeDiscountBreakdown($validated['discount_breakdown'] ?? null),
                'invoice_discount_type' => $validated['invoice_discount_type'] ?? null,
                'invoice_discount_value' => $validated['invoice_discount_value'] ?? 0,
                'stock_frozen_until' => null,
                'stock_released_at' => null,
                'is_auto_draft' => $order ? (bool) $order->is_auto_draft : true,
                'auto_saved_at' => now(),
                'draft_token' => $draftToken !== '' ? $draftToken : null,
                ];

            foreach (['customer_address', 'province_id', 'city_id'] as $field) {
                if ($order && ! in_array($field, $suppliedFields, true) && ! in_array('shipping_id', $suppliedFields, true)) {
                    $attrs[$field] = $order->{$field};
                }
            }

            $candidateTotal = $this->autosaveCandidateTotal($validated, (int) $attrs['shipping_price']);
            if ($order && ! $editingExistingDraft) {
                $this->guardAutosaveSnapshot($order, $validated, $attrs, $candidateTotal);
            }

            if (! $order) {
                $order = PreinvoiceOrder::create($attrs + [
                        'uuid' => DocumentCodeGenerator::generateUnique5DigitCode(PreinvoiceOrder::class),
                        'total_price' => $candidateTotal,
                    ]);
            } else {
                $order->update($attrs + ['total_price' => $candidateTotal]);
            }

            app(\App\Services\CustomerSaleAuthorization::class)->bind($order, auth()->user(), $validated['sale_authorization_context'] ?? null);

            $reservationResult = $this->draftReservationService->syncReservationRows(
                $draftToken, (int) auth()->id(),
                $validated['products'] ?? [], false, $order->uuid
            );
            if (!empty($reservationResult['skipped'])) {
                throw ValidationException::withMessages(['products' => 'توکن پیش‌نویس به سند دیگری متصل است؛ سند را دوباره باز کنید.']);
            }
            $effectiveDraftToken = trim((string) ($reservationResult['token'] ?? $draftToken));
            if ($effectiveDraftToken !== '') {
                // syncReservationRows may rotate a stale/conflicting token on a separately
                // loaded order instance. Keep this instance in sync for the autosave response.
                $order->setAttribute('draft_token', $effectiveDraftToken);
            }
                $existingItems = $order->items()->get()->keyBy(fn ($item) => \App\Services\SalesWarehouseSource::key((int)$item->product_id,(int)$item->variant_id,$item->source_warehouse_id));
            $products = array_map(function ($row) use ($existingItems) {
                $row['item_id'] = $existingItems->get(\App\Services\SalesWarehouseSource::key((int)$row['id'],(int)$row['variety_id'],$row['source_warehouse_id'] ?? null))?->id;
                return $row;
            }, $validated['products'] ?? []);
            $this->syncItems($order, $products, true);
            $this->preinvoiceDiscountService->applyToOrder($order->fresh('items'), $validated);
            $order->update(['total_price' => $this->calculateOrderTotal($order->fresh('items'))]);
            app(\App\Services\SalesQuotaApprovalService::class)->invalidateForChangedOrder($order);

            return $order->fresh('items.product', 'items.variant');
        });

        return response()->json([
            'ok' => true,
            'uuid' => $order->uuid,
            'version' => $this->autosaveVersion($order),
            'saved_at' => optional($order->auto_saved_at)->toIso8601String(),
            'draft_token' => $order->draft_token,
            'stocktake_warning' => app(\App\Services\InventoryCountFreezeService::class)
                ->salesWarning($order->items->pluck('product_id')->all()),
        ]);
    }

    private function autosaveVersion(PreinvoiceOrder $order): string
    {
        $order->loadMissing('items');

        // Include row identities as well as timestamps: updated_at has second precision.
        return hash('sha256', json_encode([
            $order->getAttributes(),
            $order->items->map(fn ($item) => $item->getAttributes())->all(),
        ], JSON_THROW_ON_ERROR));
    }

    private function autosaveCandidateTotal(array $payload, int $shipping): int
    {
        $items = collect($payload['products'])->map(fn ($row, $index) => (object) [
            'id' => $index + 1,
            'product_id' => (int) $row['id'],
            'quantity' => (int) $row['quantity'],
            'price' => (int) $row['price'],
        ]);
        $breakdown = $this->decodeDiscountBreakdown($payload['discount_breakdown'] ?? null) ?? [];

        try {
            SalesDocumentTotals::calculate($items);
            $allocation = app(ProductDiscountAllocator::class)->allocate($items, $breakdown['groups'] ?? []);
            foreach ($items as $item) {
                $item->line_discount_amount = $allocation['lines'][$item->id] ?? 0;
            }
            $base = SalesDocumentTotals::calculate($items)['subtotal_after_product_discount'];
            $type = $breakdown['order_discount_type'] ?? $payload['invoice_discount_type'] ?? 'amount';
            $value = \App\Support\DiscountMath::value($type, $breakdown['order_discount_value'] ?? $payload['invoice_discount_value'] ?? 0);
            $discount = \App\Support\DiscountMath::amount($base, $type, $value);

            return (int) SalesDocumentTotals::calculate($items, $discount, $shipping)['grand_total'];
        } catch (\DomainException $exception) {
            throw ValidationException::withMessages(['products' => 'مبلغ اقلام از محدوده مجاز بیشتر است.']);
        }
    }

    private function guardAutosaveSnapshot(PreinvoiceOrder $order, array $payload, array $attrs, int $total): void
    {
        $incoming = collect($payload['products'])->keyBy(fn($row)=>\App\Services\SalesWarehouseSource::key((int)$row['id'],(int)$row['variety_id'],$row['source_warehouse_id'] ?? null));
        $reduced = $incoming->count() < $order->items->count() || $total < (int) $order->total_price;

        foreach ($order->items->groupBy(fn($item)=>\App\Services\SalesWarehouseSource::key((int)$item->product_id,(int)$item->variant_id,$item->source_warehouse_id)) as $variantId => $items) {
            $row = $incoming->get($variantId);
            if (! $row || (int) $row['quantity'] < (int) $items->sum('quantity') || (int) $row['price'] < (int) $items->max('price')) {
                $reduced = true;
            }
        }
        foreach (['customer_id', 'customer_name', 'customer_mobile', 'customer_address', 'province_id', 'city_id', 'description', 'payment_terms_note'] as $field) {
            $old = trim((string) $order->{$field});
            $new = trim((string) ($attrs[$field] ?? ''));
            if ($old !== '' && ($new === '' || mb_strlen($new) < mb_strlen($old) || (str_ends_with($field, '_id') && $old !== $new))) {
                $reduced = true;
            }
        }

        if (! $reduced) {
            return;
        }

        $confirmationPayload = $payload;
        unset($confirmationPayload['action'], $confirmationPayload['confirmation_token']);
        ksort($confirmationPayload);
        // The confirmation cannot authorize another payload, owner, or snapshot version.
        $token = hash_hmac('sha256', json_encode([
            auth()->id(), $this->autosaveVersion($order), $confirmationPayload,
        ], JSON_THROW_ON_ERROR), (string) config('app.key'));

        if (($payload['action'] ?? 'autosave') === 'confirm_changes'
            && hash_equals($token, (string) ($payload['confirmation_token'] ?? ''))) {
            return;
        }

        throw new HttpResponseException(response()->json([
            'ok' => false,
            'code' => 'snapshot_reduction',
            'message' => 'اطلاعات ارسالی از پیش‌نویس قبلی کمتر است؛ نسخه قبلی حفظ شد. کاهش نیاز به تأیید صریح دارد.',
            'confirmation_token' => $token,
        ], 422));
    }

    public function latestAutosave(Request $request)
    {
        abort_unless(auth()->check(), 403);
        $order = PreinvoiceOrder::query()
            ->with(['items.product:id,name,short_barcode,code,sku,price', 'items.variant:id,product_id,variant_name,stock,reserved,sell_price'])
            ->where('created_by', auth()->id())
            ->where('status', PreinvoiceOrder::STATUS_DRAFT)
            ->where('is_auto_draft', true)
            ->when($request->filled('draft_uuid'), fn ($query) => $query->where('uuid', (string) $request->query('draft_uuid')))
            ->latest('auto_saved_at')
            ->first();

        if (! $order) {
            return response()->json(['ok' => true, 'draft' => null]);
        }

        return response()->json(['ok' => true, 'draft' => [
            'uuid' => $order->uuid,
            'version' => $this->autosaveVersion($order),
            'draft_token' => $order->draft_token,
            'saved_at' => optional($order->auto_saved_at ?? $order->updated_at)->toIso8601String(),
            'customer' => ['id' => $order->customer_id, 'name' => $order->customer_name, 'mobile' => $order->customer_mobile],
            'payment_terms_note' => $order->payment_terms_note,
            'discount' => ['type' => $order->invoice_discount_type ?: data_get($order->discount_breakdown, 'order_discount_type', 'amount'), 'value' => ($order->invoice_discount_value ?? data_get($order->discount_breakdown, 'order_discount_value', 0))],
            'discount_breakdown' => $order->discount_breakdown,
            'items' => $order->items->map(fn ($item) => [
                'product_id' => (int) $item->product_id,
                'variant_id' => (int) $item->variant_id,
            'source_warehouse_id' => $item->source_warehouse_id,
                'quantity' => (int) $item->quantity,
                'price' => (int) $item->price,
                'available' => (int) ($item->variant?->stock ?? 0),
                'stock_warning' => (int) ($item->variant?->stock ?? 0) < (int) $item->quantity,
                'line_discount_amount' => (int) ($item->line_discount_amount ?? 0),
                'product' => ['id' => $item->product_id, 'title' => $item->product?->name, 'sku' => $item->product?->short_barcode],
            ])->values(),
        ]]);
    }

    public function deleteMyDraft(string $uuid, Request $request)
    {
        abort_unless(auth()->check(), 403);
        // This project's global CSRF exceptions include all paths. Protect this destructive action explicitly.
        abort_unless($request->hasSession() && $request->session()->token()
                     && hash_equals((string) $request->session()->token(), (string) $request->input('_token')), 419);

        ReservationSideEffects::transaction(function () use ($uuid) {
            auth()->user()->newQuery()->whereKey(auth()->id())->lockForUpdate()->firstOrFail();
            $order = PreinvoiceOrder::query()->where('uuid', $uuid)
                ->where('created_by', auth()->id())->lockForUpdate()->firstOrFail();
            if ($order->status !== PreinvoiceOrder::STATUS_DRAFT || $order->invoice()->exists()) {
                throw ValidationException::withMessages(['draft' => 'فقط پیش‌نویس شخصی بدون فاکتور قابل حذف است. وضعیت سند تغییر کرده است.']);
            }
            $token = (string) ($order->draft_token ?? '');
            if ($token !== '') {
                $foreignActive = PreinvoiceDraftReservation::query()->where('token', $token)
                    ->whereNull('released_at')->whereNull('release_reason')
                    ->where(function ($query) use ($order) {
                        $query->where('user_id', '!=', auth()->id())->orWhereNull('user_id')
                            ->orWhere(function ($linked) use ($order) {
                                $linked->whereNotNull('preinvoice_order_id')->where('preinvoice_order_id', '!=', $order->id);
                            });
                    })->exists();
                if ($foreignActive) {
                    throw ValidationException::withMessages(['draft' => 'رزرو این پیش‌نویس به سند یا کاربر دیگری متصل است؛ حذف انجام نشد.']);
                }
            }
            $this->reservationService->releaseOfficialReservationsForOrder(
                $order, 'draft_discarded', 'حذف پیش‌نویس توسط صاحب سند.', auth()->user()
            );
            if ($token !== '') {
                $this->draftReservationService->releaseTokenReservations(
                    $token, (int) auth()->id(), 'draft_discarded', 'حذف پیش‌نویس از فهرست پیش‌نویس‌های من.'
                );
            }
            $remaining = PreinvoiceDraftReservation::query()->where('preinvoice_order_id', $order->id)
                ->whereNull('released_at')->whereNull('release_reason')->where('quantity', '>', 0)->exists();
            if ($remaining) {
                throw ValidationException::withMessages(['draft' => 'رزرو فعال سند آزاد نشد؛ پیش‌نویس حذف نشد.']);
            }
            ActivityLogger::log('preinvoice_draft_deleted', $order, 'پیش‌نویس توسط صاحب سند حذف شد.', [
                'uuid' => $order->uuid, 'created_by' => $order->created_by,
                'items' => $order->items()->get()->map->getAttributes()->all(),
            ]);
            $order->items()->delete();
            $order->delete();
        });
        return redirect()->route('preinvoice.my.index', ['tab' => 'drafts'])
            ->with('success', 'پیش‌نویس حذف و موجودی رزروشده آن آزاد شد.');
    }

    public function discardAutosave(string $uuid)
    {
        abort_unless(auth()->check(), 403);
        $order = PreinvoiceOrder::query()
            ->where('uuid', $uuid)
            ->where('created_by', auth()->id())
            ->where('status', PreinvoiceOrder::STATUS_DRAFT)
            ->where('is_auto_draft', true)
            ->firstOrFail();

        DB::transaction(function () use ($order) {
            if ($order->draft_token) {
                $this->draftReservationService->releaseTokenReservations(
                    (string) $order->draft_token,
                    (int) auth()->id(),
                    'draft_discarded',
                    'پیش‌نویس خودکار حذف شد؛ رزرو موقت آزاد شد.'
                );
            }
            $order->delete();
        });

        return response()->json(['ok' => true]);
    }

    public function heartbeatReservations(Request $request)
    {
        abort_unless(auth()->check(), 403);
        $data = $request->validate(['token' => 'required|uuid', 'browser_session_id' => 'nullable|string|max:100']);
        $count = $this->draftReservationService->heartbeat($data['token'], (int) auth()->id(), $data['browser_session_id'] ?? null);

        return response()->json(['ok' => true, 'updated' => $count]);
    }

    public function releaseReservationToken(Request $request)
    {
        abort_unless(auth()->check(), 403);
        $data = $request->validate(['token' => 'nullable|uuid', 'reservation_token' => 'nullable|uuid']);
        $token = $data['token'] ?? $data['reservation_token'] ?? null;
        if (! $token) {
            return response()->json(['ok' => true, 'released' => []]);
        }

        $savedDraftOwnsToken = PreinvoiceOrder::query()
            ->where('draft_token', $token)
            ->where('created_by', auth()->id())
            ->where('status', PreinvoiceOrder::STATUS_DRAFT)
            ->whereDoesntHave('invoice')
            ->exists();if ($savedDraftOwnsToken) {
                return response()->json(['ok' => true, 'released' => [], 'retained_for_draft' => true]);}

        return response()->json(['ok' => true] + $this->draftReservationService->releaseTokenReservations($token, (int) auth()->id(), 'temporary_session_lost', 'صفحه پیش‌فاکتور بسته یا رفرش شد؛ رزرو موقت آزاد شد.'));
    }

    private function releaseTemporaryDraftTokens(array $tokens, string $reason, string $note): void
    {
        if (! auth()->check()) {
            return;
        }

        foreach (array_values(array_unique(array_filter(array_map(
            fn ($token) => trim((string) $token),
            $tokens
        )))) as $token) {
            $this->draftReservationService->releaseTokenReservations(
                $token,
                (int) auth()->id(),
                $reason,
                $note
            );
        }
    }

    private function submitPreinvoiceFromRequest(Request $request)
    {
        // Structural validation happens first; authoritative stock validation/reservation
        // happens under row locks inside the submission transaction below.
        $validated = $this->validateDraftPayload($request, false);
        $submissionToken = trim((string) ($validated['reservation_token'] ?? ''));
        if ($submissionToken === '') {
            throw ValidationException::withMessages([
                'preinvoice' => 'شناسه یکتای ثبت نهایی موجود نیست؛ صفحه را تازه‌سازی کنید و دوباره تلاش کنید.',
            ]);
        }

        $reservationMeta = ReservationSideEffects::transaction(function () use ($validated, $submissionToken, $request) {
            app(\App\Services\InventoryCountFreezeService::class)->fence();
            auth()->user()->newQuery()->whereKey(auth()->id())->lockForUpdate()->firstOrFail();

            $existingOrder = PreinvoiceOrder::query()
                ->where('created_by', auth()->id())
                ->where('submission_token', $submissionToken)
                ->first();
            if ($existingOrder) {
                if ($existingOrder->status === PreinvoiceOrder::STATUS_DRAFT) {
                    $existingOrder->loadMissing('items');
                    $existingRows = $existingOrder->items->map(fn ($item) => ['id' => (int) $item->product_id])->all();
                    $message = $this->blockedCountSubmissionMessage($existingRows)
                        ?? 'این پیش‌فاکتور در وضعیت پیش‌نویس است. همان سند را باز کنید، اقلام را بررسی و دوباره ارسال کنید.';
                    return ['stocktake_draft_response' => redirect()->route('preinvoice.draft.edit', $existingOrder->uuid)
                        ->with('preinvoice_submit_succeeded', true)->with('warning', $message)];
                }
                return ['expires_at' => $existingOrder->stock_frozen_until];
            }

            if ($message = $this->blockedCountSubmissionMessage($validated['products'])) {
                return ['stocktake_draft_response' => $this->saveTrueDraftFromRequest($request, $message)];
            }

            $reservationToken = $validated['reservation_token'] ?? null;
            if ($reservationToken && PreinvoiceDraftReservation::query()
                    ->where('token', $reservationToken)
                    ->where('user_id', auth()->id())
                    ->whereNotNull('preinvoice_order_id')
                    ->exists()) {
                throw ValidationException::withMessages([
                    'preinvoice' => 'این درخواست قبلاً ثبت نهایی شده است. برای جلوگیری از ثبت تکراری، صفحه پیش‌فاکتورها را بررسی کنید.',
                ]);
            }
            $this->assertDraftItemsSellableForSubmission($validated['products']);
            $customer = $this->resolveCustomer($validated);
            $shippingId = $this->validatedShippingId($validated);
            $reservationMeta = $this->reservationExpirationForCustomer($customer);

            $quota = app(SalesLimitGuard::class);
            $lockedRules = $quota->lockRules();
            $order = $this->editableAutosaveOrder($validated['autosave_uuid'] ?? null);
            $orderAttrs = [
                'created_by' => auth()->id(),
                'seller_id' => auth()->user()?->is_seller ? auth()->id() : null,
                'status' => PreinvoiceOrder::STATUS_PENDING_FINANCE,

                'customer_id' => $customer?->id,
                'customer_name' => $this->orderCustomerName($validated, $customer),
                'customer_mobile' => $this->orderCustomerMobile($validated, $customer),
                'customer_address' => $this->orderCustomerAddress($validated, $customer, $shippingId),
                'description' => $this->orderDescription($validated),
                'payment_terms_note' => $this->orderPaymentTermsNote($validated),
                'province_id' => $this->orderProvinceId($validated, $customer, $shippingId),
                'city_id' => $this->orderCityId($validated, $customer, $shippingId),

                'shipping_id' => $shippingId,
                'shipping_price' => $shippingId ? (int) $this->resolveShippingPrice($shippingId) : 0,
                'discount_amount' => (int) ($validated['discount_amount'] ?? 0),
                'total_price' => 0,
                'stock_frozen_until' => null,
                'stock_released_at' => null,
                'is_auto_draft' => false,
                'submission_token' => $submissionToken,
            ];
            if ($order) {
                $order->items()->delete();
                $order->update($orderAttrs);
            } else {
                $order = PreinvoiceOrder::create($orderAttrs + ['uuid' => DocumentCodeGenerator::generateUnique5DigitCode(PreinvoiceOrder::class)]);
            }

            app(\App\Services\CustomerSaleAuthorization::class)->bind($order, auth()->user(), $validated['sale_authorization_context'] ?? null);
            $this->syncItems($order, $validated['products']);
            $this->preinvoiceDiscountService->applyToOrder($order->fresh('items'), $validated);

            // Replace any temporary hold with one official reservation atomically.
            $this->releaseTemporaryDraftTokens(
                [$validated['reservation_token'] ?? null, $order->draft_token],
                SalesWorkflow::enabled() ? 'submitted_to_manager' : 'submitted_to_finance',
                'رزرو موقت قدیمی پیش از ایجاد رزرو رسمی آزاد شد.'
            );
            $quota->check($order, $lockedRules);
            app(\App\Services\SalesQuotaApprovalService::class)->invalidateForChangedOrder($order);
            $this->syncPreinvoiceReservations($order->fresh('items'), false, $reservationMeta);
            $order->update([
                'total_price' => $this->calculateOrderTotal($order->fresh('items')),
                'stock_frozen_until' => $reservationMeta['expires_at'],
                'stock_released_at' => null,
            ]);

            if (SalesWorkflow::enabled()) {
                $this->sendToSalesManager($order, $validated['sales_note']);
                return $reservationMeta;
            }

            $this->notificationService->notifyRoleAfterCommit(
                'finance',
                'preinvoice_submitted',
                'پیش‌فاکتور جدید در انتظار تایید مالی',
                "پیش‌فاکتور مشتری {$order->customer_name} با مبلغ " . Currency::formatRialNumber($order->total_price) . " ریال ثبت نهایی شد و آماده بررسی مالی است.",
                route('preinvoice.draft.finance', $order->uuid),
                ['level' => 'info', 'priority' => 'important', 'data' => ['document_type' => 'پیش‌فاکتور'], 'notifiable_type' => PreinvoiceOrder::class, 'notifiable_id' => $order->id, 'unique_key' => "finance_preinvoice_ready:{$order->id}"]
            );

            return $reservationMeta;
        });

        if (isset($reservationMeta['stocktake_draft_response'])) return $reservationMeta['stocktake_draft_response'];

        return redirect()->route('preinvoice.create')
            ->with('preinvoice_submit_succeeded', true)
            ->with('success', $this->finalSubmitSuccessMessage($reservationMeta));
    }

    private function saveTrueDraftFromRequest(Request $request, ?string $stocktakeWarning = null)
    {
        $validated = $this->validateDraftPayload($request, false);
        if (SalesWorkflow::enabled() && isset($validated['sales_note'])) {
            $validated['payment_terms_note'] = $validated['sales_note'];
        }

        $order = DB::transaction(function () use ($validated, &$stocktakeWarning) {
            app(\App\Services\InventoryCountFreezeService::class)->fence();
            $stocktakeWarning ??= $this->blockedCountSubmissionMessage($validated['products']);
            $customer = $this->resolveCustomer($validated);
            $shippingId = $this->validatedShippingId($validated);

            $order = $this->editableAutosaveOrder($validated['autosave_uuid'] ?? null);
            $draftToken = trim((string) ($order?->draft_token ?? ''));
            if ($draftToken === '') {
                $draftToken = trim((string) ($validated['reservation_token'] ?? ''));
            }if ($draftToken === '') {
                $draftToken = (string) Str::uuid();
            }
            $orderAttrs = [
                'created_by' => auth()->id(),
                'seller_id' => auth()->user()?->is_seller ? auth()->id() : null,
                'status' => PreinvoiceOrder::STATUS_DRAFT,

                'customer_id' => $customer?->id,
                'customer_name' => $this->orderCustomerName($validated, $customer),
                'customer_mobile' => $this->orderCustomerMobile($validated, $customer),
                'customer_address' => $this->orderCustomerAddress($validated, $customer, $shippingId),
                'description' => $this->orderDescription($validated),
                'payment_terms_note' => $this->orderPaymentTermsNote($validated),
                'province_id' => $this->orderProvinceId($validated, $customer, $shippingId),
                'city_id' => $this->orderCityId($validated, $customer, $shippingId),

                'shipping_id' => $shippingId,
                'shipping_price' => $shippingId ? (int) $this->resolveShippingPrice($shippingId) : 0,
                'discount_amount' => (int) ($validated['discount_amount'] ?? 0),
                'total_price' => 0,
                'stock_frozen_until' => null,
                'stock_released_at' => null,
                'is_auto_draft' => false,
                'auto_saved_at' => null,
                'draft_token' => $draftToken,
            ];
            if ($order) {
                $order->items()->delete();
                $order->update($orderAttrs);
            } else {
                $order = PreinvoiceOrder::create($orderAttrs + ['uuid' => DocumentCodeGenerator::generateUnique5DigitCode(PreinvoiceOrder::class)]);
            }

            app(\App\Services\CustomerSaleAuthorization::class)->bind($order, auth()->user(), $validated['sale_authorization_context'] ?? null);
            $this->syncItems($order, $validated['products']);
            $this->preinvoiceDiscountService->applyToOrder($order->fresh('items'), $validated);
            $order->update([
                'total_price' => $this->calculateOrderTotal($order),
                'stock_frozen_until' => null,
                'stock_released_at' => null,
            ]);

            $reservationResult = $this->draftReservationService->syncReservationRows(
                $draftToken,
                (int) auth()->id(),
                $validated['products'],
                $this->isInPersonShippingId($shippingId),
                $order->uuid,
            );
            if (! empty($reservationResult['skipped'])) {
                throw ValidationException::withMessages([
                    'products' => 'توکن پیش‌نویس به سند دیگری متصل است؛ سند را دوباره باز کنید.',
                ]);
            }
            app(\App\Services\SalesQuotaApprovalService::class)->invalidateForChangedOrder($order);
            ActivityLogger::log('preinvoice_draft_saved', $order->fresh(), 'پیش‌فاکتور به صورت پیش‌نویس ذخیره شد.', [
                'user_id' => auth()->id(),
                'preinvoice_id' => $order->id,
                'preinvoice_uuid' => $order->uuid,
                'status' => PreinvoiceOrder::STATUS_DRAFT,
            ]);
            if ($stocktakeWarning !== null) {
                $order->reviews()->create([
                    'user_id' => auth()->id(), 'action' => 'stocktake_freeze_submission',
                    'reason' => $stocktakeWarning,
                    'before_items' => ['status' => 'submission_requested'],
                    'after_items' => ['status' => PreinvoiceOrder::STATUS_DRAFT],
                ]);
            }

            return $order;
        });

        return redirect()->route('preinvoice.draft.edit', $order->uuid)
            ->with('preinvoice_submit_succeeded', true)
            ->with($stocktakeWarning !== null ? 'warning' : 'success',
                $stocktakeWarning ?? '✅ پیش‌فاکتور به صورت پیش‌نویس ذخیره شد و موجودی آن رزرو شد.');
    }

    public function editDraft(string $uuid)
    {
        abort_unless(auth()->check(), 403);

        $order = PreinvoiceOrder::with(['items.product:id,name,code,sku,uniform_sale_price', 'items.variant:id,variant_name', 'invoice'])->where('uuid', $uuid)->firstOrFail();
        $this->expireSellerFacingPreinvoiceIfOverdue($order);
        $order->refresh()->load(['items.product:id,name,code,sku,uniform_sale_price', 'items.variant:id,variant_name', 'invoice']);

        abort_unless($this->accessService->canSellerEditPreinvoiceItems($order, auth()->user()), 403);

        $shippingMethods = ShippingMethod::query()
            ->select(['id', 'name', 'price'])
            ->orderBy('name')
            ->get();

        $canFinanceApprove = $this->canHandleFinanceActions();
        $canEditItems = $this->accessService->canSellerEditPreinvoiceItems($order, auth()->user());
        $editAutosaveVersion = $this->autosaveVersion($order);

        return view('preinvoice.edit', compact('order', 'shippingMethods', 'canFinanceApprove', 'canEditItems', 'editAutosaveVersion'));
    }

    private function weeklySubmissionFingerprint(array $submission): string
    {
        unset($submission['_token'], $submission['_method']);
        return hash('sha256', serialize($submission));
    }

    // Only the latest committed weekly submission can authorize an exact replay.
    // Older generic fingerprints do not prove that the order was in scope.
    private function isCompletedWeeklyQuotaRetry(PreinvoiceOrder $order, ?array $submission): bool
    {
        $actor = auth()->user();
        if ($submission === null || $order->status !== PreinvoiceOrder::STATUS_PENDING_FINANCE
            || $order->stock_released_at || !$order->stock_frozen_until?->isFuture()
            || $order->invoice || (int) $order->items_updated_by !== (int) $actor->id
            || !($this->accessService->isPreinvoiceOwner($order, $actor)
                || $this->accessService->isFinance($actor) || $this->accessService->isManager($actor))) {
            return false;
        }

        $query = ActivityLog::query()->where('subject_type', PreinvoiceOrder::class)
            ->where('subject_id', $order->id)->where('action', 'preinvoice_submitted')->latest('id');
        // After waiting for another PUT, use a current read even under REPEATABLE READ.
        if (DB::transactionLevel() > 0) {
            $query->sharedLock();
        }
        $entry = $query->first();

        return $entry && (int) $entry->user_id === (int) $actor->id
            && isset($entry->properties['weekly_quota_submission_fingerprint'])
            && hash_equals($entry->properties['weekly_quota_submission_fingerprint'], $this->weeklySubmissionFingerprint($submission));
    }

    public function updateDraft(string $uuid, Request $request)
    {
        abort_unless(auth()->check(), 403);
        $order = PreinvoiceOrder::with(['items', 'invoice.items'])->where('uuid', $uuid)->firstOrFail();
        $intent = (string) $request->input('intent', 'submit');
        $isSubmit = $intent !== 'draft';
        $submission = $intent === 'submit' && Str::isUuid($request->input('reservation_token'))
            ? $request->input()
            : null;
        if ($this->isCompletedWeeklyQuotaRetry($order, $submission)) {
            return $this->draftUpdateResponse($order, $request, true, ['expires_at' => $order->stock_frozen_until]);
        }
        abort_unless($this->accessService->canSellerEditPreinvoiceItems($order, auth()->user()), 403);

        // Do not make a non-locking stock decision before the transaction. The final
        // official reservation below is the authoritative, concurrent-safe stock check.
        $validated = $this->validateDraftPayload($request, false, $order);
        $referralVersion = SalesWorkflow::enabled() ? $request->input('sales_referral_version') : null;

        $reservationMeta = ReservationSideEffects::transaction(function () use ($order, $validated, $isSubmit, $submission, $referralVersion) {
            app(\App\Services\InventoryCountFreezeService::class)->fence();
            $stocktakeWarning = $this->blockedCountSubmissionMessage($validated['products']);
            if ($stocktakeWarning !== null) {
                $isSubmit = false;
                if (SalesWorkflow::enabled() && isset($validated['sales_note'])) {
                    $validated['payment_terms_note'] = $validated['sales_note'];
                }
            }
            auth()->user()->newQuery()->whereKey(auth()->id())->lockForUpdate()->firstOrFail();
            $quota = app(SalesLimitGuard::class);
            $lockedRules = $isSubmit ? $quota->lockRules() : null;
            $order = PreinvoiceOrder::query()
                ->with(['items', 'invoice.items'])
                ->whereKey($order->id)
                ->lockForUpdate()
                ->firstOrFail();
            if ($this->isCompletedWeeklyQuotaRetry($order, $submission)) {
                return ['expires_at' => $order->stock_frozen_until];
            }
            if (! $this->accessService->canSellerEditPreinvoiceItems($order, auth()->user())) {
                throw ValidationException::withMessages([
                    'preinvoice' => 'این پیش‌فاکتور در وضعیت قابل ویرایش یا ثبت نهایی مجدد نیست.',
                ]);
            }

            $returned = SalesWorkflow::enabled() && $order->sales_stage === 'returned'
                && $order->status === PreinvoiceOrder::STATUS_PENDING_FINANCE;
            // A second referral can reach the same stage, and an expired order can be
            // editable again. Neither is the correction that the seller opened.
            if (($returned || $referralVersion !== null)
                && (!$returned || !is_string($referralVersion) || !hash_equals(SalesWorkflow::version($order), $referralVersion))) {
                throw ValidationException::withMessages([
                    'preinvoice' => 'وضعیت یا توضیح ارجاع تغییر کرده است. پیش‌فاکتور را دوباره از فهرست باز کنید. تغییری ثبت نشد.',
                ])->redirectTo(route('preinvoice.my.index', $returned ? ['tab' => MySalesDocumentsService::TAB_NEEDS_CORRECTION] : []));
            }
            if ($returned) {
                if (!$isSubmit || !$order->stock_frozen_until?->isFuture() || $order->stock_released_at) {
                    throw ValidationException::withMessages([
                        'preinvoice' => $stocktakeWarning !== null
                            ? 'در زمان انبارگردانی امکان ارسال مجدد این اقلام وجود ندارد. سند و رزرو قبلی تغییری نکردند.'
                            : 'سند ارجاعی فقط تا پایان رزرو اولیه قابل اصلاح و ارسال مجدد است. فهرست را دوباره باز کنید.',
                    ]);
                }
                app(PreinvoiceReservationService::class)->assertFinanceApprovable($order, auth()->user());
            }
            if ($isSubmit && !$returned && ! in_array($order->status, [
                    PreinvoiceOrder::STATUS_DRAFT,
                    PreinvoiceOrder::STATUS_RETURNED_TO_SALES,
                    PreinvoiceOrder::STATUS_RESERVATION_EXPIRED,
                ], true)) {
                throw ValidationException::withMessages([
                    'preinvoice' => 'ثبت نهایی فقط برای پیش‌نویس، ارجاع‌شده به فروشنده یا رزرو منقضی‌شده مجاز است.',
                ]);
            }

            if ($isSubmit) {
                $this->assertDraftItemsSellableForSubmission($validated['products']);
            }

            $customer = $this->resolveCustomer($validated, $order);
            $shippingId = array_key_exists('shipping_id', $validated)
                ? $this->validatedShippingId($validated)
                : (! empty($order->shipping_id) ? (int) $order->shipping_id : null);
            $before = $this->snapshotItems($order);
            $oldItems = $order->items->map(fn($it) => ['product_id' => (int) $it->product_id, 'variant_id' => (int) $it->variant_id,
                        'source_warehouse_id' => $it->source_warehouse_id, 'quantity' => (int) $it->quantity])->all();
            $newItems = collect($validated['products'])->map(fn($p) => [
                'product_id' => (int) $p['id'],
                'variant_id' => (int) $p['variety_id'],
                'source_warehouse_id' => \App\Services\SalesWarehouseSource::normalize($p['source_warehouse_id'] ?? null),
                'quantity' => (int) $p['quantity'],
            ])->all();

            $stockLocked = $this->hasActiveFreeze($order);
            if ($isSubmit && $stockLocked && !$returned) {
                $this->assertCentralStockForPositiveDeltas($oldItems, $newItems);
            }
            $reservationMeta = $returned
                ? ['expires_at' => $order->stock_frozen_until, 'resubmitted' => true]
                : $this->reservationExpirationForCustomer($customer);

            $order->update([
                'customer_id' => $customer?->id,
                'customer_name' => $this->orderCustomerName($validated, $customer),
                'customer_mobile' => $this->orderCustomerMobile($validated, $customer),
                'customer_address' => $this->orderCustomerAddress($validated, $customer, $shippingId),
                'description' => $this->orderDescription($validated),
                'payment_terms_note' => $this->orderPaymentTermsNote($validated),
                'province_id' => $this->orderProvinceId($validated, $customer, $shippingId),
                'city_id' => $this->orderCityId($validated, $customer, $shippingId),

                'shipping_id' => $shippingId,
                'shipping_price' => $shippingId ? (int) $this->resolveShippingPrice($shippingId) : 0,
                'discount_amount' => (int) ($validated['discount_amount'] ?? 0),
                'total_price' => 0,
            ]);

            app(\App\Services\CustomerSaleAuthorization::class)->bind($order, auth()->user(), $validated['sale_authorization_context'] ?? null);
            $this->syncItems($order, $validated['products'], true);
            $this->preinvoiceDiscountService->applyToOrder($order->fresh('items'), $validated);

            $weeklyAssessed = false;
            if ($isSubmit) {
                $this->releaseTemporaryDraftTokens(
                    [$validated['reservation_token'] ?? null, $order->draft_token],
                    SalesWorkflow::enabled() ? 'submitted_to_manager' : 'submitted_to_finance',
                    'رزرو موقت قدیمی پیش از ایجاد/همگام‌سازی رزرو رسمی آزاد شد.'
                );
                $weeklyAssessed = $quota->check($order, $lockedRules);
            }

            if (! $isSubmit) {
                $hasOfficial = PreinvoiceDraftReservation::query()
                    ->where('preinvoice_order_id', $order->id)
                    ->where('reservation_scope', 'official')
                    ->whereNull('released_at')
                    ->whereNull('release_reason')
                    ->where('quantity', '>', 0)
                    ->exists();
                if ($hasOfficial) {
                    throw ValidationException::withMessages([
                        'preinvoice' => 'این سند رزرو رسمی فعال دارد و تا تعیین تکلیف رزرو رسمی نمی‌تواند به‌عنوان پیش‌نویس ویرایش شود.',
                    ]);
                }
            }

            if ($isSubmit && (!$stockLocked || $returned)) {
                $this->syncPreinvoiceReservations($order->fresh('items'), false, $reservationMeta);
            } elseif ($stockLocked) {
                $this->syncPreinvoiceReservations($order->fresh('items'));
            } elseif ($order->invoice) {
                $this->moveConsumedInvoiceStockBackToReservation($oldItems, $newItems);
            }

            $order->refresh()->load(['items.product', 'items.variant', 'invoice.items']);
            $oldStatus = (string) $order->status;
            if ($order->sales_stage && SalesWorkflow::enabled()) {
                // A former cheque schedule is no longer agreed after seller edits.
                $order->sales_terms = null;
                if (!$isSubmit) {
                    $order->sales_stage = null;
                }
            }
            $draftToken = trim((string) ($order->draft_token ?? ''));
            if (! $isSubmit && $draftToken === '') {
                $draftToken = trim((string) ($validated['reservation_token'] ?? ''));
            }if (! $isSubmit && $draftToken === '') {
                $draftToken = (string) Str::uuid();
            }

            $order->update([
                'status' => $isSubmit ? PreinvoiceOrder::STATUS_PENDING_FINANCE : PreinvoiceOrder::STATUS_DRAFT,
                'is_auto_draft' => false,
                'auto_saved_at' => null,
                'warehouse_review_note' => null,
                'warehouse_reject_reason' => null,
                'warehouse_reviewed_by' => null,
                'warehouse_reviewed_at' => null,
                'total_price' => $this->calculateOrderTotal($order),
                'stock_frozen_until' => $isSubmit ? $reservationMeta['expires_at'] : null,
                'stock_released_at' => null,
                'items_updated_at' => now(),
                'items_updated_by' => auth()->id(),
                'draft_token' => $isSubmit ? $order->draft_token : $draftToken,
            ]);

            app(\App\Services\SalesQuotaApprovalService::class)->invalidateForChangedOrder($order);
            if (! $isSubmit && ! $stockLocked && ! $order->invoice) {
                $reservationResult = $this->draftReservationService->syncReservationRows(
                    $draftToken,
                    (int) auth()->id(),
                    $validated['products'],
                    $this->isInPersonShippingId($shippingId),
                    $order->uuid,
                );
                if (! empty($reservationResult['skipped'])) {
                    throw ValidationException::withMessages([
                        'products' => 'توکن پیش‌نویس به سند دیگری متصل است؛ سند را دوباره باز کنید.',
                    ]);
                }}

            app(\App\Services\CustomerSaleAuthorization::class)->bind($order, auth()->user(), $validated['sale_authorization_context'] ?? null);
            $managerReview = $isSubmit && SalesWorkflow::enabled();
            if ($managerReview) {
                $this->sendToSalesManager($order, $validated['sales_note']);
            } elseif ($isSubmit) {
                $this->notificationService->notifyRoleAfterCommit(
                    'finance',
                    'preinvoice_submitted',
                    'پیش‌فاکتور جدید در انتظار تایید مالی',
                    "پیش‌فاکتور مشتری {$order->customer_name} ثبت نهایی شد و آماده بررسی مالی است.",
                    route('preinvoice.draft.finance', $order->uuid),
                    ['level' => 'info', 'priority' => 'important', 'data' => ['document_type' => 'پیش‌فاکتور'], 'notifiable_type' => PreinvoiceOrder::class, 'notifiable_id' => $order->id, 'unique_key' => "finance_preinvoice_ready:{$order->id}"]
                );
            }

            $this->syncExistingInvoiceFromOrderForReapproval($order->fresh(['items', 'invoice.items']));

            $submitMessage = $managerReview ? 'پیش‌فاکتور برای بررسی به مدیر فروش ارسال شد.' : 'پیش‌فاکتور ثبت نهایی شد و به صف تایید مالی رفت.';
            $order->reviews()->create([
                'user_id' => auth()->id(),
                'action' => $managerReview ? 'seller_submitted_to_manager' : ($isSubmit ? 'seller_submitted_to_finance' : 'preinvoice_draft_updated'),
                'reason' => $stocktakeWarning ?? ($isSubmit ? $submitMessage : 'پیش‌فاکتور به صورت پیش‌نویس ذخیره شد.'),
                'before_items' => $before,
                'after_items' => $this->snapshotItems($order->fresh('items.product', 'items.variant')),
            ]);

            ActivityLogger::log($isSubmit ? 'preinvoice_submitted' : 'preinvoice_draft_updated', $order->fresh(), $isSubmit ? $submitMessage : 'پیش‌فاکتور به صورت پیش‌نویس بروزرسانی شد.', [
                'old_status' => $oldStatus,
                'new_status' => $isSubmit ? PreinvoiceOrder::STATUS_PENDING_FINANCE : PreinvoiceOrder::STATUS_DRAFT,
                'user_id' => auth()->id(),
                ...($weeklyAssessed && $submission !== null
                    ? ['weekly_quota_submission_fingerprint' => $this->weeklySubmissionFingerprint($submission)]
                    : []),
            ]);

            return $reservationMeta + ['stocktake_warning' => $stocktakeWarning];
        });

        return $this->draftUpdateResponse($order, $request, $isSubmit, $reservationMeta);
    }

    private function draftUpdateResponse(PreinvoiceOrder $order, Request $request, bool $isSubmit, array $reservationMeta)
    {
        if (! empty($reservationMeta['stocktake_warning'])) {
            return back()->with('preinvoice_submit_succeeded', true)->with('warning', $reservationMeta['stocktake_warning']);
        }
        if ($isSubmit && SalesWorkflow::enabled()) {
            return redirect()->route('preinvoice.my.index')->with('preinvoice_submit_succeeded', true)
                ->with('success', $this->finalSubmitSuccessMessage($reservationMeta));
        }
        // Once submitted, a pending-finance document cannot be reopened in the draft editor.
        $response = $isSubmit
            ? ($this->accessService->isPreinvoiceOwner($order, $request->user())
                ? redirect()->route('preinvoice.my.show', $order->uuid)
                : redirect()->route('preinvoice.create'))
            : back();

        return $response
            ->with('preinvoice_submit_succeeded', true)
            ->with('success', $isSubmit ? $this->finalSubmitSuccessMessage($reservationMeta) : '✅ پیش‌فاکتور به صورت پیش‌نویس ذخیره شد و موجودی آن رزرو شد.');
    }


    private function blockedCountSubmissionMessage(array $products): ?string
    {
        $warning = app(\App\Services\InventoryCountFreezeService::class)->salesWarning(array_column($products, 'id'));
        return $warning ? $warning['message'].' همهٔ اقلام سند به‌صورت پیش‌نویس حفظ شدند.' : null;
    }


    private function prepareProductsPayload(Request $request): void
    {
        if (! $request->has('products_payload')) {
            return;
        }

        if ((string) $request->input('products_payload_version') !== '1') {
            throw ValidationException::withMessages([
                'products' => 'نسخه اطلاعات اقلام پیش‌فاکتور نامعتبر است. هیچ تغییری ثبت نشد.',
            ]);
        }

        if ((string) $request->input('products_payload_complete') !== '1') {
            throw ValidationException::withMessages([
                'products' => 'اطلاعات اقلام پیش‌فاکتور ناقص یا نامعتبر است. هیچ تغییری ثبت نشد.',
            ]);
        }

        $rawPayload = (string) $request->input('products_payload', '');
        if (trim($rawPayload) === '') {
            throw ValidationException::withMessages([
                'products' => 'اطلاعات اقلام پیش‌فاکتور ناقص یا نامعتبر است. هیچ تغییری ثبت نشد.',
            ]);
        }

        try {
            $decodedProducts = json_decode($rawPayload, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $exception) {
            throw ValidationException::withMessages([
                'products' => 'اطلاعات اقلام پیش‌فاکتور ناقص یا نامعتبر است. هیچ تغییری ثبت نشد.',
            ]);
        }

        if (! is_array($decodedProducts) || array_is_list($decodedProducts) === false) {
            throw ValidationException::withMessages([
                'products' => 'اطلاعات اقلام پیش‌فاکتور ناقص یا نامعتبر است. هیچ تغییری ثبت نشد.',
            ]);
        }

        $payloadCount = (int) $request->input('products_payload_count', 0);
        $actualCount = count($decodedProducts);
        if ($payloadCount !== $actualCount) {
            throw ValidationException::withMessages([
                'products' => 'اطلاعات اقلام به‌صورت ناقص به سرور رسیده است. هیچ تغییری ثبت نشد.',
            ]);
        }

        if ($actualCount < 1 || $actualCount > 3000) {
            throw ValidationException::withMessages([
                'products' => 'تعداد اقلام پیش‌فاکتور نامعتبر است. هیچ تغییری ثبت نشد.',
            ]);
        }

        $serverTotalQuantity = 0;
        $serverGrossTotal = 0;
        foreach ($decodedProducts as $row) {
            if (! is_array($row)) {
                throw ValidationException::withMessages([
                    'products' => 'اطلاعات اقلام پیش‌فاکتور ناقص یا نامعتبر است. هیچ تغییری ثبت نشد.',
                ]);
            }
            $quantity = (int) ($row['quantity'] ?? 0);
            $price = (int) ($row['price'] ?? 0);
            $serverTotalQuantity += $quantity;
            $serverGrossTotal += $quantity * $price;
        }

        if ($request->filled('products_payload_total_quantity') && (int) $request->input('products_payload_total_quantity') !== $serverTotalQuantity) {
            throw ValidationException::withMessages([
                'products' => 'جمع اقلام ارسالی با اطلاعات فرم مطابقت ندارد. هیچ تغییری ثبت نشد.',
            ]);
        }

        if ($request->filled('products_payload_gross_total') && (int) $request->input('products_payload_gross_total') !== $serverGrossTotal) {
            throw ValidationException::withMessages([
                'products' => 'جمع اقلام ارسالی با اطلاعات فرم مطابقت ندارد. هیچ تغییری ثبت نشد.',
            ]);
        }

        $request->merge([
            'products' => $decodedProducts,
        ]);
    }


    private function decodeDiscountBreakdown(mixed $value): ?array
    {
        return $value === null || $value === '' ? null : SalesDiscountPayload::decode($value);
    }

    private function validateDraftPayload(Request $request, bool $checkCurrentStock = true, ?PreinvoiceOrder $editingOrder = null): array
    {
        $this->prepareProductsPayload($request);

        $workflow = SalesWorkflow::enabled();
        $sendToManager = $workflow && $request->input('intent') !== 'draft';
        $validated = $request->validate([
            'sales_note' => $workflow ? (($sendToManager ? 'required' : 'nullable').'|string|max:2000') : 'exclude',
            'reservation_token' => 'nullable|uuid',
            'sale_authorization_context' => 'nullable|uuid',
            'autosave_uuid' => 'nullable|string',
            'customer_id' => ($sendToManager ? 'required' : 'nullable').'|integer|exists:customers,id',
            'customer_name' => 'required|string|max:255',
            'customer_mobile' => 'required|string|max:20',
            'customer_address' => 'nullable|string|max:1000',
            'description' => 'nullable|string|max:2000',
            'payment_terms_note' => 'nullable|string|max:2000',
            'province_id' => 'nullable|integer',
            'city_id' => 'nullable|integer',

            'shipping_id' => 'nullable|integer|exists:shipping_methods,id',
            'shipping_price' => 'nullable|integer|min:0',

            'discount_amount' => 'nullable|integer|min:0',
            'total_price' => 'nullable|integer|min:0',
            'products_payload' => 'nullable|string',
            'products_payload_count' => 'nullable|integer|min:1|max:3000',
            'products_payload_version' => 'nullable|integer|in:1',
            'products_payload_complete' => 'nullable|in:1',
            'products_payload_total_quantity' => 'nullable|integer|min:1',
            'products_payload_gross_total' => 'nullable|integer|min:0',

            'products' => 'required|array|min:1',
            'products.*.id' => 'required|integer|exists:products,id',
            'products.*.variety_id' => ['required', 'integer', 'exists:product_variants,id'],
            'products.*.source_warehouse_id' => 'nullable|integer|exists:warehouses,id',
            'products.*.quantity' => 'required|integer|min:1',
            'products.*.price' => 'nullable|integer|min:0',
            'products.*.item_id' => 'nullable|integer',
            'products.*.line_discount_amount' => 'nullable|integer|min:0',
            'discount_breakdown' => 'nullable|string|json',
        ], [
            'customer_name.required' => 'نام مشتری الزامی است.',
            'customer_mobile.required' => 'شماره موبایل مشتری الزامی است.',
            'products.required' => 'حداقل یک محصول باید ثبت شود.',
            'products.min' => 'حداقل یک محصول باید ثبت شود.',
            'products.*.id.required' => 'شناسه کالا در یکی از ردیف‌ها ارسال نشده است.',
            'products.*.variety_id.required' => 'شناسه تنوع در یکی از ردیف‌ها ارسال نشده است.',
            'products.*.quantity.required' => 'تعداد یکی از ردیف‌ها ارسال نشده است.',
            'products.*.quantity.min' => 'تعداد هر ردیف باید حداقل یک باشد.',
            'products_payload.required' => 'اطلاعات اقلام پیش‌فاکتور ارسال نشده است.',
            'sales_note.required' => 'برای ارسال به مدیر فروش، توضیح خود را بنویسید.',
            'customer_id.required' => 'برای صدور سند مالی، مشتری را از فهرست پرونده‌ها انتخاب کنید.',
            'sales_note.max' => 'توضیح ارسال حداکثر ۲۰۰۰ نویسه باشد.',
        ]);

        if ($workflow) {
            if (!$sendToManager && array_key_exists('sales_note', $validated)) {
                $validated['payment_terms_note'] = $validated['sales_note'];
            }
            $this->assertSellerDiscountsDisabled($validated);
            // Stale draft data and arbitrary nested discount keys cannot reach the allocator.
            $validated['discount_breakdown'] = '{"groups":[],"order_discount_value":0}';
            $validated['discount_amount'] = 0;
        }

        $provinceId = !empty($validated['province_id']) ? (int) $validated['province_id'] : null;
        $cityId = !empty($validated['city_id']) ? (int) $validated['city_id'] : null;

        if ($provinceId && !IranLocations::provinceExists($provinceId)) {
            throw ValidationException::withMessages(['province_id' => 'استان انتخاب‌شده معتبر نیست.']);
        }

        if (!IranLocations::cityBelongsToProvince($provinceId, $cityId)) {
            throw ValidationException::withMessages(['city_id' => 'شهر انتخاب‌شده با استان انتخاب‌شده همخوانی ندارد.']);
        }

        $existingQtyByProductVariant = [];
        foreach ($validated['products'] as &$sourceRow) {
            $sourceRow['source_warehouse_id'] = \App\Services\SalesWarehouseSource::normalize($sourceRow['source_warehouse_id'] ?? null);
        }
        unset($sourceRow);
        if ($editingOrder) {
            $editingOrder->loadMissing('items');
            foreach ($editingOrder->items as $existingItem) {
                $key = \App\Services\SalesWarehouseSource::key((int) $existingItem->product_id, (int) $existingItem->variant_id, $existingItem->source_warehouse_id);
                $existingQtyByProductVariant[$key] = ($existingQtyByProductVariant[$key] ?? 0) + (int) $existingItem->quantity;
            }
        }

        $sellableProductIds = Product::query()->forErpSales()
            ->whereIn('id', array_column($validated['products'], 'id'))->pluck('id')->flip();
        foreach (($validated['products'] ?? []) as $index => $productRow) {
            $productId = (int) $productRow['id'];
            $variantId = (int) $productRow['variety_id'];
            $requestedQty = (int) $productRow['quantity'];
            $existingQty = (int) ($existingQtyByProductVariant[\App\Services\SalesWarehouseSource::key($productId,$variantId,$productRow['source_warehouse_id'] ?? null)] ?? 0);

            $variant = ProductVariant::query()->whereKey($variantId)->first(['id', 'product_id', 'is_active', 'sales_enabled']);
            $isExistingNonIncrease = $existingQty > 0 && $requestedQty <= $existingQty;

            if (! $isExistingNonIncrease && ! $sellableProductIds->has($productId)) {
                throw ValidationException::withMessages([
                    "products.{$index}.id" => 'کالا قابل فروش نیست؛ فقط کاهش یا حذف آیتم‌های قبلی مجاز است.',
                ]);
            }

            if (! $variant || (int) $variant->product_id !== $productId || ((! (bool) $variant->is_active || ! (bool) ($variant->sales_enabled ?? true)) && ! $isExistingNonIncrease)) {
                throw ValidationException::withMessages([
                    "products.{$index}.variety_id" => 'تنوع انتخابی برای این کالا نامعتبر یا غیرفعال است؛ فقط کاهش یا حذف آیتم‌های قبلی مجاز است.',
                ]);
            }
        }

        if ($checkCurrentStock) {
            $this->validateDraftItemsBusinessRules($validated['products'] ?? [], $validated['reservation_token'] ?? null);
        }

        return $validated;
    }

    private function assertSellerDiscountsDisabled(array $payload): void
    {
        $breakdown = $this->decodeDiscountBreakdown($payload['discount_breakdown'] ?? null) ?? [];
        if ((int) ($payload['discount_amount'] ?? 0) || (float) ($payload['invoice_discount_value'] ?? 0)
            || (float) ($breakdown['order_discount_value'] ?? 0) || !empty($breakdown['groups'])
            || collect($payload['products'] ?? [])->contains(fn ($row) => (int) ($row['line_discount_amount'] ?? 0) !== 0)) {
            throw ValidationException::withMessages(['discount_amount' => 'تخفیف ردیفی مجاز نیست. تخفیف کل را مدیر فروش تعیین می‌کند.']);
        }
    }

    private function sendToSalesManager(PreinvoiceOrder $order, string $note): void
    {
        $action = $order->sales_stage === 'returned' ? 'اصلاح و ارسال مجدد به مدیر فروش' : 'ارسال به مدیر فروش';
        $order->sales_stage = 'manager';
        $order->sales_terms = null;
        SalesWorkflow::record($order, auth()->user(), $action, $note,
            $order->items()->sum('quantity').' عدد، مبلغ '.Currency::formatRialNumber($order->total_price).' ریال');
        $order->save();
    }

    /** Validate the requested snapshot and current catalog prices under the submission locks. */
    private function assertDraftPricesForSubmission(array $rows, $variants): void
    {
        $errors = [];
        foreach ($rows as $index => $row) {
            $variant = $variants->get((int) $row['variety_id']);
            if ((int) ($row['price'] ?? $variant?->sell_price ?? 0) <= 0
                || (int) ($variant?->sell_price ?? 0) <= 0) {
                $errors["products.{$index}.price"] = SalesWorkflow::enabled()
                    ? 'قیمت فروش جاری این تنوع معتبر نیست. قبل از ارسال به مدیر فروش، قیمت کالا را مشخص کنید.'
                    : 'قیمت فروش جاری این تنوع معتبر نیست؛ قبل از ارسال به مالی، قیمت فروش را مشخص کنید. پیش‌نویس قابل نگهداری است.';
            } elseif (SalesWorkflow::enabled() && isset($row['price']) && (int) $row['price'] !== (int) $variant->sell_price) {
                $errors["products.{$index}.price"] = 'قیمت ردیف با نرخ فروش فعلی یکسان نیست. کالا را دوباره انتخاب کنید.';
            }
        }
        if ($errors !== []) throw ValidationException::withMessages($errors);
    }

    public function assertDraftItemsSellableForSubmission(array $rows): void
    {
        // Match the product-status writer's product -> variant lock order, so a
        // concurrent deactivation or price change cannot bypass validation.
        $products = Product::query()
            ->whereIn('id', collect($rows)->pluck('id')->unique())
            ->orderBy('id')->lockForUpdate()->get()->keyBy('id');
        $variants = ProductVariant::query()
            ->whereIn('id', collect($rows)->pluck('variety_id')->unique())
            ->orderBy('id')->lockForUpdate()
            ->get(['id', 'product_id', 'variant_name', 'is_active', 'sales_enabled', 'sell_price'])->keyBy('id');

        $this->assertDraftPricesForSubmission($rows, $variants);
        $errors = [];
        foreach ($rows as $index => $row) {
            $product = $products->get((int) $row['id']);
            $variant = $variants->get((int) $row['variety_id']);
            if ($product && $variant && (int) $variant->product_id === (int) $product->id
                && $product->allowsErpSales() && $variant->is_active && $variant->sales_enabled) {
                continue;
            }

            $productName = (string) ($product?->name ?? 'کالای حذف‌شده');
            $variantName = (string) ($variant?->variant_name ?: ('شناسه ' . $row['variety_id']));
            $errors["products.{$index}.variety_id"] =
                "امکان ثبت نهایی وجود ندارد؛ کالا یا تنوع «{$productName} / {$variantName}» غیرفعال یا غیرقابل فروش است. این ردیف را حذف کنید یا وضعیت فروش آن را از مسئول مربوط پیگیری کنید. پیش‌نویس حفظ شده است.";
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
    }

    private function validateDraftItemsBusinessRules(array $products, ?string $reservationToken = null): void
    {
        $variantIds = collect($products)->pluck('variety_id')->map(fn($id) => (int) $id)->filter()->values();
        if ($variantIds->isEmpty()) {
            return;
        }

        $variants = ProductVariant::query()
            ->whereIn('id', $variantIds)
            ->get(['id', 'product_id', 'sell_price', 'stock', 'reserved', 'is_active', 'sales_enabled'])
            ->keyBy('id');

        $qtyByVariant = [];
        $seenProductVariant = [];

        foreach ($products as $index => $row) {
            $productId = (int) ($row['id'] ?? 0);
            $variantId = (int) ($row['variety_id'] ?? 0);
            $variant = $variants->get($variantId);
            if (!$variant || (int) $variant->product_id !== $productId || !(bool) $variant->is_active || !(bool) ($variant->sales_enabled ?? true)) {
                throw ValidationException::withMessages([
                    "products.{$index}.variety_id" => 'تنوع انتخابی معتبر نیست.',
                ]);
            }

            $pairKey = \App\Services\SalesWarehouseSource::key($productId, $variantId, $row['source_warehouse_id'] ?? null);
            if (isset($seenProductVariant[$pairKey])) {
                throw ValidationException::withMessages([
                    "products.{$index}.variety_id" => 'هر تنوع باید فقط یک‌بار در هر محصول مادر ثبت شود.',
                ]);
            }
            $seenProductVariant[$pairKey] = true;

            $qtyByVariant[$pairKey] = ($qtyByVariant[$pairKey] ?? 0) + (int) ($row['quantity'] ?? 0);
        }

        $draftReservations = $this->activeDraftReservationQuantities($reservationToken);

        $itemErrors = [];
        foreach ($qtyByVariant as $pairKey => $requiredQty) {
            [$productId,$variantId] = array_map('intval',explode(':',$pairKey));
            $variant = $variants->get((int) $variantId);
            $sourceRow=collect($products)->first(fn($p)=>\App\Services\SalesWarehouseSource::key((int)$p['id'],(int)$p['variety_id'],$p['source_warehouse_id'] ?? null)===$pairKey);
            $source=\App\Services\SalesWarehouseSource::normalize($sourceRow['source_warehouse_id'] ?? null);
            $own=(int)($draftReservations[$pairKey] ?? 0);
            if($source && $own===0) \App\Services\SalesWarehouseSource::assertReservable((int)$variant->product_id,(int)$variantId,$source);
            $availableQty = max(0, app(\App\Services\PreinvoiceBundleStockService::class)->free((int)$variant->product_id,(int)$variantId,$source) + $own);

            if ($requiredQty > $availableQty) {
                $variant->loadMissing('product:id,name');
                $firstIndex = collect($products)->search(fn ($row) => (int) ($row['variety_id'] ?? 0) === (int) $variantId);
                $variantName = (string) ($variant->variant_name ?: ($variant->variety_name ?: ($variant->variant_code ?: $variant->id)));
                $itemErrors[] = [
                    'item_id' => (int) ($products[$firstIndex]['item_id'] ?? 0) ?: null,
                    'row_key' => 'variant-' . (int) $variantId,
                    'source_warehouse_id' => $source,
                    'variant_id' => (int) $variantId,
                    'variant_code' => (string) ($variant->variant_code ?: $variant->variety_code),
                    'product_name' => (string) ($variant->product?->name ?? 'نامشخص'),
                    'variant_name' => $variantName,
                    'requested_quantity' => (int) $requiredQty,
                    'available_quantity' => (int) $availableQty,
                    'message' => "موجودی آزاد تنوع «{$variantName}» برابر {$availableQty} عدد است. مقدار درخواستی: {$requiredQty}. حداکثر قابل ثبت: {$availableQty}.",
                ];
            }
        }

        if ($itemErrors !== []) {
            throw new PreinvoiceItemStockException($itemErrors);
        }
    }

    private function validateWarehouseReviewPayload(Request $request, bool $forApprove = false): array
    {
        $validated = $request->validate([
            'warehouse_review_note' => $forApprove ? 'required|string|max:2000' : 'nullable|string|max:2000',
            'items' => 'required|array|min:1',
            'items.*.product_id' => 'required|integer|exists:products,id,is_sellable,1',
            'items.*.variant_id' => ['required', 'integer', Rule::exists('product_variants', 'id')->where(fn($q) => $q->where('is_active', true)->where('sales_enabled', true))],
            'items.*.quantity' => 'required|integer|min:1',
            'items.*.price' => 'nullable|integer|min:0',
            'items.*.change_reason' => 'nullable|string|in:' . implode(',', array_keys(WarehouseReviewAuditService::REASONS)),
            'items.*.change_note' => 'nullable|string|max:1000',
            'removed_items' => 'nullable|array',
            'removed_items.*.product_id' => 'required_with:removed_items|integer',
            'removed_items.*.variant_id' => 'required_with:removed_items|integer',
            'removed_items.*.change_reason' => 'required_with:removed_items|string|in:' . implode(',', array_keys(WarehouseReviewAuditService::REASONS)),
            'removed_items.*.change_note' => 'nullable|string|max:1000',
        ], [
            'warehouse_review_note.required' => 'برای تایید و ارسال به مالی، دلیل/توضیح بازبینی انبار الزامی است.',
            'items.required' => 'حداقل یک آیتم در پیش‌فاکتور لازم است.',
            'items.min' => 'حداقل یک آیتم در پیش‌فاکتور لازم است.',
        ]);

        foreach (($validated['items'] ?? []) as $index => $row) {
            $isValidVariant = ProductVariant::query()
                ->whereKey((int) $row['variant_id'])
                ->where('product_id', (int) $row['product_id'])
                ->where('is_active', true)
                ->where('sales_enabled', true)
                ->exists();

            if (!$isValidVariant) {
                throw ValidationException::withMessages([
                    "items.{$index}.variant_id" => 'تنوع انتخابی برای کالا معتبر نیست.',
                ]);
            }
        }

        return $validated;
    }

    private function validateWarehouseChangeReasons(PreinvoiceOrder $order, array $data): void
    {
        $oldMap = $this->itemQuantityMap($order->items->map(fn($item) => [
            'product_id' => (int) $item->product_id,
            'variant_id' => (int) $item->variant_id,
            'source_warehouse_id' => $item->source_warehouse_id,
            'quantity' => (int) $item->quantity,
        ])->all());
        $newMap = $this->itemQuantityMap($data['items'] ?? []);
        $reasons = $this->warehouseChangeReasons($data);

        foreach ($oldMap as $key => $oldQty) {
            $newQty = (int) ($newMap[$key] ?? 0);
            if ($newQty >= (int) $oldQty) {
                continue;
            }

            $reason = trim((string) ($reasons[$key]['reason'] ?? ''));
            $note = trim((string) ($reasons[$key]['note'] ?? ''));

            if ($reason === '') {
                throw ValidationException::withMessages(['items' => 'برای کاهش تعداد یا حذف کالا، انتخاب دلیل الزامی است.']);
            }

            if ($reason === 'other' && $note === '') {
                throw ValidationException::withMessages(['items' => 'وقتی دلیل «سایر» انتخاب می‌شود، توضیح متنی الزامی است.']);
            }
        }
    }

    private function warehouseChangeReasons(array $data): array
    {
        $reasons = [];

        foreach (($data['items'] ?? []) as $row) {
            $key = ((int) ($row['product_id'] ?? 0)) . ':' . ((int) ($row['variant_id'] ?? 0));
            $reasons[$key] = [
                'reason' => $row['change_reason'] ?? null,
                'note' => $row['change_note'] ?? null,
            ];
        }

        foreach (($data['removed_items'] ?? []) as $row) {
            $key = ((int) ($row['product_id'] ?? 0)) . ':' . ((int) ($row['variant_id'] ?? 0));
            $reasons[$key] = [
                'reason' => $row['change_reason'] ?? null,
                'note' => $row['change_note'] ?? null,
            ];
        }

        return $reasons;
    }

    private function replaceOrderItems(PreinvoiceOrder $order, array $items): void
    {
        $sourceItems=$order->items()->get()->keyBy(fn($item)=>\App\Services\SalesWarehouseSource::key((int)$item->product_id,(int)$item->variant_id,$item->source_warehouse_id));
        $order->items()->delete();

        foreach (array_values($items) as $index => $row) {
            $variant = ProductVariant::query()
                ->whereKey((int) $row['variant_id'])
                ->where('product_id', (int) $row['product_id'])
                ->firstOrFail(['sell_price']);
            $order->items()->create([
                'product_id' => (int) $row['product_id'],
                'source_warehouse_id' => $sourceItems->get($row['product_id'].':'.$row['variant_id'])?->source_warehouse_id,
                'variant_id' => (int) $row['variant_id'],
                'quantity' => (int) $row['quantity'],
                'price' => (int) ($variant->sell_price ?? 0),
                'sort_order' => $index + 1,
            ]);
        }
    }

    private function snapshotItems(PreinvoiceOrder $order): array
    {
        $order->loadMissing(['items.product:id,name,code,sku,barcode', 'items.variant']);

        return $order->items->map(fn($item) => [
            'item_id' => (int) $item->id,
            'product_id' => (int) $item->product_id,
            'product_name' => $item->product?->name,
            'variant_id' => (int) $item->variant_id,
            'source_warehouse_id' => $item->source_warehouse_id,
            'variant_name' => $item->variant?->variant_name ?: $item->variant?->variety_name,
            'code' => $item->variant?->sku ?: ($item->variant?->variant_code ?: ($item->variant?->barcode ?: ($item->product?->sku ?: $item->product?->code))),
            'quantity' => (int) $item->quantity,
            'price' => (int) $item->price,
            'stock_at_review' => $item->variant ? max(0, (int) $item->variant->stock) : null,
            'available_stock_at_review' => $item->variant ? max(0, (int) $item->variant->stock) : null,
        ])->values()->all();
    }

    private function calculateOrderTotal(PreinvoiceOrder $order): int
    {
        $order->loadMissing('items');
        $totals = SalesDocumentTotals::fromDocument($order);

        return (int) $totals['grand_total'];
    }

    private function assertOrderHasStock(PreinvoiceOrder $order): void
    {
        $order->loadMissing('items.product', 'items.variant');

        $requiredByVariant = $order->items
            ->groupBy('variant_id')
            ->map(fn($rows) => (int) $rows->sum('quantity'));

        $reservedByVariant = PreinvoiceDraftReservation::query()
            ->where('preinvoice_order_id', $order->id)
            ->whereNull('released_at')
            ->whereNull('release_reason')
            ->whereIn('variant_id', $requiredByVariant->keys())
            ->lockForUpdate()
            ->select('variant_id', DB::raw('SUM(quantity) as reserved_quantity'))
            ->groupBy('variant_id')
            ->pluck('reserved_quantity', 'variant_id');

        foreach ($requiredByVariant as $variantId => $requiredQty) {
            $reservedQty = (int) ($reservedByVariant[(int) $variantId] ?? 0);

            if ($reservedQty < $requiredQty) {
                $variant = ProductVariant::query()->with('product:id,name')->whereKey((int) $variantId)->first();
                $productName = (string) ($variant?->product?->name ?? 'نامشخص');
                throw ValidationException::withMessages([
                    'items' => "رزرو موجودی این پیش‌فاکتور با اقلام فعلی هماهنگ نیست. محصول «{$productName}» | رزرو شده: {$reservedQty} | درخواست: {$requiredQty}",
                ]);
            }
        }
    }

    private function assertWarehouseCanOnlyReduceOrDelete(PreinvoiceOrder $order, array $newItems): void
    {
        $oldMap = $this->itemQuantityMap($order->items->map(fn($item) => [
            'product_id' => (int) $item->product_id,
            'variant_id' => (int) $item->variant_id,
            'source_warehouse_id' => $item->source_warehouse_id,
            'quantity' => (int) $item->quantity,
        ])->all());
        $newMap = $this->itemQuantityMap($newItems);

        foreach ($newMap as $key => $newQty) {
            if (! array_key_exists($key, $oldMap)) {
                abort(403, 'انبار مجاز به افزودن کالای جدید نیست.');
            }

            if ($newQty > (int) $oldMap[$key]) {
                abort(422, 'انبار فقط مجاز به کاهش تعداد آیتم‌ها است.');
            }
        }
    }

    private function assertCentralStockForPositiveDeltas(array $oldItems, array $newItems): void
    {
        $oldMap = $this->itemQuantityMap($oldItems);
        $newMap = $this->itemQuantityMap($newItems);
        $sourceMap = collect($newItems)->mapWithKeys(fn ($row) => [
            \App\Services\SalesWarehouseSource::key((int)$row['product_id'],(int)$row['variant_id'],$row['source_warehouse_id'] ?? null) => $row['source_warehouse_id'] ?? null,
        ]);
        $itemErrors = [];

        foreach ($newMap as $key => $newQty) {
            $oldQty = (int) ($oldMap[$key] ?? 0);
            $delta = (int) $newQty - $oldQty;
            if ($delta <= 0) {
                continue;
            }

            [$productId, $variantId] = array_map('intval', explode(':', $key));
            $source = $sourceMap->get($key);
            if ($source) {
                \App\Services\SalesWarehouseSource::assertReservable($productId, $variantId, $source);
            }
            $available = $source
                ? WarehouseStockService::available($source, $productId, $variantId)
                : $this->centralInventoryService->availableForVariant($variantId);
            if ($available < $delta) {
                $variant = ProductVariant::query()
                    ->with('product:id,name,code,short_barcode,sku')
                    ->whereKey($variantId)
                    ->first();
                $variantName = (string) ($variant?->variant_name ?: ($variant?->variety_name ?: $variantId));
                $productName = (string) ($variant?->product?->name ?? 'نامشخص');
                $itemErrors[] = [
                    'variant_id' => $variantId,
                    'product_id' => $productId,
                    'variant_name' => $variantName,
                    'product_name' => $productName,
                    'requested_quantity' => $delta,
                    'available_quantity' => $available,
                    'message' => "موجودی قابل فروش «{$variantName}» ({$productName}) کافی نیست. موجودی: {$available} | افزایش درخواستی: {$delta}",
                ];
            }
        }

        if ($itemErrors !== []) {
            throw new PreinvoiceItemStockException($itemErrors);
        }
    }

    private function itemQuantityMap(array $items): array
    {
        $map = [];
        foreach ($items as $row) {
            $productId = (int) ($row['product_id'] ?? $row['id'] ?? 0);
            $variantId = (int) ($row['variant_id'] ?? $row['variety_id'] ?? 0);
            $qty = (int) ($row['quantity'] ?? 0);
            if ($productId <= 0 || $variantId <= 0 || $qty <= 0) {
                continue;
            }
            $key = \App\Services\SalesWarehouseSource::key($productId, $variantId, $row['source_warehouse_id'] ?? null);
            $map[$key] = ($map[$key] ?? 0) + $qty;
        }

        return $map;
    }

    private function syncExistingInvoiceFromOrderForReapproval(PreinvoiceOrder $order): void
    {
        $invoice = $order->invoice;
        if (! $invoice) {
            return;
        }

        $totals = SalesDocumentTotals::fromDocument($order);
        $subtotal = (int) $totals['subtotal_before_discount'];
        $total = (int) $totals['grand_total'];
        $oldInvoiceTotal = (int) $invoice->total;
        $beforeInvoiceItems = $this->invoiceItemsAuditSnapshot($invoice);

        // This is intentionally a bulk delete/recreate path. Eloquent model observers do not
        // receive per-item deleted events for query-builder deletes, so we emit one explicit
        // post-commit audit event with both snapshots.
        $invoice->items()->delete();
        foreach ($order->items as $item) {
            $invoice->items()->create([
                'product_id' => (int) $item->product_id,
                'variant_id' => (int) $item->variant_id,
            'source_warehouse_id' => $item->source_warehouse_id,
                'quantity' => (int) $item->quantity,
                'price' => (int) $item->price,
                'line_total' => max(((int) $item->quantity * (int) $item->price) - (int) ($item->line_discount_amount ?? 0), 0),
                'sort_order' => (int) ($item->sort_order ?: 0),
                'line_discount_amount' => (int) ($item->line_discount_amount ?? 0),
            ]);
        }

        $oldStatus = (string) $invoice->status;
        $invoice->update([
            'customer_id' => $order->customer_id,
            'customer_name' => $order->customer_name,
            'customer_mobile' => $order->customer_mobile,
            'customer_address' => $order->customer_address,
            'province_id' => $order->province_id,
            'city_id' => $order->city_id,
            'shipping_id' => $order->shipping_id,
            'shipping_price' => (int) $order->shipping_price,
            'discount_amount' => (int) $totals['total_discount'],
            'discount_breakdown' => $order->discount_breakdown,
            'invoice_discount_type' => $order->invoice_discount_type,
            'invoice_discount_value' => $order->invoice_discount_value ?? 0,
            'invoice_discount_amount' => (int) ($order->invoice_discount_amount ?? 0),
            'product_discount_amount' => (int) ($order->product_discount_amount ?? 0),
            'discount_allocation_mode' => $order->discount_allocation_mode,
            'subtotal' => $subtotal,
            'total' => $total,
            'status' => Invoice::STATUS_PENDING_FINANCE_REAPPROVAL,
            'status_changed_at' => now(),
            'status_changed_by' => auth()->id(),
            'items_updated_at' => now(),
            'items_updated_by' => auth()->id(),
        ]);

        ActivityLogger::log('invoice_items_reapproval', $invoice->fresh(), 'اقلام فاکتور تغییر کرد و فاکتور برای تأیید مجدد به مالی ارجاع شد.', [
            'old_status' => $oldStatus,
            'new_status' => Invoice::STATUS_PENDING_FINANCE_REAPPROVAL,
            'preinvoice_order_id' => $order->id,
        ]);

        $freshInvoice = $invoice->fresh();
        $this->notificationService->notifyRoleAfterCommit(
            'finance',
            'invoice_pending_finance_reapproval',
            'فاکتور نیازمند تأیید مجدد مالی است',
            'فاکتور شماره «' . $freshInvoice->uuid . '» پس از اصلاح، برای تأیید مجدد مالی ارسال شد.',
            route('invoices.show', $freshInvoice->uuid),
            [
                'level' => 'warning',
                'priority' => 'urgent',
                'data' => ['document_type' => 'فاکتور'],
                'notifiable_type' => Invoice::class,
                'notifiable_id' => $freshInvoice->id,
                'unique_key' => 'invoice_pending_finance_reapproval:' . $freshInvoice->id . ':' . (string) optional($freshInvoice->items_updated_at)->timestamp,
            ]
        );

        app(\App\Services\CustomerLedgerService::class)->syncInvoiceDebit($invoice->fresh());

        $afterInvoiceItems = $this->invoiceItemsAuditSnapshot($invoice->fresh());
        $this->dispatchInvoiceAuditAfterCommit('invoice_items_bulk_resynced_from_preinvoice', [
            'invoice_id' => (int) $invoice->id,
            'invoice_uuid' => (string) $invoice->uuid,
            'preinvoice_order_id' => (int) $order->id,
            'customer_id' => $invoice->customer_id ? (int) $invoice->customer_id : null,
            'notes_target' => 'invoice_items.notes',
            'notes_candidate' => [
                'schema_version' => 1,
                'bulk_resync' => [
                    'source' => 'preinvoice_reapproval_sync',
                    'old_total' => $oldInvoiceTotal,
                    'new_total' => (int) $total,
                    'total_difference' => (int) $total - $oldInvoiceTotal,
                    'warning' => 'این مسیر همه invoice_items را حذف و دوباره ایجاد می‌کند؛ notes آیتم‌ها در پیاده‌سازی آینده باید هنگام بازسازی preserve شوند.',
                ],
            ],
            'before_items' => $beforeInvoiceItems,
            'after_items' => $afterInvoiceItems,
        ]);
    }

    private function invoiceItemsAuditSnapshot(Invoice $invoice): array
    {
        return $invoice->items()
            ->orderBy('id')
            ->get(['id', 'invoice_id', 'product_id', 'variant_id', 'quantity', 'price', 'line_discount_amount', 'line_total'])
            ->map(fn (InvoiceItem $item) => [
                'id' => (int) $item->id,
                'invoice_id' => (int) $item->invoice_id,
                'product_id' => (int) $item->product_id,
                'variant_id' => $item->variant_id !== null ? (int) $item->variant_id : null,
                'quantity' => (int) $item->quantity,
                'price' => (int) $item->price,
                'line_discount_amount' => (int) ($item->line_discount_amount ?? 0),
                'line_total' => (int) $item->line_total,
            ])->values()->all();
    }

    private function dispatchInvoiceAuditAfterCommit(string $action, array $payload): void
    {
        $dispatch = static fn () => InvoiceChangeAuditRequested::dispatch($action, $payload);

        if (DB::transactionLevel() > 0) {
            DB::afterCommit($dispatch);
            return;
        }

        $dispatch();
    }

    private function resolveCustomer(array $validated, ?PreinvoiceOrder $order = null): ?Customer
    {
        $cid = (int) ($validated['customer_id'] ?? 0);
        if ($cid <= 0) return null; // Empty autosave snapshots remain drafts.
        $customer = Customer::query()->lockForUpdate()->find($cid);
        // The customer row is also locked by transfers: ownership cannot change mid-save.
        if (!$order) {
            $uuid = $validated['draft_uuid'] ?? $validated['autosave_uuid'] ?? null;
            if ($uuid) $order = PreinvoiceOrder::where('uuid', $uuid)->where('created_by', auth()->id())->first();
        }
        app(\App\Services\CustomerSaleAuthorization::class)->assertCanSell($customer, auth()->user(), $validated['sale_authorization_context'] ?? null, $order);
        return $customer;
    }

    private function editableAutosaveOrder(?string $uuid): ?PreinvoiceOrder
    {
        $uuid = trim((string) $uuid);
        if ($uuid === '') {
            return null;
        }

        $order = PreinvoiceOrder::query()
            ->where('uuid', $uuid)
            ->where('created_by', auth()->id())
            ->where('status', PreinvoiceOrder::STATUS_DRAFT)
            ->lockForUpdate()
            ->first();
        abort_unless($order, 409, 'پیش‌نویس دیگر قابل ذخیره نیست؛ صفحه را تازه کنید و نسخه معتبر را بازیابی کنید.');

        return $order;
    }

    private function orderCustomerName(array $validated, ?Customer $customer): string
    {
        $name = trim((string) ($validated['customer_name'] ?? ''));
        if ($name !== '') return $name;

        if ($customer) {
            $full = trim(($customer->first_name ?? '') . ' ' . ($customer->last_name ?? ''));
            if ($full !== '') return $full;
        }

        return '';
    }

    private function orderCustomerMobile(array $validated, ?Customer $customer): string
    {
        $mobile = trim((string) ($validated['customer_mobile'] ?? ''));
        if ($mobile !== '') return $mobile;

        if ($customer && !empty($customer->mobile)) {
            return (string) $customer->mobile;
        }

        return '';
    }

    private function orderDescription(array $validated): ?string
    {
        $description = trim((string) ($validated['description'] ?? ''));

        return $description !== '' ? $description : null;
    }

    private function orderPaymentTermsNote(array $validated): ?string
    {
        $paymentTermsNote = trim((string) ($validated['payment_terms_note'] ?? ''));

        return $paymentTermsNote !== '' ? $paymentTermsNote : null;
    }

    private function orderCustomerAddress(array $validated, ?Customer $customer, ?int $shippingId): ?string
    {
        if ($shippingId === null || $this->isInPersonShippingId($shippingId)) {
            return null;
        }

        $address = trim((string) ($validated['customer_address'] ?? ''));
        if ($address !== '') return $address;

        if ($customer && !empty($customer->address)) {
            return (string) $customer->address;
        }

        return null;
    }

    private function orderProvinceId(array $validated, ?Customer $customer, ?int $shippingId): ?int
    {
        if ($shippingId === null || $this->isInPersonShippingId($shippingId)) {
            return null;
        }

        if (!empty($validated['province_id'])) {
            return (int) $validated['province_id'];
        }

        if ($customer && !empty($customer->province_id)) {
            return (int) $customer->province_id;
        }

        return null;
    }

    private function orderCityId(array $validated, ?Customer $customer, ?int $shippingId): ?int
    {
        if ($shippingId === null || $this->isInPersonShippingId($shippingId)) {
            return null;
        }

        if (!empty($validated['city_id'])) {
            return (int) $validated['city_id'];
        }

        if ($customer && !empty($customer->city_id)) {
            return (int) $customer->city_id;
        }

        return null;
    }


    private function validatedShippingId(array $validated): ?int
    {
        $shippingId = (int) ($validated['shipping_id'] ?? 0);

        return $shippingId > 0 ? $shippingId : null;
    }

    private function resolveShippingPrice(int $shippingId): int
    {
        if (SalesWorkflow::enabled()) {
            // The chosen method is only a preference until dispatch.
            return 0;
        }

        return (int) ShippingMethod::query()->whereKey($shippingId)->value('price');
    }

    private function isInPersonShippingId(?int $shippingId): bool
    {
        $shippingId = (int) $shippingId;
        if ($shippingId <= 0) return false;

        $name = (string) ShippingMethod::query()->whereKey($shippingId)->value('name');
        if ($name === '') return false;

        return str_contains($name, 'حضوری') || str_contains($name, 'مراجعه');
    }

    private function syncItems(PreinvoiceOrder $order, array $products, bool $preserveExistingOrder = false): void
    {
        $existingById = $preserveExistingOrder ? $order->items()->get()->keyBy('id') : collect();
        $keepIds = [];
        $nextOrder = (int) $order->items()->max('sort_order');
        foreach (array_values($products) as $index => $p) {
            $variant = ProductVariant::query()
                ->whereKey((int) $p['variety_id'])
                ->where('product_id', (int) $p['id'])
                ->firstOrFail(['sell_price']);
            $attrs = [
                'product_id' => (int) $p['id'],
                'variant_id' => (int) $p['variety_id'],
                'source_warehouse_id' => \App\Services\SalesWarehouseSource::normalize($p['source_warehouse_id'] ?? null),
                'quantity' => (int) $p['quantity'],
                'price' => (int) ($p['price'] ?? $variant->sell_price ?? 0),
                'line_total' => max(((int) $p['quantity'] * (int) ($p['price'] ?? $variant->sell_price ?? 0)) - (int) ($p['line_discount_amount'] ?? 0), 0),
                'line_discount_amount' => (int) ($p['line_discount_amount'] ?? 0),
            ];
            $itemId = (int) ($p['item_id'] ?? 0);
            if ($preserveExistingOrder && $itemId > 0 && $existingById->has($itemId)) {
                $item = $existingById->get($itemId);
                $item->update($attrs);
                $keepIds[] = $item->id;
            } else {
                $attrs['sort_order'] = $preserveExistingOrder ? ++$nextOrder : ($index + 1);
                $keepIds[] = $order->items()->create($attrs)->id;
            }
        }
        if ($preserveExistingOrder) {
            $order->items()->whereNotIn('id', $keepIds)->delete();
        }
    }


    private function finalizeDraftReservations(PreinvoiceOrder $order, ?string $reservationToken, array $products, ?array $reservationMeta = null): void
    {
        $reservationMeta ??= $this->reservationExpirationForCustomer($order->customer);
        $required = [];
        foreach ($products as $row) {
            $productId = (int) ($row['id'] ?? 0);
            $variantId = (int) ($row['variety_id'] ?? 0);
            $quantity = (int) ($row['quantity'] ?? 0);
            if ($productId <= 0 || $variantId <= 0 || $quantity <= 0) {
                continue;
            }

            $key = \App\Services\SalesWarehouseSource::key($productId, $variantId, $row['source_warehouse_id'] ?? null);
            if (! isset($required[$key])) {
                $required[$key] = [
                    'product_id' => $productId,
                    'variant_id' => $variantId,
                    'source_warehouse_id' => \App\Services\SalesWarehouseSource::normalize($row['source_warehouse_id'] ?? null),
                    'quantity' => 0,
                ];
            }
            $required[$key]['quantity'] += $quantity;
        }

        $reservedRows = collect();
        if ($reservationToken && auth()->check()) {
            $reservedRows = PreinvoiceDraftReservation::query()
                ->where('token', $reservationToken)
                ->where('user_id', auth()->id())
                ->whereNull('converted_at')
                ->whereNull('preinvoice_order_id')
                ->whereIn('reservation_scope', ['temporary_online', 'temporary_in_person'])
                ->whereNull('released_at')
                ->where(function ($query) {
                    $query->whereNull('expires_at')->orWhere('expires_at', '>', now());
                })
                ->lockForUpdate()
                ->get();
        }

        $reserved = [];
        foreach ($reservedRows as $row) {
            $key = \App\Services\SalesWarehouseSource::key((int) $row->product_id, (int) $row->variant_id, $row->source_warehouse_id);
            if (isset($required[$key]) && ($row->source_warehouse_id ?? null) !== ($required[$key]['source_warehouse_id'] ?? null)) throw ValidationException::withMessages(['products'=>'انبار رزرو با ردیف سند هماهنگ نیست.']);
            $reserved[$key] = ($reserved[$key] ?? 0) + (int) $row->quantity;
        }

        foreach ($required as $key => $row) {
            $coveredQty = (int) ($reserved[$key] ?? 0);
            $missingQty = max(0, (int) $row['quantity'] - $coveredQty);
            if ($missingQty > 0) {
                $this->reserveStockForItem((int) $row['product_id'], (int) $row['variant_id'], $missingQty, $row['source_warehouse_id'] ?? null);
            }
        }

        foreach ($reservedRows as $row) {
            $key = \App\Services\SalesWarehouseSource::key((int) $row->product_id, (int) $row->variant_id, $row->source_warehouse_id);
            $requiredQty = (int) ($required[$key]['quantity'] ?? 0);
            $reservedQty = (int) $row->quantity;

            if ($requiredQty <= 0) {
                $this->releaseStockForItem((int) $row->product_id, (int) $row->variant_id, $reservedQty, $row->source_warehouse_id);
                $row->delete();
                continue;
            }

            if ($reservedQty > $requiredQty) {
                $this->releaseStockForItem((int) $row->product_id, (int) $row->variant_id, $reservedQty - $requiredQty, $row->source_warehouse_id);
                $row->quantity = $requiredQty;
            }

            $row->preinvoice_order_id = $order->id;
            $row->converted_at = null;
            $row->expires_at = $reservationMeta['expires_at'];
            $row->reservation_scope = 'official';
            $row->save();
        }
    }


    public function syncPreinvoiceReservations(PreinvoiceOrder $order, bool $stockAlreadyAdjusted = false, ?array $reservationMeta = null): void
    {
        $reservationMeta ??= $this->reservationExpirationForCustomer($order->customer);
        $order->loadMissing('items');

        $required = [];
        foreach ($order->items as $item) {
            $productId = (int) $item->product_id;
            $variantId = (int) $item->variant_id;
            $quantity = (int) $item->quantity;
            if ($productId <= 0 || $variantId <= 0 || $quantity <= 0) {
                continue;
            }

            $key = \App\Services\SalesWarehouseSource::key($productId, $variantId, $item->source_warehouse_id);
            if (! isset($required[$key])) {
                $required[$key] = ['product_id' => $productId, 'variant_id' => $variantId, 'source_warehouse_id' => $item->source_warehouse_id, 'quantity' => 0];
            }
            $required[$key]['quantity'] += $quantity;
        }

        $rows = PreinvoiceDraftReservation::query()
            ->where('preinvoice_order_id', $order->id)
            ->whereNull('released_at')
            ->whereNull('release_reason')
            ->lockForUpdate()
            ->get()
            ->groupBy(fn (PreinvoiceDraftReservation $row) => \App\Services\SalesWarehouseSource::key((int) $row->product_id, (int) $row->variant_id, $row->source_warehouse_id));

        if (! $stockAlreadyAdjusted) {
            $shortfalls = [];
            $messages = [];
            $suggested = [];
            foreach ($required as $key => $row) {
                foreach ($rows->get($key,collect()) as $heldRow) if (($heldRow->source_warehouse_id ?? null) !== ($row['source_warehouse_id'] ?? null)) throw ValidationException::withMessages(['products'=>'انبار رزرو رسمی با سند هماهنگ نیست.']);
                $held = (int) $rows->get($key, collect())->sum('quantity');
                // Automatic bundles have allocated component stock, not physical SKU stock.
                $available = app(\App\Services\PreinvoiceBundleStockService::class)->free((int) $row['product_id'], (int) $row['variant_id'], $row['source_warehouse_id'] ?? null);
                $maximum = $held + $available;
                $suggested[] = $row + ['requested_quantity' => $row['quantity'], 'remove' => $maximum <= 0];
                $suggested[array_key_last($suggested)]['quantity'] = min($row['quantity'], $maximum);
                if ($row['quantity'] > $maximum) {
                    $variant = ProductVariant::with('product:id,name')->findOrFail($row['variant_id']);
                    $productName = (string) ($variant->product?->name ?? 'نامشخص');
                    $variantName = (string) ($variant->variant_name ?? $variant->variety_name ?? $variant->variant_code ?? $variant->id);
                    $delta = $row['quantity'] - $held;
                    $message = "موجودی کافی برای ثبت نهایی وجود ندارد. کالا: {$productName} | تنوع: {$variantName} | تعداد درخواستی: {$delta} | موجودی قابل فروش: {$available}";
                    $messages[] = $message;
                    $shortfalls[] = $row + ['product_name' => $productName, 'variant_name' => $variantName,
                        'requested_quantity' => $delta, 'available_quantity' => $available, 'max_allowed' => $maximum, 'message' => $message];
                }
            }
            if ($shortfalls !== []) {
                throw new PreinvoiceItemStockException($shortfalls, $suggested, $messages);
            }
        }

        foreach ($required as $key => $row) {
            $reservations = $rows->get($key, collect());
            $reservation = $reservations->first();
            $currentQty = (int) $reservations->sum('quantity');
            $requiredQty = (int) $row['quantity'];
            $delta = $requiredQty - $currentQty;

            if ($delta > 0 && ! $stockAlreadyAdjusted) {
                $this->reserveStockForItem((int) $row['product_id'], (int) $row['variant_id'], $delta, $row['source_warehouse_id'] ?? null);
            } elseif ($delta < 0 && ! $stockAlreadyAdjusted) {
                $this->releaseStockForItem((int) $row['product_id'], (int) $row['variant_id'], abs($delta), $row['source_warehouse_id'] ?? null);
            }

            if ($reservation) {
                $reservation->quantity = $requiredQty;
                $reservation->expires_at = $reservationMeta['expires_at'];
                $reservation->converted_at = null;
                $reservation->reservation_scope = 'official';
                $reservation->save();

                $reservations->skip(1)->each->delete();
            } else {
                PreinvoiceDraftReservation::query()->create([
                    'token' => (string) Str::uuid(),
                    'source_warehouse_id' => $row['source_warehouse_id'] ?? null,
                    'user_id' => $order->created_by,
                    'preinvoice_order_id' => $order->id,
                    'product_id' => (int) $row['product_id'],
                    'variant_id' => (int) $row['variant_id'],
                    'quantity' => $requiredQty,
                    'expires_at' => $reservationMeta['expires_at'],
                    'converted_at' => null,
                    'reservation_scope' => 'official',
                ]);
            }
        }

        foreach ($rows as $key => $reservations) {
            if (isset($required[$key])) {
                continue;
            }

            if (! $stockAlreadyAdjusted) {
                $first = $reservations->first();
                $this->releaseStockForItem((int) $first->product_id, (int) $first->variant_id, (int) $reservations->sum('quantity'), $first->source_warehouse_id);
            }
            foreach ($reservations as $reservation) {
                $reservation->forceFill([
                    'released_at' => now(),
                    'released_by' => auth()->id(),
                    'release_reason' => 'preinvoice_item_removed',
                    'release_note' => 'ردیف پیش‌فاکتور حذف شد یا مقدار آن صفر شد.',
                ])->save();
            }
        }
    }

    private function activeDraftReservationQuantities(?string $reservationToken): array
    {
        if (! $reservationToken || ! auth()->check()) {
            return [];
        }

        return PreinvoiceDraftReservation::query()
            ->where('token', $reservationToken)
            ->where('user_id', auth()->id())
            ->whereNull('converted_at')
            ->whereNull('preinvoice_order_id')
            ->whereIn('reservation_scope', ['temporary_online', 'temporary_in_person'])
            ->whereNull('released_at')
            ->where(function ($query) {
                $query->whereNull('expires_at')->orWhere('expires_at', '>', now());
            })
            ->get()->groupBy(fn($row)=>\App\Services\SalesWarehouseSource::key((int)$row->product_id,(int)$row->variant_id,$row->source_warehouse_id))
            ->map(fn($rows)=>(int)$rows->sum('quantity'))
            ->all();
    }

    private function reserveStockForItem(int $productId, int $variantId, int $quantity, ?int $source = null): void
    {
        ReservationSideEffects::run(function () use ($productId, $variantId, $quantity, $source) {
            if ($quantity <= 0) {
                return;
            }

            $variant = ProductVariant::query()
                ->with('product:id,name')
                ->whereKey($variantId)
                ->where('is_active', true)
                ->where('sales_enabled', true)
                ->lockForUpdate()
                ->firstOrFail();

            $bundleStock = app(\App\Services\PreinvoiceBundleStockService::class);
            $available = $bundleStock->free($productId, $variantId, $source);
            if ($available < $quantity) {
                $productName = (string) ($variant->product?->name ?? 'نامشخص');
                $variantName = (string) ($variant->variant_name ?? $variant->variety_name ?? $variant->variant_code ?? $variant->id);
                throw ValidationException::withMessages([
                    'products' => "موجودی کافی برای ثبت نهایی وجود ندارد. کالا: {$productName} | تنوع: {$variantName} | تعداد درخواستی: {$quantity} | موجودی قابل فروش: {$available}",
                ]);
            }

            $bundleStock->reserve($productId, $variantId, $quantity, $source);
            ReservationSideEffects::touchProduct($productId);
        });
    }

    private function releaseStockForItem(int $productId, int $variantId, int $quantity, ?int $source = null): void
    {
        ReservationSideEffects::run(function () use ($productId, $variantId, $quantity, $source) {
            if ($quantity <= 0) {
                return;
            }

            app(\App\Services\PreinvoiceBundleStockService::class)->release($productId, $variantId, $quantity, $source);
            ReservationSideEffects::touchProduct($productId);
        });
    }

    private function reservationExpirationForCustomer(?Customer $customer): array
    {
        return [
            'expires_at' => now()->addHours(24),
        ];
    }

    private function finalSubmitSuccessMessage(array $reservationMeta): string
    {
        if (SalesWorkflow::enabled()) {
            return !empty($reservationMeta['resubmitted'])
                ? 'پیش‌فاکتور با حفظ مهلت رزرو اولیه دوباره به مدیر فروش ارسال شد.'
                : 'پیش‌فاکتور به مدیر فروش ارسال شد. مهلت رزرو کالا از اولین ارسال ۲۴ ساعت است.';
        }
        return '✅ پیش‌فاکتور ثبت نهایی شد، موجودی به مدت ۲۴ ساعت رزرو شد و به صف تایید مالی ارسال شد.';
    }

    private function reserveOrderStock(PreinvoiceOrder $order): void
    {
        $order->loadMissing('items');

        foreach ($order->items as $item) {
            $this->reserveStockForItem((int) $item->product_id, (int) $item->variant_id, (int) $item->quantity, $item->source_warehouse_id);
        }
    }

    private function hasActiveFreeze(PreinvoiceOrder $order): bool
    {
        if (! is_null($order->stock_released_at) || $order->status === PreinvoiceOrder::STATUS_DRAFT) {
            return false;
        }

        if (! is_null($order->stock_frozen_until)) {
            return true;
        }

        return PreinvoiceDraftReservation::query()
            ->where('preinvoice_order_id', $order->id)
            ->where('reservation_scope', 'official')
            ->whereNull('released_at')
            ->exists();
    }

    private function moveConsumedInvoiceStockBackToReservation(array $oldItems, array $newItems): void
    {
        foreach ($oldItems as $row) {
            $this->releaseStockForItem((int) $row['product_id'], (int) $row['variant_id'], (int) $row['quantity'], $row['source_warehouse_id'] ?? null);
        }

        foreach ($newItems as $row) {
            $this->reserveStockForItem((int) $row['product_id'], (int) $row['variant_id'], (int) $row['quantity'], $row['source_warehouse_id'] ?? null);
        }
    }

    private function applyFrozenStockDelta(array $oldItems, array $newItems, bool $centralStockMovedToReserve = true): void
    {
        $oldMap = [];
        foreach ($oldItems as $row) {
            $key = ((int) $row['product_id']) . ':' . ((int) $row['variant_id']).':'.((int)($row['source_warehouse_id']??0));
            $oldMap[$key] = ($oldMap[$key] ?? 0) + (int) $row['quantity'];
        }
        $newMap = [];
        foreach ($newItems as $row) {
            $productId = (int) ($row['product_id'] ?? $row['id'] ?? 0);
            $variantId = (int) ($row['variant_id'] ?? $row['variety_id'] ?? 0);
            $qty = (int) ($row['quantity'] ?? 0);
            $key = $productId . ':' . $variantId . ':' . ((int)($row['source_warehouse_id']??0));
            $newMap[$key] = ($newMap[$key] ?? 0) + $qty;
        }

        foreach (array_unique(array_merge(array_keys($oldMap), array_keys($newMap))) as $key) {
            [$productId, $variantId, $source] = array_map('intval', explode(':', $key));
            $delta = ($newMap[$key] ?? 0) - ($oldMap[$key] ?? 0);
            if ($delta === 0) continue;

            if ($delta > 0) {
                if ($centralStockMovedToReserve || $source) {
                    $this->reserveStockForItem($productId, $variantId, $delta, $source ?: null);
                } else {
                    $this->changeReservedOnly($productId, $variantId, $delta, $source ?: null);
                }
            } else {
                if ($centralStockMovedToReserve || $source) {
                    $this->releaseStockForItem($productId, $variantId, abs($delta), $source ?: null);
                } else {
                    $this->changeReservedOnly($productId, $variantId, $delta, $source ?: null);
                }
            }
        }
    }

    private function releaseReservedStock(PreinvoiceOrder $order): void
    {
        $order->loadMissing('items');
        $centralStockMovedToReserve = $this->hasCentralStockMovedToReserve($order);

        foreach ($order->items as $item) {
            if ($centralStockMovedToReserve) {
                $this->releaseStockForItem((int) $item->product_id, (int) $item->variant_id, (int) $item->quantity, $item->source_warehouse_id);
            } else {
                $this->changeReservedOnly((int) $item->product_id, (int) $item->variant_id, -((int) $item->quantity));
            }
        }

        PreinvoiceDraftReservation::query()
            ->where('preinvoice_order_id', $order->id)
            ->whereNull('released_at')
            ->delete();
    }

    private function hasCentralStockMovedToReserve(PreinvoiceOrder $order): bool
    {
        if (! is_null($order->stock_frozen_until)) {
            return true;
        }

        return PreinvoiceDraftReservation::query()
            ->where('preinvoice_order_id', $order->id)
            ->where('reservation_scope', 'official')
            ->whereNull('released_at')
            ->exists();
    }

    private function coverReservationShortfalls($requiredByVariant, bool $centralStockMovedToReserve): void
    {
        if ($requiredByVariant->isEmpty()) {
            return;
        }

        $variants = ProductVariant::query()
            ->whereIn('id', $requiredByVariant->keys())
            ->lockForUpdate()
            ->get()
            ->keyBy('id');

        foreach ($requiredByVariant as $variantId => $requiredQty) {
            $variant = $variants->get((int) $variantId);
            if (! $variant) {
                continue;
            }

            $shortfall = (int) $requiredQty - (int) $variant->reserved;
            if ($shortfall <= 0) {
                continue;
            }

            if ($centralStockMovedToReserve) {
                $this->reserveStockForItem((int) $variant->product_id, (int) $variant->id, $shortfall);
                continue;
            }

            $available = app(\App\Services\PreinvoiceBundleStockService::class)->free((int) $variant->product_id, (int) $variant->id);
            if ($available >= $shortfall) {
                $this->changeReservedOnly((int) $variant->product_id, (int) $variant->id, $shortfall);
            }
        }
    }

    private function changeReservedOnly(int $productId, int $variantId, int $delta): void
    {
        if ($delta === 0) {
            return;
        }

        ReservationSideEffects::touchProduct($productId);
    }

    private function officialCodeForPreinvoiceConversion(PreinvoiceOrder $order): string
    {
        if (is_string($order->uuid) && preg_match('/^\d{5}$/', $order->uuid) === 1) {
            return $order->uuid;
        }

        $code = DocumentCodeGenerator::generateUnique5DigitCode(PreinvoiceOrder::class);
        $order->update(['uuid' => $code]);

        return $code;
    }


    private function redirectLegacyWarehouseFlow(): \Illuminate\Http\RedirectResponse
    {
        if (SalesWorkflow::enabled()) {
            $user = auth()->user();
            foreach (['vouchers.sales.queue', 'warehouse.shipping.index', 'preinvoice.draft.index', 'sales-workflow.index'] as $route) {
                if ($user && PageAccessCatalog::userCanRoute($user, $route)) {
                    return redirect()->route($route);
                }
            }
            return redirect()->route('access.unassigned');
        }

        return redirect()->route('preinvoice.draft.index')
            ->with('warning', 'روند تایید انبار قدیمی غیرفعال شده است. پیش‌فاکتورها اکنون مستقیم در صف مالی بررسی می‌شوند.');
    }

    private function canHandleFinanceActions(): bool
    {
        $user = auth()->user();

        return $user && PageAccessCatalog::userCan($user, 'page.sales.preinvoice_finance_review');
    }

    private function canHandleWarehouseActions(): bool
    {
        $user = auth()->user();
        if (!$user) {
            return false;
        }

        return PageAccessCatalog::userCan($user, 'page.sales.preinvoice_warehouse_review');
    }


    public function canFinanceEditPreinvoice(PreinvoiceOrder $order, $user): bool
    {
        if ($order->sales_stage !== null) {
            return false;
        }
        if (! $user || ! PageAccessCatalog::userCan($user, 'page.sales.preinvoice_finance_review')) {
            return false;
        }

        return in_array($order->status, [
                PreinvoiceOrder::STATUS_PENDING_FINANCE,
                PreinvoiceOrder::STATUS_WAREHOUSE_APPROVED_WAITING_FINANCE,
                PreinvoiceOrder::STATUS_FINANCE_REVIEWING,
            ], true)
               && ! $order->invoice()->exists()
               && $order->status !== PreinvoiceOrder::STATUS_CONVERTED_TO_INVOICE;
    }

    public function financeEdit(string $uuid)
    {
        abort_unless($this->canHandleFinanceActions(), 403);

        $order = PreinvoiceOrder::with(['items.product', 'items.variant', 'creator:id,name', 'customer:id,crm_customer_id,reservation_tier', 'shippingMethod', 'invoice'])
            ->where('uuid', $uuid)
            ->firstOrFail();

        if ($order->sales_stage !== null) {
            abort_unless($order->sales_stage === 'finance', 403);
            return redirect()->route('sales-workflow.show', $order);
        }
        abort_unless($this->canFinanceEditPreinvoice($order, auth()->user()), $order->invoice ? 409 : 403);

        $zeroPriceItems = $order->items->filter(fn ($item) => (int) $item->price <= 0)->pluck('id')->all();
        $discountEditorState = $this->preinvoiceDiscountHydrator->hydrateForEditing($order);
        $invoiceDiscount = (int) ($discountEditorState['invoice_discount']['amount'] ?? 0);
        $totals = SalesDocumentTotals::calculate($order->items, $invoiceDiscount, (int) $order->shipping_price, ['discount_allocation_mode' => $order->discount_allocation_mode]);
        $customerBalance = $order->customer_id
            ? (int) (Customer::query()->withBalance()->find($order->customer_id)?->balance ?? 0) : 0;

        return view('preinvoice.finance-edit', compact('order', 'zeroPriceItems', 'totals', 'discountEditorState', 'customerBalance'));
    }

    public function financeUpdate(string $uuid, FinanceUpdatePreinvoiceRequest $request)
    {
        abort_unless($this->canHandleFinanceActions(), 403);
        $validated = $request->validated();

        try {
            $order = PreinvoiceOrder::query()->where('uuid', $uuid)->firstOrFail();
            $this->financePreinvoiceEditorService->updateDiscounts($order, $validated, auth()->user());
        } catch (QueryException $exception) {
            Log::error('Finance preinvoice update failed.', $this->financeQueryExceptionContext($exception, $uuid, $validated, $request, $validated['intent'] ?? 'save'));

            return back()->withErrors(['finance_update' => 'ذخیره تغییرات انجام نشد. اطلاعات هیچ تغییری نکرد. لطفاً دوباره تلاش کنید.'])->withInput();
        }

        return redirect()->route('preinvoice.draft.finance.edit', $uuid)
            ->withInput(['payments' => $request->input('payments', [])])
            ->with('success', 'تغییرات مالی ذخیره شد. پرداخت‌های آماده‌شده فقط همراه تأیید مالی ثبت می‌شوند.');
    }

    public function financeSaveAndFinalize(string $uuid, FinanceUpdatePreinvoiceRequest $request)
    {
        abort_unless($this->canHandleFinanceActions(), 403);
        $validated = $request->validated();
        $validated['intent'] = 'save_and_finalize';

        try {
            return ReservationSideEffects::transaction(function () use ($uuid, $validated, $request) {
                $order = PreinvoiceOrder::query()->where('uuid', $uuid)->lockForUpdate()->with('invoice')->firstOrFail();
                abort_if($order->sales_stage !== null, 409, 'برای تطبیق اسناد از صف تأیید مالی استفاده کنید.');
                // Retried approvals and expired reservations retain the existing finalizer behavior.
                if ($order->invoice || $order->status === PreinvoiceOrder::STATUS_CONVERTED_TO_INVOICE
                    || $order->status === PreinvoiceOrder::STATUS_RESERVATION_EXPIRED
                    || ($order->stock_frozen_until && $order->stock_frozen_until->lte(now()))) {
                    return $this->finalize($uuid, $request);
                }
                $updated = $this->financePreinvoiceEditorService->updateDiscounts($order, $validated, auth()->user());
                $request->merge(['finance_version' => FinanceDocumentVersion::token($updated)]);
                $response = $this->finalize($uuid, $request);
                if (! $updated->invoice()->exists()) {
                    throw ValidationException::withMessages(['finance_update' => 'تأیید کامل نشد؛ هیچ تغییری ثبت نشد. صفحه را تازه کنید و دوباره بررسی کنید.']);
                }
                return $response;
            });
        } catch (ValidationException $exception) {
            // The saved version was rolled back with the transaction. Preserve the
            // original version in old input so correcting a payment remains retryable.
            $request->merge(['finance_version' => $validated['finance_version']]);
            throw $exception;
        } catch (QueryException $exception) {
            $request->merge(['finance_version' => $validated['finance_version']]);
            Log::error('Finance preinvoice save-and-finalize update failed.', $this->financeQueryExceptionContext($exception, $uuid, $validated, $request, 'save_and_finalize'));

            return back()->withErrors(['finance_update' => 'ذخیره و تأیید انجام نشد. اطلاعات هیچ تغییری نکرد. لطفاً دوباره تلاش کنید.'])->withInput();
        }
    }

    private function financeQueryExceptionContext(QueryException $exception, string $uuid, array $validated, Request $request, string $intent): array
    {
        return [
            'preinvoice_uuid' => $uuid,
            'user_id' => auth()->id(),
            'route' => optional($request->route())->getName(),
            'intent' => $intent,
            'item_ids' => collect($validated['items'] ?? [])->pluck('id')->values()->all(),
            'exception_class' => $exception::class,
            'exception_message' => $exception->getMessage(),
            'sql_state' => $exception->errorInfo[0] ?? null,
            'driver_error_code' => $exception->errorInfo[1] ?? null,
            'query' => method_exists($exception, 'getSql') ? $exception->getSql() : null,
            'bindings' => method_exists($exception, 'getBindings') ? $exception->getBindings() : [],
            'file' => $exception->getFile(),
            'line' => $exception->getLine(),
        ];
    }

    public function finance(string $uuid)
    {
        abort_unless($this->canHandleFinanceActions(), 403);

        $order = PreinvoiceOrder::with(['items.product', 'items.variant', 'creator:id,name', 'customer:id,crm_customer_id,reservation_tier'])
            ->where('uuid', $uuid)
            ->firstOrFail();
        abort_unless(in_array($order->sales_stage, [null, 'finance'], true), 403);
        if ($order->status === PreinvoiceOrder::STATUS_PENDING_FINANCE && ! $order->invoice()->exists()) {
            return $this->financeEdit($uuid);
        }
        abort_if(! in_array($order->status, [
            PreinvoiceOrder::STATUS_PENDING_FINANCE,
            PreinvoiceOrder::STATUS_WAREHOUSE_APPROVED_WAITING_FINANCE,
            PreinvoiceOrder::STATUS_RESERVATION_EXPIRED,
        ], true), 403);

        $customerBalanceStatus = 'تسویه شده';
        $customerBalanceAmount = 0;

        if (!empty($order->customer_id)) {
            $customer = Customer::query()
                ->withBalance()
                ->find((int) $order->customer_id);

            if ($customer) {
                $balance = (int) $customer->balance;

                if ($balance > 0) {
                    $customerBalanceStatus = 'بدهکار';
                    $customerBalanceAmount = $balance;
                } elseif ($balance < 0) {
                    $customerBalanceStatus = 'بستانکار';
                    $customerBalanceAmount = abs($balance);
                }
            }
        }

        return view('preinvoice.finance', compact('order', 'customerBalanceStatus', 'customerBalanceAmount'));
    }

    private function financeResultRedirect(Invoice $invoice): \Illuminate\Http\RedirectResponse
    {
        $actor = auth()->user();
        if (PageAccessCatalog::userCanRoute($actor, 'invoices.show')
            && $this->accessService->canViewInvoiceReadonly($invoice, $actor)) {
            return redirect()->route('invoices.show', $invoice->uuid);
        }

        return redirect()->route('preinvoice.draft.index');
    }

    public function finalize(string $uuid, Request $request)
    {
        abort_unless($this->canHandleFinanceActions(), 403);

        $order = PreinvoiceOrder::with(['items', 'invoice'])->where('uuid', $uuid)->firstOrFail();
        abort_if($order->sales_stage !== null, 409, 'صدور فاکتور فقط از مسیر تطبیق اسناد مجاز است.');
        if ($order->invoice || $order->status === PreinvoiceOrder::STATUS_CONVERTED_TO_INVOICE) {
            if ($order->invoice) {
                return $this->financeResultRedirect($order->invoice)->with('success', 'این پیش‌فاکتور قبلاً به فاکتور تبدیل شده است.');
            }
            abort(409, 'این پیش‌فاکتور قبلاً تبدیل شده است.');
        }
        if ($order->status === PreinvoiceOrder::STATUS_RESERVATION_EXPIRED || ($order->stock_frozen_until && $order->stock_frozen_until->lte(now()))) {
            $this->reservationExpiryService->expireIfNeeded($order, auth()->user(), 'finance_finalize');
            return redirect()->route('preinvoice.draft.index')->withErrors(['preinvoice' => 'زمان رزرو این پیش‌فاکتور به پایان رسیده است. سند برای بررسی مجدد به فروشنده بازگردانده شد.']);
        }
        $this->reservationService->assertFinanceApprovable($order, auth()->user());
        abort_if(! in_array($order->status, [
            PreinvoiceOrder::STATUS_PENDING_FINANCE,
            PreinvoiceOrder::STATUS_WAREHOUSE_APPROVED_WAITING_FINANCE,
        ], true), 403);

        $validated = $request->validate([
            'finance_version' => ['required', 'string', 'size:64'],
            'payments' => 'nullable|array',
            'payments.*.method' => 'required_with:payments|in:cash,cheque',
            'payments.*.amount' => 'required_with:payments|integer|min:1',
            'payments.*.paid_at' => 'required_with:payments|date',
            'payments.*.note' => 'nullable|string|max:2000',
            'payments.*.tracking_number' => 'nullable|string|max:190',
            'payments.*.payment_identifier' => 'nullable|string|max:190',
            'payments.*.bank_name' => 'nullable|string|max:255',
            'payments.*.cheque_bank_name' => 'nullable|string|max:255',
            'payments.*.cheque_branch_name' => 'nullable|string|max:255',
            'payments.*.cheque_number' => 'required_if:payments.*.method,cheque|nullable|string|max:255',
            'payments.*.cheque_amount' => 'nullable|integer|min:1',
            'payments.*.due_date' => 'nullable|date',
            'payments.*.received_at' => 'nullable|date',
            'payments.*.cheque_due_date' => 'nullable|date',
            'payments.*.cheque_received_at' => 'nullable|date',
            'payments.*.cheque_customer_name' => 'nullable|string|max:255',
            'payments.*.cheque_customer_code' => 'nullable|string|max:255',
            'payments.*.cheque_account_number' => 'nullable|string|max:255',
            'payments.*.cheque_account_holder' => 'nullable|string|max:255',
            'payments.*.cheque_status' => 'nullable|in:pending,registered,unregistered',
        ]);

        try {
            $invoice = ReservationSideEffects::transaction(function () use ($order, $validated) {
                $lockedOrder = PreinvoiceOrder::query()
                    ->whereKey($order->id)
                    ->lockForUpdate()
                    ->with('items')
                    ->firstOrFail();
                $order = $lockedOrder;
                abort_if($order->sales_stage !== null, 409, 'صدور فاکتور فقط از مسیر تطبیق اسناد مجاز است.');
                if ($order->status === PreinvoiceOrder::STATUS_RESERVATION_EXPIRED || ($order->stock_frozen_until && $order->stock_frozen_until->lte(now()))) {
                    $this->reservationExpiryService->expireIfNeeded($order, auth()->user(), 'finance_finalize');
                    throw ValidationException::withMessages(['preinvoice' => 'زمان رزرو این پیش‌فاکتور به پایان رسیده است. سند برای بررسی مجدد به فروشنده بازگردانده شد.']);
                }
                // Only an invoice explicitly linked to this preinvoice may be reused.
                // A matching number alone can belong to a separate Site invoice.
                $existingInvoice = Invoice::query()
                    ->where('preinvoice_order_id', $order->id)
                    ->lockForUpdate()
                    ->first();

                if ($order->status === PreinvoiceOrder::STATUS_CONVERTED_TO_INVOICE) {
                    if ($existingInvoice) {
                        return $existingInvoice;
                    }

                    abort(409, 'این پیش‌فاکتور قبلاً تبدیل شده است، اما فاکتور مرتبط پیدا نشد.');
                }

                $this->reservationService->assertFinanceApprovable($order, auth()->user());
                FinanceDocumentVersion::assertCurrent($order, $validated['finance_version'] ?? null);

                if (! in_array($order->status, [
                    PreinvoiceOrder::STATUS_PENDING_FINANCE,
                    PreinvoiceOrder::STATUS_WAREHOUSE_APPROVED_WAITING_FINANCE,
                ], true)) {
                    abort(403);
                }

                // The old modal and finance editor post different names for cheque dates.
                // Check existing receipts before issuing an invoice or consuming its hold.
                $rows = $validated['payments'] ?? [];
                if ($rows && $order->customer_id) {
                    Customer::withTrashed()->whereKey($order->customer_id)->lockForUpdate()->firstOrFail(['id']);
                    $cheques = $serials = $cashReferences = [];
                    foreach ($rows as $i => $row) {
                        if ($row['method'] === 'cheque') {
                            if (blank($row['due_date'] ?? $row['cheque_due_date'] ?? null)) {
                                throw ValidationException::withMessages(["payments.$i.cheque_due_date" => 'سررسید چک را وارد کنید.']);
                            }
                            $this->paymentService->checkBatchSerial(
                                $serials, $row['cheque_bank_name'] ?? $row['bank_name'] ?? '', $row['cheque_number'],
                                $row['cheque_account_number'] ?? null, "payments.$i.cheque_number"
                            );
                            $cheques[$i] = $row;
                        } elseif (filled($reference = $row['payment_identifier'] ?? $row['tracking_number'] ?? null)) {
                            $key = $this->paymentService->comparisonKey($reference);
                            if ($key === '') continue;
                            if (isset($cashReferences[$row['amount']][$key])) {
                                throw ValidationException::withMessages(["payments.$i.payment_identifier" => 'این شناسه و مبلغ نقدی قبلاً در همین فرم وارد شده است.']);
                            }
                            $cashReferences[$row['amount']][$key] = true;
                            $this->paymentService->assertNewCash(
                                $order->customer_id, (int) $row['amount'], $reference, field: "payments.$i.payment_identifier"
                            );
                        }
                    }
                    if ($cheques) $this->paymentService->assertNewCheques($order->customer_id, $cheques);
                }

                $officialInvoiceUuid = $existingInvoice?->uuid;
                $conflictingInvoice = null;
                if (! $existingInvoice) {
                    $officialInvoiceUuid = $this->officialCodeForPreinvoiceConversion($order);
                    $conflictingInvoice = Invoice::query()
                        ->where('uuid', $officialInvoiceUuid)
                        ->lockForUpdate()
                        ->first(['id', 'uuid', 'preinvoice_order_id', 'external_order_id']);

                    if ($conflictingInvoice) {
                        // Do not rewrite previously issued invoice numbers. Older
                        // site imports can overlap with reserved preinvoice numbers.
                        // The shared sequence allocates a fresh number under a row lock.
                        $officialInvoiceUuid = DocumentCodeGenerator::nextInvoiceCode();
                    }
                }

                foreach ($order->items as $it) {
                    $variant = ProductVariant::query()->with('product:id,name')->whereKey((int) $it->variant_id)->lockForUpdate()->first();
                    $snapshotPrice = (int) ($it->price ?? 0);

                    if ((int) $it->quantity > 0 && $snapshotPrice <= 0) {
                        $name = trim(($variant?->product?->name ?? 'نامشخص') . ' / ' . ($variant?->variant_name ?: $variant?->variety_name ?: ('#' . (int) $it->variant_id)));
                        throw ValidationException::withMessages([
                            'price' => "قیمت کالا/تنوع {$name} صفر است و امکان ثبت فاکتور وجود ندارد.",
                        ]);
                    }

                    $it->price = $snapshotPrice;
                }
                $this->preinvoiceDiscountService->assertIntegrityOrRepair($order);
                $order->refresh()->load('items');
                $totals = SalesDocumentTotals::fromDocument($order);
                $subtotal = (int) $totals['subtotal_before_discount'];
                $discount = (int) $totals['total_discount'];
                $total = (int) $totals['grand_total'];

                // assertFinanceApprovable already locked and verified this order's
                // canonical official reservations. A display cache is never a reason
                // to reserve physical stock a second time during finance approval.

                $invoice = $existingInvoice;

                if ($invoice) {
                    $invoice->items()->delete();
                    $invoice->update([
                        'seller_id' => $order->seller_id,
                        'document_date' => $order->display_document_date,
                        'customer_id' => $order->customer_id ?? null,
                        'customer_name' => $order->customer_name,
                        'customer_mobile' => $order->customer_mobile,
                        'customer_address' => $order->customer_address,
                        'province_id' => $order->province_id,
                        'city_id' => $order->city_id,
                        'shipping_id' => $order->shipping_id,
                        'shipping_price' => (int) $order->shipping_price,
                        'discount_amount' => (int) $discount,
                        'discount_breakdown' => $order->discount_breakdown,
                        'invoice_discount_type' => $order->invoice_discount_type,
                        'invoice_discount_value' => $order->invoice_discount_value ?? 0,
                        'invoice_discount_amount' => (int) ($order->invoice_discount_amount ?? 0),
                        'product_discount_amount' => (int) ($order->product_discount_amount ?? 0),
                        'discount_allocation_mode' => $order->discount_allocation_mode,
                        'subtotal' => (int) $subtotal,
                        'total' => (int) $total,
                        'status' => Invoice::STATUS_PENDING_COLLECTION,
                        'status_changed_at' => now(),
                        'status_changed_by' => auth()->id(),
                    ]);
                } else {
                    $invoice = Invoice::create([
                        'uuid' => $officialInvoiceUuid,
                        'preinvoice_order_id' => $order->id,
                        'seller_id' => $order->seller_id,
                        'document_date' => $order->display_document_date,

                        'customer_id' => $order->customer_id ?? null,
                        'customer_name' => $order->customer_name,
                        'customer_mobile' => $order->customer_mobile,
                        'customer_address' => $order->customer_address,
                        'province_id' => $order->province_id,
                        'city_id' => $order->city_id,

                        'shipping_id' => $order->shipping_id,
                        'shipping_price' => (int) $order->shipping_price,
                        'discount_amount' => (int) $discount,
                        'discount_breakdown' => $order->discount_breakdown,
                        'invoice_discount_type' => $order->invoice_discount_type,
                        'invoice_discount_value' => $order->invoice_discount_value ?? 0,
                        'invoice_discount_amount' => (int) ($order->invoice_discount_amount ?? 0),
                        'product_discount_amount' => (int) ($order->product_discount_amount ?? 0),
                        'discount_allocation_mode' => $order->discount_allocation_mode,
                        'subtotal' => (int) $subtotal,
                        'total' => (int) $total,
                        'status' => Invoice::STATUS_PENDING_COLLECTION,
                    ]);
                }

                if ($conflictingInvoice) {
                    ActivityLogger::log(
                        'invoice_number_collision_resolved',
                        $invoice,
                        'تداخل شماره قدیمی پیش‌فاکتور و فاکتور سایت برطرف شد؛ فاکتور جدید با شماره آزاد صادر شد.',
                        [
                            'preinvoice_id' => (int) $order->id,
                            'original_preinvoice_number' => (string) $order->uuid,
                            'new_invoice_number' => (string) $invoice->uuid,
                            'occupied_invoice_id' => (int) $conflictingInvoice->id,
                            'occupied_external_order_id' => $conflictingInvoice->external_order_id,
                        ]
                    );
                }

                $supportsBundleSnapshots = Schema::hasColumn('invoice_items', 'bundle_components_snapshot');
                foreach ($order->items as $it) {
                    $invoiceItemData = [
                        'invoice_id' => $invoice->id,
                        'product_id' => (int) $it->product_id,
                        'variant_id' => (int) $it->variant_id,
                        'source_warehouse_id' => $it->source_warehouse_id,
                        'quantity' => (int) $it->quantity,
                        'price' => (int) $it->price,
                        'line_total' => max(((int) $it->price * (int) $it->quantity) - (int) ($it->line_discount_amount ?? 0), 0),
                        'sort_order' => (int) ($it->sort_order ?: 0),
                        'line_discount_amount' => (int) ($it->line_discount_amount ?? 0),
                    ];
                    if ($supportsBundleSnapshots && $it->product?->is_bundle) {
                        // Keep the recipe used when this pre-invoice became an official invoice.
                        $invoiceItemData['bundle_components_snapshot'] = \App\Support\BundleContentsDisplay::fromVariant((int) $it->variant_id);
                    }
                    InvoiceItem::create($invoiceItemData);
                }

                if (!empty($invoice->customer_id)) {
                    CustomerLedger::query()->updateOrCreate(
                        [
                            'customer_id' => (int) $invoice->customer_id,
                            'type' => 'debit',
                            'reference_type' => Invoice::class,
                            'reference_id' => $invoice->id,
                        ],
                        [
                            'amount' => (int) $invoice->total,
                            'note' => 'ثبت/بروزرسانی بدهکاری بابت فاکتور فروش ' . $invoice->uuid,
                        ]
                    );
                }

                foreach (($validated['payments'] ?? []) as $paymentRow) {
                    $payload = $paymentRow;
                    if (($payload['method'] ?? null) === 'cheque') {
                        $payload['cheque_amount'] = (int) ($payload['amount'] ?? 0);
                    }

                    $this->paymentService->registerForInvoice(
                        $invoice,
                        $payload,
                        $invoice->customer_id ? (int) $invoice->customer_id : null,
                        auth()->id()
                    );
                }

                $this->reservationService->consumeOfficialReservationsForOrder($order, auth()->user());

                $order->update([
                    'status' => PreinvoiceOrder::STATUS_CONVERTED_TO_INVOICE,
                    'total_price' => (int) $total,
                    'stock_frozen_until' => null,
                    'stock_released_at' => now(),
                ]);

                try {
                    $this->notificationService->notifyRoleAfterCommit(
                        'warehouse',
                        'invoice_created_for_collection',
                        'فاکتور جدید آماده جمع‌آوری است',
                        "فاکتور شماره {$invoice->uuid} برای مشتری {$invoice->customer_name} تایید مالی شد و وارد صف جمع‌آوری انبار شد.",
                        route('vouchers.sales.queue'),
                        ['level' => 'success', 'priority' => 'important', 'data' => ['document_type' => 'فاکتور'], 'notifiable_type' => Invoice::class, 'notifiable_id' => $invoice->id, 'unique_key' => "warehouse_invoice_ready:{$invoice->id}"]
                    );
                } catch (\Throwable $exception) {
                    report($exception);
                }
                if (!empty($order->created_by)) {
                    $this->notificationService->notifyUserAfterCommit(
                        (int)$order->created_by,
                        'preinvoice_finance_approved',
                        'پیش‌فاکتور شما تایید مالی شد',
                        "پیش‌فاکتور مشتری «{$order->customer_name}» تایید مالی شد و به فاکتور شماره «{$invoice->uuid}» تبدیل شد. وضعیت فعلی: در صف جمع‌آوری انبار.",
                        route('vouchers.sales.show', $invoice->uuid),
                        ['level' => 'success', 'priority' => 'important', 'data' => ['document_type' => 'فاکتور'], 'notifiable_type' => Invoice::class, 'notifiable_id' => $invoice->id, 'unique_key' => "operator_finance_approved:{$order->id}:{$order->created_by}"]
                    );
                }

                return $invoice;
            });

        } catch (ValidationException $exception) {
            if (array_key_exists('price', $exception->errors())) {
                return redirect()->route('preinvoice.draft.finance.edit', $uuid)->withErrors($exception->errors())->withInput();
            }

            throw $exception;
        }

        return $this->financeResultRedirect($invoice)
            ->with('success', '✅ تایید مالی انجام شد و پیش‌فاکتور به فاکتور/حواله انبار تبدیل شد.');
    }

    public function financeReturn(string $uuid, Request $request)
    {
        abort_unless($this->canHandleFinanceActions(), 403);

        $data = $request->validate([
            'reason' => 'required|string|max:2000',
        ]);

        DB::transaction(function () use ($uuid, $data) {
            $order = PreinvoiceOrder::query()->where('uuid', $uuid)->lockForUpdate()->firstOrFail();
            abort_if($order->sales_stage !== null, 409, 'از گزینهٔ برگشت به مدیر فروش استفاده کنید.');
            abort_if(! in_array($order->status, [
                PreinvoiceOrder::STATUS_PENDING_FINANCE,
                PreinvoiceOrder::STATUS_WAREHOUSE_APPROVED_WAITING_FINANCE,
            ], true), 403);

            $this->reservationService->assertFinanceApprovable($order, auth()->user());
            $this->reservationService->assertFinanceApprovable($order, auth()->user());
            abort_if($order->invoice()->exists(), 422, 'این پیش‌فاکتور قبلاً به فاکتور تبدیل شده است.');
            $oldStatus = (string) $order->status;
            $release = $this->reservationService->releaseOfficialReservationsForOrder($order, PreinvoiceOrder::STATUS_RETURNED_TO_SALES, $data['reason'], auth()->user());
            $order->update([
                'status' => PreinvoiceOrder::STATUS_RETURNED_TO_SALES,
                'warehouse_reject_reason' => $data['reason'],
                'stock_released_at' => now(),
                'stock_frozen_until' => null,
            ]);
            $order->reviews()->create([
                'user_id' => auth()->id(),
                'action' => 'finance_returned_preinvoice',
                'reason' => $data['reason'],
                'before_items' => $this->snapshotItems($order),
                'after_items' => $this->snapshotItems($order),
            ]);
            ActivityLogger::log('finance_returned_preinvoice', $order->fresh(), 'پیش‌فاکتور توسط مالی جهت اصلاح برگشت داده شد.', [
                'old_status' => $oldStatus,
                'new_status' => PreinvoiceOrder::STATUS_RETURNED_TO_SALES,
                'reason' => $data['reason'],
                'released_reservations' => $release['released_reservations'] ?? 0,
                'released_quantity' => $release['released_quantity'] ?? 0,
            ]);
            if (!empty($order->created_by)) {
                $this->notificationService->notifyUserAfterCommit((int) $order->created_by, 'preinvoice_returned_to_sales', 'پیش‌فاکتور برای اصلاح برگشت خورد', 'پیش‌فاکتور مشتری «' . $order->customer_name . '» توسط مالی برگشت داده شد. علت: ' . $data['reason'], route('preinvoice.my.show', $order->uuid), ['level' => 'warning', 'priority' => 'urgent', 'data' => ['document_type' => 'پیش‌فاکتور', 'reason' => $data['reason']], 'notifiable_type' => PreinvoiceOrder::class, 'notifiable_id' => $order->id, 'unique_key' => "operator_finance_returned:{$order->id}:{$order->created_by}"]);
            }
        });

        return redirect()->route('preinvoice.draft.index')->with('success', '✅ پیش‌فاکتور به فروشنده ارجاع شد.');
    }

    public function financeCancel(string $uuid, Request $request)
    {
        abort_unless($this->canHandleFinanceActions(), 403);

        $data = $request->validate([
            'reason' => 'required|string|max:2000',
        ]);

        DB::transaction(function () use ($uuid, $data) {
            $order = PreinvoiceOrder::query()->where('uuid', $uuid)->lockForUpdate()->firstOrFail();
            abort_if($order->sales_stage !== null, 409, 'این سفارش را برای اصلاح به مدیر فروش بازگردانید.');
            abort_if(! in_array($order->status, [
                PreinvoiceOrder::STATUS_PENDING_FINANCE,
                PreinvoiceOrder::STATUS_WAREHOUSE_APPROVED_WAITING_FINANCE,
            ], true), 403);

            $oldStatus = (string) $order->status;
            $release = $this->reservationService->releaseOfficialReservationsForOrder($order, PreinvoiceOrder::STATUS_CANCELLED_BY_FINANCE, $data['reason'], auth()->user());
            $order->update([
                'status' => PreinvoiceOrder::STATUS_CANCELLED_BY_FINANCE,
                'warehouse_reject_reason' => $data['reason'],
                'stock_released_at' => now(),
                'stock_frozen_until' => null,
            ]);
            $order->reviews()->create([
                'user_id' => auth()->id(),
                'action' => 'finance_cancelled_preinvoice',
                'reason' => $data['reason'],
                'before_items' => $this->snapshotItems($order),
                'after_items' => $this->snapshotItems($order),
            ]);
            ActivityLogger::log('finance_cancelled_preinvoice', $order->fresh(), 'پیش‌فاکتور توسط مالی کنسل شد.', [
                'old_status' => $oldStatus,
                'new_status' => PreinvoiceOrder::STATUS_CANCELLED_BY_FINANCE,
                'reason' => $data['reason'],
                'released_reservations' => $release['released_reservations'] ?? 0,
                'released_quantity' => $release['released_quantity'] ?? 0,
            ]);
            if (!empty($order->created_by)) {
                $this->notificationService->notifyUserAfterCommit((int) $order->created_by, 'preinvoice_cancelled_by_finance', 'پیش‌فاکتور توسط مالی کنسل شد', 'پیش‌فاکتور مشتری «' . $order->customer_name . '» توسط مالی کنسل شد. علت: ' . $data['reason'], route('preinvoice.my.show', $order->uuid), ['level' => 'danger', 'priority' => 'urgent', 'data' => ['document_type' => 'پیش‌فاکتور', 'reason' => $data['reason']], 'notifiable_type' => PreinvoiceOrder::class, 'notifiable_id' => $order->id, 'unique_key' => "operator_finance_cancelled:{$order->id}:{$order->created_by}"]);
            }
        });

        return redirect()->route('preinvoice.draft.index')->with('success', '✅ پیش‌فاکتور با دلیل کنسل شد.');
    }

}
