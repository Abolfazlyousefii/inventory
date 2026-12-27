<?php

namespace Tests\Browser;

use App\Models\{Customer, CustomerLedger, Invoice, InvoicePayment, User};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

final class CustomerReceiptBrowserTest extends TestCase
{
    use RefreshDatabase;

    public function test_statement_split_and_reallocation_in_chrome_credit_the_customer_once(): void
    {
        if (!getenv('PLAYWRIGHT_MODULE')) {
            $this->markTestSkipped('Set PLAYWRIGHT_MODULE to your local Playwright installation.');
        }
        $this->assertSame(':memory:', config('database.connections.sqlite.database'));
        Http::fake();
        $user = User::factory()->create(['name' => 'مدیر نمونه', 'is_active' => true, 'can_access_erp' => true]);
        $user->assignRole(Role::findOrCreate('Admin', 'web'));
        $this->actingAs($user);
        $customer = Customer::factory()->create([
            'name' => 'فروشگاه آفتاب', 'first_name' => 'فروشگاه', 'last_name' => 'آفتاب', 'mobile' => '09120000000',
        ]);
        // Create the newest first. The preview must sort by date, not the primary key.
        foreach (['03003' => 150_000_000, '03002' => 250_000_000, '03001' => 200_000_000] as $number => $total) {
            $invoice = Invoice::create([
                'uuid' => $number, 'customer_id' => $customer->id, 'customer_name' => $customer->display_name,
                'subtotal' => $total, 'total' => $total, 'status' => Invoice::STATUS_PENDING_COLLECTION,
                'document_date' => '2026-11-'.substr($number, -2),
            ]);
            $ids[$number] = $invoice->id;
            CustomerLedger::create([
                'customer_id' => $customer->id, 'type' => 'debit', 'amount' => $total,
                'reference_type' => Invoice::class, 'reference_id' => $invoice->id,
            ]);
        }
        $statement = route('account-statements.show', $customer, false);
        $process = proc_open(['node', 'tests/browser/customer-receipt.cjs', $statement], [
            0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => STDERR,
        ], $pipes, base_path());
        $this->assertIsResource($process);
        $posts = 0;
        try {
            // Only the test kernel serves pages. No app login or running local server is used.
            while (($line = fgets($pipes[1])) !== false) {
                [$url, $body] = json_decode($line, true, flags: JSON_THROW_ON_ERROR);
                $this->assertStringStartsWith('/account-statements/', $url);
                if ($body !== null) {
                    parse_str($body, $params);
                    $this->assertArrayNotHasKey('invoice_id', $params);
                    $this->assertSame('manual', $params['allocation_mode']);
                    if (++$posts === 1) {
                        $this->assertSame('400000000', $params['amount']);
                        $this->assertSame('1', $params['confirm_credit']);
                        $this->from($statement)->post($url, $params)->assertSessionHasNoErrors()->assertRedirect($statement);
                        $receipt = InvoicePayment::sole();
                        $this->assertSame(50_000_000, $receipt->unappliedAmount());
                        $this->assertSame(200_000_000, $receipt->shares()[$ids['03001']]);
                        $this->assertSame(150_000_000, $receipt->shares()[$ids['03002']]);
                    } else {
                        $this->assertSame('PUT', $params['_method']);
                        $this->assertSame('allocate', $params['operation']);
                        $this->assertArrayNotHasKey('confirm_credit', $params);
                        $this->put($url, $params)->assertSessionHasNoErrors()->assertRedirect($statement);
                    }
                    $url = $statement;
                }
                $html = $this->get($url)->assertOk()->getContent();
                $payload = base64_encode($html)."\n";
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
        $this->assertSame(2, $posts);
        $receipt = InvoicePayment::sole();
        $this->assertSame(0, $receipt->unappliedAmount());
        $this->assertSame(50_000_000, $receipt->shares()[$ids['03003']]);
        $this->assertSame(100_000_000, Invoice::findOrFail($ids['03003'])->remaining_amount);
        $this->assertSame(400_000_000, (int) CustomerLedger::where('type', 'credit')->sole()->amount);
        $this->assertSame(200_000_000, (int) $customer->fresh()->balance);
    }
}
