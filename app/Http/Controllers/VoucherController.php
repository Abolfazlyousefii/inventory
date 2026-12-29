<?php

namespace App\Http\Controllers;

use App\Support\ArchivedUsers;
use App\Models\Category;
use App\Models\Customer;
use App\Models\CustomerLedger;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\StockMovement;
use App\Models\Warehouse;
use App\Models\User;
use App\Exports\SalesReturnsExport;
use App\Models\WarehouseTransfer;
use App\Services\PreinvoiceBundleStockService;
use App\Services\WarehouseStockService;
use App\Support\SalesDocumentTotals;
use App\Support\SalesQueueAccess;
use App\Support\JalaliDate;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Maatwebsite\Excel\Facades\Excel;
use Mpdf\Mpdf;
use Mpdf\Output\Destination;

class VoucherController extends Controller
{
    private function sectionTypeMap(): array
    {
        return [
            'return-from-sale' => WarehouseTransfer::TYPE_CUSTOMER_RETURN,
            'scrap' => WarehouseTransfer::TYPE_SCRAP,
            'personnel' => WarehouseTransfer::TYPE_PERSONNEL_ASSET,
            'transfer' => WarehouseTransfer::TYPE_BETWEEN_WAREHOUSES,
            'showroom' => WarehouseTransfer::TYPE_SHOWROOM,
            'sale' => WarehouseTransfer::TYPE_SALE,
        ];
    }

    private function resolveSectionType(string $type): string
    {
        $map = $this->sectionTypeMap();
        abort_unless(isset($map[$type]), 404);

        return $map[$type];
    }

    private function allowedVoucherTypes(): array
    {
        return array_values(array_unique(array_filter(array_merge(
            array_keys(WarehouseTransfer::typeOptions()),
            array_values($this->sectionTypeMap()),
            [
                WarehouseTransfer::TYPE_CUSTOMER_RETURN,
                WarehouseTransfer::TYPE_SCRAP,
                WarehouseTransfer::TYPE_PERSONNEL_ASSET,
                WarehouseTransfer::TYPE_BETWEEN_WAREHOUSES,
                WarehouseTransfer::TYPE_SALE,
            ]
        ))));
    }

    private function returnsWarehouse(): Warehouse
    {
        return Warehouse::firstOrCreate(
            [
                'type' => 'return',
                'name' => 'انبار مرجوعی',
            ],
            [
                'is_active' => true,
            ]
        );
    }

    private function scrapWarehouse(): Warehouse
    {
        $warehouse = Warehouse::query()
            ->where('is_active', true)
            ->where(function ($q) {
                $q->where('type', 'scrap')
                    ->orWhere('name', 'like', '%ضایعات%');
            })
            ->orderBy('id')
            ->first();

        abort_if(!$warehouse, 422, 'انبار ضایعات پیدا نشد. لطفاً یک انبار ضایعات تعریف کن.');

        return $warehouse;
    }

    public function hub()
    {
        return view('vouchers.hub');
    }

    public function salesIndex(Request $request)
    {
        $q = trim((string) $request->get('q', ''));

        $invoices = Invoice::query()
            ->when($q !== '', function ($query) use ($q) {
                $query->where(function ($qq) use ($q) {
                    $qq->where('uuid', 'like', "%{$q}%")
                        ->orWhere('customer_name', 'like', "%{$q}%")
                        ->orWhere('customer_mobile', 'like', "%{$q}%");
                });
            })
            ->whereIn('status', ['pending_warehouse_approval', 'collecting', 'checking_discrepancy', 'packing', 'shipped'])
            ->orderByDesc('id')
            ->paginate(20)
            ->withQueryString();

        return view('vouchers.sales.index', compact('invoices', 'q'));
    }

    public function salesEdit(string $uuid)
    {
        $invoice = Invoice::query()
            ->with(['items.product', 'items.variant'])
            ->where('uuid', $uuid)
            ->firstOrFail();

        return view('vouchers.sales.edit', compact('invoice'));
    }

    public function salesUpdate(string $uuid, Request $request)
    {
        $invoice = Invoice::query()
            ->with(['items.product', 'items.variant'])
            ->where('uuid', $uuid)
            ->firstOrFail();

        $data = $request->validate([
            'items' => ['required', 'array', 'min:1'],
            'items.*.id' => ['required', 'exists:invoice_items,id'],
            'items.*.quantity' => ['required', 'integer', 'min:1'],
            'items.*.price' => ['required', 'integer', 'min:0'],
        ]);

        DB::transaction(function () use ($invoice, $data) {
            $invoice = Invoice::query()
                ->with(['items.product', 'items.variant'])
                ->whereKey($invoice->id)
                ->lockForUpdate()
                ->firstOrFail();
            $centralWarehouseId = WarehouseStockService::centralWarehouseId();
            $itemsById = $invoice->items->keyBy('id');

            foreach ($data['items'] as $row) {
                $item = $itemsById[(int) $row['id']] ?? null;
                if (!$item) {
                    abort(422, 'آیتم نامعتبر است.');
                }

                $variantId = (int) ($item->variant_id ?? 0);
                if ($variantId <= 0) {
                    abort(422, 'برای این آیتم فاکتور، مدل/تنوع ثبت نشده است.');
                }

                $newQty = (int) $row['quantity'];
                $newPrice = (int) $row['price'];
                $deltaQty = $newQty - (int) $item->quantity;

                if ($deltaQty !== 0) {
                    if ($deltaQty < 0) {
                        $invoice->assertStockDeducted();
                    } else {
                        app(PreinvoiceBundleStockService::class)->assertErpIncrease((int) $item->product_id, $variantId);
                    }

                    $stock = WarehouseStockService::change(
                        $centralWarehouseId,
                        (int) $item->product_id,
                        -$deltaQty,
                        $variantId
                    );
                    // A voucher quantity edit must leave a warehouse/variant-level audit trail.
                    $after = (int) $stock->quantity;
                    StockMovement::create([
                        'product_id' => (int) $item->product_id,
                        'product_variant_id' => $variantId,
                        'warehouse_id' => $centralWarehouseId,
                        'user_id' => auth()->id(),
                        'type' => $deltaQty > 0 ? 'out' : 'in',
                        'reason' => 'sale_edit',
                        'quantity' => abs($deltaQty),
                        'stock_before' => $after + $deltaQty,
                        'stock_after' => $after,
                        'reference' => $invoice->uuid,
                        'reference_type' => Invoice::class,
                        'reference_id' => $invoice->id,
                        'note' => 'اصلاح اقلام حواله فروش - ' . ($item->variant?->variant_name ?? 'تنوع'),
                    ]);
                }

                $item->update([
                    'quantity' => $newQty,
                    'price' => $newPrice,
                    'line_total' => $newQty * $newPrice,
                ]);
            }

            $invoice->loadMissing('items');
            $totals = SalesDocumentTotals::fromDocument($invoice);
            $subtotal = $totals['subtotal_before_discount'];
            $total = $totals['grand_total'];
            $invoice->update([
                'subtotal' => $subtotal,
                'total' => $total,
            ]);
        });

        return redirect()->route('vouchers.sales.index')->with('success', '✅ آیتم‌های حواله فروش بروزرسانی شد.');
    }

    public function sectionIndex(string $type)
    {
        $voucherType = $this->resolveSectionType($type);
        $customerId = $requestCustomerId = request()->integer('customer_id');
        $dateFrom = trim((string) request()->get('date_from', ''));
        $dateTo = trim((string) request()->get('date_to', ''));
        $returnReason = (string) request()->get('return_reason', '');
        $productId = request()->integer('product_id');
        $variantId = request()->integer('variant_id');
        $customerName = trim((string) request()->get('customer_name', ''));
        $documentNumber = trim((string) request()->get('document_number', ''));
        $returnKind = trim((string) request()->get('return_kind', ''));
        $warehouseId = request()->integer('warehouse_id');
        $returnReasons = WarehouseTransfer::returnReasonOptions();
        $categories = collect();
        $filterWarehouses = collect();

        $personnelFilters = [
            'q' => trim((string) request()->get('q', '')),
            'reference' => trim((string) request()->get('reference', '')),
            'receiver_user_id' => request()->integer('receiver_user_id'),
            'user_q' => trim((string) request()->get('user_q', '')),
        ];
        $personnelReceiverUsers = collect();
        $dateFromQuery = $dateFrom !== '' ? $dateFrom : null;
        $dateToQuery = $dateTo !== '' ? $dateTo : null;

        if ($voucherType === WarehouseTransfer::TYPE_PERSONNEL_ASSET) {
            $dateFromQuery = $dateFrom !== '' ? JalaliDate::toGregorianDate($dateFrom) : null;
            $dateToQuery = $dateTo !== '' ? JalaliDate::toGregorianDate($dateTo) : null;

            if ($dateFrom !== '' && $dateFromQuery === null) {
                return back()->withInput()->withErrors(['date_from' => 'تاریخ شروع معتبر نیست.']);
            }
            if ($dateTo !== '' && $dateToQuery === null) {
                return back()->withInput()->withErrors(['date_to' => 'تاریخ پایان معتبر نیست.']);
            }

            $personnelReceiverUsers = $this->selectableUsersForPersonnel();
        }

        if ($voucherType === WarehouseTransfer::TYPE_CUSTOMER_RETURN) {
            $categories = Category::query()
                ->whereNull('parent_id')
                ->orderBy('name')
                ->get(['id', 'name']);
            $filterWarehouses = Warehouse::query()->where('is_active', true)->where(function ($q) {
                $q->whereNull('type')->orWhereNotIn('type', ['personnel', 'scrap']);
            })->orderBy('name')->get(['id', 'name', 'type']);
        }

        $vouchersQuery = WarehouseTransfer::query()
            ->with([
                'fromWarehouse',
                'toWarehouse',
                'user',
                'receiverUser',
                'relatedInvoice',
                'customer',
                'items.product',
                'items.variant.modelList',
                'items.variant.color',
                'items.destinationWarehouse',
            ]);

        if ($voucherType === WarehouseTransfer::TYPE_CUSTOMER_RETURN) {
            $vouchersQuery
                ->withCount('items as returned_items_count')
                ->withSum('items as returned_items_total_amount', 'line_total');
        }

        $vouchers = $vouchersQuery
            ->where('voucher_type', $voucherType)
            ->when(
                $voucherType === WarehouseTransfer::TYPE_CUSTOMER_RETURN && $customerId > 0,
                fn($q) => $q->where('customer_id', $customerId)
            )
            ->when($voucherType === WarehouseTransfer::TYPE_CUSTOMER_RETURN && $customerName !== '', fn($q) => $q->whereHas('customer', fn($c) => $c->where('first_name', 'like', "%{$customerName}%")->orWhere('last_name', 'like', "%{$customerName}%")))
            ->when($voucherType === WarehouseTransfer::TYPE_CUSTOMER_RETURN && $documentNumber !== '', fn($q) => $q->where(function ($n) use ($documentNumber) {
                $term = "%{$documentNumber}%";
                $n->where('reference', 'like', $term)->orWhere('external_invoice_number', 'like', $term);
            }))
            ->when($dateFromQuery, fn($q) => $q->whereDate('transferred_at', '>=', $dateFromQuery))
            ->when($dateToQuery, fn($q) => $q->whereDate('transferred_at', '<=', $dateToQuery))
            ->when($voucherType === WarehouseTransfer::TYPE_PERSONNEL_ASSET && $personnelFilters['q'] !== '', function ($q) use ($personnelFilters) {
                $term = $personnelFilters['q'];
                $like = "%{$term}%";
                $q->where(function ($inner) use ($term, $like) {
                    if (ctype_digit($term)) {
                        $inner->orWhere('id', (int) $term);
                    }
                    $inner->orWhere('reference', 'like', $like)
                        ->orWhereRaw(ArchivedUsers::nameSql('receiver_user_id', 'beneficiary_name').' LIKE ?', [$like])
                        ->orWhereRaw(ArchivedUsers::nameSql('receiver_user_id', 'receiver_name_snapshot').' LIKE ?', [$like])
                        ->orWhereHas('receiverUser', fn($user) => $user->withoutArchived()->where(fn($fields) => $fields
                            ->where('name', 'like', $like)->orWhere('phone', 'like', $like)
                            ->orWhere('email', 'like', $like)->orWhere('personnel_code', 'like', $like)))
                        ->orWhereHas('user', fn($user) => $user->withoutArchived()->where('name', 'like', $like))
                        ->orWhereHas('fromWarehouse', fn($warehouse) => $warehouse->where('name', 'like', $like))
                        ->orWhereHas('toWarehouse', fn($warehouse) => $warehouse->where('name', 'like', $like)->orWhere('personnel_name', 'like', $like))
                        ->orWhereHas('items', function ($items) use ($like) {
                            $items->where('personnel_asset_code', 'like', $like)
                                ->orWhereHas('product', fn($product) => $product->where('name', 'like', $like)->orWhere('code', 'like', $like)->orWhere('sku', 'like', $like))
                                ->orWhereHas('variant', fn($variant) => $variant->where('variant_name', 'like', $like)->orWhere('variant_code', 'like', $like)->orWhere('variety_code', 'like', $like));
                        });
                });
            })
            ->when($voucherType === WarehouseTransfer::TYPE_PERSONNEL_ASSET && $personnelFilters['reference'] !== '', function ($q) use ($personnelFilters) {
                $term = $personnelFilters['reference'];
                $q->where(function ($inner) use ($term) {
                    if (ctype_digit($term)) {
                        $inner->orWhere('id', (int) $term);
                    }
                    $inner->orWhere('reference', 'like', "%{$term}%");
                });
            })
            ->when($voucherType === WarehouseTransfer::TYPE_PERSONNEL_ASSET && $personnelFilters['receiver_user_id'] > 0, fn($q) => $q->where('receiver_user_id', $personnelFilters['receiver_user_id']))
            ->when($voucherType === WarehouseTransfer::TYPE_PERSONNEL_ASSET && $personnelFilters['user_q'] !== '', function ($q) use ($personnelFilters) {
                $term = $personnelFilters['user_q'];
                $q->whereHas('user', fn($user) => $user->withoutArchived()->where('name', 'like', "%{$term}%"));
            })
            ->when($voucherType === WarehouseTransfer::TYPE_CUSTOMER_RETURN && $warehouseId > 0, fn($q) => $q->where(function ($w) use ($warehouseId) {
                $w->where('to_warehouse_id', $warehouseId)->orWhereHas('items', fn($i) => $i->where('destination_warehouse_id', $warehouseId));
            }))
            ->when($voucherType === WarehouseTransfer::TYPE_CUSTOMER_RETURN && $returnKind !== '', function ($q) use ($returnKind) {
                if ($returnKind === 'mixed') {
                    $q->whereHas('items', fn($i) => $i->where('return_kind', 'healthy'))->whereHas('items', fn($i) => $i->where('return_kind', 'damaged'));
                } elseif (in_array($returnKind, ['healthy', 'damaged'], true)) {
                    $other = $returnKind === 'healthy' ? 'damaged' : 'healthy';
                    $q->whereHas('items', fn($i) => $i->where(function ($r) use ($returnKind) {
                        $r->where('return_kind', $returnKind)->orWhereNull('return_kind');
                    }))
                        ->whereDoesntHave('items', fn($i) => $i->where('return_kind', $other));
                }
            })
            ->when(
                $voucherType === WarehouseTransfer::TYPE_CUSTOMER_RETURN
                    && $returnReason !== ''
                    && isset($returnReasons[$returnReason]),
                fn($q) => $q->where('return_reason', $returnReason)
            )
            ->when($voucherType === WarehouseTransfer::TYPE_CUSTOMER_RETURN && $productId > 0, fn($q) => $q->whereHas('items', fn($i) => $i->where('product_id', $productId)))
            ->when($voucherType === WarehouseTransfer::TYPE_CUSTOMER_RETURN && $variantId > 0, fn($q) => $q->whereHas('items', fn($i) => $i->where('product_variant_id', $variantId)))
            ->latest('id')
            ->paginate(20)
            ->withQueryString();

        $view = match ($type) {
            'return-from-sale' => 'vouchers.section',
            'scrap' => 'vouchers.scrap.index',
            'personnel' => 'vouchers.personnel.index',
            'transfer' => 'vouchers.transfer.index',
            'showroom' => 'vouchers.transfer.index',
            'sale' => 'vouchers.sale.index',
            default => 'vouchers.section',
        };

        $salesInvoices = collect();
        if ($type === 'sale') {
            $salesInvoices = Invoice::query()
                ->with(['items.product', 'items.variant'])
                ->whereNotNull('preinvoice_order_id')
                ->when($dateFromQuery, fn($q) => $q->whereDate('created_at', '>=', $dateFromQuery))
                ->when($dateToQuery, fn($q) => $q->whereDate('created_at', '<=', $dateToQuery))
                ->orderByDesc('id')
                ->paginate(20)
                ->withQueryString();
        }

        $showroomStock=null;
        $showroomQuantity=0;
        if($type==='showroom'){
            $showroomIds=Warehouse::where('type','showroom')->pluck('id');
            $showroomQuantity=(int)\App\Models\WarehouseStock::whereIn('warehouse_id',$showroomIds)->whereNotNull('product_variant_id')->sum('quantity');
            $showroomStock=\App\Models\WarehouseStock::whereIn('warehouse_id',$showroomIds)->whereNotNull('product_variant_id')->where('quantity','>',0)->with(['product:id,name','variant:id,variant_name,variant_code'])->orderBy('product_id')->paginate(20,['*'],'stock_page')->withQueryString();
        }

        return view($view, compact(
            'showroomStock','showroomQuantity',
            'vouchers',
            'salesInvoices',
            'type',
            'voucherType',
            'categories',
            'requestCustomerId',
            'dateFrom',
            'dateTo',
            'returnReason',
            'returnReasons',
            'productId',
            'variantId',
            'customerName',
            'documentNumber',
            'returnKind',
            'warehouseId',
            'filterWarehouses',
            'personnelFilters',
            'personnelReceiverUsers'
        ));
    }

    public function salesReturnsExport(Request $request)
    {
        $filters = [
            'product_id' => $request->integer('product_id'),
            'variant_id' => $request->integer('variant_id'),
            'customer_id' => $request->integer('customer_id'),
            'return_reason' => trim((string) $request->query('return_reason', '')),
            'category_id' => $request->integer('category_id'),
            'subcategory_id' => $request->integer('subcategory_id'),
            'date_from' => trim((string) $request->query('date_from', '')),
            'date_to' => trim((string) $request->query('date_to', '')),
            'customer_name' => trim((string) $request->query('customer_name', '')),
            'document_number' => trim((string) $request->query('document_number', '')),
            'return_kind' => trim((string) $request->query('return_kind', '')),
            'warehouse_id' => $request->integer('warehouse_id'),
        ];

        $filename = 'sales-returns-' . now()->format('Ymd-His') . '.xlsx';

        return Excel::download(new SalesReturnsExport($filters), $filename);
    }

    public function salesReturnsPdf(Request $request)
    {
        $filters = [
            'product_id' => $request->integer('product_id'),
            'variant_id' => $request->integer('variant_id'),
            'customer_id' => $request->integer('customer_id'),
            'customer_name' => trim((string) $request->query('customer_name', '')),
            'document_number' => trim((string) $request->query('document_number', '')),
            'return_reason' => trim((string) $request->query('return_reason', '')),
            'category_id' => $request->integer('category_id'),
            'subcategory_id' => $request->integer('subcategory_id'),
            'date_from' => trim((string) $request->query('date_from', '')),
            'date_to' => trim((string) $request->query('date_to', '')),
            'return_kind' => trim((string) $request->query('return_kind', '')),
            'warehouse_id' => $request->integer('warehouse_id'),
        ];

        $returns = SalesReturnsExport::baseQuery($filters)->orderBy('transferred_at')->orderBy('id')->get();
        $html = view('vouchers.exports.sales-returns-pdf', ['returns' => $returns, 'generatedAt' => now()])->render();
        $mpdf = new Mpdf(['mode' => 'utf-8', 'format' => 'A4', 'default_font' => 'dejavusans', 'autoScriptToLang' => true, 'autoLangToFont' => true]);
        $mpdf->SetDirectionality('rtl');
        $mpdf->SetTitle('گزارش برگشت از فروش');
        $mpdf->WriteHTML($html);
        $filename = 'sales-returns-' . now()->format('Ymd-His') . '.pdf';

        return response($mpdf->Output($filename, Destination::STRING_RETURN), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="' . $filename . '"',
        ]);
    }


    public function salesReturnsSearchCustomers(Request $request)
    {
        $q = trim((string) $request->query('q', ''));

        $customers = Customer::query()
            ->when($q !== '', function ($query) use ($q) {
                $query->where(function ($subQuery) use ($q) {
                    $subQuery->where('first_name', 'like', "%{$q}%")
                        ->orWhere('last_name', 'like', "%{$q}%")
                        ->orWhere('mobile', 'like', "%{$q}%")
                        ->orWhere('crm_customer_id', 'like', "%{$q}%");
                });
            }, fn($query) => $query->whereRaw('1 = 0'))
            ->orderBy('first_name')
            ->orderBy('last_name')
            ->limit(20)
            ->get(['id', 'first_name', 'last_name', 'mobile', 'crm_customer_id']);

        return response()->json([
            'results' => $customers->map(function (Customer $customer) {
                $name = trim(($customer->first_name ?? '') . ' ' . ($customer->last_name ?? '')) ?: ('مشتری #' . $customer->id);
                $meta = collect([$customer->crm_customer_id, $customer->mobile])->filter()->implode(' | ');

                return [
                    'id' => (int) $customer->id,
                    'text' => $meta !== '' ? ($name . ' - ' . $meta) : $name,
                ];
            })->values(),
        ]);
    }

    public function salesReturnsCategories()
    {
        return response()->json(Category::query()
            ->whereNull('parent_id')
            ->orderBy('name')
            ->get(['id', 'name']));
    }

    public function salesReturnsSubcategories(Request $request)
    {
        $parentId = (int) $request->query('category_id');

        return response()->json(Category::query()
            ->where('parent_id', $parentId)
            ->orderBy('name')
            ->get(['id', 'name']));
    }

    public function salesReturnsSearchProducts(Request $request)
    {
        $q = trim((string) $request->query('q', ''));
        $subcategoryId = (int) $request->query('subcategory_id');

        $products = Product::query()
            ->where('category_id', $subcategoryId > 0 ? $subcategoryId : -1)
            ->when($q !== '', fn($query) => $query->search($q))
            ->orderBy('name')
            ->limit(20)
            ->get(['id', 'name', 'sku', 'code']);

        return response()->json([
            'results' => $products->map(fn(Product $product) => [
                'id' => (int) $product->id,
                'text' => trim($product->name . (($product->code ?: $product->sku) ? ' - ' . ($product->code ?: $product->sku) : '')),
            ])->values(),
        ]);
    }

    public function salesReturnsProductVariants(Product $product)
    {
        $variants = $product->variants()
            ->active()
            ->with(['modelList:id,model_name', 'color:id,name'])
            ->orderBy('variant_name')
            ->get(['id', 'product_id', 'variant_name', 'variant_code', 'model_list_id', 'color_id', 'variety_name']);

        return response()->json($variants->map(fn(ProductVariant $variant) => [
            'id' => (int) $variant->id,
            'text' => collect([
                $variant->variant_name,
                $variant->modelList?->model_name,
                $variant->color?->name,
                $variant->variety_name,
                $variant->variant_code,
            ])->filter()->unique()->implode(' / ') ?: ('تنوع #' . $variant->id),
        ])->values());
    }

    public function sectionCreate(string $type)
    {
        if ($type === 'return-from-sale') {
            return $this->returnCreate();
        }

        return match ($type) {
            'scrap' => $this->scrapCreate(),
            'personnel' => $this->personnelCreate(),
            'transfer' => $this->transferCreate(),
            'showroom' => $this->showroomCreate(),
            default => abort(404),
        };
    }

    public function sectionStore(string $type, Request $request)
    {
        if ($type === 'return-from-sale') {
            return $this->returnStore($request);
        }

        $fixedVoucherType = $this->resolveSectionType($type);

        if ($fixedVoucherType === WarehouseTransfer::TYPE_PERSONNEL_ASSET) {
            $this->normalizePersonnelTransferRequest($request);
        } else {
            $request->merge(['voucher_type' => $fixedVoucherType]);
        }

        if($type==='showroom' && is_array($request->input('items'))) {
            $request->validate(['items'=>['required','array','min:1','max:100']]);
            $items=$request->input('items');
            foreach($items as &$item) if(is_array($item) && is_string($item['quantity']??null)) {
                $item['quantity']=strtr($item['quantity'],array_combine(preg_split('//u','۰۱۲۳۴۵۶۷۸۹٠١٢٣٤٥٦٧٨٩',-1,PREG_SPLIT_NO_EMPTY),str_split('01234567890123456789')));
            }
            unset($item);$request->merge(['items'=>$items]);
        }
        try {
            $data = $this->validateTransfer($request);
            $transferredAt = $this->resolveTransferredAtFromRequest($request);

            if($type==='showroom'){
                $request->validate(['request_token'=>'required|uuid']);
                $this->storeShowroomTransfer($data,$transferredAt,(string)$request->input('request_token'));
            }else{
                DB::transaction(function () use ($data, $transferredAt) {
                    $this->createTransfer($data, $transferredAt);
                });
            }
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
            if($type==='showroom' && in_array($e->getStatusCode(),[422,409],true)) {
                throw \Illuminate\Validation\ValidationException::withMessages(['showroom'=>$e->getMessage() ?: 'حواله ثبت نشد؛ اقلام را بررسی کنید.']);
            }
            throw $e;
        }
        $message = $type === 'personnel' ? 'حواله پرسنل ثبت شد.' : 'سند حواله ثبت شد.';

        return redirect()->route('vouchers.section.index', $type)->with('success', $message);
    }

    public function customerInvoices(Customer $customer)
    {
        $invoices = Invoice::query()
            ->withCount('items')
            ->where('customer_id', $customer->id)
            ->whereHas('items')
            ->latest('id')
            ->limit(200)
            ->get([
                'id',
                'uuid',
                'customer_id',
                'customer_name',
                'customer_mobile',
                'created_at',
                'subtotal',
                'total',
                'status',
            ])
            ->map(function (Invoice $invoice) {
                return [
                    'id' => (int) $invoice->id,
                    'uuid' => (string) $invoice->uuid,
                    'customer_name' => (string) ($invoice->customer_name ?? ''),
                    'customer_mobile' => (string) ($invoice->customer_mobile ?? ''),
                    'created_at' => optional($invoice->created_at)->format('Y-m-d H:i'),
                    'invoice_date' => optional($invoice->created_at)->format('Y-m-d H:i'),
                    'subtotal' => (int) ($invoice->subtotal ?? 0),
                    'total' => (int) ($invoice->total ?? 0),
                    'status' => (string) ($invoice->status ?? ''),
                    'items_count' => (int) ($invoice->items_count ?? 0),
                ];
            })
            ->values();

        return response()->json([
            'invoices' => $invoices,
        ]);
    }

    public function returnCreate()
    {
        $customers = Customer::query()
            ->orderBy('first_name')
            ->orderBy('last_name')
            ->get(['id', 'first_name', 'last_name', 'mobile']);

        $returnsWarehouse = $this->returnsWarehouse();
        $warehouses = Warehouse::query()
            ->where('is_active', true)
            ->where(function ($q) {
                $q->whereNull('type')
                    ->orWhereNotIn('type', ['personnel', 'scrap']);
            })
            ->orderByRaw('id = ? desc', [$returnsWarehouse->id])
            ->orderBy('name')
            ->get(['id', 'name', 'type']);

        $products = Product::query()
            ->with(['variants' => fn($q) => $q->orderBy('variant_name')])
            ->orderBy('name')
            ->get(['id', 'name', 'code', 'sku', 'barcode', 'category_id', 'price', 'unit']);

        $returnReasons = WarehouseTransfer::returnReasonOptions();
        $categories = Category::query()->orderBy('name')->get(['id', 'name', 'code']);

        return view('vouchers.return-create', compact(
            'customers',
            'warehouses',
            'returnsWarehouse',
            'products',
            'categories',
            'returnReasons'
        ));
    }

    public function returnStore(Request $request)
    {
        $returnType = $request->input('return_type', WarehouseTransfer::RETURN_SOURCE_INTERNAL_INVOICE);

        if ($returnType === WarehouseTransfer::RETURN_SOURCE_EXTERNAL_MANUAL) {
            $items = $this->materializeManualReturnProducts($request->input('items', []));
            $request->merge(['items' => $items]);

            $items = collect($request->input('items', []))
                ->map(function ($item) {
                    if (array_key_exists('unit_price', $item)) {
                        $item['unit_price'] = $this->normalizeMoney($item['unit_price']);
                    }

                    return $item;
                })
                ->all();

            $request->merge(['items' => $items]);
        }

        $rules = [
            'return_type' => ['required', 'in:' . implode(',', [WarehouseTransfer::RETURN_SOURCE_INTERNAL_INVOICE, WarehouseTransfer::RETURN_SOURCE_EXTERNAL_MANUAL])],
            'customer_id' => ['required', 'exists:customers,id'],
            'return_reason' => ['required', 'in:' . implode(',', array_keys(WarehouseTransfer::returnReasonOptions()))],
            'reference' => ['nullable', 'string', 'max:100'],
            'note' => ['nullable', 'string', 'max:255'],
            'to_warehouse_id' => ['required', 'exists:warehouses,id'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.product_id' => ['required', 'exists:products,id'],
            'items.*.variant_id' => ['required', 'exists:product_variants,id'],
            'items.*.invoice_item_id' => ['nullable', 'exists:invoice_items,id'],
            'items.*.quantity' => ['required', 'integer', 'min:1'],
            'items.*.return_kind' => ['nullable', 'in:healthy,damaged'],
            'items.*.destination_warehouse_id' => ['nullable', 'exists:warehouses,id'],
        ];

        if ($returnType === WarehouseTransfer::RETURN_SOURCE_EXTERNAL_MANUAL) {
            $rules['related_invoice_uuid'] = ['nullable'];
            $rules['external_invoice_number'] = ['required', 'string', 'max:100'];
            $rules['items.*.unit_price'] = ['required', 'integer', 'min:0'];
        } else {
            $rules['related_invoice_uuid'] = ['required', 'exists:invoices,uuid'];
            $rules['external_invoice_number'] = ['nullable', 'string', 'max:100'];
            $rules['items.*.invoice_item_id'] = ['required', 'integer', 'exists:invoice_items,id'];
        }

        $data = $request->validate($rules);
        $returnsWarehouse = $this->returnsWarehouse();
        $data['items'] = $this->normalizeReturnLineDestinations($data['items'], (int) $data['to_warehouse_id']);
        $data['to_warehouse_id'] = (int) ($data['items'][0]['destination_warehouse_id'] ?? $data['to_warehouse_id']);
        $destinationWarehouse = Warehouse::query()
            ->whereKey((int) $data['to_warehouse_id'])
            ->where('is_active', true)
            ->where(function ($q) {
                $q->whereNull('type')
                    ->orWhereNotIn('type', ['personnel', 'scrap']);
            })
            ->first();

        abort_if(! $destinationWarehouse, 422, 'انبار مقصد مرجوعی معتبر نیست.');

        $centralWarehouseId = WarehouseStockService::centralWarehouseId();

        if ($data['return_type'] === WarehouseTransfer::RETURN_SOURCE_EXTERNAL_MANUAL) {
            $this->validateManualReturnItems($data['items']);

            $payload = [
                'voucher_type' => WarehouseTransfer::TYPE_CUSTOMER_RETURN,
                'return_type' => WarehouseTransfer::RETURN_SOURCE_EXTERNAL_MANUAL,
                'from_warehouse_id' => $centralWarehouseId,
                'to_warehouse_id' => (int) $destinationWarehouse->id,
                'customer_id' => (int) $data['customer_id'],
                'external_invoice_number' => $data['external_invoice_number'],
                'return_reason' => $data['return_reason'],
                'reference' => $data['reference'] ?? null,
                'note' => $data['note'] ?? null,
                'items' => array_map(fn($it) => [
                    'category_id' => (int) Product::query()->whereKey((int) $it['product_id'])->value('category_id'),
                    'product_id' => (int) $it['product_id'],
                    'variant_id' => (int) $it['variant_id'],
                    'quantity' => (int) $it['quantity'],
                    'unit_price' => (int) $it['unit_price'],
                    'return_kind' => $it['return_kind'] ?? 'damaged',
                    'destination_warehouse_id' => (int) ($it['destination_warehouse_id'] ?? $data['to_warehouse_id']),
                ], $data['items']),
            ];
        } else {
            $invoice = Invoice::query()->with('items')->where('uuid', $data['related_invoice_uuid'])->firstOrFail();

            if ((int) $invoice->customer_id !== (int) $data['customer_id']) {
                abort(422, 'فاکتور انتخابی متعلق به مشتری انتخاب‌شده نیست.');
            }

            $this->validateInternalReturnItems($invoice, $data['items']);

            $payload = [
                'voucher_type' => WarehouseTransfer::TYPE_CUSTOMER_RETURN,
                'return_type' => WarehouseTransfer::RETURN_SOURCE_INTERNAL_INVOICE,
                'from_warehouse_id' => $centralWarehouseId,
                'to_warehouse_id' => (int) $destinationWarehouse->id,
                'related_invoice_uuid' => $data['related_invoice_uuid'],
                'return_reason' => $data['return_reason'],
                'reference' => $data['reference'] ?? null,
                'note' => $data['note'] ?? null,
                'items' => array_map(fn($it) => [
                    'category_id' => (int) Product::query()->whereKey((int) $it['product_id'])->value('category_id'),
                    'invoice_item_id' => (int) $it['invoice_item_id'],
                    'product_id' => (int) $it['product_id'],
                    'variant_id' => (int) $it['variant_id'],
                    'quantity' => (int) $it['quantity'],
                    'return_kind' => $it['return_kind'] ?? 'damaged',
                    'destination_warehouse_id' => (int) ($it['destination_warehouse_id'] ?? $data['to_warehouse_id']),
                ], $data['items']),
            ];
        }

        DB::transaction(function () use ($payload) {
            $this->createTransfer($payload, now());
        });

        return redirect()->route('vouchers.section.index', 'return-from-sale')->with('success', 'برگشت از فروش ثبت شد.');
    }

    private function normalizeReturnLineDestinations(array $items, int $fallbackWarehouseId): array
    {
        $centralWarehouseId = WarehouseStockService::centralWarehouseId();
        $returnsWarehouseId = (int) $this->returnsWarehouse()->id;

        return array_map(function (array $item) use ($fallbackWarehouseId, $centralWarehouseId, $returnsWarehouseId) {
            $kind = in_array(($item['return_kind'] ?? null), ['healthy', 'damaged'], true) ? $item['return_kind'] : 'healthy';
            $item['return_kind'] = $kind;
            $destinationWarehouseId = (int) ($item['destination_warehouse_id'] ?? 0);
            if ($destinationWarehouseId <= 0) {
                $destinationWarehouseId = $kind === 'damaged' ? $returnsWarehouseId : $centralWarehouseId;
            }
            if ($destinationWarehouseId <= 0) {
                $destinationWarehouseId = $fallbackWarehouseId;
            }
            $item['destination_warehouse_id'] = $destinationWarehouseId;

            $warehouse = Warehouse::query()->whereKey($item['destination_warehouse_id'])->where('is_active', true)->where(function ($q) {
                $q->whereNull('type')->orWhereNotIn('type', ['personnel', 'scrap']);
            })->first();

            abort_if(! $warehouse, 422, 'انبار مقصد یکی از ردیف‌های برگشت از فروش معتبر نیست.');

            return $item;
        }, $items);
    }

    private function returnEdit(WarehouseTransfer $voucher)
    {
        $voucher->load(['items.product.variants', 'items.variant', 'items.destinationWarehouse', 'relatedInvoice', 'customer']);
        $customers = Customer::query()->orderBy('first_name')->orderBy('last_name')->get(['id', 'first_name', 'last_name', 'mobile']);
        $returnsWarehouse = $this->returnsWarehouse();
        $warehouses = Warehouse::query()
            ->where('is_active', true)
            ->where(function ($q) {
                $q->whereNull('type')->orWhereNotIn('type', ['personnel', 'scrap']);
            })
            ->orderByRaw('id = ? desc', [$returnsWarehouse->id])
            ->orderBy('name')
            ->get(['id', 'name', 'type']);
        $products = Product::query()
            ->with(['variants' => fn($q) => $q->orderBy('variant_name')])
            ->orderBy('name')
            ->get(['id', 'name', 'code', 'sku', 'barcode', 'short_barcode', 'category_id', 'price', 'sale_retail', 'sale_wholesale', 'unit']);
        $returnReasons = WarehouseTransfer::returnReasonOptions();
        $categories = Category::query()->orderBy('name')->get(['id', 'name', 'code']);

        return view('vouchers.return-create', compact('voucher', 'customers', 'warehouses', 'returnsWarehouse', 'products', 'categories', 'returnReasons'));
    }

    private function returnUpdate(Request $request, WarehouseTransfer $voucher)
    {
        $returnType = $request->input('return_type', WarehouseTransfer::RETURN_SOURCE_INTERNAL_INVOICE);
        if ($returnType === WarehouseTransfer::RETURN_SOURCE_EXTERNAL_MANUAL) {
            $items = $this->materializeManualReturnProducts($request->input('items', []));
            $request->merge(['items' => collect($items)->map(function ($item) {
                if (array_key_exists('unit_price', $item)) {
                    $item['unit_price'] = $this->normalizeMoney($item['unit_price']);
                }
                return $item;
            })->all()]);
        }

        $rules = [
            'return_type' => ['required', 'in:' . implode(',', [WarehouseTransfer::RETURN_SOURCE_INTERNAL_INVOICE, WarehouseTransfer::RETURN_SOURCE_EXTERNAL_MANUAL])],
            'customer_id' => ['required', 'exists:customers,id'],
            'return_reason' => ['required', 'in:' . implode(',', array_keys(WarehouseTransfer::returnReasonOptions()))],
            'note' => ['nullable', 'string', 'max:255'],
            'to_warehouse_id' => ['required', 'exists:warehouses,id'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.product_id' => ['required', 'exists:products,id'],
            'items.*.variant_id' => ['required', 'exists:product_variants,id'],
            'items.*.invoice_item_id' => ['nullable', 'exists:invoice_items,id'],
            'items.*.quantity' => ['required', 'integer', 'min:1'],
            'items.*.return_kind' => ['nullable', 'in:healthy,damaged'],
            'items.*.destination_warehouse_id' => ['nullable', 'exists:warehouses,id'],
        ];

        if ($returnType === WarehouseTransfer::RETURN_SOURCE_EXTERNAL_MANUAL) {
            $rules['related_invoice_uuid'] = ['nullable'];
            $rules['external_invoice_number'] = ['required', 'string', 'max:100'];
            $rules['items.*.unit_price'] = ['required', 'integer', 'min:0'];
        } else {
            $rules['related_invoice_uuid'] = ['required', 'exists:invoices,uuid'];
            $rules['external_invoice_number'] = ['nullable', 'string', 'max:100'];
            $rules['items.*.invoice_item_id'] = ['required', 'integer', 'exists:invoice_items,id'];
        }

        $data = $request->validate($rules);
        $data['items'] = $this->normalizeReturnLineDestinations($data['items'], (int) $data['to_warehouse_id']);
        $data['to_warehouse_id'] = (int) ($data['items'][0]['destination_warehouse_id'] ?? $data['to_warehouse_id']);
        $data['reference'] = $voucher->reference;
        $data['voucher_type'] = WarehouseTransfer::TYPE_CUSTOMER_RETURN;
        $data['from_warehouse_id'] = WarehouseStockService::centralWarehouseId();

        if ($returnType === WarehouseTransfer::RETURN_SOURCE_INTERNAL_INVOICE) {
            $invoice = Invoice::query()->with('items')->where('uuid', $data['related_invoice_uuid'])->firstOrFail();
            if ((int) $invoice->customer_id !== (int) $data['customer_id']) abort(422, 'فاکتور انتخابی متعلق به مشتری انتخاب‌شده نیست.');
            $this->validateInternalReturnItemsForUpdate($invoice, $data['items'], $voucher);
        } else {
            $this->validateManualReturnItems($data['items']);
        }

        DB::transaction(function () use ($voucher, $data) {
            $this->rollbackTransfer($voucher);
            $voucher->items()->delete();
            $voucher->forceFill([
                'reference' => $data['reference'] ?? $voucher->reference,
                'voucher_type' => WarehouseTransfer::TYPE_CUSTOMER_RETURN,
                'from_warehouse_id' => $data['from_warehouse_id'],
                'to_warehouse_id' => $data['to_warehouse_id'],
            ])->save();
            $this->fillExistingTransfer($voucher, $data, $voucher->transferred_at ?? now());
        });

        return redirect()->route('vouchers.section.index', 'return-from-sale')->with('success', 'برگشت از فروش ویرایش شد.');
    }

    private function validateInternalReturnItemsForUpdate(Invoice $invoice, array $items, WarehouseTransfer $editingVoucher): void
    {
        $invoiceItemsById = $invoice->items->keyBy('id');
        $requestedByInvoiceItem = [];
        $seenInvoiceItemRows = [];

        foreach ($items as $index => $row) {
            $rowNo = $index + 1;
            $invoiceItemId = (int) ($row['invoice_item_id'] ?? 0);
            $invoiceItem = $invoiceItemsById->get($invoiceItemId);
            if (!$invoiceItem) abort(422, 'ردیف ' . $rowNo . ': آیتم انتخابی متعلق به این فاکتور نیست.');
            if ((int) $invoiceItem->product_id !== (int) $row['product_id'] || (int) $invoiceItem->variant_id !== (int) $row['variant_id']) abort(422, 'ردیف ' . $rowNo . ': کالا یا تنوع با آیتم فاکتور مطابقت ندارد.');
            if (isset($seenInvoiceItemRows[$invoiceItemId])) abort(422, 'ردیف ' . $rowNo . ': این آیتم فاکتور تکراری است و فقط یک‌بار می‌تواند ثبت شود.');
            $seenInvoiceItemRows[$invoiceItemId] = true;
            $requestedByInvoiceItem[$invoiceItemId] = ($requestedByInvoiceItem[$invoiceItemId] ?? 0) + (int) $row['quantity'];
        }

        $returnTransfers = WarehouseTransfer::query()
            ->where('voucher_type', WarehouseTransfer::TYPE_CUSTOMER_RETURN)
            ->where('related_invoice_id', $invoice->id)
            ->whereKeyNot($editingVoucher->id)
            ->with('items')
            ->get();

        $alreadyReturnedByInvoiceItem = $returnTransfers->flatMap->items->filter(fn($item) => !is_null($item->invoice_item_id))->groupBy('invoice_item_id')->map(fn($items) => (int) $items->sum('quantity'));
        $legacyReturnedByVariant = $returnTransfers->flatMap->items->filter(fn($item) => is_null($item->invoice_item_id))->groupBy('product_variant_id')->map(fn($items) => (int) $items->sum('quantity'));

        foreach ($requestedByInvoiceItem as $invoiceItemId => $requestedQty) {
            $invoiceItem = $invoiceItemsById->get((int) $invoiceItemId);
            $alreadyReturned = (int) ($alreadyReturnedByInvoiceItem[$invoiceItemId] ?? 0) + (int) ($legacyReturnedByVariant[(int) $invoiceItem->variant_id] ?? 0);
            $remaining = max((int) $invoiceItem->quantity - $alreadyReturned, 0);
            if ($requestedQty > $remaining) abort(422, 'تعداد برگشتی از تعداد قابل برگشت این آیتم بیشتر است.');
        }
    }

    private function validateManualReturnItems(array $items): void
    {
        $seenVariantRows = [];

        foreach ($items as $index => $row) {
            $validVariant = ProductVariant::query()
                ->whereKey((int) $row['variant_id'])
                ->where('product_id', (int) $row['product_id'])
                ->exists();

            if (!$validVariant) {
                abort(422, 'ردیف ' . ($index + 1) . ': تنوع انتخاب‌شده متعلق به این کالا نیست.');
            }

            $key = ((int) $row['product_id']) . ':' . ((int) $row['variant_id']);
            if (isset($seenVariantRows[$key])) {
                abort(422, 'ردیف ' . ($index + 1) . ': این محصول/تنوع تکراری است و فقط یک‌بار می‌تواند ثبت شود.');
            }
            $seenVariantRows[$key] = true;
        }
    }


    private function materializeManualReturnProducts(array $items): array
    {
        return DB::transaction(function () use ($items) {
            return collect($items)->map(function (array $item) {
                if (($item['product_id'] ?? null) !== '__new__') {
                    return $item;
                }

                $name = trim((string) ($item['new_product_name'] ?? ''));
                $categoryId = (int) ($item['new_category_id'] ?? 0);
                $variantName = trim((string) ($item['new_variant_name'] ?? ''));
                $sellPrice = $this->normalizeMoney($item['new_sell_price'] ?? ($item['unit_price'] ?? 0));
                $buyPrice = $this->normalizeMoney($item['new_buy_price'] ?? 0);

                if ($name === '') {
                    abort(422, 'برای کالای جدید، نام کالا الزامی است.');
                }

                $category = Category::query()->lockForUpdate()->find($categoryId);
                if (!$category) {
                    abort(422, 'برای کالای جدید، دسته‌بندی معتبر انتخاب کنید.');
                }

                $productCode = $this->nextQuickProductCode($category);
                $variantCode = $productCode . '00000';

                $product = Product::query()->create([
                    'category_id' => $category->id,
                    'name' => $name,
                    'sku' => 'RETURN-' . now()->format('YmdHis') . '-' . random_int(1000, 9999),
                    'code' => $productCode,
                    'short_barcode' => substr($productCode, -4),
                    'stock' => 0,
                    'price' => $sellPrice,
                    'sale_retail' => $sellPrice,
                    'buy_retail' => $buyPrice,
                    'is_sellable' => true,
                ]);

                $variant = ProductVariant::query()->create([
                    'product_id' => $product->id,
                    'is_active' => true,
                    'variant_name' => $variantName !== '' ? $variantName : $name,
                    'variety_name' => $variantName !== '' ? $variantName : '—',
                    'variety_code' => '0000',
                    'variant_code' => $variantCode,
                    'sell_price' => $sellPrice,
                    'buy_price' => $buyPrice,
                    'stock' => 0,
                    'reserved' => 0,
                ]);

                $item['product_id'] = $product->id;
                $item['variant_id'] = $variant->id;
                $item['unit_price'] = $sellPrice;

                return $item;
            })->all();
        });
    }

    private function nextQuickProductCode(Category $category): string
    {
        $categoryCode = preg_replace('/\D+/', '', (string) ($category->code ?? ''));
        $categoryCode = str_pad(substr($categoryCode, 0, 2) ?: '99', 2, '0', STR_PAD_LEFT);

        $max = (int) DB::table('products')
            ->lockForUpdate()
            ->selectRaw("MAX(CAST(COALESCE(NULLIF(short_barcode,''), SUBSTRING(code, 3, 4)) AS UNSIGNED)) as mx")
            ->value('mx');

        $seq = str_pad((string) min($max + 1, 9999), 4, '0', STR_PAD_LEFT);

        return $categoryCode . $seq;
    }

    private function normalizeMoney(mixed $value): int
    {
        $normalized = strtr((string) $value, [
            '۰' => '0',
            '۱' => '1',
            '۲' => '2',
            '۳' => '3',
            '۴' => '4',
            '۵' => '5',
            '۶' => '6',
            '۷' => '7',
            '۸' => '8',
            '۹' => '9',
            '٠' => '0',
            '١' => '1',
            '٢' => '2',
            '٣' => '3',
            '٤' => '4',
            '٥' => '5',
            '٦' => '6',
            '٧' => '7',
            '٨' => '8',
            '٩' => '9',
        ]);

        $normalized = preg_replace('/[,\x{066C}\x{060C}\s]+/u', '', $normalized) ?? '';

        if ($normalized === '' || !ctype_digit($normalized)) {
            abort(422, 'مبلغ واحد مرجوعی باید عددی و بدون مقدار منفی باشد.');
        }

        return (int) $normalized;
    }

    private function validateInternalReturnItems(Invoice $invoice, array $items): void
    {
        $invoiceItemsById = $invoice->items->keyBy('id');
        $requestedByInvoiceItem = [];
        $seenInvoiceItemRows = [];

        foreach ($items as $index => $row) {
            $rowNo = $index + 1;
            $invoiceItemId = (int) ($row['invoice_item_id'] ?? 0);
            $invoiceItem = $invoiceItemsById->get($invoiceItemId);

            if (!$invoiceItem) {
                abort(422, 'ردیف ' . $rowNo . ': آیتم انتخابی متعلق به این فاکتور نیست.');
            }

            if ((int) $invoiceItem->product_id !== (int) $row['product_id'] || (int) $invoiceItem->variant_id !== (int) $row['variant_id']) {
                abort(422, 'ردیف ' . $rowNo . ': کالا یا تنوع با آیتم فاکتور مطابقت ندارد.');
            }

            $validVariant = ProductVariant::query()
                ->whereKey((int) $row['variant_id'])
                ->where('product_id', (int) $row['product_id'])
                ->exists();

            if (!$validVariant) {
                abort(422, 'ردیف ' . $rowNo . ': تنوع انتخاب‌شده متعلق به این کالا نیست.');
            }

            if (isset($seenInvoiceItemRows[$invoiceItemId])) {
                abort(422, 'ردیف ' . $rowNo . ': این آیتم فاکتور تکراری است و فقط یک‌بار می‌تواند ثبت شود.');
            }

            $seenInvoiceItemRows[$invoiceItemId] = true;
            $requestedByInvoiceItem[$invoiceItemId] = ($requestedByInvoiceItem[$invoiceItemId] ?? 0) + (int) $row['quantity'];
        }

        $returnTransfers = WarehouseTransfer::query()
            ->where('voucher_type', WarehouseTransfer::TYPE_CUSTOMER_RETURN)
            ->where('related_invoice_id', $invoice->id)
            ->with('items')
            ->get();

        $alreadyReturnedByInvoiceItem = $returnTransfers
            ->flatMap->items
            ->filter(fn($item) => !is_null($item->invoice_item_id))
            ->groupBy('invoice_item_id')
            ->map(fn($items) => (int) $items->sum('quantity'));

        $legacyReturnedByVariant = $returnTransfers
            ->flatMap->items
            ->filter(fn($item) => is_null($item->invoice_item_id))
            ->groupBy('product_variant_id')
            ->map(fn($items) => (int) $items->sum('quantity'));

        foreach ($requestedByInvoiceItem as $invoiceItemId => $requestedQty) {
            $invoiceItem = $invoiceItemsById->get((int) $invoiceItemId);
            $alreadyReturned = (int) ($alreadyReturnedByInvoiceItem[$invoiceItemId] ?? 0)
                + (int) ($legacyReturnedByVariant[(int) $invoiceItem->variant_id] ?? 0);
            $remaining = max((int) $invoiceItem->quantity - $alreadyReturned, 0);

            if ($requestedQty > $remaining) {
                abort(422, 'تعداد برگشتی از تعداد قابل برگشت این آیتم بیشتر است.');
            }
        }
    }

    public function saleDeliveryIndex(Request $request)
    {
        $q = trim((string) $request->get('q', ''));

        $invoices = Invoice::query()
            ->when($q !== '', function ($query) use ($q) {
                $query->where(function ($qq) use ($q) {
                    $qq->where('uuid', 'like', "%{$q}%")
                        ->orWhere('customer_name', 'like', "%{$q}%")
                        ->orWhere('customer_mobile', 'like', "%{$q}%");
                });
            })
            ->latest('id')
            ->paginate(20)
            ->withQueryString();

        return view('vouchers.sale-delivery.index', compact('invoices', 'q'));
    }

    public function saleDeliveryEdit(string $uuid)
    {
        abort_if(SalesQueueAccess::separate(), 403, 'اصلاح حواله فقط از صف جمع‌آوری انجام می‌شود.');

        $invoice = Invoice::query()
            ->with(['items.product', 'items.variant'])
            ->where('uuid', $uuid)
            ->firstOrFail();
        abort_if($invoice->hasApprovedSalesTerms(), 409, 'اصلاح این فاکتور فقط از صف جمع‌آوری و با تأیید مالی انجام می‌شود.');

        return view('vouchers.sale-delivery.edit', compact('invoice'));
    }

    public function saleDeliveryUpdate(string $uuid, Request $request)
    {
        abort_if(SalesQueueAccess::separate(), 403, 'اصلاح حواله فقط از صف جمع‌آوری انجام می‌شود.');

        $invoice = Invoice::query()
            ->with(['items.product', 'items.variant'])
            ->where('uuid', $uuid)
            ->firstOrFail();

        $data = $request->validate([
            'status' => ['required', 'in:pending_warehouse_approval,collecting,checking_discrepancy,packing,shipped,not_shipped'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.id' => ['required', 'integer', 'exists:invoice_items,id'],
            'items.*.quantity' => ['required', 'integer', 'min:1'],
            'items.*.price' => ['required', 'integer', 'min:0'],
        ]);

        DB::transaction(function () use ($invoice, $data) {
            // The request can be stale: lock and reload the current invoice and items.
            $invoice = Invoice::query()
                ->with(['items.product', 'items.variant'])
                ->whereKey($invoice->id)
                ->lockForUpdate()
                ->firstOrFail();
            abort_if($invoice->hasApprovedSalesTerms(), 409, 'برای این فاکتور از صف جمع‌آوری یا ارسال بار استفاده کنید.');
            $centralWarehouseId = WarehouseStockService::centralWarehouseId();
            $map = collect($data['items'])->keyBy(fn($it) => (int) $it['id']);

            foreach ($invoice->items as $item) {
                $payload = $map[(int) $item->id] ?? null;
                if (!$payload) {
                    continue;
                }

                $variantId = (int) ($item->variant_id ?? 0);
                if ($variantId <= 0) {
                    abort(422, 'برای یکی از آیتم‌های فاکتور، مدل/تنوع ثبت نشده است.');
                }

                $oldQty = (int) $item->quantity;
                $newQty = (int) $payload['quantity'];
                $delta = $newQty - $oldQty;

                if ($delta !== 0) {
                    // Decreasing an invoice quantity credits stock. Require the original debit.
                    if ($delta < 0) {
                        $invoice->assertStockDeducted();
                    } else {
                        app(PreinvoiceBundleStockService::class)->assertErpIncrease((int) $item->product_id, $variantId);
                    }

                    $stock = WarehouseStockService::change(
                        $centralWarehouseId,
                        (int) $item->product_id,
                        -$delta,
                        $variantId
                    );
                    $after = (int) $stock->quantity;

                    StockMovement::create([
                        'product_id' => (int) $item->product_id,
                        'product_variant_id' => $variantId,
                        'warehouse_id' => $centralWarehouseId,
                        'user_id' => auth()->id(),
                        'type' => $delta > 0 ? 'out' : 'in',
                        'reason' => 'sale_edit',
                        'quantity' => abs($delta),
                        'stock_before' => $after + $delta,
                        'stock_after' => $after,
                        'reference' => $invoice->uuid,
                        'reference_type' => Invoice::class,
                        'reference_id' => $invoice->id,
                        'note' => 'اصلاح اقلام حواله فروش کالا - ' . ($item->variant?->variant_name ?? 'تنوع'),
                    ]);
                }

                $newPrice = (int) $payload['price'];
                $item->update([
                    'quantity' => $newQty,
                    'price' => $newPrice,
                    'line_total' => $newQty * $newPrice,
                ]);
            }

            $invoice->loadMissing('items');
            $totals = SalesDocumentTotals::fromDocument($invoice);
            $subtotal = $totals['subtotal_before_discount'];
            $total = $totals['grand_total'];

            if ($data['status'] === Invoice::STATUS_SHIPPED) {
                $invoice->assertStockDeducted();
            }

            $invoice->update([
                'subtotal' => $subtotal,
                'total' => $total,
                'status' => $data['status'],
            ]);
        });

        return redirect()->route('vouchers.sale-delivery.index')->with('success', 'حواله فروش کالا بروزرسانی شد.');
    }

    public function outputs(Request $request)
    {
        $filters = [
            'voucher_no' => trim((string) $request->query('voucher_no', '')),
            'date_from' => trim((string) $request->query('date_from', '')),
            'date_to' => trim((string) $request->query('date_to', '')),
            'customer_name' => trim((string) $request->query('customer_name', '')),
            'document_number' => trim((string) $request->query('document_number', '')),
            'reason' => trim((string) $request->query('reason', '')),
            'from_warehouse_id' => (int) $request->query('from_warehouse_id', 0),
            'destination' => trim((string) $request->query('destination', '')),
            'user_q' => trim((string) $request->query('user_q', '')),
        ];

        $reasonLabels = collect($this->combinedReasonLabels())
            ->filter(fn($label, $type) => $this->directionOfType((string) $type) === 'outgoing')
            ->all();

        $query = WarehouseTransfer::query()
            ->with(['fromWarehouse', 'toWarehouse', 'user', 'customer', 'relatedInvoice'])
            ->withCount('items')
            ->withSum('items as total_quantity', 'quantity')
            ->whereIn('voucher_type', array_keys($reasonLabels));

        $query
            ->when($filters['voucher_no'] !== '', function ($q) use ($filters) {
                $voucherNo = $filters['voucher_no'];
                $q->where(function ($inner) use ($voucherNo) {
                    $inner->where('id', (int) $voucherNo)
                        ->orWhere('reference', 'like', "%{$voucherNo}%");
                });
            })
            ->when($filters['date_from'] !== '', fn($q) => $q->whereDate('transferred_at', '>=', $filters['date_from']))
            ->when($filters['date_to'] !== '', fn($q) => $q->whereDate('transferred_at', '<=', $filters['date_to']))
            ->when($filters['reason'] !== '', fn($q) => $q->where('voucher_type', $filters['reason']))
            ->when($filters['from_warehouse_id'] > 0, fn($q) => $q->where('from_warehouse_id', $filters['from_warehouse_id']))
            ->when($filters['user_q'] !== '', function ($q) use ($filters) {
                $term = $filters['user_q'];
                $q->whereHas('user', fn($u) => $u->withoutArchived()->where('name', 'like', "%{$term}%"));
            })
            ->when($filters['destination'] !== '', function ($q) use ($filters) {
                $term = $filters['destination'];
                $q->where(function ($inner) use ($term) {
                    $inner->whereHas('toWarehouse', fn($w) => $w->where('name', 'like', "%{$term}%"))
                        ->orWhereHas('customer', fn($c) => $c->where('first_name', 'like', "%{$term}%")->orWhere('last_name', 'like', "%{$term}%"))
                        ->orWhereHas('relatedInvoice', fn($i) => $i->where('customer_name', 'like', "%{$term}%"))
                        ->orWhereRaw(ArchivedUsers::nameSql('receiver_user_id', 'beneficiary_name').' LIKE ?', ["%{$term}%"]);
                });
            });

        $outputs = $query
            ->latest('transferred_at')
            ->latest('id')
            ->paginate(20)
            ->withQueryString();

        $outputs->getCollection()->transform(function (WarehouseTransfer $voucher) use ($reasonLabels) {
            $voucher->setAttribute('voucher_no', $voucher->reference ?: ('TR-' . $voucher->id));
            $voucher->setAttribute('reason_label', $reasonLabels[$voucher->voucher_type] ?? $this->humanReasonLabel($voucher->voucher_type));
            $voucher->setAttribute('destination_label', $this->outputDestinationLabel($voucher));
            $voucher->setAttribute('status_label', $this->outputStatusLabel($voucher));

            return $voucher;
        });

        $summary = [
            'count' => (int) $outputs->total(),
            'items' => (int) $outputs->sum(fn($v) => (int) ($v->items_count ?? 0)),
            'qty' => (int) $outputs->sum(fn($v) => (int) ($v->total_quantity ?? 0)),
        ];

        $fromWarehouses = Warehouse::query()
            ->where('is_active', true)
            ->orderBy('name')
            ->get(['id', 'name']);

        return view('vouchers.outputs', compact(
            'outputs',
            'filters',
            'reasonLabels',
            'fromWarehouses',
            'summary'
        ));
    }

    public function index(Request $request)
    {
        $filters = [
            'voucher_no' => trim((string) $request->query('voucher_no', '')),
            'date_from' => trim((string) $request->query('date_from', '')),
            'date_to' => trim((string) $request->query('date_to', '')),
            'customer_name' => trim((string) $request->query('customer_name', '')),
            'document_number' => trim((string) $request->query('document_number', '')),
            'reason' => trim((string) $request->query('reason', '')),
            'direction' => trim((string) $request->query('direction', '')),
            'user_q' => trim((string) $request->query('user_q', '')),
        ];

        $reasonLabels = $this->combinedReasonLabels();
        $directionOptions = $this->directionOptions();

        $query = WarehouseTransfer::query()
            ->with(['fromWarehouse', 'toWarehouse', 'user', 'customer'])
            ->withCount('items')
            ->withSum('items as total_quantity', 'quantity')
            ->whereIn('voucher_type', array_keys($reasonLabels));

        $this->applyVoucherFilters($query, $filters);

        $vouchers = $query->latest('transferred_at')->paginate(20)->withQueryString();
        $summary = [
            'count' => (int) $vouchers->total(),
            'items' => (int) $vouchers->sum(fn($v) => (int) ($v->items_count ?? 0)),
            'qty' => (int) $vouchers->sum(fn($v) => (int) ($v->total_quantity ?? 0)),
        ];

        return view('vouchers.index', compact(
            'filters',
            'reasonLabels',
            'directionOptions',
            'vouchers',
            'summary'
        ));
    }

    public function show(WarehouseTransfer $voucher)
    {
        $voucher->load(['fromWarehouse', 'toWarehouse', 'user', 'receiverUser', 'customer', 'relatedInvoice', 'items.product', 'items.variant', 'items.destinationWarehouse']);

        return view('vouchers.show', [
            'voucher' => $voucher,
            'reasonLabel' => $this->humanReasonLabel($voucher->voucher_type),
            'directionLabel' => $this->directionOptions()[$this->directionOfType($voucher->voucher_type)] ?? '—',
        ]);
    }

    public function create()
    {
        return $this->createWithType();
    }

    private function scrapCreate()
    {
        $products = Product::query()
            ->where('is_sellable', true)
            ->whereHas('variants', fn($q) => $q->active())
            ->select('id', 'name', 'sku', 'code', 'category_id', 'stock')
            ->orderBy('name')
            ->get();

        $variants = ProductVariant::query()
            ->active()
            ->orderBy('product_id')
            ->orderBy('variant_name')
            ->get([
                'id',
                'product_id',
                'variant_name',
                'variant_code',
                'stock',
                'reserved',
            ]);

        $scrapWarehouse = $this->scrapWarehouse();

        $fromWarehouses = $this->selectableWarehouses()
            ->where('type', '!=', 'personnel')
            ->filter(fn($w) => (int) $w->id !== (int) $scrapWarehouse->id)
            ->values();

        return view('vouchers.scrap.create', compact(
            'products',
            'variants',
            'fromWarehouses',
            'scrapWarehouse'
        ));
    }

    private function personnelCreate()
    {
        $personnelRootCategories = Category::query()
            ->whereNull('parent_id')
            ->with('children:id,name,parent_id')
            ->orderBy('name')
            ->get(['id', 'name', 'parent_id']);

        $centralWarehouse = Warehouse::query()->find(WarehouseStockService::centralWarehouseId());
        $personnelWarehouse = $this->personnelLeafWarehouse();
        $receiverUsers = $this->selectableUsersForPersonnel();
        $voucher = null;

        return view('vouchers.personnel.create', compact(
            'voucher',
            'personnelRootCategories',
            'centralWarehouse',
            'personnelWarehouse',
            'receiverUsers'
        ));
    }

    private function personnelEdit(WarehouseTransfer $voucher)
    {
        abort_unless($voucher->voucher_type === WarehouseTransfer::TYPE_PERSONNEL_ASSET, 404);

        $voucher->load([
            'items.product.category.parent',
            'items.variant.modelList',
            'fromWarehouse',
            'toWarehouse',
            'receiverUser',
        ]);

        $personnelRootCategories = Category::query()
            ->whereNull('parent_id')
            ->with('children:id,name,parent_id')
            ->orderBy('name')
            ->get(['id', 'name', 'parent_id']);

        $centralWarehouse = Warehouse::query()->find(WarehouseStockService::centralWarehouseId());
        $personnelWarehouse = $this->personnelLeafWarehouse();
        $receiverUsers = $this->selectableUsersForPersonnel();

        return view('vouchers.personnel.create', compact(
            'voucher',
            'personnelRootCategories',
            'centralWarehouse',
            'personnelWarehouse',
            'receiverUsers'
        ));
    }

    public function personnelCategoryChildren(Category $category)
    {
        return response()->json([
            'data' => Category::query()
                ->where('parent_id', $category->id)
                ->orderBy('name')
                ->get(['id', 'name', 'parent_id'])
                ->map(fn (Category $child) => [
                    'id' => (int) $child->id,
                    'name' => (string) $child->name,
                    'parent_id' => $child->parent_id ? (int) $child->parent_id : null,
                ])
                ->values(),
        ]);
    }

    public function personnelProductsSearch(Request $request)
    {
        $categoryId = (int) $request->integer('category_id');
        $q = trim((string) $request->query('q', ''));

        if ($categoryId <= 0) {
            return response()->json(['results' => []]);
        }

        $products = Product::query()
            ->where('category_id', $categoryId)
            ->where('is_sellable', true)
            ->whereHas('variants', fn ($query) => $query->active())
            ->when($q !== '', fn ($query) => $query->search($q))
            ->orderBy('name')
            ->limit(30)
            ->get(['id', 'name', 'sku', 'code', 'category_id']);

        return response()->json([
            'results' => $products->map(fn (Product $product) => [
                'id' => (int) $product->id,
                'name' => (string) $product->name,
                'text' => trim($product->name . (($product->code ?: $product->sku) ? ' - ' . ($product->code ?: $product->sku) : '')),
                'code' => (string) ($product->code ?: $product->sku ?: ''),
                'category_id' => (int) $product->category_id,
            ])->values(),
        ]);
    }

    public function personnelProductVariants(Product $product, Request $request)
    {
        $centralWarehouseId = WarehouseStockService::centralWarehouseId();
        $editingVoucher = null;
        $editingVoucherId = (int) $request->integer('editing_voucher_id');

        if ($editingVoucherId > 0) {
            $editingVoucher = WarehouseTransfer::query()
                ->whereKey($editingVoucherId)
                ->where('voucher_type', WarehouseTransfer::TYPE_PERSONNEL_ASSET)
                ->with('items')
                ->first();
        }

        $previousQtyByVariant = $editingVoucher
            ? $editingVoucher->items
                ->where('product_id', (int) $product->id)
                ->groupBy('product_variant_id')
                ->map(fn ($items) => (int) $items->sum('quantity'))
            : collect();

        $variants = $product->variants()
            ->active()
            ->with(['modelList:id,model_name', 'color:id,name'])
            ->orderBy('variant_name')
            ->get([
                'id',
                'product_id',
                'variant_name',
                'variant_code',
                'variety_code',
                'variety_name',
                'model_list_id',
                'color_id',
                'stock',
            ]);

        // Use authoritative warehouse balances in one query, not per-variant lookups.
        $centralStocks = \Illuminate\Support\Facades\DB::table('warehouse_stocks')
            ->where('warehouse_id', $centralWarehouseId)
            ->where('product_id', $product->id)
            ->whereIn('product_variant_id', $variants->modelKeys())
            ->pluck('quantity', 'product_variant_id');

        return response()->json([
            'product' => [
                'id' => (int) $product->id,
                'name' => (string) $product->name,
                'category_id' => (int) $product->category_id,
            ],
            'results' => $variants->map(function (ProductVariant $variant) use ($centralStocks, $previousQtyByVariant) {
                $centralStock = max(0, (int) ($centralStocks[$variant->id] ?? 0));
                $previousQty = (int) ($previousQtyByVariant[(int) $variant->id] ?? 0);
                $availableForEdit = $centralStock + $previousQty;

                $label = collect([
                    $variant->variant_name,
                    $variant->modelList?->model_name,
                    $variant->color?->name,
                    $variant->variety_name,
                    $variant->variety_code ? ('طرح ' . $variant->variety_code) : null,
                    $variant->variant_code ? ('[' . $variant->variant_code . ']') : null,
                ])->filter()->unique()->implode(' / ');

                return [
                    'id' => (int) $variant->id,
                    'product_id' => (int) $variant->product_id,
                    'name' => (string) ($variant->variant_name ?: 'بدون نام'),
                    'text' => $label ?: ('تنوع #' . $variant->id),
                    'code' => (string) ($variant->variant_code ?: ''),
                    'model_name' => (string) ($variant->modelList?->model_name ?: ''),
                    'variety_code' => (string) ($variant->variety_code ?: ''),
                    'central_stock' => $centralStock,
                    'previous_quantity' => $previousQty,
                    'available_for_edit' => $availableForEdit,
                ];
            })->values(),
        ]);
    }

    private function personnelLeafWarehouse(): Warehouse
    {
        $warehouse = Warehouse::query()
            ->where('is_active', true)
            ->where('type', 'personnel')
            ->whereNotNull('parent_id')
            ->orderBy('id')
            ->first();

        abort_if(! $warehouse, 422, 'انبار پرسنل مقصد تعریف نشده است. لطفاً یک انبار پرسنل زیرمجموعه تعریف کنید.');

        return $warehouse;
    }

    private function normalizePersonnelTransferRequest(Request $request): void
    {
        $request->merge([
            'voucher_type' => WarehouseTransfer::TYPE_PERSONNEL_ASSET,
            'from_warehouse_id' => WarehouseStockService::centralWarehouseId(),
            'to_warehouse_id' => $this->personnelLeafWarehouse()->id,
        ]);
    }

    private function selectableUsersForPersonnel()
    {
        return User::query()
            ->when(Schema::hasColumn('users', 'is_active'), fn($q) => $q->where('is_active', true))
            ->orderBy('name')
            ->get(['id', 'name', 'phone', 'email', 'personnel_code']);
    }

    private function activeUserRule()
    {
        $rule = Rule::exists('users', 'id');

        if (Schema::hasColumn('users', 'is_active')) {
            $rule->where('is_active', true);
        }

        return $rule;
    }

    private function showroomCreate()
    {
        $centralWarehouse=Warehouse::findOrFail(WarehouseStockService::centralWarehouseId());
        $showroomWarehouse=Warehouse::where('type','showroom')->where('is_active',true)->orderBy('id')->firstOrFail();
        $categories=Category::with('parent:id,name')->orderBy('name')->get();
        $oldInput=old('items',[]);
        $oldItems=collect(is_array($oldInput)?$oldInput:[])->filter(fn($item)=>is_array($item))->take(100)
            ->map(function($item){
                foreach(['variant_id','product_id','category_id'] as $key) $item[$key]=is_scalar($item[$key]??null) ? (int)$item[$key] : 0;
                $item['quantity']=is_scalar($item['quantity']??null) ? (string)$item['quantity'] : '';
                return $item;
            });
        $catalog=app(\App\Services\ShowroomCatalogService::class);
        $variants=$catalog->query($centralWarehouse->id,$showroomWarehouse->id,false)
            ->whereIn('product_variants.id',$oldItems->pluck('variant_id'))->get()->keyBy('id');
        $selectedRows=$oldItems->map(function($item,$index)use($variants,$catalog){
            $v=$variants->get($item['variant_id']??0);
            return ($v ? $catalog->row($v) : ['id'=>(int)($item['variant_id']??0),'product_id'=>(int)($item['product_id']??0),
                'category_id'=>(int)($item['category_id']??0),'product_name'=>'کالای در دسترس نیست','variant_title'=>'مدل را حذف و دوباره انتخاب کنید','code'=>'',
                'available'=>0,'showroom_quantity'=>0,'selectable'=>false]) + ['quantity'=>(string)($item['quantity']??'')];
        })->values();
        return view('vouchers.showroom.create',compact('centralWarehouse','showroomWarehouse','categories','selectedRows'));
    }

    private function storeShowroomTransfer(array $data,$at,string $token): void
    {
        $fingerprint=hash('sha256',json_encode(['from'=>(int)$data['from_warehouse_id'],'to'=>(int)$data['to_warehouse_id'],'reference'=>$data['reference']??'','note'=>$data['note']??'','items'=>array_map(fn($r)=>[(int)$r['product_id'],(int)$r['variant_id'],(int)$r['quantity']],$data['items'])],JSON_THROW_ON_ERROR));
        DB::transaction(function()use($data,$at,$token,$fingerprint){
            app(\App\Services\InventoryCountFreezeService::class)->fence();
            User::whereKey(auth()->id())->lockForUpdate()->firstOrFail();
            $existing=DB::table('warehouse_transfer_submissions')->where('token',$token)->first();
            if($existing){
                abort_unless((int)$existing->user_id===(int)auth()->id()&&hash_equals($existing->fingerprint,$fingerprint)&&$existing->warehouse_transfer_id!==null,409,'این درخواست قبلاً ثبت یا تغییر کرده است؛ فرم جدید باز کنید.');
                return;
            }
            $transfer=$this->createTransfer($data,$at);
            DB::table('warehouse_transfer_submissions')->insert(['token'=>$token,'user_id'=>auth()->id(),'warehouse_transfer_id'=>$transfer->id,'fingerprint'=>$fingerprint,'created_at'=>now(),'updated_at'=>now()]);
        },3);
    }

    private function transferCreate()
    {
        $categories = Category::orderBy('name')->get();
        $products = Product::query()
            ->where('is_sellable', true)
            ->whereHas('variants', fn($q) => $q->active())
            ->select('id', 'name', 'sku', 'category_id', 'price')
            ->orderBy('name')
            ->get();

        $variants = ProductVariant::query()
            ->active()
            ->leftJoin('model_lists', 'model_lists.id', '=', 'product_variants.model_list_id')
            ->orderBy('product_variants.variant_name')
            ->get([
                'product_variants.id',
                'product_variants.product_id',
                'product_variants.variant_name',
                'product_variants.variant_code',
                'product_variants.variety_code',
                'product_variants.stock',
                'model_lists.model_name as model_name',
            ]);

        $warehouses = $this->selectableWarehouses()->where('type', '!=', 'personnel')->values();

        return view('vouchers.transfer.create', compact('categories', 'products', 'variants', 'warehouses'));
    }

    private function createWithType(?string $fixedVoucherType = null, ?string $sectionSlug = null)
    {
        $categories = Category::orderBy('name')->get();
        $products = Product::select('id', 'name', 'sku', 'category_id', 'price')->orderBy('name')->get();
        $variants = ProductVariant::query()
            ->leftJoin('model_lists', 'model_lists.id', '=', 'product_variants.model_list_id')
            ->orderBy('product_variants.variant_name')
            ->get([
                'product_variants.id',
                'product_variants.product_id',
                'product_variants.variant_name',
                'product_variants.variant_code',
                'product_variants.variety_code',
                'product_variants.is_active',
                'model_lists.model_name as model_name',
            ]);
        $warehouses = $this->selectableWarehouses();
        $invoices = Invoice::query()->latest('id')->limit(300)->get(['id', 'uuid', 'customer_name']);
        $centralWarehouseId = WarehouseStockService::centralWarehouseId();
        $voucher = null;

        return view('vouchers.create', compact(
            'categories',
            'products',
            'variants',
            'warehouses',
            'voucher',
            'invoices',
            'centralWarehouseId',
            'fixedVoucherType',
            'sectionSlug'
        ));
    }

    public function edit(WarehouseTransfer $voucher)
    {
        if ($voucher->voucher_type === WarehouseTransfer::TYPE_CUSTOMER_RETURN) {
            return $this->returnEdit($voucher);
        }

        if ($voucher->voucher_type === WarehouseTransfer::TYPE_PERSONNEL_ASSET) {
            return $this->personnelEdit($voucher);
        }

        $categories = Category::orderBy('name')->get();
        $products = Product::select('id', 'name', 'sku', 'category_id', 'price')->orderBy('name')->get();
        $variants = ProductVariant::query()
            ->leftJoin('model_lists', 'model_lists.id', '=', 'product_variants.model_list_id')
            ->orderBy('product_variants.variant_name')
            ->get([
                'product_variants.id',
                'product_variants.product_id',
                'product_variants.variant_name',
                'product_variants.variant_code',
                'product_variants.variety_code',
                'product_variants.is_active',
                'model_lists.model_name as model_name',
            ]);
        $warehouses = $this->selectableWarehouses();
        $invoices = Invoice::query()->latest('id')->limit(300)->get(['id', 'uuid', 'customer_name']);
        $centralWarehouseId = WarehouseStockService::centralWarehouseId();

        $voucher->load('items.product', 'items.variant', 'items.destinationWarehouse', 'relatedInvoice');

        $fixedVoucherType = null;
        $sectionSlug = null;

        return view('vouchers.create', compact(
            'voucher',
            'categories',
            'products',
            'variants',
            'warehouses',
            'invoices',
            'centralWarehouseId',
            'fixedVoucherType',
            'sectionSlug'
        ));
    }

    public function invoiceProducts(Request $request, string $uuid)
    {
        $invoice = Invoice::query()
            ->with(['items.product', 'items.variant'])
            ->where('uuid', $uuid)
            ->firstOrFail();

        $returnTransfers = WarehouseTransfer::query()
            ->where('voucher_type', WarehouseTransfer::TYPE_CUSTOMER_RETURN)
            ->where('related_invoice_id', $invoice->id)
            ->when($request->integer('exclude_voucher_id') > 0, fn($q) => $q->whereKeyNot($request->integer('exclude_voucher_id')))
            ->with('items')
            ->get();

        $returnedQtyByInvoiceItem = $returnTransfers
            ->flatMap->items
            ->filter(fn($item) => !is_null($item->invoice_item_id))
            ->groupBy('invoice_item_id')
            ->map(fn($items) => (int) $items->sum('quantity'));

        $legacyReturnedQtyByVariant = $returnTransfers
            ->flatMap->items
            ->filter(fn($item) => is_null($item->invoice_item_id))
            ->groupBy('product_variant_id')
            ->map(fn($items) => (int) $items->sum('quantity'));

        $products = $invoice->items
            ->filter(fn($item) => (int) ($item->variant_id ?? 0) > 0)
            ->map(function (InvoiceItem $item) use ($returnedQtyByInvoiceItem, $legacyReturnedQtyByVariant) {
                $variantId = (int) ($item->variant_id ?? 0);
                $invoicedQty = (int) $item->quantity;
                $returnedQty = (int) ($returnedQtyByInvoiceItem[(int) $item->id] ?? 0)
                    + (int) ($legacyReturnedQtyByVariant[$variantId] ?? 0);
                $remainingQty = max($invoicedQty - $returnedQty, 0);
                $unitPrice = (int) ($item->price ?? 0);

                return [
                    'invoice_item_id' => (int) $item->id,
                    'product_id' => (int) $item->product_id,
                    'variant_id' => $variantId,
                    'category_id' => (int) ($item->product?->category_id ?? 0),
                    'name' => (string) ($item->product?->name ?? ('#' . (int) $item->product_id)),
                    'product_code' => (string) ($item->product?->code ?? ''),
                    'variant_name' => (string) ($item->variant?->variant_name ?? ''),
                    'variant_code' => (string) ($item->variant?->variant_code ?? ''),
                    'variant_stock' => (int) ($item->variant?->stock ?? 0),
                    'unit' => (string) ($item->product?->unit ?: 'عدد'),
                    'qty' => $invoicedQty,
                    'already_returned_qty' => $returnedQty,
                    'remaining_qty' => $remainingQty,
                    'unit_price' => $unitPrice,
                    'line_total' => $remainingQty * $unitPrice,
                ];
            })
            ->values();

        return response()->json([
            'invoice_uuid' => $invoice->uuid,
            'products' => $products,
        ]);
    }

    public function store(Request $request)
    {
        if((string)$request->input('voucher_type')===WarehouseTransfer::TYPE_SHOWROOM)return $this->sectionStore('showroom',$request);
        if ((string) $request->input('voucher_type') === WarehouseTransfer::TYPE_PERSONNEL_ASSET) {
            $this->normalizePersonnelTransferRequest($request);
        }

        $data = $this->validateTransfer($request);
        $transferredAt = $this->resolveTransferredAtFromRequest($request);

        DB::transaction(function () use ($data, $transferredAt) {
            $this->createTransfer($data, $transferredAt);
        });

        return redirect()->route('vouchers.index')->with('success', 'سند حواله ثبت شد.');
    }

    public function update(Request $request, WarehouseTransfer $voucher)
    {
        if ($voucher->voucher_type === WarehouseTransfer::TYPE_CUSTOMER_RETURN) {
            return $this->returnUpdate($request, $voucher);
        }

        if ($voucher->voucher_type === WarehouseTransfer::TYPE_PERSONNEL_ASSET) {
            return $this->personnelUpdate($request, $voucher);
        }

        $data = $this->validateTransfer($request, $voucher);

        DB::transaction(function () use ($voucher, $data) {
            $this->rollbackTransfer($voucher);
            $voucher->items()->delete();
            $voucher->delete();
            $this->createTransfer($data, $voucher->transferred_at ?? now());
        });

        return redirect()->route('vouchers.index')->with('success', 'سند حواله با موفقیت ویرایش شد.');
    }

    private function personnelUpdate(Request $request, WarehouseTransfer $voucher)
    {
        abort_unless($voucher->voucher_type === WarehouseTransfer::TYPE_PERSONNEL_ASSET, 404);

        $this->normalizePersonnelTransferRequest($request);
        $data = $this->validateTransfer($request, $voucher);
        $transferredAt = $this->resolveTransferredAtFromRequest($request, $voucher->transferred_at ?? now());

        DB::transaction(function () use ($voucher, $data, $transferredAt) {
            $this->rollbackTransfer($voucher);
            $voucher->items()->delete();

            $temporaryTransfer = $this->createTransfer($data, $transferredAt);
            $temporaryTransfer->load('items');

            $attributes = $temporaryTransfer->getAttributes();
            unset($attributes['id'], $attributes['created_at']);
            $voucher->forceFill($attributes)->save();

            foreach ($temporaryTransfer->items as $item) {
                $attributes = $item->getAttributes();
                unset($attributes['id'], $attributes['created_at']);
                $attributes['warehouse_transfer_id'] = $voucher->id;
                $voucher->items()->create($attributes);
            }

            StockMovement::query()
                ->where('reference_type', WarehouseTransfer::class)
                ->where('reference_id', $temporaryTransfer->id)
                ->update([
                    'reference_id' => $voucher->id,
                    'reference' => $voucher->reference ?: ('TR-' . $voucher->id),
                ]);

            $temporaryTransfer->items()->delete();
            $temporaryTransfer->delete();
        });

        return redirect()->route('vouchers.section.index', 'personnel')->with('success', 'حواله پرسنل با موفقیت ویرایش شد.');
    }

    public function destroy(WarehouseTransfer $voucher)
    {
        DB::transaction(function () use ($voucher) {
            $this->rollbackTransfer($voucher);
            $voucher->delete();
        });

        return back()->with('success', 'سند حواله حذف شد.');
    }

    private function resolveTransferredAtFromRequest(Request $request, mixed $fallback = null): Carbon
    {
        $fallbackDate = $fallback ? Carbon::parse($fallback) : now();
        $jalaliDate = trim((string) $request->input('transferred_at_jalali', ''));
        $time = $this->normalizeClockTime($request->input('transferred_at_time', $fallbackDate->format('H:i')));

        if ($jalaliDate === '') {
            return $fallbackDate->copy()->setTimeFromTimeString($time . ':00');
        }

        $gregorianDate = JalaliDate::toGregorianDate($jalaliDate);
        abort_if($gregorianDate === null, 422, 'تاریخ حواله معتبر نیست.');

        return Carbon::createFromFormat('Y-m-d H:i', $gregorianDate . ' ' . $time);
    }

    private function normalizeClockTime(mixed $value): string
    {
        $normalized = strtr(trim((string) $value), [
            '۰' => '0',
            '۱' => '1',
            '۲' => '2',
            '۳' => '3',
            '۴' => '4',
            '۵' => '5',
            '۶' => '6',
            '۷' => '7',
            '۸' => '8',
            '۹' => '9',
            '٠' => '0',
            '١' => '1',
            '٢' => '2',
            '٣' => '3',
            '٤' => '4',
            '٥' => '5',
            '٦' => '6',
            '٧' => '7',
            '٨' => '8',
            '٩' => '9',
        ]);

        if (! preg_match('/^(\d{1,2}):(\d{2})$/', $normalized, $matches)) {
            return now()->format('H:i');
        }

        $hour = max(0, min(23, (int) $matches[1]));
        $minute = max(0, min(59, (int) $matches[2]));

        return sprintf('%02d:%02d', $hour, $minute);
    }

    private function validateTransfer(Request $request, ?WarehouseTransfer $editingVoucher = null): array
    {
        $types = implode(',', $this->allowedVoucherTypes());
        $returnReasons = implode(',', array_keys(WarehouseTransfer::returnReasonOptions()));

        $data = $request->validate([
            'voucher_type' => ['required', 'in:' . $types],
            'from_warehouse_id' => ['required', 'exists:warehouses,id'],
            'to_warehouse_id' => ['required', 'exists:warehouses,id'],
            'reference' => ['nullable', 'string', 'max:100'],
            'note' => ['nullable', 'string', 'max:255'],
            'related_invoice_uuid' => ['nullable', 'string', 'exists:invoices,uuid'],
            'beneficiary_name' => ['nullable', 'string', 'max:255'],
            'receiver_user_id' => ['nullable', 'integer', $this->activeUserRule()],
            'return_reason' => ['nullable', 'in:' . $returnReasons],
            'items' => ['required', 'array', 'min:1'],
            'items.*.category_id' => ['required', 'exists:categories,id'],
            'items.*.product_id' => ['required', 'exists:products,id'],
            'items.*.variant_id' => ['required', 'exists:product_variants,id'],
            'items.*.invoice_item_id' => ['nullable', 'exists:invoice_items,id'],
            'items.*.quantity' => ['required', 'integer', 'min:1'],
            'items.*.personnel_asset_code' => [Rule::requiredIf(fn() => (string) $request->input('voucher_type') === WarehouseTransfer::TYPE_PERSONNEL_ASSET), 'digits:4'],
        ]);

        $voucherType = (string) ($data['voucher_type'] ?? '');
        $fromWarehouse = Warehouse::findOrFail((int) $data['from_warehouse_id']);
        $toWarehouse = Warehouse::findOrFail((int) $data['to_warehouse_id']);

        if($voucherType===WarehouseTransfer::TYPE_SHOWROOM){
            abort_unless((int)$fromWarehouse->id===WarehouseStockService::centralWarehouseId()&&$toWarehouse->type==='showroom'&&$fromWarehouse->is_active&&$toWarehouse->is_active,422,'حواله شوروم باید از انبار مرکزی فعال به انبار شوروم فعال باشد.');
        }

        if ($voucherType === WarehouseTransfer::TYPE_SCRAP) {
            $scrapWarehouse = $this->scrapWarehouse();

            if ((int) $toWarehouse->id !== (int) $scrapWarehouse->id) {
                abort(422, 'در حواله ضایعات، مقصد باید انبار ضایعات باشد.');
            }

            if ((int) $fromWarehouse->id === (int) $scrapWarehouse->id) {
                abort(422, 'در حواله ضایعات، مبدا نمی‌تواند خود انبار ضایعات باشد.');
            }
        }

        if ($voucherType === WarehouseTransfer::TYPE_PERSONNEL_ASSET) {
            if ((int) $fromWarehouse->id !== WarehouseStockService::centralWarehouseId()) {
                abort(422, 'در حواله اموال پرسنل، مبدا باید انبار مرکزی باشد.');
            }

            if ((int) $toWarehouse->id !== (int) $this->personnelLeafWarehouse()->id || ! $toWarehouse->isPersonnelLeaf()) {
                abort(422, 'در حواله اموال پرسنل، مقصد باید انبار پرسنل تعریف‌شده باشد.');
            }

            if (empty($data['receiver_user_id'])) {
                abort(422, 'انتخاب تحویل‌گیرنده الزامی است.');
            }
        }

        if (in_array($voucherType, [WarehouseTransfer::TYPE_BETWEEN_WAREHOUSES, WarehouseTransfer::TYPE_SHOWROOM], true)) {
            if ($toWarehouse->isPersonnelWarehouse() || $fromWarehouse->isPersonnelWarehouse()) {
                abort(422, 'در حواله بین انباری/شوروم، انبار پرسنل مجاز نیست.');
            }
        }

        if ($voucherType === WarehouseTransfer::TYPE_CUSTOMER_RETURN && empty($data['related_invoice_uuid'])) {
            abort(422, 'در حواله مرجوعی مشتری، انتخاب فاکتور مشتری الزامی است.');
        }

        $invoiceProductIds = [];
        $invoiceVariantIds = [];
        $invoiceVariantRemaining = [];

        if (!empty($data['related_invoice_uuid'])) {
            $invoice = Invoice::query()->with('items')->where('uuid', $data['related_invoice_uuid'])->firstOrFail();

            $invoiceProductIds = $invoice->items->pluck('product_id')->map(fn($v) => (int) $v)->unique()->values()->all();
            $invoiceVariantIds = $invoice->items->pluck('variant_id')->map(fn($v) => (int) $v)->unique()->values()->all();

            $alreadyReturnedQuery = WarehouseTransfer::query()
                ->where('voucher_type', WarehouseTransfer::TYPE_CUSTOMER_RETURN)
                ->where('related_invoice_id', $invoice->id);

            if ($editingVoucher) {
                $alreadyReturnedQuery->whereKeyNot($editingVoucher->id);
            }

            $alreadyReturnedByVariant = $alreadyReturnedQuery
                ->with('items')
                ->get()
                ->flatMap->items
                ->groupBy('product_variant_id')
                ->map(fn($items) => (int) $items->sum('quantity'));

            $invoicedByVariant = $invoice->items
                ->groupBy('variant_id')
                ->map(fn($items) => (int) $items->sum('quantity'));

            foreach ($invoicedByVariant as $variantId => $qty) {
                $invoiceVariantRemaining[(int) $variantId] = max(
                    (int) $qty - (int) ($alreadyReturnedByVariant[(int) $variantId] ?? 0),
                    0
                );
            }
        }

        $seenVariants = [];

        foreach ($data['items'] as $index => $item) {
            $rowNo = $index + 1;

            $belongsToCategory = Product::query()
                ->whereKey((int) $item['product_id'])
                ->where('category_id', (int) $item['category_id'])
                ->exists();

            if (!$belongsToCategory) {
                abort(422, 'ردیف ' . $rowNo . ': کالا در دسته‌بندی انتخابی نیست.');
            }

            $variant = ProductVariant::query()
                ->whereKey((int) $item['variant_id'])
                ->where('product_id', (int) $item['product_id'])
                ->first();

            if (!$variant) {
                abort(422, 'ردیف ' . $rowNo . ': تنوع/طرح انتخابی متعلق به کالای انتخاب‌شده نیست.');
            }

            if ($voucherType !== WarehouseTransfer::TYPE_CUSTOMER_RETURN && !(bool) $variant->is_active) {
                abort(422, 'ردیف ' . $rowNo . ': تنوع انتخابی غیرفعال است.');
            }

            if ($voucherType === WarehouseTransfer::TYPE_CUSTOMER_RETURN && !in_array((int) $item['product_id'], $invoiceProductIds, true)) {
                abort(422, 'ردیف ' . $rowNo . ': کالا باید از اقلام همان فاکتور مشتری انتخاب شود.');
            }

            if ($voucherType === WarehouseTransfer::TYPE_CUSTOMER_RETURN && !in_array((int) $item['variant_id'], $invoiceVariantIds, true)) {
                abort(422, 'ردیف ' . $rowNo . ': تنوع باید از اقلام همان فاکتور مشتری انتخاب شود.');
            }

            if ($voucherType !== WarehouseTransfer::TYPE_CUSTOMER_RETURN) {
                $available = WarehouseStockService::available(
                    (int) $data['from_warehouse_id'],
                    (int) $item['product_id'],
                    (int) $item['variant_id']
                );

                if ($editingVoucher && (int) $editingVoucher->from_warehouse_id === (int) $data['from_warehouse_id']) {
                    $available += (int) $editingVoucher->items()
                        ->where('product_id', (int) $item['product_id'])
                        ->where('product_variant_id', (int) $item['variant_id'])
                        ->sum('quantity');
                }

                if ((int) $item['quantity'] > $available) {
                    throw ValidationException::withMessages([
                        'items.' . $index . '.quantity' => 'ردیف ' . $rowNo . ': تعداد واردشده بیشتر از موجودی قابل حواله است. موجودی فعلی: ' . $available,
                    ]);
                }
            } else {
                $remaining = (int) ($invoiceVariantRemaining[(int) $item['variant_id']] ?? 0);

                if ((int) $item['quantity'] > $remaining) {
                    abort(422, 'ردیف ' . $rowNo . ': مقدار از سقف مجاز مرجوعی این تنوع بیشتر است. باقیمانده مجاز: ' . $remaining);
                }
            }

            $dupKey = ((int) $item['product_id']) . ':' . ((int) $item['variant_id']);
            if (isset($seenVariants[$dupKey])) {
                abort(422, 'ردیف ' . $rowNo . ': این محصول/تنوع تکراری است و فقط یک‌بار می‌تواند ثبت شود.');
            }
            $seenVariants[$dupKey] = true;
        }

        if (($data['voucher_type'] ?? null) === WarehouseTransfer::TYPE_CUSTOMER_RETURN && empty($data['return_reason'])) {
            abort(422, 'در حواله مرجوعی مشتری، انتخاب علت برگشت الزامی است.');
        }

        return $data;
    }

    private function fillExistingTransfer(WarehouseTransfer $voucher, array $data, $transferredAt): void
    {
        $newTransfer = $this->createTransfer($data, $transferredAt);
        $newTransfer->load('items');
        $attrs = $newTransfer->getAttributes();
        unset($attrs['id']);
        $voucher->forceFill($attrs)->save();
        foreach ($newTransfer->items as $item) {
            $attrs = $item->getAttributes();
            unset($attrs['id']);
            $attrs['warehouse_transfer_id'] = $voucher->id;
            $voucher->items()->create($attrs);
        }
        $newTransfer->items()->delete();
        $newTransfer->delete();
    }

    private function createTransfer(array $data, $transferredAt): WarehouseTransfer
    {
        $toWarehouse = Warehouse::findOrFail($data['to_warehouse_id']);
        $voucherType = (string) $data['voucher_type'];
        $relatedInvoice = null;

        if (!empty($data['related_invoice_uuid'])) {
            $invoiceQuery = Invoice::query()
                ->where('uuid', $data['related_invoice_uuid']);

            // Only customer returns need the additional row lock before stock credit.
            if ($voucherType === WarehouseTransfer::TYPE_CUSTOMER_RETURN) {
                $invoiceQuery->lockForUpdate();
            }
            $relatedInvoice = $invoiceQuery->firstOrFail();
        }

        // Customer returns credit stock immediately; do not credit an unverified sale.
        // Returns with no internal invoice retain their separate external/manual policy.
        if ($voucherType === WarehouseTransfer::TYPE_CUSTOMER_RETURN && $relatedInvoice) {
            $relatedInvoice->assertStockDeducted();
        }

        $receiverUser = null;
        if ($voucherType === WarehouseTransfer::TYPE_PERSONNEL_ASSET && !empty($data['receiver_user_id'])) {
            $receiverUser = User::query()
                ->when(Schema::hasColumn('users', 'is_active'), fn($q) => $q->where('is_active', true))
                ->findOrFail((int) $data['receiver_user_id']);
        }

        $transfer = WarehouseTransfer::create([
            'reference' => $data['reference'] ?? null,
            'voucher_type' => $voucherType,
            'from_warehouse_id' => $data['from_warehouse_id'],
            'to_warehouse_id' => $data['to_warehouse_id'],
            'related_invoice_id' => $relatedInvoice?->id,
            'return_type' => $data['return_type'] ?? WarehouseTransfer::RETURN_SOURCE_INTERNAL_INVOICE,
            'external_invoice_number' => $data['external_invoice_number'] ?? null,
            'customer_id' => $relatedInvoice?->customer_id ?? ($data['customer_id'] ?? null),
            'beneficiary_name' => $receiverUser?->name ?? ($data['beneficiary_name'] ?? null),
            'receiver_user_id' => $receiverUser?->id,
            'receiver_name_snapshot' => $receiverUser?->name,
            'return_reason' => $data['return_reason'] ?? null,
            'user_id' => auth()->id(),
            'transferred_at' => $transferredAt,
            'total_amount' => 0,
            'note' => $data['note'] ?? null,
        ]);

        $sum = 0;

        foreach ($data['items'] as $item) {
            $product = Product::query()
                ->whereKey((int) $item['product_id'])
                ->firstOrFail();

            $variant = ProductVariant::query()
                ->whereKey((int) ($item['variant_id'] ?? 0))
                ->where('product_id', $product->id)
                ->lockForUpdate()
                ->first();

            if (!$variant) {
                abort(422, 'تنوع انتخابی برای کالا معتبر نیست.');
            }

            if ($voucherType !== WarehouseTransfer::TYPE_CUSTOMER_RETURN && !(bool) $variant->is_active) {
                abort(422, 'تنوع انتخابی غیرفعال است.');
            }

            $qty = (int) $item['quantity'];
            $movementWarehouseId = $voucherType === WarehouseTransfer::TYPE_CUSTOMER_RETURN
                ? (int) ($item['destination_warehouse_id'] ?? $data['to_warehouse_id'])
                : (int) $data['from_warehouse_id'];

            $invoiceItemPrice = null;
            if ($voucherType === WarehouseTransfer::TYPE_CUSTOMER_RETURN && $relatedInvoice) {
                if (!empty($item['invoice_item_id'])) {
                    $invoiceItemPrice = (int) (InvoiceItem::query()
                        ->whereKey((int) $item['invoice_item_id'])
                        ->where('invoice_id', $relatedInvoice->id)
                        ->where('product_id', $product->id)
                        ->where('variant_id', $variant->id)
                        ->value('price') ?? 0);
                } else {
                    $invoiceItemPrice = (int) ($relatedInvoice->items()
                        ->where('product_id', $product->id)
                        ->where('variant_id', $variant->id)
                        ->value('price') ?? 0);
                }
            }

            $unitPrice = in_array($voucherType, [WarehouseTransfer::TYPE_SCRAP, WarehouseTransfer::TYPE_SHOWROOM], true)
                ? 0
                : ($voucherType === WarehouseTransfer::TYPE_CUSTOMER_RETURN
                    ? (array_key_exists('unit_price', $item) ? (int) $item['unit_price'] : (int) $invoiceItemPrice)
                    : (int) ($product->price ?? 0));

            $lineTotal = $qty * $unitPrice;
            $sum += $lineTotal;

            if ($voucherType === WarehouseTransfer::TYPE_CUSTOMER_RETURN) {
                WarehouseStockService::change(
                    (int) ($item['destination_warehouse_id'] ?? $data['to_warehouse_id']),
                    (int) $item['product_id'],
                    $qty,
                    (int) $item['variant_id']
                );

                $movementType = 'in';
                $movementReason = 'return';
                $lineWarehouse = Warehouse::find((int) ($item['destination_warehouse_id'] ?? $data['to_warehouse_id'])) ?: $toWarehouse;
                $movementNote = 'ورود کالا به ' . $lineWarehouse->name . ' بابت برگشت از فروش'
                    . (!empty($data['external_invoice_number']) ? (' فاکتور سازه‌حساب شماره ' . $data['external_invoice_number']) : '')
                    . ' - ' . ($variant->variant_name ?: 'تنوع');
            } elseif ($voucherType === WarehouseTransfer::TYPE_SCRAP) {
                $available = WarehouseStockService::available(
                    (int) $data['from_warehouse_id'],
                    (int) $item['product_id'],
                    (int) $item['variant_id']
                );

                if ($qty > $available) {
                    throw ValidationException::withMessages([
                        'items' => 'موجودی این مدل/تنوع برای ثبت ضایعات کافی نیست. موجودی فعلی: ' . $available,
                    ]);
                }

                WarehouseStockService::change(
                    (int) $data['from_warehouse_id'],
                    (int) $item['product_id'],
                    -$qty,
                    (int) $item['variant_id']
                );

                WarehouseStockService::change(
                    (int) $data['to_warehouse_id'],
                    (int) $item['product_id'],
                    $qty,
                    (int) $item['variant_id']
                );

                $movementType = 'out';
                $movementReason = 'transfer';
                $movementNote = 'انتقال به انبار ضایعات - ' . ($variant->variant_name ?: 'تنوع');
            } else {
                $available = WarehouseStockService::available(
                    (int) $data['from_warehouse_id'],
                    (int) $item['product_id'],
                    (int) $item['variant_id']
                );

                if ($qty > $available) {
                    throw ValidationException::withMessages([
                        'items' => 'موجودی این مدل/تنوع در انبار مبدا کافی نیست. موجودی فعلی: ' . $available,
                    ]);
                }

                WarehouseStockService::change(
                    (int) $data['from_warehouse_id'],
                    (int) $item['product_id'],
                    -$qty,
                    (int) $item['variant_id']
                );

                WarehouseStockService::change(
                    (int) $data['to_warehouse_id'],
                    (int) $item['product_id'],
                    $qty,
                    (int) $item['variant_id']
                );

                $movementType = 'out';
                $movementReason = 'transfer';
                $movementNote = 'انتقال از '
                    . ($transfer->fromWarehouse?->name ?? 'انبار مبدا')
                    . ' به '
                    . ($transfer->toWarehouse?->name ?? 'انبار مقصد')
                    . ' - '
                    . ($variant->variant_name ?: 'تنوع');
            }

            $product->refresh();
            $stockAfter = WarehouseStockService::available($movementWarehouseId, (int) $product->id, (int) $variant->id);
            $stockBefore = $stockAfter + ($movementType === 'out' ? $qty : -$qty);

            $transfer->items()->create([
                'invoice_item_id' => $item['invoice_item_id'] ?? null,
                'product_id' => $item['product_id'],
                'product_variant_id' => $variant->id,
                'variant_name' => $variant->variant_name,
                'variant_code' => $variant->variant_code,
                'quantity' => $qty,
                'unit_price' => $unitPrice,
                'line_total' => $lineTotal,
                'return_kind' => $voucherType === WarehouseTransfer::TYPE_CUSTOMER_RETURN ? ($item['return_kind'] ?? (($lineWarehouse ?? $toWarehouse)->type === 'return' ? 'damaged' : 'healthy')) : null,
                'destination_warehouse_id' => $voucherType === WarehouseTransfer::TYPE_CUSTOMER_RETURN ? (int) ($item['destination_warehouse_id'] ?? $data['to_warehouse_id']) : null,
                'personnel_asset_code' => $toWarehouse->isPersonnelLeaf() ? ($item['personnel_asset_code'] ?? null) : null,
            ]);

            StockMovement::create([
                'product_id' => $product->id,
                'product_variant_id' => $variant->id,
                'warehouse_id' => $voucherType === WarehouseTransfer::TYPE_CUSTOMER_RETURN ? (int) ($item['destination_warehouse_id'] ?? $data['to_warehouse_id']) : (int) $data['from_warehouse_id'],
                'user_id' => auth()->id(),
                'type' => $movementType,
                'transaction_type' => 'warehouse_transfer_variant',
                'reason' => $movementReason,
                'quantity' => $qty,
                'stock_before' => $stockBefore,
                'stock_after' => $stockAfter,
                'reference' => $transfer->reference ?: ('TR-' . $transfer->id),
                'reference_type' => WarehouseTransfer::class,
                'reference_id' => $transfer->id,
                'note' => $movementNote,
            ]);
            if ($voucherType !== WarehouseTransfer::TYPE_CUSTOMER_RETURN) {
                $destinationAfter = WarehouseStockService::available((int) $data['to_warehouse_id'], (int) $product->id, (int) $variant->id);
                StockMovement::create([
                    'product_id' => $product->id, 'product_variant_id' => $variant->id,
                    'warehouse_id' => (int) $data['to_warehouse_id'], 'user_id' => auth()->id(),
                    'type' => 'in', 'reason' => 'transfer', 'transaction_type' => 'warehouse_transfer_variant',
                    'quantity' => $qty, 'stock_before' => $destinationAfter - $qty,
                    'stock_after' => $destinationAfter,
                    'reference' => $transfer->reference ?: ('TR-'.$transfer->id),
                    'reference_type' => WarehouseTransfer::class, 'reference_id' => $transfer->id,
                    'note' => $movementNote,
                ]);
            }
        }

        $transfer->update(['total_amount' => $sum]);

        if ($voucherType === WarehouseTransfer::TYPE_CUSTOMER_RETURN && $transfer->customer_id) {
            $ledgerNote = $relatedInvoice
                ? ('بستانکاری بابت برگشت از فروش فاکتور شماره ' . $relatedInvoice->uuid)
                : ('بستانکاری بابت برگشت از فروش دستی - بابت برگشت از فروش فاکتور سازه‌حساب شماره ' . ($data['external_invoice_number'] ?? '—'));

            if (!$relatedInvoice && !empty($data['note'])) {
                $ledgerNote .= ' - ' . $data['note'];
            }

            CustomerLedger::create([
                'customer_id' => $transfer->customer_id,
                'type' => 'credit',
                'amount' => max($sum, 0),
                'reference_type' => WarehouseTransfer::class,
                'reference_id' => $transfer->id,
                'note' => $ledgerNote,
            ]);
        }

        return $transfer;
    }

    private function rollbackTransfer(WarehouseTransfer $transfer): void
    {
        $transfer->load('items', 'relatedInvoice');

        foreach ($transfer->items as $item) {
            $variantId = (int) $item->product_variant_id;

            if ($variantId <= 0) {
                abort(422, 'برای یکی از ردیف‌های این حواله، تنوع کالا ثبت نشده است.');
            }

            if ($transfer->voucher_type === WarehouseTransfer::TYPE_CUSTOMER_RETURN) {
                WarehouseStockService::change(
                    (int) $transfer->to_warehouse_id,
                    (int) $item->product_id,
                    - ((int) $item->quantity),
                    $variantId
                );
            } elseif ($transfer->voucher_type === WarehouseTransfer::TYPE_SCRAP) {
                WarehouseStockService::change(
                    (int) $transfer->from_warehouse_id,
                    (int) $item->product_id,
                    (int) $item->quantity,
                    $variantId
                );

                WarehouseStockService::change(
                    (int) $transfer->to_warehouse_id,
                    (int) $item->product_id,
                    - ((int) $item->quantity),
                    $variantId
                );
            } else {
                WarehouseStockService::change(
                    (int) $transfer->to_warehouse_id,
                    (int) $item->product_id,
                    - ((int) $item->quantity),
                    $variantId
                );

                WarehouseStockService::change(
                    (int) $transfer->from_warehouse_id,
                    (int) $item->product_id,
                    (int) $item->quantity,
                    $variantId
                );
            }
        }

        if ($transfer->voucher_type === WarehouseTransfer::TYPE_CUSTOMER_RETURN && $transfer->customer_id) {
            CustomerLedger::query()
                ->where('reference_type', WarehouseTransfer::class)
                ->where('reference_id', $transfer->id)
                ->where('type', 'credit')
                ->delete();
        }

        $reference = $transfer->reference ?: ('TR-' . $transfer->id);

        StockMovement::whereIn('reason', ['transfer', 'return'])
            ->where('reference', $reference)
            ->delete();
    }

    private function combinedReasonLabels(): array
    {
        $labels = [
            WarehouseTransfer::TYPE_SALE => 'فروش',
            WarehouseTransfer::TYPE_BETWEEN_WAREHOUSES => 'انتقال بین انبارها',
            WarehouseTransfer::TYPE_PERSONNEL_ASSET => 'تحویل به پرسنل',
            WarehouseTransfer::TYPE_SCRAP => 'ضایعات',
            WarehouseTransfer::TYPE_SHOWROOM => 'انتقال به شوروم',
            WarehouseTransfer::TYPE_CUSTOMER_RETURN => 'برگشت از مشتری',
        ];
        return \App\Support\WarehouseVoucherAccess::restricted(auth()->user())
            ? array_intersect_key($labels, array_flip(\App\Support\WarehouseVoucherAccess::TYPES))
            : $labels;
    }

    private function outputDestinationLabel(WarehouseTransfer $voucher): string
    {
        $customerName = trim((string) ($voucher->customer?->first_name ?? '') . ' ' . (string) ($voucher->customer?->last_name ?? ''));
        $invoiceCustomer = trim((string) ($voucher->relatedInvoice?->customer_name ?? ''));
        $beneficiary = trim((string) ArchivedUsers::display($voucher->receiver_user_id, $voucher->beneficiary_name));

        return match ($voucher->voucher_type) {
            WarehouseTransfer::TYPE_BETWEEN_WAREHOUSES
            => $voucher->toWarehouse?->name ? ('انبار: ' . $voucher->toWarehouse->name) : 'انبار مقصد نامشخص',

            WarehouseTransfer::TYPE_PERSONNEL_ASSET
            => $beneficiary !== ''
                ? ('پرسنل: ' . $beneficiary)
                : ($voucher->toWarehouse?->personnel_name
                    ? ('پرسنل: ' . $voucher->toWarehouse->personnel_name)
                    : ($voucher->toWarehouse?->name ? ('پرسنل: ' . $voucher->toWarehouse->name) : 'پرسنل')),

            WarehouseTransfer::TYPE_SCRAP
            => $voucher->toWarehouse?->name ? ('ضایعات: ' . $voucher->toWarehouse->name) : 'ضایعات',

            WarehouseTransfer::TYPE_SHOWROOM
            => $voucher->toWarehouse?->name ? ('شوروم: ' . $voucher->toWarehouse->name) : 'شوروم',

            WarehouseTransfer::TYPE_SALE
            => $customerName !== ''
                ? ('مشتری: ' . $customerName)
                : ($invoiceCustomer !== ''
                    ? ('مشتری: ' . $invoiceCustomer)
                    : ($beneficiary !== '' ? ('مقصد: ' . $beneficiary) : 'مشتری')),

            default
            => $voucher->toWarehouse?->name ?? ($beneficiary !== '' ? $beneficiary : '—'),
        };
    }

    private function outputStatusLabel(WarehouseTransfer $voucher): string
    {
        $status = (string) ($voucher->relatedInvoice?->status ?? '');
        if ($status === '') {
            return '—';
        }

        $labels = [
            'pending_warehouse_approval' => 'در انتظار تایید انبار',
            'collecting' => 'در حال جمع‌آوری',
            'checking_discrepancy' => 'در حال بررسی مغایرت',
            'packing' => 'در حال بسته‌بندی',
            'shipped' => 'ارسال شده',
            'not_shipped' => 'ارسال نشده',
            'draft' => 'پیش‌نویس',
            'finalized' => 'نهایی شده',
            'cancelled' => 'لغو شده',
        ];

        return $labels[$status] ?? $status;
    }

    private function humanReasonLabel(?string $type): string
    {
        $labels = $this->combinedReasonLabels() + WarehouseTransfer::typeOptions();

        return $labels[$type ?? ''] ?? ($type ?: '—');
    }

    private function directionOptions(): array
    {
        return [
            'outgoing' => 'خروجی',
            'incoming' => 'ورودی',
        ];
    }

    private function directionOfType(?string $type): string
    {
        return match ($type) {
            WarehouseTransfer::TYPE_CUSTOMER_RETURN => 'incoming',
            default => 'outgoing',
        };
    }

    private function applyVoucherFilters($query, array $filters): void
    {
        $query
            ->when($filters['voucher_no'] !== '', function ($q) use ($filters) {
                $voucherNo = $filters['voucher_no'];
                $q->where(function ($inner) use ($voucherNo) {
                    $inner->where('id', (int) $voucherNo)
                        ->orWhere('reference', 'like', "%{$voucherNo}%");
                });
            })
            ->when($filters['date_from'] !== '', fn($q) => $q->whereDate('transferred_at', '>=', $filters['date_from']))
            ->when($filters['date_to'] !== '', fn($q) => $q->whereDate('transferred_at', '<=', $filters['date_to']))
            ->when($filters['reason'] !== '', fn($q) => $q->where('voucher_type', $filters['reason']))
            ->when($filters['direction'] !== '', function ($q) use ($filters) {
                $target = $filters['direction'];
                $types = collect(array_keys($this->combinedReasonLabels()))
                    ->filter(fn($type) => $this->directionOfType($type) === $target)
                    ->values()
                    ->all();
                if (!empty($types)) {
                    $q->whereIn('voucher_type', $types);
                }
            })
            ->when($filters['user_q'] !== '', function ($q) use ($filters) {
                $term = $filters['user_q'];
                $q->whereHas('user', fn($u) => $u->withoutArchived()->where('name', 'like', "%{$term}%"));
            });
    }

    private function selectableWarehouses()
    {
        return Warehouse::query()
            ->with('parent')
            ->where('is_active', true)
            ->where(function ($query) {
                $query->where('type', '!=', 'personnel')
                    ->orWhereNotNull('parent_id');
            })
            ->orderByRaw('CASE WHEN parent_id IS NULL THEN 0 ELSE 1 END')
            ->orderBy('parent_id')
            ->orderBy('name')
            ->get();
    }

    private function syncGlobalProductStock(int $productId, int $delta = 0): void
    {
        WarehouseStockService::syncProductStockFromCentral($productId);
    }
}
