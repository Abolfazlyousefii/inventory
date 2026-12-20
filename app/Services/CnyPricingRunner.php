<?php

namespace App\Services;

use App\Models\{CnyExchangeRate, ProductCnyPricing};
use App\Services\ExchangeRates\{NavasanRateFetcher, NobitexRateFetcher};
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\{Cache, DB, Log, Schema};
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Throwable;

/** Single entry point for scheduled, activation and existing manual operations. */
final class CnyPricingRunner
{
    private const LOCK = 'cny-pricing:execution';

    public function __construct(private CnyPricingSettings $settings, private CnyPricingService $pricing) {}

    public function locked(callable $work): mixed
    {
        try { return Cache::lock(self::LOCK,3600)->block(3,$work); }
        catch (LockTimeoutException) { throw ValidationException::withMessages(['cny_pricing'=>'اجرای دیگری در حال انجام است؛ پس از تکمیل آن دوباره تلاش کنید.']); }
    }

    public function pending(array $settings): int
    {
        if (!$settings['formula_version']) return 0;
        return ProductCnyPricing::where('enabled',true)->where('formula_version','<',$settings['formula_version'])->count();
    }

    public function tick(?CarbonImmutable $now=null): void
    {
        // Safe during rolling installation, and no catalog writes from the migration itself.
        if (!Schema::hasTable('cny_pricing_runs')) return;
        $now=($now??CarbonImmutable::now())->setTimezone(CnyPricingSettings::TIMEZONE);
        $lock=Cache::lock(self::LOCK,3600);
        if (!$lock->get()) return;
        try {
            $settings=$this->settings->current();
            // A lease can only be obtained when the old owner completed/released it or expired.
            DB::table('cny_pricing_runs')->where('apply_status','running')->update(['apply_status'=>'interrupted','error_code'=>'worker_interrupted','updated_at'=>now()]);
            $slot=$this->settings->due($settings,$now);
            $row=$settings['version'] ? DB::table('cny_pricing_settings')->where('id',$settings['version'])->first() : null;
            if ($slot && $row && CarbonImmutable::parse($row->created_at)->gt($now->startOfMinute())) $slot=null;
            // Do not catch up an elapsed minute after waiting for a long-running worker.
            if ($slot && ($settings['auto_fetch'] || $settings['auto_apply'])) {
                $key=$slot['id'].'|'.$now->toDateString(); $minute=$now->format('Y-m-d H:i');
                if (!DB::table('cny_pricing_runs')->where('scheduled_key',$key)->orWhere('scheduled_minute',$minute)->exists()) {
                    $this->run($settings,'scheduled',null,$key,$minute,$settings['auto_fetch'],null,false);
                }
                return;
            }
            // Retain the pre-existing non-Nobitex five-minute cached-rate schedule until a manager activates settings.
            if (!$settings['version'] && !config('nobitex.enabled') && $settings['auto_apply'] && $now->minute%5===0) {
                $minute=$now->format('Y-m-d H:i');
                if (!DB::table('cny_pricing_runs')->where('scheduled_minute',$minute)->exists()) $this->run($settings,'scheduled',null,'legacy-cache|'.$minute,$minute,false,null,false);
                return;
            }
            if (!$settings['version']) return;
            $before=json_decode($row->previous_settings,true,512,JSON_THROW_ON_ERROR);
            $pending=$this->pending($settings)>0;
            $resume=$settings['auto_apply'] && !($before['auto_apply']??false);
            if (!$pending && !$resume) return;
            $last=DB::table('cny_pricing_runs')->where('settings_version',$settings['version'])->whereIn('reason',['activation','scheduled'])->latest('id')->first();
            if ($last) {
                // Revisit a pending formula only on a fresh stored quote or the next normal slot.
                // Unknown policies remain visible but cannot cause repeated fetches every minute.
                if (!$pending || !$settings['auto_apply']) return;
                try { $fresh=$this->pricing->currentRate(null,$settings); } catch (ValidationException) { return; }
                if ((int)$last->rate_id===$fresh->id) return;
            }
            $this->run($settings,'activation',null,null,null,false,null,false);
        } finally { $lock->release(); }
    }

    public function manualApply(?int $expectedRateId=null,?int $actorId=null,?int $expectedSettingsVersion=null): int
    {
        return $this->locked(function()use($expectedRateId,$actorId,$expectedSettingsVersion){
            $settings=$this->settings->current();
            if ($expectedSettingsVersion!==null && $expectedSettingsVersion!==$settings['version']) throw ValidationException::withMessages(['cny_pricing'=>'نسخه تنظیمات تغییر کرده است؛ پیش‌نمایش را تکرار کنید.']);
            if (!config('cny_pricing.enabled')) throw ValidationException::withMessages(['cny_pricing'=>'قیمت‌گذاری یوآنی غیرفعال است.']);
            if ($settings['version'] && !$settings['auto_apply'] && $this->pending($settings)>0) throw ValidationException::withMessages(['cny_pricing'=>'فرمول جدید تا روشن‌شدن اعمال خودکار معوق است.']);
            return $this->run($settings,'manual',$actorId,null,null,false,$expectedRateId,true);
        });
    }

    public function manualFetch(?int $actorId=null,bool $nobitexOnly=false): array
    {
        return $this->locked(function()use($actorId,$nobitexOnly){
            $settings=$this->settings->current();
            $id=$this->start($settings,'manual_fetch',$actorId);
            try {
                $result=$this->fetch($settings,$nobitexOnly);
                $this->recordRate($id,$result['rate'],$result['status']);
                $this->update($id,['apply_status'=>'not_requested']);
                return $result;
            } catch (Throwable $e) {
                $this->update($id,['fetch_status'=>'failed','apply_status'=>'not_requested','error_code'=>$this->errorCode($e)]);
                throw $e;
            }
        });
    }

    private function fetch(array $settings,bool $nobitexOnly=false): array
    {
        // The configured provider remains authoritative. Never fall back after a rejected live quote.
        return $nobitexOnly || config('nobitex.enabled')
            ? app(NobitexRateFetcher::class)->fetch($settings)
            : app(NavasanRateFetcher::class)->fetch();
    }

    private function run(array $settings,string $reason,?int $actor,?string $key,?string $minute,bool $fetch,?int $expectedRateId,bool $manual): int
    {
        $id=$this->start($settings,$reason,$actor,$key,$minute);
        $rate=null; $fetchStatus='not_requested';
        try {
            if ($fetch) {
                $result=$this->fetch($settings,true); $rate=$result['rate']; $fetchStatus=$result['status'];
                $this->recordRate($id,$rate,$fetchStatus);
            }
            if ((!$manual && !$settings['auto_apply']) || !config('cny_pricing.enabled')) {
                $this->update($id,['apply_status'=>'deferred_disabled']); return 0;
            }
            try { $rate=$this->pricing->currentRate($expectedRateId??$rate?->id,$settings); }
            catch (ValidationException $e) {
                if ($reason==='activation' && $settings['auto_fetch'] && $fetchStatus==='not_requested') {
                    $fetch=true; $result=$this->fetch($settings,true); $rate=$result['rate']; $fetchStatus=$result['status'];
                    $this->recordRate($id,$rate,$fetchStatus);
                    $rate=$this->pricing->currentRate($rate->id,$settings);
                } else throw $e;
            }
            $this->recordRate($id,$rate,$fetchStatus);
            $stats=$this->pricing->applyRun($rate,$settings,$id);
            $invalid=array_intersect_key($stats['skipped'],array_flip(['unknown_policy','missing_basis','missing_product','invalid_calculation','older_input']));
            $this->update($id,['apply_status'=>$invalid?'partial':'applied','checked'=>$stats['checked'],'changed'=>$stats['changed'],'skipped'=>json_encode($stats['skipped'])]);
            return $stats['changed'];
        } catch (Throwable $e) {
            $failedFetch=$fetch && $fetchStatus==='not_requested';
            if ($failedFetch) {
                try { $previous=$this->pricing->currentRate(null,$settings); $this->recordRate($id,$previous,'failed'); } catch (ValidationException) {}
            }
            $this->update($id,['fetch_status'=>$failedFetch?'failed':$fetchStatus,'apply_status'=>$failedFetch || ($e instanceof ValidationException && !$rate)?'deferred_no_rate':'failed','error_code'=>$this->errorCode($e)]);
            if ($manual) throw $e;
            Log::warning('CNY_PRICING_RUN_FAILED',['run_id'=>$id,'code'=>$this->errorCode($e)]);
            return 0;
        }
    }

    private function start(array $settings,string $reason,?int $actor,?string $key=null,?string $minute=null): int
    {
        return DB::table('cny_pricing_runs')->insertGetId([
            'reason'=>$reason,'scheduled_key'=>$key,'scheduled_minute'=>$minute,'settings_version'=>$settings['version'],
            'formula_version'=>$settings['formula_version'],'actor_id'=>$actor,'apply_status'=>'running','created_at'=>now(),'updated_at'=>now(),
        ]);
    }

    private function recordRate(int $id,CnyExchangeRate $rate,string $fetch): void
    {
        $values=['rate_id'=>$rate->id,'rate_rial'=>$rate->rate_rial,'rate_quoted_at'=>$rate->quoted_at,'fetch_status'=>$fetch];
        if (in_array($fetch,['stored','unchanged'],true) && !DB::table('cny_pricing_runs')->where('id',$id)->value('fetched_at')) $values['fetched_at']=now();
        $this->update($id,$values);
    }

    private function update(int $id,array $values): void
    {
        DB::table('cny_pricing_runs')->where('id',$id)->update($values+['updated_at'=>now()]);
    }

    private function errorCode(Throwable $e): string
    {
        if ($e instanceof ValidationException) return 'invalid_or_changed_rate_or_settings';
        if ($e instanceof LockTimeoutException) return 'execution_locked';
        if ($e instanceof RuntimeException && preg_match('/^(?:nobitex|navasan|cny|fx)_[a-z0-9_]{1,100}$/D',$e->getMessage())) return $e->getMessage();
        return 'unexpected_execution_error';
    }
}
