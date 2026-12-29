<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\PreinvoiceOrder;
use App\Models\PreinvoiceOrderItem;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Services\PreinvoiceCustomerPdfService;
use App\Services\SalesPrintDocumentService;
use App\Services\SalesPrintFeeAllocator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

final class SalesWorkflowPrintTest extends TestCase
{
    use RefreshDatabase;

    private PreinvoiceOrder $order;
    private Invoice $invoice;
    private SalesPrintDocumentService $service;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'sales_workflow.enabled' => true,
            'sales_workflow.legal_text' => 'شرط نمونه <محرمانه>',
            'customer_invoice_payment' => ['name' => 'صاحب حساب آزمایشی', 'account' => '56789'],
        ]);
        $this->service = app(SalesPrintDocumentService::class);
        $header = [
            'uuid' => '08185', 'customer_name' => 'خریدار آزمایشی', 'shipping_price' => 1_000_000,
            'discount_amount' => 3_000_000, 'invoice_discount_amount' => 3_000_000, 'discount_allocation_mode' => 'product_lines',
        ];
        $this->order = new PreinvoiceOrder($header + ['status' => PreinvoiceOrder::STATUS_PENDING_FINANCE, 'total_price' => 93_654_000]);
        $this->order->forceFill([
            'sales_stage' => 'finance',
            'sales_terms' => ['plan' => [
                'net' => 90_000_000, 'increase' => 3_654_000, 'total' => 93_654_000, 'cash' => 30_000_000,
                'cheques' => [['due_date' => '1405/11/29', 'amount' => 63_654_000]],
            ]],
        ]);
        $this->order->setRelation('invoice', null);
        $this->invoice = new Invoice($header + [
            'status' => Invoice::STATUS_PENDING_COLLECTION, 'total' => 93_654_000, 'sales_increase' => 3_654_000,
        ]);
        $this->invoice->setRelation('payments', collect());
        $this->invoice->setRelation('preinvoiceOrder', $this->order);
        $customer = new Customer(['name' => 'خریدار آزمایشی', 'opening_balance' => 0]);
        $customer->setAttribute('debit_sum', 0);
        $customer->setAttribute('credit_sum', 0);
        foreach ([$this->order, $this->invoice] as $document) {
            $item = $document instanceof Invoice ? new InvoiceItem : new PreinvoiceOrderItem;
            $item->fill(['product_id' => 1, 'quantity' => 2, 'price' => 46_000_000, 'line_total' => 92_000_000]);
            $item->setRelation('product', null)->setRelation('variant', null);
            $document->setRelation('items', collect([$item]))->setRelation('shippingMethod', null)->setRelation('customer', $customer);
        }
    }

    public function test_post_preview_shows_former_staff_without_changing_original_seller_or_customer(): void
    {
        $seller = \App\Models\User::factory()->create(['name' => 'فروشندهٔ بایگانی‌شده']);
        config(['personnel.archived_user_ids' => [$seller->id]]);
        request()->setMethod('POST');
        $this->order->setRelation('seller', $seller);
        $this->invoice->setRelation('seller', $seller);
        foreach ([$this->service->preinvoiceData($this->order, 'customer', true), $this->service->invoiceData($this->invoice, 'customer')] as $data) {
            $this->assertSame('همکار سابق', $data['seller']);
            $this->assertSame('خریدار آزمایشی', $data['customer']['name']);
            $this->assertStringNotContainsString('فروشندهٔ بایگانی‌شده', $this->render($data));
        }
        $this->assertSame('فروشندهٔ بایگانی‌شده', $seller->name);
    }

    private function render(array $data): string
    {
        return view('prints.partials.sales-invoice-template', ['printData' => $data])->render();
    }

    private function assertNoPrintedSchedule(string $html): void
    {
        foreach (['برنامه پرداخت', 'برنامهٔ پرداخت', 'جمع نقدی', 'جمع چک', 'پیش‌پرداخت', 'سررسید',
            '۱۴۰۵/۱۱/۲۹', '۶۳٬۶۵۴٬۰۰۰', '۳۰٬۰۰۰٬۰۰۰'] as $label) {
            $this->assertStringNotContainsString($label, $html);
        }
    }

    private function assertCustomerTable(string $html): \DOMXPath
    {
        $dom = new \DOMDocument();
        @$dom->loadHTML('<?xml encoding="UTF-8">'.$html);
        $xpath = new \DOMXPath($dom);
        $headings = $xpath->query('//table[@class="sw-lines"]/thead/tr/th');
        $this->assertSame(['ردیف', 'نام کالا و مشخصات', 'تعداد', 'فی (ریال)', 'مبلغ کل ردیف (ریال)'],
            array_map(static fn ($heading) => trim($heading->textContent), iterator_to_array($headings)));
        $lines = $xpath->query('//table[@class="sw-lines"]/tbody/tr[contains(@class, "sw-item")]');
        $this->assertGreaterThan(0, $lines->length);
        foreach ($lines as $line) {
            $this->assertSame(5, $xpath->query('./td', $line)->length);
            foreach (['sw-qty', 'sw-unit', 'sw-amount'] as $class) {
                $this->assertSame(1, $xpath->query('./td[contains(@class, "'.$class.'")]', $line)->length);
            }
        }

        return $xpath;
    }

    private function assertShippingAmount(string $html, string $expected): void
    {
        $xpath = $this->assertCustomerTable($html);
        $amount = $xpath->query('//table[contains(@class, "sw-totals")]//tr[normalize-space(td[1])="هزینه ارسال و بسته‌بندی"]/td[2]');
        $this->assertSame(1, $amount->length);
        $this->assertSame($expected, preg_replace('/[^\x{06F0}-\x{06F9}٬]/u', '', $amount->item(0)->textContent));
    }

    public function test_customer_copies_display_the_actual_final_total_and_the_separate_fee(): void
    {
        $this->order->description = 'توضیحات داخلی فروشنده';
        foreach ([$this->service->preinvoiceData($this->order, 'customer'), $this->service->invoiceData($this->invoice, 'customer')] as $data) {
            $html = $this->render($data);
            $this->assertSame($this->order->sales_terms['plan'], $data['workflow']['plan']);
            $this->assertShippingAmount($html, '۱٬۰۰۰٬۰۰۰');
            $this->assertNoPrintedSchedule($html);
            foreach (['مبلغ کل قبل از تخفیف', 'تخفیف کل فاکتور', 'مبلغ نهایی فاکتور', 'کارمزد فروش شرایطی',
                '۳٬۶۵۴٬۰۰۰', '۹۲٬۰۰۰٬۰۰۰', '۳٬۰۰۰٬۰۰۰', '۹۳٬۶۵۴٬۰۰۰', 'شرط نمونه &lt;محرمانه&gt;',
                'مشخصات واریز', 'صاحب حساب آزمایشی', '۵۶۷۸۹', 'امضا و مهر فروشنده', 'امضای مشتری'] as $label) {
                $this->assertStringContainsString($label, $html);
            }
            foreach (['تخفیف واحد', 'تخفیف کالا', 'قیمت تمام‌شده واحد', 'col-discount-', 'مانده کل حساب مشتری', '<محرمانه>',
                '۹۰٬۰۰۰٬۰۰۰', 'مبلغ فروش شرایطی', 'توضیحات داخلی فروشنده', 'product-heading', 'مانده بدهکاری مشتری'] as $label) {
                $this->assertStringNotContainsString($label, $html);
            }
        }
    }

    public function test_open_debt_is_reconciled_without_exposing_the_agreement_on_either_print_copy(): void
    {
        $terms = $this->order->sales_terms;
        $terms['plan']['cash'] = 10_000_000;
        $terms['plan']['open_account'] = true;
        $terms['plan']['open_amount'] = 20_000_000;
        $terms['spread_fee'] = true;
        $this->order->sales_terms = $terms;
        foreach ([$this->service->preinvoiceData($this->order, 'customer'), $this->service->invoiceData($this->invoice, 'customer')] as $data) {
            $this->assertSame($terms['plan'], $data['workflow']['plan']);
            $this->assertTrue($data['workflow']['spreadFee']);
            $html = $this->render($data);
            $this->assertStringContainsString('۹۳٬۶۵۴٬۰۰۰', $html);
            $this->assertStringContainsString('۴۷٬۸۲۷٬۰۰۰', $html);
            $this->assertNoPrintedSchedule($html);
            foreach (['حساب‌باز', '۲۰٬۰۰۰٬۰۰۰', '۱۰٬۰۰۰٬۰۰۰', 'کارمزد فروش شرایطی'] as $private) {
                $this->assertStringNotContainsString($private, $html);
            }
        }
        foreach ([$this->service->preinvoiceData($this->order), $this->service->invoiceData($this->invoice)] as $data) {
            $this->assertSame([], $data['workflow']);
            $warehouse = view('prints.invoice', ['printData' => $data])->render();
            $this->assertStringNotContainsString('حساب‌باز', $warehouse);
            $this->assertStringNotContainsString('ریال', $warehouse);
        }
        $terms['plan']['open_amount']++;
        $this->order->sales_terms = $terms;
        $bad = $this->service->invoiceData($this->invoice, 'customer');
        $this->assertNull($bad['workflow']['plan']);
        $this->assertFalse($bad['workflow']['spreadFee']);
    }

    public function test_historical_open_sale_keeps_already_charged_freight_separate_from_later_collections(): void
    {
        $plan = ['net' => 89_000_000, 'increase' => 0, 'total' => 89_000_000, 'cash' => 0,
            'cheques' => [], 'open_account' => true, 'open_amount' => 89_000_000];
        $this->order->forceFill([
            'shipping_price' => 0, 'total_price' => 89_000_000, 'sales_stage' => 'completed',
            'sales_terms' => ['shipping_at_dispatch' => true, 'plan' => $plan],
        ]);
        $this->invoice->forceFill(['status' => Invoice::STATUS_SHIPPED, 'shipped_at' => now(),
            'shipping_cost' => 1_000_000, 'shipping_price' => 1_000_000, 'sales_increase' => 0, 'total' => 90_000_000]);
        $this->invoice->customer->setAttribute('debit_sum', 90_000_000);
        $this->invoice->customer->setAttribute('credit_sum', 15_000_000);
        $data = $this->service->invoiceData($this->invoice, 'customer');
        $this->assertSame($plan, $data['workflow']['plan']);
        $this->assertSame(0, $data['workflow']['fee']);
        $html = $this->render($data);
        $this->assertShippingAmount($html, '۱٬۰۰۰٬۰۰۰');
        $this->assertStringContainsString('۹۰٬۰۰۰٬۰۰۰', $html);
        $this->assertStringContainsString('۷۵٬۰۰۰٬۰۰۰', $html);
        $this->assertStringNotContainsString('حساب‌باز', $html);
        $this->assertMatchesRegularExpression('/کارمزد فروش شرایطی\s*۰\s*ریال/u', html_entity_decode(strip_tags($html)));
        $this->assertNoPrintedSchedule($html);
    }

    public function test_spread_prices_total_to_the_same_schedule_and_do_not_mutate_the_warehouse_or_accounting_rows(): void
    {
        $this->order->sales_terms = ['spread_fee' => true] + $this->order->sales_terms;
        foreach ([$this->service->preinvoiceData($this->order, 'customer'), $this->service->invoiceData($this->invoice, 'customer')] as $data) {
            $html = $this->render($data);
            $this->assertStringNotContainsString('کارمزد فروش شرایطی', $html);
            $this->assertStringNotContainsString('۴۶٬۰۰۰٬۰۰۰', $html);
            $this->assertStringContainsString('۴۷٬۸۲۷٬۰۰۰', $html);
            $this->assertStringContainsString('۹۵٬۶۵۴٬۰۰۰', $html);
            $this->assertStringContainsString('۹۳٬۶۵۴٬۰۰۰', $html);
            $this->assertNoPrintedSchedule($html);
            $this->assertSame($this->order->sales_terms['plan'], $data['workflow']['plan']);
            $this->assertSame(95_654_000, $data['items']->sum('lineTotal'));
            $this->assertSame($data['totals']['subtotal'], $data['customerGroups']->sum('total'));
            $this->assertSame($data['totals']['total'], $data['totals']['subtotal'] - $data['totals']['invoiceDiscount'] + $data['totals']['shipping']);
        }
        $this->assertSame(46_000_000, (int) $this->order->items->first()->price);
        $this->assertSame(46_000_000, $this->service->invoiceData($this->invoice)['items']->first()['unitPrice']);
        $this->assertSame(3_654_000, $this->invoice->sales_increase);
    }

    public function test_proportional_fee_uses_stable_largest_remainders_and_exact_integer_unit_prices(): void
    {
        $items = collect([
            ['description' => 'الف', 'quantity' => 3, 'unitPrice' => 100, 'lineTotal' => 300],
            ['description' => 'ب', 'quantity' => 1, 'unitPrice' => 200, 'lineTotal' => 200],
            ['description' => 'ج', 'quantity' => 1, 'unitPrice' => 200, 'lineTotal' => 200],
        ]);
        $rows = SalesPrintFeeAllocator::allocate($items, 9);
        $this->assertSame(['الف', 'الف', 'ب', 'ج'], $rows->pluck('description')->all());
        $this->assertSame([2, 1, 1, 1], $rows->pluck('quantity')->all());
        $this->assertSame([101, 102, 203, 202], $rows->pluck('unitPrice')->all());
        $this->assertSame(709, $rows->sum('lineTotal'));
        foreach ($rows as $row) {
            $this->assertSame($row['quantity'] * $row['unitPrice'], $row['lineTotal']);
        }
        $this->assertSame(700, $items->sum('lineTotal'));
    }

    public function test_rounding_keeps_both_prices_on_one_product_row_on_paper_and_pdf(): void
    {
        $terms = $this->order->sales_terms;
        $terms['spread_fee'] = true;
        $terms['plan']['increase']++;
        $terms['plan']['total']++;
        $terms['plan']['cheques'][0]['amount']++;
        $this->order->sales_terms = $terms;
        $this->order->total_price = $terms['plan']['total'];
        $data = $this->service->preinvoiceData($this->order, 'customer');
        $pdfHtml = view('prints.preinvoice-customer-pdf', ['printData' => $data, 'fontFamily' => 'sans-serif'])->render();
        foreach ([$this->render($data), $pdfHtml] as $html) {
            $xpath = $this->assertCustomerTable($html);
            $rows = $xpath->query('//table[@class="sw-lines"]/tbody/tr[contains(@class, "sw-item")]');
            $this->assertSame(1, $rows->length);
            $row = $rows->item(0);
            $this->assertSame('۲', $xpath->evaluate('normalize-space(td[@class="sw-qty"])', $row));
            $this->assertSame('۹۵٬۶۵۴٬۰۰۱', $xpath->evaluate('normalize-space(td[@class="sw-amount"])', $row));
            $this->assertSame('۱ × ۴۷٬۸۲۷٬۰۰۰ ۱ × ۴۷٬۸۲۷٬۰۰۱', $xpath->evaluate('normalize-space(td[@class="sw-unit"])', $row));
            $this->assertStringContainsString('۹۳٬۶۵۴٬۰۰۱', $html);
            $this->assertStringNotContainsString('کارمزد فروش شرایطی', $html);
            $this->assertStringNotContainsString('۶۳٬۶۵۴٬۰۰۱', $html);
            $this->assertNoPrintedSchedule($html);
        }
    }

    public function test_large_proportional_allocations_do_not_round_via_floating_point(): void
    {
        $items = collect([
            ['quantity' => 1, 'unitPrice' => 499_999_999_999_999, 'lineTotal' => 499_999_999_999_999],
            ['quantity' => 1, 'unitPrice' => 500_000_000_000_000, 'lineTotal' => 500_000_000_000_000],
        ]);
        $this->assertSame([549_999_999_999_999, 550_000_000_000_001],
            SalesPrintFeeAllocator::allocate($items, 100_000_000_000_001)->pluck('unitPrice')->all());
    }

    public function test_manager_s_preview_is_explicitly_a_proposal_and_does_not_change_the_ordinary_print(): void
    {
        $this->order->sales_stage = 'manager';
        $this->order->sales_terms = ['spread_fee' => true] + $this->order->sales_terms;
        $data = $this->service->preinvoiceData($this->order, 'customer', true);
        $this->assertFalse($data['workflow']['approved']);
        $html = view('prints.invoice', ['printData' => $data])->render();
        foreach (['پیش‌نویس شرایط فروش', 'پیشنهاد مدیر فروش، تأیید نشده', '۴۷٬۸۲۷٬۰۰۰'] as $label) {
            $this->assertStringContainsString($label, $html);
        }
        $this->assertStringNotContainsString('در انتظار تأیید مدیر فروش', $html);
        $this->assertNoPrintedSchedule($html);
        $this->assertStringNotContainsString('کارمزد فروش شرایطی', $html);
        $ordinary = $this->render($this->service->preinvoiceData($this->order, 'customer'));
        $this->assertStringNotContainsString('۴۷٬۸۲۷٬۰۰۰', $ordinary);
        $this->assertStringNotContainsString('۱۴۰۵/۱۱/۲۹', $ordinary);
    }

    public function test_customer_pdf_uses_the_same_adjusted_prices_without_the_payment_schedule(): void
    {
        $this->order->sales_terms = ['spread_fee' => true] + $this->order->sales_terms;
        $data = $this->service->preinvoiceData($this->order, 'customer');
        $html = view('prints.preinvoice-customer-pdf', ['printData' => $data, 'fontFamily' => 'sans-serif'])->render();
        $this->assertStringContainsString('۴۷٬۸۲۷٬۰۰۰', $html);
        $this->assertCustomerTable($html);
        $this->assertNoPrintedSchedule($html);
        $this->assertStringContainsString('۹۳٬۶۵۴٬۰۰۰', $html);
        $this->assertStringNotContainsString('کارمزد فروش شرایطی', $html);
        $this->assertStringStartsWith('%PDF-', app(PreinvoiceCustomerPdfService::class)->render($data));
    }

    public function test_a_stale_or_mismatched_schedule_cannot_change_printed_unit_prices(): void
    {
        $terms = $this->order->sales_terms;
        $terms['spread_fee'] = true;
        $terms['plan']['cash']++;
        $this->order->sales_terms = $terms;
        $data = $this->service->preinvoiceData($this->order, 'customer');
        $this->assertNull($data['workflow']['plan']);
        $this->assertFalse($data['workflow']['spreadFee']);
        $this->assertSame(46_000_000, $data['items']->first()['unitPrice']);
        $html = $this->render($data);
        $this->assertNoPrintedSchedule($html);
        $this->assertStringContainsString('کارمزد فروش شرایطی', $html);
        $this->assertStringContainsString('۳٬۶۵۴٬۰۰۰', $html);
    }

    public function test_many_cheques_are_available_to_finance_only_even_when_the_fee_is_zero(): void
    {
        $this->order->total_price = 90_000_000;
        $this->order->sales_terms = ['spread_fee' => true, 'plan' => [
            'net' => 90_000_000, 'increase' => 0, 'total' => 90_000_000, 'cash' => 30_000_000,
            'cheques' => array_fill(0, 6, ['amount' => 10_000_000, 'due_date' => '1405/11/29']),
        ]];
        $data = $this->service->preinvoiceData($this->order, 'customer');
        $this->assertCount(6, $data['workflow']['plan']['cheques']);
        $html = $this->render($data);
        $this->assertNoPrintedSchedule($html);
        $this->assertStringNotContainsString('۶۰٬۰۰۰٬۰۰۰', $html);
        $this->assertStringNotContainsString('۱۰٬۰۰۰٬۰۰۰', $html);
        $this->assertStringContainsString('۹۰٬۰۰۰٬۰۰۰', $html);
        $this->assertStringNotContainsString('کارمزد فروش شرایطی', $html);
    }

    public function test_warehouse_preserves_control_fields_without_prices_in_both_stages(): void
    {
        foreach ([$this->service->preinvoiceData($this->order), $this->service->invoiceData($this->invoice)] as $data) {
            $html = view('prints.invoice', ['printData' => $data])->render();
            $this->assertStringContainsString('کنترل انبار', $html);
            $this->assertStringContainsString('کد انبار', $html);
            $this->assertStringNotContainsString('۴۶٬۰۰۰٬۰۰۰', $html);
            $this->assertStringNotContainsString('ریال', $html);
            $this->assertStringContainsString('۰۸۱۸۵', $html);
            $this->assertSame($data['documentType'] === 'preinvoice', str_contains($html, 'مجوز تحویل کالا نیست'));
            $this->assertSame([], $data['workflow']);
            foreach (['تخفیف واحد', 'برنامه پرداخت', '۱۴۰۵/۱۱/۲۹', 'شرط نمونه', 'مانده کل حساب مشتری'] as $label) {
                $this->assertStringNotContainsString($label, $html);
            }
        }
    }

    public function test_only_debt_is_shown_for_an_invoice_in_the_new_workflow(): void
    {
        $this->invoice->customer->setAttribute('credit_sum', 100_000);
        $credit = $this->service->invoiceData($this->invoice, 'customer');
        $this->assertNull($credit['accountBalance']);
        $this->assertStringNotContainsString('مانده بدهکاری مشتری', $this->render($credit));
        $this->invoice->customer->setAttribute('debit_sum', 900_000);
        $data = $this->service->invoiceData($this->invoice, 'customer');
        $this->assertSame(800_000, $data['accountBalance']['amount']);
        $html = $this->render($data);
        $this->assertStringContainsString('مانده بدهکاری مشتری', $html);
        $this->assertStringContainsString('۸۰۰٬۰۰۰', $html);
    }

    public function test_unapproved_preinvoice_does_not_invent_or_reuse_a_payment_agreement(): void
    {
        config(['sales_workflow.legal_text' => '   ']);
        $this->order->sales_stage = 'manager';
        foreach ([$this->order->sales_terms, null] as $terms) {
            $this->order->sales_terms = $terms;
            $data = $this->service->preinvoiceData($this->order, 'customer');
            $html = $this->render($data);
            $this->assertSame('', $data['workflow']['legalText']);
            $this->assertStringContainsString('در انتظار تأیید مدیر فروش', $html);
            $this->assertNoPrintedSchedule($html);
            $this->assertStringContainsString('مبلغ نهایی فاکتور', $html);
            $this->assertStringNotContainsString('۹۳٬۶۵۴٬۰۰۰', $html);
        }
    }

    public function test_changed_invoice_does_not_present_the_previous_cheques_as_current_terms(): void
    {
        $this->invoice->shipping_price = 2_000_000;
        $data = $this->service->invoiceData($this->invoice, 'customer');
        $this->assertNull($data['workflow']['plan']);
        $html = $this->render($data);
        $this->assertNoPrintedSchedule($html);
        $this->assertShippingAmount($html, '۲٬۰۰۰٬۰۰۰');
    }

    public function test_historical_invoice_still_prints_freight_already_charged_without_repricing_instalments(): void
    {
        $terms = $this->order->sales_terms;
        $terms['shipping_at_dispatch'] = true;
        $terms['shipping'] = 0;
        $terms['plan']['net'] = 89_000_000;
        $terms['plan']['total'] = 92_654_000;
        $terms['plan']['cash'] = 29_000_000;
        $this->order->sales_terms = $terms;
        $this->order->shipping_price = 0;
        $this->order->total_price = 92_654_000;
        $this->invoice->shipping_price = 0;
        $this->invoice->total = 92_654_000;
        foreach ([$this->service->preinvoiceData($this->order, 'customer'), $this->service->invoiceData($this->invoice, 'customer')] as $before) {
            $html = $this->render($before);
            $this->assertShippingAmount($html, '۰');
            $this->assertStringContainsString('۹۲٬۶۵۴٬۰۰۰', $html);
            $this->assertSame($terms['plan'], $before['workflow']['plan']);
            $this->assertNoPrintedSchedule($html);
        }
        $this->order->sales_stage = 'completed';
        $this->invoice->forceFill(['status' => Invoice::STATUS_SHIPPED, 'shipped_at' => now(), 'shipping_price' => 1_000_000,
            'shipping_cost' => 1_000_000, 'total' => 93_654_000, 'shipping_method_id' => 10]);
        $this->invoice->setRelation('dispatchShippingMethod', new \App\Models\ShippingMethod(['name' => 'پیک 22']));
        foreach ([false, true] as $spread) {
            $this->order->sales_terms = ['spread_fee' => $spread] + $terms;
            $after = $this->service->invoiceData($this->invoice, 'customer');
            $this->assertSame($terms['plan'], $after['workflow']['plan']);
            $this->assertSame(3_654_000, $after['workflow']['fee']);
            $this->assertSame(93_654_000, $after['totals']['total']);
            $html = $this->render($after);
            $this->assertShippingAmount($html, '۱٬۰۰۰٬۰۰۰');
            $this->assertSame(!$spread, str_contains($html, 'کارمزد فروش شرایطی'));
            $this->assertSame($spread, str_contains($html, '۴۷٬۸۲۷٬۰۰۰'));
            $this->assertNoPrintedSchedule($html);
            $this->assertStringNotContainsString('۲۹٬۰۰۰٬۰۰۰', $html);
            $this->assertStringNotContainsString('۹۲٬۶۵۴٬۰۰۰', $html);
            foreach (['پیک ۲۲', '۹۳٬۶۵۴٬۰۰۰', '۱٬۰۰۰٬۰۰۰'] as $label) {
                $this->assertStringContainsString($label, $html);
            }
        }
    }

    public function test_corporate_customer_copy_renders_persian_numerals_in_text_and_identifiers(): void
    {
        $variant = new ProductVariant(['variant_name' => 'شفاف 2']);
        $variant->setRelation('modelList', null)->setRelation('color', null);
        $this->order->items->first()->setRelation('product', new Product(['name' => 'Galaxy A55']))
            ->setRelation('variant', $variant);
        $data = $this->service->preinvoiceData($this->order, 'customer');
        $data['customer']['mobile'] = '09110001234';
        $data['customer']['name'] = 'آفتاب ١٢';
        $html = $this->render($data);
        $this->assertStringContainsString('آفتاب ۱۲', $html);
        $this->assertStringContainsString('Galaxy A۵۵', $html);
        $this->assertStringContainsString('شفاف ۲', $html);
        $this->assertStringContainsString('۰۹۱۱۰۰۰۱۲۳۴', $html);
        $this->assertDoesNotMatchRegularExpression('/[0-9٠-٩]/u', strip_tags($html));
    }

    public function test_showroom_and_central_stock_share_one_product_price_but_keep_their_own_counts(): void
    {
        $variant = new ProductVariant(['variant_name' => 'گارد مشکی']);
        $variant->setRelation('modelList', null)->setRelation('color', null);
        $central = $this->invoice->items->first();
        $central->setRelation('product', new Product(['name' => 'گارد']))->setRelation('variant', $variant);
        $central->quantity = 1;
        $showroom = clone $central;
        $showroom->source_warehouse_id = 6;
        $this->invoice->setRelation('items', collect([$central, $showroom]));

        $html = $this->render($this->service->invoiceData($this->invoice, 'customer'));
        $xpath = $this->assertCustomerTable($html);
        $this->assertSame(1, $xpath->query('//tr[contains(@class, "sw-item")]')->length);
        $variants = $xpath->query('//*[contains(@class, "sw-variants")]//*[contains(@class, "sw-model")]');
        $this->assertSame(2, $variants->length);
        foreach ($variants as $index => $node) {
            $this->assertStringContainsString('مشکی', $node->textContent);
            $this->assertStringContainsString('۱', $node->textContent);
            $this->assertSame($index === 1, str_contains($node->textContent, 'شوروم'));
        }
        $this->assertSame('۲', $xpath->evaluate('normalize-space(//tr[contains(@class, "sw-item")]/td[contains(@class, "sw-qty")])'));
    }

    public function test_all_active_documents_use_the_customer_layout_but_cancelled_copies_are_archival(): void
    {
        $this->order->sales_stage = null;
        $this->order->sales_terms = null;
        $this->order->total_price = 90_000_000;
        $this->invoice->total = 90_000_000;
        $this->invoice->sales_increase = 0;
        $this->invoice->customer->setAttribute('credit_sum', 100_000);
        foreach ([$this->service->preinvoiceData($this->order, 'customer'), $this->service->invoiceData($this->invoice, 'customer')] as $data) {
            $html = $this->render($data);
            $this->assertCustomerTable($html);
            $this->assertNoPrintedSchedule($html);
            foreach (['تخفیف واحد', 'بستانکار', 'مانده بدهکاری مشتری', 'در انتظار تأیید مدیر فروش'] as $hidden) {
                $this->assertStringNotContainsString($hidden, $html);
            }
            foreach (['مبلغ نهایی فاکتور', '۹۰٬۰۰۰٬۰۰۰', 'شرط نمونه &lt;محرمانه&gt;', 'مشخصات واریز', 'صاحب حساب آزمایشی', 'امضای مشتری'] as $label) {
                $this->assertStringContainsString($label, $html);
            }
        }
        $this->invoice->status = Invoice::STATUS_NOT_SHIPPED;
        $html = $this->render($this->service->invoiceData($this->invoice, 'customer'));
        $this->assertStringContainsString('فقط برای بایگانی', $html);
        $this->assertStringNotContainsString('شرط نمونه', $html);
        $this->assertStringNotContainsString('صاحب حساب آزمایشی', $html);
        $this->assertNoPrintedSchedule($html);
    }
}
