<?php

namespace App\Providers;

use App\Contracts\OtpSender;
use App\Http\Middleware\RoutePermissionMiddleware;
use App\Models\Category;
use App\Models\Cheque;
use App\Models\Customer;
use App\Models\CustomerLedger;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\InvoiceNote;
use App\Models\InvoicePayment;
use App\Models\PreinvoiceOrder;
use App\Models\PreinvoiceOrderItem;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\StockMovement;
use App\Models\WarehouseStock;
use App\Observers\ActivityObserver;
use App\Observers\CommissionSourceObserver;
use App\Observers\CustomerLedgerChangeAuditObserver;
use App\Observers\InvoiceFinancialChangeAuditObserver;
use App\Observers\InvoiceItemChangeAuditObserver;
use App\Observers\OrderStatusSmsObserver;
use App\Observers\ProductInventoryObserver;
use App\Observers\ProductVariantSyncObserver;
use App\Observers\StockMovementObserver;
use App\Observers\WarehouseStockObserver;
use App\Services\Sms\OtpSmsSender;
use App\Support\PermissionCatalog;
use App\Support\SalesQueueAccess;
use App\Support\SensitiveAccess;
use App\Models\User;
use App\Support\SlowRequestDiagnostics;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Pagination\Paginator;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\View;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // Apply explicit restrictions before Spatie can grant a role or wildcard.
        Gate::before(function ($user, $ability) {
            if ($user instanceof User
                && SensitiveAccess::deniesPermission($user, (string) $ability)) {
                return false;
            }

            return $user instanceof User ? SalesQueueAccess::permission($user, (string) $ability) : null;
        });

        $this->app->scoped(\App\Services\Tracking\HallQueueRecorder::class);
        $this->app->scoped(\App\Services\InventoryCountFreezeService::class);
        $this->app->bind(OtpSender::class, OtpSmsSender::class);
        $this->app->scoped(SlowRequestDiagnostics::class, fn () => new SlowRequestDiagnostics());
    }

    public function boot(Router $router): void
    {
        // A web login by any method, or logout, invalidates the previous OTP proof.
        Event::listen([\Illuminate\Auth\Events\Login::class, \Illuminate\Auth\Events\Logout::class], function ($event): void {
            if ($event->guard === 'web' && app()->bound('request') && request()->hasSession()) {
                \App\Support\OtpPasswordSetup::clear(request());
            }
        });

        // Deliberately not auto-discovered: exactly one synchronous stock writer.
        Event::listen(\App\Events\StockChangeRequested::class, \App\StockListeners\ApplyStockChange::class);
        // Site holds reserve/release synchronously; never queue the stock mutation.
        Event::listen(\App\Events\SiteStockHoldChangeRequested::class, \App\StockListeners\ApplySiteStockHoldChange::class);

        $this->loadRoutesFrom(base_path('routes/inventory-count-freeze.php'));
        $this->loadRoutesFrom(base_path('routes/customer-satisfaction.php'));
        $this->loadRoutesFrom(base_path('routes/customer-purchase-returns.php'));
        $router->aliasMiddleware('route.permission', RoutePermissionMiddleware::class);

        if (! $this->app->runningInConsole() && (bool) config('slowdiag.enabled')) {
            DB::listen(function (QueryExecuted $query): void {
                app(SlowRequestDiagnostics::class)->recordQuery($query);
            });
        }

        Relation::morphMap([
            'site_user' => \App\Models\Site\User::class,
        ]);

        Gate::before(function ($user, $ability) {
            // A read-only finance grant must override direct and inherited
            // Spatie permissions, not merely return "not granted" to the gate.
            if ($user instanceof \App\Models\User
                && SensitiveAccess::deniesPermission($user, (string) $ability)) {
                return false;
            }

            return PermissionCatalog::userHasPermission($user, (string) $ability) ? true : null;
        });

        Product::observe(ActivityObserver::class);
        ProductVariant::observe(ActivityObserver::class);
        Category::observe(ActivityObserver::class);
        Customer::observe(ActivityObserver::class);
        PreinvoiceOrder::observe(ActivityObserver::class);
        PreinvoiceOrderItem::observe(ActivityObserver::class);
        Invoice::observe(ActivityObserver::class);
        InvoiceItem::observe(ActivityObserver::class);


        Invoice::observe(OrderStatusSmsObserver::class);
        Invoice::observe(\App\Observers\HallQueueObserver::class);
        PreinvoiceOrder::observe(\App\Observers\HallQueueObserver::class);
        PreinvoiceOrder::observe(OrderStatusSmsObserver::class);
        Invoice::observe(InvoiceFinancialChangeAuditObserver::class);
        InvoiceItem::observe(InvoiceItemChangeAuditObserver::class);
        CustomerLedger::observe(CustomerLedgerChangeAuditObserver::class);


        Invoice::observe(CommissionSourceObserver::class);
        InvoiceItem::observe(CommissionSourceObserver::class);

        InvoicePayment::observe(ActivityObserver::class);
        InvoiceNote::observe(ActivityObserver::class);
        Cheque::observe(ActivityObserver::class);
        StockMovement::observe(ActivityObserver::class);

        Product::observe(ProductInventoryObserver::class);
        foreach([Product::class,ProductVariant::class,InvoiceItem::class,PreinvoiceOrder::class]as$model)$model::observe(\App\Observers\InventoryCountFreezeObserver::class);
        ProductVariant::observe(ProductVariantSyncObserver::class);
        WarehouseStock::observe(WarehouseStockObserver::class);
        StockMovement::observe(StockMovementObserver::class);

        Paginator::useBootstrapFive();


        Blade::if('canPermission', function (string $permission): bool {
            return auth()->check()
                   && PermissionCatalog::userHasPermission(auth()->user(), $permission);
        });

        Blade::if('canAnyPermission', function (array|string $permissions): bool {
            if (! auth()->check()) {
                return false;
            }

            foreach ((array) $permissions as $permission) {
                if (PermissionCatalog::userHasPermission(auth()->user(), $permission)) {
                    return true;
                }
            }

            return false;
        });

        View::composer('layouts.sidebar', function ($view): void {
            $manager = auth()->user();
            $canView = $manager instanceof User && app(\App\Services\SalesQuotaAccess::class)->canApprove($manager);
            $view->with('quotaApproverVisible', (bool) $canView);
            if ($canView && ! isset($view->getData()['quotaPendingCount'])) {
                $view->with('quotaPendingCount', app(\App\Services\SalesQuotaApprovalService::class)->pendingCount($manager));
            }
        });
    }
}
