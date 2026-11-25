<?php

\Illuminate\Support\Facades\Schedule::call(fn()=>\Illuminate\Support\Facades\Artisan::call('commercial:followups-remind'))
    ->name('customer-followups-remind')->everyMinute()->withoutOverlapping(5);

use App\Services\Commissions\CommissionInvoiceSyncOutboxService;
use App\Services\Commissions\CommissionReturnSyncOutboxService;
use App\Services\PreinvoiceDraftExpiryService;
use App\Services\Report\TelegramDailyReport;
use App\Services\Sync\InventoryProductsSyncService;
use App\Services\Sync\SiteCustomersSyncService;
use App\Services\Sync\SiteImageSyncService;
use App\Services\Sync\SitePaidOrdersSyncService;
use App\Services\Sync\SyncProductsToSite;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Schedule::call(function (): void {
    // Run in this PHP process: shared hosting disables proc_open.
    if (Artisan::call('reservations:cleanup') !== 0) {
        throw new \RuntimeException('Scheduled reservation command failed: reservations:cleanup');
    }
})
    ->name('warehouse-reservation-cleanup')
    ->everyTenMinutes()
    ->withoutOverlapping(15)
    ->onFailure(function (): void {
        Log::error('WAREHOUSE_RESERVATION_CLEANUP_SCHEDULE_FAILED');
    });

// Official (submitted) preinvoice reservations expire at stock_frozen_until. Without this
// schedule they only expired when the seller opened "my preinvoices", so an overdue
// preinvoice disappeared from the finance queue while its stock stayed reserved.
Schedule::call(function (): void {
    // Run in this PHP process: shared hosting disables proc_open.
    if (Artisan::call('preinvoices:expire-reservations') !== 0) {
        throw new \RuntimeException('Scheduled reservation command failed: preinvoices:expire-reservations');
    }
})
    ->name('preinvoice-official-reservation-expiry')
    ->everyFiveMinutes()
    ->withoutOverlapping(10)
    ->onFailure(function (): void {
        Log::error('PREINVOICE_OFFICIAL_RESERVATION_EXPIRY_SCHEDULE_FAILED');
    });

Schedule::call(function (): void {
    app(PreinvoiceDraftExpiryService::class)->deleteExpiredDrafts();
})
    ->name('preinvoice-draft-expiry')
    ->everyMinute()
    ->withoutOverlapping(5)
    ->onFailure(function (): void {
        Log::error('PREINVOICE_DRAFT_EXPIRY_SCHEDULE_FAILED');
    });


Schedule::call(function () {
    app(SyncProductsToSite::class)->syncAll();
})
    ->everyMinute()
    ->name('inventory-products-service')
    ->withoutOverlapping(1);

Schedule::call(function () {
    app(SiteCustomersSyncService::class)->syncAll();
})
    ->name('site-customers-sync')
    ->everyTenSeconds()
    ->withoutOverlapping();

if (!config('services.request_driven_site_stock', false)) {
    Schedule::call(function () {
        app(SitePaidOrdersSyncService::class)->syncAll();
    })->name('site-paid-orders-sync')->everyTenSeconds()->withoutOverlapping();
}

Schedule::command('crm:sync-users --incremental')
    ->everyThirtyMinutes()
    ->withoutOverlapping();

Schedule::command('crm:sync-users --full')
    ->dailyAt('02:00')
    ->withoutOverlapping();

// Immediate after-commit delivery is the normal path. This schedule is
// only the durable recovery path for crashes/transient sync failures.
Schedule::call(function () {
    app(CommissionInvoiceSyncOutboxService::class)->drain(100);
})
    ->name('commission-incremental-sync-outbox')
    ->everyTenSeconds()
    ->withoutOverlapping();

Schedule::call(function () {
    app(CommissionReturnSyncOutboxService::class)->drain(100);
})
    ->name('commission-return-sync-outbox')
    ->everyTenSeconds()
    ->withoutOverlapping();

Schedule::call(function () {
    app(TelegramDailyReport::class)->send();
})
    ->name('telegram_daily_report')
    ->dailyAt('21:00')
    ->withoutOverlapping(10);

// Reconcile the Site order state before expiring central warehouse holds.
if (!config('services.request_driven_site_stock', false)) {
    Schedule::call(function (): void {
        app(\App\Services\SiteOrderStockHoldService::class)->expireUnpaid();
    })->name('site-stock-hold-expiry')->everyFiveMinutes()->withoutOverlapping(10);
}

if (config('cny_pricing.enabled') && config('cny_pricing.schedule_enabled') && !config('nobitex.enabled')) {
    Schedule::call(function (): void {
        // Shared hosting may disable proc_open; do not spawn a child PHP process.
        if (Artisan::call('cny:reprice') !== 0) {
            throw new \RuntimeException('CNY reprice command failed');
        }
    })->name('cny-reprice')->everyFiveMinutes()->withoutOverlapping(10)
      ->onFailure(fn () => Log::error('CNY_REPRICE_SCHEDULE_FAILED'));
}

// Three daily Tehran-local updates: fetch BOTH free public feeds, then reprice
// only when the fresh rate import succeeds and repricing is explicitly enabled.
if (config('nobitex.enabled') && config('nobitex.schedule_enabled')) {
    Schedule::call(function (): void {
        if (Artisan::call('cny:fetch-rate') !== 0) {
            throw new \RuntimeException('CNY Nobitex proxy fetch failed; prices unchanged');
        }
        if (config('cny_pricing.enabled') && config('cny_pricing.schedule_enabled')
            && Artisan::call('cny:reprice') !== 0) {
            throw new \RuntimeException('CNY scheduled repricing failed');
        }
    })->name('cny-nobitex-update')->cron('0 9,12,17 * * *')
      ->timezone('Asia/Tehran')->withoutOverlapping(20)
      ->onFailure(fn () => Log::error('CNY_NOBITEX_UPDATE_SCHEDULE_FAILED'));
}

Schedule::call(fn () => Artisan::call('correspondence:remind'))
    ->name('correspondence-deadlines')->everyFiveMinutes()->withoutOverlapping(10);
