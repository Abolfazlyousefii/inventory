<?php

namespace Tests\Feature;

use App\Models\Invoice;
use App\Models\User;
use App\Services\OperationsOverview\ShippingOverview;
use App\Support\JalaliDate;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

require_once __DIR__.'/../Support/LargePayloadFixtures.php';

final class OperationsShippingOverviewTest extends TestCase
{
    use RefreshDatabase;

    private const FILTERS = ['q' => '', 'from' => null, 'to' => null, 'status' => '', 'page' => 1, 'detail_page' => 1];

    private function invoice(string $uuid, string $status, array $data = []): Invoice
    {
        return Invoice::create($data + [
            'uuid' => $uuid, 'status' => $status, 'customer_name' => 'فروشگاه سپید',
            'customer_mobile' => '09125558888', 'status_changed_at' => '2026-10-15 12:40:00',
        ]);
    }

    public function test_only_eligible_queue_entries_and_non_cancelled_shipments_are_visible(): void
    {
        $overview = new ShippingOverview();
        foreach ([Invoice::STATUS_PENDING_COLLECTION, Invoice::STATUS_WAREHOUSE_RECEIVED, Invoice::STATUS_COLLECTING,
            Invoice::STATUS_READY_TO_SHIP, Invoice::STATUS_PENDING_FINANCE_REAPPROVAL] as $i => $status) {
            $this->invoice('0001'.$i, $status);
        }
        $this->invoice('00101', Invoice::STATUS_SHIPPED, ['shipped_at' => now(), 'cancelled_at' => now()]);
        $this->invoice('00102', Invoice::STATUS_READY_TO_SHIP, ['shipped_at' => now()]);
        $this->invoice('00103', Invoice::STATUS_NOT_SHIPPED);
        $hidden = $this->invoice('00104', Invoice::STATUS_RETURNED_TO_SALES_AFTER_COLLECTION);
        $this->assertSame(5, $overview->listing(self::FILTERS)['rows']->total());
        $rows = $overview->listing(['status' => Invoice::STATUS_READY_TO_SHIP] + self::FILTERS)['rows'];
        $this->assertSame(1, $rows->total());
        $this->assertSame('00013', $rows->first()['cells'][0]['text']);
        $this->assertSame(0, $overview->listing(['q' => '%'] + self::FILTERS)['rows']->total());
        $this->expectException(ModelNotFoundException::class);
        $overview->detail(self::FILTERS, $hidden->id);
    }

    public function test_undated_history_never_uses_an_invoice_date_as_dispatch_date_or_inflates_freight(): void
    {
        $overview = new ShippingOverview();
        $legacy = $this->invoice('00201', Invoice::STATUS_SHIPPED, ['shipping_cost' => 8000]);
        $this->invoice('00202', Invoice::STATUS_SHIPPED, ['shipped_at' => '2026-10-16 23:59:59', 'shipping_cost' => 1200]);
        $this->invoice('00203', Invoice::STATUS_SHIPPED, ['shipped_at' => '2026-10-17 00:00:00', 'shipping_cost' => 1500]);
        $this->invoice('00204', Invoice::STATUS_READY_TO_SHIP, ['shipping_cost' => 3000]);
        $all = $overview->listing(self::FILTERS);
        $this->assertSame([4, 2, 2700], array_column($all['stats'], 'value'));
        $unknown = $overview->listing(['status' => 'undated'] + self::FILTERS);
        $this->assertSame([1, 0, 0], array_column($unknown['stats'], 'value'));
        $this->assertSame('—', $unknown['rows']->first()['cells'][0]['sub']);
        $this->assertSame('warn', $unknown['rows']->first()['cells'][2]['tone']);
        $this->assertStringContainsString('زمان ارسال ثبت نشده', $overview->detail(self::FILTERS, $legacy->id)['note']);
        $this->assertSame(0, $overview->listing(['status' => 'undated', 'to' => '2030-01-01'] + self::FILTERS)['rows']->total());
        $day = $overview->listing(['from' => '2026-10-16', 'to' => '2026-10-16'] + self::FILTERS);
        $this->assertSame([1, 1, 1200], array_column($day['stats'], 'value'));
        $this->assertSame(JalaliDate::date('2026-10-16'), $day['rows']->first()['cells'][0]['sub']);
        $this->assertSame(2, $overview->listing(['status' => Invoice::STATUS_SHIPPED] + self::FILTERS)['rows']->total());
    }

    public function test_receipt_is_authoritative_and_queries_are_read_only(): void
    {
        $overview = new ShippingOverview();
        $invoice = $this->invoice('00301', Invoice::STATUS_SHIPPED, [
            'shipping_cost' => 9999, 'customer_address' => 'نشانی قدیمی', 'shipped_at' => '2026-10-18 10:15:00',
            'shipping_note' => 'اطلاعات داخلی',
        ]);
        $invoice->dispatchReceipt()->create([
            'method_name' => 'پست', 'method_type' => 'prepaid', 'packages' => 2, 'address' => 'نشانی مقصد',
            'address_source' => 'invoice', 'tracking_code' => 'TR-0019', 'freight' => 4200, 'charged' => 0,
            'operator_id' => User::factory()->create()->id, 'operator_name' => 'متصدی', 'dispatched_at' => $invoice->shipped_at,
        ]);
        $product = largePayloadProducts(1)[0];
        $invoice->items()->create(['product_id' => $product['product_id'], 'variant_id' => $product['variant_id'],
            'quantity' => 7, 'price' => 9000]);
        DB::enableQueryLog();
        try {
            $page = $overview->listing(['q' => 'TR-0019'] + self::FILTERS);
            $detail = $overview->detail(self::FILTERS, $invoice->id);
            foreach (DB::getQueryLog() as $query) {
                $this->assertMatchesRegularExpression('/^select /i', $query['query']);
            }
        } finally {
            DB::disableQueryLog();
        }
        $this->assertSame([1, 1, 4200], array_column($page['stats'], 'value'));
        $this->assertSame(4200, $page['rows']->first()['cells'][4]);
        $facts = array_column($detail['facts'], 'value', 'label');
        $this->assertSame(0, $facts['کرایهٔ افزوده به فاکتور (ریال)']);
        $this->assertSame('نشانی مقصد', $facts['نشانی تحویل']);
        $this->assertSame('TR-0019', $facts['کد رهگیری یا بارنامه']);
        $this->assertSame(7, $detail['rows']->first()['cells'][2]);
        $this->assertStringNotContainsString('اطلاعات داخلی', json_encode($detail, JSON_UNESCAPED_UNICODE));
    }
}
