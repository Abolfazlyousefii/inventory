<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Customer;
use App\Models\CustomerLedger;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\InvoicePayment;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\SalesReturnCorrection;
use App\Models\SalesReturnDocument;
use App\Models\SalesReturnDocumentItem;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\InvoiceChequeSettlement;
use App\Services\PaymentRegistrationService;
use App\Services\ReceiptAllocationService;
use App\Support\InvoiceListReportRow;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class InvoiceReturnCreditTest extends TestCase
{
    use RefreshDatabase;

    private Customer $customer;
    private ProductVariant $variant;
    private Warehouse $warehouse;
    private User $actor;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->actor = User::factory()->create();
        $this->actor->assignRole(Role::findOrCreate('Owner', 'web'));
        $this->actingAs($this->actor);
        $this->customer = Customer::factory()->create();
        $category = Category::create(['name' => 'نمونه']);
        $product = Product::create(['name' => 'کالا', 'sku' => 'RTX', 'category_id' => $category->id, 'price' => 100, 'stock' => 0]);
        $this->variant = ProductVariant::create(['product_id' => $product->id, 'variant_name' => 'رنگ', 'variant_code' => 'RTX1', 'sell_price' => 100, 'stock' => 0]);
        $this->warehouse = Warehouse::firstOrCreate(['type' => 'central', 'name' => 'انبار مرکزی'], ['is_active' => true]);
    }

    private function sale(string $uuid): InvoiceItem
    {
        $invoice = Invoice::create(['uuid' => $uuid, 'customer_id' => $this->customer->id, 'status' => Invoice::STATUS_SHIPPED,
            'customer_name' => 'آزمایشی', 'subtotal' => 1000, 'total' => 1000]);
        return $invoice->items()->create(['product_id' => $this->variant->product_id, 'variant_id' => $this->variant->id,
            'quantity' => 10, 'price' => 100]);
    }

    private function voucher(array $lines, array $overrides = [], ?int $credit = null): SalesReturnDocument
    {
        $total = array_sum(array_column($lines, 1));
        $doc = SalesReturnDocument::create($overrides + [
            'document_number' => 'SR-'.Str::random(10), 'source_type' => SalesReturnDocument::SOURCE_INTERNAL_INVOICE,
            'status' => SalesReturnDocument::STATUS_APPLIED, 'customer_id' => $this->customer->id,
            'invoice_id' => count($lines) === 1 ? $lines[0][0]->invoice_id : null,
            'return_flow' => SalesReturnDocument::FLOW_CONTROLLED, 'default_destination_warehouse_id' => $this->warehouse->id,
            'total_quantity' => $total, 'items_count' => count($lines), 'total_refund_amount' => $total * 100,
            'created_by' => $this->actor->id, 'applied_at' => now(),
        ]);
        foreach ($lines as [$line, $qty]) {
            $doc->items()->create(['invoice_item_id' => $line->id, 'product_id' => $line->product_id,
                'product_variant_id' => $line->variant_id, 'product_name_snapshot' => 'کالا',
                'item_source' => SalesReturnDocumentItem::SOURCE_INVOICE_ITEM, 'item_condition' => SalesReturnDocumentItem::CONDITION_HEALTHY,
                'destination_warehouse_id' => $this->warehouse->id, 'sold_quantity_snapshot' => 10, 'return_quantity' => $qty,
                'unit_price_snapshot' => 100, 'refund_unit_price' => 100, 'refund_amount' => $qty * 100]);
        }
        if ($credit !== 0) {
            CustomerLedger::create(['reference_type' => SalesReturnDocument::class, 'reference_id' => $doc->id,
                'customer_id' => $doc->customer_id, 'type' => 'credit', 'amount' => $credit ?? $total * 100]);
        }
        return $doc;
    }

    public function test_a_posted_return_reduces_the_limit_without_becoming_a_payment_or_reposting_credit(): void
    {
        $line = $this->sale('10001');
        $invoice = Invoice::findOrFail($line->invoice_id);
        $this->voucher([[$line, 2]]);
        $invoice->payments()->create(['customer_id' => $this->customer->id, 'method' => 'cash', 'amount' => 300, 'paid_at' => now()]);
        $before = CustomerLedger::all()->toArray();
        $this->assertSame(500, $invoice->remaining_amount);
        $this->assertSame(300, $invoice->allocatedPaymentTotal());
        $this->assertSame(1000, (int) $invoice->fresh()->total);
        $this->assertSame(500, app(ReceiptAllocationService::class)->options($this->customer)[$invoice->id]['remaining']);
        $this->get(route('invoices.show', $invoice->uuid))->assertOk()->assertSee('برگشت قطعی از فروش');
        $this->getJson(route('invoices.data', ['customer_id' => $this->customer->id, 'include_summary' => 1]))->assertOk();
        $row = Invoice::query()->withAppliedReturns()->selectRaw(Invoice::allocatedPaymentSql().' AS paid_total')
            ->whereKey($invoice->id)->firstOrFail();
        $this->assertSame([1000, 300, 500], array_slice(InvoiceListReportRow::values($row, [], 1), -3));
        $this->assertSame($before, CustomerLedger::all()->toArray());
        $this->assertSame(1, InvoicePayment::count());
    }

    public function test_returns_from_multiple_invoices_are_split_by_source_item_and_a_stale_request_is_rejected(): void
    {
        $first = $this->sale('10002');
        $second = $this->sale('10003');
        $service = app(ReceiptAllocationService::class);
        $this->assertSame(1000, $service->options($this->customer)[$first->invoice_id]['remaining']);
        $this->voucher([[$first, 2], [$second, 3]]);
        $this->voucher([[$second, 7]]);
        $options = $service->options($this->customer);
        $this->assertSame(800, $options[$first->invoice_id]['remaining']);
        $this->assertSame(0, $options[$second->invoice_id]['remaining']);
        $shares = [$first->invoice_id => 800];
        $this->assertSame($shares, $service->validateShares($this->customer, 800, ['allocation_mode' => 'oldest', 'allocations' => $shares]));
        $this->expectException(ValidationException::class);
        $service->validateShares($this->customer, 801, ['allocation_mode' => 'manual', 'allocations' => [$first->invoice_id => 801]]);
    }

    public function test_an_applied_correction_and_an_open_cheque_each_count_once(): void
    {
        $line = $this->sale('10006');
        $invoice = Invoice::findOrFail($line->invoice_id);
        $doc = $this->voucher([[$line, 2]], [], 300);
        $change = SalesReturnCorrection::create([
            'document_id' => $doc->id, 'status' => 'applied', 'requested_by' => $this->actor->id,
            'base_version' => 'test', 'payload' => [], 'before_snapshot' => [], 'proposed_snapshot' => [], 'reason' => 'اصلاح',
        ]);
        CustomerLedger::create(['reference_type' => SalesReturnCorrection::class, 'reference_id' => $change->id,
            'customer_id' => $this->customer->id, 'type' => 'debit', 'amount' => 100]);
        app(PaymentRegistrationService::class)->registerForInvoice($invoice, [
            'method' => 'cheque', 'amount' => 500, 'cheque_number' => '1023', 'cheque_bank_name' => 'ملی',
            'cheque_status' => 'registered', 'received_at' => today()->toDateString(),
            'due_date' => today()->addMonth()->toDateString(),
        ], $this->customer->id, $this->actor->id);

        $summary = app(InvoiceChequeSettlement::class)->summary($invoice->fresh());
        $this->assertSame(300, $summary['uncovered']);
        $this->assertSame(800, $summary['outstanding']);
        $this->assertSame(300, $invoice->fresh()->remaining_amount);
        $this->assertSame(3, CustomerLedger::count());
    }

    public function test_no_guessing_from_cancelled_pending_mismatched_or_unposted_returns(): void
    {
        $line = $this->sale('10004');
        $other = $this->sale('10005');
        $this->voucher([[$line, 1]], ['status' => SalesReturnDocument::STATUS_PENDING_WAREHOUSE]);
        $this->voucher([[$line, 1]], ['cancelled_at' => now()]);
        $this->voucher([[$line, 1]], ['invoice_id' => $other->invoice_id]);
        $this->voucher([[$line, 1]], ['customer_id' => Customer::factory()->create()->id]);
        $this->voucher([[$line, 1]], [], 0);
        $this->voucher([[$line, 1]], [], 101);
        $this->voucher([[$line, 1]], ['total_refund_amount' => 102], 102);
        $this->assertSame(1000, Invoice::findOrFail($line->invoice_id)->remaining_amount);
        $this->assertSame(1000, Invoice::findOrFail($other->invoice_id)->remaining_amount);
    }
}
