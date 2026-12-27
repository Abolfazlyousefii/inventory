<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\PreinvoiceOrder;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\SalesReturnDocument;
use App\Models\User;
use App\Models\Warehouse;
use App\Support\JalaliDate;
use App\Support\PageAccessCatalog;
use App\Support\PermissionCatalog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class SellerReturnsReportTest extends TestCase
{
    use RefreshDatabase;

    private const ROUTE = 'finance.reports.seller-returns';

    private User $first;

    private User $second;

    private ProductVariant $variant;

    protected function setUp(): void
    {
        parent::setUp();
        config(['seller_returns.user_ids' => []]);
        $this->withoutVite();
        $this->travelTo(Carbon::parse('2026-12-29 12:00:00'));
    }

    private function report(array $params = []): TestResponse
    {
        return $this->get(route(self::ROUTE, $params + ['date_from' => '1405/08/01', 'date_to' => '1405/09/30']))->assertOk();
    }

    private function invoice(string $number, string $name, ?int $seller, ?int $preSeller, ?string $date, string $status = Invoice::STATUS_SHIPPED): Invoice
    {
        $customer = Customer::factory()->create(['first_name' => 'مشتری', 'last_name' => $name]);
        $order = PreinvoiceOrder::create([
            'uuid' => (string) Str::uuid(), 'created_by' => $this->second->id, 'seller_id' => $preSeller,
            'status' => PreinvoiceOrder::STATUS_CONVERTED_TO_INVOICE, 'customer_id' => $customer->id,
            'customer_name' => 'مشتری '.$name, 'customer_mobile' => $customer->mobile,
            'customer_address' => 'تهران', 'province_id' => 1, 'shipping_id' => 0,
        ]);
        $discount = $number === '00101' ? 10000 : 0;
        $invoice = Invoice::create([
            'uuid' => $number, 'seller_id' => $seller, 'preinvoice_order_id' => $order->id,
            'document_date' => $date, 'customer_name' => 'مشتری '.$name, 'customer_id' => $customer->id,
            'status' => $status, 'subtotal' => 100000 + $discount, 'total' => 100000,
            'invoice_discount_amount' => $discount, 'discount_amount' => $discount,
            'shipped_at' => $status === Invoice::STATUS_SHIPPED ? '2026-12-24 13:15:00' : null,
        ]);
        $invoice->forceFill(['created_at' => $date ?? '2026-12-21 23:59:59'])->save();
        // A repeated SKU on an open invoice must not multiply its sale amount.
        $quantities = $number === '00102' ? [2, 3] : [$discount ? 10 : 5];
        foreach ($quantities as $quantity) {
            $invoice->items()->create([
                'product_id' => $this->variant->product_id, 'variant_id' => $this->variant->id,
                'quantity' => $quantity, 'price' => $discount ? 11000 : 20000,
            ]);
        }

        return $invoice;
    }

    private function returned(InvoiceItem $line, string $condition, int $qty, int $amount, string $status = 'applied'): void
    {
        $warehouse = Warehouse::firstOrCreate(['type' => $condition === 'healthy' ? 'central' : 'return'], [
            'name' => 'انبار '.$condition, 'is_active' => true,
        ]);
        $doc = SalesReturnDocument::create([
            'document_number' => 'SR-'.Str::random(10), 'source_type' => 'internal_invoice',
            'return_flow' => 'physical', 'status' => $status, 'customer_id' => $line->invoice->customer_id,
            'invoice_id' => $line->invoice_id, 'default_destination_warehouse_id' => $warehouse->id,
            'items_count' => 1, 'total_refund_amount' => $amount, 'total_quantity' => $qty,
            'applied_at' => $status === 'applied' ? now() : null,
        ]);
        $doc->items()->create([
            'invoice_item_id' => $line->id, 'product_id' => $line->product_id, 'product_variant_id' => $line->variant_id,
            'item_source' => 'invoice_item', 'item_condition' => $condition, 'destination_warehouse_id' => $warehouse->id,
            'return_quantity' => $qty, 'refund_unit_price' => intdiv($amount, $qty), 'refund_amount' => $amount,
        ]);
    }

    private function seedSales(): void
    {
        $owner = User::factory()->create(['is_active' => true, 'can_access_erp' => true]);
        config(['seller_returns.user_ids' => [$owner->id]]);
        $owner->assignRole(Role::findOrCreate('Owner', 'web'));
        $this->actingAs($owner);
        $sales = ['is_seller' => true, 'is_active' => true, 'can_access_erp' => true, 'department' => 'فروش'];
        $this->first = User::factory()->create(['name' => 'فروشنده یک'] + $sales);
        $this->second = User::factory()->create(['name' => 'فروشنده دو'] + $sales);
        $category = Category::create(['name' => 'گارد']);
        $product = Product::create(['category_id' => $category->id, 'name' => 'گارد نمونه', 'sku' => 'TEST-G', 'price' => 10000]);
        $this->variant = ProductVariant::create(['product_id' => $product->id, 'variant_name' => 'آبی',
            'variant_code' => 'TEST-G-B', 'sell_price' => 10000, 'is_active' => true, 'sales_enabled' => true]);

        $start = JalaliDate::toGregorianDate('1405/08/01').' 00:00:00';
        $a = $this->invoice('00101', 'نارون', $this->first->id, $this->second->id, $start);
        // The invoice date controls the cohort, even if creation, shipment and return were later.
        $a->forceFill(['created_at' => '2026-12-23 11:00:00'])->save();
        $this->invoice('00102', 'بهار', null, $this->first->id, '2026-12-01 11:00:00', Invoice::STATUS_COLLECTING);
        $c = $this->invoice('00103', 'نیلوفر', null, null, null);
        $this->invoice('00104', 'حذف', $this->first->id, null, $start, Invoice::STATUS_NOT_SHIPPED);
        $this->invoice('00105', 'لغو', $this->first->id, null, $start)->update(['cancelled_at' => now()]);
        $this->invoice('00106', 'پیشین', $this->first->id, null, Carbon::parse($start)->subSecond()->toDateTimeString());
        $this->invoice('00107', 'بعدی', $this->second->id, null, '2026-12-22 00:00:00');
        $line = $a->items()->sole();
        $this->returned($line, 'healthy', 2, 20000);
        $this->returned($line, 'damaged', 1, 10000);
        $this->returned($c->items()->sole(), 'damaged', 1, 20000);
        foreach (['pending_warehouse', 'draft', 'cancelled'] as $status) {
            $this->returned($line, 'healthy', 1, 10000, $status);
        }
    }

    public function test_only_current_sales_team_appears_in_filters_totals_print_and_excel(): void
    {
        $this->seedSales();
        $sales = ['is_seller' => true, 'is_active' => true, 'can_access_erp' => true, 'department' => 'فروش'];
        $date = '2026-12-01 11:00:00';
        foreach ([
            ['department' => 'انبار'], ['department' => null], ['is_active' => false],
            ['can_access_erp' => false], ['is_seller' => false],
        ] as $i => $attributes) {
            $other = User::factory()->create($attributes + $sales);
            // An excluded explicit owner must not fall through to an eligible preinvoice creator.
            $invoice = $this->invoice('0800'.$i, 'خارج از گروه', $other->id, $this->first->id, $date);
            $this->returned($invoice->items()->sole(), 'healthy', 1, 20000);
        }
        $this->invoice('08999', 'بدون مالک', null, null, $date)->update(['preinvoice_order_id' => null]);

        $response = $this->report()->assertDontSee('خارج از گروه')->assertDontSee('بدون مالک');
        $this->assertEqualsCanonicalizing([$this->first->id, $this->second->id], array_keys($response->viewData('sellers')));
        $report = $response->viewData('report');
        $this->assertSame(300000, $report['summary']['sales']);
        $this->assertSame(50000, $report['summary']['return_amount']);
        $this->assertCount(3, $report['invoices']);
        $this->assertSame(3, array_sum(array_column($report['months'], 'count')));
        $this->assertEqualsCanonicalizing([$this->first->id, $this->second->id], array_column($report['sellers'], 'seller_id'));

        $query = $response->viewData('query');
        $this->get(route(self::ROUTE.'.export', ['format' => 'print'] + $query))->assertOk()
            ->assertViewHas('report', $report)->assertDontSee('خارج از گروه')->assertDontSee('بدون مالک');
        $download = $this->get(route(self::ROUTE.'.export', ['format' => 'xlsx'] + $query))->assertDownload();
        $book = IOFactory::load($download->baseResponse->getFile()->getPathname());
        $this->assertSame(6, $book->getSheetByName('خلاصه فروشندگان')->getHighestDataRow());
        $this->assertSame(7, $book->getSheetByName('فاکتورهای فروش')->getHighestDataRow());
        $this->assertSame(7, $book->getSheetByName('اقلام برگشتی')->getHighestDataRow());
        $book->disconnectWorksheets();
    }

    public function test_filters_cannot_reintroduce_former_sellers_or_unassigned_invoices(): void
    {
        $this->seedSales();
        $this->second->update(['department' => 'مالی']);
        foreach ([
            ['seller_id' => $this->second->id],
            ['seller_id' => 0],
            ['seller_ids' => [$this->first->id, $this->second->id]],
            ['seller_id' => $this->first->id, 'seller_ids' => [$this->second->id]],
        ] as $params) {
            $this->getJson(route(self::ROUTE, $params))->assertUnprocessable();
            foreach (['print', 'xlsx'] as $format) {
                $this->getJson(route(self::ROUTE.'.export', ['format' => $format] + $params))->assertUnprocessable();
            }
        }

        $this->first->update(['is_seller' => false]);
        $empty = $this->report()->assertViewHas('sellers', [])->viewData('report');
        $this->assertSame([], $empty['invoices']);
        $this->assertSame([], $empty['sellers']);
        $this->assertSame(0, $empty['summary']['sales']);
        $this->assertSame(0, $empty['summary']['return_amount']);
    }

    public function test_report_requires_the_financial_accounts_page_grant(): void
    {
        PermissionCatalog::syncToDatabase();
        $this->assertSame(['page.finance.accounts'], PageAccessCatalog::permissionsForRoute(self::ROUTE));
        $unprivileged = User::factory()->create(['is_active' => true, 'can_access_erp' => true]);
        config(['seller_returns.user_ids' => [$unprivileged->id]]);
        $this->actingAs($unprivileged)->get(route(self::ROUTE))->assertForbidden();
        $this->get(route(self::ROUTE.'.export', ['format' => 'xlsx']))->assertForbidden();
        $reader = User::factory()->create(['is_active' => true, 'can_access_erp' => true]);
        $role = Role::findOrCreate('SellerReturnsReader', 'web');
        $role->givePermissionTo(Permission::where('key', 'page.finance.accounts')->firstOrFail());
        $reader->assignRole($role);
        $this->actingAs($reader)->get(route(self::ROUTE))->assertForbidden();
        $this->get(route(self::ROUTE.'.export', ['format' => 'print']))->assertForbidden();
        $this->get(route(self::ROUTE.'.export', ['format' => 'xlsx']))->assertForbidden();
        $this->get(route('finance.reports.index'))->assertOk()->assertDontSee(route(self::ROUTE), false);
        config(['seller_returns.user_ids' => [$reader->id]]);
        $this->get(route(self::ROUTE))->assertOk();
        $this->get(route(self::ROUTE.'.export', ['format' => 'print']))->assertOk();
        $this->get(route('finance.reports.index'))->assertOk()->assertSee(route(self::ROUTE), false);
    }

    public function test_only_the_two_listed_active_accounts_see_the_report_and_downloads(): void
    {
        $users = User::factory()->count(4)->create(['name' => 'مدیر', 'is_active' => true, 'can_access_erp' => true]);
        config(['seller_returns.user_ids' => [$users[0]->id, $users[1]->id]]);
        foreach ($users as $i => $user) {
            $user->assignRole(Role::findOrCreate($i === 3 ? 'Owner' : 'Admin', 'web'));
            $directory = $this->actingAs($user)->get(route('finance.reports.index'))->assertOk();
            if ($i < 2) {
                $directory->assertSee(route(self::ROUTE), false);
                $this->get(route(self::ROUTE))->assertOk();
                $this->get(route(self::ROUTE.'.export', ['format' => 'print']))->assertOk();
                $this->get(route(self::ROUTE.'.export', ['format' => 'xlsx']))->assertDownload();
            } else {
                $directory->assertDontSee(route(self::ROUTE), false)->assertViewHas('reports', fn ($reports) => count($reports) === 3);
                $this->get(route(self::ROUTE))->assertForbidden();
                foreach (['print', 'xlsx'] as $format) {
                    $this->getJson(route(self::ROUTE.'.export', ['format' => $format, 'seller_id' => $users[0]->id]))->assertForbidden();
                }
            }
        }
    }

    public function test_print_uses_the_same_seller_and_condition_filters_and_rejects_an_invalid_period(): void
    {
        $this->seedSales();
        $params = [
            'format' => 'print', 'date_from' => '۱۴۰۵/۰۸/۰۱', 'date_to' => '۱۴۰۵/۰۹/۳۰',
            'seller_ids' => [$this->first->id], 'condition' => 'damaged',
        ];
        $response = $this->get(route(self::ROUTE.'.export', $params))->assertOk()
            ->assertSee('نارون')->assertSee('بهار')->assertDontSee('نیلوفر');
        $summary = $response->viewData('report')['summary'];
        $this->assertSame(200000, $summary['sales']);
        $this->assertSame(10000, $summary['return_amount']);
        $this->assertSame(1, $summary['return_quantity']);
        $this->assertSame(15, $summary['quantity']);
        $this->assertEqualsWithDelta(6.67, $summary['quantity_rate'], 0.005);
        $params['date_from'] = '1405/10/01';
        $this->getJson(route(self::ROUTE.'.export', $params))->assertUnprocessable()->assertJsonValidationErrors('date_from');
    }

    public function test_one_day_range_accepts_mixed_digits_and_includes_the_last_second_but_not_tomorrow(): void
    {
        $this->seedSales();
        $params = [
            'date_from' => '۱۴۰۵/۹/۳۰', 'date_to' => '١٤٠٥/٠٩/٣٠',
            'seller_ids' => [$this->second->id], 'condition' => 'damaged', 'status' => 'shipped',
        ];
        $response = $this->report($params);
        $query = $response->viewData('query');
        $this->assertSame('1405/09/30', $query['date_from']);
        $this->assertSame('1405/09/30', $query['date_to']);
        $report = $response->viewData('report');
        $this->assertSame(['00103'], array_column($report['invoices'], 'number'));
        $this->assertSame(20000, $report['summary']['return_amount']);
        $this->get(route(self::ROUTE.'.export', ['format' => 'print'] + $query))->assertOk()->assertViewHas('report', $report);
    }

    public function test_custom_range_requires_both_valid_jalali_dates_on_screen_and_in_exports(): void
    {
        $this->seedSales();
        foreach ([
            [['date_from' => '1405/09/01'], 'date_to'],
            [['date_from' => '', 'date_to' => '1405/09/30'], 'date_from'],
            [['date_from' => '1405/09/01', 'date_to' => '۱۴۰۵/۰۹/۳۱'], 'date_to'],
            [['date_from' => '1404/12/30', 'date_to' => '1405/01/01'], 'date_from'],
            [['date_from' => '1405/09/30', 'date_to' => '1405/09/29'], 'date_from'],
        ] as [$params, $field]) {
            $this->getJson(route(self::ROUTE, $params))->assertUnprocessable()->assertJsonValidationErrors($field);
            foreach (['print', 'xlsx'] as $format) {
                $this->getJson(route(self::ROUTE.'.export', $params + ['format' => $format]))
                    ->assertUnprocessable()->assertJsonValidationErrors($field);
            }
        }
    }

    public function test_presets_cross_nowruz_with_the_correct_last_day_of_esfand(): void
    {
        $this->seedSales();
        foreach (['2025-03-21' => ['1403/12/01', '1403/12/30', '1404/01/01'],
            '2026-03-21' => ['1404/12/01', '1404/12/29', '1405/01/01']] as $date => [$start, $end, $today]) {
            $this->travelTo(Carbon::parse($date.' 12:00:00'));
            $response = $this->get(route(self::ROUTE))->assertOk();
            $periods = $response->viewData('presets');
            $this->assertSame([$start, $end], $periods['ماه قبل']);
            $this->assertSame([$today, $today], $periods['این ماه']);
            $this->assertSame([$start, $today], $periods['این ماه و ماه قبل']);
            $this->assertSame($start, $response->viewData('query')['date_from']);
            $this->assertSame($today, $response->viewData('query')['date_to']);
        }
    }

    public function test_issued_cohort_counts_each_invoice_once_and_keeps_later_applied_returns(): void
    {
        $this->seedSales();
        $response = $this->report();
        foreach (['date_from', 'date_to', 'seller_ids[]', 'status', 'condition', 'invoice_filter', 'q', 'sort'] as $field) {
            $response->assertSee('name="'.$field.'"', false);
        }
        $report = $response->viewData('report');
        $summary = $report['summary'];
        foreach (['sales' => 300000, 'shipped' => 200000, 'quantity' => 20, 'count' => 3, 'returned_count' => 2,
            'return_amount' => 50000, 'return_quantity' => 4, 'healthy_amount' => 20000, 'damaged_amount' => 30000,
            'unknown_amount' => 0, 'net' => 250000] as $metric => $expected) {
            $this->assertSame($expected, $summary[$metric], $metric);
        }
        $this->assertEqualsWithDelta(16.67, $summary['rate'], 0.005);
        $this->assertEquals(20, $summary['quantity_rate']);
        $this->assertSame(['1405/08', '1405/09'], array_column($report['months'], 'month'));
        $this->assertSame([100000, 200000], array_column($report['months'], 'sales'));
        $this->assertSame([30000, 20000], array_column($report['months'], 'return_amount'));
        $sellers = collect($report['sellers'])->keyBy('seller_id');
        $this->assertCount(2, $sellers);
        $this->assertSame(200000, $sellers[$this->first->id]['sales']);
        $this->assertSame(30000, $sellers[$this->first->id]['return_amount']);
        $this->assertSame(100000, $sellers[$this->second->id]['sales']);
        $this->assertSame(20000, $sellers[$this->second->id]['return_amount']);
        $rows = collect($report['invoices'])->keyBy('number');
        $this->assertEqualsCanonicalizing(['00101', '00102', '00103'], $rows->keys()->all());
        $this->assertSame($this->first->id, $rows['00101']['seller_id']);
        $this->assertSame($this->first->id, $rows['00102']['seller_id']);
        $this->assertSame($this->second->id, $rows['00103']['seller_id']);
        $this->assertSame('1405/08/01', $rows['00101']['date']);
        $this->assertSame('1405/09/30', $rows['00103']['date']);
        $this->assertCount(2, $rows['00101']['returns']);
        $this->assertSame(70000, $rows['00101']['net']);
        $this->assertSame(0, $rows['00102']['shipped']);
        $this->assertStringContainsString('جمع', $rows['00102']['status']);
    }

    public function test_condition_limits_selected_return_lines_without_reducing_sales_denominators(): void
    {
        $this->seedSales();
        foreach (['healthy' => [20000, 1, 6.67], 'damaged' => [30000, 2, 10.0]] as $condition => [$returned, $count, $rate]) {
            $response = $this->report(['condition' => $condition]);
            $query = $response->viewData('query');
            $this->assertSame($condition, $query['condition']);
            foreach (['print', 'xlsx'] as $format) {
                $response->assertSee(route(self::ROUTE.'.export', $query + ['format' => $format]));
            }
            $report = $response->viewData('report');
            $s = $report['summary'];
            $this->assertSame(300000, $s['sales']);
            $this->assertSame(20, $s['quantity']);
            $this->assertSame(3, $s['count']);
            $this->assertSame($count, $s['returned_count']);
            $this->assertSame($returned, $s['return_amount']);
            $this->assertSame(2, $s['return_quantity']);
            $this->assertSame(300000 - $returned, $s['net']);
            $this->assertEqualsWithDelta($rate, $s['rate'], 0.005);
            $this->assertEquals(10, $s['quantity_rate']);
            $this->assertCount(1, collect($report['invoices'])->firstWhere('number', '00101')['returns']);
        }
    }

    public function test_seller_shipment_return_and_search_filters_update_all_totals(): void
    {
        $this->seedSales();
        foreach ([
            [['seller_id' => $this->first->id], ['00101', '00102'], 30000],
            [['seller_id' => $this->second->id], ['00103'], 20000],
            [['seller_ids' => [$this->first->id, $this->second->id]], ['00101', '00102', '00103'], 50000],
            [['status' => 'shipped'], ['00101', '00103'], 50000],
            [['invoice_filter' => 'returned'], ['00101', '00103'], 50000],
            [['invoice_filter' => 'without'], ['00102'], 0],
            [['invoice_filter' => 'returned', 'condition' => 'healthy'], ['00101'], 20000],
            [['q' => 'نارون'], ['00101'], 30000],
            [['q' => '۰۰۱۰۲'], ['00102'], 0],
            [['seller_id' => $this->second->id, 'q' => 'نارون'], [], 0],
        ] as [$query, $numbers, $returns]) {
            $report = $this->report($query)->viewData('report');
            $this->assertEqualsCanonicalizing($numbers, array_column($report['invoices'], 'number'));
            $this->assertSame(count($numbers), $report['summary']['count']);
            $this->assertSame(100000 * count($numbers), $report['summary']['sales']);
            $this->assertSame($returns, $report['summary']['return_amount']);
            $this->assertSame($returns, array_sum(array_column($report['sellers'], 'return_amount')));
            $this->assertSame($report['summary']['sales'], array_sum(array_column($report['sellers'], 'sales')));
            if (! $numbers) {
                $this->assertNull($report['summary']['rate']);
                $this->assertNull($report['summary']['quantity_rate']);
            }
        }
    }
}
