<?php

namespace Tests\Feature;

use App\Models\{Customer, CustomerLedger, Invoice, InvoicePayment, Supplier, SupplierLedger, User};
use App\Support\JalaliDate;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class PersonAccountDirectoryExportTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $owner = User::factory()->create();
        $owner->assignRole(Role::findOrCreate('Owner', 'web'));
        $this->actingAs($owner);
    }

    private function entry(Customer $customer, string $date, string $type, int $amount, $source = null): void
    {
        $ledger = new CustomerLedger(['customer_id'=>$customer->id, 'type'=>$type, 'amount'=>$amount,
            'reference_type'=>$source ? $source::class : null, 'reference_id'=>$source?->id, 'note'=>'=1+1']);
        $ledger->created_at = $date;
        $ledger->save();
    }

    public function test_combines_active_assignment_and_period_with_prior_balance_and_excludes_inactive_books(): void
    {
        $seller = User::factory()->create(['name'=>'علی شیرنگی', 'is_active'=>true, 'can_access_erp'=>true]);
        $inactive = User::factory()->create(['name'=>'فروشنده غیرفعال', 'is_active'=>false, 'can_access_erp'=>true]);
        $outside = User::factory()->create(['name'=>'خارج از سامانه', 'is_active'=>true, 'can_access_erp'=>false]);
        $customer = Customer::factory()->create(['opening_balance'=>500, 'name'=>'آزمایش گردش', 'mobile'=>'09123456789']);
        $customer->assignment()->create(['seller_id'=>$seller->id]);
        $this->entry($customer, '2026-09-20', 'debit', 200);
        $invoice = Invoice::withoutEvents(fn () => Invoice::create(['uuid'=>'000042','customer_id'=>$customer->id,
            'total'=>150,'status'=>Invoice::STATUS_SHIPPED]));
        $payment = InvoicePayment::create(['invoice_id'=>$invoice->id, 'customer_id'=>$customer->id, 'amount'=>150, 'method'=>'cash', 'paid_at'=>'2026-10-01 10:00:00']);
        $this->entry($customer, '2026-10-10', 'credit', 150, $payment);
        $this->entry($customer, '2026-10-01 23:59:59', 'debit', 20);
        $this->entry($customer, '2026-10-02', 'credit', 1000);
        $prior = Customer::factory()->create(['opening_balance'=>400]);
        $prior->assignment()->create(['seller_id'=>$seller->id]);
        $this->entry($prior, '2026-09-26', 'debit', 200);
        $cancelled = Invoice::withoutEvents(fn () => Invoice::create(['uuid'=>'000099','customer_id'=>$prior->id,
            'total'=>500,'status'=>Invoice::STATUS_NOT_SHIPPED]));
        $this->entry($prior, '2026-10-01', 'debit', 500, $cancelled);
        $other = Customer::factory()->create();
        $this->entry($other, '2026-10-01', 'debit', 200);
        $filters = ['from'=>'۱۴۰۵/۰۷/۰۹', 'to'=>'1405/07/09', 'seller_id'=>$seller->id, 'status'=>'debtor'];
        $response = $this->get(route('account-statements.index', $filters))->assertOk()
            ->assertSee('خروجی اکسل')->assertSee($seller->name)->assertDontSee($inactive->name)->assertDontSee($outside->name);
        $rows = $response->viewData('customers');
        $this->assertSame(1, $rows->total());
        $item = $rows->first();
        $this->assertEquals([$customer->id,700,20,150,570,2], [$item->id,$item->opening,$item->period_debit,$item->period_credit,$item->balance,$item->document_count]);
        $this->get(route('account-statements.index', array_replace($filters,['status'=>'creditor'])))
            ->assertViewHas('customers', fn ($page) => $page->total() === 0);
        $response = $this->get(route('account-statements.index', $filters + ['page'=>9, 'export'=>'xlsx']))->assertOk()->assertDownload();
        $book = IOFactory::load($response->baseResponse->getFile()->getPathname());
        $summary = $book->getSheet(0);
        $this->assertSame('A4:N5', $summary->getAutoFilter()->getRange());
        $this->assertSame('C5', $summary->getFreezePane());
        $this->assertTrue($summary->getRightToLeft());
        $this->assertSame('09123456789', $summary->getCell('D5')->getValue());
        $this->assertSame(DataType::TYPE_NUMERIC, $summary->getCell('J5')->getDataType());
        $this->assertEquals(570, $summary->getCell('J5')->getValue());
        $this->assertSame('=SUBTOTAL(109,J5:J5)', $summary->getCell('J3')->getValue());
        $details = $book->getSheet(1);
        $this->assertSame(6, $details->getHighestDataRow());
        $this->assertSame('1405/07/09', $details->getCell('E5')->getValue());
        $this->assertSame('=1+1', $details->getCell('L5')->getValue());
        $this->assertSame(DataType::TYPE_STRING, $details->getCell('L5')->getDataType());
        $this->assertEquals(570, $details->getCell('J6')->getValue());
        $book->disconnectWorksheets();
        foreach ([$inactive, $outside] as $user) {
            $this->getJson(route('account-statements.index', ['seller_id'=>$user->id,'export'=>'xlsx']))->assertJsonValidationErrors('seller_id');
        }
        $this->getJson('/account-statements?from=1405/07/10&to=1405/07/09&export=xlsx')->assertJsonValidationErrors('to');
        $this->actingAs(User::factory()->create())->get('/account-statements?export=xlsx')->assertForbidden();
    }

    public function test_invoice_document_date_matches_group_and_individual_exports_and_preserves_number(): void
    {
        $customer = Customer::factory()->create(['opening_balance'=>-20]);
        $invoice = Invoice::withoutEvents(fn () => Invoice::create(['uuid'=>'000042','customer_id'=>$customer->id,
            'total'=>150,'status'=>Invoice::STATUS_SHIPPED, 'document_date'=>'2026-10-01']));
        $this->entry($customer, '2026-10-10 15:43:00', 'debit', 150, $invoice);
        $range = ['from'=>'1405/07/09', 'to'=>'1405/07/09'];
        $this->get(route('account-statements.show', [$customer->id] + $range))->assertOk()
            ->assertViewHas('rangeTotals', fn ($totals) => $totals['closing'] === 130)
            ->assertSee('ثبت در سامانه');
        $file = $this->get(route('account-statements.index', $range + ['export'=>'xlsx']))->assertDownload();
        $book = IOFactory::load($file->baseResponse->getFile()->getPathname());
        $this->assertSame('000042', $book->getSheet(1)->getCell('F5')->getValue());
        $this->assertEquals(130, $book->getSheet(0)->getCell('J5')->getValue());
        $book->disconnectWorksheets();
    }

    public function test_excel_includes_all_pages_and_preserves_distinct_supplier_and_customer_accounts(): void
    {
        $customer = Customer::factory()->create(['opening_balance'=>100]);
        $supplier = Supplier::create(['name'=>'=unsafe', 'phone'=>$customer->mobile]);
        $line = SupplierLedger::create(['supplier_id'=>$supplier->id,'type'=>'credit','amount'=>900]);
        $this->entry($customer, $line->created_at->format('Y-m-d'), 'debit', 55);
        $date = JalaliDate::date($line->created_at);
        $this->get(route('account-statements.index', ['from'=>$date,'status'=>'creditor']))
            ->assertViewHas('customers', fn ($page) => $page->total() === 1 && $page->first()->account_role === 'supplier');
        $this->get(route('persons.account', ['supplier-only-'.$supplier->id,'from'=>$date]))->assertOk()->assertViewHas('netBalance', -900);
        Customer::factory()->count(21)->create();
        $response = $this->get('/account-statements?export=xlsx&page=2&sort=credit&direction=desc')->assertDownload();
        $book = IOFactory::load($response->baseResponse->getFile()->getPathname());
        $this->assertSame(27, $book->getSheet(0)->getHighestDataRow());
        $this->assertSame('=unsafe', $book->getSheet(0)->getCell('B5')->getValue());
        $this->assertSame(DataType::TYPE_STRING, $book->getSheet(0)->getCell('B5')->getDataType());
        $this->assertEquals(900, $book->getSheet(0)->getCell('K5')->getValue());
        $this->assertSame(6, $book->getSheet(1)->getHighestDataRow());
        $book->disconnectWorksheets();
    }
}
