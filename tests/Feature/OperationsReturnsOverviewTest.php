<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\Product;
use App\Models\SalesReturnDocument as Document;
use App\Models\Warehouse;
use App\Models\WarehouseTransfer as Transfer;
use App\Services\OperationsOverview\ReturnsOverview;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class OperationsReturnsOverviewTest extends TestCase
{
    use RefreshDatabase;

    private const FILTERS = ['q' => '', 'from' => null, 'to' => null, 'status' => '', 'page' => 1, 'detail_page' => 1];

    private Customer $customer;
    private Warehouse $warehouse;
    private ReturnsOverview $overview;

    protected function setUp(): void
    {
        parent::setUp();
        $this->customer = Customer::create(['name' => 'آرمان بهاری', 'mobile' => '09120000001']);
        $this->warehouse = Warehouse::create(['name' => 'انبار برگشتی', 'type' => 'return', 'is_active' => true]);
        $this->overview = app(ReturnsOverview::class);
    }

    public function test_source_collisions_and_cancelled_returns_do_not_inflate_the_finalized_amount(): void
    {
        $this->document('00071');
        $this->document('00072', ['status' => Document::STATUS_PENDING_WAREHOUSE]);
        $this->document('00073', ['status' => Document::STATUS_CANCELLED]);
        $this->document('00074', ['reference_number' => 'LEG-1']);
        $this->document('00075', ['source_type' => Document::SOURCE_CONSOLIDATED_HISTORY]);
        $this->document('00076', ['status' => Document::STATUS_CONSOLIDATED]);
        $transfer = $this->transfer(Transfer::TYPE_CUSTOMER_RETURN);
        $transfer->items()->create([
            'product_id' => $this->product()->id, 'quantity' => 2, 'unit_price' => 300, 'line_total' => 600,
            'return_kind' => 'damaged', 'variant_name' => 'مشکی',
        ]);
        $this->transfer(Transfer::TYPE_SCRAP);

        $result = $this->overview->listing(self::FILTERS);
        $this->assertSame([4, 1, 1600], array_column($result['stats'], 'value'));
        $this->assertCount(4, $result['rows']->pluck('id')->unique());
        $applied = $this->overview->listing(['status' => Document::STATUS_APPLIED] + self::FILTERS);
        $this->assertSame([2, 0, 1600], array_column($applied['stats'], 'value'));
        $legacy = $this->overview->listing(['q' => 'مشکی'] + self::FILTERS)['rows']->sole();
        $this->assertSame('حواله LEG-1', $legacy['cells'][0]['text']);
        $detail = $this->overview->detail(self::FILTERS, $legacy['id']);
        $this->assertSame(600, $detail['facts'][5]['value']);
        $this->assertSame('مشکی', $detail['rows']->sole()['cells'][0]['sub']);
        $this->assertSame('انبار برگشتی', $detail['rows']->sole()['cells'][1]['sub']);
    }

    public function test_date_search_status_and_pagination_apply_to_the_same_read_only_summary_and_rows(): void
    {
        foreach (range(1, 16) as $i) {
            $this->document((string) (10000 + $i), ['external_invoice_number' => '00052', 'applied_at' => '2026-10-06'])
                ->forceFill(['created_at' => '2026-10-03 23:59:59'])->save();
        }
        $this->document('10017')->forceFill(['created_at' => '2026-10-04 00:00:00'])->save();
        $filters = ['from' => '2026-10-03', 'to' => '2026-10-03', 'page' => 2, 'q' => 'بهاری آرمان'] + self::FILTERS;
        DB::enableQueryLog();
        $result = $this->overview->listing($filters);
        $this->assertSame([16, 0, 16000], array_column($result['stats'], 'value'));
        $this->assertSame('10001', $result['rows']->sole()['cells'][0]['text']);
        $this->assertSame('فاکتور 00052', $result['rows']->sole()['cells'][1]['sub']);
        $this->assertSame(16, $this->overview->listing(['q' => '00052'] + self::FILTERS)['rows']->total());
        $this->assertSame(0, $this->overview->listing(['q' => '%'] + self::FILTERS)['rows']->total());
        $this->overview->detail($filters, $result['rows']->sole()['id']);
        foreach (DB::getQueryLog() as $query) {
            $this->assertMatchesRegularExpression('/^select /i', $query['query']);
        }
        DB::disableQueryLog();
    }

    public function test_per_line_source_invoice_and_historical_names_survive_item_pagination(): void
    {
        $document = $this->document('00080', [
            'source_type' => Document::SOURCE_INTERNAL_INVOICE, 'return_flow' => Document::FLOW_RETURN_ONLY,
            'total_quantity' => 21, 'total_refund_amount' => 2100,
        ]);
        $product = $this->product();
        foreach (['00087', '00088'] as $index => $uuid) {
            $invoice = Invoice::create([
                'uuid' => $uuid, 'customer_id' => $this->customer->id, 'status' => Invoice::STATUS_SHIPPED,
                'subtotal' => 2100, 'total' => 2100,
            ]);
            foreach ($index ? [21] : range(1, 20) as $i) {
                $line = $invoice->items()->create(['product_id' => $product->id, 'quantity' => 1, 'price' => 100]);
                $document->items()->create([
                    'invoice_item_id' => $line->id, 'product_id' => $product->id, 'item_source' => 'invoice_item',
                    'item_condition' => 'healthy', 'destination_warehouse_id' => $this->warehouse->id,
                    'product_name_snapshot' => 'کالای قبلی', 'variant_name_snapshot' => 'آبی', 'sku_snapshot' => 'QA-'.$i,
                    'return_quantity' => 1, 'refund_unit_price' => 100, 'refund_amount' => 100, 'sort_order' => $i,
                ]);
            }
        }
        $result = $this->overview->listing(['q' => '00088 QA-21'] + self::FILTERS);
        $this->assertSame([1, 0, 2100], array_column($result['stats'], 'value'));
        $detail = $this->overview->detail(['detail_page' => 2] + self::FILTERS, $result['rows']->sole()['id']);
        $this->assertSame(21, $detail['rows']->total());
        $this->assertSame('کالای قبلی', $detail['rows']->sole()['cells'][0]['text']);
        $this->assertSame('آبی · فاکتور 00088', $detail['rows']->sole()['cells'][0]['sub']);
    }

    public function test_detail_cannot_read_other_warehouse_voucher_types(): void
    {
        $scrap = $this->transfer(Transfer::TYPE_SCRAP);
        $this->expectException(ModelNotFoundException::class);
        $this->overview->detail(self::FILTERS, 2 * $scrap->id + 1);
    }

    public function test_legacy_voucher_without_a_reference_can_be_found_by_its_displayed_number(): void
    {
        $transfer = $this->transfer(Transfer::TYPE_CUSTOMER_RETURN);
        $transfer->update(['reference' => null]);
        $this->customer->update(['mobile' => '09999999999']);
        $this->document('12345'.$transfer->id)->forceFill(['created_at' => now()->addDay()])->save();
        $row = $this->overview->listing(['q' => (string) $transfer->id] + self::FILTERS)['rows']->first();
        $this->assertSame('حواله '.$transfer->id, $row['cells'][0]['text']);
    }

    private function document(string $number, array $attributes = []): Document
    {
        return Document::create($attributes + [
            'document_number' => $number, 'customer_id' => $this->customer->id,
            'source_type' => Document::SOURCE_SAZEH_HESAB, 'status' => Document::STATUS_APPLIED,
            'total_quantity' => 1, 'total_refund_amount' => 1000,
        ]);
    }

    private function transfer(string $type): Transfer
    {
        return Transfer::create([
            'from_warehouse_id' => $this->warehouse->id, 'to_warehouse_id' => $this->warehouse->id,
            'reference' => $type === Transfer::TYPE_CUSTOMER_RETURN ? 'LEG-1' : 'OTHER', 'voucher_type' => $type,
            'customer_id' => $this->customer->id, 'transferred_at' => now(), 'total_amount' => 0,
        ]);
    }

    private function product(): Product
    {
        $category = Category::withoutEvents(fn () => Category::create(['name' => 'گروه آزمایشی']));

        return Product::withoutEvents(fn () => Product::create([
            'name' => 'نام جدید', 'category_id' => $category->id, 'sku' => 'R-QA', 'price' => 100,
        ]));
    }
}
