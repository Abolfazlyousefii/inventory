<?php

namespace App\Http\Controllers;

use App\Exports\InvoiceFlowExport;
use App\Services\InvoiceFlowReportService;
use App\Support\JalaliDate;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Maatwebsite\Excel\Facades\Excel;
use Morilog\Jalali\Jalalian;

final class InvoiceFlowReportController extends Controller
{
    public function filters(Request $request): array
    {
        foreach (['year','month','seller_id','customer_id','actor_id'] as $key) {
            if ($request->filled($key)) $request->merge([$key=>strtr((string)$request->input($key),array_combine(preg_split('//u','۰۱۲۳۴۵۶۷۸۹٠١٢٣٤٥٦٧٨٩',-1,PREG_SPLIT_NO_EMPTY),str_split('01234567890123456789')))]);
        }
        $data=$request->validate(['period'=>['nullable',Rule::in(['day','month','custom'])], 'year'=>['nullable','integer','between:1300,1500'],'month'=>['nullable','integer','between:1,12'],
            'date_from'=>['nullable','string','max:16'],'date_to'=>['nullable','string','max:16'],
            'seller_id'=>['nullable','integer','min:1'],'customer_id'=>['nullable','integer','min:1'],'actor_id'=>['nullable','integer','min:1'],
            'reason'=>['nullable',Rule::in(array_keys(InvoiceFlowReportService::REASONS))]]);
        $today=Jalalian::fromDateTime(now()); $period=$data['period']??'month'; $year=(int)($data['year']??$today->getYear()); $month=(int)($data['month']??$today->getMonth());
        if ($period==='month') {
            $first=Jalalian::fromFormat('Y/m/d',sprintf('%04d/%02d/01',$year,$month));
            $from=$first->format('Y/m/d'); $to=$first->addMonths(1)->subDays(1)->format('Y/m/d');
        } else {
            $from=$data['date_from']??($period==='day'?$today->format('Y/m/d'):'');
            $to=$period==='day'?$from:($data['date_to']??'');
        }
        $start=JalaliDate::toGregorianDate($from); $end=JalaliDate::toGregorianDate($to);
        if (!$start || !$end || $start>$end || CarbonImmutable::parse($start)->diffInDays($end)>366) {
            throw ValidationException::withMessages(['date_from'=>'تاریخ شمسی معتبر و بازهٔ حداکثر یک‌ساله انتخاب کنید؛ پایان نباید پیش از شروع باشد.']);
        }
        return ['period'=>$period,'year'=>$year,'month'=>$month,'from'=>$start,'to'=>$end,'date_from'=>JalaliDate::date($start),'date_to'=>JalaliDate::date($end),
            'seller_id'=>$data['seller_id']??null,'customer_id'=>$data['customer_id']??null,'actor_id'=>$data['actor_id']??null,'reason'=>$data['reason']??''];
    }

    public function index(Request $request, InvoiceFlowReportService $service)
    {
        $filters=$this->filters($request); $report=$service->report($filters);
        // Details are fetched on demand; do not embed all invoice histories in the page.
        $data=$report;
        $data['rows']=array_map(fn($r)=>array_diff_key($r,array_flip(['events','referrals','revisions']))+['referral_count'=>count($r['referrals']),'reason_keys'=>array_values(array_unique(array_column($r['referrals'],'reason')))], $data['rows']);
        return response()->view('finance.invoice-flow.index',compact('filters','report','data'))->header('Cache-Control','private, no-store');
    }

    public function detail(Request $request, InvoiceFlowReportService $service)
    {
        $request->validate(['invoice_id'=>['required','integer','min:1']]);
        $report=$service->report($this->filters($request));
        $row=collect($report['rows'])->firstWhere('id',(int)$request->input('invoice_id'));
        abort_unless($row,404);
        return response()->json($row)->header('Cache-Control','private, no-store');
    }

    public function export(Request $request, InvoiceFlowReportService $service)
    {
        $request->validate(['group'=>['nullable',Rule::in(array_merge(array_keys(InvoiceFlowReportService::GROUPS),['referred']))],'q'=>['nullable','string','max:150'],
            'entry_day'=>['nullable','date_format:Y-m-d'],'selected_seller'=>['nullable','regex:/\A(?:site|[0-9]+)\z/'],'product_key'=>['nullable','string','regex:/^[a-f0-9]{40}$/'],'reason_key'=>['nullable',Rule::in(array_keys(InvoiceFlowReportService::REASONS))]]);
        $filters=$this->filters($request); $report=$service->report($filters);
        $productIds=$request->filled('product_key') ? (collect(array_merge($report['products'],$report['net_products']))->firstWhere('key',$request->input('product_key'))['invoice_ids']??[]) : null;
        $rows=array_values(array_filter($report['rows'],function($row)use($request,$productIds){
            $group=$request->input('group'); $q=trim((string)$request->input('q'));
            return (!$group || ($group==='referred' ? count($row['referrals'])>0 : $row['group']===$group))
                && (!$request->filled('entry_day') || substr($row['entered_at'],0,10)===$request->input('entry_day'))
                && (!$request->filled('selected_seller') || (string)$row['seller_group']===(string)$request->input('selected_seller'))
                && ($productIds===null || in_array($row['id'],$productIds,true))
                && (!$request->filled('reason_key') || in_array($request->input('reason_key'),array_column($row['referrals'],'reason'),true))
                && ($q==='' || mb_stripos($row['uuid'].' '.$row['customer_name'].' '.$row['seller_name'],$q)!==false);
        }));
        return Excel::download(new InvoiceFlowExport($rows,$filters,$report['as_of']), 'invoice-flow-'.$filters['from'].'-'.$filters['to'].'.xlsx',null,['Cache-Control'=>'private, no-store']);
    }
}
