<?php

namespace Tests\Feature;

use App\Models\PreinvoiceOrder;
use App\Services\ProductReportMetrics;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class ProductReportMetricsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        DB::statement("CREATE TABLE invoices (id INTEGER PRIMARY KEY, customer_id INTEGER DEFAULT 7,
            preinvoice_order_id INTEGER, status TEXT DEFAULT 'shipped', cancelled_at TEXT, created_at TEXT)");
        DB::statement('CREATE TABLE invoice_items (id INTEGER PRIMARY KEY, invoice_id INTEGER, product_id INTEGER, variant_id INTEGER)');
        foreach ([1 => 91, 2 => 92, 3 => null, 4 => 94] as $id => $order) {
            DB::table('invoices')->insert(['id' => $id, 'preinvoice_order_id' => $order, 'created_at' => '2026-12-10 15:00:00']);
            DB::table('invoice_items')->insert(['id' => $id + 10, 'invoice_id' => $id, 'product_id' => 80, 'variant_id' => 81]);
        }
    }

    private function returnTables(): void
    {
        DB::statement("CREATE TABLE sales_return_documents (id INTEGER PRIMARY KEY, customer_id INTEGER DEFAULT 7,
            invoice_id INTEGER DEFAULT 1, source_type TEXT DEFAULT 'internal_invoice', status TEXT DEFAULT 'applied',
            return_flow TEXT, cancelled_at TEXT, reference_number TEXT)");
        DB::statement("CREATE TABLE sales_return_document_items (document_id INTEGER, invoice_item_id INTEGER DEFAULT 11,
            product_id INTEGER DEFAULT 80, product_variant_id INTEGER DEFAULT 81, item_source TEXT DEFAULT 'invoice_item', return_quantity INTEGER DEFAULT 2)");
    }

    private function legacyTables(): void
    {
        DB::statement("CREATE TABLE warehouse_transfers (id INTEGER PRIMARY KEY, reference TEXT, customer_id INTEGER DEFAULT 7,
            related_invoice_id INTEGER DEFAULT 1, return_type TEXT DEFAULT 'internal_invoice', voucher_type TEXT DEFAULT 'customer_return')");
        DB::statement('CREATE TABLE warehouse_transfer_items (warehouse_transfer_id INTEGER, invoice_item_id INTEGER DEFAULT 11,
            product_id INTEGER DEFAULT 80, product_variant_id INTEGER DEFAULT 81, quantity INTEGER DEFAULT 3)');
    }

    public function test_incomplete_history_is_distinct_from_no_returns(): void
    {
        $this->assertNull((new ProductReportMetrics)->linkedReturns([11]));
        $this->returnTables();
        $this->assertSame([], (new ProductReportMetrics)->linkedReturns([11]));
    }

    public function test_only_applied_physical_internal_returns_match_the_exact_invoice_line(): void
    {
        $this->returnTables();
        $docs = [
            1 => [], 2 => ['status' => 'pending_warehouse'], 3 => ['status' => 'cancelled'],
            4 => ['status' => 'draft'], 5 => ['customer_id' => 30], 6 => ['invoice_id' => 2],
            7 => ['source_type' => 'sazeh_hesab'], 8 => ['source_type' => 'consolidated_history'],
            9 => ['return_flow' => 'financial_only'], 10 => ['cancelled_at' => '2026-12-10'],
            11 => ['invoice_id' => null], 12 => ['status' => 'consolidated'],
        ];
        foreach ($docs as $id => $properties) {
            DB::table('sales_return_documents')->insert(['id' => $id] + $properties);
            DB::table('sales_return_document_items')->insert(['document_id' => $id]);
        }
        foreach ([['product_variant_id' => 82], ['product_id' => 85], ['item_source' => 'existing_product'],
            ['return_quantity' => -5], ['invoice_item_id' => null]] as $line) {
            DB::table('sales_return_document_items')->insert(['document_id' => 1] + $line);
        }
        $metrics = new ProductReportMetrics;
        $this->assertSame([11 => 2], $metrics->linkedReturns([11, 12, 11]));
        $this->assertSame([], $metrics->linkedReturns([12]));
        DB::table('invoices')->where('id', 1)->update(['cancelled_at' => '2026-12-11']);
        $this->assertSame([], $metrics->linkedReturns([11]));
        DB::table('invoices')->where('id', 1)->update(['cancelled_at' => null, 'status' => 'collecting']);
        $this->assertSame([], $metrics->linkedReturns([11]));
    }

    public function test_partitioned_multi_invoice_returns_do_not_duplicate_linked_legacy_transfers(): void
    {
        $this->returnTables();
        $this->legacyTables();
        DB::table('sales_return_documents')->insert(['id' => 1, 'invoice_id' => null, 'return_flow' => 'controlled_return', 'reference_number' => 'R1']);
        foreach ([[11, 1], [11, 2], [12, 1], [12, 4]] as [$item, $qty]) {
            DB::table('sales_return_document_items')->insert(['document_id' => 1, 'invoice_item_id' => $item, 'return_quantity' => $qty]);
        }
        DB::table('warehouse_transfers')->insert(['id' => 1, 'reference' => 'R1']);
        DB::table('warehouse_transfer_items')->insert(['warehouse_transfer_id' => 1]);
        DB::table('warehouse_transfers')->insert(['id' => 2, 'reference' => 'R2']);
        DB::table('warehouse_transfer_items')->insert(['warehouse_transfer_id' => 2, 'quantity' => 1]);
        $metrics = new ProductReportMetrics;
        $this->assertEquals([11 => 4, 12 => 5], $metrics->linkedReturns([11, 12]));
        DB::enableQueryLog();
        $this->assertSame([12 => 5], $metrics->linkedReturns([12]));
        $this->assertCount(1, DB::getQueryLog());
    }

    public function test_legacy_only_returns_require_confirmed_reference_and_source_identity(): void
    {
        $this->legacyTables();
        foreach ([1 => [], 2 => ['return_type' => 'external_manual'], 3 => ['related_invoice_id' => 2],
            4 => ['voucher_type' => 'sale'], 5 => ['customer_id' => 2]] as $id => $properties) {
            DB::table('warehouse_transfers')->insert(['id' => $id] + $properties);
            DB::table('warehouse_transfer_items')->insert(['warehouse_transfer_id' => $id]);
        }
        $this->assertSame([11 => 3], (new ProductReportMetrics)->linkedReturns([11]));
    }

    public function test_latest_real_submission_precedes_invoice_and_excludes_drafts_or_unrelated_events(): void
    {
        DB::statement('CREATE TABLE preinvoice_order_reviews (preinvoice_order_id INTEGER, action TEXT, created_at TEXT)');
        DB::statement('CREATE TABLE activity_logs (subject_type TEXT, subject_id INTEGER, action TEXT, occurred_at TEXT)');
        DB::statement('CREATE TABLE customer_sale_approvals (preinvoice_order_id INTEGER, submitted_at TEXT)');
        foreach (['2026-12-04', '2026-12-07', '2026-12-11'] as $date) {
            DB::table('preinvoice_order_reviews')->insert(['preinvoice_order_id' => 91, 'action' => 'seller_submitted_to_finance', 'created_at' => $date]);
        }
        DB::table('preinvoice_order_reviews')->insert(['preinvoice_order_id' => 91, 'action' => 'finance_approved', 'created_at' => '2026-12-09']);
        DB::table('activity_logs')->insert(['subject_type' => PreinvoiceOrder::class, 'subject_id' => 92, 'action' => 'preinvoice_submitted', 'occurred_at' => '2026-12-03']);
        DB::table('activity_logs')->insert(['subject_type' => PreinvoiceOrder::class, 'subject_id' => 92, 'action' => 'preinvoice_draft_saved', 'occurred_at' => '2026-12-08']);
        DB::table('activity_logs')->insert(['subject_type' => 'other', 'subject_id' => 92, 'action' => 'preinvoice_submitted', 'occurred_at' => '2026-12-08']);
        DB::table('customer_sale_approvals')->insert(['preinvoice_order_id' => 94, 'submitted_at' => '2026-12-06']);
        $metrics = new ProductReportMetrics;
        $this->assertSame([1 => '2026-12-07', 2 => '2026-12-03', 3 => '2026-12-10', 4 => '2026-12-06'], $metrics->orderDates([1, 2, 3, 4]));
        DB::enableQueryLog();
        $this->assertSame([2 => '2026-12-03'], $metrics->orderDates([2]));
        $this->assertCount(1, DB::getQueryLog());
    }

    public function test_missing_order_evidence_falls_back_to_invoice_creation_only(): void
    {
        DB::table('invoices')->where('id', 2)->update(['created_at' => null]);
        $this->assertSame([1 => '2026-12-10'], (new ProductReportMetrics)->orderDates([1, 2]));
    }
}
