<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\InvoicePayment;
use App\Models\PreinvoiceOrder;
use App\Services\SalesPrintDocumentService;
use App\Support\SalesActivityFormat;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Tests\TestCase;

class CustomerInvoicePrintBalanceTest extends TestCase
{
    use RefreshDatabase;

    public function test_customer_invoice_shows_only_positive_ledger_debt_as_of_print_time(): void
    {
        $invoice = $this->invoiceWithCustomer(150_000, 50_000, 20_000);
        $invoice->created_at = now()->subDays(30);
        $invoice->total = 50_000;
        $line = new InvoiceItem(['product_id' => 1, 'price' => 50_000, 'quantity' => 1]);
        $line->setRelation('product', null)->setRelation('variant', null);
        $invoice->setRelation('items', collect([$line]));
        $invoice->setRelation('payments', collect([
            new InvoicePayment(['method' => 'cash', 'amount' => 8_000]),
            new InvoicePayment(['method' => 'cheque', 'amount' => 12_000]),
        ]));

        $data = app(SalesPrintDocumentService::class)->invoiceData($invoice, 'customer');

        $this->assertSame(180_000, $data['accountBalance']['amount']);
        $this->assertSame('بدهکار', $data['accountBalance']['status']);
        $this->assertSame(20_000, $data['totals']['paid']);
        $this->assertSame(30_000, $data['totals']['remaining']);
        $this->assertSame('customer', $data['mode']);
        foreach (['prints.invoice', 'prints.partials.sales-invoice-template'] as $view) {
            $html = view($view, ['printData' => $data])->render();
            $this->assertStringContainsString('مانده بدهکاری مشتری', $html);
            $this->assertStringContainsString('۱۸۰٬۰۰۰', $html);
            $this->assertStringContainsString(SalesActivityFormat::date($data['accountBalance']['asOf']), $html);
            foreach (['مانده کل حساب مشتری', 'مانده همین فاکتور', 'مبلغ پرداخت‌شده', 'برنامه پرداخت',
                'پرداخت نقدی', 'شماره چک', '۸٬۰۰۰', '۱۲٬۰۰۰', '۲۰٬۰۰۰', '۳۰٬۰۰۰'] as $hidden) {
                $this->assertStringNotContainsString($hidden, $html);
            }
        }
    }

    public function test_creditor_and_settled_customers_have_no_printed_balance_on_either_document(): void
    {
        $service = app(SalesPrintDocumentService::class);
        foreach ([[0, 20_000, 75_000, -55_000], [5_000, 20_000, 25_000, 0]] as [$opening, $debit, $credit, $balance]) {
            $invoice = $this->invoiceWithCustomer($opening, $debit, $credit);
            $this->assertSame($balance, (int) $invoice->customer->balance);
            $order = $this->preinvoiceFor($invoice->customer);
            foreach ([$service->invoiceData($invoice, 'customer'), $service->preinvoiceData($order, 'customer')] as $data) {
                $this->assertNull($data['accountBalance']);
                $html = view('prints.invoice', ['printData' => $data])->render();
                foreach (['مانده بدهکاری مشتری', 'مانده کل حساب مشتری', 'بستانکار', '۵۵٬۰۰۰'] as $hidden) {
                    $this->assertStringNotContainsString($hidden, $html);
                }
            }
        }
    }

    public function test_transfer_information_and_debt_are_only_printed_on_customer_copies(): void
    {
        config()->set('customer_invoice_payment', [
            'name' => 'Test Payee',
            'national_id' => '1234567890',
            'iban' => 'IR123456789012345678901234',
            'account' => '12345678',
            'card' => '1234-5678-9012-3456',
        ]);

        $invoice = $this->invoiceWithCustomer(50_000, 20_000, 10_000);
        $service = app(SalesPrintDocumentService::class);
        $order = $this->preinvoiceFor($invoice->customer);
        $details = ['مشخصات واریز', 'Test Payee', '۱۲۳۴۵۶۷۸۹۰', 'IR۱۲۳۴۵۶۷۸۹۰۱۲۳۴۵۶۷۸۹۰۱۲۳۴',
            '۱۲۳۴۵۶۷۸', '۱۲۳۴-۵۶۷۸-۹۰۱۲-۳۴۵۶', 'مانده بدهکاری مشتری', '۶۰٬۰۰۰'];
        foreach ([$service->invoiceData($invoice, 'customer'), $service->preinvoiceData($order, 'customer')] as $data) {
            $html = view('prints.partials.sales-invoice-template', ['printData' => $data])->render();
            foreach ($details as $value) {
                $this->assertStringContainsString($value, $html);
            }
        }

        foreach ([$service->invoiceData($invoice, 'warehouse'), $service->preinvoiceData($order, 'warehouse')] as $data) {
            $this->assertNull($data['accountBalance']);
            $this->assertNull($data['customerPayment']);
            $html = view('prints.partials.sales-invoice-template', ['printData' => $data])->render();
            $this->assertStringContainsString('class="warehouse-sheet"', $html);
            foreach ($details as $value) {
                $this->assertStringNotContainsString($value, $html);
            }
        }
    }

    public function test_unlinked_invoice_does_not_claim_a_zero_account_balance(): void
    {
        $invoice = $this->invoiceWithCustomer(0, 0, 0);
        $invoice->setRelation('customer', null);
        $invoice->customer_id = null;

        $data = app(SalesPrintDocumentService::class)->invoiceData($invoice, 'customer');
        $this->assertNull($data['accountBalance']);
        $html = view('prints.partials.sales-invoice-template', ['printData' => $data])->render();
        $this->assertStringNotContainsString('مانده کل حساب مشتری', $html);
        $this->assertStringNotContainsString('مانده بدهکاری مشتری', $html);
    }

    private function preinvoiceFor(Customer $customer): PreinvoiceOrder
    {
        $order = new PreinvoiceOrder([
            'uuid' => 'PRE-BALANCE-TEST',
            'customer_name' => $customer->name,
            'status' => PreinvoiceOrder::STATUS_DRAFT,
        ]);
        return $order->setRelation('customer', $customer)->setRelation('items', collect())
            ->setRelation('seller', null)->setRelation('creator', null)
            ->setRelation('invoice', null)->setRelation('shippingMethod', null);
    }

    private function invoiceWithCustomer(int $opening, int $debit, int $credit): Invoice
    {
        $customer = new Customer([
            'name' => 'Sample customer',
            'opening_balance' => $opening,
        ]);
        // Use the same pre-aggregated attributes as Customer::withBalance().
        $customer->setAttribute('debit_sum', $debit);
        $customer->setAttribute('credit_sum', $credit);

        $invoice = new Invoice([
            'uuid' => 'PRINT-BALANCE-TEST',
            'customer_name' => 'Sample customer',
            'total' => 0,
            'status' => Invoice::STATUS_SHIPPED,
        ]);
        $invoice->setRelation('customer', $customer);
        $invoice->setRelation('items', new Collection());
        $invoice->setRelation('payments', new Collection());
        $invoice->setRelation('preinvoiceOrder', null);
        $invoice->setRelation('shippingMethod', null);

        return $invoice;
    }
}
