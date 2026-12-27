<?php

namespace Tests\Feature;

use App\Models\AccessPermission;
use App\Models\Customer;
use App\Models\CustomerFollowup;
use App\Models\CustomerInteraction;
use App\Models\PreinvoiceOrder;
use App\Models\User;
use App\Services\DashboardWorkspaceService;
use App\Services\SalesActivity\Access;
use App\Services\SalesActivity\Dashboard;
use App\Services\SalesActivity\Documents;
use App\Support\JalaliDate;
use App\Support\PermissionCatalog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class SalesActivityManagementTest extends TestCase
{
    use RefreshDatabase;

    private function grant(User $user, string ...$permissions): void
    {
        $user->permissions()->syncWithoutDetaching(AccessPermission::whereIn('key',$permissions)->pluck('id'));
        $user->unsetRelation('permissions');
    }

    private function people(): array
    {
        PermissionCatalog::syncToDatabase();
        $manager=User::factory()->create(['is_active'=>true,'can_access_erp'=>true]);
        $this->grant($manager,Access::VIEW,Access::REVIEW);
        $seller=User::factory()->create(['is_active'=>true,'can_access_erp'=>true,'is_seller'=>true,'manager_id'=>$manager->id]);
        $other=User::factory()->create(['is_active'=>true,'can_access_erp'=>true,'is_seller'=>true]);
        foreach ([$seller,$other] as $u) $this->grant($u,'preinvoices.create');
        $customer=Customer::factory()->create(['is_active'=>true]);$customer->assignment()->create(['seller_id'=>$seller->id,'version'=>1]);
        $outsider=Customer::factory()->create(['is_active'=>true]);$outsider->assignment()->create(['seller_id'=>$other->id,'version'=>1]);
        return [$manager,$seller,$other,$customer,$outsider];
    }

    private function payload(): array
    {
        return ['request_key'=>(string)Str::uuid(),'kind'=>'call','body'=>'گزارش ارتباط آزمایشی','outcome'=>'negotiation','next_action'=>'پیگیری مجدد'];
    }

    public function test_sales_activity_portal_shortcut_is_hidden_without_view_permission_and_listed_in_permission_editor(): void
    {
        PermissionCatalog::syncToDatabase();
        $without = User::factory()->create(['is_active'=>true,'can_access_erp'=>true]);
        $with = User::factory()->create(['is_active'=>true,'can_access_erp'=>true]);
        $this->grant($with, Access::VIEW);

        $service = app(DashboardWorkspaceService::class);
        $withoutRoutes = array_column($service->cards($without), 'route');
        $withRoutes = array_column($service->cards($with), 'route');

        $this->assertNotContains('commercial.sales-activity.index', $withoutRoutes);
        $this->assertContains('commercial.sales-activity.index', $withRoutes);

        $customerPermissions = PermissionCatalog::groups()['اشخاص و طرف‌حساب‌ها'] ?? [];
        $this->assertArrayHasKey(Access::VIEW, $customerPermissions);
        $this->assertArrayHasKey(Access::REVIEW, $customerPermissions);
        $this->assertArrayHasKey(Access::ALL, $customerPermissions);
    }

    public function test_manager_sees_only_team_and_cannot_use_customer_sales_endpoint(): void
    {
        [$manager,$seller,$other,$customer,$outsider]=$this->people();
        $this->actingAs($seller)->postJson(route('commercial.customers.interactions.store',$customer),$this->payload())->assertCreated();
        $own=CustomerInteraction::firstOrFail();
        $this->actingAs($other)->postJson(route('commercial.customers.interactions.store',$outsider),$this->payload())->assertCreated();
        $outside=CustomerInteraction::latest('id')->firstOrFail();
        $this->actingAs($manager)->get(route('commercial.sales-activity.index'))->assertOk();
        $this->get(route('commercial.sales-activity.index',['seller'=>$other->id]))->assertForbidden();
        $this->get(route('commercial.sales-activity.report',$outside->id))->assertNotFound();
        $this->postJson(route('commercial.sales-activity.review',$outside->id),['version'=>1,'decision'=>'approved'])->assertNotFound();
        $this->get(route('commercial.sales-activity.report',$own->id))->assertOk();
        $this->assertSame('pending',$own->fresh()->review_status);
        $this->postJson(route('commercial.customers.interactions.store',$customer),$this->payload())->assertForbidden();
        $this->grant($manager,Access::ALL);
        $this->get(route('commercial.sales-activity.index',['seller'=>$other->id]))->assertOk();
    }

    public function test_review_applies_to_one_version_and_revision_preserves_decision(): void
    {
        [$manager,$seller,,$customer]=$this->people();
        $this->actingAs($seller)->postJson(route('commercial.customers.interactions.store',$customer),$this->payload())->assertCreated();
        $report=CustomerInteraction::firstOrFail();$review=route('commercial.sales-activity.review',$report->id);
        $this->actingAs($manager)->postJson($review,['version'=>1,'decision'=>'approved'])->assertOk();
        $this->postJson($review,['version'=>1,'decision'=>'approved'])->assertConflict();
        $this->actingAs($seller)->patchJson(route('commercial.sales-activity.revise',$report->id),['version'=>1,'body'=>'نسخه جدید','outcome'=>'quote','next_action'=>'ارسال قیمت'])->assertOk();
        $this->assertSame(2,$report->fresh()->report_version);
        $this->assertSame('pending',$report->fresh()->review_status);
        $this->assertSame('approved',$report->versions()->firstOrFail()->snapshot['review_status']);
        $this->actingAs($manager)->postJson($review,['version'=>1,'decision'=>'approved'])->assertConflict();
        $this->postJson($review,['version'=>2,'decision'=>'clarification','reason'=>'لطفا توضیح دهید'])->assertOk();
    }

    public function test_calendar_does_not_fabricate_communication_and_task_completion_requires_structured_result(): void
    {
        [$manager,$seller,$other,$customer]=$this->people();
        $day=JalaliDate::date(now()->addDay());
        $payload=['customer_id'=>$customer->id,'request_key'=>(string)Str::uuid(),'title'=>'تماس بعدی','kind'=>'call','priority'=>'high','due_date'=>$day,'due_time'=>'10:00'];
        $this->actingAs($seller)->postJson(route('commercial.sales-activity.schedule'),$payload)->assertCreated();
        $this->postJson(route('commercial.sales-activity.schedule'),$payload)->assertOk();
        $this->assertDatabaseCount('customer_followups',1);$this->assertDatabaseCount('customer_interactions',0);
        $task=CustomerFollowup::firstOrFail();$url=route('commercial.customers.followups.update',[$customer->id,$task->id]);
        $this->actingAs($manager)->patchJson($url,['version'=>1,'status'=>'done'])->assertForbidden();
        $this->actingAs($other)->patchJson($url,['version'=>1,'status'=>'done'])->assertNotFound();
        $this->actingAs($seller)->patchJson($url,['version'=>1,'status'=>'done'])->assertUnprocessable();
        $this->patchJson($url,['version'=>1,'status'=>'reschedule','reason'=>'تغییر زمان','due_date'=>$day,'due_time'=>'11:00'])->assertOk();
        $this->assertSame('11:00',$task->fresh()->due_at->format('H:i'));
        $this->patchJson($url,['version'=>2,'status'=>'done','request_key'=>(string)Str::uuid(),'result'=>'تماس انجام شد','outcome'=>'agreed','next_action'=>'ارسال پیش‌فاکتور'])->assertOk();
        $this->assertSame('done',$task->fresh()->status);$this->assertDatabaseCount('customer_interactions',1);
        $this->assertSame('pending',$task->fresh()->completionInteraction->review_status);
    }

    public function test_legacy_dates_and_explicit_order_links_are_counted_without_double_counting(): void
    {
        [$manager,$seller,,$customer]=$this->people();
        // Use the canonical document model, not an invented stage field.
        $doc=PreinvoiceOrder::create(['uuid'=>(string)Str::uuid(),'customer_name'=>$customer->display_name,'customer_mobile'=>$customer->mobile,'total_price'=>1000,'customer_id'=>$customer->id,'seller_id'=>$seller->id,'created_by'=>$seller->id,'status'=>PreinvoiceOrder::STATUS_PENDING_FINANCE]);
        $this->actingAs($seller);
        foreach (range(1,2) as $i) $this->postJson(route('commercial.customers.interactions.store',$customer),$this->payload()+['sales_document'=>'preinvoice:'.$doc->id])->assertCreated();
        CustomerInteraction::create(['customer_id'=>$customer->id,'author_id'=>$seller->id,'request_key'=>(string)Str::uuid(),'request_hash'=>str_repeat('a',64),'kind'=>'note','body'=>'یادداشت قدیمی']);
        $dashboard=app(Dashboard::class);$range=Dashboard::range(['period'=>'today']);$ids=[$seller->id];
        $data=$dashboard->overview($ids,collect([$seller]),$range,'outcomes','customers');
        $this->assertSame(1,$data['kpis']['customers']);$this->assertSame(1,$data['kpis']['orders']);$this->assertSame(2,$data['kpis']['pending']);$this->assertSame(1,$data['legacy']);
        $this->assertSame(3,$data['activityTotal']);
        $docs=$dashboard->overview($ids,collect([$seller]),$range,'documents','customers');
        $this->assertSame(1,(int)$docs['total']);$this->assertSame(1,$docs['buckets']->get('pre_finance')['total']);
        [$kind,$query]=$dashboard->detailQuery($ids,$range,['slice'=>'distribution','mode'=>'documents','bucket'=>'pre_finance']);
        $this->assertSame('documents',$kind);$this->assertSame(1,$query->count());
        config(['sales_workflow.enabled' => true]);
        $doc->forceFill(['sales_stage' => 'credit'])->save();
        $creditDocs = $dashboard->overview($ids,collect([$seller]),$range,'documents','customers');
        $this->assertSame(1, (int) $creditDocs['total']);
        $this->assertFalse($creditDocs['buckets']->has('pre_credit'));
        $this->assertSame(1, $creditDocs['buckets']->get('pre_finance')['total']);
        [, $creditQuery] = $dashboard->detailQuery($ids,$range,['slice'=>'distribution','mode'=>'documents','bucket'=>'pre_finance']);
        $this->assertSame(1, $creditQuery->count());
        $doc->update(['status'=>PreinvoiceOrder::STATUS_CANCELLED_BY_FINANCE]);
        $this->assertSame(0,$dashboard->overview($ids,collect([$seller]),$range,'outcomes','customers')['kpis']['orders']);
    }
}
