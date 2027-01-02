<?php

use App\Facades\Sms;
use App\Http\Controllers\OrgCommissionController;
use App\Http\Controllers\CommissionRateSettingsController;
use App\Http\Controllers\AccountStatementController;
use App\Http\Controllers\ActivityLogController;
use App\Http\Controllers\Admin\BugInvestigatorController;
use App\Http\Controllers\Admin\RoleController;
use App\Http\Controllers\Admin\UserPermissionController;
use App\Http\Controllers\ArchiveController;
use App\Http\Controllers\AssetDocumentController;
use App\Http\Controllers\AssetPersonnelController;
use App\Http\Controllers\AssetTrusteeController;
use App\Http\Controllers\CategoryController;
use App\Http\Controllers\ChequeController;
use App\Http\Controllers\CommercialCommissionController;
use App\Http\Controllers\CommercialInvoiceReassignmentController;
use App\Http\Controllers\CommissionDocumentController;
use App\Http\Controllers\CommissionSettlementController;
use App\Http\Controllers\CustomerApiController;
use App\Http\Controllers\CustomerController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\FinanceReportController;
use App\Http\Controllers\InventoryWebhookController;
use App\Http\Controllers\InvoiceController;
use App\Http\Controllers\InvoiceNoteController;
use App\Http\Controllers\InvoicePaymentController;
use App\Http\Controllers\ModelListController;
use App\Http\Controllers\NotificationController;
use App\Http\Controllers\PersonController;
use App\Http\Controllers\PersonAccountStatementController;
use App\Http\Controllers\PersonnelAccountLinkController;
use App\Http\Controllers\PreinvoiceApiController;
use App\Http\Controllers\PreinvoiceController;
use App\Http\Controllers\PriceChangeDocumentController;
use App\Http\Controllers\ProductController;
use App\Http\Controllers\ProductDeactivationDocumentController;
use App\Http\Controllers\ProductSalesStatusBulkController;
use App\Http\Controllers\ProductExportController;
use App\Http\Controllers\ProductPurchaseLedgerController;
use App\Http\Controllers\ProductSalesLedgerController;
use App\Http\Controllers\ProductSelectionExportController;
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\PurchaseController;
use App\Http\Controllers\PublicSellerBusinessCardController;
use App\Http\Controllers\SalesHavalehController;
use App\Http\Controllers\SalesReturnController;
use App\Http\Controllers\SalesReturnLookupController;
use App\Http\Controllers\SellerCommissionDocumentController;
use App\Http\Controllers\SellerBusinessCardController;
use App\Http\Controllers\ShippingMethodController;
use App\Http\Controllers\StockMovementController;
use App\Http\Controllers\StockMovementReportController;
use App\Http\Controllers\WarehouseDailySalesController;
use App\Http\Controllers\StocktakeController;
use App\Http\Controllers\SupplierController;
use App\Http\Controllers\UserController;
use App\Http\Controllers\VoucherController;
use App\Http\Controllers\VoucherSalesReturnController;
use App\Http\Controllers\WarehouseController;
use App\Http\Controllers\WarehouseInboundController;
use App\Http\Controllers\WarehouseReservationController;
use App\Http\Controllers\WarehouseReviewController;
use App\Http\Controllers\WarehouseShippingController;
use App\Http\Controllers\Portal\CustomerAuthController;
use App\Models\SalesReturnDocument;
use App\Services\Report\TelegramDailyReport;
use App\Services\Sync\InventoryProductsSyncService;
use Illuminate\Support\Facades\Route;

Route::get('/', fn() => redirect()->route('dashboard'));

Route::prefix('card/{card}')->name('seller-card.public.')->controller(PublicSellerBusinessCardController::class)->group(function () {
    Route::get('/', 'show')->whereUuid('card')->name('show');
    Route::get('/contact.vcf', 'contact')->whereUuid('card')->name('contact');
    Route::post('/request', 'store')
        ->whereUuid('card')
        ->middleware([\App\Http\Middleware\ProtectSalesCsrf::class, 'throttle:6,1,seller-card-request'])
        ->name('store');
});

Route::prefix('profile/business-card')->name('seller-card.')->middleware(['auth', \App\Http\Middleware\ProtectSalesCsrf::class])
    ->controller(SellerBusinessCardController::class)->group(function () {
        Route::get('/', 'show')->name('show');
        Route::post('/', 'save')->name('save');
        Route::get('/requests', 'inbox')->name('inbox');
        Route::get('/requests/{lead}', 'followup')->whereNumber('lead')->name('followup');
        Route::patch('/requests/{lead}', 'updateFollowup')->whereNumber('lead')->name('update-followup');
        Route::post('/requests/{lead}/person', 'registerPerson')->whereNumber('lead')->name('register-person');
    });

Route::get('/hall/unlock', [\App\Http\Controllers\Tracking\HallTrackingController::class, 'unlockForm'])->name('hall.unlock');
Route::post('/hall/unlock', [\App\Http\Controllers\Tracking\HallTrackingController::class, 'unlock'])
    ->middleware('throttle:5,1')->name('hall.unlock.submit');
Route::prefix('hall')->name('hall.')->middleware([\App\Http\Middleware\EnsureHallDisplayAccess::class, 'throttle:120,1'])->group(function () {
    Route::get('/', [\App\Http\Controllers\Tracking\HallTrackingController::class, 'show'])->name('show');
    Route::get('/data', [\App\Http\Controllers\Tracking\HallTrackingController::class, 'data'])->name('data');
    Route::get('/history', [\App\Http\Controllers\Tracking\HallTrackingController::class, 'history'])->name('history');
    Route::get('/correspondence', [\App\Http\Controllers\Tracking\HallCorrespondenceController::class, 'data'])->name('correspondence');
    Route::get('/correspondence/{letter}/history', [\App\Http\Controllers\Tracking\HallCorrespondenceController::class, 'history'])->whereNumber('letter')->name('correspondence.history');
});

Route::prefix('portal')->name('portal.')->group(function () {
    Route::middleware('guest:customer')->group(function () {
        Route::get('/login', [CustomerAuthController::class, 'create'])->name('login');
        Route::post('/login/password', [CustomerAuthController::class, 'passwordLogin'])->name('login.password');
        Route::post('/login', [CustomerAuthController::class, 'requestCode'])->middleware('throttle:3,1')->name('login.request');
        Route::get('/verify', [CustomerAuthController::class, 'verification'])->name('verify');
        Route::post('/verify', [CustomerAuthController::class, 'verify'])->name('verify.submit');
        Route::post('/resend', [CustomerAuthController::class, 'resend'])->name('resend');
    });
    Route::middleware('customer.active')->group(function () {
        Route::get('/', fn() => view('portal.dashboard'))->name('dashboard');
        Route::post('/logout', [CustomerAuthController::class, 'logout'])->name('logout');
    });
});

Route::get('/access-unassigned', fn() => response()->view('errors.access-unassigned'))
    ->middleware('auth')
    ->name('access.unassigned');

Route::get('/session/csrf-token', function () {
    return response()->json([
        'ok' => true,
        'csrf_token' => csrf_token(),
    ]);
})->middleware('auth')->name('session.csrf-token');

Route::middleware(['auth', \App\Http\Middleware\ProtectPersonnelCsrf::class])->prefix('commercial')->name('commercial.')->group(function () {
    Route::get('/followups', [\App\Http\Controllers\CustomerFollowupController::class,'index'])->name('followups.index');
    // Sales supervision is independently authorized inside the controller/service;
    // it must not inherit sell_any or financial document permissions.
    Route::controller(\App\Http\Controllers\SalesActivityController::class)->name('sales-activity.')->group(function () {
        Route::get('/sales-activity','index')->name('index');
        Route::get('/followups/calendar','personal')->name('personal');
        Route::get('/sales-activity/details','details')->name('details');
        Route::get('/sales-activity/reports/{report}','report')->whereNumber('report')->name('report');
        Route::post('/sales-activity/reports/{report}/review','review')->whereNumber('report')->middleware('throttle:30,1')->name('review');
        Route::patch('/sales-activity/reports/{report}','revise')->whereNumber('report')->middleware('throttle:30,1')->name('revise');
        Route::get('/sales-activity/tasks/{task}','task')->whereNumber('task')->name('task');
        Route::get('/sales-activity/schedule','scheduleForm')->name('schedule-form');
        Route::get('/sales-activity/customers','customers')->middleware('throttle:60,1')->name('customers');
        Route::post('/sales-activity/schedule','schedule')->middleware('throttle:30,1')->name('schedule');
    });
    Route::post('/my-customers/{customer}/interactions', [\App\Http\Controllers\CustomerFollowupController::class,'store'])->whereNumber('customer')->middleware('throttle:30,1')->name('customers.interactions.store');
    Route::patch('/my-customers/{customer}/followups/{followup}', [\App\Http\Controllers\CustomerFollowupController::class,'update'])->whereNumber(['customer','followup'])->middleware('throttle:30,1')->name('customers.followups.update');
 Route::prefix('sale-approvals')->name('sale-approvals.')->controller(\App\Http\Controllers\CustomerSaleApprovalController::class)->group(function () {
  Route::post('/lookup', 'lookup')->middleware('throttle:30,1,sale-lookup')->name('lookup');
  Route::post('/request', 'issue')->middleware('throttle:10,1,sale-request')->name('request');
  Route::post('/{approval}/verify', 'verify')->whereUuid('approval')->middleware('throttle:15,1,sale-verify')->name('verify');
 });
 Route::prefix('transfers')->name('transfers.')->controller(\App\Http\Controllers\CommercialTransferController::class)->group(function(){
  Route::get('/','index')->name('index');Route::get('/search','search')->name('search');Route::post('/','store')->name('store');
  Route::get('/{document}','show')->whereNumber('document')->name('show');Route::put('/{document}','update')->whereNumber('document')->name('update');
  Route::post('/{document}/register','register')->whereNumber('document')->name('register');Route::post('/{document}/cancel','cancel')->whereNumber('document')->name('cancel');Route::delete('/{document}','destroy')->whereNumber('document')->name('destroy');
 });

 Route::get('/my-customers', [\App\Http\Controllers\CommercialCustomerWorkspaceController::class,'index'])->name('customers.index');
 Route::get('/my-customers/{customer}', [\App\Http\Controllers\CommercialCustomerWorkspaceController::class,'show'])->whereNumber('customer')->name('customers.show');
 Route::get('/my-customers/{customer}/documents/{kind}/{document}', [\App\Http\Controllers\CommercialCustomerWorkspaceController::class,'document'])->whereNumber(['customer','document'])->whereIn('kind',['invoice','preinvoice','return'])->name('customers.document');
 Route::get('/my-customers/{customer}/documents/{kind}/{document}/{action}', [\App\Http\Controllers\CommercialCustomerWorkspaceController::class,'fullDocument'])->whereNumber(['customer','document'])->whereIn('kind',['invoice','preinvoice','return'])->whereIn('action',['view','print'])->name('customers.document.full');
 Route::get('/customer-transfers', [\App\Http\Controllers\CommercialCustomerController::class,'transfers'])->name('customers.transfers');
 Route::post('/customer-transfers/{customer}', [\App\Http\Controllers\CommercialCustomerController::class,'transfer'])->whereNumber('customer')->name('customers.transfer');
});

Route::middleware(['auth', 'route.permission'])->group(function () {

    Route::prefix('commercial/invoice-reassignments')->name('commercial.invoice-reassignments.')->group(function () {
        Route::get('/', [CommercialInvoiceReassignmentController::class, 'index'])->name('index');
        Route::get('/search', [CommercialInvoiceReassignmentController::class, 'search'])->name('search');
        Route::post('/preview', [CommercialInvoiceReassignmentController::class, 'preview'])->name('preview');
        Route::post('/', [CommercialInvoiceReassignmentController::class, 'store'])->name('store');
    });

    // Legacy automation endpoints remain registered for audit/history safety,
    // but are centrally retired before any controller action can run.
    Route::prefix('commercial/commissions')->name('commercial.commissions.')->middleware('retired.commission.automation')->group(function () {
        Route::get('/', [CommercialCommissionController::class, 'index'])->name('index');
        Route::get('/tree', [CommercialCommissionController::class, 'tree'])->name('tree');
        Route::post('/rates', [CommercialCommissionController::class, 'storeRate'])->name('rates.store');
        Route::delete('/rates', [CommercialCommissionController::class, 'removeRate'])->name('rates.destroy');
        Route::get('/rates/history', [CommercialCommissionController::class, 'rateHistory'])->name('rates.history');
        Route::post('/campaigns', [CommercialCommissionController::class, 'storeCampaign'])->name('campaigns.store');
        Route::put('/campaigns/{campaign}', [CommercialCommissionController::class, 'updateCampaign'])->name('campaigns.update');
        Route::delete('/campaigns/{campaign}', [CommercialCommissionController::class, 'archiveCampaign'])->name('campaigns.destroy');
        Route::put('/settings', [CommercialCommissionController::class, 'updateSetting'])->name('settings.update');
        Route::put('/settings/features', [CommercialCommissionController::class, 'updateFeatureSettings'])->name('settings.features.update');
        Route::post('/periods', [CommercialCommissionController::class, 'createPeriod'])->name('periods.store');
        Route::post('/periods/{period}/recalculate', [CommercialCommissionController::class, 'recalculate'])->name('periods.recalculate');
        Route::put('/periods/{period}/targets/{seller}', [CommercialCommissionController::class, 'updateTarget'])->name('targets.update');
        Route::post('/periods/{period}/targets/copy-previous', [CommercialCommissionController::class, 'copyPreviousTargets'])->name('targets.copy-previous');
        Route::post('/periods/{period}/review', [CommissionSettlementController::class, 'startReview'])->name('periods.review');
        Route::post('/periods/{period}/close', [CommissionSettlementController::class, 'closePeriod'])->name('periods.close');
        Route::post('/periods/{period}/paid', [CommissionSettlementController::class, 'markPaid'])->name('periods.paid');
        Route::get('/periods/{period}/sellers/{seller}', [CommercialCommissionController::class, 'sellerDetails'])->name('sellers.show');
        Route::get('/periods/{period}/sellers/{seller}/invoices/{invoice}', [CommercialCommissionController::class, 'sellerInvoiceDetails'])->name('sellers.invoices.show');
        Route::post('/documents', [CommissionDocumentController::class, 'store'])->name('documents.store');
        Route::get('/documents/{document}', [CommissionDocumentController::class, 'show'])->name('documents.show');
        Route::put('/documents/{document}', [CommissionDocumentController::class, 'update'])->name('documents.update');
        Route::get('/documents/{document}/invoice-search', [CommissionDocumentController::class, 'search'])->name('documents.invoice-search');
        Route::post('/documents/{document}/invoices', [CommissionDocumentController::class, 'addInvoice'])->name('documents.invoices.store');
        Route::post('/documents/{document}/refresh-candidates', [CommissionDocumentController::class, 'refreshCandidates'])->name('documents.refresh-candidates');
        Route::post('/documents/{document}/refresh-calculations', [CommissionDocumentController::class, 'refreshCalculations'])->name('documents.refresh-calculations');
        Route::post('/documents/{document}/items/{item}/approve', [CommissionDocumentController::class, 'approve'])->name('documents.items.approve');
        Route::post('/documents/{document}/items/{item}/reject', [CommissionDocumentController::class, 'reject'])->name('documents.items.reject');
        Route::post('/documents/{document}/items/{item}/remove', [CommissionDocumentController::class, 'remove'])->name('documents.items.remove');
        Route::post('/documents/{document}/corrections/{correction}/approve', [CommissionDocumentController::class, 'approveCorrection'])->name('documents.corrections.approve');
        Route::post('/documents/{document}/corrections/{correction}/reject', [CommissionDocumentController::class, 'rejectCorrection'])->name('documents.corrections.reject');
        Route::get('/documents/{document}/items/{item}/breakdown', [CommissionDocumentController::class, 'breakdown'])->name('documents.items.breakdown');
        Route::get('/documents/{document}/print', [CommissionDocumentController::class, 'print'])->name('documents.print');
        Route::post('/documents/{document}/finalize', [CommissionDocumentController::class, 'finalize'])->name('documents.finalize');
        Route::post('/adjustments', [CommissionSettlementController::class, 'storeAdjustment'])->name('adjustments.store');
        Route::post('/documents/{document}/adjustments/{adjustment}/approve', [CommissionSettlementController::class, 'approveAdjustment'])->name('documents.adjustments.approve');
        Route::post('/documents/{document}/adjustments/{adjustment}/reject', [CommissionSettlementController::class, 'rejectAdjustment'])->name('documents.adjustments.reject');
        Route::get('/settlements/{settlement}', [CommissionSettlementController::class, 'show'])->name('settlements.show');
        Route::get('/settlements/{settlement}/print', [CommissionSettlementController::class, 'print'])->name('settlements.print');
        Route::post('/settlements/{settlement}/payments', [CommissionSettlementController::class, 'recordPayment'])->name('settlements.payments.store');
        Route::post('/settlements/{settlement}/payments/{payment}/void', [CommissionSettlementController::class, 'voidPayment'])->name('settlements.payments.void');
    });

    Route::get('/locations/provinces', [PreinvoiceApiController::class, 'provinces'])->name('locations.provinces.index');
    Route::get('/locations/provinces/{province}/cities', [PreinvoiceApiController::class, 'cities'])->name('locations.provinces.cities');

    // Dashboard + profile
    Route::get('/dashboard', [DashboardController::class, 'index'])->name('dashboard');
    Route::put('/dashboard/preferences', [\App\Http\Controllers\DashboardPreferenceController::class, 'update'])
        ->middleware('throttle:30,1')->name('dashboard.preferences.update');
    Route::get('/dashboard/monthly-report', [DashboardController::class, 'monthlyReport'])->name('dashboard.monthly-report');
    Route::get('/global-search', [DashboardController::class, 'globalSearch'])->name('global-search');
    Route::get('/profile', [ProfileController::class, 'edit'])->name('profile.edit');
    Route::patch('/profile', [ProfileController::class, 'update'])->middleware(\App\Http\Middleware\ProtectPersonnelCsrf::class)->name('profile.update');

    // Products + categories
    Route::get('/products', [ProductController::class, 'index'])->name('products.index');
    Route::get('/products/data', [ProductController::class, 'data'])->name('products.data');
    Route::prefix('yuan')->name('products.yuan.')->group(function () {
        Route::get('/unlock', [\App\Http\Controllers\YuanDashboardUnlockController::class, 'show'])
            ->name('unlock');

        Route::post('/unlock', [\App\Http\Controllers\YuanDashboardUnlockController::class, 'unlock'])
            ->middleware('throttle:5,1')
            ->name('unlock.submit');

        Route::middleware(\App\Http\Middleware\EnsureYuanDashboardAccess::class)
            ->group(function () {
                Route::get('/', [\App\Http\Controllers\YuanDashboardController::class, 'index'])
                    ->name('index');

                Route::get('/data', [\App\Http\Controllers\YuanDashboardController::class, 'data'])
                    ->name('data');

                Route::get('/{product}/history', [\App\Http\Controllers\YuanDashboardController::class, 'history'])
                    ->whereNumber('product')
                    ->name('history');

                Route::post('/rate', [\App\Http\Controllers\YuanDashboardController::class, 'fetchRate'])
                    ->middleware('permission:products.price_changes.apply')
                    ->name('rate');

                Route::post('/preview', [\App\Http\Controllers\YuanDashboardController::class, 'preview'])
                    ->middleware('permission:products.price_changes.apply')
                    ->name('preview');

                Route::post('/apply', [\App\Http\Controllers\YuanDashboardController::class, 'apply'])
                    ->middleware('permission:products.price_changes.apply')
                    ->name('apply');
            });
    });
    Route::post('/products/selected-export', ProductSelectionExportController::class)
        ->middleware('route.permission:products.export')->name('products.selected-export');
    Route::post('/products/selected-stock-print', [\App\Http\Controllers\ProductSelectedStockExportController::class, 'printPreview'])
        ->middleware('route.permission:products.export')->name('products.selected-stock-print');
    Route::post('/products/selected-stock-export/start', [\App\Http\Controllers\ProductSelectedStockExportController::class, 'start'])
        ->middleware('route.permission:products.export')->name('products.selected-stock-export.start');
    Route::post('/products/selected-stock-export/batch', [\App\Http\Controllers\ProductSelectedStockExportController::class, 'batch'])
        ->middleware('route.permission:products.export')->name('products.selected-stock-export.batch');
    Route::get('/products/create', [ProductController::class, 'create'])->name('products.create');
    Route::post('/products', [ProductController::class, 'store'])->name('products.store');
    Route::prefix('products/price-changes')->name('products.price-changes.')->group(function () {
        Route::get('/', [PriceChangeDocumentController::class, 'index'])->name('index');
        Route::get('/create', [PriceChangeDocumentController::class, 'create'])->name('create');
        Route::get('/categories/root', [PriceChangeDocumentController::class, 'rootCategories'])->name('categories.root');
        Route::get('/categories/{category}/children', [PriceChangeDocumentController::class, 'categoryChildren'])->whereNumber('category')->name('categories.children');
        Route::get('/products/search', [PriceChangeDocumentController::class, 'productSearch'])->name('products.search');
        Route::get('/products/{product}/variants', [PriceChangeDocumentController::class, 'productVariants'])->whereNumber('product')->name('products.variants');
        Route::post('/scope-summary', [PriceChangeDocumentController::class, 'scopeSummary'])->name('scope-summary');
        Route::post('/preview', [PriceChangeDocumentController::class, 'preview'])->name('preview');
        Route::post('/', [PriceChangeDocumentController::class, 'store'])->name('store');
        Route::get('/{document}', [PriceChangeDocumentController::class, 'show'])->name('show');
        Route::post('/{document}/apply', [PriceChangeDocumentController::class, 'apply'])->name('apply');
        Route::post('/{document}/cancel', [PriceChangeDocumentController::class, 'cancel'])->name('cancel');
    });

    Route::get('/products/{product}/bundle-components', [ProductController::class, 'bundleComponents'])->whereNumber('product')->name('products.bundle-components');
    Route::get('/products/{product}/variants', [ProductController::class, 'variants'])->whereNumber('product')->name('products.variants');
    Route::get('/products/{product}/edit', [ProductController::class, 'edit'])->whereNumber('product')->name('products.edit');
    Route::match(['put', 'patch'], '/products/{product}', [ProductController::class, 'update'])
        ->whereNumber('product')
        ->name('products.update');
    // Physical package stock conversions reuse standard Inventory products and stock services.
    Route::get('/products/bundle/components/search', [\App\Http\Controllers\ProductBundleController::class, 'search'])
        ->name('products.bundle.search')->middleware('throttle:60,1');
    Route::post('/products/{product}/bundle/recipe', [\App\Http\Controllers\ProductBundleController::class, 'recipe'])
        ->whereNumber('product')->name('products.bundle.recipe');
    Route::post('/products/{product}/bundle/mode', [\App\Http\Controllers\ProductBundleController::class, 'mode'])
        ->whereNumber('product')->name('products.bundle.mode');
    Route::post('/products/{product}/bundle/site-publication', [\App\Http\Controllers\ProductBundleController::class, 'sitePublication'])
        ->whereNumber('product')->name('products.bundle.site-publication');
    Route::post('/products/{product}/bundle/pricing', [\App\Http\Controllers\ProductBundleController::class, 'pricing'])
        ->whereNumber('product')->name('products.bundle.pricing');
    Route::get('/products/{product}/bundle/release-preview', [\App\Http\Controllers\ProductBundleController::class, 'releasePreview'])
        ->whereNumber('product')->name('products.bundle.release-preview');
    Route::post('/products/{product}/bundle/release', [\App\Http\Controllers\ProductBundleController::class, 'release'])
        ->whereNumber('product')->name('products.bundle.release');
    Route::post('/products/{product}/bundle/sale', [\App\Http\Controllers\ProductBundleController::class, 'sale'])
        ->whereNumber('product')->name('products.bundle.sale');
    Route::post('/products/{product}/bundle/archive', [\App\Http\Controllers\ProductBundleController::class, 'archive'])
        ->whereNumber('product')->name('products.bundle.archive');
    Route::post('/products/{product}/bundle/policy', [\App\Http\Controllers\ProductBundleController::class, 'policy'])
        ->whereNumber('product')->name('products.bundle.policy');
    Route::post('/products/{product}/bundle/assemble', [\App\Http\Controllers\ProductBundleController::class, 'assemble'])
        ->whereNumber('product')->name('products.bundle.assemble');
    Route::post('/products/{product}/bundle/disassemble', [\App\Http\Controllers\ProductBundleController::class, 'disassemble'])
        ->whereNumber('product')->name('products.bundle.disassemble');
    Route::get('/products/{product}/warehouse-stock', [ProductController::class, 'warehouseStock'])->whereNumber('product')->name('products.warehouse-stock');
    Route::get('/products/{product}/image', [ProductController::class, 'image'])->whereNumber('product')->name('products.image');
    Route::delete('/products/{product}', [ProductController::class, 'destroy'])->whereNumber('product')->name('products.destroy');
    Route::get('/products/{product}/sales-ledger', [ProductSalesLedgerController::class, 'index'])->whereNumber('product')->name('products.sales-ledger');
    Route::get('/products/{product}/purchase-ledger', [ProductPurchaseLedgerController::class, 'purchaseLedger'])->whereNumber('product')->name('products.purchase-ledger');
    Route::get('/products/{product}/stock-ledger', [\App\Http\Controllers\ProductStockLedgerController::class, 'index'])->whereNumber('product')->name('products.stock-ledger');
    Route::resource('categories', CategoryController::class)->except(['show', 'destroy']);
    Route::delete('/categories/{category}', [CategoryController::class, 'destroy'])->name('categories.destroy');
    Route::post('/categories/fix-codes', [CategoryController::class, 'fixCodes'])->name('categories.fixCodes');

    Route::get('/products/pricelist', [ProductController::class, 'priceList'])->name('products.pricelist');

    Route::prefix('admin/product-exports')->name('admin.product-exports.')->group(function () {
        Route::get('/', [\App\Http\Controllers\ProductExportBuilderController::class, 'index'])->name('index');
        Route::get('/builder/products', [\App\Http\Controllers\ProductExportBuilderController::class, 'products'])->name('builder.products');
        Route::get('/builder/selection-batch', [\App\Http\Controllers\ProductExportBuilderController::class, 'selectionBatch'])->name('builder.selection-batch');
        Route::post('/builder/print', [\App\Http\Controllers\ProductExportBuilderController::class, 'print'])->name('builder.print');
        Route::post('/builder/preview', [\App\Http\Controllers\ProductExportBuilderController::class, 'preview'])->name('builder.preview');
        Route::get('/data', [ProductExportController::class, 'filter'])->name('data');
        Route::get('/print', [ProductExportController::class, 'print'])->name('print');
        Route::get('/download', [ProductExportController::class, 'download'])->name('download');
        Route::get('/model-lists', [ProductExportController::class, 'modelLists'])->name('model-lists');
        Route::get('/products/search', [ProductExportController::class, 'searchProducts'])->name('products.search');
        Route::get('/products/{product}/image', [ProductController::class, 'image'])->whereNumber('product')->name('products.image');
        Route::get('/categories/{category}/children', [ProductExportController::class, 'children'])->whereNumber('category')->name('categories.children');
        Route::get('/export', [ProductExportController::class, 'export'])->name('export');
    });

    Route::post('/products/sync-crm', [ProductController::class, 'syncCrm'])->name('products.sync.crm');
    Route::get('/product-deactivation-documents', [ProductDeactivationDocumentController::class, 'index'])->name('product-deactivation-documents.index');
    Route::get('/product-deactivation-documents/create', [ProductDeactivationDocumentController::class, 'create'])->name('product-deactivation-documents.create');
    Route::get('/product-deactivation-documents/search/products', [ProductDeactivationDocumentController::class, 'searchProducts'])->name('product-deactivation-documents.products.search');
    Route::get('/product-deactivation-documents/products/{product}/variants', [ProductDeactivationDocumentController::class, 'variants'])->name('product-deactivation-documents.products.variants');
    Route::get('/product-deactivation-documents/bulk/create', [ProductSalesStatusBulkController::class, 'create'])->name('product-deactivation-documents.bulk.create');
    Route::get('/product-deactivation-documents/bulk/categories/{category}/children', [ProductSalesStatusBulkController::class, 'children'])->name('product-deactivation-documents.bulk.categories.children');
    Route::post('/product-deactivation-documents/bulk/preview', [ProductSalesStatusBulkController::class, 'preview'])->name('product-deactivation-documents.bulk.preview');
    Route::post('/product-deactivation-documents/bulk', [ProductSalesStatusBulkController::class, 'store'])->name('product-deactivation-documents.bulk.store');
    Route::post('/product-deactivation-documents', [ProductDeactivationDocumentController::class, 'store'])->name('product-deactivation-documents.store');
    Route::get('/product-deactivation-documents/{productDeactivationDocument}', [ProductDeactivationDocumentController::class, 'show'])->name('product-deactivation-documents.show');

    // Model Lists
    Route::get('/model-lists', [ModelListController::class, 'index'])->name('model-lists.index');
    Route::post('/model-lists', [ModelListController::class, 'store'])->name('model-lists.store');
    Route::put('/model-lists/{modelList}', [ModelListController::class, 'update'])->name('model-lists.update');
    Route::delete('/model-lists/{modelList}', [ModelListController::class, 'destroy'])->name('model-lists.destroy');

    Route::post('/model-lists/assign-codes', [ModelListController::class, 'assignCodes'])->name('model-lists.assign-codes');
    Route::post('/model-lists/import-from-products', [ModelListController::class, 'importFromProducts'])->name('model-lists.import-from-products');
    Route::post('/model-lists/import-phone-catalog', [ModelListController::class, 'importPhoneCatalog'])->name('model-lists.import-phone-catalog');
    Route::post('/model-lists/quick-store', [ModelListController::class, 'quickStore'])->name('model-lists.quick-store');

    // Shipping methods
    Route::get('/shipping-methods', [ShippingMethodController::class, 'index'])->name('shipping-methods.index');
    Route::post('/shipping-methods', [ShippingMethodController::class, 'store'])->name('shipping-methods.store');
    Route::put('/shipping-methods/{shippingMethod}', [ShippingMethodController::class, 'update'])->name('shipping-methods.update');
    Route::delete('/shipping-methods/{shippingMethod}', [ShippingMethodController::class, 'destroy'])->name('shipping-methods.destroy');

    // Quick category store
    Route::post('/categories/quick-store', [CategoryController::class, 'quickStore'])->name('categories.quickStore');

    Route::get('/inventory-webhooks', [InventoryWebhookController::class, 'index'])->name('inventory-webhooks.index');
    Route::put('/inventory-webhooks', [InventoryWebhookController::class, 'update'])->name('inventory-webhooks.update');

    // Stock movements
    Route::get('/products/{product}/movements/create', [StockMovementController::class, 'create'])->whereNumber('product')->name('movements.create');
    Route::post('/products/{product}/movements', [StockMovementController::class, 'store'])->whereNumber('product')->name('movements.store');
    Route::get('/movements', [StockMovementReportController::class, 'index'])->name('movements.index');

    Route::get('/sales-returns', fn() => redirect()->route('vouchers.return-from-sale.index'))->name('sales-returns.index');
    Route::get('/sales-returns/create', fn() => redirect()->route('vouchers.return-from-sale.create'))->name('sales-returns.create');
    Route::post('/sales-returns', [SalesReturnController::class, 'store'])->name('sales-returns.store');
    Route::get('/sales-returns/export/excel', [SalesReturnController::class, 'exportExcel'])->name('sales-returns.export.excel');
    Route::get('/sales-returns/export/pdf', [SalesReturnController::class, 'exportPdf'])->name('sales-returns.export.pdf');
    Route::get('/sales-returns/print', [SalesReturnController::class, 'printReport'])->name('sales-returns.print-report');
    Route::get('/sales-returns/customers/search', [SalesReturnLookupController::class, 'customers'])->name('sales-returns.customers.search');
    Route::get('/sales-returns/customers/{customer}/invoices', [SalesReturnLookupController::class, 'customerInvoices'])->whereNumber('customer')->name('sales-returns.customers.invoices');
    Route::get('/sales-returns/invoices/{invoice}/items', [SalesReturnLookupController::class, 'invoiceItems'])->whereNumber('invoice')->name('sales-returns.invoices.items');
    Route::get('/sales-returns/products/search', [SalesReturnLookupController::class, 'products'])->name('sales-returns.products.search');
    Route::get('/sales-returns/products/{product}/variants', [SalesReturnLookupController::class, 'variants'])->whereNumber('product')->name('sales-returns.products.variants');
    Route::post('/sales-returns/preview', [SalesReturnLookupController::class, 'preview'])->name('sales-returns.preview');
    Route::get('/sales-returns/{document}', fn(SalesReturnDocument $document) => redirect()->route('vouchers.return-from-sale.show', $document))->whereNumber('document')->name('sales-returns.show');
    Route::get('/sales-returns/{document}/edit', fn(SalesReturnDocument $document) => redirect()->route('vouchers.return-from-sale.edit', $document))->whereNumber('document')->name('sales-returns.edit');
    Route::patch('/sales-returns/{document}', [SalesReturnController::class, 'update'])->whereNumber('document')->name('sales-returns.update');
    Route::post('/sales-returns/{document}/apply', [SalesReturnController::class, 'apply'])->whereNumber('document')->name('sales-returns.apply');
    Route::post('/sales-returns/{document}/cancel', [SalesReturnController::class, 'cancel'])->whereNumber('document')->name('sales-returns.cancel');
    Route::get('/sales-returns/{document}/print', [SalesReturnController::class, 'print'])->whereNumber('document')->name('sales-returns.print');
    Route::get('/sales-returns/{document}/pdf', [SalesReturnController::class, 'pdf'])->whereNumber('document')->name('sales-returns.pdf');

    // Vouchers
    Route::get('/vouchers', [VoucherController::class, 'hub'])->name('vouchers.index');

    Route::get('/vouchers/sales', [InvoiceController::class, 'salesVouchers'])->name('vouchers.sales.index');
    Route::get('/vouchers/sales/queue', [InvoiceController::class, 'salesQueue'])->name('vouchers.sales.queue');
    Route::get('/vouchers/sales/queue/data', [InvoiceController::class, 'salesQueueData'])->name('vouchers.sales.queue.data');
    Route::get('/vouchers/sales/queue/{uuid}/collect', [InvoiceController::class, 'collectionWorkspace'])->name('vouchers.sales.queue.collect');
    Route::get('/vouchers/sales/queue/{uuid}/pick-sheet', [InvoiceController::class, 'print'])->name('vouchers.sales.queue.pick-sheet');
    Route::get('/vouchers/sales/shipped', [InvoiceController::class, 'salesShipped'])->name('vouchers.sales.shipped');
    Route::get('/warehouse/shipping', [WarehouseShippingController::class, 'index'])->name('warehouse.shipping.index');
    Route::get('/warehouse/shipping/incoming', [WarehouseShippingController::class, 'incoming'])->name('warehouse.shipping.incoming');
    Route::get('/warehouse/shipping/{invoice:uuid}/inspect', [WarehouseShippingController::class, 'inspect'])->name('warehouse.shipping.inspect');
    Route::get('/warehouse/shipping/{invoice:uuid}/receipt', [WarehouseShippingController::class, 'receipt'])->name('warehouse.shipping.receipt');
    Route::get('/warehouse/shipping/{invoice:uuid}/sheet', [WarehouseShippingController::class, 'sheet'])->name('warehouse.shipping.sheet');
    Route::get('/warehouse/shipping/{invoice:uuid}/customer-print', [WarehouseShippingController::class, 'customerPrint'])->name('warehouse.shipping.customer-print');
    Route::post('/warehouse/shipping/{invoice:uuid}/ship', [WarehouseShippingController::class, 'ship'])->name('warehouse.shipping.ship');
    Route::post('/warehouse/shipping/{uuid}/return', [WarehouseShippingController::class, 'returnToCollection'])->name('warehouse.shipping.return');
    Route::post('/warehouse/shipping/{uuid}/review', [WarehouseShippingController::class, 'referToFinance'])->name('warehouse.shipping.review');
    Route::controller(\App\Http\Controllers\SaleDiscrepancyController::class)->group(function () {
        Route::get('/vouchers/sales/queue/{uuid}/discrepancy', 'create')->name('vouchers.sales.queue.discrepancy');
        Route::post('/vouchers/sales/queue/{uuid}/prepare', 'prepare')->name('vouchers.sales.queue.prepare');
        Route::post('/vouchers/sales/queue/{uuid}/discrepancy', 'store')->name('vouchers.sales.queue.report');
        Route::get('/finance/invoices/{uuid}/discrepancy', 'review')->name('finance.invoices.discrepancy');
        Route::post('/finance/invoices/{uuid}/discrepancy', 'decide')->name('finance.invoices.decide');
    });
    Route::prefix('warehouse/inbound-queue')->name('warehouse.inbound.')->group(function () {
        Route::get('/', [WarehouseInboundController::class, 'index'])->name('index');
        Route::get('/{receipt}', [WarehouseInboundController::class, 'show'])->whereNumber('receipt')->name('show');
        Route::post('/{receipt}/receive', [WarehouseInboundController::class, 'receive'])->whereNumber('receipt')->name('receive');
    });
    Route::post('/vouchers/sales/queue/{uuid}/receive', [InvoiceController::class, 'receiveSalesQueueInvoice'])->name('vouchers.sales.queue.receive');
    Route::post('/vouchers/sales/queue/{uuid}/start-collection', [InvoiceController::class, 'startSalesQueueCollection'])->name('vouchers.sales.queue.start-collection');
    Route::post('/vouchers/sales/queue/{uuid}/complete-collection', [InvoiceController::class, 'completeSalesQueueCollection'])->name('vouchers.sales.queue.complete-collection');
    Route::put('/vouchers/sales/queue/{uuid}/items', [InvoiceController::class, 'updateSalesQueueItems'])->name('vouchers.sales.queue.items');
    Route::get('/vouchers/sales/products/categories', [InvoiceController::class, 'salesProductCategories'])->name('vouchers.sales.products.categories');
    Route::get('/vouchers/sales/products/by-category', [InvoiceController::class, 'salesProductsByCategory'])->name('vouchers.sales.products.by-category');
    Route::get('/vouchers/sales/products/{product}/variants', [InvoiceController::class, 'salesProductVariants'])->name('vouchers.sales.products.variants');
    Route::get('/vouchers/sales/{uuid}/collection-edit', [InvoiceController::class, 'salesVoucherEdit'])->name('vouchers.sales.collection.edit');
    Route::patch('/vouchers/sales/{uuid}/collection-update', [InvoiceController::class, 'salesVoucherUpdate'])->name('vouchers.sales.collection.update');
    Route::get('/vouchers/sales/{uuid}', [InvoiceController::class, 'salesVoucherEdit'])->name('vouchers.sales.edit');
    Route::get('/vouchers/sales/{uuid}/view', [InvoiceController::class, 'salesVoucherShow'])->name('vouchers.sales.show');
    Route::get('/vouchers/sales/{uuid}/history', [InvoiceController::class, 'salesVoucherHistory'])->name('vouchers.sales.history');
    Route::put('/vouchers/sales/{uuid}', [InvoiceController::class, 'salesVoucherUpdate'])->name('vouchers.sales.update');
    Route::post('/vouchers/sales/{uuid}/status', [InvoiceController::class, 'updateStatus'])->name('vouchers.sales.status');
    Route::get('/vouchers/sales/{uuid}/print', [InvoiceController::class, 'print'])->name('vouchers.sales.print');
    Route::post('/finance/invoices/{uuid}/reapprove', [InvoiceController::class, 'financeReapproveInvoice'])->name('finance.invoices.reapprove');
    Route::get('/finance/registered-cheques', fn () => redirect()->route('finance.reports.receipts'))->name('finance.cheques.registered');

    Route::view('/finance/operations', 'finance.operations.index')->name('finance.operations.index');

    Route::prefix('finance/operations-overview')->name('finance.oversight.')
        ->controller(\App\Http\Controllers\OperationsOverviewController::class)->group(function () {
            Route::get('/', 'index')->name('index');
            Route::get('/purchases', 'report')->name('purchases');
            Route::get('/shipping', 'report')->name('shipping');
            Route::get('/returns', 'report')->name('returns');
            Route::get('/suppliers', 'report')->name('suppliers');
        });

    Route::prefix('finance/reports')
        ->name('finance.reports.')
        ->group(function () {
            Route::get('/seller-returns', [\App\Http\Controllers\SellerReturnsReportController::class, 'index'])->name('seller-returns');
            Route::get('/seller-returns/export', [\App\Http\Controllers\SellerReturnsReportController::class, 'export'])->name('seller-returns.export');
            Route::get('/invoice-flow', [\App\Http\Controllers\InvoiceFlowReportController::class, 'index'])->name('invoice-flow');
            Route::get('/invoice-flow/detail', [\App\Http\Controllers\InvoiceFlowReportController::class, 'detail'])->name('invoice-flow.detail');
            Route::get('/invoice-flow/export', [\App\Http\Controllers\InvoiceFlowReportController::class, 'export'])->name('invoice-flow.export');
            Route::get('/payment-calculator', [\App\Http\Controllers\FinancePaymentCalculatorController::class, 'index'])->name('payment-calculator.index');
            Route::post('/payment-calculator/calculate', [\App\Http\Controllers\FinancePaymentCalculatorController::class, 'calculate'])->middleware('throttle:60,1')->name('payment-calculator.calculate');
            Route::post('/payment-calculator/print', [\App\Http\Controllers\FinancePaymentCalculatorController::class, 'printReport'])->middleware('throttle:20,1')->name('payment-calculator.print');
            Route::get('/top-products', [\App\Http\Controllers\TopProductsReportController::class, 'index'])->name('top-products');
            Route::get('/top-products/detail', [\App\Http\Controllers\TopProductsReportController::class, 'detail'])->name('top-products.detail');
            Route::get('/top-products/export', [\App\Http\Controllers\TopProductsReportController::class, 'export'])->name('top-products.export');
            Route::get('/top-products/image/{product}', [\App\Http\Controllers\ProductController::class, 'image'])->name('top-products.image');
            Route::get('/', [FinanceReportController::class, 'index'])->name('index');
            Route::get('/receipts', [\App\Http\Controllers\PaymentReportController::class, 'index'])->name('receipts');
            Route::get('/receipts/detail', [\App\Http\Controllers\PaymentReportController::class, 'detail'])->name('receipts.detail');
            Route::get('/receipts/export', [\App\Http\Controllers\PaymentReportController::class, 'export'])->name('receipts.export');
            Route::get('/sales-visitors', [FinanceReportController::class, 'salesVisitors'])->name('sales-visitors');
            Route::post('/sales-visitors/commission-batches', [FinanceReportController::class, 'storeCommissionBatch'])->name('sales-visitors.commission-batches.store');
            Route::get('/sales-visitors/commission-batches/{batch}', [FinanceReportController::class, 'showCommissionBatch'])->name('sales-visitors.commission-batches.show');
            Route::get('/sales-visitors/commission-batches/{batch}/export', [FinanceReportController::class, 'exportCommissionBatch'])->name('sales-visitors.commission-batches.export');
            Route::get('/sales-visitors/commission-batches/{batch}/print', [FinanceReportController::class, 'printCommissionBatch'])->name('sales-visitors.commission-batches.print');
        });

    Route::prefix('finance/reports/seller-commission-documents')->name('finance.seller-sales.')->middleware(['auth', 'page.access:finance.seller_sales_documents'])->group(function () {
        Route::get('/', [SellerCommissionDocumentController::class, 'index'])->name('index');
        Route::get('/create', [SellerCommissionDocumentController::class, 'create'])->name('create');
        Route::get('/available-invoices', [SellerCommissionDocumentController::class, 'availableInvoices'])->name('available-invoices');
        Route::get('/lookup-invoice', [SellerCommissionDocumentController::class, 'lookupInvoice'])->name('lookup-invoice');
        Route::post('/', [SellerCommissionDocumentController::class, 'store'])->name('store');
        Route::get('/{document}', [SellerCommissionDocumentController::class, 'show'])->name('show');
        Route::get('/{document}/edit', [SellerCommissionDocumentController::class, 'edit'])->name('edit');
        Route::put('/{document}', [SellerCommissionDocumentController::class, 'update'])->name('update');
        Route::delete('/{document}', [SellerCommissionDocumentController::class, 'destroy'])->name('destroy');
        Route::get('/{document}/print', [SellerCommissionDocumentController::class, 'print'])->name('print');
        Route::post('/{document}/adjustments', [SellerCommissionDocumentController::class, 'storeAdjustment'])->name('adjustments.store');
        Route::delete('/{document}/adjustments/{adjustment}', [SellerCommissionDocumentController::class, 'destroyAdjustment'])->name('adjustments.destroy');
        Route::put('/{document}/bonus', [SellerCommissionDocumentController::class, 'setBonus'])->name('bonus');
        Route::post('/{document}/confirm', [SellerCommissionDocumentController::class, 'confirm'])->name('confirm');
        Route::post('/{document}/finalize', [SellerCommissionDocumentController::class, 'finalize'])->name('finalize');
        Route::post('/{document}/recalculate', [SellerCommissionDocumentController::class, 'recalculate'])->name('recalculate');
    });

    Route::prefix('finance/reports/commission-rates')->name('finance.commission-rates.')->middleware(['auth', 'page.access:finance.seller_sales_documents'])->group(function () {
        Route::get('/', [CommissionRateSettingsController::class, 'index'])->name('index');
        Route::get('/tree', [CommissionRateSettingsController::class, 'tree'])->name('tree');
        Route::post('/rates', [CommissionRateSettingsController::class, 'storeRate'])->name('rates.store');
        Route::delete('/rates', [CommissionRateSettingsController::class, 'removeRate'])->name('rates.destroy');
        Route::get('/rates/history', [CommissionRateSettingsController::class, 'rateHistory'])->name('rates.history');
    });

    Route::prefix('finance/reports/org-commission')->name('finance.org-commission.')->middleware(['auth', 'page.access:finance.seller_sales_documents'])->group(function () {
        Route::get('/', [OrgCommissionController::class, 'index'])->name('index');

        Route::get('/settings', [OrgCommissionController::class, 'settings'])->name('settings');
        Route::put('/settings', [OrgCommissionController::class, 'updateSettings'])->name('settings.update');

        Route::post('/departments', [OrgCommissionController::class, 'storeDepartment'])->name('departments.store');
        Route::put('/departments/{department}', [OrgCommissionController::class, 'updateDepartment'])->name('departments.update');
        Route::post('/departments/{department}/toggle', [OrgCommissionController::class, 'toggleDepartment'])->name('departments.toggle');
        Route::post('/departments/{department}/members', [OrgCommissionController::class, 'syncMembers'])->name('departments.members.sync');

        Route::get('/documents/create', [OrgCommissionController::class, 'create'])->name('create');
        Route::post('/documents', [OrgCommissionController::class, 'store'])->name('store');
        Route::get('/documents/seller-total', [OrgCommissionController::class, 'sellerTotal'])->name('seller-total');
        Route::get('/documents/{document}', [OrgCommissionController::class, 'show'])->name('show');
        Route::get('/documents/{document}/edit', [OrgCommissionController::class, 'edit'])->name('edit');
        Route::put('/documents/{document}', [OrgCommissionController::class, 'update'])->name('update');
        Route::delete('/documents/{document}', [OrgCommissionController::class, 'destroy'])->name('destroy');
        Route::post('/documents/{document}/confirm', [OrgCommissionController::class, 'confirm'])->name('confirm');
        Route::post('/documents/{document}/finalize', [OrgCommissionController::class, 'finalize'])->name('finalize');
        Route::get('/documents/{document}/print', [OrgCommissionController::class, 'print'])->name('print');
    });

    Route::get('/sales-return-corrections', [\App\Http\Controllers\SalesReturnCorrectionController::class, 'index'])->name('sales-return-corrections.index');
    Route::post('/sales-return-corrections/{correction}/warehouse', [\App\Http\Controllers\SalesReturnCorrectionController::class, 'warehouse'])->whereNumber('correction')->name('sales-return-corrections.warehouse');
    Route::post('/sales-return-corrections/{correction}/finance', [\App\Http\Controllers\SalesReturnCorrectionController::class, 'finance'])->whereNumber('correction')->name('sales-return-corrections.finance');
    Route::post('/sales-return-corrections/{correction}/reject', [\App\Http\Controllers\SalesReturnCorrectionController::class, 'reject'])->whereNumber('correction')->name('sales-return-corrections.reject');

    Route::prefix('vouchers/section/return-from-sale')
        ->name('vouchers.return-from-sale.')
        ->group(function () {
            Route::get('/', [VoucherSalesReturnController::class, 'index'])->name('index');
            Route::get('/data', [VoucherSalesReturnController::class, 'data'])->name('data');
            Route::get('/create', [VoucherSalesReturnController::class, 'create'])->name('create');
            Route::post('/', [VoucherSalesReturnController::class, 'store'])->name('store');
            Route::get('/customers/search', [SalesReturnLookupController::class, 'customers'])->name('customers.search');
            Route::get('/customers/{customer}/invoices', [SalesReturnLookupController::class, 'customerInvoices'])->whereNumber('customer')->name('customers.invoices');
            Route::get('/invoices/{invoice}/items', [SalesReturnLookupController::class, 'invoiceItems'])->whereNumber('invoice')->name('invoices.items');
            Route::get('/categories', [SalesReturnLookupController::class, 'categories'])->name('categories.index');
            Route::get('/categories/{category}/products', [SalesReturnLookupController::class, 'categoryProducts'])->whereNumber('category')->name('categories.products');
            Route::get('/products/search', [SalesReturnLookupController::class, 'products'])->name('products.search');
            Route::get('/products/{product}/variants', [SalesReturnLookupController::class, 'variants'])->whereNumber('product')->name('products.variants');
            Route::post('/preview', [SalesReturnLookupController::class, 'preview'])->name('preview');
            Route::get('/export/excel', [VoucherSalesReturnController::class, 'exportExcel'])->name('export.excel');
            Route::get('/export/pdf', [VoucherSalesReturnController::class, 'exportPdf'])->name('export.pdf');
            Route::get('/print', [VoucherSalesReturnController::class, 'printReport'])->name('print-report');
            Route::get('/print/customers', [VoucherSalesReturnController::class, 'printCustomers'])->name('print.customers');
            Route::get('/print/products', [VoucherSalesReturnController::class, 'printProducts'])->name('print.products');
            Route::get('/legacy/{transfer}/print', [VoucherSalesReturnController::class, 'printLegacy'])->whereNumber('transfer')->name('legacy.print');
            Route::get('/{document}', [VoucherSalesReturnController::class, 'show'])->whereNumber('document')->name('show');
            Route::get('/{document}/edit', [VoucherSalesReturnController::class, 'edit'])->whereNumber('document')->name('edit');
            Route::get('/{document}/applied-edit', [VoucherSalesReturnController::class, 'editApplied'])->whereNumber('document')->name('applied.edit');
            Route::patch('/{document}/applied-update', [VoucherSalesReturnController::class, 'updateApplied'])->whereNumber('document')->name('applied.update');
            Route::patch('/{document}/received-price', [VoucherSalesReturnController::class, 'correctReceivedPrice'])->whereNumber('document')->name('applied.price');
            Route::post('/{document}/void', [VoucherSalesReturnController::class, 'voidApplied'])->whereNumber('document')->name('applied.void');
            Route::patch('/{document}', [VoucherSalesReturnController::class, 'update'])->whereNumber('document')->name('update');
            Route::post('/{document}/apply', [VoucherSalesReturnController::class, 'apply'])->whereNumber('document')->name('apply');
            Route::post('/{document}/cancel', [VoucherSalesReturnController::class, 'cancel'])->whereNumber('document')->name('cancel');
            Route::get('/{document}/print', [VoucherSalesReturnController::class, 'print'])->whereNumber('document')->name('print');
            Route::get('/{document}/pdf', [VoucherSalesReturnController::class, 'pdf'])->whereNumber('document')->name('pdf');
        });

    Route::get('/vouchers/section/personnel/categories/{category}/children', [VoucherController::class, 'personnelCategoryChildren'])
        ->whereNumber('category')
        ->name('vouchers.personnel.categories.children');
    Route::get('/vouchers/section/personnel/products/search', [VoucherController::class, 'personnelProductsSearch'])
        ->name('vouchers.personnel.products.search');
    Route::get('/vouchers/section/personnel/products/{product}/variants', [VoucherController::class, 'personnelProductVariants'])
        ->whereNumber('product')
        ->name('vouchers.personnel.products.variants');

    Route::get('/vouchers/section/showroom/catalog', \App\Http\Controllers\ShowroomCatalogController::class)->name('vouchers.showroom.catalog');
    Route::get('/vouchers/section/{type}', [VoucherController::class, 'sectionIndex'])->name('vouchers.section.index');
    Route::get('/vouchers/section/{type}/create', [VoucherController::class, 'sectionCreate'])->name('vouchers.section.create');
    Route::post('/vouchers/section/{type}', [VoucherController::class, 'sectionStore'])->name('vouchers.section.store');

    Route::get('/vouchers/create', [VoucherController::class, 'create'])->name('vouchers.create');
    Route::post('/vouchers', [VoucherController::class, 'store'])->name('vouchers.store');

    Route::get('/vouchers/invoice/{uuid}/products', [VoucherController::class, 'invoiceProducts'])->name('vouchers.invoice.products');

    Route::get('/vouchers/sale-delivery', [VoucherController::class, 'saleDeliveryIndex'])->name('vouchers.sale-delivery.index');
    Route::get('/vouchers/sale-delivery/{uuid}/edit', [VoucherController::class, 'saleDeliveryEdit'])->name('vouchers.sale-delivery.edit');
    Route::put('/vouchers/sale-delivery/{uuid}', [VoucherController::class, 'saleDeliveryUpdate'])->name('vouchers.sale-delivery.update');

    Route::get('/vouchers/return/customers/{customer}/invoices', [VoucherController::class, 'customerInvoices'])->name('vouchers.return.customer.invoices');

    Route::get('/notifications', [NotificationController::class, 'index'])->name('notifications.index');
    Route::get('/notifications/latest', [NotificationController::class, 'latest'])->name('notifications.latest');
    Route::get('/notifications/unread-count', [NotificationController::class, 'unreadCount'])->name('notifications.unread-count');
    Route::post('/notifications/{notification}/read', [NotificationController::class, 'read'])->name('notifications.read');
    Route::post('/notifications/read-all', [NotificationController::class, 'readAll'])->name('notifications.read-all');
    Route::match(['get', 'post'], '/notifications/{notification}/open', [NotificationController::class, 'open'])->name('notifications.open');
    Route::get('/vouchers/{voucher}', [VoucherController::class, 'show'])->name('vouchers.show');
    Route::get('/vouchers/{voucher}/edit', [VoucherController::class, 'edit'])->name('vouchers.edit');
    Route::put('/vouchers/{voucher}', [VoucherController::class, 'update'])->name('vouchers.update');
    Route::delete('/vouchers/{voucher}', [VoucherController::class, 'destroy'])->name('vouchers.destroy');
    Route::get('/warehouse-outputs', [VoucherController::class, 'outputs'])->name('warehouse.outputs');

    // Asset trustee module (امین اموال)
    Route::prefix('warehouse/asset-trustee')->name('asset.')->group(function () {
        Route::get('/', [AssetTrusteeController::class, 'hub'])->name('hub');

        Route::get('/personnel', [AssetPersonnelController::class, 'index'])->name('personnel.index');
        Route::get('/personnel/create', [AssetPersonnelController::class, 'create'])->name('personnel.create');
        Route::post('/personnel', [AssetPersonnelController::class, 'store'])->name('personnel.store');
        Route::get('/personnel/{personnel}', [AssetPersonnelController::class, 'show'])->name('personnel.show');
        Route::get('/personnel/{personnel}/edit', [AssetPersonnelController::class, 'edit'])->name('personnel.edit');
        Route::put('/personnel/{personnel}', [AssetPersonnelController::class, 'update'])->name('personnel.update');
        Route::patch('/personnel/{personnel}/toggle-status', [AssetPersonnelController::class, 'toggleStatus'])->name('personnel.toggle-status');

        Route::get('/documents', [AssetDocumentController::class, 'index'])->name('documents.index');
        Route::get('/documents/create', [AssetDocumentController::class, 'create'])
            ->middleware('route.permission:assets.documents.create')
            ->name('documents.create');
        Route::post('/documents', [AssetDocumentController::class, 'store'])
            ->middleware('route.permission:assets.documents.create')
            ->name('documents.store');
        Route::get('/documents/{document}', [AssetDocumentController::class, 'show'])->name('documents.show');
        Route::get('/documents/{document}/view', [AssetDocumentController::class, 'view'])->name('documents.view');
        Route::get('/documents/{document}/print', [AssetDocumentController::class, 'print'])
            ->middleware('route.permission:assets.documents.print')
            ->name('documents.print');
        Route::get('/documents/{document}/signed-form', [AssetDocumentController::class, 'signedFormView'])
            ->middleware('route.permission:assets.documents.print')
            ->name('documents.signed-form.view');
        Route::get('/documents/{document}/signed-form/download', [AssetDocumentController::class, 'signedFormDownload'])
            ->middleware('route.permission:assets.documents.print')
            ->name('documents.signed-form.download');
        Route::get('/documents/{document}/edit', [AssetDocumentController::class, 'edit'])
            ->middleware('route.permission:assets.documents.edit')
            ->name('documents.edit');
        Route::put('/documents/{document}', [AssetDocumentController::class, 'update'])
            ->middleware('route.permission:assets.documents.edit')
            ->name('documents.update');
        Route::patch('/documents/{document}/finalize', [AssetDocumentController::class, 'finalize'])
            ->middleware('route.permission:assets.documents.confirm')
            ->name('documents.finalize');
        Route::patch('/documents/{document}/cancel', [AssetDocumentController::class, 'cancel'])
            ->middleware('route.permission:assets.documents.cancel')
            ->name('documents.cancel');

        Route::get('/search', [AssetDocumentController::class, 'codeSearchPage'])
            ->middleware('route.permission:assets.codes.search')
            ->name('codes.search');
        Route::get('/codes/{code}', [AssetDocumentController::class, 'findByCode'])
            ->middleware('route.permission:assets.codes.search')
            ->name('codes.find');
    });

    // Sales Havaleh APIs
    Route::post('/sales-havaleh/create-from-financial/{financialId}', [SalesHavalehController::class, 'createFromFinancial'])->name('sales-havaleh.create-from-financial');
    Route::get('/sales-havaleh/{invoice}', [SalesHavalehController::class, 'show'])->name('sales-havaleh.show');
    Route::get('/sales-havaleh/{invoice}/view', [SalesHavalehController::class, 'view'])->name('sales-havaleh.view');
    Route::put('/sales-havaleh/{invoice}', [SalesHavalehController::class, 'update'])->name('sales-havaleh.update');
    Route::patch('/sales-havaleh/{invoice}/status', [SalesHavalehController::class, 'patchStatus'])->name('sales-havaleh.status');
    Route::get('/sales-havaleh/{invoice}/history', [SalesHavalehController::class, 'history'])->name('sales-havaleh.history');
    Route::get('/payments/{payment}/view', [AccountStatementController::class, 'showPayment'])->name('payments.view');

    // Warehouses
    Route::get('/warehouses', [WarehouseController::class, 'index'])->name('warehouses.index');
    Route::get('/warehouses/{warehouse}/edit', [WarehouseController::class, 'edit'])->name('warehouses.edit');
    Route::put('/warehouses/{warehouse}', [WarehouseController::class, 'update'])->name('warehouses.update');
    Route::delete('/warehouses/{warehouse}', [WarehouseController::class, 'destroy'])->name('warehouses.destroy');

    Route::get('/warehouses/{warehouse}/personnel', [WarehouseController::class, 'personnelIndex'])->name('warehouses.personnel.index');
    Route::post('/warehouses/{warehouse}/personnel', [WarehouseController::class, 'personnelStore'])->name('warehouses.personnel.store');
    Route::get('/warehouses/{warehouse}/personnel/{personnel}', [WarehouseController::class, 'personnelShow'])->name('warehouses.personnel.show');

    Route::prefix('purchase-returns')->name('purchase-returns.')->group(function () {
        Route::get('/', [\App\Http\Controllers\PurchaseReturnController::class, 'index'])->name('index');
        Route::get('/create', [\App\Http\Controllers\PurchaseReturnController::class, 'create'])->name('create');
        Route::post('/', [\App\Http\Controllers\PurchaseReturnController::class, 'store'])->name('store');
        Route::get('/purchases/search', [\App\Http\Controllers\PurchaseReturnController::class, 'purchases'])->name('purchases');
        Route::get('/{purchaseReturn}', [\App\Http\Controllers\PurchaseReturnController::class, 'show'])->withTrashed()->name('show');
        Route::get('/{purchaseReturn}/print', [\App\Http\Controllers\PurchaseReturnController::class, 'print'])->withTrashed()->name('print');
        Route::get('/{purchaseReturn}/edit', [\App\Http\Controllers\PurchaseReturnController::class, 'edit'])->name('edit');
        Route::put('/{purchaseReturn}', [\App\Http\Controllers\PurchaseReturnController::class, 'update'])->name('update');
        Route::delete('/{purchaseReturn}', [\App\Http\Controllers\PurchaseReturnController::class, 'destroy'])->name('destroy');
    });

    // Purchases
    Route::get('/purchases', [PurchaseController::class, 'index'])->name('purchases.index');
    Route::get('/purchases/export', [PurchaseController::class, 'exportExcel'])->name('purchases.export');
    Route::get('/purchases/create', [PurchaseController::class, 'create'])->name('purchases.create');
    Route::get('/purchases/drafts/latest', [\App\Http\Controllers\PurchaseDraftController::class,'latest'])->name('purchases.drafts.latest');
    Route::get('/purchases/drafts/{token}', [\App\Http\Controllers\PurchaseDraftController::class,'show'])->name('purchases.drafts.show');
    Route::post('/purchases/drafts', [\App\Http\Controllers\PurchaseDraftController::class,'save'])->name('purchases.drafts.save');
    Route::delete('/purchases/drafts/{token}', [\App\Http\Controllers\PurchaseDraftController::class,'discard'])->name('purchases.drafts.discard');
    Route::get('/purchases/products/{product}/variants', [PurchaseController::class, 'productVariants'])
        ->name('purchases.products.variants');
    Route::post('/purchases', [PurchaseController::class, 'store'])->name('purchases.store');
    Route::get('/purchases/{purchase}', [PurchaseController::class, 'show'])->name('purchases.show');
    Route::get('/purchases/{purchase}/edit', [PurchaseController::class, 'edit'])->name('purchases.edit');
    Route::put('/purchases/{purchase}', [PurchaseController::class, 'update'])->name('purchases.update');
    Route::delete('/purchases/{purchase}', [PurchaseController::class, 'destroy'])->name('purchases.destroy');

    // Persons
    Route::get('/persons', [PersonController::class, 'index'])->name('persons.index');
    Route::get('/persons/{personKey}/account', [PersonAccountStatementController::class, 'show'])
        ->where('personKey', '[A-Za-z0-9_-]+')
        ->name('persons.account');
    Route::post('/persons/{personKey}/supplier-transactions', [PersonAccountStatementController::class, 'storeSupplierTransaction'])
        ->name('persons.supplier-transactions.store');
    Route::post('/persons/{personKey}/financial-documents', [\App\Http\Controllers\FinancialAccountDocumentController::class, 'storePerson'])->name('persons.financial-documents.store');
    Route::get('/financial-documents/{document}/edit', [\App\Http\Controllers\FinancialAccountDocumentController::class, 'edit'])->name('financial-documents.edit');
    Route::put('/financial-documents/{document}', [\App\Http\Controllers\FinancialAccountDocumentController::class, 'update'])->name('financial-documents.update');
    Route::delete('/financial-documents/{document}', [\App\Http\Controllers\FinancialAccountDocumentController::class, 'destroy'])->name('financial-documents.destroy');
    Route::post('/persons', [PersonController::class, 'store'])->name('persons.store');
    Route::put('/persons/{personKey}', [PersonController::class, 'update'])->name('persons.update');
    Route::patch('/persons/{personKey}/status', [PersonController::class, 'updateStatus'])
        ->where('personKey', '[A-Za-z0-9_-]+')
        ->name('persons.status.update');

    // Suppliers
    Route::get('/suppliers', [SupplierController::class, 'index'])->name('suppliers.index');
    Route::post('/suppliers', [SupplierController::class, 'store'])->name('suppliers.store');

    // Stocktake / Stock Count Documents
    Route::prefix('warehouse/sales-limits')->name('warehouse.sales-limits.')->middleware(\App\Http\Middleware\EnsureSalesLimitsCsrf::class)->controller(\App\Http\Controllers\WarehouseSalesLimitController::class)->group(function(){
        Route::get('/','index')->name('index');
        Route::get('/lookup','lookup')->name('lookup');
        Route::post('/preview','preview')->name('preview');
        Route::get('/rules','rules')->name('rules');
        Route::post('/rules','store')->name('store');
        Route::get('/rules/{rule}','show')->whereNumber('rule')->name('show');
        Route::put('/rules/{rule}','update')->whereNumber('rule')->name('update');
        Route::post('/rules/{rule}/archive','archive')->whereNumber('rule')->name('archive');
        Route::post('/rules/{rule}/activation','activation')->whereNumber('rule')->name('activation');
    });
    Route::get('/inventory-stock-flow', [\App\Http\Controllers\WarehouseStockFlowController::class, 'index'])->name('warehouse.stock-flow.index');
    Route::get('/inventory-stock-flow/rows', [\App\Http\Controllers\WarehouseStockFlowController::class, 'rows'])->name('warehouse.stock-flow.rows');
    Route::get('/stocktake', [StocktakeController::class, 'index'])->name('stocktake.index');
    Route::get('/stock-count-documents', [StocktakeController::class, 'index'])->name('stock-count-documents.index');
    // Read-only grouping of legacy per-product documents finalized in one request.
    Route::get('/stock-count-documents/batches', [\App\Http\Controllers\StocktakeBatchArchiveController::class, 'index'])->name('stock-count-documents.batches');
    Route::get('/stock-count-documents/legacy-archive/{batchId}', [\App\Http\Controllers\StocktakeLegacyArchiveController::class, 'show'])->whereNumber('batchId')->name('stock-count-documents.legacy-archive.show');
    Route::post('/stock-count-documents/legacy-archive/{batchId}/resume', [\App\Http\Controllers\StocktakeLegacyArchiveController::class, 'resume'])->whereNumber('batchId')->name('stock-count-documents.legacy-archive.resume');
    Route::get('/stock-count-documents/category-workspace', [StocktakeController::class, 'categoryWorkspace'])->name('stock-count-documents.category-workspace');
    Route::get('/stock-count-documents/category-variants', [StocktakeController::class, 'categoryVariants'])->name('stock-count-documents.category-variants');
    Route::post('/stock-count-documents/category-document', [\App\Http\Controllers\CategoryStocktakeController::class, 'store'])->name('stock-count-documents.category-document.store');
    Route::post('/stock-count-documents/category-document/{stockCountDocument}/finalize', [\App\Http\Controllers\CategoryStocktakeController::class, 'finalize'])->name('stock-count-documents.category-document.finalize');
    Route::get('/stock-count-documents/create', [StocktakeController::class, 'create'])->name('stock-count-documents.create');
    Route::post('/stock-count-documents', [StocktakeController::class, 'store'])->name('stock-count-documents.store');
    Route::post('/stock-count-documents/category-drafts', [StocktakeController::class, 'storeCategoryDrafts'])->name('stock-count-documents.category-drafts.store');
    Route::post('/stock-count-documents/category-finalize', [StocktakeController::class, 'finalizeCategory'])->name('stock-count-documents.category-finalize');
    Route::get('/stock-count-documents/requests/{requestId}', [StocktakeController::class, 'requestStatus'])->name('stock-count-documents.request-status');
    Route::get('/stock-count-documents/subcategories', [StocktakeController::class, 'subcategories'])->name('stock-count-documents.subcategories');
    Route::get('/stock-count-documents/products/search', [StocktakeController::class, 'products'])->name('stock-count-documents.products');
    Route::get('/stock-count-documents/products/{product}/variants', [StocktakeController::class, 'variants'])->name('stock-count-documents.variants');
    Route::get('/stock-count-documents/{stockCountDocument}', [StocktakeController::class, 'show'])->name('stock-count-documents.show');
    Route::get('/stock-count-documents/{stockCountDocument}/view', [StocktakeController::class, 'view'])->name('stock-count-documents.view');
    Route::get('/stock-count-documents/{stockCountDocument}/edit', [StocktakeController::class, 'edit'])->name('stock-count-documents.edit');
    Route::put('/stock-count-documents/{stockCountDocument}', [StocktakeController::class, 'update'])->name('stock-count-documents.update');
    Route::patch('/stock-count-documents/{stockCountDocument}/finalize', [StocktakeController::class, 'finalize'])->name('stock-count-documents.finalize');
    Route::patch('/stock-count-documents/{stockCountDocument}/cancel', [StocktakeController::class, 'cancel'])->name('stock-count-documents.cancel');
    Route::get('/stock-count-documents-system-quantity', [StocktakeController::class, 'systemQuantity'])->name('stock-count-documents.system-quantity');


    Route::middleware(\App\Http\Middleware\ProtectSalesCsrf::class)->group(function () {
    Route::get('/preinvoice/live/{uuid}', [\App\Http\Controllers\CollaborativePreinvoiceController::class, 'show'])->name('preinvoice.collaborative');
    Route::get('/preinvoice/live/{uuid}/state', [\App\Http\Controllers\CollaborativePreinvoiceController::class, 'state'])->name('preinvoice.collaborative.state');
    Route::get('/preinvoice/live/{uuid}/search', [\App\Http\Controllers\CollaborativePreinvoiceController::class, 'search'])->name('preinvoice.collaborative.search');
    Route::post('/preinvoice/live/{uuid}/change', [\App\Http\Controllers\CollaborativePreinvoiceController::class, 'change'])->name('preinvoice.collaborative.change');


    Route::prefix('settings/diamond-customers')->name('sales-credit.')->group(function () {
        Route::get('/', [\App\Http\Controllers\SalesCreditPolicyController::class, 'index'])->name('index');
        Route::get('/search', [\App\Http\Controllers\SalesCreditPolicyController::class, 'search'])->name('search');
        Route::get('/customers/{customer}', [\App\Http\Controllers\SalesCreditPolicyController::class, 'edit'])->name('edit');
        Route::put('/customers/{customer}', [\App\Http\Controllers\SalesCreditPolicyController::class, 'update'])->name('update');
    });
    Route::prefix('finance/sales-credit')->name('sales-credit.')->group(function () {
        Route::get('/', [\App\Http\Controllers\SalesCreditPolicyController::class, 'legacy'])->name('legacy');
        Route::get('/customers/{customer}', [\App\Http\Controllers\SalesCreditPolicyController::class, 'legacy'])->name('legacy-customer');
    });
    // Old bookmarks lead to the normal finance queue, under its own page permission.
    Route::get('/finance/sales-credit/pending', fn () => redirect()->route('preinvoice.draft.index'))
        ->name('preinvoice.draft.legacy-credit');

    // Preinvoice pages
    Route::prefix('preinvoice/sales-review')->name('sales-workflow.')
        ->controller(\App\Http\Controllers\SalesWorkflowController::class)->group(function () {
            Route::get('/', 'index')->name('index');
            Route::get('/{order}', 'show')->whereNumber('order')->name('show');
            Route::get('/{order}/print', 'print')->whereNumber('order')->name('print');
            Route::post('/{order}/{action}', 'act')->whereNumber('order')
                ->whereIn('action', ['preview', 'approve', 'return', 'finalize', 'cancel'])->name('act');
        });
    Route::get('/preinvoice/create', [PreinvoiceController::class, 'create'])->name('preinvoice.create');
    Route::post('/preinvoice/draft', [PreinvoiceController::class, 'saveDraft'])->name('preinvoice.draft.save');
    Route::post('/preinvoice/autosave', [PreinvoiceController::class, 'autosave'])->name('preinvoice.autosave');
    Route::get('/preinvoice/autosave/latest', [PreinvoiceController::class, 'latestAutosave'])->name('preinvoice.autosave.latest');
    Route::post('/preinvoice/autosave/{uuid}/discard', [PreinvoiceController::class, 'discardAutosave'])->name('preinvoice.autosave.discard');
    Route::post('/preinvoice/reservations/heartbeat', [PreinvoiceController::class, 'heartbeatReservations'])->name('preinvoice.reservations.heartbeat');
    Route::post('/preinvoice/reservations/release-token', [PreinvoiceController::class, 'releaseReservationToken'])->name('preinvoice.reservations.release-token');
    Route::post('/preinvoice/quota-requests/preview', [\App\Http\Controllers\SalesQuotaApprovalController::class, 'preview'])->middleware('throttle:30,1,quota-preview')->name('preinvoice.quota-requests.preview');
    Route::post('/preinvoice/quota-requests', [\App\Http\Controllers\SalesQuotaApprovalController::class, 'request'])->middleware('throttle:5,1,quota-store')->name('preinvoice.quota-requests.store');
    Route::get('/preinvoice/quota-requests/{draftUuid}/status', [\App\Http\Controllers\SalesQuotaApprovalController::class, 'status'])->middleware('throttle:30,1,quota-status')->name('preinvoice.quota-requests.status');
    Route::post('/preinvoice/quota-requests/{uuid}/cancel', [\App\Http\Controllers\SalesQuotaApprovalController::class, 'cancel'])->middleware('throttle:10,1,quota-cancel')->name('preinvoice.quota-requests.cancel');

    Route::prefix('warehouse/reviews')->name('warehouse.reviews.')->group(function () {
        Route::get('/', [WarehouseReviewController::class, 'index'])->name('index');
        Route::get('/{preinvoiceOrder:uuid}', [WarehouseReviewController::class, 'show'])->name('show');
        Route::get('/{preinvoiceOrder:uuid}/print', [WarehouseReviewController::class, 'print'])->name('print');
    });

    Route::get('/preinvoice/warehouse', [PreinvoiceController::class, 'warehouseQueue'])->name('preinvoice.warehouse.index');
    Route::get('/preinvoice/warehouse/{uuid}', [PreinvoiceController::class, 'warehouseReview'])->name('preinvoice.warehouse.review');
    Route::put('/preinvoice/warehouse/{uuid}', [PreinvoiceController::class, 'warehouseSave'])->name('preinvoice.warehouse.save');
    Route::post('/preinvoice/warehouse/{uuid}/approve', [PreinvoiceController::class, 'warehouseApprove'])->name('preinvoice.warehouse.approve');
    Route::post('/preinvoice/warehouse/{uuid}/reject', [PreinvoiceController::class, 'warehouseReject'])->name('preinvoice.warehouse.reject');
    Route::get('/preinvoice/drafts', [PreinvoiceController::class, 'draftIndex'])->name('preinvoice.draft.index');
    Route::get('/preinvoice/drafts/{uuid}/edit', [PreinvoiceController::class, 'editDraft'])->name('preinvoice.draft.edit');
    Route::put('/preinvoice/drafts/{uuid}', [PreinvoiceController::class, 'updateDraft'])->name('preinvoice.draft.update');
    Route::get('/preinvoice/drafts/{uuid}/finance', [PreinvoiceController::class, 'finance'])->name('preinvoice.draft.finance');
    Route::get('/preinvoice/drafts/{uuid}/finance/edit', [PreinvoiceController::class, 'financeEdit'])->name('preinvoice.draft.finance.edit');
    Route::put('/preinvoice/drafts/{uuid}/finance', [PreinvoiceController::class, 'financeUpdate'])->name('preinvoice.draft.finance.update');
    Route::post('/preinvoice/drafts/{uuid}/finance/save-and-finalize', [PreinvoiceController::class, 'financeSaveAndFinalize'])->name('preinvoice.draft.finance.save-and-finalize');
    Route::post('/preinvoice/drafts/{uuid}/finalize', [PreinvoiceController::class, 'finalize'])->name('preinvoice.draft.finalize');
    Route::post('/preinvoice/drafts/{uuid}/return', [PreinvoiceController::class, 'financeReturn'])->name('preinvoice.draft.return');
    Route::post('/preinvoice/drafts/{uuid}/cancel', [PreinvoiceController::class, 'financeCancel'])->name('preinvoice.draft.cancel');
    Route::get('/preinvoice/all', [PreinvoiceController::class, 'allIndex'])->name('preinvoice.all.index');
    Route::get('/preinvoice/my', [PreinvoiceController::class, 'myIndex'])->name('preinvoice.my.index');
    Route::delete('/preinvoice/my/drafts/{uuid}', [PreinvoiceController::class, 'deleteMyDraft'])->name('preinvoice.my.drafts.destroy');
    Route::get('/preinvoice/my/invoices/{uuid}/correction', [InvoiceController::class, 'salesCorrectionEdit'])->name('preinvoice.my.invoice-correction.edit');
    Route::get('/preinvoice/my/invoices/{uuid}/correction/search', [InvoiceController::class, 'salesCorrectionSearch'])->name('preinvoice.my.invoice-correction.search');
    Route::post('/preinvoice/my/invoices/{uuid}/correction', [InvoiceController::class, 'salesCorrectionSubmit'])->name('preinvoice.my.invoice-correction.submit');
    Route::get('/preinvoice/my/{uuid}', [PreinvoiceController::class, 'myShow'])->name('preinvoice.my.show');
    Route::get('/preinvoice/{uuid}/print', [ArchiveController::class, 'showPreinvoice'])->name('preinvoice.print');

    // Preinvoice APIs
    Route::prefix('preinvoice/api')->group(function () {
        Route::get('/product-finder', [PreinvoiceApiController::class, 'productFinder'])->name('preinvoice.api.product-finder');
        Route::get('/product-finder/categories', [PreinvoiceApiController::class, 'productFinderCategories'])->name('preinvoice.api.product-finder.categories');
        Route::get('/products', [PreinvoiceApiController::class, 'products'])->name('preinvoice.api.products');
        Route::get('/product-finder/models/{product}', [PreinvoiceApiController::class, 'productModelList'])->name('preinvoice.api.product-finder.models');
        Route::get('/products/{product}', [PreinvoiceApiController::class, 'product'])->name('preinvoice.api.product');
        Route::post('/reservations/sync', [PreinvoiceApiController::class, 'syncDraftReservation'])->name('preinvoice.api.reservations.sync');
        Route::post('/reservations/release', [PreinvoiceApiController::class, 'releaseDraftReservation'])->name('preinvoice.api.reservations.release');
        Route::get('/area', [PreinvoiceApiController::class, 'area'])->name('preinvoice.api.area');
        Route::get('/customers', [CustomerApiController::class, 'search'])->name('api.customers.search');
        Route::post('/customers', [CustomerApiController::class, 'store'])->name('api.customers.store');
        Route::get('/customers/{customer}', [CustomerApiController::class, 'show'])->name('api.customers.show');
    });

    }); // Scoped sales CSRF protection, independent of legacy module exceptions.

    // Customers
    Route::post('/customers', [CustomerController::class, 'store'])->name('customers.store');
    Route::put('/customers/{customer}', [CustomerController::class, 'update'])->name('customers.update');
    Route::delete('/customers/{customer}', [CustomerController::class, 'destroy'])->name('customers.destroy');

    Route::post('/customers/import', [CustomerController::class, 'import'])->name('customers.import');
    Route::redirect('/archive', '/invoices')->name('archive.index');
    Route::get('/archive/preinvoices/{uuid}', [ArchiveController::class, 'showPreinvoice'])->name('archive.preinvoices.show');
    Route::get('/archive/invoices/{uuid}', [ArchiveController::class, 'showInvoice'])->name('archive.invoices.show');
    // Invoices
    Route::prefix('invoices')->group(function () {
        Route::get('/', [InvoiceController::class, 'index'])->name('invoices.index');
        Route::get('/data', [InvoiceController::class, 'data'])->name('invoices.data');
        Route::get('/list/print', [InvoiceController::class, 'listPrint'])->name('invoices.list.print');
        Route::get('/list/excel', [InvoiceController::class, 'listExcel'])->name('invoices.list.excel');
        Route::get('/customers/search', [InvoiceController::class, 'customersSearch'])->name('invoices.customers.search');
        Route::get('/cancelled', [InvoiceController::class, 'cancelled'])->name('invoices.cancelled');
        Route::get('/{uuid}/print', [InvoiceController::class, 'print'])->name('invoices.print');
        Route::get('/{uuid}/edit', [InvoiceController::class, 'edit'])->name('invoices.edit');
        Route::put('/{uuid}', [InvoiceController::class, 'update'])->name('invoices.update');
        Route::get('/{uuid}/history', [InvoiceController::class, 'history'])->name('invoices.history');
        Route::get('/{uuid}', [InvoiceController::class, 'show'])->name('invoices.show');
        Route::post('/{uuid}/status', [InvoiceController::class, 'updateStatus'])->name('invoices.status');
        Route::post('/{uuid}/cancel', [InvoiceController::class, 'cancel'])->name('invoices.cancel');
        Route::post('/{uuid}/cancel/undo', [InvoiceController::class, 'undoCancel'])->name('invoices.cancel.undo');
        Route::post('/{uuid}/payments', [InvoicePaymentController::class, 'store'])->name('invoices.payments.store');
        Route::post('/{uuid}/notes', [InvoiceNoteController::class, 'store'])->name('invoices.notes.store');
        Route::patch('/{uuid}/cheques/{cheque}/collection', \App\Http\Controllers\InvoiceChequeCollectionController::class)
            ->whereNumber('cheque')->name('invoices.cheques.collection');
        Route::post('/payments/{payment}/cheque', [ChequeController::class, 'store'])->name('cheques.store');
    });

    // Account statements (گردش حساب اشخاص)
    Route::get('/account-statements', [AccountStatementController::class, 'index'])->name('account-statements.index');
    Route::get('/account-statements/{customer}/payments/{payment}/edit', [InvoicePaymentController::class, 'editForCustomer'])->name('account-statements.payments.edit');
    Route::put('/account-statements/{customer}/payments/{payment}', [InvoicePaymentController::class, 'updateForCustomer'])->name('account-statements.payments.update');
    Route::delete('/account-statements/{customer}/payments/{payment}', [InvoicePaymentController::class, 'destroyForCustomer'])->name('account-statements.payments.destroy');
    Route::post('/account-statements/{customer}/payments', [InvoicePaymentController::class, 'storeForCustomer'])->name('account-statements.payments.store');
    Route::post('/account-statements/{customer}/adjustments', [AccountStatementController::class, 'storeAdjustment'])->name('account-statements.adjustments.store');
    Route::post('/account-statements/{customer}/financial-documents', [\App\Http\Controllers\FinancialAccountDocumentController::class, 'storeCustomer'])->name('account-statements.financial-documents.store');
    Route::post('/account-statements/{customer}/personnel-link', [PersonnelAccountLinkController::class, 'store'])->name('account-statements.personnel-link.store');
    Route::put('/account-statements/{customer}/open-account', [\App\Http\Controllers\OpenAccountPermissionController::class, 'update'])
        ->name('account-statements.open-account.update');
    Route::delete('/account-statements/{customer}/personnel-link', [PersonnelAccountLinkController::class, 'destroy'])->name('account-statements.personnel-link.destroy');
    Route::get('/account-statements/{customer}/adjustments/{adjustment}/edit', [\App\Http\Controllers\CustomerBalanceAdjustmentController::class, 'edit'])->name('account-statements.adjustments.edit');
    Route::put('/account-statements/{customer}/adjustments/{adjustment}', [\App\Http\Controllers\CustomerBalanceAdjustmentController::class, 'update'])->name('account-statements.adjustments.update');
    Route::delete('/account-statements/{customer}/adjustments/{adjustment}', [\App\Http\Controllers\CustomerBalanceAdjustmentController::class, 'destroy'])->name('account-statements.adjustments.destroy');
    Route::get('/account-statements/documents/invoices/{uuid}', [AccountStatementController::class, 'showInvoice'])->name('account-statements.documents.invoices.show');
    Route::get('/account-statements/documents/returns/{voucher}', [AccountStatementController::class, 'showReturnFromSale'])->name('account-statements.documents.returns.show');
    Route::get('/account-statements/documents/payments/{payment}', [AccountStatementController::class, 'showPayment'])->name('account-statements.documents.payments.show');
    Route::get('/account-statements/{customer}', [AccountStatementController::class, 'show'])->name('account-statements.show');

    // Activity logs
    Route::get('/activity-logs', [ActivityLogController::class, 'index'])->name('activity-logs.index');

    // Users (External CRM)
    Route::get('/users', [UserController::class, 'index'])->name('users.index');
    Route::post('/users/sync', [UserController::class, 'sync'])->name('users.sync');

    Route::prefix('admin/bug-investigator')->name('admin.bug-investigator.')->group(function () {
        Route::get('/', [BugInvestigatorController::class, 'index'])->name('index');
        Route::get('/create', [BugInvestigatorController::class, 'create'])->name('create');
        Route::post('/', [BugInvestigatorController::class, 'store'])->name('store');
        Route::post('/{bugCase}/rerun', [BugInvestigatorController::class, 'rerun'])->name('rerun');
        Route::get('/{bugCase}', [BugInvestigatorController::class, 'show'])->name('show');
    });

    Route::get('/admin/permissions', [UserPermissionController::class, 'index'])->name('admin.permissions.index');
    Route::put('/admin/permissions/{user}', [UserPermissionController::class, 'update'])->name('admin.permissions.update');
    Route::put('/admin/permissions/{user}/organization', [\App\Http\Controllers\Admin\PersonnelOrganizationController::class, 'update'])->name('admin.personnel.organization.update');
    Route::post('/admin/personnel/accounts', [
        \App\Http\Controllers\Admin\PersonnelAccountController::class,
        'store'
    ])
        ->middleware(\App\Http\Middleware\ProtectPersonnelCsrf::class)
        ->name('admin.personnel.accounts.store');

    Route::put('/admin/personnel/accounts/{user}/status', [
        \App\Http\Controllers\Admin\PersonnelAccountController::class,
        'status'
    ])
        ->middleware(\App\Http\Middleware\ProtectPersonnelCsrf::class)
        ->name('admin.personnel.accounts.status');

    Route::resource('/admin/roles', RoleController::class)->except(['show'])->names('admin.roles');
});
// Direct-account permission; the existing strict CSRF middleware also protects these writes.
Route::middleware(['auth', 'page.access:settings.cny_pricing', \App\Http\Middleware\ProtectPersonnelCsrf::class])
    ->prefix('admin/cny-pricing')->name('admin.cny-pricing.')
    ->group(function () {
        Route::get('/', [\App\Http\Controllers\Admin\CnyPricingSettingsController::class, 'index'])->name('index');
        Route::post('/preview', [\App\Http\Controllers\Admin\CnyPricingSettingsController::class, 'preview'])->name('preview')->middleware('throttle:20,1');
        Route::post('/', [\App\Http\Controllers\Admin\CnyPricingSettingsController::class, 'update'])->name('update')->middleware('throttle:10,1');
    });

// Only holders of the existing settings.edit permission can view/change bank details.
Route::middleware(['auth', 'route.permission:settings.edit'])
    ->prefix('admin/invoice-payment-settings')->name('admin.invoice-payment-settings.')
    ->group(function () {
        Route::get('/', [\App\Http\Controllers\Admin\CustomerInvoicePaymentSettingsController::class, 'edit'])->name('edit');
        Route::put('/', [\App\Http\Controllers\Admin\CustomerInvoicePaymentSettingsController::class, 'update'])->name('update');
    });

Route::post('model-lists/import-phone-catalog', [ModelListController::class, 'importPhoneCatalog'])
    ->middleware(['auth', 'route.permission'])
    ->name('model-lists.import-phone-catalog');

Route::middleware('auth')->group(function () {
    Route::get('/warehouse-reservations', [\App\Http\Controllers\PreinvoiceReservationReportController::class, 'index'])
        ->middleware('route.permission:warehouse_reservations.view')
        ->name('warehouse-reservations.index');
    Route::prefix('warehouse/daily-sales')->name('warehouse.daily-sales.')->middleware('route.permission')->group(function () {
        Route::get('/', [WarehouseDailySalesController::class, 'index'])->name('index');
        Route::get('/data', [WarehouseDailySalesController::class, 'data'])->name('data');
        Route::get('/detail', [WarehouseDailySalesController::class, 'detail'])->name('detail');
        Route::get('/export', [WarehouseDailySalesController::class, 'export'])->name('export');
        Route::post('/counts', [WarehouseDailySalesController::class, 'store'])->name('store');
    });
    Route::get('/warehouse-reservations/health/export', [WarehouseReservationController::class, 'exportHealth'])
        ->middleware('route.permission:warehouse_reservations.view')
        ->name('warehouse-reservations.health.export');
    Route::post('/warehouse-reservations/bulk-export', [WarehouseReservationController::class, 'bulkExport'])
        ->middleware('route.permission:warehouse_reservations.view')
        ->name('warehouse-reservations.bulk-export');
    Route::get('/warehouse-reservations/{reservation}', [\App\Http\Controllers\PreinvoiceReservationReportController::class, 'show'])
        ->middleware('route.permission:warehouse_reservations.view')
        ->name('warehouse-reservations.show');
});


Route::get('/vouchers/return/customers/{customer}/invoices', [VoucherController::class, 'customerInvoices'])
    ->middleware(['auth', 'route.permission'])
    ->name('vouchers.return.customer-invoices');

Route::get('/vouchers/invoice/{uuid}/products', [VoucherController::class, 'invoiceProducts'])
    ->middleware(['auth', 'route.permission'])
    ->name('vouchers.invoice.products');

Route::get('/finance/cheques', [ChequeController::class, 'index'])
    ->middleware(['auth', 'route.permission'])
    ->name('finance.cheques.index');
Route::get('/finance/cheques/report', [\App\Http\Controllers\ReceivedChequeReportController::class, 'index'])
    ->middleware(['auth', 'route.permission'])->name('finance.cheques.report');
Route::middleware(['auth', 'route.permission'])->prefix('finance/cheques/{cheque}')
    ->whereNumber('cheque')->name('finance.cheques.')->group(function () {
        Route::get('/', [ChequeController::class, 'show'])->name('show');
        Route::patch('/collection', [\App\Http\Controllers\ReceivedChequeCollectionController::class, '__invoke'])->name('collection');
        Route::post('/resolution', [\App\Http\Controllers\ChequeResolutionController::class, 'store'])->name('resolution');
        Route::post('/details', [\App\Http\Controllers\ReceivedChequeDetailsController::class, 'store'])->name('details');
        Route::get('/image', [\App\Http\Controllers\ReceivedChequeDetailsController::class, 'image'])->name('image');
    });

require __DIR__ . '/auth.php';

Route::middleware(['auth',\App\Http\Middleware\ProtectPersonnelCsrf::class])->prefix('personnel')->name('personnel.')->group(function () {
    Route::prefix('payments')->name('payments.')->group(function () {
        $controller = \App\Http\Controllers\PersonnelWorkflowController::class;
        Route::get('/', [$controller, 'index'])->defaults('kind', 'payment')->name('index');
        Route::get('/create', [$controller, 'create'])->defaults('kind', 'payment')->name('create');
        Route::post('/', [$controller, 'storePayment'])->name('store');
    });
    foreach (['leaves'=>'leave','reports'=>'report','advances'=>'advance','expenses'=>'expense'] as $path=>$kind) {
        Route::prefix($path)->name($path.'.')->group(function () use ($kind) {
            $controller=\App\Http\Controllers\PersonnelWorkflowController::class;
            Route::get('/',[$controller,'index'])->defaults('kind',$kind)->name('index');
            Route::get('/create',[$controller,'create'])->defaults('kind',$kind)->name('create');
            if($kind==='leave'){
                Route::get('/export',[$controller,'export'])->defaults('kind',$kind)->name('export');
                Route::get('/print',[$controller,'printLeaves'])->defaults('kind',$kind)->name('print');
            }
            Route::post('/',[$controller,'store'])->defaults('kind',$kind)->name('store');
            Route::get('/{entry}',[$controller,'show'])->whereNumber('entry')->defaults('kind',$kind)->name('show');
            if(in_array($kind,['advance','expense'],true)) {
                Route::get('/{entry}/print',[$controller,'printPaymentRequest'])->whereNumber('entry')->defaults('kind',$kind)->name('print');
            }
            if($kind!=='report')Route::post('/{entry}/decision',[$controller,'decision'])->whereNumber('entry')->defaults('kind',$kind)->name('decision');
            else {
                Route::get('/{entry}/edit',[$controller,'edit'])->whereNumber('entry')->defaults('kind',$kind)->name('edit');
                Route::put('/{entry}',[$controller,'update'])->whereNumber('entry')->defaults('kind',$kind)->name('update');
                Route::post('/{entry}/feedback',[$controller,'feedback'])->whereNumber('entry')->defaults('kind',$kind)->name('feedback');
            }
        });
    }
    Route::get('/attachments/{attachment}',[\App\Http\Controllers\PersonnelWorkflowController::class,'download'])->whereNumber('attachment')->name('attachments.download');
});

Route::middleware(['auth'])->group(function () {
 Route::get('/finance/saeidian-cheques', [\App\Http\Controllers\SaeidianChequeController::class,'index'])->name('finance.saeidian-cheques.index');
 Route::post('/finance/saeidian-cheques', [\App\Http\Controllers\SaeidianChequeController::class,'store'])->name('finance.saeidian-cheques.store');
 Route::get('/finance/saeidian-cheques/export', [\App\Http\Controllers\SaeidianChequeController::class,'export'])->name('finance.saeidian-cheques.export');
 Route::get('/finance/saeidian-cheques/{entry}/history', [\App\Http\Controllers\SaeidianChequeController::class,'history'])->whereNumber('entry')->name('finance.saeidian-cheques.history');
 Route::put('/finance/saeidian-cheques/{entry}', [\App\Http\Controllers\SaeidianChequeController::class,'update'])->whereNumber('entry')->name('finance.saeidian-cheques.update');
 Route::patch('/finance/saeidian-cheques/{entry}/status', [\App\Http\Controllers\SaeidianChequeController::class,'updateStatus'])->whereNumber('entry')->name('finance.saeidian-cheques.status');
});

require __DIR__."/correspondence.php";

require __DIR__."/messenger.php";

require __DIR__."/learning.php";

require __DIR__.'/personnel-attendance-demo.php';



Route::middleware(['auth', \App\Http\Middleware\ProtectSalesCsrf::class])
    ->prefix('commercial/special-sales')->name('commercial.special-sales.')
    ->controller(\App\Http\Controllers\SpecialSalesController::class)
    ->group(function () {
        Route::get('/', 'index')->name('index');
        Route::post('/{uuid}', 'decide')->whereUuid('uuid')->middleware('throttle:15,1,special-sales-decision')->name('decide');
    });

Route::middleware(['auth', \App\Http\Middleware\ProtectSalesCsrf::class])
    ->prefix('commercial/sales-activity/quota-requests')
    ->name('commercial.sales-activity.quota-requests.')
    ->group(function () {
        Route::get('pending-count', [\App\Http\Controllers\SalesQuotaApprovalController::class, 'pendingCount'])->name('pending-count');
        Route::get('{uuid}', [\App\Http\Controllers\SalesQuotaApprovalController::class, 'show'])->name('show');
        Route::post('{uuid}/otp', [\App\Http\Controllers\SalesQuotaApprovalController::class, 'sendOtp'])->middleware('throttle:5,1,quota-otp')->name('otp');
        Route::post('{uuid}/approve', [\App\Http\Controllers\SalesQuotaApprovalController::class, 'approve'])->middleware('throttle:10,1,quota-approve')->name('approve');
        Route::post('{uuid}/reject', [\App\Http\Controllers\SalesQuotaApprovalController::class, 'reject'])->middleware('throttle:10,1,quota-reject')->name('reject');
        Route::post('{uuid}/sms/{outboxId}/retry', [\App\Http\Controllers\SalesQuotaApprovalController::class, 'retrySms'])->whereNumber('outboxId')->middleware('throttle:10,1,quota-sms.retry')->name('sms.retry');
    });

