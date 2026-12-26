<?php

namespace Tests\Browser;

use App\Models\Category;
use App\Models\Customer;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\User;
use App\Models\Warehouse;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class SellerReturnsFixtureTest extends TestCase
{
    use RefreshDatabase;

    public function test_render_financial_summary_and_two_invoice_pages(): void
    {
        $this->withoutVite();
        $user = User::factory()->create(['name' => 'مدیر گزارش', 'is_active' => true, 'can_access_erp' => true]);
        config(['seller_returns.user_ids' => [$user->id]]);
        $user->assignRole(Role::findOrCreate('Owner', 'web'));
        $this->actingAs($user);
        $this->travelTo(now()->setDate(2026, 12, 20));
        $sellers = [];
        $sales = ['is_seller' => true, 'is_active' => true, 'can_access_erp' => true, 'department' => 'فروش'];
        foreach (['اول', 'دوم', 'سوم', 'چهارم', 'پنجم'] as $name) {
            $sellers[] = User::factory()->create(['name' => 'فروشنده نمونه '.$name] + $sales)->id;
        }
        $customer = Customer::factory()->create();
        $warehouse = Warehouse::firstOrCreate(['type' => 'central'], ['name' => 'انبار', 'is_active' => true]);
        $product = Product::create(['category_id' => Category::create(['name' => 'گارد'])->id, 'name' => 'گارد مات', 'sku' => 'CASE-1', 'price' => 120000]);
        $variant = ProductVariant::create(['product_id' => $product->id, 'variant_name' => 'آبی', 'variant_code' => 'CASE-B', 'sell_price' => 120000, 'is_active' => true, 'sales_enabled' => true]);
        $ids = [];
        foreach (range(1, 41) as $i) {
            $date = ($i % 2 ? '2026-11-07' : '2026-12-03').' 09:00:00';
            $ids[] = DB::table('invoices')->insertGetId(['uuid' => sprintf('%05d', 2100 + $i),
                'seller_id' => $sellers[$i % 5], 'customer_id' => $customer->id, 'customer_name' => 'فروشگاه نمونه '.$i, 'status' => 'shipped',
                'total' => $i * 17000000, 'document_date' => $date, 'created_at' => $date, 'updated_at' => $date]);
        }
        foreach ($ids as $i => $id) {
            $item = DB::table('invoice_items')->insertGetId(['invoice_id' => $id, 'product_id' => $product->id, 'variant_id' => $variant->id, 'quantity' => ($i + 1) * 100, 'price' => 170000, 'line_total' => ($i + 1) * 17000000]);
            if ($i % 3 === 0) {
                continue;
            }
            $doc = DB::table('sales_return_documents')->insertGetId(['document_number' => 'R-'.($i + 50), 'customer_id' => $customer->id, 'invoice_id' => $id, 'status' => 'applied', 'source_type' => 'internal_invoice', 'applied_at' => '2026-12-13 12:00:00', 'default_destination_warehouse_id' => $warehouse->id, 'total_quantity' => $i + 1, 'total_refund_amount' => ($i + 1) * 170000, 'items_count' => 1]);
            DB::table('sales_return_document_items')->insert(['document_id' => $doc, 'invoice_item_id' => $item, 'item_source' => 'invoice_item', 'item_condition' => $i % 2 ? 'healthy' : 'damaged', 'return_quantity' => $i + 1, 'refund_unit_price' => 170000, 'refund_amount' => ($i + 1) * 170000, 'product_id' => $product->id, 'product_variant_id' => $variant->id, 'destination_warehouse_id' => $warehouse->id]);
        }
        File::ensureDirectoryExists(base_path('tmp'));
        foreach (['main' => [], 'page2' => ['page' => 2], 'healthy' => ['condition' => 'healthy'],
            'aban' => ['date_from' => '1405/08/01', 'date_to' => '1405/08/30', 'seller_ids' => [$sellers[0]]],
            'single' => ['seller_ids' => [$sellers[0]]],
            'returned' => ['invoice_filter' => 'returned'],
            'no-returns' => ['invoice_filter' => 'without'], 'empty' => ['q' => 'بدون نتیجه']] as $name => $filters) {
            $view = $this->get(route('finance.reports.seller-returns', $filters))->assertOk();
            file_put_contents(base_path("tmp/sr-{$name}.html"), $view->getContent());
        }
        $print = $this->get(route('finance.reports.seller-returns.export', ['format' => 'print']))->assertOk();
        file_put_contents(base_path('tmp/sr-print.html'), $print->getContent());
        file_put_contents(base_path('tmp/finance-directory-fixture.html'), $this->get(route('finance.reports.index'))->assertOk()->getContent());
        foreach (range(1, 10) as $i) {
            $seller = User::factory()->create(['name' => $i < 3 ? 'نام مشترک' : 'فروشنده '.$i] + $sales);
            DB::table('invoices')->insert([
                'uuid' => (string) (80100 + $i), 'seller_id' => $seller->id, 'customer_id' => $customer->id,
                'status' => 'shipped', 'document_date' => $date, 'created_at' => $date, 'updated_at' => $date,
                'total' => $i === 10 ? 0 : $i * 1700000000,
            ]);
        }
        $many = $this->get(route('finance.reports.seller-returns'))->assertOk();
        file_put_contents(base_path('tmp/sr-many.html'), $many->getContent());
    }
}
