<?php

namespace Tests\Feature;

use App\Models\Purchase;
use App\Models\PurchaseReturn;
use App\Models\Supplier;
use App\Models\User;
use App\Services\OperationsOverview\PurchasesOverview;
use App\Services\OperationsOverview\SuppliersOverview;
use App\Support\ArchivedUsers;
use App\Support\JalaliDate;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class OperationsPurchasesOverviewTest extends TestCase
{
    use RefreshDatabase;

    private function purchase(Supplier $supplier, int $amount, string $registration = '2026-10-15 23:59:59'): Purchase
    {
        $purchase = new Purchase([
            'supplier_id' => $supplier->id, 'purchased_at' => '2026-11-01 12:00:00', 'total_amount' => $amount,
        ]);
        $purchase->created_at = $registration;
        $purchase->save();

        return $purchase;
    }

    private function returned(Purchase $purchase, int $amount): PurchaseReturn
    {
        return PurchaseReturn::create([
            'document_number' => (string) $amount, 'submission_token' => (string) Str::uuid(),
            'supplier_id' => $purchase->supplier_id, 'purchase_id' => $purchase->id,
            'warehouse_id' => 1, 'supplier_name' => $purchase->supplier->name,
            'returned_at' => '2026-11-05', 'total_amount' => $amount, 'total_quantity' => 1,
            'created_by' => 1, 'updated_by' => 1,
        ]);
    }

    public function test_totals_and_supplier_history_include_real_invoices_once_and_ignore_voided_returns(): void
    {
        $supplier = Supplier::create(['name' => 'تأمین آزمایشی', 'phone' => '09120000000']);
        $adjustment = Supplier::create(['name' => 'اصلاح موجودی']);
        $adjustment->forceFill(['is_inventory_adjustment_source' => true])->save();
        $this->purchase($adjustment, 800000);
        $purchase = $this->purchase($supplier, 900);
        $this->returned($purchase, 200);
        $this->returned($purchase, 50);
        $other = $this->purchase($supplier, 100, '2026-10-16 00:00:00');
        $this->returned($other, 100)->delete();

        $invoices = new PurchasesOverview();
        $suppliers = new SuppliersOverview();
        $date = ['from' => '2026-10-15', 'to' => '2026-10-15'];
        DB::enableQueryLog();
        $this->assertSame([2, 1000, 250], array_column($invoices->listing([])['stats'], 'value'));
        $this->assertSame([1, 900, 250], array_column($invoices->listing($date)['stats'], 'value'));
        $this->assertSame([$purchase->id], $invoices->listing(['status' => 'returned'])['rows']->pluck('id')->all());
        $this->assertSame([$other->id], $invoices->listing(['status' => 'normal'])['rows']->pluck('id')->all());
        $this->assertSame([1, 2, 1000], array_column($suppliers->listing([])['stats'], 'value'));
        $this->assertSame([1, 1, 900], array_column($suppliers->listing($date)['stats'], 'value'));
        $history = $suppliers->detail($date, $supplier->id);
        $this->assertSame(250, $history['facts'][4]['value']);
        $this->assertSame(1, $history['rows']->total());
        $this->assertSame(['tab' => 'purchases', 'id' => $purchase->id], $history['rows']->first()['cells'][0]['link']);
        $this->assertSame(JalaliDate::dateTime($purchase->created_at), $history['rows']->first()['cells'][1]);
        foreach (DB::getQueryLog() as $statement) {
            $this->assertStringStartsWith('select ', strtolower($statement['query']));
        }
    }

    public function test_pagination_search_and_details_respect_snapshot_lines_and_archived_names(): void
    {
        $user = User::factory()->create();
        config(['personnel.archived_user_ids' => [$user->id]]);
        $supplier = Supplier::create(['name' => 'بازرگانی کاج', 'phone' => '09120123456']);
        Supplier::create(['name' => 'بدون فاکتور']);
        $first = $this->purchase($supplier, 2100);
        $first->update(['user_id' => $user->id]);
        for ($i = 1; $i <= 21; ++$i) {
            $first->items()->create([
                'product_name' => 'گار‌د آزمایشی', 'variant_name' => 'مشکی', 'product_code' => 'A_0'.$i,
                'quantity' => 1, 'buy_price' => 100, 'sell_price' => 160, 'line_total' => 100,
            ]);
            $this->purchase($supplier, 100);
        }

        $invoices = new PurchasesOverview();
        $suppliers = new SuppliersOverview();
        $listing = $invoices->listing(['page' => 2]);
        $this->assertSame([22, 4200, 0], array_column($listing['stats'], 'value'));
        $this->assertCount(7, $listing['rows']);
        $this->assertSame(1, $invoices->listing(['q' => 'A_0'])['rows']->total());
        $this->assertSame(1, $invoices->listing(['q' => 'مشكي'])['rows']->total());
        $this->assertSame(0, $invoices->listing(['q' => '%'])['rows']->total());
        $this->assertSame(22, $invoices->listing(['q' => '+98 912 012 3456'])['rows']->total());
        $this->assertSame(1, $suppliers->listing(['q' => 'کاج'])['rows']->total());
        $this->assertSame(1, $suppliers->listing(['status' => 'without_purchase'])['rows']->total());
        $detail = $invoices->detail(['detail_page' => 2, 'q' => 'unrelated'], $first->id);
        $this->assertSame(['tab' => 'suppliers', 'id' => $supplier->id], $detail['facts'][0]['value']['link']);
        $this->assertSame(ArchivedUsers::LABEL, $detail['facts'][1]['value']);
        $this->assertCount(1, $detail['rows']);
        $this->assertStringContainsString('A_021', $detail['rows']->first()['cells'][0]['sub']);
        $history = $suppliers->detail(['detail_page' => 2], $supplier->id);
        $this->assertCount(2, $history['rows']);
        $this->assertSame(22, $history['rows']->total());
        $this->assertSame(4200, $history['facts'][3]['value']);
    }

    public function test_adjustment_records_cannot_be_opened_by_direct_id(): void
    {
        $supplier = Supplier::create(['name' => 'اصلاح موجودی']);
        $supplier->forceFill(['is_inventory_adjustment_source' => true])->save();
        $purchase = $this->purchase($supplier, 100);
        foreach ([[new SuppliersOverview(), $supplier->id], [new PurchasesOverview(), $purchase->id]] as [$service, $id]) {
            try {
                $service->detail([], $id);
                $this->fail('Inventory adjustments must stay out of commercial purchase reports.');
            } catch (ModelNotFoundException $e) {
                $this->assertSame([$id], $e->getIds());
            }
        }
    }
}
