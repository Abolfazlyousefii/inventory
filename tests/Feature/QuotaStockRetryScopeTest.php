<?php

namespace Tests\Feature;

use App\Exceptions\WeeklyQuotaSnapshotConflict;
use App\Models\{User, Warehouse, WarehouseSalesLimitRule, WarehouseStock};
use App\Services\{WarehouseStockService, WeeklySalesQuotaPeriod};
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\{DB, Http};
use Illuminate\Support\Str;
use PDOException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

require_once getcwd().'/tests/Support/LargePayloadFixtures.php';

final class QuotaStockRetryScopeTest extends TestCase
{
    private array $row;
    private int $central;

    protected function setUp(): void
    {
        parent::setUp();
        // Exercise real outer transactions. A test-wide transaction would hide the retry boundary.
        $this->assertSame('sqlite', DB::connection()->getDriverName());
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());
        $this->assertSame(0, DB::transactionLevel());
        Http::preventStrayRequests();
        config(['services.request_driven_site_stock' => false, 'app.timezone' => 'Asia/Tehran']);
        $this->artisan('migrate', ['--force' => true])->assertExitCode(0);
        $this->travelTo(now()->setDate(2026, 12, 26)->setTime(0, 0, 1));
        $this->row = largePayloadProducts(1)[0];
        $this->central = WarehouseStockService::centralWarehouseId();
    }

    private function weeklyRule(string $state = 'active'): WarehouseSalesLimitRule
    {
        $actor = User::factory()->create();
        return WarehouseSalesLimitRule::create([
            'request_key' => (string) Str::uuid(), 'target_name' => 'Weekly stock retry scope',
            'settings' => [
                'level' => WeeklySalesQuotaPeriod::LEVEL, 'scope' => 'customer', 'period' => 'week',
                'allocation' => 'each', 'mode' => 'percent', 'percent_bps' => 3000, 'minimum' => 0,
                'weekly_starts_at' => ($state === 'future' ? now()->addWeek() : now())->toDateTimeString(),
            ],
            'snapshot' => [], 'version' => 1, 'enabled_at' => $state === 'disabled' ? null : now(),
            'archived_at' => $state === 'archived' ? now() : null,
            'created_by' => $actor->id, 'updated_by' => $actor->id,
        ]);
    }

    private function quantity(): int
    {
        return (int) WarehouseStock::where('warehouse_id', $this->central)
            ->where('product_variant_id', $this->row['variety_id'])->value('quantity');
    }

    private static function conflict(string $sql, int $number): QueryException
    {
        $cause = new PDOException('Record has changed since last read in table');
        $cause->errorInfo = ['HY000', $number, $cause->getMessage()];
        return new QueryException('sqlite', $sql, [], $cause);
    }

    public static function ordinaryWrites(): array
    {
        return [
            'set, unrelated stock write' => [false, false],
            'change, unrelated stock write' => [true, false],
            'set, weekly rule but ordinary stock write' => [false, true],
            'change, weekly rule but ordinary stock write' => [true, true],
        ];
    }

    #[DataProvider('ordinaryWrites')]
    public function test_unrelated_database_contention_does_not_repeat_the_write(bool $change, bool $weekly): void
    {
        if ($weekly) $this->weeklyRule();
        $attempts = 0;
        DB::connection()->beforeExecuting(function ($sql) use (&$attempts) {
            if (str_starts_with($sql, 'update "warehouse_stocks"') && ++$attempts === 1) {
                throw self::conflict($sql, 1020);
            }
        });
        try {
            if ($change) {
                WarehouseStockService::change($this->central, $this->row['id'], 5, $this->row['variety_id']);
            } else {
                WarehouseStockService::set($this->central, $this->row['id'], $this->row['variety_id'], 1100);
            }
            $this->fail('An unrelated update was silently retried.');
        } catch (QueryException $error) {
            $this->assertSame(1020, $error->errorInfo[1]);
        }
        $this->assertSame(1, $attempts);
        $this->assertSame(1000, $this->quantity());
    }

    public static function outOfScope(): array
    {
        return [['none'], ['disabled'], ['archived'], ['future'], ['showroom'], ['unsellable']];
    }

    #[DataProvider('outOfScope')]
    public function test_excluded_receipt_skips_the_snapshot_lock(string $scope): void
    {
        $warehouse = $this->central;
        if ($scope === 'showroom') {
            $warehouse = Warehouse::firstOrCreate(['type' => 'showroom'], ['name' => 'Showroom', 'is_active' => true])->id;
        }
        WarehouseStockService::set($warehouse, $this->row['id'], $this->row['variety_id'], 0);
        if ($scope !== 'none') $this->weeklyRule($scope);
        if ($scope === 'unsellable') {
            DB::table('products')->where('id', $this->row['id'])->update(['is_sellable' => false]);
        }
        $reads = 0;
        DB::connection()->beforeExecuting(function ($sql, $bindings) use (&$reads) {
            if (str_contains($sql, 'warehouse_sales_limit_periods') && in_array('building', $bindings, true)) {
                ++$reads;
            }
        });
        $stock = WarehouseStockService::set($warehouse, $this->row['id'], $this->row['variety_id'], 80);
        $this->assertSame(0, $reads);
        $this->assertSame(80, (int) $stock->quantity);
        $this->assertDatabaseCount('warehouse_sales_limit_period_items', 0);
    }

    public static function firstEntries(): array
    {
        return [
            'one snapshot conflict' => [1020, 1, 2, true],
            'persistent snapshot conflict' => [1020, 5, 3, false],
            'different error on the same query' => [1205, 1, 1, false],
        ];
    }

    #[DataProvider('firstEntries')]
    public function test_only_specific_first_entry_conflicts_retry(int $code, int $failures, int $expected, bool $success): void
    {
        WarehouseStockService::set($this->central, $this->row['id'], $this->row['variety_id'], 0);
        $this->weeklyRule();
        $reads = 0;
        DB::connection()->beforeExecuting(function ($sql, $bindings) use (&$reads, $code, $failures) {
            if (str_contains($sql, 'warehouse_sales_limit_periods') && in_array('building', $bindings, true)
                && ++$reads <= $failures) {
                throw self::conflict($sql, $code);
            }
        });
        try {
            WarehouseStockService::change($this->central, $this->row['id'], 80, $this->row['variety_id']);
            $this->assertTrue($success);
        } catch (WeeklyQuotaSnapshotConflict|QueryException $error) {
            $this->assertFalse($success);
            $this->assertInstanceOf($code === 1020 ? WeeklyQuotaSnapshotConflict::class : QueryException::class, $error);
        }
        $this->assertSame($expected, $reads);
        $this->assertSame($success ? 80 : 0, $this->quantity());
        $this->assertSame(0, DB::transactionLevel());
    }

    public function test_a_callback_failure_after_commit_cannot_apply_a_delta_twice(): void
    {
        $callbacks = 0;
        DB::connection()->beforeExecuting(function ($sql) use (&$callbacks) {
            if (str_starts_with($sql, 'update "warehouse_stocks"')) {
                DB::afterCommit(function () use (&$callbacks) {
                    if (++$callbacks === 1) {
                        throw new WeeklyQuotaSnapshotConflict('Simulated separate callback failure');
                    }
                });
            }
        });
        try {
            WarehouseStockService::change($this->central, $this->row['id'], 5, $this->row['variety_id']);
            $this->fail('A callback error must reach the caller.');
        } catch (WeeklyQuotaSnapshotConflict $error) {
            $this->assertSame(1, $callbacks);
            $this->assertSame(1005, $this->quantity());
        }
    }

    public function test_a_nested_write_cannot_retry_its_parent_transaction(): void
    {
        $attempts = 0;
        DB::connection()->beforeExecuting(function ($sql) use (&$attempts) {
            if (str_starts_with($sql, 'update "warehouse_stocks"') && ++$attempts === 1) {
                throw new WeeklyQuotaSnapshotConflict('Nested transaction conflict');
            }
        });
        try {
            DB::transaction(function () {
                WarehouseStockService::change($this->central, $this->row['id'], 5, $this->row['variety_id']);
            });
            $this->fail('The transaction owner must see the conflict.');
        } catch (WeeklyQuotaSnapshotConflict $error) {
            $this->assertSame(1, $attempts);
            $this->assertSame(1000, $this->quantity());
            $this->assertSame(0, DB::transactionLevel());
        }
    }
}
