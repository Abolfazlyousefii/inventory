<?php

namespace Tests\Feature;

use App\Models\{AccessPermission, ActivityLog, Customer, PreinvoiceOrder, User, Warehouse, WarehouseSalesLimitRule, WarehouseStock};
use App\Services\{WarehouseSalesLimits, WarehouseStockService, WeeklySalesQuotaPeriod};
use App\Support\PermissionCatalog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\{DB, Http};
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

require_once getcwd().'/tests/Support/LargePayloadFixtures.php';

final class QuotaDraftScopeTest extends TestCase
{
    use RefreshDatabase;

    public static function scopes(): array
    {
        return [
            'no weekly rule' => ['none', false],
            'independent daily limit only' => ['daily', false],
            'disabled weekly rule' => ['disabled', false],
            'weekly rule starts later' => ['future', false],
            'showroom only while weekly rule is active' => ['showroom', false],
            'central sale below normal weekly cap' => ['central', true],
        ];
    }

    #[DataProvider('scopes')]
    public function test_only_submissions_assessed_for_weekly_quota_can_replay(string $scope, bool $covered): void
    {
        $this->travelTo(now()->setDate(2026, 12, 15)->setTime(16, 0));
        Http::preventStrayRequests();
        config(['services.request_driven_site_stock' => false]);
        PermissionCatalog::syncToDatabase();
        $seller = User::factory()->create(['is_active' => true, 'can_access_erp' => true, 'is_seller' => true]);
        $seller->permissions()->attach(AccessPermission::where('key', 'page.sales.preinvoices')->firstOrFail()->id);
        $customer = Customer::factory()->create();
        $customer->assignment()->create(['seller_id' => $seller->id]);
        $line = largePayloadProducts(1)[0];
        $warehouseId = WarehouseStockService::centralWarehouseId();
        $order = largePayloadOrder($seller, [$line]);
        $order->forceFill(['uuid' => '03101', 'customer_id' => $customer->id, 'seller_id' => null])->save();
        if ($scope === 'showroom') {
            $warehouseId = Warehouse::firstOrCreate(['type' => 'showroom'], ['name' => 'انبار شوروم', 'is_active' => true])->id;
            $line['source_warehouse_id'] = $warehouseId;
            $order->items()->update(['source_warehouse_id' => $warehouseId]);
            WarehouseStockService::set($warehouseId, $line['id'], $line['variety_id'], 1000);
        }

        if ($scope === 'daily') {
            $daily = app(WarehouseSalesLimits::class)->save([
                'level' => 'variant', 'target_id' => $line['variant_id'], 'target_ids' => [$line['variant_id']],
                'allocation' => 'each', 'mode' => 'count', 'fixed' => 5, 'percent_bps' => null, 'minimum' => 0,
                'scope' => 'customer', 'period' => 'day',
            ], (string) Str::uuid(), $seller->id);
            $daily->forceFill(['enabled_at' => now()])->save();
        } elseif ($scope !== 'none') {
            WarehouseSalesLimitRule::create([
                'request_key' => (string) Str::uuid(), 'target_name' => 'Weekly test rule',
                'settings' => [
                    'level' => WeeklySalesQuotaPeriod::LEVEL, 'scope' => 'customer', 'period' => 'week',
                    'allocation' => 'each', 'mode' => 'percent', 'percent_bps' => 3000, 'minimum' => 0,
                    'stock_basis' => 'weekly_snapshot', 'start_mode' => $scope === 'future' ? 'next_week' : 'now',
                    'weekly_starts_at' => ($scope === 'future' ? now()->addWeek() : now())->toDateTimeString(),
                    'override_enabled' => false,
                ],
                'snapshot' => [], 'version' => 1, 'enabled_at' => $scope === 'disabled' ? null : now(),
                'created_by' => $seller->id, 'updated_by' => $seller->id,
            ]);
            app(WeeklySalesQuotaPeriod::class)->prepareActive();
        }

        $url = route('preinvoice.draft.update', $order->uuid);
        $payload = largePayloadPost([['item_id' => $order->items()->sole()->id] + $line], [
            'customer_id' => $customer->id, 'customer_mobile' => $customer->mobile,
        ]);
        $first = $this->actingAs($seller)->put($url, $payload)
            ->assertRedirect(route('preinvoice.my.show', $order->uuid))->assertSessionHasNoErrors();
        $this->assertSame(PreinvoiceOrder::STATUS_PENDING_FINANCE, $order->fresh()->status);
        $retry = $this->put($url, $payload);
        $log = ActivityLog::where('action', 'preinvoice_submitted')->sole();
        if ($covered) {
            $retry->assertStatus(302)->assertRedirect($first->headers->get('Location'))->assertSessionHasNoErrors();
            $this->assertNotEmpty($log->properties['weekly_quota_submission_fingerprint'] ?? null);
        } else {
            $retry->assertForbidden();
            $this->assertArrayNotHasKey('weekly_quota_submission_fingerprint', $log->properties);
        }
        $this->assertArrayNotHasKey('submission_fingerprint', $log->properties);

        // A generic receipt from the preceding patch cannot establish weekly coverage.
        if ($scope === 'none') {
            $log->update(['properties' => $log->properties + [
                'submission_fingerprint' => hash('sha256', serialize($payload)),
            ]]);
            $this->put($url, $payload)->assertForbidden();
        }
        $hold = DB::table('preinvoice_draft_reservations')->where('reservation_scope', 'official')->sole();
        $this->assertSame(2, (int) $hold->quantity);
        $this->assertNull($hold->released_at);
        $this->assertSame(998, (int) WarehouseStock::where('warehouse_id', $warehouseId)
            ->where('product_variant_id', $line['variety_id'])->sole()->quantity);
        $this->assertSame(1, DB::table('notifications')->where('type', 'preinvoice_submitted')->count());
        $this->assertDatabaseCount('warehouse_sales_limit_approvals', 0);
        Http::assertNothingSent();
    }
}
