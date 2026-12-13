<?php

namespace App\Services\SalesActivity;

use App\Models\CustomerInteraction;
use App\Models\User;
use App\Support\ActivityLogger;
use App\Support\JalaliDate;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class Reports
{
    public function __construct(private readonly Access $access,private readonly Documents $documents) {}

    public static function rules(bool $required = true): array
    {
        return [
            'outcome'=>[$required?'required':'nullable',Rule::in(array_diff(array_keys(CustomerInteraction::outcomes()),['legacy']))],
            'next_action'=>[$required?'required':'nullable','string','max:1500'],
            'activity_date'=>'nullable|required_with:activity_time|string|max:10',
            'activity_time'=>'nullable|required_with:activity_date|date_format:H:i',
            'sales_document'=>'nullable|string|max:40',
        ];
    }

    public static function dateTime(string $date, string $time, string $field): Carbon
    {
        $gregorian = JalaliDate::toGregorianDate($date);
        if (!$gregorian || !preg_match('/^(?:[01][0-9]|2[0-3]):[0-5][0-9]$/D',$time)) {
            throw ValidationException::withMessages([$field=>'تاریخ و ساعت شمسی معتبر وارد کنید.']);
        }
        return Carbon::createFromFormat('!Y-m-d H:i',$gregorian.' '.$time,config('app.timezone'));
    }

    public function fields(User $actor,int $customerId,array $data): array
    {
        $activity = !empty($data['activity_date']) ? self::dateTime($data['activity_date'],$data['activity_time']??'','activity_date') : now();
        if ($activity->isFuture()) throw ValidationException::withMessages(['activity_date'=>'زمان واقعی ارتباط نمی‌تواند در آینده باشد.']);
        if (!isset($data['outcome']) || $data['outcome']==='legacy' || !isset(CustomerInteraction::outcomes()[$data['outcome']]) || trim($data['next_action']??'')==='') {
            throw ValidationException::withMessages(['outcome'=>'نتیجهٔ مشخص و اقدام بعدی را ثبت کنید.']);
        }
        return ['activity_at'=>$activity,'outcome'=>$data['outcome'],'next_action'=>trim($data['next_action']),'review_status'=>'pending'] + $this->documents->validateLink((int)$actor->id,$customerId,$data['sales_document']??null);
    }

    public function revise(User $actor,int $id,array $data): CustomerInteraction
    {
        return DB::transaction(function () use ($actor,$id,$data) {
            $original = CustomerInteraction::findOrFail($id);
            $this->access->authorizeOwnReport($actor,$original);
            // Same lock order as customer transfers and contact/task writes.
            \App\Models\Customer::whereKey($original->customer_id)->lockForUpdate()->firstOrFail();
            $report = CustomerInteraction::whereKey($id)->lockForUpdate()->firstOrFail();
            $this->access->authorizeOwnReport($actor,$report);
            abort_unless($report->report_version === (int)$data['version'],409,'نسخهٔ گزارش تغییر کرده است.');
            $fields = $this->fields($actor,(int)$report->customer_id,$data);
            if (empty($data['activity_date'])) $fields['activity_at']=$report->activity_at;
            $snapshot = array_intersect_key($report->getAttributes(),array_flip(['kind','body','activity_at','created_at','revision_recorded_at','outcome','next_action','sales_document_type','sales_document_id','review_status','reviewed_by','reviewed_at','review_reason']));
            $report->versions()->create(['version'=>$report->report_version,'snapshot'=>$snapshot]);
            $report->update($fields + ['body'=>trim($data['body']),'report_version'=>$report->report_version+1,'revision_recorded_at'=>now(),'reviewed_by'=>null,'reviewed_at'=>null,'review_reason'=>null]);
            ActivityLogger::logForActor($actor->id,'sales_contact_revised',$report,'ثبت نسخهٔ جدید گزارش فروش',['version'=>$report->report_version]);
            return $report;
        });
    }

    public function review(User $actor,int $id,array $data): CustomerInteraction
    {
        return DB::transaction(function () use ($actor,$id,$data) {
            $report = CustomerInteraction::whereKey($id)->lockForUpdate()->firstOrFail();
            $this->access->authorizeReview($actor,$report);
            abort_unless($report->report_version === (int)$data['version'] && $report->review_status==='pending',409,'این نسخه دیگر منتظر تصمیم نیست؛ گزارش را تازه کنید.');
            $reason = trim($data['reason']??'');
            if ($data['decision']==='clarification' && $reason==='') throw ValidationException::withMessages(['reason'=>'دلیل درخواست توضیح الزامی است.']);
            $report->update(['review_status'=>$data['decision'],'reviewed_by'=>$actor->id,'reviewed_at'=>now(),'review_reason'=>$reason?:null]);
            ActivityLogger::logForActor($actor->id,'sales_contact_reviewed',$report,'تصمیم مدیر برای نسخهٔ گزارش',['version'=>$report->report_version,'decision'=>$data['decision'],'reason'=>$reason]);
            return $report;
        });
    }
}
