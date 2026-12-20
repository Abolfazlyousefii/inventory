<?php

namespace Tests\Feature;

use App\Http\Controllers\TopProductsReportController;
use App\Services\TopProductsReportService;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class ProductReportScopeTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('2026-12-20 12:00:00'));
        DB::statement('CREATE TABLE preinvoice_orders (id INTEGER PRIMARY KEY, seller_id INTEGER, created_by INTEGER)');
        DB::statement("CREATE TABLE invoices (id INTEGER PRIMARY KEY, preinvoice_order_id INTEGER, customer_id INTEGER,
            seller_id INTEGER, status TEXT DEFAULT 'shipped', created_at TEXT, shipped_at TEXT, cancelled_at TEXT,
            invoice_discount_amount INTEGER DEFAULT 0, shipping_price INTEGER DEFAULT 0)");
        DB::statement('CREATE TABLE invoice_items (id INTEGER PRIMARY KEY, invoice_id INTEGER, product_id INTEGER,
            variant_id INTEGER, source_warehouse_id INTEGER, quantity INTEGER, price INTEGER, line_discount_amount INTEGER DEFAULT 0)');
        DB::statement('CREATE TABLE products (id INTEGER PRIMARY KEY, name TEXT, code TEXT, image_path TEXT, category_id INTEGER, is_sellable INTEGER)');
        DB::statement('CREATE TABLE product_variants (id INTEGER PRIMARY KEY, product_id INTEGER, variant_name TEXT, variant_code TEXT, is_active INTEGER, sales_enabled INTEGER)');
        DB::statement('CREATE TABLE warehouses (id INTEGER PRIMARY KEY, type TEXT, parent_id INTEGER, is_active INTEGER DEFAULT 1)');
        DB::statement('CREATE TABLE warehouse_stocks (id INTEGER PRIMARY KEY, warehouse_id INTEGER, product_id INTEGER, product_variant_id INTEGER, quantity INTEGER)');

        foreach ([1 => 'central', 6 => 'showroom', 7 => 'return', 8 => 'showroom'] as $id => $type) {
            DB::table('warehouses')->insert(['id' => $id, 'type' => $type, 'is_active' => $id !== 8]);
        }
        foreach ([1, 2, 3, 4] as $id) {
            DB::table('products')->insert(['id' => $id, 'name' => 'Product '.$id, 'code' => 'P'.$id, 'is_sellable' => $id !== 2]);
        }
        foreach ([11, 12, 13, 14, 15, 21, 31] as $id) {
            DB::table('product_variants')->insert([
                'id' => $id, 'product_id' => intdiv($id, 10), 'variant_name' => 'Variant '.$id, 'variant_code' => 'V'.$id,
                'is_active' => $id !== 13, 'sales_enabled' => ! in_array($id, [12, 31]),
            ]);
        }
        // The parent stock cache, disabled SKUs and other warehouses must not inflate active free stock.
        foreach ([[1, 1, null, 900], [1, 1, 11, 5], [1, 1, 12, 60], [1, 1, 13, 70], [1, 1, 14, 7],
            [6, 1, 11, 3], [7, 1, 11, 500], [8, 1, 11, 600], [1, 2, 21, 80], [1, 3, 31, 90], [1, 4, null, 8]] as [$wh, $product, $variant, $qty]) {
            DB::table('warehouse_stocks')->insert([
                'warehouse_id' => $wh, 'product_id' => $product, 'product_variant_id' => $variant, 'quantity' => $qty,
            ]);
        }
    }

    private function invoice(int $id, ?int $customer = 20, ?string $day = '2026-12-02', int $discount = 0): void
    {
        DB::table('invoices')->insert([
            'id' => $id, 'customer_id' => $customer, 'shipped_at' => $day ? $day.' 10:00:00' : null,
            'invoice_discount_amount' => $discount, 'shipping_price' => 999, 'seller_id' => 9,
        ]);
    }

    private function line(int $invoice, int $variant, int $quantity, ?int $warehouse = null, int $discount = 0): void
    {
        DB::table('invoice_items')->insert([
            'invoice_id' => $invoice, 'product_id' => intdiv($variant, 10), 'variant_id' => $variant,
            'source_warehouse_id' => $warehouse, 'quantity' => $quantity, 'price' => 100, 'line_discount_amount' => $discount,
        ]);
    }

    private function report(array $filters = []): array
    {
        return app(TopProductsReportService::class)->report($filters + [
            'from' => '2026-12-01', 'to' => '2026-12-10', 'group' => 'product', 'metric' => 'quantity',
        ]);
    }

    public function test_controller_defaults_to_active_and_preserves_a_requested_variant_stock_view(): void
    {
        $controller = app(TopProductsReportController::class);
        $this->assertSame('active', $controller->filters(Request::create('/'))['scope']);
        $query = ['scope' => 'all', 'warehouse' => 'showroom', 'group' => 'variant', 'sales' => 'unsold'];
        $filters = $controller->filters(Request::create('/', 'GET', $query));
        foreach ($query as $key => $value) {
            $this->assertSame($value, $filters[$key]);
        }
        $this->expectException(ValidationException::class);
        $controller->filters(Request::create('/', 'GET', ['scope' => 'inactive-only']));
    }

    public function test_active_only_filters_both_sales_flags_and_product_status_after_allocating_the_whole_discount(): void
    {
        $this->invoice(1, discount: 101);
        $this->line(1, 12, 3);
        $this->line(1, 11, 2, discount: 20);
        $this->line(1, 13, 1);
        $this->invoice(2, 21);
        $this->line(2, 21, 4);
        $this->invoice(3, 22);
        $this->line(3, 31, 2);

        // Net lines 300, 180 and 100. Cumulative discount shares round to 52, 84 and 101.
        $active = $this->report();
        $this->assertSame([1], array_column($active['rows'], 'product_id'));
        $this->assertSame(2, $active['summary']['quantity']);
        $this->assertSame(148, $active['summary']['revenue']);
        $this->assertSame(1, $active['summary']['invoices']);
        $this->assertSame(1, $active['summary']['buyers']);
        $this->assertSame([['day' => '2026-12-02', 'quantity' => 2, 'revenue' => 148]], $active['trend']);
        $this->assertSame(15, $active['rows'][0]['stock']);
        $this->assertTrue($active['rows'][0]['is_active']);
        $this->assertSame('P1', $active['rows'][0]['code']);

        $all = $this->report(['scope' => 'all']);
        $this->assertSame([1, 2, 3], array_column($all['rows'], 'product_id'));
        $this->assertSame([true, false, false], array_column($all['rows'], 'is_active'));
        $this->assertSame(145, $all['rows'][0]['stock']);
        $this->assertSame(12, $all['summary']['quantity']);
        $this->assertSame(1079, $all['summary']['revenue']);
        $this->assertSame(3, $all['summary']['invoices']);
        $allVariants = collect($this->report(['scope' => 'all', 'group' => 'variant'])['rows'])->keyBy('variant_id');
        $this->assertSame(148, $allVariants[11]['revenue']);
        $this->assertSame('V11', $allVariants[11]['code']);
        $this->assertSame([11], $allVariants->where('is_active', true)->keys()->all());
    }

    public function test_undated_warning_and_detail_respect_publication_flags_and_selected_sku(): void
    {
        $this->invoice(1, day: null);
        $this->line(1, 12, 100);
        $this->line(1, 21, 200);
        $this->invoice(2, day: null);
        $this->line(2, 11, 4);
        $this->line(2, 11, 9);
        $this->invoice(3);
        $this->line(3, 11, 2);
        $this->line(3, 12, 4);
        $this->line(3, 21, 6);
        $this->assertSame(1, $this->report()['undated_invoices']);
        $this->assertSame(2, $this->report(['scope' => 'all'])['undated_invoices']);
        $filters = ['group' => 'variant', 'product_id' => 1];
        $detail = $this->report($filters);
        $this->assertSame([11], array_column($detail['rows'], 'variant_id'));
        $this->assertSame([2], array_column($detail['invoices'], 'quantity'));
        $this->assertSame([], $this->report($filters + ['variant_id' => 12])['invoices']);
        $this->assertSame([4], array_column($this->report($filters + ['variant_id' => 12, 'scope' => 'all'])['invoices'], 'quantity'));
    }

    public function test_sale_and_stock_warehouse_filters_match_and_legacy_unassigned_source_is_central(): void
    {
        $this->invoice(1);
        $this->line(1, 11, 2);
        $this->line(1, 11, 3, 0);
        $this->line(1, 11, 4, 1);
        $this->line(1, 11, 6, 6);
        $this->invoice(2, day: null);
        $this->line(2, 11, 1, 6);
        foreach (['central' => [9, 12, 0], 'showroom' => [6, 3, 1], 'all' => [15, 15, 1]] as $warehouse => [$sold, $stock, $undated]) {
            $report = $this->report(['warehouse' => $warehouse]);
            $this->assertSame($sold, $report['summary']['quantity']);
            $this->assertSame($stock, $report['rows'][0]['stock']);
            $this->assertSame($undated, $report['undated_invoices']);
            $this->assertSame(1, $report['summary']['invoices']);
        }
    }

    public function test_active_unsold_sibling_is_visible_by_variant_only_and_no_stock_does_not_hide_sales(): void
    {
        $this->invoice(1);
        $this->line(1, 11, 1);
        $this->line(1, 15, 5);
        $byProduct = $this->report();
        $this->assertSame([4], array_column($byProduct['unsold'], 'product_id'));
        $variant = $this->report(['group' => 'variant']);
        $this->assertSame([15, 11], array_column($variant['rows'], 'variant_id'));
        $this->assertSame([0, 8], array_column($variant['rows'], 'stock'));
        $this->assertSame([0, 14], array_column($variant['unsold'], 'variant_id'));
        $this->assertSame([8, 7], array_column($variant['unsold'], 'stock'));
        $this->assertSame([31, 21, 13, 12, 0, 14], array_column($this->report(['scope' => 'all', 'group' => 'variant'])['unsold'], 'variant_id'));
        $this->assertSame([], $this->report(['group' => 'variant', 'seller_id' => 9])['unsold']);
    }

    public function test_concentration_counts_baskets_and_distinct_customers_instead_of_individual_lines(): void
    {
        $this->invoice(1, 40);
        $this->line(1, 11, 3);
        $this->line(1, 11, 2);
        $this->line(1, 14, 4);
        $this->line(1, 12, 100);
        $this->invoice(2, 40);
        $this->line(2, 11, 2);
        $this->invoice(3, 60, '2026-12-04');
        $this->line(3, 11, 1);
        $report = $this->report();
        $row = $report['rows'][0];
        $this->assertSame(2, $report['summary']['buyers']);
        $this->assertSame(2, $row['buyers']);
        $this->assertSame(3, $row['invoice_count']);
        $this->assertSame(2, $row['days_sold']);
        $this->assertSame(12, $row['quantity']);
        $this->assertSame(75.0, $row['largest_share']);
        $variants = $this->report(['group' => 'variant', 'metric' => 'buyers']);
        $this->assertSame([11, 14], array_column($variants['rows'], 'variant_id'));
        $this->assertSame([62.5, 100.0], array_column($variants['rows'], 'largest_share'));
        $this->assertSame([2, 1], array_column($variants['rows'], 'buyers'));
        $this->assertSame(3, $variants['summary']['invoices']);
        $this->assertSame(2, $variants['summary']['buyers']);
    }
}
