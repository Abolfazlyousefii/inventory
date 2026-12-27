<?php

namespace Tests\Browser;

use App\Models\{Cheque, Customer, CustomerLedger, Invoice, InvoicePayment, User};
use App\Services\{InvoiceChequeSettlement, PaymentRegistrationService, ReceiptAllocationService};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

final class ReceivedChequesBrowserTest extends TestCase
{
    use RefreshDatabase;

    public function test_finance_can_find_and_clear_a_shared_cheque_without_changing_customer_balances(): void
    {
        if (! getenv('PLAYWRIGHT_MODULE')) {
            $this->markTestSkipped('Set PLAYWRIGHT_MODULE to your local Playwright installation.');
        }
        $this->assertSame('sqlite', config('database.default'));
        $this->assertSame(':memory:', config('database.connections.sqlite.database'));
        Http::fake();
        $actor = User::factory()->create(['name' => 'مدیر مالی', 'is_active' => true, 'can_access_erp' => true]);
        $actor->assignRole(Role::findOrCreate('Admin', 'web'));
        $this->actingAs($actor);
        $sellers = collect(['علی کریمی', 'نیما روشن'])->map(fn ($name) => User::factory()->create([
            'name' => $name, 'department' => 'فروش', 'is_active' => true, 'is_seller' => true, 'can_access_erp' => true,
        ]));
        $today = today('Asia/Tehran');
        $previous = app(PaymentRegistrationService::class)->registerForInvoice(null, [
            'method' => 'cheque', 'amount' => 90_000_000, 'cheque_number' => '008180', 'cheque_bank_name' => 'ملی',
            'received_at' => $today->copy()->subMonths(3)->toDateString(), 'due_date' => $today->toDateString(),
        ], Customer::factory()->create(['name' => 'نمونهٔ بایگانی', 'first_name' => 'نمونهٔ', 'last_name' => 'بایگانی'])->id, $actor->id);
        $previous->cheque->update(['collection_state' => null]);
        \Illuminate\Support\Facades\DB::table('cheque_tracking_start')->update([
            'last_payment_id' => $previous->id, 'last_cheque_id' => $previous->cheque->id,
        ]);
        foreach ([
            ['فروشگاه آفتاب', '004252', 'ملت', 185_000_000, 0, 'in_hand'],
            ['موبایل آریا', '320671', 'پاسارگاد', 92_500_000, -2, 'deposited'],
            ['بازرگانی نوین', '781005', 'ملی', 124_000_000, 3, 'in_hand'],
            ['تجارت پارس', '001923', 'سامان', 268_500_000, -5, 'cleared'],
            ['موبایل سپهر', '512486', 'ملت', 74_000_000, -8, 'bounced'],
            ['فروشگاه باران', '603814', 'تجارت', 63_000_000, 1, 'unknown'],
            ['ارتباط گستر', '214850', 'صادرات', 142_000_000, 7, 'in_hand'],
        ] as $i => [$name, $serial, $bank, $amount, $days, $state]) {
            $issued = $today->copy()->subDays(14 + $i * 3)->toDateString();
            [$first, $last] = explode(' ', $name, 2);
            $customer = Customer::factory()->create([
                'name' => $name, 'first_name' => $first, 'last_name' => $last, 'mobile' => '0912000000'.$i,
                'opening_balance' => 0, 'is_active' => true,
            ]);
            $seller = $sellers[$i % 2];
            $customer->assignment()->create(['seller_id' => $seller->id]);
            // The first receipt covers two invoices. The last is a customer receipt with no invoice yet.
            $shares = [];
            $invoice = null;
            $parts = match ($i) {
                0 => [110_000_000, 75_000_000],
                6 => [],
                default => [$amount],
            };
            foreach ($parts as $j => $share) {
                $total = $share + 20_000_000;
                $invoice = Invoice::create([
                    'uuid' => sprintf('%05d', 3152 + 2 * $i + $j), 'customer_id' => $customer->id,
                    'customer_name' => $name, 'customer_mobile' => $customer->mobile, 'seller_id' => $seller->id,
                    'subtotal' => $total, 'total' => $total, 'status' => Invoice::STATUS_PENDING_COLLECTION,
                    'document_date' => $issued,
                ]);
                CustomerLedger::create([
                    'customer_id' => $customer->id, 'type' => 'debit', 'amount' => $total,
                    'reference_type' => Invoice::class, 'reference_id' => $invoice->id,
                ]);
                $shares[$invoice->id] = $share;
            }
            $due = $today->copy()->addDays($days)->toDateString();
            $payment = app(PaymentRegistrationService::class)->registerForInvoice($i === 0 ? null : $invoice, [
                'method' => 'cheque', 'amount' => $amount, 'cheque_number' => $serial, 'cheque_bank_name' => $bank,
                'received_at' => $issued, 'due_date' => $due, 'cheque_customer_name' => $name,
                'cheque_status' => 'registered',
            ], $customer->id, $actor->id);
            $payment->cheque->update([
                'collection_state' => $state === 'unknown' ? null : $state,
                'collection_date' => match ($state) {
                    'cleared', 'deposited', 'bounced' => $due, 'in_hand' => $issued, default => null,
                },
            ]);
            if ($i === 0) {
                app(ReceiptAllocationService::class)->replace($payment, $shares);
                $shared = $payment;
            }
            if ($state === 'bounced') {
                $returned = $payment;
                $originalCheque = $payment->cheque;
            }
            if ($serial === '781005') $multi = $payment->cheque;
            if ($serial === '320671') $mixed = $payment->cheque;
        }
        $snapshot = static fn () => [
            CustomerLedger::orderBy('id')->get()->toArray(),
            Customer::withBalance()->orderBy('id')->get()->pluck('balance', 'id')->all(),
            Invoice::orderBy('id')->get()->pluck('remaining_amount', 'id')->all(),
            InvoicePayment::with('allocatedInvoices')->orderBy('id')->get()->toArray(),
        ];
        $before = $snapshot();
        $index = route('finance.cheques.index', [], false);
        $process = proc_open(['node', 'tests/browser/received-cheques.cjs', $index], [
            0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => STDERR,
        ], $pipes, base_path());
        $this->assertIsResource($process);
        $writes = [];
        $actions = ['cleared', 'waiting', 'replace', 'bounced', 'cash', 'bounced', 'split', 'bounced', 'split'];
        try {
            // Chrome can only send cheque requests to this isolated test kernel.
            while (($line = fgets($pipes[1])) !== false) {
                [$method, $url, $body, $accept] = json_decode($line, true, flags: JSON_THROW_ON_ERROR);
                $this->assertStringStartsWith($index, $url);
                $headers = ['Accept' => $accept];
                if ($method === 'GET') {
                    $response = $this->get($url, $headers);
                } else {
                    $this->assertContains($method, ['PATCH', 'POST']);
                    $action = $body['kind'] ?? $body['collection_state'] ?? null;
                    $this->assertSame($actions[count($writes)] ?? 'unexpected', $action);
                    $target = match (count($writes)) {
                        0 => $shared->cheque, 5, 6 => $multi, 7, 8 => $mixed,
                        default => $returned->fresh()->cheque,
                    };
                    if ($action === 'split') {
                        // The Chrome bridge transfers literal form names. Parse indexed inputs like a PHP request.
                        parse_str(http_build_query($body), $body);
                        $this->assertSame(count($writes) === 6 ? '0' : '32500000', $body['cash_amount']);
                        $this->assertSame(count($writes) !== 6, isset($body['cash_reference']));
                        $this->assertArrayNotHasKey('number', $body);
                        $this->assertSame(count($writes) === 6 ? ['50000000', '74000000'] : ['60000000'],
                            array_column($body['replacements'], 'amount'));
                    }
                    if (isset($body['kind'])) {
                        $this->assertSame(route('finance.cheques.resolution', [$target], false), $url);
                        $this->assertSame('POST', $method);
                        $this->assertNotEmpty($body['confirmed']);
                        $this->assertNotEmpty($body['date']);
                        $this->assertNotEmpty($body['note']);
                    } else {
                        $this->assertSame(route('finance.cheques.collection', [$target], false), $url);
                        $this->assertSame('PATCH', $body['_method'] ?? $method);
                        $this->assertNotEmpty($body['collection_date']);
                        $this->assertNotEmpty($body['reason']);
                    }
                    $response = $this->from($index)->call($method, $url, $body, [], [], ['HTTP_ACCEPT' => $accept]);
                    $writes[] = $action;
                    $this->assertSame($before, $snapshot(), 'A cheque action must not post or edit a receipt, allocation, customer balance or ledger.');
                }
                $response->assertSessionHasNoErrors();
                $this->assertContains($response->status(), [200, 302], "$method $url ".mb_substr(strip_tags($response->getContent()), 0, 300));
                $payload = json_encode([$response->status(), $response->headers->get('Location'),
                    $response->headers->get('Content-Type'), base64_encode($response->getContent())])."\n";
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
        $this->assertSame($actions, $writes);
        $successor = $returned->fresh()->cheque;
        $this->assertNotSame($originalCheque->id, $successor->id);
        $this->assertSame('replaced', $originalCheque->fresh()->collection_state);
        $this->assertSame('512486', $originalCheque->fresh()->cheque_number);
        $this->assertSame('008452', $successor->cheque_number);
        $this->assertSame('cash_settled', $successor->collection_state);
        $this->assertSame($originalCheque->amount, $successor->amount);
        $this->assertDatabaseCount('cheque_resolutions', 5);
        foreach ([$multi, $mixed] as $original) {
            $this->assertSame('replaced', $original->fresh()->collection_state);
            $this->assertDatabaseHas('cheque_resolutions', ['cheque_id' => $original->id, 'kind' => 'split']);
            $this->assertSame($original->amount, (int) \Illuminate\Support\Facades\DB::table('cheque_resolution_parts')
                ->where('invoice_payment_id', $original->invoice_payment_id)->sum('amount'));
        }
        $this->assertDatabaseHas('cheque_resolution_parts', ['invoice_payment_id'=>$mixed->invoice_payment_id,
            'cheque_id'=>null, 'amount'=>32_500_000]);
        $this->assertDatabaseHas('cheque_resolutions', ['cheque_id'=>$mixed->id, 'cash_reference'=>'008305']);
        $this->assertDatabaseHas('cheques', ['invoice_payment_id'=>$multi->invoice_payment_id,
            'cheque_number'=>'008831', 'amount'=>50_000_000, 'status'=>'registered']);
        $this->assertDatabaseHas('cheques', ['invoice_payment_id'=>$multi->invoice_payment_id,
            'cheque_number'=>'008832', 'amount'=>74_000_000, 'status'=>'unregistered']);
        $this->assertDatabaseHas('cheques', ['invoice_payment_id'=>$mixed->invoice_payment_id,
            'cheque_number'=>'008833', 'amount'=>60_000_000]);
        $this->assertDatabaseHas('cheque_resolutions', ['cheque_id' => $originalCheque->id, 'kind' => 'waiting']);
        $this->assertDatabaseHas('cheque_resolutions', ['cheque_id' => $originalCheque->id, 'kind' => 'replace', 'replacement_id' => $successor->id]);
        $this->assertDatabaseHas('cheque_resolutions', ['cheque_id' => $successor->id, 'kind' => 'cash', 'cash_reference' => '829406']);
        $this->assertSame(20_000_000, app(InvoiceChequeSettlement::class)->summary($returned->invoice)['outstanding']);
        $this->assertSame('cleared', $shared->cheque->fresh()->collection_state);
        $this->assertSame(1, $shared->cheque->fresh()->collection_revision);
        $this->assertSame($today->toDateString(), $shared->cheque->fresh()->collection_date->toDateString());
        $this->assertSame(2, Cheque::where('collection_state', 'cleared')->count());
        $this->assertSame($before, $snapshot());
        Http::assertNothingSent();
    }
}
