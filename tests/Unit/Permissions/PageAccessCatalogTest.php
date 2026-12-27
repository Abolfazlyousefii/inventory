<?php

use App\Support\PageAccessCatalog;
use App\Support\PermissionCatalog;

it('defines unique page keys and page permissions', function () {
    $pages = PageAccessCatalog::pages();

    expect($pages)->not->toBeEmpty()
        ->and(array_keys($pages))->toHaveCount(count(array_unique(array_keys($pages))))
        ->and(collect($pages)->pluck('permission')->all())->toHaveCount(count(array_unique(collect($pages)->pluck('permission')->all())));

    foreach ($pages as $key => $page) {
        expect($page['permission'])->toBe('page.'.$key)
            ->and($page['label'])->not->toBeEmpty()
            ->and($page['group'])->not->toBeEmpty()
            ->and($page['legacy_permissions'])->toBeArray()
            ->and($page['routes'])->toBeArray();
    }
});

it('maps legacy route permissions to a page or an explicit no-page disposition', function () {
    $noPage = collect(PageAccessCatalog::legacyMigrationDispositions())
        ->filter(fn (array $disposition) => ($disposition['status'] ?? null) === 'no_real_page')
        ->keys();

    $unmapped = collect(PermissionCatalog::routePermissions())
        ->reject(fn ($legacyPermission) => PageAccessCatalog::pagePermissionForLegacy($legacyPermission) !== null
            || $noPage->contains($legacyPermission))
        ->unique()->sort()->values()->all();

    expect($unmapped)->toBe([], json_encode($unmapped))
        ->and(PageAccessCatalog::pagePermissionForLegacy('commercial.sales_activity.view'))
        ->toBe('page.commercial.sales_activity')
        ->and(PageAccessCatalog::permissionsForRoute('commercial.sales-activity.index'))
        ->toBe(['page.commercial.sales_activity'])
        ->and(PageAccessCatalog::legacyMigrationDispositions()['messenger.use']['status'])
        ->toBe('no_real_page');
});

it('keeps sensitive preinvoice workflows separate', function () {
    expect(PageAccessCatalog::pagePermissionForLegacy('preinvoices.create'))->toBe('page.sales.preinvoices')
        ->and(PageAccessCatalog::pagePermissionForLegacy('preinvoices.warehouse.confirm'))->toBe('page.sales.preinvoice_warehouse_review')
        ->and(PageAccessCatalog::pagePermissionForLegacy('preinvoices.finance.confirm'))->toBe('page.sales.preinvoice_finance_review');
});

it('uses explicit multi page ownership for shared endpoints', function () {
    expect(PageAccessCatalog::permissionsForRoute('api.customers.search'))
        ->toBe(['page.customers', 'page.sales.preinvoices'])
        ->and(PageAccessCatalog::permissionsForRoute('products.warehouse-stock'))
        ->toBe(['page.products', 'page.warehouse.stocks'])
        ->and(PageAccessCatalog::permissionsForRoute('preinvoice.draft.finance'))
        ->toBe(['page.sales.preinvoice_finance_review'])
        ->and(PageAccessCatalog::permissionsForRoute('warehouse.shipping.ship'))
        ->toBe(['page.warehouse.shipping']);
});

it('does not infer runtime route ownership from legacy permission prefixes', function () {
    $source = file_get_contents(app_path('Support/PageAccessCatalog.php'));

    expect($source)->toContain('private const ROUTE_OWNERS')
        ->and(PageAccessCatalog::permissionsForRoute('products.future-action'))->toBe([]);
});


it('allows users with warehouse stocktake page access to open grouped batch archive', function () {
    expect(PageAccessCatalog::permissionsForRoute('stock-count-documents.batches'))
        ->toBe(['page.warehouse.stocktake']);
});

it('maps every sales quota manager route to the sales activity page', function () {
    foreach ([
        'commercial.sales-activity.quota-requests.show',
        'commercial.sales-activity.quota-requests.otp',
        'commercial.sales-activity.quota-requests.approve',
        'commercial.sales-activity.quota-requests.reject',
        'commercial.sales-activity.quota-requests.sms.retry',
        'commercial.sales-activity.quota-requests.pending-count',
    ] as $route) {
        expect(PageAccessCatalog::permissionsForRoute($route))
            ->toBe(['page.commercial.sales_activity']);
    }
});
