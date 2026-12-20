<?php

namespace App\Services;

use App\Support\JalaliDate;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\{DB, Schema, Validator};
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/** A version is immutable. No setting or historical price is rewritten during migration. */
final class CnyPricingSettings
{
    public const TIMEZONE = 'Asia/Tehran';

    public function defaults(): array
    {
        return CnyPriceCalculator::DEFAULT_FORMULA + [
            'version'=>0, 'formula_version'=>0, 'default_margin'=>'30', 'threshold_rial'=>10000,
            'auto_fetch'=>(bool)config('nobitex.enabled') && (bool)config('nobitex.schedule_enabled'),
            'auto_apply'=>(bool)config('cny_pricing.enabled') && (bool)config('cny_pricing.schedule_enabled') && (!config('nobitex.enabled') || config('nobitex.schedule_enabled')),
            'max_rate_age_minutes'=>(int)config('cny_pricing.max_rate_age_minutes',1020),
            'max_quote_age_minutes'=>(int)config('nobitex.max_quote_age_minutes',15),
            'max_fx_age_hours'=>(int)config('nobitex.max_fx_age_hours',120),
            'max_spread_percent'=>(int)config('nobitex.max_spread_percent',4),
            'max_change_percent'=>(int)config('nobitex.max_change_percent',15),
            'slots'=>array_map(fn ($time)=>['id'=>'legacy-'.$time,'time'=>$time,'enabled'=>true],config('cny_pricing.daily_times',['09:00','12:00','17:00'])),
            'exceptions'=>[],
        ];
    }

    public function current(bool $lock = false): array
    {
        $defaults=$this->defaults();
        if (!Schema::hasTable('cny_pricing_settings')) return $defaults;
        $row=DB::table('cny_pricing_settings')->orderByDesc('id')->when($lock,fn($q)=>$q->lockForUpdate())->first();
        if (!$row) return $defaults;
        return array_replace($defaults,json_decode($row->settings,true,512,JSON_THROW_ON_ERROR),['version'=>(int)$row->id,'formula_version'=>(int)$row->formula_version]);
    }

    public function formula(array $settings): array
    {
        return array_intersect_key($settings,CnyPriceCalculator::DEFAULT_FORMULA);
    }

    public function validate(array $input,array $current): array
    {
        $data=Validator::make($input,[
            'version'=>'required|integer|min:0', 'buffer_percent'=>'required|numeric|min:0|max:100|regex:/^\d+(?:\.\d{1,2})?$/D',
            'default_margin'=>'required|numeric|min:0.01|max:99|regex:/^\d+(?:\.\d{1,2})?$/D',
            'rounding_mode'=>'required|in:ceil,nearest,floor','rounding_step_toman'=>'required|integer|min:1|max:100000000',
            'threshold_toman'=>'required|integer|min:0|max:10000000', 'auto_fetch'=>'required|boolean','auto_apply'=>'required|boolean',
            'max_rate_age_minutes'=>'required|integer|min:1|max:10080', 'max_quote_age_minutes'=>'required|integer|min:1|max:30',
            'max_fx_age_hours'=>'required|integer|min:1|max:168', 'max_spread_percent'=>'required|integer|min:1|max:10',
            'max_change_percent'=>'required|integer|min:1|max:100',
            'slots'=>'required|array|min:1|max:48', 'slots.*.id'=>'nullable|string|max:60','slots.*.time'=>'required|date_format:H:i|distinct', 'slots.*.enabled'=>'required|boolean',
            'exceptions'=>'nullable|array|max:200','exceptions.*.slot_id'=>'required|string|max:60','exceptions.*.date'=>'required|string|max:12','exceptions.*.enabled'=>'required|boolean',
        ])->validate();
        if ((int)$data['version']!==$current['version']) $this->fail('تنظیمات تغییر کرده است؛ صفحه را تازه کنید.');
        if ($data['auto_fetch'] && !config('nobitex.enabled')) $this->fail('برای دریافت خودکار، منبع معتبر نوبیتکس باید در زیرساخت فعال باشد.');
        $ids=array_column($current['slots'],'id'); $slots=[]; $seen=[];
        foreach ($data['slots'] as $slot) {
            $id=$slot['id']??'';
            if ($id!=='' && (!in_array($id,$ids,true) || isset($seen[$id]))) $this->fail('شناسه نوبت نامعتبر یا تکراری است.');
            $id=$id!==''?$id:(string)Str::uuid(); $seen[$id]=true;
            $slots[]=['id'=>$id,'time'=>$slot['time'],'enabled'=>(bool)$slot['enabled']];
        }
        if (array_diff($ids,array_keys($seen))) $this->fail('برای حذف نوبت، آن را غیرفعال کنید.');
        usort($slots,fn($a,$b)=>strcmp($a['time'],$b['time']));
        $exceptions=[]; $exceptionKeys=[];
        foreach ($data['exceptions']??[] as $exception) {
            $date=JalaliDate::toGregorianDate($exception['date']); $id=$exception['slot_id'];
            if (!$date || !isset($seen[$id]) || isset($exceptionKeys[$id.'|'.$date])) $this->fail('تاریخ یا نوبت استثنا نامعتبر یا تکراری است.');
            $exceptionKeys[$id.'|'.$date]=true;
            $exceptions[]=['slot_id'=>$id,'date'=>$date,'enabled'=>(bool)$exception['enabled']];
        }
        $settings=array_replace($current,[
            'buffer_bp'=>(int)round((float)$data['buffer_percent']*100), 'default_margin'=>rtrim(rtrim(number_format((float)$data['default_margin'],2,'.',''),'0'),'.'),
            'rounding_mode'=>$data['rounding_mode'],'rounding_step_rial'=>(int)$data['rounding_step_toman']*10,'threshold_rial'=>(int)$data['threshold_toman']*10,
            'auto_fetch'=>(bool)$data['auto_fetch'],'auto_apply'=>(bool)$data['auto_apply'],'slots'=>$slots,'exceptions'=>$exceptions,
        ]);
        foreach (['max_rate_age_minutes','max_quote_age_minutes','max_fx_age_hours','max_spread_percent','max_change_percent'] as $key) $settings[$key]=(int)$data[$key];
        if ($this->formula($settings)!=$this->formula($current)) $settings['formula_version']++;
        return $settings;
    }

    public function save(array $input,int $actor): int
    {
        return app(CnyPricingRunner::class)->locked(fn()=>DB::transaction(function()use($input,$actor){
            $old=$this->current(true); $new=$this->validate($input,$old);
            if ($new==$old && $old['version']) return $old['version'];
            return DB::table('cny_pricing_settings')->insertGetId([
                'formula_version'=>$new['formula_version'], 'settings'=>json_encode(array_diff_key($new,array_flip(['version','formula_version'])),JSON_THROW_ON_ERROR),
                'previous_settings'=>json_encode($old,JSON_THROW_ON_ERROR), 'activated_by'=>$actor,'created_at'=>now(),'updated_at'=>now(),
            ]);
        }));
    }

    public function enabledOn(array $settings,array $slot,string $date): bool
    {
        foreach ($settings['exceptions'] as $exception) if ($exception['slot_id']===$slot['id'] && $exception['date']===$date) return $exception['enabled'];
        return $slot['enabled'];
    }

    public function due(array $settings,CarbonImmutable $now): ?array
    {
        $now=$now->setTimezone(self::TIMEZONE);
        foreach ($settings['slots'] as $slot) if ($slot['time']===$now->format('H:i') && $this->enabledOn($settings,$slot,$now->toDateString())) return $slot;
        return null;
    }

    public function next(array $settings,CarbonImmutable $now,array $completedKeys=[],array $completedMinutes=[]): ?CarbonImmutable
    {
        if (!$settings['auto_fetch'] && !$settings['auto_apply']) return null;
        $now=$now->setTimezone(self::TIMEZONE); $best=null;
        if (!$settings['version'] && !config('nobitex.enabled') && $settings['auto_apply']) return $now->startOfMinute()->addMinutes(5-$now->minute%5);
        $available=fn($candidate,$slot)=>$candidate->gt($now) && !in_array($slot['id'].'|'.$candidate->toDateString(),$completedKeys,true) && !in_array($candidate->format('Y-m-d H:i'),$completedMinutes,true);
        foreach ($settings['slots'] as $slot) {
            // Every blocked day consumes an exception; this bound cannot miss the next regular date.
            if ($slot['enabled']) for ($i=0;$i<=count($settings['exceptions'])+1;$i++) {
                $day=$now->addDays($i); $candidate=$day->setTimeFromTimeString($slot['time']);
                if ($available($candidate,$slot) && $this->enabledOn($settings,$slot,$day->toDateString())) { if (!$best || $candidate->lt($best)) $best=$candidate; break; }
            }
            foreach ($settings['exceptions'] as $exception) if ($exception['slot_id']===$slot['id'] && $exception['enabled']) {
                $candidate=CarbonImmutable::parse($exception['date'].' '.$slot['time'],self::TIMEZONE);
                if ($available($candidate,$slot) && (!$best || $candidate->lt($best))) $best=$candidate;
            }
        }
        return $best;
    }

    private function fail(string $message): never { throw ValidationException::withMessages(['settings'=>$message]); }
}
