<?php

namespace Tests\Feature;

use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\PreinvoiceOrder;
use App\Models\PreinvoiceOrderItem;
use App\Services\SalesPrintDocumentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Tests\TestCase;

class SalesPrintDiscountSummaryTest extends TestCase
{
    use RefreshDatabase;

    public function test_invoice_keeps_net_line_values_for_accounting_and_combines_discounts_for_print(): void
    {
        $printData = $this->printService()->invoiceData($this->invoice([
            ['quantity' => 20, 'price' => 780_000, 'line_discount_amount' => 500_000],
            ['quantity' => 20, 'price' => 780_000, 'line_discount_amount' => 500_000],
            ['quantity' => 2, 'price' => 6_900_000, 'line_discount_amount' => 0],
        ], 14_000_000, 0), 'customer');

        $this->assertSame(44_000_000, $printData['items']->sum('lineTotal'));
        $this->assertSame(45_000_000, $printData['totals']['subtotal']);
        $this->assertSame(1_000_000, $printData['totals']['itemsDiscount']);
        $this->assertSame(44_000_000, $printData['totals']['itemsNetSubtotal']);
        $this->assertSame(14_000_000, $printData['totals']['invoiceDiscount']);
        $this->assertSame(15_000_000, $printData['totals']['discount']);
        $this->assertSame(0, $printData['totals']['shipping']);
        $this->assertSame(30_000_000, $printData['totals']['total']);
        $this->assertSame($printData['items']->sum('lineTotal'), $printData['totals']['itemsNetSubtotal']);
        $xpath = $this->xpath(view('prints.invoice', ['printData' => $printData])->render());
        $this->assertSummaryAmount($xpath, 'تخفیف کل فاکتور', '۱۵٬۰۰۰٬۰۰۰');
        $this->assertSummaryAmount($xpath, 'مبلغ نهایی فاکتور', '۳۰٬۰۰۰٬۰۰۰');
    }

    public function test_preinvoice_without_product_discount_keeps_gross_and_items_net_subtotal_equal(): void
    {
        $printData = $this->printService()->preinvoiceData($this->preinvoice([
            ['quantity' => 2, 'price' => 10_000_000, 'line_discount_amount' => 0],
            ['quantity' => 1, 'price' => 5_000_000, 'line_discount_amount' => 0],
        ], 3_000_000, 0), 'customer');

        $this->assertSame(25_000_000, $printData['items']->sum('lineTotal'));
        $this->assertSame(0, $printData['totals']['itemsDiscount']);
        $this->assertSame($printData['totals']['subtotal'], $printData['totals']['itemsNetSubtotal']);
        $this->assertSame($printData['items']->sum('lineTotal'), $printData['totals']['itemsNetSubtotal']);
        $this->assertSame(3_000_000, $printData['totals']['invoiceDiscount']);
        $this->assertSame(22_000_000, $printData['totals']['total']);
    }

    public function test_preinvoice_prints_only_product_discount_as_the_combined_discount(): void
    {
        $printData = $this->printService()->preinvoiceData($this->preinvoice([
            ['quantity' => 3, 'price' => 10_000_000, 'line_discount_amount' => 2_000_000],
        ], 0, 500_000), 'customer');

        $this->assertSame(28_000_000, $printData['items']->sum('lineTotal'));
        $this->assertSame(28_000_000, $printData['totals']['itemsNetSubtotal']);
        $this->assertSame(0, $printData['totals']['invoiceDiscount']);
        $this->assertSame(2_000_000, $printData['totals']['discount']);
        $this->assertSame(500_000, $printData['totals']['shipping']);
        $this->assertSame(28_500_000, $printData['totals']['total']);
        $xpath = $this->xpath(view('prints.invoice', ['printData' => $printData])->render());
        $this->assertSummaryAmount($xpath, 'تخفیف کل فاکتور', '۲٬۰۰۰٬۰۰۰');
        $this->assertSummaryAmount($xpath, 'مبلغ نهایی فاکتور', '۲۸٬۵۰۰٬۰۰۰');
    }

    public function test_existing_customer_invoice_includes_the_financing_fee_once_and_keeps_shipping_separate(): void
    {
        $invoice = $this->invoice([
            ['product_id' => 7, 'quantity' => 2, 'price' => 100_000, 'line_discount_amount' => 2_000],
        ], 8_000, 6_000);
        $invoice->sales_increase = 9_750;
        $invoice->total = 205_750;
        $data = $this->printService()->invoiceData($invoice, 'customer');
        $xpath = $this->xpath(view('prints.invoice', ['printData' => $data])->render());
        $this->assertCustomerLines($xpath, [['۲', '۱۰۰٬۰۰۰', '۲۰۰٬۰۰۰']]);
        $this->assertSummaryAmount($xpath, 'تخفیف کل فاکتور', '۱۰٬۰۰۰');
        $this->assertSummaryAmount($xpath, 'هزینه ارسال و بسته‌بندی', '۶٬۰۰۰');
        $this->assertSummaryAmount($xpath, 'کارمزد فروش شرایطی', '۹٬۷۵۰');
        $this->assertSummaryAmount($xpath, 'مبلغ نهایی فاکتور', '۲۰۵٬۷۵۰');
    }

    public function test_customer_groups_variants_without_repeating_allocated_discounts_or_losing_sources(): void
    {
        $invoice = $this->invoice([
            ['product_id' => 7, 'quantity' => 3, 'price' => 100000, 'line_discount_amount' => 3000],
            ['product_id' => 7, 'source_warehouse_id' => 6, 'quantity' => 2, 'price' => 100000, 'line_discount_amount' => 2000],
            ['product_id' => 7, 'quantity' => 1, 'price' => 120000, 'line_discount_amount' => 0],
            ['product_id' => 8, 'quantity' => 1, 'price' => 100000, 'line_discount_amount' => 0],
        ], 10000, 0);
        $data = $this->printService()->invoiceData($invoice, 'customer');
        $this->assertCount(2, $data['customerGroups']);
        $group = $data['customerGroups']->first();
        $this->assertSame(6, $group['quantity']);
        $this->assertSame(5000, $group['discount']);
        $this->assertSame(615000, $group['total']);
        $this->assertSame([null, 6, null], $group['items']->pluck('sourceWarehouseId')->all());
        $this->assertSame(715000, $data['customerGroups']->sum('total'));
        $this->assertSame(705000, $data['totals']['total']);
        $html = view('prints.invoice', ['printData' => $data])->render();
        $xpath = $this->xpath($html);
        // Keep each distinct price separate, including identical prices across products.
        $this->assertCustomerLines($xpath, [
            ['۵', '۱۰۰٬۰۰۰', '۵۰۰٬۰۰۰'],
            ['۱', '۱۲۰٬۰۰۰', '۱۲۰٬۰۰۰'],
            ['۱', '۱۰۰٬۰۰۰', '۱۰۰٬۰۰۰'],
        ]);
        $this->assertSummaryAmount($xpath, 'مبلغ کل قبل از تخفیف', '۷۲۰٬۰۰۰');
        $this->assertSummaryAmount($xpath, 'تخفیف کل فاکتور', '۱۵٬۰۰۰');
        $this->assertSummaryAmount($xpath, 'هزینه ارسال و بسته‌بندی', '۰');
        $this->assertSummaryAmount($xpath, 'مبلغ نهایی فاکتور', '۷۰۵٬۰۰۰');
        $this->assertStringNotContainsString('تخفیف واحد', $html);
        $this->assertStringNotContainsString('تخفیف این کالا', $html);
        $this->assertStringNotContainsString('۲۹۷٬۰۰۰', $html);
        $this->assertStringNotContainsString('۱۹۸٬۰۰۰', $html);
        $this->assertStringContainsString('شوروم', $html);
        $this->assertStringNotContainsString('انبار مرکزی', $html);

        $warehouse = $this->printService()->invoiceData($invoice, 'warehouse');
        $this->assertCount(4, $warehouse['items']);
        $this->assertWarehouseSheet(view('prints.invoice', ['printData' => $warehouse])->render(), 4);
    }

    public function test_header_keeps_the_customer_contact_and_document_identity_on_both_copies(): void
    {
        $invoice = $this->invoice([
            ['product_id' => 7, 'quantity' => 3, 'price' => 100_000, 'line_discount_amount' => 3_000],
        ], 0, 0);
        $invoice->customer_name = 'مشتری نمونه';
        $invoice->customer_mobile = '09120000000';
        $invoice->setRelation('seller', new \App\Models\User(['name' => 'فروشنده نمونه']));

        foreach (['customer', 'warehouse'] as $mode) {
            $data = $this->printService()->invoiceData($invoice, $mode);
            $html = view('prints.invoice', ['printData' => $data])->render();
            $xpath = $this->xpath($html);
            $party = $xpath->query($mode === 'customer'
                ? '//table[contains(@class, "sw-party")]'
                : '//section[contains(@class, "recipient")]');
            $this->assertSame(1, $party->length);
            $this->assertStringContainsString('مشتری نمونه', $party->item(0)->textContent);
            $this->assertStringContainsString('۰۹۱۲۰۰۰۰۰۰۰', $party->item(0)->textContent);
            $this->assertStringContainsString('فروشنده نمونه', $html);
            $this->assertStringContainsString('تاریخ سند', $html);
            $this->assertStringContainsString('۰۰۴۸۲', $html);
        }
    }

    public function test_compact_header_keeps_long_customer_address_without_fixed_height(): void
    {
        $invoice = $this->invoice([
            ['product_id' => 7, 'quantity' => 1, 'price' => 100_000, 'line_discount_amount' => 0],
        ], 0, 0);
        $data = $this->printService()->invoiceData($invoice, 'customer');
        $data['customer']['address'] = trim(str_repeat('خیابان نمونه ساختمان تجاری ', 10));
        $html = view('prints.invoice', ['printData' => $data])->render();

        $this->assertStringContainsString($data['customer']['address'], $html);
        $this->assertMatchesRegularExpression('/\.sw-address\s*\{[^}]*overflow-wrap:\s*anywhere/s', $html);
        $this->assertDoesNotMatchRegularExpression('/\.sw-address\s*\{[^}]*(?:^|[;{\s])(?:max-)?height\s*:/s', $html);
    }

    public function test_warehouse_preinvoice_identifies_stock_review_without_authorizing_delivery(): void
    {
        $order = $this->preinvoice([
            ['product_id' => 7, 'quantity' => 1, 'price' => 100_000, 'line_discount_amount' => 0],
        ], 0, 0);
        $html = view('prints.invoice', [
            'printData' => $this->printService()->preinvoiceData($order, 'warehouse'),
        ])->render();

        $this->assertStringContainsString('برگه بررسی موجودی', $html);
        $this->assertStringContainsString('شماره پیش‌فاکتور', $html);
        $this->assertStringContainsString('P-۰۰۴۸۲', $html);
        $this->assertStringContainsString('مجوز تحویل کالا نیست', $html);
        $this->assertStringContainsString('اطلاعات گیرنده', $html);
        $this->assertWarehouseSheet($html, 1);
    }

    public function test_customer_copies_have_five_readable_columns_and_a_repeating_header(): void
    {
        $items = [['product_id' => 7, 'quantity' => 3, 'price' => 100_000, 'line_discount_amount' => 0]];
        $service = $this->printService();
        foreach ([
            $service->invoiceData($this->invoice($items, 0, 0), 'customer'),
            $service->preinvoiceData($this->preinvoice($items, 0, 0), 'customer'),
        ] as $data) {
            $html = view('prints.invoice', ['printData' => $data])->render();
            $xpath = $this->xpath($html);
            $this->assertSame(5, $xpath->query('//table[@class="sw-lines"]/thead/tr/th')->length);
            $this->assertCustomerLines($xpath, [['۳', '۱۰۰٬۰۰۰', '۳۰۰٬۰۰۰']]);
            $this->assertMatchesRegularExpression('/\.sw-lines thead[^{]*\{[^}]*display:\s*table-header-group/s', $html);
            $this->assertMatchesRegularExpression('/\.sw-lines td\s*\{[^}]*font-size:\s*[\d.]+(?:pt|px)/s', $html);
            $this->assertStringNotContainsString('تخفیف واحد', $html);
            $this->assertSummaryAmount($xpath, 'هزینه ارسال و بسته‌بندی', '۰');
        }
    }

    public function test_customer_print_rolls_up_line_discounts_exactly_without_using_rounded_per_unit_amounts(): void
    {
        $invoice = $this->invoice([
            ['product_id' => 7, 'quantity' => 4, 'price' => 100_000, 'line_discount_amount' => 8_000],
            ['product_id' => 7, 'quantity' => 3, 'price' => 100_000, 'line_discount_amount' => 5_000],
            ['product_id' => 8, 'quantity' => 1, 'price' => 50_000, 'line_discount_amount' => 0],
        ], 2_000, 0);
        $data = $this->printService()->invoiceData($invoice, 'customer');

        $this->assertSame(2_000, $data['items'][0]['unitDiscount']);
        $this->assertFalse($data['items'][0]['unitDiscountApproximate']);
        $this->assertSame(1_667, $data['items'][1]['unitDiscount']);
        $this->assertTrue($data['items'][1]['unitDiscountApproximate']);
        $this->assertSame(0, $data['items'][2]['unitDiscount']);
        $this->assertFalse($data['items'][2]['unitDiscountApproximate']);
        $this->assertSame(13_000, $data['totals']['itemsDiscount']);
        $this->assertSame(13_000, $data['customerGroups']->sum('discount'));

        $html = view('prints.invoice', ['printData' => $data])->render();
        $xpath = $this->xpath($html);
        $this->assertCustomerLines($xpath, [['۷', '۱۰۰٬۰۰۰', '۷۰۰٬۰۰۰'], ['۱', '۵۰٬۰۰۰', '۵۰٬۰۰۰']]);
        $this->assertSummaryAmount($xpath, 'مبلغ کل قبل از تخفیف', '۷۵۰٬۰۰۰');
        $this->assertSummaryAmount($xpath, 'تخفیف کل فاکتور', '۱۵٬۰۰۰');
        $this->assertSummaryAmount($xpath, 'مبلغ نهایی فاکتور', '۷۳۵٬۰۰۰');
        foreach (['تخفیف واحد', 'تخفیف ردیف', 'تقریبی', '۱٬۶۶۷', '۳۹۲٬۰۰۰', '۲۹۵٬۰۰۰'] as $hidden) {
            $this->assertStringNotContainsString($hidden, $html);
        }
    }

    public function test_discount_already_allocated_to_lines_appears_once_in_both_customer_documents(): void
    {
        $items = [
            ['product_id' => 7, 'quantity' => 3, 'price' => 100_000, 'line_discount_amount' => 3_000],
            ['product_id' => 7, 'quantity' => 2, 'price' => 100_000, 'line_discount_amount' => 2_000],
        ];
        $service = $this->printService();
        foreach ([$this->invoice($items, 0, 25_000), $this->preinvoice($items, 0, 25_000)] as $document) {
            $document->discount_allocation_mode = 'allocated_lines';
            $data = $document instanceof Invoice
                ? $service->invoiceData($document, 'customer')
                : $service->preinvoiceData($document, 'customer');
            $this->assertSame(5_000, $data['totals']['discount']);
            $this->assertSame(520_000, $data['totals']['total']);
            $xpath = $this->xpath(view('prints.partials.sales-invoice-template', ['printData' => $data])->render());
            $this->assertCustomerLines($xpath, [['۵', '۱۰۰٬۰۰۰', '۵۰۰٬۰۰۰']]);
            $this->assertSummaryAmount($xpath, 'تخفیف کل فاکتور', '۵٬۰۰۰');
            $this->assertSummaryAmount($xpath, 'هزینه ارسال و بسته‌بندی', '۲۵٬۰۰۰');
            $this->assertSummaryAmount($xpath, 'مبلغ نهایی فاکتور', '۵۲۰٬۰۰۰');
        }
    }

    public function test_warehouse_invoice_preserves_quantity_and_source_without_exposing_prices_or_customer_finances(): void
    {
        $invoice = $this->invoice([
            ['product_id' => 7, 'quantity' => 3, 'price' => 100_000, 'line_discount_amount' => 3_000],
            ['product_id' => 7, 'source_warehouse_id' => 6, 'quantity' => 2, 'price' => 100_000, 'line_discount_amount' => 2_000],
            ['product_id' => 7, 'quantity' => 1, 'price' => 120_000, 'line_discount_amount' => 0],
            ['product_id' => 8, 'quantity' => 1, 'price' => 100_000, 'line_discount_amount' => 0],
        ], 10_000, 25_000);
        $service = $this->printService();
        $warehouse = $service->invoiceData($invoice, 'warehouse');
        $this->assertSame(715_000, $warehouse['totals']['itemsNetSubtotal']);
        $this->assertSame(10_000, $warehouse['totals']['invoiceDiscount']);
        $this->assertSame(705_000, $warehouse['totals']['subtotalAfterDiscount']);
        $this->assertSame(730_000, $warehouse['totals']['total']);

        $html = view('prints.invoice', ['printData' => $warehouse])->render();
        $this->assertWarehouseSheet($html, 4);
        $this->assertStringContainsString('شوروم', $html);
        $this->assertStringContainsString('۷ عدد', $html);
        foreach (['۱۰۰٬۰۰۰', '۲۹۷٬۰۰۰', '۱۹۸٬۰۰۰', '۱۲۰٬۰۰۰', '۷۰۵٬۰۰۰', '۷۳۰٬۰۰۰', '۲۵٬۰۰۰'] as $amount) {
            $this->assertStringNotContainsString($amount, $html);
        }

        $customerHtml = view('prints.invoice', ['printData' => $service->invoiceData($invoice, 'customer')])->render();
        $this->assertSummaryAmount($this->xpath($customerHtml), 'هزینه ارسال و بسته‌بندی', '۲۵٬۰۰۰');
        $this->assertStringContainsString('۷۳۰٬۰۰۰', $customerHtml);
        $this->assertStringNotContainsString('مبلغ پرداخت‌شده', $customerHtml);
    }

    public function test_warehouse_preinvoice_remains_an_operational_copy_without_prices(): void
    {
        $preinvoice = $this->preinvoice([
            ['product_id' => 7, 'quantity' => 2, 'price' => 100_000, 'line_discount_amount' => 5_000],
        ], 10_000, 25_000);

        $html = view('prints.partials.sales-invoice-template', [
            'printData' => $this->printService()->preinvoiceData($preinvoice, 'warehouse'),
        ])->render();
        $this->assertWarehouseSheet($html, 1);
        $this->assertStringNotContainsString('۱۰۰٬۰۰۰', $html);
        $this->assertStringNotContainsString('۲۱۰٬۰۰۰', $html);
    }

    public function test_customer_signatures_are_only_on_customer_copies(): void
    {
        $items = [['product_id' => 7, 'quantity' => 2, 'price' => 150_000, 'line_discount_amount' => 0]];
        $invoice = $this->invoice($items, 0, 0);
        $order = $this->preinvoice($items, 0, 0);
        $service = $this->printService();

        foreach (['customer', 'warehouse'] as $mode) {
            foreach ([$service->invoiceData($invoice, $mode), $service->preinvoiceData($order, $mode)] as $data) {
                $html = view('prints.invoice', ['printData' => $data])->render();
                if ($mode === 'warehouse') {
                    $this->assertWarehouseSheet($html, 1);
                    continue;
                }
                $this->assertStringContainsString('class="sw-signatures"', $html);
                $this->assertStringContainsString('امضا و مهر فروشنده', $html);
                $this->assertStringContainsString('امضای مشتری', $html);
            }
        }
    }

    public function test_many_models_show_one_product_price_and_escape_variant_names_without_zero_discount_noise(): void
    {
        $invoice = $this->invoice(array_fill(0, 25, [
            'product_id' => 7, 'quantity' => 2, 'price' => 100000, 'line_discount_amount' => 0,
        ]), 0, 0);
        foreach ($invoice->items as $index => $item) {
            $item->setRelation('product', new \App\Models\Product(['name' => 'گارد سیلیکون']));
            $variant = new \App\Models\ProductVariant(['variant_name' => 'گارد سیلیکون مدل '.$index.' <script>', 'variety_name' => '—']);
            $variant->setRelation('modelList', new \App\Models\ProductVariant(['model_name' => 'مدل '.$index]));
            $variant->setRelation('color', null);
            $item->setRelation('variant', $variant);
        }
        $data = $this->printService()->invoiceData($invoice, 'customer');
        $this->assertCount(1, $data['customerGroups']);
        $this->assertSame(50, $data['customerGroups'][0]['quantity']);
        $this->assertCount(25, $data['customerGroups'][0]['items']);
        $html = view('prints.invoice', ['printData' => $data])->render();
        $xpath = $this->xpath($html);
        $this->assertCustomerLines($xpath, [['۵۰', '۱۰۰٬۰۰۰', '۵٬۰۰۰٬۰۰۰']]);
        $this->assertSame(1, substr_count($html, 'گارد سیلیکون'));
        $this->assertStringContainsString('مدل ۲۴ &lt;script&gt;', $html);
        $this->assertSame(0, $xpath->query('//table[@class="sw-lines"]//script')->length);
        $variants = $xpath->query('//*[contains(concat(" ", normalize-space(@class), " "), " sw-variants ")]//*[contains(concat(" ", normalize-space(@class), " "), " sw-model ")]');
        $this->assertSame(25, $variants->length);
        foreach ($variants as $index => $node) {
            $this->assertStringContainsString('مدل '.\App\Support\SalesActivityFormat::fa($index).' <script>', $node->textContent);
            $this->assertStringContainsString('۲', $node->textContent);
        }
        $this->assertDoesNotMatchRegularExpression('/[0-9]/', $xpath->evaluate('string(//table[@class="sw-lines"])'));
        $this->assertStringNotContainsString('تخفیف این کالا', $html);
        $this->assertSame(5000000, $data['totals']['total']);
    }

    public function test_collection_row_order_matches_grouped_print_with_interleaved_products(): void
    {
        $invoice = $this->invoice([
            ['product_id'=>7,'quantity'=>1,'price'=>1000,'line_discount_amount'=>0],
            ['product_id'=>8,'quantity'=>2,'price'=>1000,'line_discount_amount'=>0],
            ['product_id'=>7,'quantity'=>3,'price'=>1000,'line_discount_amount'=>0],
            ['product_id'=>9,'quantity'=>4,'price'=>1000,'line_discount_amount'=>0],
            ['product_id'=>8,'quantity'=>5,'price'=>1000,'line_discount_amount'=>0],
        ],0,0);
        $original = $invoice->items->pluck('quantity')->all();
        $ordered = $this->printService()->orderedItems($invoice->items);
        $printed = $this->printService()->invoiceData($invoice,'warehouse')['customerGroups']->flatMap(fn($group)=>$group['items']);
        $this->assertSame([1,3,2,5,4],$ordered->pluck('quantity')->all());
        $this->assertSame($printed->pluck('quantity')->all(),$ordered->pluck('quantity')->all());
        $this->assertSame($original,$invoice->items->pluck('quantity')->all());
        $edited=$invoice->items->reject(fn($item)=>$item->quantity===3)->values();
        $this->assertSame([1,2,5,4],$this->printService()->orderedItems($edited)->pluck('quantity')->all());
    }

    private function xpath(string $html): \DOMXPath
    {
        $dom = new \DOMDocument();
        @$dom->loadHTML('<?xml encoding="UTF-8">'.$html);
        return new \DOMXPath($dom);
    }

    private function assertCustomerLines(\DOMXPath $xpath, array $expected): void
    {
        $rows = $xpath->query('//table[@class="sw-lines"]/tbody/tr[contains(concat(" ", normalize-space(@class), " "), " sw-item ")]');
        $this->assertSame(count($expected), $rows->length);
        foreach ($rows as $index => $row) {
            $this->assertSame(5, $xpath->query('./td', $row)->length);
            foreach (['sw-qty', 'sw-unit', 'sw-amount'] as $column => $class) {
                $cell = $xpath->evaluate('normalize-space(./td[contains(@class, "'.$class.'")])', $row);
                $this->assertSame($expected[$index][$column], $cell, 'Row '.($index + 1).' '.$class);
            }
        }
    }

    private function assertSummaryAmount(\DOMXPath $xpath, string $label, string $expected): void
    {
        $amounts = $xpath->query('//table[contains(@class, "sw-totals")]//tr[normalize-space(td[1])="'.$label.'"]/td[2]');
        $this->assertSame(1, $amounts->length, $label);
        $this->assertSame($expected, preg_replace('/[^\x{06F0}-\x{06F9}٬]/u', '', $amounts->item(0)->textContent), $label);
    }

    private function assertWarehouseSheet(string $html, int $rows): void
    {
        $xpath = $this->xpath($html);
        $this->assertSame(1, $xpath->query('//main[@class="warehouse-sheet"]')->length);
        $this->assertSame($rows, $xpath->query('//tbody/tr/td/*[@class="collection-checkbox"]')->length);
        foreach (['کد انبار', 'کنترل انبار', 'کنترل جمع‌آوری', 'کنترل نهایی', 'نام و امضا'] as $label) {
            $this->assertStringContainsString($label, $html);
        }
        foreach (['ریال', 'قیمت واحد', 'تخفیف', 'مبلغ نهایی', 'جمع ارزش کالاها', 'هزینه ارسال', 'کارمزد',
            'مبلغ پرداخت‌شده', 'مانده کل حساب مشتری', 'مانده بدهکاری مشتری', 'مشخصات واریز', 'امضای مشتری',
            'امضا و مهر فروشنده', 'class="sw-signatures"'] as $hidden) {
            $this->assertStringNotContainsString($hidden, $html);
        }
    }

    private function printService(): SalesPrintDocumentService
    {
        return app(SalesPrintDocumentService::class);
    }

    private function invoice(array $items, int $invoiceDiscount, int $shipping): Invoice
    {
        $invoice = new Invoice([
            'uuid' => '00482',
            'customer_name' => 'Test Customer',
            'shipping_price' => $shipping,
            'discount_amount' => $invoiceDiscount + collect($items)->sum('line_discount_amount'),
            'invoice_discount_amount' => $invoiceDiscount,
            'discount_allocation_mode' => 'product_lines',
            'status' => Invoice::STATUS_SHIPPED,
        ]);

        $invoice->setRelation('items', $this->invoiceItems($items));
        $invoice->setRelation('payments', collect());
        $invoice->setRelation('preinvoiceOrder', null);
        $invoice->setRelation('shippingMethod', null);
        $invoice->setRelation('customer', null);

        return $invoice;
    }

    private function preinvoice(array $items, int $invoiceDiscount, int $shipping): PreinvoiceOrder
    {
        $order = new PreinvoiceOrder([
            'uuid' => 'P-00482',
            'customer_name' => 'Test Customer',
            'shipping_price' => $shipping,
            'discount_amount' => $invoiceDiscount + collect($items)->sum('line_discount_amount'),
            'invoice_discount_amount' => $invoiceDiscount,
            'discount_allocation_mode' => 'product_lines',
            'status' => PreinvoiceOrder::STATUS_DRAFT,
        ]);

        $order->setRelation('items', $this->preinvoiceItems($items));
        $order->setRelation('shippingMethod', null);
        $order->setRelation('customer', null);
        $order->setRelation('invoice', null);

        return $order;
    }

    private function invoiceItems(array $items): Collection
    {
        return collect($items)->map(function (array $item, int $index): InvoiceItem {
            $model = new InvoiceItem($item + ['product_id' => $index + 1, 'sort_order' => $index + 1]);
            $model->setRelation('product', null);
            $model->setRelation('variant', null);

            return $model;
        });
    }

    private function preinvoiceItems(array $items): Collection
    {
        return collect($items)->map(function (array $item, int $index): PreinvoiceOrderItem {
            $model = new PreinvoiceOrderItem($item + ['product_id' => $index + 1, 'sort_order' => $index + 1]);
            $model->setRelation('product', null);
            $model->setRelation('variant', null);

            return $model;
        });
    }
}
