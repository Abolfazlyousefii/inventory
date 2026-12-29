<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\InvoiceFlowReportService;
use App\Support\PageAccessCatalog;
use App\Support\PermissionCatalog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class InvoiceFlowReportTest extends TestCase
{
    use RefreshDatabase;
    private function invoice(string $status='ready_to_ship'): int
    {
        return DB::table('invoices')->insertGetId(['uuid'=>'FLOW-'.uniqid(),'customer_name'=>'مشتری تست','status'=>$status,'total'=>100000,'created_at'=>'2026-12-01 08:00:00','updated_at'=>'2026-12-11 08:00:00']);
    }
    private function event(int $id, ?string $from, string $to, string $at, string $action='status', ?int $actor=null): void
    {
        DB::table('sales_havaleh_histories')->insert(['invoice_id'=>$id,'field_name'=>'status','old_value'=>$from,'new_value'=>$to,'done_at'=>$at,'action_type'=>$action,'done_by'=>$actor,'created_at'=>$at,'updated_at'=>$at]);
    }
    private function filters(array $extra=[]): array { return $extra+['from'=>'2026-12-01','to'=>'2026-12-10','reason'=>'','actor_id'=>null]; }
    protected function setUp(): void { parent::setUp(); $this->withoutVite(); $this->travelTo(now()->setDate(2026,12,11)->setTime(12,0)); }

    public function test_site_and_legacy_site_sales_do_not_mix_with_unassigned_internal_rows(): void
    {
        $site = User::where('username', 'ariya_site')->sole();
        config(['personnel.archived_user_ids' => [$site->id]]);
        foreach ([[null, null], [101, null], [102, $site->id]] as [$orderId, $sellerId]) {
            $id = $this->invoice('pending_collection');
            DB::table('invoices')->where('id', $id)->update(['external_order_id' => $orderId, 'seller_id' => $sellerId]);
            $this->event($id, null, 'pending_collection', '2026-12-01 08:00:00');
        }
        $report = app(InvoiceFlowReportService::class)->report($this->filters());
        $groups = collect($report['sellers'])->keyBy('id');
        $this->assertSame(2, $groups['site']['total']);
        $this->assertSame('فروش از طریق سایت', $groups['site']['name']);
        $this->assertSame(1, $groups[0]['total']);
        $this->assertCount(2, collect($report['rows'])->whereStrict('seller_group', 'site'));
    }

    public function test_cohort_uses_first_entry_and_later_outcomes_without_double_counting(): void
    {
        $id=$this->invoice();
        $this->event($id,null,'pending_collection','2026-12-01 08:00:00');
        $this->event($id,'pending_collection','collecting','2026-12-02 08:00:00');
        $this->event($id,'collecting','pending_finance_reapproval','2026-12-11 08:00:00','collection_items_updated');
        $this->event($id,'pending_finance_reapproval','ready_to_ship','2026-12-11 09:00:00');
        $report=app(InvoiceFlowReportService::class)->report($this->filters());
        $this->assertSame(1,$report['total']); $this->assertSame(1,$report['referred']); $this->assertSame(1,$report['groups']['reapproval']);
        $this->event($id,'ready_to_ship','pending_collection','2026-12-05 08:00:00');
        $this->assertSame(0,app(InvoiceFlowReportService::class)->report($this->filters(['from'=>'2026-12-05']))['total']);
    }
    public function test_duplicate_observer_and_same_queue_edits_do_not_inflate_referral_rounds(): void
    {
        $id=$this->invoice('pending_finance_reapproval');
        $this->event($id,null,'pending_collection','2026-12-01 08:00:00');
        $this->event($id,'pending_collection','pending_finance_reapproval','2026-12-01 09:00:00','collection_items_updated');
        $this->event($id,'pending_finance_reapproval','pending_finance_reapproval','2026-12-01 10:00:00','collection_items_updated');
        DB::table('hall_queue_transitions')->insert(['workflow_key'=>'invoice:'.$id,'source_type'=>'invoice','source_id'=>$id,'document_number'=>'test','status_from'=>'pending_collection','status_to'=>'pending_finance_reapproval','entered_at'=>'2026-12-01 09:00:01']);
        $r=app(InvoiceFlowReportService::class)->report($this->filters());
        $this->assertSame(1,$r['referred']); $this->assertSame(1,$r['rounds']);
        $this->event($id,'pending_finance_reapproval','ready_to_ship','2026-12-01 11:00:00');
        $this->event($id,'ready_to_ship','pending_finance_reapproval','2026-12-01 12:00:00','collection_items_updated');
        $again=app(InvoiceFlowReportService::class)->report($this->filters());
        $this->assertSame(1,$again['referred']);$this->assertSame(2,$again['rounds']);
    }
    public function test_direct_open_cancelled_and_missing_traces_are_separate_and_reconcile(): void
    {
        foreach (['ready_to_ship','collecting','not_shipped','shipped'] as $status) {
            $id=$this->invoice($status); $this->event($id,null,'pending_collection','2026-12-01 08:00:00');
            if ($status!=='shipped') $this->event($id,'pending_collection',$status,'2026-12-01 09:00:00');
        }
        $r=app(InvoiceFlowReportService::class)->report($this->filters());
        $this->assertSame(['direct'=>1,'reapproval'=>0,'open'=>1,'cancelled'=>1,'unknown'=>1],$r['groups']);
        $this->assertSame($r['total'],array_sum($r['groups']));
    }
    public function test_cancelled_referral_remains_in_main_referred_indicator(): void
    {
        $id=$this->invoice('not_shipped');
        $this->event($id,null,'pending_collection','2026-12-01 08:00:00');
        $this->event($id,'pending_collection','pending_finance_reapproval','2026-12-01 09:00:00');
        $this->event($id,'pending_finance_reapproval','not_shipped','2026-12-01 10:00:00');
        $r=app(InvoiceFlowReportService::class)->report($this->filters());
        $this->assertSame(1,$r['referred']); $this->assertSame(0,$r['groups']['reapproval']); $this->assertSame(1,$r['groups']['cancelled']);
    }
    public function test_collection_revisions_are_matched_and_other_edits_do_not_leak_into_item_analysis(): void
    {
        $actor=User::factory()->create(); $id=$this->invoice('pending_finance_reapproval');
        $this->event($id,null,'pending_collection','2026-12-01 08:00:00');
        $this->event($id,'pending_collection','pending_finance_reapproval','2026-12-01 09:00:00','collection_items_updated',$actor->id);
        foreach (['09:00:00','10:00:00'] as $i=>$time) {
            $rid=DB::table('invoice_collection_revisions')->insertGetId(['invoice_id'=>$id,'revision_number'=>$i+1,'old_total'=>100000,'new_total'=>90000,'changed_by'=>$actor->id,'reason_type'=>'physical_shortage','reason_note'=>'توضیح انبار','created_at'=>'2026-12-01 '.$time,'updated_at'=>'2026-12-01 '.$time]);
            DB::table('invoice_collection_revision_items')->insert(['invoice_collection_revision_id'=>$rid,'change_type'=>'removed','product_name_snapshot'=>'گارد تست','old_quantity'=>10,'old_price'=>1000,'old_line_total'=>10000]);
        }
        $before=DB::table('invoice_collection_revisions')->count();
        $r=app(InvoiceFlowReportService::class)->report($this->filters(['reason'=>'physical_shortage','actor_id'=>$actor->id]));
        $this->assertSame(1,$r['total']); $this->assertCount(1,$r['rows'][0]['revisions']);
        $this->assertSame(1,$r['products'][0]['events']); $this->assertSame('physical_shortage',$r['reasons'][0]['key']);
        $this->assertSame($before,DB::table('invoice_collection_revisions')->count());
    }
    public function test_undated_and_outside_period_invoices_are_not_assigned_an_invented_entry(): void
    {
        $this->invoice('shipped'); $id=$this->invoice();
        $this->event($id,null,'pending_collection','2026-11-30 23:59:59');
        $this->event($id,'pending_collection','ready_to_ship','2026-12-01 09:00:00');
        $r=app(InvoiceFlowReportService::class)->report($this->filters());
        $this->assertSame(0,$r['total']); $this->assertSame(1,$r['undated_global']);
    }
    public function test_report_routes_require_financial_access_and_validate_dates(): void
    {
        $this->get(route('finance.reports.invoice-flow'))->assertRedirect(route('login'));
        $this->actingAs(User::factory()->create())->get(route('finance.reports.invoice-flow'))->assertForbidden();
        $owner=User::factory()->create(); $owner->assignRole(Role::findOrCreate('Owner','web'));
        $this->actingAs($owner)->get(route('finance.reports.invoice-flow'))->assertOk()->assertSee('تحلیل مسیر فاکتورها در انبار')->assertSee('داده‌ای برای این فیلترها پیدا نشد');
        $this->getJson(route('finance.reports.invoice-flow',['period'=>'custom','date_from'=>'۱۴۰۵/۱۳/۲۰','date_to'=>'۱۴۰۵/۰۹/۲۰']))->assertUnprocessable();
        $this->getJson(route('finance.reports.invoice-flow.detail',['invoice_id'=>999]))->assertNotFound();
        foreach (['invoice-flow','invoice-flow.detail','invoice-flow.export'] as $name) {
            $this->assertSame(['page.finance.accounts'],PageAccessCatalog::permissionsForRoute('finance.reports.'.$name));
            $this->assertSame('finance.reports.view',PermissionCatalog::routePermissions()['finance.reports.'.$name]);
        }
    }

    public function test_missing_financial_transition_cannot_be_reported_as_direct(): void
    {
        $id=$this->invoice();
        $this->event($id,null,'pending_collection','2026-12-01 08:00:00');
        $this->event($id,'pending_finance_reapproval','ready_to_ship','2026-12-01 10:00:00');
        $r=app(InvoiceFlowReportService::class)->report($this->filters());
        $this->assertSame(1,$r['groups']['unknown']);$this->assertSame(0,$r['groups']['direct']);
    }

    public function test_restored_quantity_remains_in_history_but_cancels_in_net_analysis(): void
    {
        $actor=User::factory()->create();$id=$this->invoice('pending_finance_reapproval');
        $this->event($id,null,'pending_collection','2026-12-01 08:00:00');
        foreach([[10,5,'09:00:00'],[5,10,'10:00:00']] as $i=>[$old,$new,$time]){
            $this->event($id,$i?'pending_finance_reapproval':'pending_collection','pending_finance_reapproval','2026-12-01 '.$time,'collection_items_updated',$actor->id);
            $rid=DB::table('invoice_collection_revisions')->insertGetId(['invoice_id'=>$id,'revision_number'=>$i+1,'old_total'=>100000,'new_total'=>100000,'changed_by'=>$actor->id,'reason_type'=>'warehouse_correction','created_at'=>'2026-12-01 '.$time,'updated_at'=>'2026-12-01 '.$time]);
            DB::table('invoice_collection_revision_items')->insert(['invoice_collection_revision_id'=>$rid,'change_type'=>'quantity_changed','product_name_snapshot'=>'گارد تست','old_quantity'=>$old,'new_quantity'=>$new,'old_price'=>10000,'new_price'=>10000]);
        }
        $r=app(InvoiceFlowReportService::class)->report($this->filters());
        $this->assertCount(2,$r['products']);$this->assertCount(0,$r['net_products']);$this->assertSame(1,$r['rounds']);
    }

    public function test_export_is_real_xlsx_with_same_selected_cohort_and_text_safe_cells(): void
    {
        $owner=User::factory()->create();$owner->assignRole(Role::findOrCreate('Owner','web'));
        $id=$this->invoice();$this->event($id,null,'pending_collection','2026-12-01 08:00:00');$this->event($id,'pending_collection','ready_to_ship','2026-12-01 09:00:00');
        $this->actingAs($owner)->get(route('finance.reports.invoice-flow.export',['period'=>'custom','date_from'=>'1405/09/10','date_to'=>'1405/09/20','group'=>'direct']))
            ->assertOk()->assertDownload('invoice-flow-2026-12-01-2026-12-11.xlsx');
        $export=new \App\Exports\InvoiceFlowExport([['uuid'=>'=1+1','customer_name'=>'+malicious','seller_name'=>'فروشنده','entered_at'=>'2026-12-01 08:00:00','group'=>'direct','status'=>'ready_to_ship','referrals'=>[],'hours'=>1,'total'=>100]],['date_from'=>'1405/09/10','date_to'=>'1405/09/20'],'1405/09/20');
        $book=new \PhpOffice\PhpSpreadsheet\Spreadsheet();$cell=$book->getActiveSheet()->getCell('A1');$export->bindValue($cell,'=1+1');
        $this->assertSame(\PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_STRING,$cell->getDataType());
        $this->assertSame('=1+1',$export->array()[0][3]);
    }
}
