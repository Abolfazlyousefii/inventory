<?php
namespace Tests\Feature;
use App\Models\InvoiceItem;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Services\SalesPrintDocumentService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;
class WarehouseMapRetirementTest extends TestCase
{
    public function test_retired_routes_and_command_are_not_registered(): void
    {
        foreach(Route::getRoutes() as $route){$this->assertFalse(str_starts_with($route->uri(),'warehouse-map'));}
        $commands=\Illuminate\Support\Facades\Artisan::all();
        $this->assertArrayNotHasKey('warehouse-map:migrate-product-locations',$commands);
    }
    public function test_print_item_formatting_needs_no_warehouse_location_or_stock_queries(): void
    {
        $item=new InvoiceItem(['quantity'=>2,'price'=>10000,'line_discount_amount'=>500]);
        $variant=new ProductVariant(['variant_name'=>'مشکی','variant_code'=>'123']);$variant->setRelation('modelList',null);$variant->setRelation('color',null);
        $item->setRelation('product',new Product(['name'=>'کالای نمونه']));$item->setRelation('variant',$variant);
        DB::enableQueryLog();DB::flushQueryLog();
        $rows=(new \ReflectionMethod(SalesPrintDocumentService::class,'items'))->invoke(app(SalesPrintDocumentService::class),collect([$item]));
        $this->assertEmpty(DB::getQueryLog());$this->assertArrayNotHasKey('warehouseMap',$rows[0]);
        $this->assertSame(2,$rows[0]['quantity']);$this->assertSame(19500,$rows[0]['lineTotal']);$this->assertSame('123',$rows[0]['inventoryCode']);
    }
    public function test_both_print_modes_render_without_map_and_keep_quantities_and_customer_totals(): void
    {
        \Illuminate\Support\Facades\Schema::create('categories', function (\Illuminate\Database\Schema\Blueprint $table) {
            $table->id();
            $table->string('name');
        });
        $variant = new ProductVariant(['variant_name' => 'مشکی', 'variant_code' => '123']);
        $variant->setRelation('modelList', null)->setRelation('color', null);
        $item = new InvoiceItem(['product_id' => 1, 'quantity' => 2, 'price' => 10000, 'line_discount_amount' => 500]);
        $item->setRelation('product', new Product(['name' => 'کالای نمونه']))->setRelation('variant', $variant);
        $invoice = new \App\Models\Invoice([
            'uuid' => '01884', 'status' => \App\Models\Invoice::STATUS_SHIPPED, 'customer_name' => 'مشتری نمونه',
            'shipping_price' => 500, 'total' => 19500, 'discount_amount' => 1000, 'invoice_discount_amount' => 500,
            'discount_allocation_mode' => 'product_lines',
        ]);
        $invoice->setRelation('items', collect([$item]))->setRelation('payments', collect())
            ->setRelation('preinvoiceOrder', null)->setRelation('shippingMethod', null)->setRelation('customer', null);

        foreach (['warehouse', 'customer'] as $mode) {
            $data = app(SalesPrintDocumentService::class)->invoiceData($invoice, $mode);
            $data['warehouseSlip'] = $mode === 'warehouse';
            $html = view('prints.invoice', ['printData' => $data])->render();
            $this->assertStringNotContainsString('نقشه انبار', $html);
            $this->assertStringContainsString('کالای نمونه', $html);
            $this->assertStringContainsString('مشکی', $html);
            $this->assertSame($mode === 'warehouse', str_contains($html, 'کنترل انبار'));
            if ($mode === 'warehouse') {
                $this->assertStringContainsString('۱۲۳', $html);
                $this->assertStringNotContainsString('ریال', $html);
            } else {
                $this->assertStringContainsString('۱۹٬۵۰۰', $html);
            }
        }
    }
}
