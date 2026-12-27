<?php

namespace App\Http\Requests;

use App\Support\JalaliDate;
use App\Services\WeeklySalesQuotaPeriod;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class WarehouseSalesLimitRequest extends FormRequest
{
    public function authorize(): bool { return $this->user()!==null; }

    protected function prepareForValidation(): void
    {
        $digits=array_combine(preg_split('//u','۰۱۲۳۴۵۶۷۸۹٠١٢٣٤٥٦٧٨٩',-1,PREG_SPLIT_NO_EMPTY),str_split('01234567890123456789'));
        $values=[];
        foreach(['target_id','percent','fixed','minimum','version','approver_user_id','override_approver_user_id'] as $field) if($this->has($field) && is_scalar($this->input($field))){
            $values[$field]=str_replace(['٬',',',' '],'',strtr((string)$this->input($field),$digits+['٫'=>'.']));
        }
        $ids = $this->input('target_ids');
        if (is_array($ids) && count($ids) <= 10000) {
            $values['target_ids'] = array_map(fn ($id) => is_string($id) ? strtr(trim($id), $digits) : $id, $ids);
        }
        if (array_key_exists('approver_user_id', $values) && ! array_key_exists('override_approver_user_id', $values)) {
            $values['override_approver_user_id'] = $values['approver_user_id'];
        }
        if ($this->has('override_enabled')) {
            $values['override_enabled'] = filter_var($this->input('override_enabled'), FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
        }
        $this->merge($values);
    }

    public function rules(): array
    {
        return [
            'level'=>['required',Rule::in(['main','sub','product','variant',WeeklySalesQuotaPeriod::LEVEL])],
            'target_id'=>[Rule::excludeIf(fn () => $this->has('target_ids') || $this->input('level') === WeeklySalesQuotaPeriod::LEVEL), 'required','integer','min:1'],
            'target_ids'=>[Rule::excludeIf(fn () => $this->input('level') === WeeklySalesQuotaPeriod::LEVEL),'sometimes','required','array','list','max:10000'],
            'allocation'=>['required',Rule::in(['each','shared'])],
            'mode'=>['required',Rule::in(['percent','count','hybrid'])],
            'percent'=>['nullable',Rule::requiredIf(fn()=>$this->input('mode')!=='count'),'regex:/^\d{1,3}(?:\.\d{1,2})?$/','numeric','gt:0','lte:100'],
            'fixed'=>['nullable',Rule::requiredIf(fn()=>$this->input('mode')!=='percent'),'integer','min:1','max:100000000'],
            'minimum'=>['required','integer','min:0','max:100000000'],
            'scope'=>['required',Rule::in(['document','seller','customer','company'])],
            'period'=>['sometimes','required',Rule::in(['day','range','week'])],
            'start_mode'=>['nullable', Rule::in(['next_week','now'])],
            'override_enabled'=>[Rule::requiredIf(fn () => $this->input('level') === WeeklySalesQuotaPeriod::LEVEL), 'boolean'],
            'override_approver_user_id'=>[Rule::requiredIf(fn () => $this->input('level') === WeeklySalesQuotaPeriod::LEVEL && filter_var($this->input('override_enabled', true), FILTER_VALIDATE_BOOLEAN)), 'nullable', 'integer', 'min:1', 'exists:users,id'],
            'date_from'=>['nullable','string','max:16'],'date_to'=>['nullable','string','max:16'],
            'request_key'=>['nullable','uuid'],'version'=>['nullable','integer','min:1'],
            'status'=>['prohibited'],'enforced'=>['prohibited'],'active'=>['prohibited'],'enabled'=>['prohibited'],'enabled_at'=>['prohibited'],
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
            'target_ids.max'=>'بیش از ۱۰٬۰۰۰ مورد انتخاب شده است. محدوده را کوچک‌تر کنید.',
            'target_ids.*'=>'حداقل یک دسته، کالا یا تنوع معتبر انتخاب کنید.',
            'period.*'=>'سهمیه را روزانه یا برای مجموع بازه انتخاب کنید.',
            'level.*'=>'نوع محدوده را از گزینه‌های دسته اصلی، زیر‌دسته، کالا یا تنوع انتخاب کنید.',
            'allocation.*'=>'سهمیه جدا برای هر تنوع یا سهمیه مشترک را انتخاب کنید.',
            'mode.*'=>'نوع سقف را از درصد موجودی، تعداد ثابت یا درصد + تعداد انتخاب کنید.',
            'scope.*'=>'مشخص کنید سهمیه برای هر پیش‌فاکتور، فروشنده، مشتری یا کل مجموعه است.',
            'date_from.*'=>'تاریخ شروع را از تقویم شمسی انتخاب کنید یا کادر را خالی بگذارید.',
            'date_to.*'=>'تاریخ پایان را از تقویم شمسی انتخاب کنید یا کادر را خالی بگذارید.',
            'version.*'=>'نسخه این قانون معتبر نیست؛ آن را دوباره از فهرست قوانین باز کنید.',
            'request_key.*'=>'شناسه ثبت معتبر نیست؛ صفحه را تازه‌سازی و دوباره تلاش کنید.',
            '*.prohibited'=>'فعال‌سازی فقط از طریق گزینهٔ جداگانهٔ فعال‌سازی قانون مجاز است.',
        ];
    }

    public function settings(): array
    {
        $d=$this->validated();
        if (WeeklySalesQuotaPeriod::isWeekly($d)) {
            if ($d['scope'] !== 'customer' || $d['allocation'] !== 'each' || $d['mode'] !== 'percent'
                || ($d['period'] ?? null) !== 'week' || !preg_match('/^0*30(?:\.0{1,2})?$/', (string) $d['percent']) || (int) $d['minimum'] !== 0
                || filled($d['date_from'] ?? null) || filled($d['date_to'] ?? null)
                || $this->filled('target_id') || $this->filled('target_ids')) {
                throw ValidationException::withMessages(['period' => 'قانون عمومی فقط با سهمیه هفتگی مستقل ۳۰٪ هر مشتری، بدون انتخاب تنوع یا تاریخ دستی معتبر است.']);
            }
            $overrideEnabled = (bool) ($d['override_enabled'] ?? true);
            $approver = null;
            $approverId = (int) ($d['override_approver_user_id'] ?? $d['approver_user_id'] ?? 0);
            if ($overrideEnabled) {
                if ($approverId <= 0) {
                    throw ValidationException::withMessages(['override_approver_user_id' => 'برای فعال بودن درخواست استثنا، مدیر تأییدکننده را انتخاب کنید.']);
                }
                $approver = \App\Models\User::query()->activeErpUsers()->whereKey($approverId)->first();
                if (!$approver || !app(\App\Services\SalesQuotaAccess::class)->canApprove($approver) || !app(\App\Services\SalesQuotaAccess::class)->normalizedPhone($approver)) {
                    throw ValidationException::withMessages(['override_approver_user_id' => 'مدیر تأییدکننده باید حساب فعال، دسترسی مشاهده فعالیت فروش، مجوز مستقیم تأیید سهمیه و شماره همراه معتبر داشته باشد.']);
                }
            }
            return [
                'schema_version' => 2, 'level' => WeeklySalesQuotaPeriod::LEVEL, 'allocation' => 'each',
                'scope' => 'customer', 'mode' => 'percent', 'period' => 'week', 'stock_basis' => 'weekly_snapshot',
                'percent_bps' => WeeklySalesQuotaPeriod::NORMAL_BPS, 'fixed' => null, 'minimum' => 0,
                'override_enabled' => $overrideEnabled, 'override_percent_bps' => WeeklySalesQuotaPeriod::ABSOLUTE_BPS,
                'override_approver_user_id' => $approver?->id,
                'start_mode' => $d['start_mode'] ?? 'next_week', 'timezone' => WeeklySalesQuotaPeriod::TIMEZONE,
                'date_from' => null, 'date_to' => null,
            ];
        }
        if (($d['period'] ?? null) === 'week') {
            throw ValidationException::withMessages(['period' => 'دوره هفتگی فقط برای قانون عمومی تمام تنوع‌ها قابل انتخاب است.']);
        }
        $targets = $this->uniqueIds($d['target_ids'] ?? [$d['target_id']]);
        $period = $d['period'] ?? 'day';
        $parts=explode('.',(string)($d['percent']??'0'));
        $from = JalaliDate::toGregorianDate($d['date_from'] ?? null);
        $to = JalaliDate::toGregorianDate($d['date_to'] ?? null);
        $errors=[];
        if ($period === 'range') {
            if ($d['scope'] === 'document') $errors['period'] = 'برای هر پیش‌فاکتور سقف جداگانه محاسبه می‌شود. برای سقف تجمعی، فروشنده، مشتری یا کل مجموعه را انتخاب کنید.';
            if (!$from) $errors['date_from'] = 'تاریخ شروع سهمیهٔ بازه‌ای را وارد کنید.';
            if (!$to) $errors['date_to'] = 'تاریخ پایان سهمیهٔ بازه‌ای را وارد کنید.';
        }
        if(filled($d['date_from'] ?? null)&&!$from)$errors['date_from']='تاریخ شروع معتبر نیست؛ آن را از تقویم شمسی انتخاب کنید.';
        if(filled($d['date_to'] ?? null)&&!$to)$errors['date_to']='تاریخ پایان معتبر نیست؛ آن را از تقویم شمسی انتخاب کنید.';
        if($from&&$to&&$from>$to)$errors['date_to']='تاریخ پایان نباید قبل از تاریخ شروع باشد؛ تاریخ پایان را اصلاح کنید.';
        if($errors)throw ValidationException::withMessages($errors);
        return [
            'level'=>$d['level'],'target_id'=>$targets[0],'target_ids'=>$targets,
            'allocation'=>$d['level']==='variant' && count($targets)===1?'each':$d['allocation'],'mode'=>$d['mode'],
            'percent_bps'=>$d['mode']==='count'?null:((int)$parts[0]*100+(int)str_pad($parts[1]??'',2,'0')),
            'fixed'=>$d['mode']==='percent'?null:(int)$d['fixed'],'minimum'=>(int)$d['minimum'],
            'scope'=>$d['scope'],'period'=>$period,'date_from'=>$from,'date_to'=>$to,
        ];
    }

    /** A single pass avoids expanding thousands of individual wildcard validation rules. */
    private function uniqueIds(array $ids): array
    {
        $unique = [];
        foreach ($ids as $id) {
            if ((!is_string($id) && !is_int($id)) || !filter_var($id, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]])) {
                throw ValidationException::withMessages(['target_ids' => 'شناسهٔ محدوده معتبر نیست. موارد انتخاب‌شده را بررسی کنید.']);
            }
            $unique[(int) $id] = true;
        }
        return array_keys($unique);
    }
}
