<?php

namespace Tests\Feature;

use App\Models\{Cheque, Customer, CustomerLedger, Invoice, InvoicePayment, PreinvoiceOrder, StockMovement, User, WarehouseInboundReceipt, WarehouseStock};
use App\Services\{CustomerLedgerService, PaymentRegistrationService, SalesHavalehService, WarehouseInboundService, WarehouseStockService};
use App\Support\{CollectionQueue, DispatchQueue};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

require_once __DIR__.'/../Support/LargePayloadFixtures.php';

final class InvoiceCancellationReversalTest extends TestCase
{
    use RefreshDatabase;

    private User $actor;
    private Customer $customer;
    private Invoice $invoice;
    private SalesHavalehService $sales;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());
        Http::fake();
        config(['sales_workflow.enabled' => true, 'tracking_sms.enabled' => false]);
        $this->actor = User::factory()->create();
        $this->actingAs($this->actor);
        $this->sales = app(SalesHavalehService::class);
        $this->customer = Customer::factory()->create(['opening_balance' => 0]);
        $order = PreinvoiceOrder::create([
            'uuid' => '09872', 'customer_id' => $this->customer->id, 'customer_name' => 'آزمایش',
            'customer_mobile' => '09120000000', 'status' => PreinvoiceOrder::STATUS_CONVERTED_TO_INVOICE,
            'total_price' => 500,
        ]);
        $order->forceFill(['sales_stage' => 'completed', 'sales_terms' => [
            'shipping_at_dispatch' => true, 'plan' => ['total' => 500, 'increase' => 0],
        ]])->save();
        $this->invoice = Invoice::create([
            'uuid' => '09872', 'preinvoice_order_id' => $order->id, 'customer_id' => $this->customer->id,
            'customer_name' => 'آزمایش', 'subtotal' => 500, 'total' => 500, 'status' => Invoice::STATUS_READY_TO_SHIP,
        ]);
        $row = largePayloadProducts(1)[0];
        $this->invoice->items()->create([
            'product_id' => $row['product_id'], 'variant_id' => $row['variant_id'],
            'quantity' => 5, 'price' => 100, 'line_total' => 500,
        ]);
        app(CustomerLedgerService::class)->syncInvoiceDebit($this->invoice);
        CustomerLedger::query()->sole()->update(['note' => 'اصل سند مصوب']);
    }

    private function cancel(): WarehouseInboundReceipt
    {
        $this->sales->cancelAndRestore($this->invoice, 'درخواست آزمایشی', $this->actor->id);
        return WarehouseInboundReceipt::query()->where('status', WarehouseInboundReceipt::STATUS_PENDING)->sole();
    }

    private function undo(): Invoice
    {
        return $this->sales->undoCancelAndReserve($this->invoice, 'بازگردانی آزمایشی', $this->actor->id);
    }

    public function test_shipped_invoice_recovers_the_original_dispatch_without_another_charge_or_stock_change(): void
    {
        $sentAt = now()->subDays(3)->startOfSecond();
        $this->invoice->update([
            'status' => Invoice::STATUS_SHIPPED, 'shipped_at' => $sentAt, 'shipped_by' => $this->actor->id,
            'shipping_cost' => 30, 'shipping_price' => 30, 'total' => 530,
        ]);
        CustomerLedger::query()->sole()->update(['amount' => 530]);
        $receipt = $this->invoice->dispatchReceipt()->create([
            'method_name' => 'پیک', 'method_type' => 'courier', 'freight' => 30, 'charged' => 30,
            'address_source' => 'manual', 'packages' => 1, 'tracking_code' => 'QA-12',
            'operator_id' => $this->actor->id, 'operator_name' => 'انبار', 'dispatched_at' => $sentAt,
        ])->fresh();
        $debit = CustomerLedger::query()->sole()->getAttributes();
        $pending = $this->cancel();
        $this->assertSame(0, $this->customer->balance);
        $restored = $this->undo();
        $this->assertTrue(DispatchQueue::shipped()->whereKey($restored->id)->exists());
        $this->assertFalse(DispatchQueue::outgoing()->whereKey($restored->id)->exists());
        $this->assertFalse(CollectionQueue::visible()->whereKey($restored->id)->exists());
        $this->assertTrue($restored->shipped_at->equalTo($sentAt));
        $this->assertSame($receipt->getAttributes(), $restored->dispatchReceipt->getAttributes());
        $this->assertSame(30, (int) $restored->shipping_price);
        $this->assertSame(30, (int) $restored->shipping_cost);
        $this->assertSame(530, (int) $restored->total);
        $this->assertSame(530, $this->customer->balance);
        $this->assertSame($debit, CustomerLedger::query()->sole()->getAttributes());
        $this->assertSame(WarehouseInboundReceipt::STATUS_CANCELLED, $pending->fresh()->status);
        $this->assertSame(PreinvoiceOrder::STATUS_CONVERTED_TO_INVOICE, $restored->preinvoiceOrder->status);
        $this->assertSame(1000, WarehouseStock::query()->sole()->quantity);
        $this->assertSame(0, StockMovement::count());
    }

    public static function statuses(): array
    {
        return [
            [Invoice::STATUS_PENDING_COLLECTION, 500, Invoice::STATUS_PENDING_COLLECTION],
            [Invoice::STATUS_WAREHOUSE_RECEIVED, 500, Invoice::STATUS_WAREHOUSE_RECEIVED],
            [Invoice::STATUS_COLLECTING, 500, Invoice::STATUS_COLLECTING],
            [Invoice::STATUS_READY_TO_SHIP, 500, Invoice::STATUS_READY_TO_SHIP],
            [Invoice::STATUS_PENDING_FINANCE_REAPPROVAL, 500, Invoice::STATUS_PENDING_FINANCE_REAPPROVAL],
            [Invoice::STATUS_PENDING_FINANCE_REAPPROVAL, 600, Invoice::STATUS_PENDING_FINANCE_REAPPROVAL],
            [Invoice::STATUS_RETURNED_TO_SALES_AFTER_COLLECTION, 400, Invoice::STATUS_PENDING_FINANCE_REAPPROVAL],
        ];
    }

    #[DataProvider('statuses')]
    public function test_recovery_keeps_the_correct_queue_and_the_approved_debit(string $before, int $total, string $expected): void
    {
        $this->invoice->update(['status' => $before, 'total' => $total]);
        $this->cancel();
        $this->assertSame($expected, $this->undo()->status);
        $this->assertTrue(CollectionQueue::visible()->whereKey($this->invoice->id)->exists());
        $this->assertSame($expected === Invoice::STATUS_READY_TO_SHIP, DispatchQueue::outgoing()->whereKey($this->invoice->id)->exists());
        $this->assertSame(500, $this->customer->balance);
        $this->assertSame('اصل سند مصوب', CustomerLedger::query()->sole()->note);
    }

    public function test_another_cancellation_creates_one_new_receipt_and_physical_receipt_blocks_reversal(): void
    {
        $first = $this->cancel();
        $this->undo();
        $this->undo();
        $this->assertSame(1, $this->invoice->histories()->where('action_type', 'cancel_reverted')->count());
        $second = $this->cancel();
        $this->assertNotSame($first->id, $second->id);
        $this->assertSame($second->id, $this->cancel()->id);
        app(WarehouseInboundService::class)->receive($second, [[
            'id' => $second->items->sole()->id, 'accepted_quantity' => 5,
            'received_warehouse_id' => WarehouseStockService::centralWarehouseId(), 'note' => null,
        ]], $this->actor->id);
        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('قبلاً توسط انبار دریافت شده است');
        try {
            $this->undo();
        } finally {
            $this->assertSame(1005, WarehouseStock::query()->sole()->quantity);
            $this->assertTrue($this->invoice->fresh()->isCancelled());
            $this->assertSame(0, $this->customer->balance);
        }
    }

    public function test_recovery_respects_shared_cheques_direct_cash_and_later_allocations(): void
    {
        $other = Invoice::create(['uuid' => '09873', 'customer_id' => $this->customer->id, 'customer_name' => 'آزمایش',
            'total' => 500, 'status' => Invoice::STATUS_PENDING_COLLECTION]);
        app(CustomerLedgerService::class)->syncInvoiceDebit($other);
        $payments = app(PaymentRegistrationService::class);
        $payments->registerForInvoice($this->invoice, ['method' => 'cash', 'amount' => 100], $this->customer->id, $this->actor->id);
        $shared = $payments->registerForInvoice(null, [
            'method' => 'cheque', 'amount' => 450, 'due_date' => today()->addDays(30)->toDateString(),
            'cheque_number' => '94815', 'cheque_bank_name' => 'ملت',
        ], $this->customer->id, $this->actor->id);
        $shared->allocatedInvoices()->attach([$this->invoice->id => ['amount' => 300], $other->id => ['amount' => 150]]);
        $ledger = CustomerLedger::query()->orderBy('id')->get()->toArray();
        $this->cancel();
        $this->assertSame([$other->id => 150], $shared->fresh()->shares());
        $this->assertSame(400, $this->undo()->allocatedPaymentTotal());
        $this->assertSame(450, $this->customer->balance);
        $this->assertSame([$this->invoice->id => 300, $other->id => 150], $shared->fresh()->shares());
        $pending = $this->cancel();
        $shared->allocatedInvoices()->updateExistingPivot($other->id, ['amount' => 450]);
        $this->expectException(ValidationException::class);
        try {
            $this->undo();
        } finally {
            $this->assertTrue($pending->fresh()->isPending());
            $this->assertTrue($this->invoice->fresh()->isCancelled());
            $this->assertSame(-50, $this->customer->balance);
            $this->assertSame([$other->id => 450], $shared->fresh()->shares());
            $this->assertSame($ledger, CustomerLedger::query()->orderBy('id')->get()->toArray());
            $this->assertSame(2, InvoicePayment::count());
            $this->assertSame(1, Cheque::count());
        }
    }

    public function test_legacy_receipt_without_share_details_does_not_guess_at_customer_credit(): void
    {
        $payment = app(PaymentRegistrationService::class)->registerForInvoice(
            null, ['method' => 'cash', 'amount' => 100], $this->customer->id, $this->actor->id
        );
        $payment->allocatedInvoices()->attach($this->invoice->id, ['amount' => 100]);
        $pending = $this->cancel();
        $pending->update(['source_meta' => ['customer_id' => $this->customer->id]]);
        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('سهم فاکتور از دریافت‌های قبلی');
        try {
            $this->undo();
        } finally {
            $this->assertTrue($pending->fresh()->isPending());
            $this->assertTrue($this->invoice->fresh()->isCancelled());
            $this->assertSame(-100, $this->customer->balance);
            $this->assertSame([], $payment->fresh()->shares());
        }
    }

    public function test_inconsistent_dispatch_evidence_cannot_reopen_the_invoice_for_a_second_shipment(): void
    {
        $pending = $this->cancel();
        $this->invoice->fresh()->update(['shipped_at' => now()]);
        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('سابقهٔ ارسال');
        try {
            $this->undo();
        } finally {
            $this->assertTrue($pending->fresh()->isPending());
            $this->assertFalse(DispatchQueue::outgoing()->whereKey($this->invoice->id)->exists());
            $this->assertSame(0, $this->customer->balance);
            $this->assertSame(0, StockMovement::count());
        }
    }

    public function test_missing_original_debit_is_not_recreated_from_the_cancelled_invoice(): void
    {
        $pending = $this->cancel();
        CustomerLedger::query()->sole()->delete();
        $this->expectException(ValidationException::class);
        try {
            $this->undo();
        } finally {
            $this->assertTrue($pending->fresh()->isPending());
            $this->assertTrue($this->invoice->fresh()->isCancelled());
            $this->assertSame(0, CustomerLedger::count());
        }
    }
}
