<?php

use App\Support\PageAccessCatalog;

it('keeps seller sales documents registered after adding the commission page', function () {
    expect(PageAccessCatalog::pages())->toHaveKey('finance.seller_sales_documents')
        ->and(PageAccessCatalog::page('finance.seller_sales_documents')['permission'])->toBe('page.finance.seller_sales_documents')
        ->and(PageAccessCatalog::page('finance.seller_sales_documents')['routes'])->toHaveCount(41) // 16 seller-sales + 8 commission-rates + 17 org-commission routes
        ->and(config('role_page_defaults.roles.Accountant.page_permissions'))->toContain('page.finance.seller_sales_documents')
        ->and(config('role_page_defaults.roles.Manager.page_permissions'))->toContain('page.finance.seller_sales_documents')
        ->and(config('role_page_defaults.roles.Sales.page_permissions'))->not->toContain('page.finance.seller_sales_documents')
        ->and(config('role_page_defaults.roles.StorageUser.page_permissions'))->not->toContain('page.finance.seller_sales_documents');
});
