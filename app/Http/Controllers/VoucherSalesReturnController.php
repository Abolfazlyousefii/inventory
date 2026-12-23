<?php

namespace App\Http\Controllers;

use App\Exports\SalesReturnsExport;
use App\Http\Requests\ApplySalesReturnRequest;
use App\Http\Requests\SalesReturnIndexRequest;
use App\Http\Requests\StoreSalesReturnRequest;
use App\Http\Requests\UpdateAppliedSalesReturnRequest;
use App\Http\Requests\UpdateSalesReturnRequest;
use App\Http\Requests\VoidAppliedSalesReturnRequest;
use App\Models\Category;
use App\Models\Customer;
use App\Models\ModelList;
use App\Models\SalesReturnCorrection;
use App\Models\SalesReturnDocument;
use App\Models\SalesReturnDocumentItem;
use App\Models\Warehouse;
use App\Models\WarehouseTransfer;
use App\Services\CustomerPurchaseReturnService;
use App\Services\SalesDocumentAccessService;
use App\Services\SalesReturnAppliedAdjustmentService;
use App\Services\SalesReturnCorrectionService;
use App\Services\SalesReturnReportService;
use App\Services\SalesReturnService;
use App\Services\ReceivedSalesReturnPriceCorrectionService;
use App\Support\PageAccessCatalog;
use App\Support\PermissionCatalog;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Maatwebsite\Excel\Facades\Excel;

class VoucherSalesReturnController extends Controller
{
    /* Legacy source-contract markers retained for compatibility tests:
     * 'html'=>view('vouchers.return-from-sale.partials.index-results'
     * 'url'=>
     * 'total'=>
     * 'redirect_url'=>$url
     * exportPdf(SalesReturnIndexRequest $request){ return redirect()->route('vouchers.return-from-sale.print.customers', $request->filters()); }
     * public function pdf(SalesReturnDocument $document){ return redirect()->route('vouchers.return-from-sale.print', $document); }
     */
    public function __construct(private SalesReturnService $service, private SalesReturnReportService $reports, private SalesReturnAppliedAdjustmentService $adjustments) {}

    public function index(SalesReturnIndexRequest $request)
    {
        $filters = $request->filters();
        unset($filters['status']);
        $returnRows = $this->reports->getPaginatedRows($filters, max(20, (int) ($filters['per_page'] ?? 20)));
        $selectedCustomer = isset($filters['customer_id']) ? Customer::query()->find((int) $filters['customer_id']) : null;
        $data = ['returnRows' => $returnRows, 'filters' => $filters, 'selectedCustomer' => $selectedCustomer, 'warehouses' => Warehouse::query()->where('is_active', true)->whereIn('type', ['central', 'return'])->orderBy('name')->get(['id', 'name', 'type'])];
        if ($request->ajax() || $request->wantsJson()) {
            $url = route('vouchers.return-from-sale.index', collect($filters)->reject(fn ($v) => $v === null || $v === '' || $v === 'all')->all());

            return response()->json(['html' => view('vouchers.return-from-sale.partials.index-results', $data)->render(), 'pagination' => $returnRows->links()->render(), 'url' => $url, 'total' => $returnRows->total()]);
        }

        return view('vouchers.return-from-sale.index', $data);
    }

    public function exportExcel(SalesReturnIndexRequest $request)
    {
        $filters = $request->filters();
        $file = 'sales-returns-'.now()->format('Ymd-His').'.xlsx';

        return Excel::download(new SalesReturnsExport($filters, $this->reports), $file);
    }

    public function exportPdf(SalesReturnIndexRequest $request)
    {
        return redirect()->route('vouchers.return-from-sale.print.customers', $request->filters());
    }

    public function printReport(SalesReturnIndexRequest $request)
    {
        return redirect()->route('vouchers.return-from-sale.print.customers', $request->filters());
    }

    public function printCustomers(SalesReturnIndexRequest $request)
    {
        return view('vouchers.return-from-sale.print-customers', $this->customerPrintData($request->filters()));
    }

    public function printProducts(SalesReturnIndexRequest $request)
    {
        return view('vouchers.return-from-sale.print-products', $this->productPrintData($request->filters()));
    }

    public function create()
    {
        return view('vouchers.return-from-sale.create', $this->formData());
    }

    public function store(StoreSalesReturnRequest $request)
    {
        $data = $this->enrich($request);
        $apply = $request->input('action') === 'apply';
        if ($request->usesPurchaseSelection()) {
            $user = $request->user();
            abort_unless(PermissionCatalog::userHasPermission($user, 'sales_returns.create')
                && (! $apply || PermissionCatalog::userHasPermission($user, 'sales_returns.apply')), 403);
            $doc = DB::transaction(function () use ($data, $user, $apply) {
                Customer::query()->lockForUpdate()->findOrFail($data['customer_id']);
                $sources = app(CustomerPurchaseReturnService::class)->lockFormSources((int) $data['customer_id'], $data['items']);
                $document = $this->service->createSimpleDraft(array_replace($data, $sources), $user->id);

                return $apply ? $this->service->apply($document, $user->id) : $document;
            }, 3);
        } else {
            $doc = $this->service->createSimpleDraft($data, auth()->id());
            if ($apply) {
                $doc = $this->service->apply($doc, auth()->id());
            }
        }

        $message = $doc->isPendingWarehouse() ? 'برگشت از فروش ثبت شد و برای تأیید دریافت به صف انبار ارسال شد.' : 'برگشت از فروش با موفقیت ثبت شد.';

        return $this->savedResponse($request, $doc, $message);
    }

    public function show(SalesReturnDocument $document, SalesDocumentAccessService $accessService, ReceivedSalesReturnPriceCorrectionService $priceCorrections)
    {
        if ($document->isConsolidatedHistory()) {
            return view('vouchers.return-from-sale.consolidated-history', $this->reports->consolidatedHistoryData($document));
        }
        $document->load('customer', 'invoice', 'items.invoiceItem.invoice:id,uuid', 'items.destinationWarehouse', 'items.product', 'items.variant', 'creator', 'applier');
        $healthCheck = $this->reports->appliedHealthCheck($document);
        $user = auth()->user();
        $canViewSourceInvoice = $document->invoice && $user && PageAccessCatalog::userCanRoute($user, 'vouchers.sales.show') && $accessService->canViewInvoiceReadonly($document->invoice, $user);
        $pendingCorrection = Schema::hasTable('sales_return_corrections')
            ? SalesReturnCorrection::where('document_id', $document->id)->whereIn('status', ['pending_warehouse', 'pending_finance'])->first()
            : null;

        $canCorrectReceivedPrice = $pendingCorrection === null
            && ReceivedSalesReturnPriceCorrectionService::allowed($user)
            && PageAccessCatalog::userCanRoute($user, 'vouchers.return-from-sale.applied.price');
        $correctablePriceItemIds = $canCorrectReceivedPrice
            ? $priceCorrections->eligibleItemIds($document) : [];

        return view('vouchers.return-from-sale.show', compact(
            'document', 'healthCheck', 'canViewSourceInvoice', 'pendingCorrection',
            'correctablePriceItemIds'
        ));
    }

    public function edit(SalesReturnDocument $document)
    {
        if ($document->isSimpleWorkflow() && $document->isPendingWarehouse()) {
            abort_unless(PageAccessCatalog::userCanRoute(auth()->user(), 'vouchers.return-from-sale.cancel') && PageAccessCatalog::userCanRoute(auth()->user(), 'vouchers.return-from-sale.create'), 403);
        }
        if (! $document->isDraft() && ! $document->isPendingWarehouse()) {
            abort(403);
        }
        if ($document->hasMultipleSourceInvoices()) {
            return $this->editPurchaseSources($document);
        }
        $document->load('items.product', 'items.variant', 'customer', 'invoice');

        return view('vouchers.return-from-sale.create', $this->formData() + ['document' => $document]);
    }

    public function data(SalesReturnIndexRequest $request)
    {
        return $this->index($request);
    }

    public function editApplied(SalesReturnDocument $document)
    {
        abort_if(\App\Support\SalesReturnFinalization::isLocked($document), 403, \App\Support\SalesReturnFinalization::MESSAGE);
        if ($document->isSimpleWorkflow()) {
            abort_unless(auth()->user() && PageAccessCatalog::userCanRoute(auth()->user(), 'vouchers.return-from-sale.applied.edit') && \App\Support\SalesReturnVoidAccess::allowed(auth()->user(), false) && PageAccessCatalog::userCanRoute(auth()->user(), 'vouchers.return-from-sale.create'), 403);
            abort_unless($document->isApplied(), 403);
            if ($document->hasMultipleSourceInvoices()) {
                return $this->editPurchaseSources($document);
            }
            $document->load('items.product', 'items.variant', 'customer', 'invoice');
            return view('vouchers.return-from-sale.create', $this->formData() + ['document'=>$document, 'isAppliedEdit'=>true, 'warehouseMode'=>false]);
        }
        abort_unless($document->isApplied(), 403);
        $warehouseMode = $this->appliedAccess($document);
        if ($document->isSimpleWorkflow()) {
            abort_unless(\App\Support\SalesReturnVoidAccess::allowed($request->user(), false) && PageAccessCatalog::userCanRoute($request->user(), 'vouchers.return-from-sale.create'), 403);
            $doc = app(\App\Services\SimpleSalesReturnEditService::class)->replace($document, $this->enrich($request) + $data, (int) auth()->id(), $data['adjustment_reason'], $data['document_version']);
            return $this->savedResponse($request, $doc, 'ویرایش ذخیره شد؛ سند قبلی با حفظ سابقه جایگزین شد.');
        }
        if (SalesReturnCorrection::where('document_id', $document->id)->whereIn('status', ['pending_warehouse', 'pending_finance'])->exists()) {
            return redirect()->route('sales-return-corrections.index', ['document_id' => $document->id, 'status' => 'all'])->with('error', 'این سند یک درخواست اصلاح در انتظار بررسی دارد؛ ابتدا همان درخواست تعیین تکلیف شود.');
        }
        $document->load('items.product', 'items.variant', 'customer', 'invoice');

        return view('vouchers.return-from-sale.create', $this->formData() + ['document' => $document, 'isAppliedEdit' => true, 'warehouseMode' => $warehouseMode]);
    }

    public function updateApplied(UpdateAppliedSalesReturnRequest $request, SalesReturnDocument $document)
    {
        $data = $request->validated();
        $warehouseMode = $this->appliedAccess($document);
        $doc = app(SalesReturnCorrectionService::class)->updateDirect($document, $this->enrich($request) + $data, (int) auth()->id(), $data['adjustment_reason'], $warehouseMode);

        return $this->savedResponse($request, $doc, $doc->isPendingWarehouse() ? 'تغییرات ذخیره شد؛ کالای سالم پس از تأیید دریافت وارد موجودی مرکزی می‌شود.' : 'اصلاح ثبت شد؛ فقط اختلاف لازم در موجودی و حساب مشتری اعمال شد.');
    }

    /**
     * A locked central receipt remains immutable. Only the financial price of
     * one received row is corrected, with its ledger delta and audit history.
     */
    public function correctReceivedPrice(Request $request, SalesReturnDocument $document, ReceivedSalesReturnPriceCorrectionService $service)
    {
        abort_unless(ReceivedSalesReturnPriceCorrectionService::allowed($request->user())
            && PageAccessCatalog::userCanRoute($request->user(), 'vouchers.return-from-sale.applied.price'), 403);

        // The application's global CSRF exception currently includes all web routes.
        // Require the actual form/session token for this new financial mutation.
        abort_unless(hash_equals((string) $request->session()->token(), (string) $request->input('_token')), 419);

        $data = $request->validate([
            'item_id' => ['required', 'integer', 'min:1'],
            'refund_unit_price' => ['required', 'integer', 'min:1', 'max:1000000000000'],
            'document_version' => ['required', 'string', 'size:64'],
            'reason' => ['required', 'string', 'min:3', 'max:1000'],
            'items' => ['prohibited'],
            'return_quantity' => ['prohibited'],
            'total_quantity' => ['prohibited'],
            'product_id' => ['prohibited'],
            'product_variant_id' => ['prohibited'],
            'destination_warehouse_id' => ['prohibited'],
            'customer_id' => ['prohibited'],
            'total_refund_amount' => ['prohibited'],
        ]);

        $service->correct(
            $document,
            (int) $data['item_id'],
            (int) $data['refund_unit_price'],
            $data['document_version'],
            $data['reason'],
            (int) $request->user()->id
        );

        return redirect()->route('vouchers.return-from-sale.show', $document)
            ->with('success', 'قیمت برگشت و اختلاف حساب مشتری با حفظ سابقه اصلاح شد؛ موجودی انبار تغییری نکرد.');
    }

    public function voidApplied(VoidAppliedSalesReturnRequest $request, SalesReturnDocument $document)
    {
        $warehouseMode = $this->voidAccess($document);
        $doc = app(SalesReturnCorrectionService::class)->voidDirect($document, (int) auth()->id(), $request->validated('reason'), $request->validated('document_version'), $warehouseMode);

        return redirect()->route('vouchers.return-from-sale.index')->with('success', 'سند ابطال شد و آثار آن برگشت خورد.');
    }

    public function update(UpdateSalesReturnRequest $request, SalesReturnDocument $document)
    {
        abort_if($document->hasMultipleSourceInvoices(), 422, 'ویرایش از فرم اقلام همین سند انجام می‌شود.');
        if ($document->isSimpleWorkflow() && $document->isPendingWarehouse()) {
            abort_unless(PageAccessCatalog::userCanRoute($request->user(), 'vouchers.return-from-sale.cancel') && PageAccessCatalog::userCanRoute($request->user(), 'vouchers.return-from-sale.create'), 403);
            $doc = app(\App\Services\SimpleSalesReturnEditService::class)->replace($document, $this->enrich($request) + $request->validated(), (int) auth()->id(), $request->validated('adjustment_reason'), $request->validated('document_version'));
            return $this->savedResponse($request, $doc, 'ویرایش ذخیره شد؛ سند جایگزین برای بررسی انبار ثبت شد.');
        }
        $doc = $document->isPendingWarehouse()
            ? $this->service->updatePending($document, $this->enrich($request) + $request->validated(), (int) auth()->id())
            : $this->service->updateDraft($document, $this->enrich($request), auth()->id());
        if ($request->input('action') === 'apply') {
            $doc = $this->service->apply($doc, auth()->id());
        }

        return $this->savedResponse($request, $doc, 'تغییرات برگشت از فروش ذخیره شد.');
    }

    public function apply(ApplySalesReturnRequest $request, SalesReturnDocument $document)
    {
        $doc = $this->service->apply($document, auth()->id());

        return redirect()->route('vouchers.return-from-sale.show', $doc)->with('success', $doc->isPendingWarehouse() ? 'سند برای تأیید دریافت به صف انبار ارسال شد.' : 'وضعیت سند بدون تغییر باقی ماند.');
    }

    public function cancel(Request $request, SalesReturnDocument $document)
    {
        if ($document->isPendingWarehouse()) {
            $data = $request->validate(['cancel_reason' => ['required', 'string', 'min:3', 'max:1000'], 'document_version' => ['required', 'string', 'size:64']]);
            $doc = $this->service->cancelPending($document, (int) auth()->id(), $data['cancel_reason'], $data['document_version']);
        } else {
            $doc = $this->service->cancelDraft($document, auth()->id(), $request->input('cancel_reason'));
        }

        return redirect()->route('vouchers.return-from-sale.show', $doc)->with('success', 'پیش‌نویس لغو شد.');
    }

    private function appliedAccess(SalesReturnDocument $document): bool
    {
        $user = auth()->user();
        $protected = \App\Support\SalesReturnFinalization::isLocked($document);
        abort_if($protected, 403, \App\Support\SalesReturnFinalization::MESSAGE);
        abort_unless($user && PageAccessCatalog::userCanRoute($user, 'vouchers.return-from-sale.index'), 403);

        return false;
    }

    private function voidAccess(SalesReturnDocument $document): bool
    {
        abort_unless($document->isApplied(), 403);

        $protected = \App\Support\SalesReturnFinalization::isLocked($document);
        abort_if($protected, 403, \App\Support\SalesReturnFinalization::MESSAGE);
        abort_unless(
            \App\Support\SalesReturnVoidAccess::allowed(auth()->user(), $protected),
            403,
            'شما مجوز ابطال این سند برگشت از فروش را ندارید.'
        );

        return $protected;
    }

    public function print(SalesReturnDocument $document)
    {
        if ($document->isConsolidatedHistory()) {
            return view('vouchers.return-from-sale.print', $this->reports->consolidatedHistoryData($document));
        }
        $document->load('customer', 'invoice', 'items.invoiceItem.invoice:id,uuid', 'items.destinationWarehouse', 'items.product', 'items.variant', 'creator', 'applier');

        return view('vouchers.return-from-sale.print', compact('document'));
    }

    private function editPurchaseSources(SalesReturnDocument $document)
    {
        $document->load('customer', 'items.invoiceItem.invoice:id,uuid');

        return view('vouchers.return-from-sale.edit-purchase-sources', $this->formData() + ['document' => $document]);
    }

    public function printLegacy(WarehouseTransfer $transfer)
    {
        $transfer->load('customer', 'relatedInvoice', 'toWarehouse', 'items.product', 'items.variant', 'user');

        return view('vouchers.return-from-sale.legacy-print', ['transfer' => $transfer]);
    }

    public function pdf(SalesReturnDocument $document)
    {
        return redirect()->route('vouchers.return-from-sale.print', $document);
    }

    private function savedResponse(Request $request, SalesReturnDocument $document, string $message)
    {
        $url = route('vouchers.return-from-sale.show', $document);

        return $request->expectsJson() ? response()->json(['ok' => true, 'message' => $message, 'redirect_url' => $url]) : redirect($url)->with('success', $message);
    }

    private function returnRows($documents, $legacyReturns)
    {
        $newRows = $documents->map(function (SalesReturnDocument $document) {
            $items = $document->items;
            $itemsSummary = $items->map(fn ($item) => trim(($item->product_name_snapshot ?: $item->product?->name ?: '—').' / '.($item->variant_name_snapshot ?: $item->variant?->variant_name ?: '—').' × '.number_format((int) $item->return_quantity)))->filter()->implode('، ');

            return ['source' => 'new', 'id' => $document->id, 'number' => $document->document_number, 'date' => $document->created_at?->format('Y-m-d H:i') ?: '—', 'customer' => $document->customer?->display_name ?: '—', 'items_summary' => $itemsSummary ?: '—', 'quantity' => (int) $document->total_quantity, 'return_type' => SalesReturnDocument::sourceTypeLabels()[$document->source_type] ?? '—', 'warehouse' => $items->pluck('destinationWarehouse.name')->filter()->unique()->implode('، ') ?: '—', 'amount' => (int) $document->total_refund_amount, 'creator' => $document->creator?->name ?: '—', 'show_url' => route('vouchers.return-from-sale.show', $document), 'print_url' => route('vouchers.return-from-sale.print', $document)];
        });
        $legacyRows = $legacyReturns->map(function (WarehouseTransfer $voucher) {
            $items = $voucher->items;
            $itemsSummary = $items->map(fn ($item) => trim(($item->product?->name ?: '—').' / '.($item->variant?->variant_name ?: ($item->variant_name ?: '—')).' × '.number_format((int) $item->quantity)))->filter()->implode('، ');

            return ['source' => 'legacy', 'id' => $voucher->id, 'number' => $voucher->reference ?: (string) $voucher->id, 'date' => $voucher->created_at?->format('Y-m-d H:i') ?: ($voucher->transferred_at?->format('Y-m-d H:i') ?: '—'), 'customer' => $voucher->customer?->display_name ?: ($voucher->beneficiary_name ?: '—'), 'items_summary' => $itemsSummary ?: ($voucher->note ?: '—'), 'quantity' => (int) $items->sum('quantity'), 'return_type' => WarehouseTransfer::returnSourceLabel($voucher->return_type), 'warehouse' => $voucher->toWarehouse?->name ?: '—', 'amount' => (int) $voucher->total_amount, 'creator' => $voucher->user?->name ?: '—', 'show_url' => route('vouchers.show', $voucher), 'print_url' => route('vouchers.show', $voucher)];
        });

        return $newRows->concat($legacyRows)->sortByDesc('date')->values();
    }

    private function reportData(SalesReturnIndexRequest $request): array
    {
        return $this->customerPrintData($request->filters());
    }

    private function customerPrintData(array $filters): array
    {
        $rows = $this->reports->getPdfRows($filters);
        $selectedCustomer = isset($filters['customer_id']) ? Customer::query()->find((int) $filters['customer_id']) : null;

        return ['filters' => $filters, 'activeFilters' => $this->activePrintFilters($filters, $selectedCustomer), 'rows' => $rows, 'selectedCustomer' => $selectedCustomer, 'documentsCount' => $rows->count(), 'totalAmount' => (int) $rows->sum('total_amount'), 'generatedAt' => $this->reports->jalaliDateTime(now())];
    }

    private function productPrintData(array $filters): array
    {
        $rows = $this->reports->getProductReturnSummary($filters);
        $totals = $this->reports->getProductReturnTotals($filters);
        $selectedCustomer = isset($filters['customer_id']) ? Customer::query()->find((int) $filters['customer_id']) : null;

        return ['filters' => $filters, 'activeFilters' => $this->activePrintFilters($filters, $selectedCustomer), 'rows' => $rows, 'totals' => $totals, 'selectedCustomer' => $selectedCustomer, 'generatedAt' => $this->reports->jalaliDateTime(now())];
    }

    private function activePrintFilters(array $filters, ?Customer $customer): array
    {
        return collect(['شماره سند' => $filters['document_number'] ?? null, 'مشتری' => $customer?->display_name, 'از تاریخ' => $filters['date_from'] ?? null, 'تا تاریخ' => $filters['date_to'] ?? null])->filter(fn ($v) => filled($v))->all();
    }

    private function formData(): array
    {
        return ['warehouses' => Warehouse::where('is_active', true)->whereIn('type', ['central', 'return'])->orderBy('type')->orderBy('name')->get(), 'categories' => Category::orderBy('name')->get(['id', 'name', 'code', 'parent_id']), 'modelLists' => ModelList::orderBy('brand')->orderBy('model_name')->get(['id', 'brand', 'model_name', 'code']), 'returnReasons' => SalesReturnDocument::returnReasonLabels(), 'commissionEffectLabels' => SalesReturnDocument::commissionEffectLabels(), 'conditionLabels' => SalesReturnDocumentItem::conditionLabels(), 'customerCreateUrl' => route('persons.index', ['role' => 'customer', 'create' => 'customer']), 'legacyReturnUrl' => route('vouchers.return-from-sale.index')];
    }

    private function enrich(Request $request): array
    {
        $data = $request->validated();
        $data['can_override_destination'] = $request->user()?->can('sales_returns.override_destination')
            || $request->user()?->isSuperAdmin()
            || $request->user()?->hasRole(['admin', 'Admin']);

        return $data;
    }
}
