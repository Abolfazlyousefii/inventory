<?php

namespace App\Http\Controllers;

use App\Models\Customer;
use App\Models\CustomerFollowup;
use App\Models\CustomerInteraction;
use App\Models\User;
use App\Services\CallReferrals;
use App\Services\CustomerFollowups;
use App\Services\SalesActivity\Access;
use App\Services\SalesActivity\Calendar;
use App\Services\SalesActivity\Dashboard;
use App\Services\SalesActivity\Documents;
use App\Services\SalesActivity\QuotaInbox;
use App\Services\SalesActivity\Reports;
use App\Services\SalesQuotaAccess;
use App\Support\JalaliDate;
use App\Support\SalesWorkflow;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class SalesActivityController extends Controller
{
    public function __construct(private readonly Access $access,private readonly Dashboard $dashboard,private readonly Documents $documents,private readonly Reports $reports,private readonly CustomerFollowups $followups) {}

    private function response(string $view,array $data=[])
    {
        return response()->view('commercial.sales-activity.'.$view,$data)->header('Cache-Control','private, no-store');
    }

    private function fragment(Request $r,string $view,array $data)
    {
        return $r->ajax()?$this->response($view,$data):$this->response('detail-page',$data+['fragment'=>$view]);
    }

    private function filters(Request $r): array
    {
        return array_filter($r->validate(['seller'=>'nullable|integer|min:1','period'=>'nullable|in:today,week,month,custom','from'=>'nullable|string|max:10','to'=>'nullable|string|max:10','mode'=>'nullable|in:outcomes,documents','sort'=>'nullable|in:customers,overdue,pending','tab'=>'nullable|in:overview,queue,calendar,leads','lead'=>'nullable|integer|min:1','status'=>'nullable|in:waiting,pending,clarification,approved,legacy,all,overdue,old_overdue','q'=>'nullable|string|max:100','calendar'=>'nullable|in:month,week,day','date'=>'nullable|string|max:10','page'=>'nullable|integer|min:1']),fn ($value)=>$value!==null && $value!=='');
    }

    private function redirectLegacyQuota(Request $request)
    {
        abort_unless(app(SalesQuotaAccess::class)->canApprove($request->user()), 403);
        $filters = $request->validate(QuotaInbox::FILTERS + ['page' => 'nullable|integer|min:1']);
        $manager = SalesWorkflow::canReview($request->user(), 'manager');
        $url = $manager
            ? route('sales-workflow.index', ['filter' => 'quota'] + $filters)
            : route('commercial.special-sales.index', [
                'request' => $filters['quota_request'] ?? null,
                'history' => ($filters['quota_status'] ?? 'pending') === 'pending' ? null : 1,
                'q' => isset($filters['quota_q']) ? mb_substr($filters['quota_q'], 0, 80) : null,
            ]);

        // Already-open dashboards treat an AJAX redirect as a lost session.
        return $request->ajax()
            ? $this->response('quota-moved', compact('url', 'manager'))
            : redirect()->to($url)->header('Cache-Control', 'private, no-store');
    }

    private function selected(array $filters): ?int { return isset($filters['seller'])?(int)$filters['seller']:null; }
    private function anchor(array $filters) { return !empty($filters['date'])?Dashboard::date($filters['date'],'date'):now()->startOfDay(); }

    public function index(Request $r)
    {
        if ($r->query('tab') === 'quota_requests' || (!$r->filled('tab') && $r->filled('quota_request'))) {
            return $this->redirectLegacyQuota($r);
        }
        $canViewActivity = $this->access->canView($r->user());
        $referrals = app(CallReferrals::class);
        $canManageLeads = $referrals->canManage($r->user());
        $filters = $this->filters($r);
        $filters += ['period'=>'week','mode'=>'outcomes','sort'=>'customers','tab'=>'overview','status'=>'waiting','calendar'=>'month'];
        $team = true;
        $pageRoute = 'commercial.sales-activity.index';
        $allCompany = $canViewActivity ? $this->access->allCompany($r->user()) : false;
        $leadPendingCount = $canManageLeads ? $referrals->pendingCount($r->user()) : 0;
        $data = compact('filters','team','pageRoute','allCompany','canViewActivity','canManageLeads','leadPendingCount');

        if ($filters['tab'] === 'leads') {
            abort_unless($canManageLeads, 403);
            $focusId = isset($filters['lead']) ? (int) $filters['lead'] : null;
            $data += $referrals->managerPanel($r->user(), $focusId ? 1 : (int) ($filters['page'] ?? 1), $focusId);

            return $this->response($r->ajax() ? 'panel' : 'index', $data);
        }

        abort_unless($canViewActivity,403);
        $members=$this->access->members($r->user());$ids=$this->access->teamIds($r->user(),$this->selected($filters));
        $range=Dashboard::range($filters);
        $data += compact('range');
        // Keep the full set in historical counts, not in the staff picker.
        $data['members'] = $members->reject(fn ($member) => \App\Support\ArchivedUsers::contains($member->id))->values();
        if ($filters['tab']==='overview') $data+=$this->dashboard->overview($ids,$members,$range,$filters['mode'],$filters['sort']);
        elseif ($filters['tab']==='queue') $data+=$this->queue($ids,$range,$filters,true);
        else $data['calendarData']=Calendar::data($this->dashboard->tasks($ids),$this->anchor($filters),$filters['calendar'], $ids);
        return $this->response($r->ajax()?'panel':'index',$data);
    }

    public function personal(Request $r)
    {
        $filters=$this->filters($r);$filters['tab']=($filters['tab']??'calendar')==='queue'?'queue':'calendar';
        $filters+=['period'=>'week','mode'=>'outcomes','sort'=>'customers','status'=>'all','calendar'=>'month'];
        $query=$this->access->ownTasks($r->user());$ids=[(int)$r->user()->id];$team=false;$members=collect();$allCompany=false;$range=Dashboard::range($filters);$pageRoute='commercial.sales-activity.personal';
        $data=compact('filters','members','range','team','pageRoute','allCompany');
        if ($filters['tab']==='queue') $data+=$this->queue($ids,$range,$filters,false);
        else $data['calendarData']=Calendar::data($query,$this->anchor($filters),$filters['calendar'],$ids);
        return $this->response($r->ajax()?'panel':'index',$data);
    }

    private function queue(array $ids,array $range,array $f,bool $team): array
    {
        $kind='reports';$status=$f['status']??'waiting';
        if (in_array($status,['overdue','old_overdue'],true)) {
            $kind='tasks';$q=$this->dashboard->overdue($ids,$range,$status==='old_overdue');
        } else {
            $q=$this->dashboard->reports($ids,$range,true);
            if ($status==='waiting') $q->whereIn('review_status',Dashboard::WAITING);
            elseif ($status==='legacy') $q->whereNull('review_status');
            elseif ($status!=='all') $q->where('review_status',$status);
        }
        if (!$team) $q->whereHas('customer.assignment',fn ($a)=>$a->where('seller_id',$ids[0]));
        if ($term=trim($f['q']??'')) {
            $q->where(fn ($a)=>$a->where($kind==='reports'?'body':'title','like','%'.$term.'%')->orWhereHas('customer',fn ($c)=>$c->where('name','like','%'.$term.'%')->orWhere('first_name','like','%'.$term.'%')->orWhere('last_name','like','%'.$term.'%')));
        }
        $rows=$kind==='reports'?$q->with(['customer:id,name,first_name,last_name','author:id,name'])->orderByRaw(Dashboard::RECORDED.' DESC')->orderByDesc('id')->paginate(20):$q->with(['customer:id,name,first_name,last_name','assignee:id,name'])->orderBy('due_at')->orderBy('id')->paginate(20);
        return compact('kind','rows');
    }

    public function details(Request $r)
    {
        $filters=$this->filters($r)+$r->validate(['slice'=>'required|in:trend,distribution,customers,pending,overdue,old_overdue,orders,team,calendar','bucket'=>'nullable|string|max:32','day'=>'nullable|date_format:Y-m-d','member'=>'nullable|integer|min:1']);
        $ids=$this->access->teamIds($r->user(),$this->selected($filters));$range=Dashboard::range($filters);$team=true;
        [$kind,$q]=$this->dashboard->detailQuery($ids,$range,$filters);
        $unique=$kind==='reports'&&in_array($filters['slice'],['customers','orders','team'],true)?(clone $q)->distinct()->count('customer_id'):null;
        if ($kind==='documents') {
            $rows=$q->orderByDesc('document_at')->orderByDesc('doc_id')->paginate(20);
            $customers=Customer::whereIn('id',$rows->getCollection()->pluck('customer_id'))->get(['id','name','first_name','last_name'])->keyBy('id');
            $authors=User::whereIn('id',$rows->getCollection()->pluck('seller_id'))->get(['id','name'])->keyBy('id');
        } elseif ($kind==='tasks') $rows=$q->with(['customer:id,name,first_name,last_name','assignee:id,name'])->orderBy('due_at')->orderBy('id')->paginate(20);
        else $rows=$q->with(['customer:id,name,first_name,last_name','author:id,name'])->orderByRaw(Dashboard::ACTIVITY.' DESC')->orderByDesc('id')->paginate(20);
        $rows->withQueryString();
        $title=match($filters['slice']){'customers'=>'مشتری‌های پیگیری‌شده','pending'=>'گزارش‌های منتظر تصمیم','overdue'=>'پیگیری‌های معطل','old_overdue'=>'عقب‌افتاده‌های قبل از بازه','orders'=>'مشتری‌های دارای سفارش مرتبط','team'=>'فعالیت فروشنده','trend'=>'جزئیات روز','distribution'=>'جزئیات دسته',default=>'جزئیات'};
        if (isset($filters['bucket'])) $title.=' · '.(($kind==='documents'?\App\Services\SalesActivity\Stages::definitions():CustomerInteraction::outcomes())[$filters['bucket']]['label']??'');
        $basis=match($filters['slice']){'customers','team'=>'مشتری یکتا با فعالیت در بازه؛ فهرست زیر گزارش‌های مرتبط را نشان می‌دهد.','orders'=>'فقط مشتریان یکتا با پیوند صریح و سند معتبر در وضعیت فعلی؛ ارتباط‌های زیر ممکن است به یک سند یا مشتری مشترک مربوط باشند.','pending'=>'تاریخ ثبت آخرین نسخه، منتظر تأیید یا نیازمند توضیح.','overdue'=>'موعد گذشته در بازه و پیگیری هنوز باز.','old_overdue'=>'موعد گذشته قبل از شروع بازه. ',default=>$kind==='documents'?'سند یکتا با تاریخ سند در بازه؛ وضعیت فعلی، نه وضعیت تاریخی آن روز.':'تاریخ واقعی فعالیت؛ برای سوابق قدیمی فاقد آن، تاریخ ثبت مبناست.'};
        return $this->fragment($r,'detail-list',compact('rows','kind','team','title','basis','unique')+['customers'=>$customers??collect(),'authors'=>$authors??collect(),'documents'=>$this->documents]);
    }

    public function report(Request $r,int $report)
    {
        $report=CustomerInteraction::findOrFail($report);$actor=$r->user();$this->access->authorizeReport($actor,$report);
        $report->load(['customer.assignment.seller:id,name','author:id,name','reviewer:id,name','versions']);
        $historyReviewers=User::whereIn('id',$report->versions->map(fn ($v)=>$v->snapshot['reviewed_by']??null)->filter()->unique())->get(['id','name'])->keyBy('id');
        $canReview=$this->access->canReview($actor) && $report->author_id!==$actor->id && in_array($report->author_id,$this->access->teamIds($actor),true);
        $canRevise=$report->author_id===$actor->id && $this->access->ownsCustomer($actor,$report->customer_id);
        $document=$this->documents->linked($report);
        $customerDocuments=$this->documents->query([(int)$report->author_id])->where('customer_id',$report->customer_id)->orderByDesc('document_at')->orderByDesc('doc_id')->limit(3)->get();
        $choices=$canRevise?$this->documents->query([$actor->id])->where('customer_id',$report->customer_id)->orderByDesc('document_at')->limit(100)->get():collect();
        return $this->fragment($r,'report-detail',compact('report','canReview','canRevise','document','choices','historyReviewers','customerDocuments')+['documents'=>$this->documents]);
    }

    public function review(Request $r,int $report)
    {
        $data=$r->validate(['version'=>'required|integer|min:1','decision'=>'required|in:approved,clarification','reason'=>'nullable|required_if:decision,clarification|string|max:1500']);
        $this->reports->review($r->user(),$report,$data);
        return $this->saved('تصمیم همین نسخه ثبت شد.');
    }

    public function revise(Request $r,int $report)
    {
        $data=$r->validate(['version'=>'required|integer|min:1','body'=>'required|string|max:3000']+Reports::rules());
        $this->reports->revise($r->user(),$report,$data);
        return $this->saved('نسخهٔ جدید برای بررسی ارسال شد.');
    }

    public function task(Request $r,int $task)
    {
        $data=$r->validate(['team'=>'nullable|boolean','new_date'=>'nullable|string|max:10','new_time'=>'nullable|date_format:H:i']);$team=$r->boolean('team');
        $task=CustomerFollowup::findOrFail($task);$this->access->authorizeTask($r->user(),$task,$team);
        $task->load(['customer:id,name,first_name,last_name','assignee:id,name','closer:id,name']);
        $ids=$team?$this->access->teamIds($r->user()):[(int)$r->user()->id];
        $latest=CustomerInteraction::where('customer_id',$task->customer_id)->whereIn('author_id',$ids)->orderByRaw(Dashboard::ACTIVITY.' DESC')->orderByDesc('id')->first();
        $completed=$task->completion_interaction_id?CustomerInteraction::where('customer_id',$task->customer_id)->whereIn('author_id',$ids)->find($task->completion_interaction_id):null;
        $choices=$team?collect():$this->documents->query($ids)->where('customer_id',$task->customer_id)->orderByDesc('document_at')->limit(100)->get();
        $newDate=isset($data['new_date'])?JalaliDate::date(Dashboard::date($data['new_date'],'new_date')):null;$newTime=$data['new_time']??null;
        $history=\App\Models\ActivityLog::where('subject_type',CustomerFollowup::class)->where('subject_id',$task->id)->whereIn('action',['customer_followup_scheduled','customer_followup_rescheduled','customer_followup_closed'])->with('user:id,name')->orderByDesc('id')->limit(50)->get();
        return $this->fragment($r,'task-detail',compact('task','team','latest','completed','choices','newDate','newTime','history')+['documents'=>$this->documents]);
    }

    public function scheduleForm(Request $r)
    {
        $this->access->ownCustomerQuery($r->user());
        $data=$r->validate(['date'=>'nullable|string|max:10','time'=>'nullable|date_format:H:i']);
        $date=isset($data['date'])?JalaliDate::date(Dashboard::date($data['date'],'date')):JalaliDate::date(now());$time=$data['time']??'09:00';
        return $this->fragment($r,'schedule-form',compact('date','time'));
    }

    public function customers(Request $r)
    {
        $data=$r->validate(['q'=>'nullable|string|max:100']);$query=$this->access->ownCustomerQuery($r->user())->where('is_active',true);
        if ($term=trim($data['q']??'')) $query->where(fn ($q)=>$q->where('name','like','%'.$term.'%')->orWhere('first_name','like','%'.$term.'%')->orWhere('last_name','like','%'.$term.'%')->orWhere('crm_customer_id','like','%'.$term.'%'));
        $rows=$query->orderBy('name')->limit(50)->get(['id','name','first_name','last_name','crm_customer_id']);
        return response()->json(['customers'=>$rows->map(fn ($c)=>['id'=>$c->id,'name'=>$c->display_name.' · '.($c->crm_customer_id?:$c->id)])])->header('Cache-Control','private, no-store');
    }

    public function schedule(Request $r)
    {
        $data=$r->validate(['customer_id'=>'required|integer|min:1','request_key'=>'required|uuid','title'=>'required|string|max:200','kind'=>'required|in:call,message,visit,note','priority'=>'required|in:normal,high,low','due_date'=>'required|string|max:10','due_time'=>'required|date_format:H:i']);
        [$task,$created]=$this->followups->schedule($r->user(),(int)$data['customer_id'],$data);
        return $this->saved('پیگیری ثبت شد.',$created?201:200,['id'=>$task->id]);
    }

    private function saved(string $message,int $status=200,array $extra=[])
    {
        return response()->json(['ok'=>true,'message'=>$message]+$extra,$status)->header('Cache-Control','private, no-store');
    }
}
