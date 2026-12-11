<?php

namespace Tests\Browser;

use App\Models\User;
use App\Services\InvoiceFlowReportService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class InvoiceFlowFixtureTest extends TestCase
{
    use RefreshDatabase;
    public function test_render_actual_report_with_service_generated_data(): void
    {
        $this->withoutVite(); $this->travelTo(now()->setDate(2026,12,11)->setTime(16,0));
        $owner=User::factory()->create(['name'=>'مدیر گزارش']);$owner->assignRole(Role::findOrCreate('Owner','web'));
        for($i=1;$i<=42;$i++){
            $day=sprintf('2026-12-%02d',1+($i%10));$entered=$day.' 08:00:00';
            $status=$i%4===0?'collecting':($i%4===1?'pending_finance_reapproval':'ready_to_ship');
            $id=DB::table('invoices')->insertGetId(['uuid'=>sprintf('%05d',2900+$i),'customer_name'=>$i===1?'<img src=x onerror=alert(1)>':'مشتری نمونه '.$i,'seller_id'=>$owner->id,'status'=>$status,'total'=>120000000,'created_at'=>$entered,'updated_at'=>$day.' 12:00:00']);
            $log=fn($from,$to,$time,$action='status')=>DB::table('sales_havaleh_histories')->insert(['invoice_id'=>$id,'field_name'=>'status','old_value'=>$from,'new_value'=>$to,'done_at'=>$day.' '.$time,'action_type'=>$action,'done_by'=>$owner->id,'created_at'=>$day.' '.$time,'updated_at'=>$day.' '.$time]);
            $log(null,'pending_collection','08:00:00');
            if($i%4===1){
                $log('pending_collection','pending_finance_reapproval','10:00:00','collection_items_updated');
                $rid=DB::table('invoice_collection_revisions')->insertGetId(['invoice_id'=>$id,'revision_number'=>1,'old_total'=>130000000,'new_total'=>120000000,'changed_by'=>$owner->id,'reason_type'=>'physical_shortage','reason_note'=>'مغایرت موجودی هنگام جمع‌آوری','created_at'=>$day.' 10:00:00','updated_at'=>$day.' 10:00:00']);
                DB::table('invoice_collection_revision_items')->insert(['invoice_collection_revision_id'=>$rid,'change_type'=>'removed','product_id'=>null,'product_variant_id'=>null,'product_name_snapshot'=>'گارد سیلیکونی نمونه '.$i,'old_quantity'=>10,'old_price'=>1000000,'old_line_total'=>10000000]);
            }else{$log('pending_collection',$status,'11:00:00');}
        }
        $query=['period'=>'custom','date_from'=>'1405/09/10','date_to'=>'1405/09/20'];
        $response=$this->actingAs($owner)->get(route('finance.reports.invoice-flow',$query))->assertOk();
        file_put_contents(base_path('tmp/invoice-flow-fixture.html'),$response->getContent());
        $directory=$this->get(route('finance.reports.index'))->assertOk();
        file_put_contents(base_path('tmp/finance-directory-fixture.html'),$directory->getContent());
        $report=app(InvoiceFlowReportService::class)->report(['from'=>'2026-12-01','to'=>'2026-12-11','reason'=>'','actor_id'=>null]);
        file_put_contents(base_path('tmp/invoice-flow-fixture.json'),json_encode($report,JSON_UNESCAPED_UNICODE));
        $this->assertSame(42,$report['total']);
    }
}
