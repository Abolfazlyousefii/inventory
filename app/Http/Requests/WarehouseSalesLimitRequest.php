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

    public function settings(): array
    {
        $d=$this->validated();
        $parts=explode('.',(string)($d['percent']??'0'));
        $from=empty($d['date_from'])?null:JalaliDate::toGregorianDate($d['date_from']);
        $to=empty($d['date_to'])?null:JalaliDate::toGregorianDate($d['date_to']);
        if((!empty($d['date_from'])&&!$from)||(!empty($d['date_to'])&&!$to)||($from&&$to&&$from>$to)){
            throw \Illuminate\Validation\ValidationException::withMessages(['date_from'=>'بازه اعتبار شمسی معتبر وارد کنید؛ شروع باید پیش از پایان باشد.']);
        }
        return [
            'level'=>$d['level'],'target_id'=>(int)$d['target_id'],
            'allocation'=>$d['level']==='variant'?'each':$d['allocation'],'mode'=>$d['mode'],
            'percent_bps'=>$d['mode']==='count'?null:((int)$parts[0]*100+(int)str_pad($parts[1]??'',2,'0')),
            'fixed'=>$d['mode']==='percent'?null:(int)$d['fixed'],'minimum'=>(int)$d['minimum'],
            'scope'=>$d['scope'],'date_from'=>$from,'date_to'=>$to,
        ];
    }
}
