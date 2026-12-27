<?php

namespace Tests\Feature;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class WarehouseCollectionPrintCompactTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // The global view composer also loads categories for standalone print views.
        Schema::create('categories', function (Blueprint $table) {
            $table->id();
            $table->string('name');
        });
    }

    public function test_collection_copy_lists_each_variant_and_warehouse_without_financial_details(): void
    {
        $html = view('prints.invoice', ['printData' => $this->printData()])->render();
        $text = trim(strip_tags(explode('<body>', $html, 2)[1]));

        foreach ([
            'برگه جمع‌آوری و تحویل', '۰۱۲۳۴', 'فروشگاه ۱۲', '۰۹۱۲۱۲۳۴۵۶۷', 'پلاک ۹', 'باربری ۴',
            'کابل ۲', 'مشکی A۱۵', 'WH-۰۵۱۲', 'WH-۰۵۱۳', 'آبی', 'کابل کوتاه', '× ۲ در هر بسته',
            'مرکزی ۱٬۲۵۰', 'شوروم ۴', '۱٬۲۵۴ عدد', 'جمع‌آوری‌کننده', 'کنترل نهایی', 'تحویل‌گیرنده',
        ] as $label) {
            $this->assertStringContainsString($label, $text);
        }
        $this->assertDoesNotMatchRegularExpression('/[0-9٠-٩]/u', $text);
        $this->assertSame(2, substr_count($html, 'class="collection-checkbox"'));
        $this->assertSame(1, substr_count($html, '<a '));
        $this->assertStringContainsString('href="/vouchers/sales/01234"', $html);
        foreach (['ریال', 'تخفیف', 'بدهکار', 'کارمزد', 'چک', 'محرمانه', '۹۸۷٬۶۵۴', '987654', 'mode=customer'] as $private) {
            $this->assertStringNotContainsString($private, $html);
        }
    }

    public function test_preinvoice_keeps_the_stock_check_warning_and_omits_handover_authorization(): void
    {
        $data = $this->printData();
        $data['documentType'] = 'preinvoice';
        $data['numberLabel'] = 'شماره پیش‌فاکتور';
        $data['items'] = collect();
        $html = view('prints.invoice', ['printData' => $data])->render();

        $this->assertStringContainsString('برگه بررسی موجودی', $html);
        $this->assertStringContainsString('این پیش‌فاکتور مجوز تحویل کالا نیست.', $html);
        $this->assertStringContainsString('هیچ کالایی ثبت نشده است.', $html);
        $this->assertStringNotContainsString('تحویل‌گیرنده', $html);
        $this->assertStringNotContainsString('محرمانه', $html);
    }

    private function printData(): array
    {
        return [
            'mode' => 'warehouse',
            'warehouseSlip' => true,
            'documentType' => 'invoice',
            'number' => '01234',
            'numberLabel' => 'شماره فاکتور',
            'registeredAt' => '2026-12-22',
            'backUrl' => '/vouchers/sales/01234',
            'company' => ['name' => 'شرکت نمونه'],
            'seller' => 'فروشنده 3',
            'status' => 'در انتظار جمع‌آوری',
            'customer' => ['name' => 'فروشگاه ١٢', 'mobile' => '09121234567', 'address' => 'پلاک 9'],
            'shipping' => ['method' => 'باربری 4', 'cost' => 987654, 'description' => 'یادداشت محرمانه'],
            'customerPayment' => ['payee' => 'نام محرمانه'],
            'accountBalance' => ['status' => 'بدهکار', 'amount' => 987654],
            'workflow' => ['cheques' => [['amount' => 987654]]],
            'items' => collect([
                [
                    'productName' => 'کابل 2', 'variantDescription' => 'مشکی A15', 'quantity' => 1250,
                    'sourceWarehouseId' => null, 'inventoryCode' => 'WH-0512', 'unitPrice' => 987654,
                ],
                [
                    'productName' => 'کابل 2', 'variantDescription' => 'آبی', 'quantity' => 4,
                    'sourceWarehouseId' => 7, 'inventoryCode' => 'WH-٠٥١٣', 'lineDiscount' => 987654,
                    'bundle_contents' => [['name' => 'کابل کوتاه', 'variant' => null, 'quantity' => 2]],
                ],
            ]),
        ];
    }
}
