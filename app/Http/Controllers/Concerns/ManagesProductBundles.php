<?php

namespace App\Http\Controllers\Concerns;

use App\Models\Product;
use App\Services\Sync\SyncProductsToSite;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

trait ManagesProductBundles
{
    /** Run only after the inventory transaction commits, including price and quota. */
    private function savedBundle(int $productId, string $message, ?RedirectResponse $redirect = null): RedirectResponse
    {
        $redirect ??= back();
        try {
            app(SyncProductsToSite::class)->syncProduct($productId);
            return $redirect->with('success', $message);
        } catch (\Throwable $e) {
            Log::error('Immediate bundle Site synchronization failed', [
                'product_id' => $productId, 'error' => $e->getMessage(),
            ]);
            return $redirect->with('error', 'اطلاعات بسته در انبار ذخیره شد اما انتقال به سایت تأیید نشد. در انتظار همگام‌سازی مجدد است. نیازی به ثبت دوباره نیست.');
        }
    }

    private function auditManagementAction(Product $product, int $actorId, string $action, string $reason, array $before = []): void
    {
        DB::table('bundle_management_events')->insert([
            'event_id' => (string) Str::uuid(),
            'bundle_variant_id' => (int) $product->variants()->value('id'), 'actor_id' => $actorId,
            'action' => $action, 'reason' => $reason,
            'details' => json_encode([
                'sellable' => (bool) $product->is_sellable,
                'site_auto_publish' => $product->bundle_site_auto_publish,
                'erp_sales_enabled' => $product->bundle_erp_sales_enabled,
                'site_publish_at_utc' => $product->getAttributes()['bundle_site_publish_at'] ?? null,
                'archived_at' => $product->bundle_archived_at?->toIso8601String(),
                'before' => $before,
            ], JSON_THROW_ON_ERROR),
            'created_at' => now(),
        ]);
    }
}
