<?php

namespace App\Providers;

use App\Models\Category;
use Illuminate\Support\Facades\View;
use Illuminate\Support\ServiceProvider;

class ViewServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        // Only these catalog controls consume the legacy full, name-sorted list.
        // Keep it request-local so another request always sees category edits.
        View::composer([
            'finance.top-products.index', 'inventory-count-freeze.index',
            'product-deactivation-documents.bulk', 'product-exports.builder',
            'products.create', 'products.edit', 'products.partials.bundle-items',
            'purchases.create', 'sales-returns.create', 'stock-thresholds.index',
            'vouchers.create', 'vouchers.return-create', 'vouchers.return-from-sale.create',
            'vouchers.return-from-sale.edit', 'vouchers.section', 'vouchers.showroom.create',
            'warehouse-reservations.preinvoice-report', 'warehouse.sales-limits.index',
        ], function ($view) {
            $attributes = request()->attributes;
            $key = 'inventory.view.categories';
            if (! $attributes->has($key)) {
                $attributes->set($key, Category::orderBy('name')->get());
            }
            $view->with('categories', $attributes->get($key));
        });
    }
}
