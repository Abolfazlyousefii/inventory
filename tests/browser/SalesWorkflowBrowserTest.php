<?php

namespace Tests\Browser;

use App\Models\{Cheque, Customer, CustomerLedger, Invoice, InvoicePayment, PreinvoiceDraftReservation, PreinvoiceOrder, Product, ProductVariant, ShippingMethod, User, WarehouseStock};
use App\Support\JalaliDate;
use App\Support\OpenAccountAccess;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Spatie\Permission\Models\{Permission, Role};
use Tests\TestCase;

require_once __DIR__.'/../Support/LargePayloadFixtures.php';

final class SalesWorkflowBrowserTest extends TestCase
{
    use RefreshDatabase;

    private function staff(string $roleName, string $name, string ...$pages): User
    {
        $role = Role::findOrCreate($roleName, 'web');
        foreach ($pages as $page) {
            $key = 'page.'.$page;
            $permission = Permission::where('key', $key)->first() ?? Permission::findOrCreate($key, 'web');
            $permission->forceFill(['key' => $key])->save();
            $role->givePermissionTo($permission);
        }
        $user = User::factory()->create(['name' => $name, 'is_seller' => $roleName === 'Sales', 'is_active' => true, 'can_access_erp' => true]);
        $user->assignRole($role);

        return $user;
    }

    public static function salesCases(): array
    {
        return ['ordinary' => ['ordinary'], 'collect' => ['collect'], 'open' => ['open'], 'partial' => ['partial'], 'credit' => ['credit'], 'limit' => ['limit']];
    }

    /** Chrome sends the real form bodies through the Laravel test kernel, never the running ERP. */
    #[\PHPUnit\Framework\Attributes\DataProvider('salesCases')]
    public function test_sales_review_and_financial_posting(string $scenario): void
    {
        if (! getenv('PLAYWRIGHT_MODULE')) {
            $this->markTestSkipped('Set PLAYWRIGHT_MODULE to the path of a local Playwright installation.');
        }
        $this->assertSame(':memory:', config('database.connections.sqlite.database'));
        \Tests\Support\InventorySqliteTestSchema::forReservationProductLookup();
        config([
            'sales_workflow.enabled' => true, 'tracking_sms.enabled' => false,
            'customer_invoice_payment' => [
                'name' => 'صاحب حساب نمونه', 'national_id' => '••••••••••', 'account' => '••••••••••••',
                'card' => '••••-••••-••••-••••', 'iban' => 'IR••••••••••••••••••••••••',
            ],
        ]);
        Http::fake();
        $staff = [
            'seller' => $this->staff('Sales', 'فروشنده نمونه', 'sales.preinvoices'),
            'manager' => $this->staff('sales-reviewer', 'مدیر فروش نمونه', 'sales.manager_review'),
            'finance' => $this->staff('finance', 'مالی نمونه', 'sales.preinvoice_finance_review', 'sales.invoices'),
            'warehouse' => $this->staff('warehouse', 'انبار نمونه', 'warehouse.collection'),
            'dispatch' => $this->staff('dispatcher', 'ارسال نمونه', 'warehouse.shipping'),
        ];
        ShippingMethod::create(['name' => 'پیک', 'price' => 1_000_000]);
        ShippingMethod::create(['name' => 'داخل شهر (پس کرایه)', 'price' => 800_000]);
        ShippingMethod::create(['name' => 'حضوری', 'price' => 0]);
        $customer = Customer::factory()->create(['name' => 'فروشگاه آفتاب', 'first_name' => 'فروشگاه', 'last_name' => 'آفتاب', 'mobile' => '09120000000']);
        $customer->assignment()->create(['seller_id' => $staff['seller']->id]);
        if ($scenario === 'credit') {
            foreach (['bounced' => 48_200_000, 'in_hand' => 150_000_000, 'deposited' => 34_000_000] as $state => $amount) {
                $payment = InvoicePayment::create(['method'=>'cheque', 'amount'=>$amount, 'customer_id'=>$customer->id,
                    'paid_at'=>today()->subWeek(), 'created_by'=>$staff['finance']->id]);
                $payment->cheque()->create(['amount'=>$amount, 'status'=>'registered', 'cheque_number'=>'TEST-'.$payment->id,
                    'due_date'=>today(), 'collection_state'=>$state]);
            }
        } elseif (in_array($scenario, ['open', 'partial'], true)) {
            $owner = $this->staff('open-credit-owner', 'مدیر نمونه', 'finance.accounts');
            config(['sales_workflow.open_account_manager_ids' => [$owner->id]]);
            OpenAccountAccess::setAllowed($customer, $owner, true);
        } elseif ($scenario === 'limit') {
            $staff['owner'] = $this->staff('diamond-owner', 'مدیریت نمونه', 'finance.accounts');
            config(['sales_workflow.open_account_manager_ids' => [$staff['owner']->id]]);
            $this->assertFalse(OpenAccountAccess::allowed($customer->id));
            $this->assertFalse(OpenAccountAccess::canManage($staff['manager']));
            $this->assertFalse(OpenAccountAccess::canManage($staff['finance']));
        }
        $rows = largePayloadProducts(3);
        foreach ([
            ['گارد مگ‌سیف', 'آیفون ۱۳ مشکی', 10, 3200000],
            ['کابل شارژ سریع', 'دو سر تایپ سی سفید', 8, 1750000],
            ['گلس تمام‌صفحه', 'سامسونگ A55 شفاف', 10, 900000],
        ] as $i => [$name, $model, $quantity, $price]) {
            $rows[$i]['quantity'] = $quantity;
            $rows[$i]['price'] = $price;
            Product::whereKey($rows[$i]['id'])->update(compact('price', 'name') + ['short_barcode' => (string) (8001 + $i)]);
            ProductVariant::whereKey($rows[$i]['variant_id'])->update([
                'variant_code' => (string) (98987600001 + $i * 100000),
                'sell_price' => $price, 'buy_price' => $price * .7, 'variant_name' => $model,
            ]);
        }
        $remaining = fn () => WarehouseStock::orderBy('product_variant_id')->pluck('quantity')->map(fn ($n) => (int) $n)->all();
        $this->assertSame([1000, 1000, 1000], $remaining());

        $process = proc_open(['node', 'tests/browser/sales-workflow.cjs', $scenario], [
            0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => STDERR,
        ], $pipes, base_path());
        try {
            while (($line = fgets($pipes[1])) !== false) {
                [$method, $url, $body, $role] = json_decode($line, true, flags: JSON_THROW_ON_ERROR);
                $this->actingAs($staff[$role]);
                $json = str_starts_with($body ?? '', '{');
                if ($json) {
                    $params = json_decode($body, true, flags: JSON_THROW_ON_ERROR);
                } else {
                    parse_str($body ?? '', $params);
                }
                if ($method === 'POST' && str_ends_with($url, '/return')) {
                    $this->assertEqualsCanonicalizing(['version', '_token', 'note'], array_keys($params));
                    $this->assertDatabaseCount('invoices', 0);
                    $this->assertDatabaseCount('invoice_payments', 0);
                    $this->assertDatabaseCount('cheques', 0);
                }
                $response = $method === 'POST'
                    ? ($json ? $this->postJson($url, $params) : $this->post($url, $params))
                    : $this->get($url);
                $response->assertSessionHasNoErrors();
                $this->assertContains($response->status(), [200, 302], "$role $method $url ".mb_substr(strip_tags($response->getContent()), 0, 180));
                if ($method === 'POST' && $url === '/preinvoice/draft') {
                    $order = PreinvoiceOrder::sole();
                    $deadline = $order->stock_frozen_until;
                    $this->assertSame('manager', $order->sales_stage);
                    $this->assertSame(55_000_000, (int) $order->total_price);
                    $this->assertEqualsWithDelta(86400, now()->diffInSeconds($order->stock_frozen_until), 3);
                    $this->assertSame(28, (int) PreinvoiceDraftReservation::whereNull('released_at')->sum('quantity'));
                    $this->assertSame([990, 992, 990], $remaining());
                }
                if ($method === 'POST' && (str_ends_with($url, '/approve') || str_ends_with($url, '/return'))) {
                    $this->assertDatabaseCount('invoices', 0);
                    $this->assertDatabaseCount('customer_ledgers', 0);
                    $this->assertSame([990, 992, 990], $remaining());
                }
                if ($scenario === 'limit' && $method === 'POST') {
                    if (str_starts_with($url, '/settings/diamond-customers/customers/')) {
                        $this->assertTrue(OpenAccountAccess::allowed($customer->id));
                        $this->assertDatabaseHas('sales_credit_policies', [
                            'customer_id' => $customer->id, 'limit_rial' => 54_000_000, 'rate' => 2.5,
                            'months' => 2, 'fee_mode' => 'simple', 'changed_by' => $staff['owner']->id,
                            'manager_note' => 'توافق داخلی فروشگاه آفتاب',
                        ]);
                        $this->assertDatabaseCount('customer_ledgers', 0);
                    } elseif (str_ends_with($url, '/approve')) {
                        $order = PreinvoiceOrder::sole();
                        $this->assertSame('finance', $order->sales_stage);
                        $this->assertSame(2_650_000, $order->sales_terms['plan']['open_fee']);
                        $this->assertSame(1_650_000, $order->sales_terms['credit']['excess']);
                        $this->assertSame($order->sales_terms['credit']['fingerprint'], $params['credit_version']);
                        $this->assertTrue($order->stock_frozen_until->equalTo($deadline));
                        $this->assertArrayNotHasKey('credit_approval', $order->sales_terms);
                        $this->assertSame(55_650_000, $order->sales_terms['credit']['projected']);
                    }
                }
                if ($method === 'POST' && str_ends_with($url, '/finalize')) {
                    $invoice = Invoice::sole();
                    $this->assertSame(Invoice::STATUS_PENDING_COLLECTION, $invoice->status);
                    $this->assertSame(match ($scenario) {
                        'open' => 53_000_000, 'partial' => 53_600_000, 'limit' => 55_650_000, default => 54_757_100,
                    }, $invoice->total);
                    $this->assertSame(match ($scenario) {
                        'open' => 53_000_000, 'partial' => 28_000_000, 'limit' => 55_650_000, default => 0,
                    }, (int) $customer->fresh()->balance);
                    $this->assertSame(0, PreinvoiceDraftReservation::whereNull('released_at')->count());
                    $this->assertSame([990, 992, 990], $remaining());
                }
                $payload = json_encode([$response->status(), $response->headers->get('Location'),
                    $response->headers->get('Content-Type'), base64_encode($response->getContent())])."\n";
                while ($payload !== '') {
                    $count = fwrite($pipes[0], $payload);
                    $this->assertGreaterThan(0, $count);
                    $payload = substr($payload, $count);
                }
            }
        } finally {
            fclose($pipes[0]);
            fclose($pipes[1]);
            $exit = proc_close($process);
        }
        $this->assertSame(0, $exit);
        if ($scenario === 'credit') {
            $this->assertDatabaseCount('invoices', 0);
            $this->assertDatabaseCount('customer_ledgers', 0);
            $this->assertDatabaseCount('cheques', 3);
            $this->assertSame('manager', PreinvoiceOrder::sole()->sales_stage);
            return;
        }
        $invoice = Invoice::sole();
        if ($scenario === 'limit') {
            $this->assertSame(Invoice::STATUS_PENDING_COLLECTION, $invoice->status);
            $this->assertSame(55_650_000, (int) $invoice->remaining_amount);
            $this->assertSame(2_650_000, (int) $invoice->sales_increase);
            $this->assertSame('debit', CustomerLedger::sole()->type);
            $this->assertSame(55_650_000, (int) CustomerLedger::sole()->amount);
            $this->assertDatabaseCount('invoice_payments', 0);
            $this->assertDatabaseCount('cheques', 0);
            $this->assertDatabaseHas('sales_credit_policies', ['customer_id' => $customer->id, 'limit_rial' => 54_000_000]);
            Http::assertNothingSent();
            return;
        }
        if (in_array($scenario, ['open', 'partial'], true)) {
            $partial = $scenario === 'partial';
            $this->assertSame(Invoice::STATUS_PENDING_COLLECTION, $invoice->status);
            $this->assertSame($partial ? 2 : 0, InvoicePayment::count());
            $this->assertSame($partial ? 1 : 0, Cheque::count());
            $this->assertSame($partial ? 3 : 1, CustomerLedger::count());
            $this->assertSame($partial ? 28_000_000 : 53_000_000, (int) $invoice->remaining_amount);
            $this->assertSame($partial ? 600_000 : 0, (int) $invoice->sales_increase);
            Http::assertNothingSent();
            return;
        }
        $this->assertSame(Invoice::STATUS_SHIPPED, $invoice->status);
        $this->assertSame($staff['seller']->id, $invoice->effective_seller_id);
        $this->assertSame($staff['warehouse']->id, $invoice->warehouse_received_by);
        $this->assertSame($staff['warehouse']->id, $invoice->collection_started_by);
        $this->assertSame($staff['warehouse']->id, $invoice->collected_by);
        $this->assertSame($staff['dispatch']->id, $invoice->shipped_by);
        $collect = $scenario === 'collect';
        $this->assertDatabaseCount('dispatch_receipts', 1);
        $this->assertSame($collect ? 'collect' : 'prepaid', $invoice->dispatchReceipt->method_type);
        $this->assertSame($collect ? 'داخل شهر (پس کرایه)' : 'پیک', $invoice->dispatchReceipt->method_name);
        $this->assertSame(850_000, $invoice->dispatchReceipt->freight);
        $charge = $collect ? 850_000 : 0;
        $this->assertSame($charge, $invoice->dispatchReceipt->charged);
        $this->assertSame(2, (int) $invoice->dispatchReceipt->packages);
        $this->assertSame('گرگان، خیابان نمونه، پلاک ۱۲', $invoice->dispatchReceipt->address);
        $this->assertSame('001208', $invoice->dispatchReceipt->tracking_code);
        $this->assertSame([990, 992, 990], $remaining());
        $this->assertSame(28, (int) $invoice->items->sum('quantity'));
        $this->assertSame(2_000_000, (int) $invoice->discount_amount);
        $this->assertSame(1_757_100, (int) $invoice->sales_increase);
        $this->assertSame(54_757_100 + $charge, (int) CustomerLedger::where('type', 'debit')->sole()->amount);
        $this->assertSame(54_757_100, (int) CustomerLedger::where('type', 'credit')->sum('amount'));
        $this->assertSame(14_000_000, (int) $invoice->payments->where('method', 'cash')->sole()->amount);
        $order = PreinvoiceOrder::sole();
        $this->assertSame(array_map(fn ($key) => $staff[$key]->id, ['seller','manager','finance','manager','finance','warehouse','finance']),
            array_column($order->sales_history, 'user_id'));
        foreach (Cheque::orderBy('cheque_number')->get() as $i => $item) {
            $agreed = $order->sales_terms['plan']['cheques'][$i];
            $this->assertSame($agreed['amount'], $item->amount);
            $this->assertSame($agreed['due_date'], JalaliDate::date($item->due_date));
            $this->assertSame($invoice->id, $item->payment->invoice_id);
        }
        Http::assertNothingSent();
        $this->assertSame(54_757_100 + $charge, $invoice->total);
        $this->assertSame(0, (int) $invoice->shipping_cost);
        $this->assertSame($charge, (int) $invoice->shipping_price);
        $this->assertSame($charge, $invoice->dispatchFreightAmount());
        $this->assertSame($charge, (int) $invoice->remaining_amount);
        $this->assertSame($charge, (int) $customer->fresh()->balance);
        $this->assertSame(54757100, (int) InvoicePayment::sum('amount'));
        $this->assertSame('0089541', InvoicePayment::where('method', 'cash')->sole()->payment_identifier);
        $this->assertDatabaseCount('cheques', 2);
        $cheque = Cheque::where('cheque_number', '0012345')->sole();
        $this->assertSame('000123456', $cheque->account_number);
        $this->assertSame('صاحب حساب نمونه', $cheque->account_holder);
        $this->assertSame('مرکزی', $cheque->branch_name);
        $this->assertSame('registered', $cheque->status);
        $this->assertSame($invoice->id, $cheque->payment->invoice_id);
        $this->assertTrue(PreinvoiceOrder::sole()->sales_terms['spread_fee']);
    }
}
