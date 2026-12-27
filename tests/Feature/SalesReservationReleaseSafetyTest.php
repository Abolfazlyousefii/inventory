<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\PreinvoiceDraftReservation;
use App\Models\PreinvoiceOrder;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\InventoryCountFreezeService;
use App\Services\PreinvoiceDraftReservationService;
use App\Services\PreinvoiceReservationService;
use App\Services\WarehouseStockService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Role;
use Tests\Support\InventorySqliteTestSchema;
use Tests\TestCase;

class SalesReservationReleaseSafetyTest extends TestCase
{
    use RefreshDatabase;

    private User $actor;
    private int $central;
    private int $showroom;
    private int $productId;
    private int $variantId;

    protected function setUp(): void
    {
        parent::setUp();
        InventorySqliteTestSchema::forReservationProductLookup();
        config(['sales_workflow.enabled' => true]);
        $this->actor = User::factory()->create(['is_active' => true, 'can_access_erp' => true]);
        $this->actor->assignRole(Role::findOrCreate('Admin', 'web'));
        $this->actingAs($this->actor);
        $category = Category::withoutEvents(fn () => Category::create(['name' => 'Release safety']));
        $this->productId = Product::withoutEvents(fn () => Product::create([
            'category_id' => $category->id, 'name' => 'QA product', 'sku' => 'QA-RELEASE',
            'price' => 1000, 'is_sellable' => true, 'stock' => 0, 'reserved' => 0,
        ]))->id;
        $this->variantId = ProductVariant::withoutEvents(fn () => ProductVariant::create([
            'product_id' => $this->productId, 'variant_name' => 'QA', 'variant_code' => 'QA-RELEASE-1',
            'is_active' => true, 'sales_enabled' => true, 'sell_price' => 1000, 'stock' => 0, 'reserved' => 0,
        ]))->id;
        $this->central = WarehouseStockService::centralWarehouseId();
        $this->showroom = Warehouse::firstOrCreate(['type' => 'showroom'], ['name' => 'QA showroom', 'is_active' => true])->id;
        foreach ([$this->central, $this->showroom] as $source) {
            WarehouseStockService::set($source, $this->productId, $this->variantId, 5);
        }
    }

    private function mixedOrder(): PreinvoiceOrder
    {
        $order = PreinvoiceOrder::create([
            'uuid' => (string) Str::uuid(), 'created_by' => $this->actor->id,
            'customer_name' => 'QA', 'customer_mobile' => '09120000000',
            'status' => PreinvoiceOrder::STATUS_PENDING_FINANCE, 'stock_frozen_until' => now()->addDay(),
        ]);
        $order->forceFill(['sales_stage' => 'manager'])->save();
        $token = (string) Str::uuid();
        foreach ([[null, 2], [$this->showroom, 3]] as [$source, $quantity]) {
            PreinvoiceDraftReservation::create([
                'token' => $token, 'user_id' => $this->actor->id, 'preinvoice_order_id' => $order->id,
                'product_id' => $this->productId, 'variant_id' => $this->variantId,
                'source_warehouse_id' => $source, 'quantity' => $quantity,
                'reservation_scope' => 'official', 'expires_at' => $order->stock_frozen_until,
            ]);
        }

        return $order;
    }

    private function assertStock(int $central, int $showroom): void
    {
        $this->assertSame($central, WarehouseStockService::available($this->central, $this->productId, $this->variantId));
        $this->assertSame($showroom, WarehouseStockService::available($this->showroom, $this->productId, $this->variantId));
    }

    public function test_stocktake_releases_each_source_of_the_same_variant_to_its_own_warehouse(): void
    {
        $order = $this->mixedOrder();
        $result = app(InventoryCountFreezeService::class)->activate([], false, $this->actor, null, [$this->productId]);

        $this->assertSame(5, $result['released_quantity']);
        $this->assertSame(PreinvoiceOrder::STATUS_DRAFT, $order->fresh()->status);
        $this->assertSame(2, PreinvoiceDraftReservation::where('release_reason', 'stocktake_freeze')->count());
        $this->assertStock(7, 8);
    }

    public function test_disconnected_session_returns_showroom_stock_once_without_crediting_central(): void
    {
        $reservation = PreinvoiceDraftReservation::create([
            'token' => (string) Str::uuid(), 'user_id' => $this->actor->id,
            'product_id' => $this->productId, 'variant_id' => $this->variantId,
            'source_warehouse_id' => $this->showroom, 'quantity' => 3,
            'reservation_scope' => 'temporary_online', 'last_seen_at' => now()->subMinutes(20),
            'expires_at' => now()->subMinutes(15),
        ]);
        $service = app(PreinvoiceDraftReservationService::class);
        $this->assertSame(3, $service->cleanupStaleTemporaryReservations()['released_quantity']);
        $this->assertSame('temporary_session_lost', $reservation->fresh()->release_reason);
        $this->assertSame(0, $service->cleanupStaleTemporaryReservations()['released_quantity']);
        $this->assertStock(5, 8);
    }

    public function test_stale_expiry_candidate_cannot_release_a_renewed_order_before_its_actual_deadline(): void
    {
        $candidate = $this->mixedOrder();
        $candidate->forceFill(['stock_frozen_until' => now()->subMinute()])->save();
        // A resubmission wins the lock after the scheduler selected the old candidate.
        $deadline = now()->addDay()->startOfSecond();
        $candidate->fresh()->forceFill(['stock_frozen_until' => $deadline])->save();
        $service = app(PreinvoiceReservationService::class);
        $result = $service->expirePreinvoiceReservations($candidate);

        $this->assertFalse($result['expired']);
        $this->assertSame(0, $result['released_quantity']);
        $this->assertSame(PreinvoiceOrder::STATUS_PENDING_FINANCE, $candidate->fresh()->status);
        $this->assertTrue($candidate->fresh()->stock_frozen_until->equalTo($deadline));
        $this->assertSame(0, $candidate->reviews()->count());
        $this->assertSame(2, PreinvoiceDraftReservation::whereNull('released_at')->count());
        $this->assertStock(5, 5);

        $this->travelTo($deadline);
        $expired = $service->expireOverdueReservations();
        $this->assertSame(1, $expired['expired_orders']);
        $this->assertSame(5, $expired['released_quantity']);
        $this->assertSame(0, $service->expireOverdueReservations()['expired_orders']);
        $this->assertSame(1, $candidate->reviews()->where('action', 'reservation_expired')->count());
        $this->assertStock(7, 8);
    }

    public function test_explicit_cancellation_can_still_release_an_unexpired_reservation_once(): void
    {
        $order = $this->mixedOrder();
        $service = app(PreinvoiceReservationService::class);
        $this->assertSame(5, $service->releaseOfficialReservationsForOrder($order, 'cancelled')['released_quantity']);
        $this->assertSame(0, $service->releaseOfficialReservationsForOrder($order, 'cancelled')['released_quantity']);
        $this->assertStock(7, 8);
    }

    public function test_expiry_skips_inconsistent_legacy_orders_instead_of_changing_their_stock(): void
    {
        $noDeadline = $this->mixedOrder();
        $noDeadline->forceFill(['stock_frozen_until' => null])->save();
        $alreadyReleased = $this->mixedOrder();
        $alreadyReleased->forceFill(['stock_frozen_until' => now()->subMinute(), 'stock_released_at' => now()])->save();

        $service = app(PreinvoiceReservationService::class);
        $this->assertFalse($service->expirePreinvoiceReservations($noDeadline)['expired']);
        $this->assertFalse($service->expirePreinvoiceReservations($alreadyReleased)['expired']);
        $this->assertSame(0, $service->expireOverdueReservations()['expired_orders']);
        $this->assertSame(4, PreinvoiceDraftReservation::whereNull('released_at')->count());
        $this->assertStock(5, 5);
    }
}
