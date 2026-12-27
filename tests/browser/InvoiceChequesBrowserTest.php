<?php

namespace Tests\Browser;

use App\Models\{Cheque, Customer, CustomerLedger, Invoice, InvoicePayment, Product, ProductVariant, User};
use App\Services\PaymentRegistrationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

require_once __DIR__.'/../Support/LargePayloadFixtures.php';

final class InvoiceChequesBrowserTest extends TestCase
{
    use RefreshDatabase;

    public function test_finance_can_clear_an_invoice_cheque_without_crediting_the_customer_again(): void
    {
        if (!getenv('PLAYWRIGHT_MODULE')) {
            $this->markTestSkipped('Set PLAYWRIGHT_MODULE to your local Playwright installation.');
        }
        $this->assertSame('sqlite', config('database.default'));
        $this->assertSame(':memory:', config('database.connections.sqlite.database'));
        Http::fake();
        $user = User::factory()->create(['name' => 'مدیر نمونه', 'is_active' => true, 'can_access_erp' => true]);
        $user->assignRole(Role::findOrCreate('Admin', 'web'));
        $this->actingAs($user);
        $customer = Customer::factory()->create([
            'name' => 'فروشگاه آفتاب', 'first_name' => 'فروشگاه', 'last_name' => 'آفتاب', 'mobile' => '09120000000',
            'opening_balance' => 0,
        ]);
        $today = today('Asia/Tehran');
        $issued = $today->copy()->subDays(30)->toDateString();
        $invoice = Invoice::create([
            'uuid' => '03152', 'customer_id' => $customer->id, 'customer_name' => $customer->display_name,
            'customer_mobile' => $customer->mobile, 'customer_address' => 'گرگان، خیابان بهار',
            'subtotal' => 100_000_000, 'total' => 100_000_000, 'status' => Invoice::STATUS_PENDING_COLLECTION,
            'document_date' => $issued, 'seller_id' => $user->id,
        ]);
        $item = largePayloadProducts(1)[0];
        Product::whereKey($item['id'])->update(['name' => 'گارد مگ‌سیف']);
        ProductVariant::whereKey($item['variant_id'])->update(['variant_name' => 'آیفون ۱۳ مشکی', 'variant_code' => '987654321']);
        $invoice->items()->create([
            'product_id' => $item['id'], 'variant_id' => $item['variant_id'], 'quantity' => 40, 'price' => 2_500_000,
        ]);
        CustomerLedger::create([
            'customer_id' => $customer->id, 'type' => 'debit', 'amount' => $invoice->total,
            'reference_type' => Invoice::class, 'reference_id' => $invoice->id,
        ]);
        $receipts = app(PaymentRegistrationService::class);
        $receipts->registerForInvoice($invoice, [
            'method' => 'cash', 'amount' => 20_000_000, 'paid_at' => $issued,
        ], $customer->id, $user->id);
        foreach ([
            ['cleared', '004251', 'ملت', 30_000_000, $today->copy()->subDays(6)->toDateString()],
            ['in_hand', '004252', 'ملی', 35_000_000, $today->toDateString()],
        ] as [$state, $number, $bank, $amount, $due]) {
            $payment = $receipts->registerForInvoice($invoice, [
                'method' => 'cheque', 'amount' => $amount, 'cheque_number' => $number, 'cheque_bank_name' => $bank,
                'received_at' => $issued, 'due_date' => $due, 'cheque_status' => 'registered',
                'cheque_customer_name' => $customer->display_name,
            ], $customer->id, $user->id);
            $cheque = $payment->cheque;
            $cheque->forceFill(['collection_state' => $state, 'collection_date' => $state === 'cleared' ? $due : $issued])->save();
            if ($state === 'in_hand') {
                $held = $cheque;
            }
        }
        $this->assertSame(15_000_000, $invoice->fresh()->remaining_amount);
        $ledgerBefore = CustomerLedger::orderBy('id')->get()->toArray();
        $detail = route('invoices.show', $invoice->uuid, false);
        $process = proc_open(['node', 'tests/browser/invoice-cheques.cjs', $detail], [
            0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => STDERR,
        ], $pipes, base_path());
        $this->assertIsResource($process);
        $updates = 0;
        try {
            // An intercepted browser posts the actual form only to Laravel's isolated in-memory test kernel.
            while (($line = fgets($pipes[1])) !== false) {
                [$url, $body] = json_decode($line, true, flags: JSON_THROW_ON_ERROR);
                if ($body !== null) {
                    $this->assertSame($detail.'/cheques/'.$held->id.'/collection', $url);
                    parse_str($body, $params);
                    $this->assertSame('PATCH', $params['_method']);
                    $this->assertSame('cleared', $params['collection_state']);
                    $this->assertNotEmpty($params['collection_date']);
                    $result = $this->from($detail)->patch($url, $params)->assertSessionHasNoErrors()->assertRedirect();
                    $url = parse_url($result->headers->get('Location'), PHP_URL_PATH);
                    $updates++;
                }
                $this->assertSame($detail, $url);
                $payload = base64_encode($this->get($detail)->assertOk()->getContent())."\n";
                while ($payload !== '') {
                    $written = fwrite($pipes[0], $payload);
                    $this->assertGreaterThan(0, $written);
                    $payload = substr($payload, $written);
                }
            }
        } finally {
            fclose($pipes[0]);
            fclose($pipes[1]);
            $exit = proc_close($process);
        }
        $this->assertSame(0, $exit);
        $this->assertSame(1, $updates);
        $this->assertSame($today->toDateString(), $held->fresh()->collection_date->toDateString());
        $this->assertSame(2, Cheque::where('collection_state', 'cleared')->where('status', 'registered')->count());
        $this->assertSame(3, InvoicePayment::count());
        $this->assertSame($ledgerBefore, CustomerLedger::orderBy('id')->get()->toArray());
        $this->assertSame(15_000_000, $invoice->fresh()->remaining_amount);
        $this->assertSame(15_000_000, (int) $customer->fresh()->balance);
    }
}
