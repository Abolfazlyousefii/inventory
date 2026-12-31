<?php

use App\Services\Commissions\CommissionInvoiceSyncOutboxService;
use App\Services\Commissions\CommissionReturnSyncOutboxService;
use App\Services\PreinvoiceDraftExpiryService;
use App\Services\Report\TelegramDailyReport;
use App\Services\SalesAvailabilityHistory;
use App\Services\Sync\InventoryProductsSyncService;
use App\Services\Sync\SiteCustomersSyncService;
use App\Services\Sync\SiteImageSyncService;
use App\Services\Sync\SitePaidOrdersSyncService;
use App\Services\Sync\SyncProductsToSite;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

// Run first so the minute guard isn't delayed by other sync jobs. No proc_open or worker.
Schedule::call(fn () => Artisan::call('reports:send-reminder') === 0)
    ->name('personnel-daily-report-sms')
    ->dailyAt('21:00')
    ->onFailure(fn () => Log::error('Daily report SMS job failed. Check the reminder configuration and delivery log.'));

Schedule::call(fn () => Artisan::call('commercial:followups-remind'))
    ->name('customer-followups-remind')->everyMinute()->withoutOverlapping(5);

Artisan::command('sales-availability:capture', function (SalesAvailabilityHistory $history): void {
    $this->info('Warehouse observations recorded: '.$history->capture());
})->purpose('Record current sellable stock for the sales velocity report');

Schedule::call(fn () => app(SalesAvailabilityHistory::class)->capture())
    ->name('sales-availability-capture')->everyFifteenMinutes()->withoutOverlapping(10);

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

// Keep the existing scheduler heartbeat; the active Tehran-local schedule is stored in Inventory.
Schedule::call(fn () => app(\App\Services\CnyPricingRunner::class)->tick())
    ->name('cny-dynamic-pricing')->everyMinute()->timezone('Asia/Tehran')->withoutOverlapping(60)
    ->onFailure(fn () => Log::error('CNY_DYNAMIC_SCHEDULE_FAILED'));

Schedule::call(fn () => Artisan::call('correspondence:remind'))
    ->name('correspondence-deadlines')->everyFiveMinutes()->withoutOverlapping(10);

Artisan::command('sales-limits:prepare-weekly-period', function () {
    app(\App\Services\WeeklySalesQuotaPeriod::class)->prepareActive();
})->purpose('Prepare the active weekly sales quota baseline');

Schedule::call(fn () => Artisan::call('sales-limits:prepare-weekly-period'))
    ->name('weekly-sales-quota-period')->everyMinute()->timezone('Asia/Tehran')->withoutOverlapping(10);

Artisan::command('sales-quota:expire-requests', function () {
    $this->info('Expired quota approvals: '.app(\App\Services\SalesQuotaApprovalService::class)->expire());
})->purpose('Expire pending sales quota requests and unused approvals');

Artisan::command('sales-quota:dispatch-outbox', function () {
    $result = app(\App\Services\SalesQuotaOutboxService::class)->dispatch((int) config('sales-quota.outbox_batch_size', 50));
    $this->info('Sales quota SMS outbox: '.json_encode($result));
})->purpose('Dispatch durable sales quota SMS notifications');

Schedule::call(fn () => Artisan::call('sales-quota:expire-requests'))
    ->name('sales-quota-expiry')->everyMinute()->timezone('Asia/Tehran')->withoutOverlapping(5);

Schedule::call(fn () => Artisan::call('sales-quota:dispatch-outbox'))
    ->name('sales-quota-sms-outbox')->everyMinute()->timezone('Asia/Tehran')->withoutOverlapping(5);


// Abort incomplete private learning uploads after their 24-hour session window.
Artisan::command('learning:cleanup-multipart-uploads', function (\App\Services\Learning\LearningMediaService $mediaService): void {
    $cleaned = $mediaService->cleanupExpiredPendingUploads();
    $this->info('Expired learning multipart uploads cleaned: '.$cleaned);
})->purpose('Abort expired incomplete Learning video uploads');

Schedule::command('learning:cleanup-multipart-uploads')
    ->name('learning-multipart-upload-cleanup')
    ->hourly()
    ->withoutOverlapping(55)
    ->onFailure(fn () => Log::error('LEARNING_MULTIPART_UPLOAD_CLEANUP_FAILED'));
