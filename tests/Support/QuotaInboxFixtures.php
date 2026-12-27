<?php

use App\Models\{Customer, SalesQuotaApproval, User, WarehouseSalesLimitRule};
use App\Services\{SalesQuotaApprovalService, WarehouseStockService, WeeklySalesQuotaPeriod};
use Illuminate\Support\Str;

require_once __DIR__.'/LargePayloadFixtures.php';

/** A reviewable request must reference a live order, period, basis and real fingerprint. */
function pendingQuotaFixture(User $manager, User $requester, ?array $line = null): SalesQuotaApproval
{
    if (!$line) {
        $line = ['quantity' => 98] + largePayloadProducts(1)[0];
        WarehouseStockService::set(WarehouseStockService::centralWarehouseId(), $line['id'], $line['variety_id'], 198);
        WarehouseSalesLimitRule::create([
            'request_key' => (string) Str::uuid(), 'target_name' => 'Weekly test rule',
            'settings' => [
                'level' => WeeklySalesQuotaPeriod::LEVEL, 'scope' => 'customer', 'period' => 'week',
                'allocation' => 'each', 'mode' => 'percent', 'percent_bps' => 3000, 'minimum' => 0,
                'stock_basis' => 'weekly_snapshot', 'start_mode' => 'now', 'weekly_starts_at' => now()->toDateTimeString(),
                'override_enabled' => true, 'override_percent_bps' => 5000, 'override_approver_user_id' => $manager->id,
            ],
            'snapshot' => [], 'version' => 1, 'enabled_at' => now(),
            'created_by' => $manager->id, 'updated_by' => $manager->id,
        ]);
        app(WeeklySalesQuotaPeriod::class)->prepareActive();
    }
    $customer = Customer::factory()->create();
    $customer->assignment()->create(['seller_id' => $requester->id]);
    $order = largePayloadOrder($requester, [$line]);
    $order->forceFill(['customer_id' => $customer->id, 'seller_id' => null])->save();

    return app(SalesQuotaApprovalService::class)->request($requester, $order->uuid, 'نیاز مشتری به تعداد بیشتر', (string) Str::uuid());
}
