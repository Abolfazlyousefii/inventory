<?php

namespace App\Http\Controllers;

use App\Models\Cheque;
use App\Models\SaeidianChequeEntry;
use App\Services\ChequeCoverage;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Morilog\Jalali\Jalalian;

class SaeidianChequeController extends Controller
{
    private function authorizeFinance(Request $r): void
    {
        abort_unless($r->user() && ($r->user()->hasAnyRole(['admin', 'finance']) || $r->user()->can('finance.approve')), 403);
        abort_if(! $r->isMethodSafe() && \App\Support\AccountStatementAccess::cannotPost($r->user()), 403);
    }

    private function date(string $value): string
    {
        $value = strtr($value, array_combine(preg_split('//u', '۰۱۲۳۴۵۶۷۸۹٠١٢٣٤٥٦٧٨٩', -1, PREG_SPLIT_NO_EMPTY), str_split('01234567890123456789')));
        try {
            $j = Jalalian::fromFormat('Y/m/d', $value);
            if ($j->format('Y/m/d') !== $value) {
                throw new \Exception;
            }

            return $j->toCarbon()->toDateString();
        } catch (\Throwable $e) {
            throw ValidationException::withMessages(['effective_date' => 'تاریخ معتبر شمسی با قالب ۱۴۰۵/۰۸/۲۴ وارد کنید.']);
        }
    }

    public function index(Request $r, ChequeCoverage $coverage)
    {
        $this->authorizeFinance($r);
        $month = $r->input('month', Jalalian::now()->format('Y/m'));
        if (! preg_match('~^1[34][0-9]{2}/(0[1-9]|1[0-2])$~', $month)) {
            abort(422);
        }
        $start = Jalalian::fromFormat('Y/m/d', $month.'/01');
        $end = $start->addMonths(1);
        $from = $start->toCarbon()->toDateString();
        $to = $end->toCarbon()->subDay()->toDateString();
        $entries = SaeidianChequeEntry::with('cheque')->where(fn($q)=>$q->where('kind','deposit')->orWhereDate('effective_date','<=',$to))->orderBy('id')->get()->filter(fn($e)=>$e->calendarDate()<=$to)->sortBy(fn($e)=>$e->calendarDate())->values();
        $monthly = $entries->filter(fn ($e) => $e->calendarDate() >= $from);
        $summary = $coverage->balance($entries, $to);
        $opening = $coverage->balance($entries, $start->toCarbon()->subDay()->toDateString());
        $filters=$r->validate(['q'=>'nullable|string|max:150','cheque_from'=>'nullable|string|max:10','cheque_to'=>'nullable|string|max:10','filter_amount'=>'nullable|string|max:30','include_deposited'=>'nullable|in:1,0','cheque_page'=>'nullable|integer|min:1']);
        $search=trim(\App\Services\Personnel\PersonnelDates::digits($filters['q']??''));
        $amount=trim(\App\Services\Personnel\PersonnelDates::digits($filters['filter_amount']??''));
        if($amount!==''){$amount=str_replace([',','٬',' '],'',$amount);\Illuminate\Support\Facades\Validator::make(['filter_amount'=>$amount],['filter_amount'=>'integer|min:1|max:999999999999999'],['filter_amount.integer'=>'مبلغ را به ریال و فقط با عدد وارد کنید.'])->validate();}
        $dateFrom=!empty($filters['cheque_from'])?\App\Services\Personnel\PersonnelDates::parse($filters['cheque_from'],'cheque_from'):null;
        $dateTo=!empty($filters['cheque_to'])?\App\Services\Personnel\PersonnelDates::parse($filters['cheque_to'],'cheque_to'):null;
        if($dateFrom&&$dateTo&&$dateFrom->gt($dateTo))throw ValidationException::withMessages(['cheque_to'=>'سررسید پایان باید بعد از سررسید شروع باشد.']);
        $r->validate(['cheque_id' => 'nullable|integer|min:1', 'entry_id' => 'nullable|integer|min:1']);
        $query=Cheque::query()->awaitingCollection()->select('cheques.*')->where('amount','>',0)->whereNotNull('due_date')
            ->selectSub(SaeidianChequeEntry::select('id')->whereColumn('cheque_id','cheques.id')->orderBy('id')->limit(1),'calendar_entry_id');
        if(!$r->boolean('include_deposited'))$query->whereNotIn('id',SaeidianChequeEntry::whereNotNull('cheque_id')->select('cheque_id'));
        if ($r->filled('cheque_id')) {
            // Deep links only narrow the existing eligible list. They never confirm a deposit.
            $query->whereKey($r->integer('cheque_id'))->whereDoesntHave('depositEntry');
        }
        if($amount!=='')$query->where('amount',$amount);
        if($dateFrom||$dateTo)$query->where(function($q)use($dateFrom,$dateTo){
            $q->where(function($g)use($dateFrom,$dateTo){$g->where('due_date','>=','1700-01-01');if($dateFrom)$g->whereDate('due_date','>=',$dateFrom->toDateString());if($dateTo)$g->whereDate('due_date','<=',$dateTo->toDateString());})
              ->orWhere(function($j)use($dateFrom,$dateTo){$j->where('due_date','<','1700-01-01');if($dateFrom)$j->whereDate('due_date','>=',Jalalian::fromDateTime($dateFrom)->format('Y-m-d'));if($dateTo)$j->whereDate('due_date','<=',Jalalian::fromDateTime($dateTo)->format('Y-m-d'));});
        });
        if($search!==''){
            $searchDate=preg_match('~^1[34][0-9]{2}/[0-9]{2}/[0-9]{2}$~',$search)?\App\Services\Personnel\PersonnelDates::parse($search,'q'):null;
            $query->where(function($q)use($search,$searchDate){$q->where('customer_name','like','%'.$search.'%')->orWhere('cheque_number','like','%'.$search.'%')->orWhere('bank_name','like','%'.$search.'%');
                $numeric=str_replace([',','٬',' '],'',$search);if(ctype_digit($numeric))$q->orWhere('amount',$numeric);
                if($searchDate)$q->orWhereDate('due_date',$searchDate->toDateString())->orWhereDate('due_date',Jalalian::fromDateTime($searchDate)->format('Y-m-d'));
            });
        }
        $cheques=$query->orderBy('due_date')->orderBy('id')->paginate(25,['*'],'cheque_page')->withQueryString()->appends(['dialog'=>'deposit']);

        return view('finance.saeidian-cheques', compact('start', 'end', 'month', 'entries', 'monthly', 'summary', 'opening', 'cheques', 'search', 'coverage'));
    }

    public function store(Request $r)
    {
        $this->authorizeFinance($r);
        $d = $r->validate(['submission_token'=>'nullable|uuid', 'kind' => 'required|in:issued,deposit,promise', 'deposited_confirmation' => 'accepted_if:kind,deposit', 'cheque_id' => 'required_if:kind,deposit|nullable|integer|exists:cheques,id', 'amount' => 'required_unless:kind,deposit|nullable|integer|min:1|max:999999999999999', 'effective_date' => 'required_unless:kind,deposit|nullable|string|max:10', 'cheque_number' => 'required_if:kind,issued|nullable|string|max:255', 'party' => 'required_unless:kind,deposit|nullable|string|max:255', 'category'=>'required_if:kind,promise|nullable|in:salary,insurance,supplier,customer,investor,construction,other', 'notes' => 'nullable|string|max:2000']);
        $date = $d['kind']==='deposit' ? null : $this->date($d['effective_date']);
        $entry = DB::transaction(function () use ($d, $date, $r) {
            \App\Models\User::whereKey($r->user()->id)->lockForUpdate()->firstOrFail();
            if(!empty($d['submission_token']) && SaeidianChequeEntry::where('submission_token',$d['submission_token'])->exists())throw ValidationException::withMessages(['submission_token'=>'این درخواست قبلاً ثبت شده است؛ صفحه را تازه کنید.']);
            if ($d['kind'] === 'deposit') {
                $c = Cheque::lockForUpdate()->findOrFail($d['cheque_id']);
                if ($c->id <= \App\Services\ChequeTrackingStart::lastChequeId()) {
                    throw ValidationException::withMessages(['cheque_id' => 'این چک مربوط به سوابق قبلی است و در فهرست واگذاری جدید نیست.']);
                }
                if (SaeidianChequeEntry::where('cheque_id', $c->id)->exists()) {
                    throw ValidationException::withMessages(['cheque_id' => 'این چک قبلاً در حساب ثبت شده است.']);
                }
                if ($c->collection_state === 'cleared' || $c->status === 'cleared') {
                    throw ValidationException::withMessages(['cheque_id' => 'وصول این چک ثبت شده و قابل واگذاری مجدد نیست.']);
                }
                if (! $c->due_date || $c->isReturned()) {throw ValidationException::withMessages(['cheque_id'=>'چک بدون سررسید معتبر یا برگشتی قابل انتخاب نیست.']);}
                if ($c->amount <= 0) {
                    throw ValidationException::withMessages(['cheque_id' => 'مبلغ چک معتبر نیست.']);
                }
                // The selected cheque is authoritative; never use today or a date sent by the browser.
                $date = $c->due_date->year < 1700
                    ? $this->date($c->due_date->format('Y/m/d'))
                    : $c->due_date->toDateString();
                $d['amount'] = $c->amount;
                $d['party'] = $c->customer_name ?: 'مشتری';
                $d['cheque_number'] = $c->cheque_number;
            } else {
                $d['cheque_id'] = null;
            }
            unset($d['deposited_confirmation']);
            $d['category']=$d['kind']==='promise'?$d['category']:null;
            $d['status']='active';
            $entry=SaeidianChequeEntry::create(array_merge($d, ['effective_date' => $date, 'created_by' => $r->user()->id]));
            \App\Support\ActivityLogger::log('saeidian_cheque.created',$entry,'ثبت در برنامه تأمین وجه، بدون اثر بر گردش حساب.');
            return $entry;
        });

        if ($entry->kind === 'deposit') {
            $due = Jalalian::fromDateTime($entry->effective_date);
            return redirect()->route('finance.saeidian-cheques.index', ['month'=>$due->format('Y/m')])
                ->with('success', 'چک در تاریخ سررسید '.$due->format('Y/m/d').' ثبت شد؛ گردش مالی مشتری تغییر نکرد.');
        }
        return back()->with('success','چک در تقویم مالی آریا ثبت شد؛ گردش مالی مشتری تغییر نکرد.');
    }

    public function updateStatus(Request $r, SaeidianChequeEntry $entry)
    {
        $this->authorizeFinance($r);
        $d=$r->validate(['status'=>'required|in:active,bounced,settled,cancelled','expected_status'=>'required|in:active,bounced,settled,cancelled','expected_version'=>'required|integer|min:1','reason'=>'required|string|min:3|max:2000']);
        DB::transaction(function()use($entry,$r,$d){
            $locked=SaeidianChequeEntry::whereKey($entry->id)->lockForUpdate()->firstOrFail();
            if($locked->kind==='promise' && $d['status']==='bounced') throw ValidationException::withMessages(['status'=>'تعهد چک نیست و وضعیت برگشتی ندارد.']);
            if(in_array($d['status'],['active','settled'],true) && $locked->kind==='deposit' && $locked->cheque?->isReturned()) throw ValidationException::withMessages(['status'=>'چک اصلی برگشتی است؛ ابتدا وضعیت آن در بخش چک‌ها بررسی شود.']);
            if($locked->isClosed())throw ValidationException::withMessages(['status'=>'این مورد تعیین تکلیف شده است و قابل تغییر مجدد نیست.']);
            if($locked->version!==(int)$d['expected_version'])throw ValidationException::withMessages(['status'=>'اطلاعات تغییر کرده است؛ صفحه را تازه کنید.']);
            if($locked->status!==$d['expected_status']) throw ValidationException::withMessages(['status'=>'وضعیت توسط کاربر دیگری تغییر کرده؛ صفحه را تازه کنید.']);
            if($locked->status===$d['status']) return;
            $before=$locked->status;
            $locked->forceFill(['version'=>$locked->version+1,'status'=>$d['status'],'status_reason'=>$d['reason'],'status_changed_by'=>$r->user()->id,'status_changed_at'=>now()])->save();
            \App\Support\ActivityLogger::log('saeidian_cheque.status_changed',$locked,'تغییر وضعیت در گزارش سعیدیان؛ بدون تغییر چک اصلی و گردش حساب.',['from'=>$before,'to'=>$d['status'],'reason'=>$d['reason'],'version'=>$locked->version]);
        });
        return back()->with('success','وضعیت گزارش ثبت شد؛ گردش حساب و چک اصلی تغییر نکرد.');
    }
    public function update(Request $r, SaeidianChequeEntry $entry)
    {
        $this->authorizeFinance($r);
        $data=$r->validate(['expected_version'=>'required|integer|min:1','reason'=>'required|string|min:3|max:2000',
            'party'=>'sometimes|required|string|max:255','amount'=>'sometimes|required|integer|min:1|max:999999999999999',
            'effective_date'=>'sometimes|required|string|max:10','cheque_number'=>'sometimes|nullable|string|max:255',
            'category'=>'sometimes|required|in:salary,insurance,supplier,customer,investor,construction,other','notes'=>'nullable|string|max:2000']);
        DB::transaction(function()use($entry,$data){
            $locked=SaeidianChequeEntry::whereKey($entry->id)->lockForUpdate()->firstOrFail();
            if($locked->isClosed())throw ValidationException::withMessages(['entry'=>'مورد تعیین تکلیف‌شده قابل ویرایش نیست.']);
            if($locked->version!==(int)$data['expected_version'])throw ValidationException::withMessages(['expected_version'=>'اطلاعات توسط کاربر دیگری تغییر کرده؛ صفحه را تازه کنید.']);
            $fields=collect($data)->only(['party','amount','effective_date','cheque_number','category','notes'])->all();
            if($locked->kind==='deposit' && count(array_intersect(array_keys($fields),['party','amount','effective_date','cheque_number','category'])))throw ValidationException::withMessages(['entry'=>'اطلاعات چک مشتری از چک اصلی خوانده می‌شود؛ فقط توضیحات قابل ویرایش است.']);
            if($locked->kind!=='deposit'){
                foreach(['party','amount','effective_date'] as $key)if(!array_key_exists($key,$fields))throw ValidationException::withMessages([$key=>'این مقدار الزامی است.']);
                $fields['effective_date']=$this->date($fields['effective_date']);
                if($locked->kind==='issued' && blank($fields['cheque_number']??null))throw ValidationException::withMessages(['cheque_number'=>'شماره چک الزامی است.']);
                if($locked->kind==='promise' && blank($fields['category']??null))throw ValidationException::withMessages(['category'=>'دسته تعهد الزامی است.']);
                if($locked->kind!=='promise')unset($fields['category']);
            }
            $before=$locked->only(array_keys($fields));
            $locked->forceFill($fields+['version'=>$locked->version+1])->save();
            \App\Support\ActivityLogger::log('saeidian_cheque.updated',$locked,'ویرایش برنامه چک و تعهد؛ بدون اثر حسابداری.',
                ['before'=>$before,'after'=>$locked->only(array_keys($fields)),'reason'=>$data['reason'],'version'=>$locked->version]);
        },3);
        return back()->with('success','اصلاح با ثبت سابقه ذخیره شد؛ حساب مشتری تغییر نکرد.');
    }

    public function history(Request $r, SaeidianChequeEntry $entry)
    {
        $this->authorizeFinance($r);
        $logs=\App\Models\ActivityLog::with('user:id,name')->where('subject_type',SaeidianChequeEntry::class)->where('subject_id',$entry->id)
            ->whereIn('action',['saeidian_cheque.created','saeidian_cheque.updated','saeidian_cheque.status_changed'])->latest('id')->get();
        return response()->json(['items'=>$logs->map(fn($log)=>[
            'actor'=>$log->user?->name??'سیستم','date'=>Jalalian::fromDateTime($log->occurred_at??$log->created_at)->format('Y/m/d H:i'),
            'description'=>$log->description,'reason'=>$log->properties['reason']??'',
            'before'=>$log->properties['before']??($log->properties['from']??null),'after'=>$log->properties['after']??($log->properties['to']??null),
        ])]);
    }

    public function export(Request $r)
    {
        $this->authorizeFinance($r);
        $filters=$r->validate(['from'=>'required|string|max:10','to'=>'required|string|max:10','format'=>'nullable|in:csv,print','kind'=>'nullable|in:issued,deposit,promise','status'=>'nullable|in:active,bounced,settled,cancelled']);
        $from=$this->date($filters['from']);$to=$this->date($filters['to']);
        if($from>$to)throw ValidationException::withMessages(['to'=>'تاریخ پایان نباید قبل از شروع باشد.']);
        $entries=SaeidianChequeEntry::with('cheque')->where(fn($q)=>$q->where('kind','deposit')->orWhereBetween('effective_date',[$from.' 00:00:00',$to.' 23:59:59']))
            ->when($filters['kind']??null,fn($q,$kind)=>$q->where('kind',$kind))->orderBy('id')->get()
            ->filter(fn($entry)=>$entry->calendarDate()>=$from&&$entry->calendarDate()<=$to)
            ->filter(function($entry)use($filters){$status=$filters['status']??null;return !$status||($status==='bounced'?$entry->isBounced()&&$entry->status!=='cancelled':($entry->status===$status&&($status!=='active'||!$entry->isBounced())));})
            ->sortBy(fn($entry)=>$entry->calendarDate().' '.str_pad((string)$entry->id,12,'0',STR_PAD_LEFT))->values();
        $totals=['issued'=>0,'deposit'=>0,'promise'=>0];
        foreach($entries as$entry)if($entry->status!=='cancelled'&&($entry->kind!=='deposit'||!$entry->isBounced()))$totals[$entry->kind]+=$entry->amount;
        if(($filters['format']??'csv')==='print')return view('finance.saeidian-print',compact('entries','filters','totals'));
        return response()->streamDownload(function()use($entries){
            $out=fopen('php://output','w');fwrite($out,"\xEF\xBB\xBF");
            fputcsv($out,['شماره ثبت','نوع','طرف حساب','شماره چک','سررسید شمسی','مبلغ ریال','وضعیت','توضیحات']);
            $safe=fn($value)=>preg_match('/^(?:[\t\r\n]|\s*[=+@\-])/u',(string)$value)?"'".$value:$value;
            foreach($entries as$entry)fputcsv($out,array_map($safe,[$entry->id,$entry->kindLabel(),$entry->party,$entry->cheque_number,Jalalian::fromDateTime($entry->calendarDate())->format('Y/m/d'),$entry->amount,$entry->statusLabel(),$entry->notes]));
            fclose($out);
        },'saeidian-cheques-'.$from.'-'.$to.'.csv',['Content-Type'=>'text/csv; charset=UTF-8','Cache-Control'=>'private, no-store']);
    }
}
