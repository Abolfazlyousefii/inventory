<?php

namespace Tests\Feature;

use App\Exports\PaymentReportExport;
use App\Http\Controllers\FinanceReportController;
use App\Models\Customer;
use App\Models\InvoicePayment;
use App\Services\Finance\SellerCommissionDocumentService;
use App\Services\Finance\SellerCommissionSalesPreviewService;
use App\Services\PaymentReportService;
use App\Support\JalaliDate;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Spatie\Permission\Models\Role;
use Tests\Concerns\CreatesSellerCommissionDocuments;
use Tests\TestCase;

class ReceiptAllocationReportsTest extends TestCase
{
    use CreatesSellerCommissionDocuments, RefreshDatabase;

    public function test_one_cheque_is_one_receipt_with_links_to_both_invoices_and_a_credit(): void
    {
        $actor = $this->erpUser();
        $actor->assignRole(Role::findOrCreate('admin', 'web'));
        $customer = Customer::factory()->create();
        $first = $this->makeInvoice($actor, attributes: ['customer_id' => $customer->id]);
        $second = $this->makeInvoice($actor, attributes: ['customer_id' => $customer->id]);
        $receipt = InvoicePayment::create([
            'method' => 'cheque', 'customer_id' => $customer->id, 'amount' => 1300,
            'paid_at' => '2026-07-14', 'created_by' => $actor->id,
        ]);
        $receipt->cheque()->create([
            'cheque_number' => '8877', 'received_at' => '2026-07-14', 'collection_state' => 'in_hand',
            'due_date' => now('Asia/Tehran')->toDateString(), 'amount' => 1300,
        ]);
        $receipt->allocatedInvoices()->attach([$first->id => ['amount' => 800], $second->id => ['amount' => 400]]);

        $service = app(PaymentReportService::class);
        $filters = ['from' => '2026-07-01', 'to' => '2026-07-31', 'customer' => null, 'method' => null, 'bank' => null];
        $report = $service->report($filters);
        $this->assertSame(['count' => 1, 'amount' => 1300], $report['totals']['cheque']);
        $today = collect($report['due'])->firstWhere('key', 'today');
        $this->assertSame(1, $today['count']);
        $this->assertSame(1300, $today['amount']);
        $rows = $service->rows($service->received($filters))->get();
        $service->attachAllocations($rows);
        $this->assertCount(1, $rows);
        $export = (new PaymentReportExport($rows))->array();
        $this->assertSame(1300, $export[0][4]);
        $this->assertStringContainsString($first->uuid, $export[0][9]);
        $this->assertStringContainsString($second->uuid, $export[0][9]);
        $this->assertStringContainsString('تخصیص‌نیافته (100 ریال)', $export[0][9]);

        $url = route('finance.reports.receipts.detail', [
            'date_from' => JalaliDate::date($filters['from']), 'date_to' => JalaliDate::date($filters['to']),
        ]);
        $detail = $this->actingAs($actor)->getJson($url)->assertOk()
            ->assertJsonPath('total', 1)->assertJsonPath('rows.0.url', null)
            ->assertJsonPath('rows.0.unallocated_amount', 100)
            ->assertJsonCount(2, 'rows.0.allocations');
        $links = collect($detail->json('rows.0.allocations'))->keyBy('invoice_id');
        $this->assertSame(route('invoices.show', $first->uuid), $links[$first->id]['url']);
        $this->assertSame(route('invoices.show', $second->uuid), $links[$second->id]['url']);
    }

    public function test_cash_commission_and_sales_reports_use_only_the_applied_part_for_each_seller(): void
    {
        $customer = Customer::factory()->create();
        $alice = $this->erpUser();
        $bob = $this->erpUser();
        $first = $this->makeInvoice($alice, attributes: ['customer_id' => $customer->id]);
        $second = $this->makeInvoice($bob, attributes: ['customer_id' => $customer->id]);
        $base = ['customer_id' => $customer->id, 'method' => 'cash', 'paid_at' => '2026-07-14'];
        $cash = InvoicePayment::create($base + ['amount' => 1300]);
        $cash->allocatedInvoices()->attach([$first->id => ['amount' => 800], $second->id => ['amount' => 400]]);
        InvoicePayment::create($base + ['invoice_id' => $first->id, 'amount' => 100]);
        InvoicePayment::create($base + ['amount' => 500]);
        $cheque = InvoicePayment::create(['method' => 'cheque', 'amount' => 300] + $base);
        $cheque->allocatedInvoices()->attach($second->id, ['amount' => 300]);

        $service = app(PaymentReportService::class);
        $filters = ['from' => '2026-07-01', 'to' => '2026-07-31', 'customer' => null, 'method' => 'cash', 'bank' => null];
        $rows = $service->rows($service->received($filters))->get();
        $service->attachAllocations($rows);
        $this->assertCount(3, $rows);
        $this->assertSame(1900, (int) $rows->sum('amount'));
        $this->assertSame($first->uuid, $rows->firstWhere('invoice_id', $first->id)->invoice_uuid);
        $this->assertSame(500, $rows->firstWhere('amount', 500)->unallocated_amount);
        $this->assertSame(100, $rows->firstWhere('amount', 1300)->unallocated_amount);

        $sales = app(FinanceReportController::class)->salesVisitors(Request::create('/'))->getData();
        $this->assertSame(1600, $sales['totals']['paid_amount']);
        $this->assertSame(400, $sales['totals']['remaining_amount']);
        foreach ([[$alice, $first, 900], [$bob, $second, 400]] as [$owner, $invoice, $expected]) {
            $document = $this->createCommissionDocument($owner, [$invoice]);
            app(SellerCommissionDocumentService::class)->calculateCashCollected($document);
            $this->assertSame($expected, $document->fresh()->cash_collected_amount);
            $preview = app(SellerCommissionSalesPreviewService::class)->report([
                'date_from' => '2026-07-01', 'date_to' => '2026-07-31', 'seller_id' => $owner->id,
            ]);
            $this->assertSame($expected, $preview['summary']['cash_collected']);
        }
    }
}
