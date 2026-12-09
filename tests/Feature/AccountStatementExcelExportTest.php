<?php

namespace Tests\Feature;

use App\Models\{Customer, CustomerLedger, Invoice, User};
use App\Support\AccountStatementAccess;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class AccountStatementExcelExportTest extends TestCase
{
    use RefreshDatabase;

    public function test_workbook_contains_all_filtered_rows_with_real_numbers_safe_text_and_matching_balances(): void
    {
        $this->withoutVite();
        $owner = User::factory()->create();
        $owner->assignRole(Role::findOrCreate('Owner', 'web'));
        $this->actingAs($owner);
        $customer = Customer::factory()->create(['opening_balance' => -1000]);
        $other = Customer::factory()->create();
        $entry = static function ($customer, $date, $amount, $note = null, $reference = null) {
            $row = new CustomerLedger(['customer_id' => $customer->id, 'type' => 'debit', 'amount' => $amount,
                'note' => $note, 'reference_type' => $reference ? Invoice::class : null, 'reference_id' => $reference?->id]);
            $row->created_at = $date;
            $row->save();
            return $row;
        };
        $entry($customer, '2026-09-30 10:00:00', 100);
        for ($i = 0; $i < 26; $i++) $entry($customer, '2026-10-01 10:00:00', 10, '=1+1');
        $invoice = Invoice::withoutEvents(fn () => Invoice::create(['uuid' => '000123', 'customer_id' => $customer->id,
            'total' => 500, 'status' => Invoice::STATUS_NOT_SHIPPED]));
        $excluded = $entry($customer, '2026-10-01 11:00:00', 500, null, $invoice);
        $entry($customer, '2026-10-03 10:00:00', 400, 'outside-range');
        $entry($other, '2026-10-01 10:00:00', 999, 'other-customer');
        $url = route('account-statements.show', $customer);
        $range = '?from=1405/07/09&to=1405/07/09';
        $page = $this->get($url.$range)->assertOk();
        $print = $this->get($url.$range.'&print=1&page=2')->assertOk();
        $this->assertSame(25, $page['ledgers']->count());
        $this->assertSame(27, $print['ledgers']->count());
        $this->assertSame($page['rangeTotals'], $print['rangeTotals']);
        $response = $this->get($url.$range.'&export=xlsx&page=2')->assertOk();
        $response->assertDownload('account-statement-'.$customer->id.'.xlsx');
        $response->assertHeader('content-type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        $book = IOFactory::load($response->baseResponse->getFile()->getPathname());
        $sheet = $book->getActiveSheet();
        $this->assertTrue($sheet->getRightToLeft());
        $this->assertSame('000123', $sheet->getCell('B5')->getValue());
        $this->assertSame(DataType::TYPE_STRING, $sheet->getCell('B5')->getDataType());
        $this->assertSame('غیرمؤثر', $sheet->getCell('G5')->getValue());
        $this->assertEquals($print['ledgerBalances'][$excluded->id], $sheet->getCell('F5')->getValue());
        $this->assertSame('=1+1', $sheet->getCell('C6')->getValue());
        $this->assertSame(DataType::TYPE_STRING, $sheet->getCell('C6')->getDataType());
        $this->assertSame(DataType::TYPE_NUMERIC, $sheet->getCell('D6')->getDataType());
        $this->assertEquals(10, $sheet->getCell('D6')->getValue());
        $this->assertSame(DataType::TYPE_NUMERIC, $sheet->getCell('E6')->getDataType());
        $this->assertEquals(0, $sheet->getCell('E6')->getValue());
        $this->assertSame('1405/07/09', $sheet->getCell('A6')->getValue());
        $this->assertEquals(-900, $sheet->getCell('F3')->getValue());
        $this->assertEquals(260, $sheet->getCell('D32')->getValue());
        $this->assertEquals(-640, $sheet->getCell('F32')->getValue());
        $this->assertSame(32, $sheet->getHighestDataRow());
        $book->disconnectWorksheets();
        $all = $this->get($url.'?export=xlsx&page=2')->assertOk();
        $book = IOFactory::load($all->baseResponse->getFile()->getPathname());
        $this->assertSame(34, $book->getActiveSheet()->getHighestDataRow());
        $book->disconnectWorksheets();
        $this->actingAs(User::factory()->create())->get($url.'?export=xlsx')->assertForbidden();
        $this->get($url.'?print=1')->assertForbidden();
        $reader = User::factory()->create();
        $reader->assignRole(Role::findOrCreate(AccountStatementAccess::ROLE, 'web'));
        $reader->permissions()->attach(DB::table('permissions')->where('key', 'page.finance.accounts')->value('id'));
        $this->actingAs($reader)->get($url.'?export=xlsx')->assertOk();
    }
}
