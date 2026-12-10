<?php

namespace App\Http\Requests;

use App\Support\JalaliDate;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class WarehouseSalesLimitRequest extends FormRequest
{
    public function authorize(): bool { return $this->user()!==null; }

    protected function prepareForValidation(): void
    {
        $digits=array_combine(preg_split('//u','۰۱۲۳۴۵۶۷۸۹٠١٢٣٤٥٦٧٨٩',-1,PREG_SPLIT_NO_EMPTY),str_split('01234567890123456789'));
        $values=[];
        foreach(['target_id','percent','fixed','minimum','version'] as $field) if($this->has($field)){
            $values[$field]=str_replace(['٬',',',' '],'',strtr((string)$this->input($field),$digits+['٫'=>'.']));
        }
        $this->merge($values);
    }

    public function rules(): array
    {
        return [
            'level'=>['required',Rule::in(['main','sub','product','variant'])],
            'target_id'=>['required','integer','min:1'],
            'allocation'=>['required',Rule::in(['each','shared'])],
            'mode'=>['required',Rule::in(['percent','count','hybrid'])],
            'percent'=>['nullable',Rule::requiredIf(fn()=>$this->input('mode')!=='count'),'regex:/^\d{1,3}(?:\.\d{1,2})?$/','numeric','gt:0','lte:100'],
            'fixed'=>['nullable',Rule::requiredIf(fn()=>$this->input('mode')!=='percent'),'integer','min:1','max:100000000'],
            'minimum'=>['required','integer','min:0','max:100000000'],
            'scope'=>['required',Rule::in(['document','seller','customer','company'])],
            'date_from'=>['nullable','string','max:16'],'date_to'=>['nullable','string','max:16'],
            'request_key'=>['nullable','uuid'],'version'=>['nullable','integer','min:1'],
            'status'=>['prohibited'],'enforced'=>['prohibited'],'active'=>['prohibited'],
        ];
    }

    public function attributes(): array
    {
        return ['percent'=>'درصد موجودی','fixed'=>'حداکثر تعداد','minimum'=>'حداقل سفارش','target_id'=>'محدوده قانون','version'=>'نسخه قانون'];
    }

    public function messages(): array
    {
        return [
            'percent.required'=>'درصد موجودی را وارد کنید؛ مثلاً ۱۰ برای ده درصد.',
            'percent.regex'=>'درصد را با حداکثر دو رقم اعشار وارد کنید؛ مثلاً ۱۲٫۵۰.',
            'percent.numeric'=>'درصد موجودی باید عدد باشد؛ مثلاً ۱۰.',
            'percent.gt'=>'درصد موجودی باید بیشتر از صفر باشد.',
            'percent.lte'=>'درصد موجودی نمی‌تواند بیشتر از ۱۰۰ باشد.',
            'fixed.required'=>'حداکثر تعداد فروش را وارد کنید؛ مثلاً ۲۰ عدد.',
            'fixed.integer'=>'حداکثر تعداد باید عدد صحیح باشد؛ مثلاً ۲۰، بدون اعشار.',
            'fixed.min'=>'حداکثر تعداد باید حداقل ۱ عدد باشد.',
            'fixed.max'=>'حداکثر تعداد نمی‌تواند بیشتر از ۱۰۰٬۰۰۰٬۰۰۰ عدد باشد.',
            'minimum.required'=>'حداقل سفارش را وارد کنید؛ اگر حداقل ندارید، صفر بنویسید.',
            'minimum.integer'=>'حداقل سفارش باید عدد صحیح باشد؛ مثلاً ۱، بدون اعشار.',
            'minimum.min'=>'حداقل سفارش نمی‌تواند منفی باشد؛ صفر یعنی بدون حداقل.',
            'minimum.max'=>'حداقل سفارش نمی‌تواند بیشتر از ۱۰۰٬۰۰۰٬۰۰۰ عدد باشد.',
            'target_id.required'=>'ابتدا دسته، کالا یا تنوع را از نتایج جستجو انتخاب کنید.',
            'target_id.integer'=>'محدوده انتخاب‌شده معتبر نیست؛ دوباره از نتایج جستجو انتخاب کنید.',
            'target_id.min'=>'محدوده انتخاب‌شده معتبر نیست؛ دوباره از نتایج جستجو انتخاب کنید.',
            'level.*'=>'نوع محدوده را از گزینه‌های دسته اصلی، زیر‌دسته، کالا یا تنوع انتخاب کنید.',
            'allocation.*'=>'سهمیه جدا برای هر تنوع یا سهمیه مشترک را انتخاب کنید.',
            'mode.*'=>'نوع سقف را از درصد موجودی، تعداد ثابت یا درصد + تعداد انتخاب کنید.',
            'scope.*'=>'مشخص کنید سهمیه برای هر پیش‌فاکتور، فروشنده، مشتری یا کل مجموعه است.',
            'date_from.*'=>'تاریخ شروع را از تقویم شمسی انتخاب کنید یا کادر را خالی بگذارید.',
            'date_to.*'=>'تاریخ پایان را از تقویم شمسی انتخاب کنید یا کادر را خالی بگذارید.',
            'version.*'=>'نسخه این قانون معتبر نیست؛ آن را دوباره از فهرست قوانین باز کنید.',
            'request_key.*'=>'شناسه ثبت معتبر نیست؛ صفحه را تازه‌سازی و دوباره تلاش کنید.',
            'status.prohibited'=>'فعال‌سازی محدودیت فروش هنوز در این مرحله مجاز نیست.',
            'enforced.prohibited'=>'فعال‌سازی محدودیت فروش هنوز در این مرحله مجاز نیست.',
            'active.prohibited'=>'فعال‌سازی محدودیت فروش هنوز در این مرحله مجاز نیست.',
        ];
    }

    public function settings(): array
    {
        $d=$this->validated();
        $parts=explode('.',(string)($d['percent']??'0'));
        $from=empty($d['date_from'])?null:JalaliDate::toGregorianDate($d['date_from']);
        $to=empty($d['date_to'])?null:JalaliDate::toGregorianDate($d['date_to']);
        $errors=[];
        if(!empty($d['date_from'])&&!$from)$errors['date_from']='تاریخ شروع معتبر نیست؛ آن را از تقویم شمسی انتخاب کنید.';
        if(!empty($d['date_to'])&&!$to)$errors['date_to']='تاریخ پایان معتبر نیست؛ آن را از تقویم شمسی انتخاب کنید.';
        if($from&&$to&&$from>$to)$errors['date_to']='تاریخ پایان نباید قبل از تاریخ شروع باشد؛ تاریخ پایان را اصلاح کنید.';
        if($errors)throw \Illuminate\Validation\ValidationException::withMessages($errors);
        return [
            'level'=>$d['level'],'target_id'=>(int)$d['target_id'],
            'allocation'=>$d['level']==='variant'?'each':$d['allocation'],'mode'=>$d['mode'],
            'percent_bps'=>$d['mode']==='count'?null:((int)$parts[0]*100+(int)str_pad($parts[1]??'',2,'0')),
            'fixed'=>$d['mode']==='percent'?null:(int)$d['fixed'],'minimum'=>(int)$d['minimum'],
            'scope'=>$d['scope'],'date_from'=>$from,'date_to'=>$to,
        ];
    }
}
