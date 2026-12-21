<?php

namespace Tests\Feature;

use App\Services\InvoiceReturnLines;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class InvoiceReturnLinesTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        DB::statement("CREATE TABLE invoices (id INTEGER PRIMARY KEY, customer_id INTEGER DEFAULT 10,
            status TEXT DEFAULT 'shipped', cancelled_at TEXT)");
        DB::statement('CREATE TABLE invoice_items (id INTEGER PRIMARY KEY, invoice_id INTEGER, product_id INTEGER DEFAULT 5,
            variant_id INTEGER DEFAULT 8)');
        DB::statement("CREATE TABLE sales_return_documents (id INTEGER PRIMARY KEY, document_number TEXT, reference_number TEXT,
            invoice_id INTEGER DEFAULT 1, customer_id INTEGER DEFAULT 10, source_type TEXT DEFAULT 'internal_invoice',
            status TEXT DEFAULT 'applied', return_flow TEXT, cancelled_at TEXT, return_reason TEXT,
            created_at TEXT DEFAULT '2026-11-25', applied_at TEXT DEFAULT '2026-12-10')");
        DB::statement("CREATE TABLE sales_return_document_items (document_id INTEGER, invoice_item_id INTEGER DEFAULT 11,
            product_id INTEGER DEFAULT 5, product_variant_id INTEGER DEFAULT 8, item_source TEXT DEFAULT 'invoice_item',
            item_condition TEXT DEFAULT 'healthy', return_quantity INTEGER DEFAULT 2, refund_unit_price INTEGER DEFAULT 150,
            refund_amount INTEGER DEFAULT 301, product_name_snapshot TEXT, variant_name_snapshot TEXT)");
        DB::statement("CREATE TABLE warehouse_transfers (id INTEGER PRIMARY KEY, reference TEXT, customer_id INTEGER DEFAULT 10,
            related_invoice_id INTEGER DEFAULT 1, voucher_type TEXT DEFAULT 'customer_return', return_type TEXT DEFAULT 'internal_invoice',
            to_warehouse_id INTEGER DEFAULT 1, created_at TEXT DEFAULT '2026-11-20', transferred_at TEXT DEFAULT '2026-11-22')");
        DB::statement("CREATE TABLE warehouse_transfer_items (warehouse_transfer_id INTEGER, invoice_item_id INTEGER DEFAULT 11,
            product_id INTEGER DEFAULT 5, product_variant_id INTEGER DEFAULT 8, quantity INTEGER DEFAULT 3,
            unit_price INTEGER DEFAULT 120, line_total INTEGER DEFAULT 359, destination_warehouse_id INTEGER,
            return_kind TEXT, variant_name TEXT DEFAULT 'Old black')");
        DB::statement('CREATE TABLE warehouses (id INTEGER PRIMARY KEY, name TEXT, type TEXT)');
        DB::statement('CREATE TABLE products (id INTEGER PRIMARY KEY, name TEXT)');
        DB::statement('CREATE TABLE product_variants (id INTEGER PRIMARY KEY, variant_name TEXT)');
        DB::statement("INSERT INTO product_variants VALUES (8,'Current variant')");
        DB::statement("INSERT INTO warehouses VALUES (1,'مرکزی','central'),(2,'مرجوعی','return'),(3,'مرجوعی قدیم',NULL)");
        DB::statement("INSERT INTO products VALUES (5,'Current item')");
        DB::statement('INSERT INTO invoices (id) VALUES (1),(2),(3),(4)');
        DB::statement("UPDATE invoices SET status='collecting' WHERE id=3");
        DB::statement("UPDATE invoices SET cancelled_at='2026-12-01' WHERE id=4");
        DB::statement('INSERT INTO invoice_items (id, invoice_id) VALUES (11,1),(12,2),(13,3),(14,4),(15,1)');
    }

    private function document(int $id, array $fields = [], array $lines = [[]]): void
    {
        DB::table('sales_return_documents')->insert(['id' => $id, 'document_number' => '00'.$id] + $fields);
        foreach ($lines as $line) {
            DB::table('sales_return_document_items')->insert(['document_id' => $id] + $line);
        }
    }

    private function transfer(int $id, array $fields = [], array $lines = [[]]): void
    {
        DB::table('warehouse_transfers')->insert(['id' => $id] + $fields);
        foreach ($lines as $line) {
            DB::table('warehouse_transfer_items')->insert(['warehouse_transfer_id' => $id] + $line);
        }
    }

    public function test_it_uses_the_posted_amount_and_final_condition_of_each_split_return(): void
    {
        $this->document(1, ['return_reason' => 'warranty'], [
            ['product_name_snapshot' => 'Recorded', 'variant_name_snapshot' => 'Blue'],
            ['item_condition' => 'damaged', 'refund_amount' => 130],
            ['item_condition' => null, 'refund_amount' => 80],
        ]);
        $this->document(2, ['applied_at' => null], [['refund_amount' => 5_000_000_001]]);
        $rows = (new InvoiceReturnLines)->forInvoices([1, 1, 0]);
        $this->assertCount(4, $rows);
        $this->assertSame([
            'invoice_id' => 1, 'invoice_item_id' => 11, 'source' => 'document', 'document_id' => 1,
            'number' => '001', 'date' => '2026-12-10', 'condition' => 'healthy', 'quantity' => 2,
            'amount' => 301, 'product' => 'Recorded', 'variant' => 'Blue',
        ], $rows[0]);
        $this->assertSame(['healthy', 'damaged', 'unknown', 'healthy'], array_column($rows, 'condition'));
        $this->assertSame('2026-11-25', $rows[3]['date']);
        $this->assertSame(5_000_000_001, $rows[3]['amount']);
        $this->assertSame('Current item', $rows[3]['product']);
        $this->assertSame('Current variant', $rows[3]['variant']);
    }

    public function test_only_applied_physical_internal_rows_match_shipped_sales(): void
    {
        $badHeaders = [
            ['status' => 'draft'], ['status' => 'cancelled'], ['status' => 'pending_warehouse'],
            ['cancelled_at' => '2026-11-29'], ['return_flow' => 'financial_only'], ['source_type' => 'sazeh_hesab'],
            ['source_type' => 'consolidated_history'], ['status' => 'consolidated'], ['customer_id' => 11],
            ['invoice_id' => 2], ['invoice_id' => null, 'return_flow' => 'physical'],
        ];
        foreach ($badHeaders as $i => $header) {
            $this->document($i + 1, $header);
        }
        $this->document(20, [], [
            ['product_id' => 9], ['product_variant_id' => 9], ['return_quantity' => 0],
            ['item_source' => 'existing_product'], ['invoice_item_id' => null], ['invoice_item_id' => 999],
        ]);
        $this->document(21, ['invoice_id' => null, 'return_flow' => 'return_only'], [
            ['invoice_item_id' => 13], ['invoice_item_id' => 14], ['invoice_item_id' => 12],
        ]);
        $service = new InvoiceReturnLines;
        $this->assertSame([], $service->forInvoices([]));
        $this->assertSame([], $service->forInvoices([1, 3, 4]));
        $this->assertSame([2], array_column($service->forInvoices([1, 2, 3, 4]), 'invoice_id'));
    }

    public function test_a_migrated_voucher_only_supersedes_its_own_invoice_line(): void
    {
        $this->transfer(1, ['reference' => 'R1']);
        $this->document(2, ['invoice_id' => null, 'return_flow' => 'controlled_return', 'reference_number' => 'R1'], [
            ['invoice_item_id' => 11], ['invoice_item_id' => 12], ['invoice_item_id' => 15],
        ]);
        $this->transfer(3, ['reference' => '']);
        $this->document(4, ['reference_number' => ' ']);
        $rows = (new InvoiceReturnLines)->forInvoices([1, 2]);
        $this->assertCount(5, $rows);
        $this->assertEqualsCanonicalizing([11, 11, 11, 12, 15], array_column($rows, 'invoice_item_id'));
        $this->assertSame(2 * 359 + 3 * 301, array_sum(array_column($rows, 'amount')));
    }

    public function test_legacy_rows_preserve_explicit_condition_and_use_warehouse_only_as_a_fallback(): void
    {
        $this->transfer(1, ['reference' => 'VH-02', 'to_warehouse_id' => 2], [
            ['return_kind' => 'healthy'], ['destination_warehouse_id' => 1, 'return_kind' => 'damaged'],
            ['destination_warehouse_id' => 1, 'line_total' => null], [], ['destination_warehouse_id' => 3],
        ]);
        $this->transfer(2, ['to_warehouse_id' => null, 'transferred_at' => null]);
        $rows = (new InvoiceReturnLines)->forInvoices([1]);
        $this->assertSame(['healthy', 'damaged', 'healthy', 'damaged', 'damaged', 'unknown'], array_column($rows, 'condition'));
        $this->assertSame(360, $rows[2]['amount']);
        $this->assertSame('2026-11-22', $rows[0]['date']);
        $this->assertSame('2026-11-20', $rows[5]['date']);
        $this->assertSame('VH-02', $rows[0]['number']);
    }

    public function test_legacy_missing_invoice_item_id_requires_an_exact_invoice_and_sku_without_multiplication(): void
    {
        $this->transfer(1, ['reference' => 'old', 'customer_id' => null, 'return_type' => null], [
            ['invoice_item_id' => null], ['invoice_item_id' => null, 'product_variant_id' => 9],
            ['invoice_item_id' => null, 'product_id' => 9], ['invoice_item_id' => 999], ['quantity' => 0],
            ['invoice_item_id' => 12], ['product_variant_id' => 9], ['product_id' => 6],
        ]);
        $this->document(2, ['reference_number' => 'old']);
        foreach ([['customer_id' => 11], ['voucher_type' => 'sale'], ['return_type' => 'external_manual'],
            ['related_invoice_id' => 3], ['related_invoice_id' => 4], ['related_invoice_id' => null]] as $i => $header) {
            $this->transfer($i + 3, $header, [['invoice_item_id' => null]]);
        }
        $this->transfer(10, ['related_invoice_id' => null], [['invoice_item_id' => 12]]);
        $rows = (new InvoiceReturnLines)->forInvoices([1, 2, 3, 4]);
        $this->assertSame([1, 2], array_column($rows, 'invoice_id'));
        $this->assertSame([null, 12], array_column($rows, 'invoice_item_id'));
        $this->assertSame(['legacy', 'legacy'], array_column($rows, 'source'));
        $this->assertSame('Current item', $rows[0]['product']);
    }

    public function test_a_large_list_is_batched_and_a_repeated_invoice_is_only_counted_once(): void
    {
        $this->document(1);
        DB::enableQueryLog();
        $rows = (new InvoiceReturnLines)->forInvoices([...range(1, 1050), 1]);
        $this->assertCount(1, $rows);
        $this->assertLessThanOrEqual(10, count(DB::getQueryLog()));
    }
}
