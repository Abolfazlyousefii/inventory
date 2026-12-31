<?php

namespace Tests\Feature;

use App\Models\Warehouse;
use App\Services\InventoryCountFreezeService;
use App\Services\WarehouseStockService;
use App\Support\ReservationSideEffects;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Tests\TestCase;

class ReservationReadScopeTest extends TestCase
{
    use RefreshDatabase;

    public function test_inactive_fence_and_warehouse_are_read_once_per_attempt_and_reset_on_rollback(): void
    {
        $id = WarehouseStockService::centralWarehouseId();
        $freeze = app(InventoryCountFreezeService::class);
        $reads = ['warehouses' => 0, 'inventory_count_freezes' => 0];
        DB::listen(static function ($event) use (&$reads) {
            foreach ($reads as $table => $count) {
                if (str_contains($event->sql, 'from "'.$table.'"')) {
                    $reads[$table]++;
                }
            }
        });

        try {
            ReservationSideEffects::transaction(function () use ($freeze, $id) {
                $this->assertSame($id, WarehouseStockService::centralWarehouseId());
                ReservationSideEffects::transaction(function () use ($freeze, $id) {
                    for ($i = 1; $i <= 12; $i++) {
                        $freeze->assertProduct($i, $id);
                        $this->assertSame($id, WarehouseStockService::centralWarehouseId());
                    }
                });
                throw new RuntimeException('test rollback');
            });
        } catch (RuntimeException $exception) {
            $this->assertSame('test rollback', $exception->getMessage());
        }

        $this->assertSame(['warehouses' => 1, 'inventory_count_freezes' => 1], $reads);
        Warehouse::whereKey($id)->update(['name' => 'previous central']);
        DB::table('inventory_count_freezes')->where('id', 1)->update(['enabled' => true, 'all_products' => true]);
        $this->assertNotSame($id, WarehouseStockService::centralWarehouseId());
        $this->expectException(ValidationException::class);
        ReservationSideEffects::transaction(fn () => $freeze->assertProduct(1));
    }

    public function test_exclusive_freeze_change_is_seen_inside_the_same_attempt(): void
    {
        $freeze = app(InventoryCountFreezeService::class);
        $this->expectException(ValidationException::class);
        ReservationSideEffects::transaction(function () use ($freeze) {
            $freeze->assertProduct(1);
            $freeze->state(true);
            DB::table('inventory_count_freezes')->where('id', 1)->update(['enabled' => true, 'all_products' => true]);
            $freeze->assertProduct(1);
        });
    }

    public function test_rolled_back_inner_warehouse_id_is_not_reused_by_the_parent_or_next_attempt(): void
    {
        $id = WarehouseStockService::centralWarehouseId();
        ReservationSideEffects::transaction(function () use ($id) {
            try {
                ReservationSideEffects::transaction(function () use ($id) {
                    Warehouse::whereKey($id)->update(['name' => 'nested rename']);
                    $temporary = WarehouseStockService::centralWarehouseId();
                    $this->assertNotSame($id, $temporary);
                    $this->assertSame($temporary, WarehouseStockService::centralWarehouseId());
                    throw new RuntimeException('rollback inner');
                });
            } catch (RuntimeException $exception) {
                $this->assertSame('rollback inner', $exception->getMessage());
            }
            $this->assertSame($id, WarehouseStockService::centralWarehouseId());
        });
        $this->assertSame($id, WarehouseStockService::centralWarehouseId());
    }
}
