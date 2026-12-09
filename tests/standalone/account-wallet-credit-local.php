<?php

/**
 * Local cross-schema settlement and released wallet credit regression test. Uses two uniquely named disposable
 * databases, not the existing application tables. No gateway/API calls.
 */
use App\Models\Inventory\Customer;
use App\Models\Order;
use App\Models\Transaction;
use App\Services\Inventory\InventoryAccountSettlement;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

if (PHP_SAPI !== 'cli' || PHP_OS_FAMILY !== 'Windows' || ($argv[1] ?? '') !== '--local-disposable') {
    fwrite(STDERR, "Local Windows only. Explicit --local-disposable required.\n");
    exit(1);
}

require dirname(__DIR__, 2).'/vendor/autoload.php';
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$created = [];
$admin = null;
$exitCode = 0;
$original = [];
$check = static function (bool $ok, string $message): void {
    if (!$ok) throw new RuntimeException($message);
};

try {
    $check(config('database.default') === 'mysql', 'Expected default mysql connection.');
    foreach (['mysql' => 'ariyajan_site', 'inv' => 'ariyajan_inv'] as $name => $expected) {
        $original[$name] = config('database.connections.'.$name);
        $cfg = $original[$name];
        $check(($cfg['driver'] ?? null) === 'mysql' && ($cfg['host'] ?? null) === '127.0.0.1'
            && (string) ($cfg['port'] ?? '') === '3306' && ($cfg['database'] ?? null) === $expected
            && empty($cfg['url']) && empty($cfg['unix_socket']) && empty($cfg['prefix'])
            && empty($cfg['read']) && empty($cfg['write']), 'Unexpected local connection settings: '.$name);
        $identity = DB::connection($name)->selectOne('SELECT @@hostname AS host, DATABASE() AS db', [], false);
        $check(strcasecmp((string) $identity->host, (string) gethostname()) === 0
            && $identity->db === $expected, 'Database is not the expected local Windows server: '.$name);
    }

    $admin = DB::connection('inv')->getPdo();
    $suffix = bin2hex(random_bytes(6));
    $schemas = ['mysql' => 'aria_smoke_site_'.$suffix, 'inv' => 'aria_smoke_inv_'.$suffix];
    foreach ($schemas as $name => $schema) {
        $admin->exec('CREATE DATABASE `'.$schema.'` CHARACTER SET utf8mb4');
        $created[] = $schema;
        config(['database.connections.'.$name.'.database' => $schema]);
        DB::purge($name);
        $check(DB::connection($name)->selectOne('SELECT DATABASE() AS db', [], false)->db === $schema,
            'Failed to select disposable schema.');
    }
    $site = DB::connection('mysql');
    $inv = DB::connection('inv');
    $site->statement('CREATE TABLE gateways (id BIGINT UNSIGNED PRIMARY KEY) ENGINE=InnoDB');
    $site->statement('CREATE TABLE orders (id BIGINT UNSIGNED PRIMARY KEY, user_id BIGINT UNSIGNED NOT NULL, price BIGINT NOT NULL, shipping_cost BIGINT NOT NULL DEFAULT 0, reserve TINYINT NOT NULL DEFAULT 0, status VARCHAR(32) NOT NULL, updated_at DATETIME NULL) ENGINE=InnoDB');
    $site->statement('CREATE TABLE transactions (id BIGINT UNSIGNED PRIMARY KEY, user_id BIGINT UNSIGNED NOT NULL, gateway_id BIGINT UNSIGNED NOT NULL, amount BIGINT NOT NULL, status TINYINT NOT NULL DEFAULT 0, traceNumber VARCHAR(100) NULL, inventory_account_state VARCHAR(16) NULL, transactionable_type VARCHAR(100) NOT NULL, transactionable_id BIGINT UNSIGNED NOT NULL, token VARCHAR(100) NULL, message VARCHAR(100) NULL, updated_at DATETIME NULL, created_at DATETIME NULL) ENGINE=InnoDB');
    $inv->statement('CREATE TABLE customers (id BIGINT UNSIGNED PRIMARY KEY, site_customer_id BIGINT UNSIGNED NOT NULL, opening_balance BIGINT NOT NULL DEFAULT 0, deleted_at DATETIME NULL) ENGINE=InnoDB');
    $inv->statement('CREATE TABLE invoices (id BIGINT UNSIGNED PRIMARY KEY, customer_id BIGINT UNSIGNED NOT NULL, external_order_id BIGINT UNSIGNED NULL, status VARCHAR(64) NOT NULL, shipping_price BIGINT NOT NULL DEFAULT 0) ENGINE=InnoDB');
    $inv->statement('CREATE TABLE customer_ledgers (id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, customer_id BIGINT UNSIGNED NOT NULL, type VARCHAR(10) NOT NULL, amount BIGINT NOT NULL, reference_type VARCHAR(100) NULL, reference_id BIGINT UNSIGNED NULL, note TEXT NULL, created_at DATETIME NULL, updated_at DATETIME NULL, INDEX ref_idx (reference_type, reference_id)) ENGINE=InnoDB');
    $site->table('gateways')->insert(['id' => 1]);
    $service = app(InventoryAccountSettlement::class);
    $ledger = fn (int $id) => $inv->table('customer_ledgers')->where('customer_id', $id);
    $balance = fn (int $id): int => (int) Customer::query()->findOrFail($id)->balance_rial;
    $fixture = function (int $id, int $opening, int $receipt, int $price = 21_000) use ($site, $inv): array {
        $inv->table('customers')->insert(['id' => $id, 'site_customer_id' => $id, 'opening_balance' => $opening]);
        $site->table('orders')->insert(['id' => $id, 'user_id' => $id, 'price' => $price, 'status' => 'unpaid']);
        $transaction = null;
        if ($receipt > 0) {
            $site->table('transactions')->insert(['id' => $id, 'user_id' => $id, 'gateway_id' => 1,
                'amount' => $receipt, 'transactionable_type' => Order::class, 'transactionable_id' => $id]);
            $transaction = Transaction::query()->findOrFail($id);
        }
        return [Order::query()->findOrFail($id), $transaction];
    };
    $expectRejected = function (callable $call, string $message) use ($check): void {
        try { $call(); } catch (RuntimeException $e) {
            $check(str_contains($e->getMessage(), $message), 'Unexpected rejection: '.$e->getMessage());
            return;
        }
        throw new RuntimeException('Expected rejection: '.$message);
    };
    foreach ([[1, 0, 21_000], [2, -150_000, 6_000], [3, -210_000, 0]] as [$id, $opening, $receipt]) {
        [$order, $tx] = $fixture($id, $opening, $receipt);
        if ($tx) {
            $service->markVerified($tx, 'synthetic-receipt-'.$id);
            $service->markVerified($tx, 'synthetic-receipt-'.$id);
            $check($tx->fresh()->inventory_account_state === 'verified', 'Verification not persisted.');
        }
        $check($service->settleOrder($order, $tx) === 'paid_now', 'Settlement failed: '.$id);
        $check($service->settleOrder($order, $tx) === 'already_paid', 'Retry failed: '.$id);
        $check($order->fresh()->status === 'paid' && $balance($id) === 0, 'Incorrect status or balance: '.$id);
        $check((int) $ledger($id)->where('type', 'credit')->sum('amount') === $receipt * 10, 'Incorrect cash receipt: '.$id);
        $check($ledger($id)->where('type', 'credit')->count() === ($receipt ? 1 : 0), 'Duplicate receipt: '.$id);
        $check($ledger($id)->where('type', 'debit')->count() === 1 && (int) $ledger($id)->where('type', 'debit')->sum('amount') === 210_000, 'Duplicate or incorrect allocation: '.$id);
        if ($tx) $check($tx->fresh()->inventory_account_state === 'posted', 'Posting state not saved.');
        echo 'PASS '.([1 => 'full gateway payment and retry', 2 => 'mixed account credit and receipt', 3 => 'credit-only payment'][$id]).PHP_EOL;
    }
    [$order, $tx] = $fixture(4, 0, 21_000);
    $expectRejected(fn () => $service->settleOrder($order, $tx), 'Unverified or mismatched gateway receipt');
    $expectRejected(fn () => $service->markVerified($tx, 'synthetic-receipt-1'), 'already been verified');
    $check($ledger(4)->count() === 0 && $order->fresh()->status === 'unpaid', 'Invalid receipt produced financial effect.');
    echo 'PASS unverified and duplicate gateway receipt rejected'.PHP_EOL;

    [$order, $tx] = $fixture(5, 0, 21_000);
    $service->markVerified($tx, 'synthetic-receipt-5');
    // Force a reference conflict after receipt posting starts; the entire posting must roll back.
    $badId = $inv->table('customer_ledgers')->insertGetId(['customer_id' => 4, 'type' => 'debit', 'amount' => 210_000,
        'reference_type' => InventoryAccountSettlement::ALLOCATION, 'reference_id' => 5]);
    $expectRejected(fn () => $service->settleOrder($order, $tx), 'Conflicting ledger references');
    $check($ledger(5)->count() === 0 && $tx->fresh()->inventory_account_state === 'verified'
        && $order->fresh()->status === 'unpaid', 'Failed posting did not roll back.');
    $inv->table('customer_ledgers')->where('id', $badId)->delete();
    $check($service->settleOrder($order, $tx) === 'paid_now' && $balance(5) === 0, 'Verified receipt retry failed.');
    echo 'PASS atomic rollback and retry after durable verification'.PHP_EOL;

    // Simulate the invoice handoff; INV's importer itself is covered by its feature tests.
    $inv->table('invoices')->insert(['id' => 1, 'customer_id' => 1, 'external_order_id' => 1, 'status' => 'collecting']);
    $inv->table('customer_ledgers')->insert(['customer_id' => 1, 'type' => 'debit', 'amount' => 210_000,
        'reference_type' => 'App\\Models\\Invoice', 'reference_id' => 1]);
    $check($balance(1) === 0, 'Invoice handoff counted sale twice.');
    $inv->table('invoices')->where('id', 1)->update(['status' => 'not_shipped']);
    $check($balance(1) === -210_000, 'Cancelled sale did not release account credit.');
    echo 'PASS invoice handoff and cancellation balance on SITE'.PHP_EOL;
    // The wallet must reflect the very same effective ledger used for settlement.
    $wallet = Customer::query()->withBalance()->findOrFail(1);
    $check($wallet->wallet_balance === 21_000 && $wallet->usable_credit === 21_000
        && $wallet->balance_status === 'creditor', 'Released credit not visible in SITE wallet.');
    $check($wallet->ledgers()->effectiveForBalance()->where('type', 'debit')->count() === 0
        && $wallet->ledgers()->effectiveForBalance()->where('type', 'credit')->count() === 1,
        'Wallet history must retain the real receipt but not count the cancelled sale.');
    echo 'PASS released credit visible in wallet and effective history'.PHP_EOL;

    // Reuse the released credit on another order owned by the SAME customer.
    $site->table('orders')->insert(['id' => 101, 'user_id' => 1, 'price' => 12_000, 'status' => 'unpaid']);
    $next = Order::query()->findOrFail(101);
    $check($service->settleOrder($next) === 'paid_now', 'Released credit could not fund next order.');
    $check($service->settleOrder($next) === 'already_paid', 'Credit-only retry not idempotent.');
    $wallet = Customer::query()->withBalance()->findOrFail(1);
    $check($wallet->balance_rial === -90_000 && $wallet->wallet_balance === 9_000
        && $wallet->usable_credit === 9_000, 'Remaining wallet credit incorrect after reuse.');
    $check($site->table('transactions')->where('user_id', 1)->count() === 1
        && $ledger(1)->where('type', 'credit')->count() === 1
        && (int) $ledger(1)->where('type', 'credit')->sum('amount') === 210_000,
        'Reusing credit must not generate a new receipt.');
    $check($wallet->ledgers()->effectiveForBalance()->where('type', 'debit')->count() === 1
        && (int) $wallet->ledgers()->effectiveForBalance()->where('type', 'debit')->sum('amount') === 120_000,
        'Credit consumed more than once.');
    echo 'PASS released credit funds next purchase once'.PHP_EOL;
    echo 'All settlement smoke checks passed.'.PHP_EOL;
} catch (Throwable $e) {
    fwrite(STDERR, 'FAIL: '.$e->getMessage().PHP_EOL);
    $exitCode = 1;
} finally {
    foreach ($original as $name => $cfg) {
        DB::purge($name);
        config(['database.connections.'.$name => $cfg]);
    }
    foreach (array_reverse($created) as $schema) {
        try {
            $admin->exec('DROP DATABASE `'.$schema.'`');
            echo 'Removed disposable schema '.$schema.PHP_EOL;
        } catch (Throwable $e) {
            fwrite(STDERR, 'Cleanup failed for disposable schema '.$schema.'. Do not delete other schemas.'.PHP_EOL);
            $exitCode = 1;
        }
    }
}
exit($exitCode);
