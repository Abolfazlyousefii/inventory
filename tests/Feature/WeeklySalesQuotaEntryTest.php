<?php

namespace Tests\Feature;

use App\Models\{Category, Product, ProductVariant, User, Warehouse, WarehouseSalesLimitRule};
use App\Services\{ProductSalesStatusBulkService, ProductSalesStatusService, WarehouseStockService, WeeklySalesQuotaPeriod};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

class WeeklySalesQuotaEntryTest extends TestCase
{
    use RefreshDatabase;

    private User $actor;
    private Product $product;
    private ProductVariant $variant;
    private int $central;
    private int $periodId;

    protected function setUp(): void
    {
        parent::setUp();
        Http::fake();
        config(['services.request_driven_site_stock' => false]);
        $this->travelTo(now()->setDate(2026, 12, 15)->setTime(16, 0));
        $this->actor = User::factory()->create();
        $this->central = Warehouse::firstOrCreate(['type' => 'central'], ['name' => 'انبار مرکزی', 'is_active' => true])->id;
        $this->product = Product::withoutEvents(fn () => Product::create([
            'category_id' => Category::create(['name' => 'سهمیه'])->id, 'name' => 'گارد',
            'sku' => 'ENTRY-P', 'price' => 1000, 'is_sellable' => true,
        ]));
        $this->variant = ProductVariant::withoutEvents(fn () => ProductVariant::create([
            'product_id' => $this->product->id, 'variant_name' => 'مدل اول', 'variant_code' => 'ENTRY-V',
            'sell_price' => 1000, 'is_active' => true, 'sales_enabled' => true,
        ]));
    }

    private function startPeriod(int $stock): void
    {
        DB::table('warehouse_stocks')->insert([
            'warehouse_id' => $this->central, 'product_id' => $this->product->id,
            'product_variant_id' => $this->variant->id, 'quantity' => $stock,
        ]);
        $rule = WarehouseSalesLimitRule::create([
            'request_key' => (string) Str::uuid(), 'target_name' => 'تمام تنوع‌های قابل فروش انبار مرکزی',
            'settings' => [
                'level' => WeeklySalesQuotaPeriod::LEVEL, 'scope' => 'customer', 'period' => 'week',
                'allocation' => 'each', 'mode' => 'percent', 'percent_bps' => 3000, 'minimum' => 0,
                'start_mode' => 'now', 'weekly_starts_at' => now()->toDateTimeString(),
            ],
            'snapshot' => [], 'version' => 1, 'enabled_at' => now(),
            'created_by' => $this->actor->id, 'updated_by' => $this->actor->id,
        ]);
        $service = app(WeeklySalesQuotaPeriod::class);
        $service->prepareActive();
        $period = $service->current($rule);
        $this->assertSame('ready', $period?->status);
        $this->periodId = $period->id;
    }

    private function basis(): ?object
    {
        return DB::table('warehouse_sales_limit_period_items')->where('period_id', $this->periodId)
            ->where('variant_id', $this->variant->id)->first();
    }

    private function changeStatus(string $action): void
    {
        app(ProductSalesStatusService::class)->change(
            $this->product->id, $action, 'variants', [$this->variant->id],
            $action === 'activate' ? 'restocked' : 'management_decision', null, $this->actor
        );
    }

    public function test_variant_becoming_sellable_freezes_existing_stock_only_once(): void
    {
        $this->changeStatus('deactivate');
        $this->startPeriod(98);
        $this->assertNull($this->basis());
        $this->changeStatus('activate');
        $this->assertSame('sales_enabled', $this->basis()?->capture_source);
        $this->assertSame(98, (int) $this->basis()->base_quantity);

        $this->changeStatus('deactivate');
        WarehouseStockService::change($this->central, $this->product->id, 100, $this->variant->id);
        $this->changeStatus('activate');
        $this->assertSame(98, (int) $this->basis()->base_quantity);
    }

    public function test_bulk_sales_activation_captures_at_execution_only(): void
    {
        $service = app(ProductSalesStatusBulkService::class);
        $ids = [$this->product->id];
        $preview = $service->preview($ids, 'deactivate', 'multiple_products');
        $service->execute($ids, 'deactivate', 'multiple_products', 'management_decision', null, $this->actor, $preview['preview_token']);

        $this->startPeriod(20);
        $preview = $service->preview($ids, 'activate', 'multiple_products');
        $this->assertNull($this->basis());
        WarehouseStockService::change($this->central, $this->product->id, 7, $this->variant->id);
        $service->execute($ids, 'activate', 'multiple_products', 'restocked', null, $this->actor, $preview['preview_token']);
        $this->assertSame('sales_enabled', $this->basis()?->capture_source);
        $this->assertSame(27, (int) $this->basis()->base_quantity);
    }

    public function test_first_positive_central_stock_is_fixed_across_later_restock_and_rollback(): void
    {
        $this->startPeriod(0);
        $this->assertSame('initial_activation', $this->basis()?->capture_source);
        $showroom = Warehouse::create(['type' => 'showroom', 'name' => 'شوروم', 'is_active' => true]);
        WarehouseStockService::change($showroom->id, $this->product->id, 55, $this->variant->id);
        $this->assertSame(0, (int) $this->basis()->base_quantity);
        DB::beginTransaction();
        try {
            WarehouseStockService::change($this->central, $this->product->id, 5, $this->variant->id);
            $this->assertSame(5, (int) $this->basis()->base_quantity);
        } finally {
            DB::rollBack();
        }
        $this->assertSame(0, (int) $this->basis()->base_quantity);
        WarehouseStockService::change($this->central, $this->product->id, 12, $this->variant->id);
        $this->assertSame('first_stock', $this->basis()?->capture_source);
        WarehouseStockService::change($this->central, $this->product->id, -12, $this->variant->id);
        WarehouseStockService::change($this->central, $this->product->id, 100, $this->variant->id);
        $this->assertSame(12, (int) $this->basis()->base_quantity);
    }
}
