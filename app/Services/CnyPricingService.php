<?php

namespace App\Services;

use App\Models\{CnyExchangeRate,Product,ProductCnyPricing,Purchase,User};
use App\Services\Sync\SiteStockChangeMarker;
use App\Support\PermissionCatalog;
use Illuminate\Support\Facades\{DB,Schema};
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

final class CnyPricingService
{
    private function fail(string $message): never
    {
        throw ValidationException::withMessages(['cny_pricing'=>$message]);
    }

    public function currentRate(?int $expectedId=null, ?array $settings=null, bool $lock=false): CnyExchangeRate
    {
        if(!config('cny_pricing.enabled') || !Schema::hasTable('cny_exchange_rates'))$this->fail('قیمت‌گذاری یوانی فعال نیست.');
        $settings ??= app(CnyPricingSettings::class)->current();
        $rates=CnyExchangeRate::query();
        // Never substitute an old Navasan/sample quote when Nobitex mode is on.
        if(config('nobitex.enabled'))$rates->where('provider','nobitex_usdt_proxy')->where('symbol','cny');
        $rate=$rates->orderByDesc('quoted_at')->orderByDesc('id')->when($lock,fn($q)=>$q->lockForUpdate())->first();
        if(!$rate || $rate->rate_rial<1 || $rate->rate_rial>100000000 || $rate->quoted_at->lt(now()->subMinutes($settings['max_rate_age_minutes'])) || $rate->quoted_at->gt(now()->addMinute()))$this->fail('نرخ یوان موجود نیست یا قدیمی/نامعتبر است؛ ابتدا نرخ را به‌روز کنید.');
        if(!in_array($rate->provider,['sample','navasan','nobitex_usdt_proxy'],true) || ($rate->provider==='sample' && (!config('cny_pricing.allow_sample') || config('cny_pricing.production_mode') || !app()->environment(['local','testing']) || config('navasan.enabled') || config('nobitex.enabled'))))$this->fail('نرخ نمونه برای این محیط مجاز نیست.');
        if($rate->provider==='nobitex_usdt_proxy' && !config('nobitex.enabled'))$this->fail('منبع نرخ نوبیتکس غیرفعال است.');
        if($expectedId!==null && $expectedId!==$rate->id)$this->fail('نرخ یوان پس از بازشدن فرم تغییر کرده است؛ صفحه را تازه کنید و قیمت را دوباره تأیید کنید.');
        return $rate;
    }

    public function previewRate(): ?array
    {
        try{$rate=$this->currentRate();return ['id'=>$rate->id,'rate_rial'=>$rate->rate_rial,'quoted_at'=>$rate->quoted_at->toIso8601String(),'fetched_at'=>$rate->fetched_at?->toIso8601String(),'sample'=>$rate->provider==='sample','estimated'=>$rate->provider==='nobitex_usdt_proxy'];}
        catch(ValidationException){return null;}
    }

    public function prepare(array $data,?Purchase $purchase=null): array
    {
        $origin=$data['purchase_origin']??'domestic';
        if($purchase && $origin!==($purchase->purchase_origin??'domestic'))$this->fail('مبنای سند خرید پس از ثبت قابل تغییر نیست.');
        if($origin!=='china')return $data;
        $calculator=app(CnyPriceCalculator::class); $settingsService=app(CnyPricingSettings::class);
        $settings=$settingsService->current(); $bases=[];
        if($purchase){
            // Explicit corrections retain the original rate and formula, never the active catalog.
            $storedItems=$purchase->items()->get();
            $stored=$storedItems->keyBy('id');
            $mixedHistoricalProducts=$storedItems->groupBy('product_id')->filter(function($items){
                return $items->map(fn($item)=>(string)(int)$item->buy_cny_units.'|'.(string)$item->cny_policy)->unique()->count()>1;
            })->keys()->mapWithKeys(fn($id)=>[(int)$id=>true])->all();
            $rate=CnyExchangeRate::find($purchase->cny_rate_id);
            foreach($data['items'] as &$row){
                $item=$stored->get($row['id']??0);
                if(!$item || (int)$item->product_id!==(int)$row['product_id'] || (!$rate && empty($mixedHistoricalProducts[(int)$row['product_id']])))$this->fail('مبنای تاریخی سند در دسترس نیست؛ برای خرید جدید سند جدید ثبت کنید.');
                $margin=$calculator->marginFromPolicy($item->cny_policy); $formula=$calculator->formulaFromPolicy($item->cny_policy);
                // Omission preserves a historical snapshot; explicit null/empty input is invalid.
                try {
                    $units=array_key_exists('buy_cny',$row)
                        ? $calculator->units((string)$row['buy_cny'])
                        : (int)$item->buy_cny_units;
                } catch(InvalidArgumentException $e){$this->fail($e->getMessage());}
                if(!empty($mixedHistoricalProducts[(int)$item->product_id])){
                    // A product-level purchase editor cannot represent multiple historical CNY bases.
                    // Keep each variant's own stored values and reject any attempted group-level rewrite.
                    if($units!==(int)$item->buy_cny_units){
                        $this->fail('تنوع‌های این کالا مبنای یوآنی متفاوتی در سند تاریخی دارند؛ اصلاح گروهی مبنا مجاز نیست.');
                    }
                    try {
                        if(array_key_exists('cny_margin',$row) && ($margin===null
                            || $calculator->marginBasisPoints((string)$row['cny_margin'])!==$calculator->marginBasisPoints($margin))){
                            $this->fail('تنوع‌های این کالا درصد سود تاریخی متفاوتی دارند؛ اصلاح گروهی سود مجاز نیست.');
                        }
                    } catch(InvalidArgumentException $e){$this->fail($e->getMessage());}
                    $row['buy_cny_units']=(int)$item->buy_cny_units;
                    $row['cny_policy']=$item->cny_policy;
                    $row['buy_price']=(int)$item->buy_price;
                    $row['sell_price']=(int)$item->sell_price;
                    $row['product_buy_price']=$row['buy_price'];
                    $row['product_sell_price']=$row['sell_price'];
                    continue;
                }
                try {
                    $entered=array_key_exists('cny_margin',$row)?(string)$row['cny_margin']:$margin;
                    if ($margin===null || $formula===null) {
                        if ($units!==(int)$item->buy_cny_units || trim((string)$entered)!=='') $this->fail('سیاست تاریخی نامعتبر است؛ اصلاح قیمت نیازمند بررسی داده تاریخی است.');
                        $quote=null;
                    } else {
                        $quote=$calculator->calculate($calculator->amount($units),$rate->rate_rial,(string)$entered,$formula);
                    }
                } catch(InvalidArgumentException $e){$this->fail($e->getMessage());}
                $edited=$quote && ($units!==(int)$item->buy_cny_units || (float)$calculator->marginFromPolicy($quote['policy'])!==(float)$margin);
                if($edited && ($quote['sell_rial']<1 || empty($data['sale_price_change_confirmed']) || trim($data['sale_price_change_reason']??'')===''))$this->fail('اصلاح مبنای سند یوانی نیازمند قیمت معتبر، تأیید و دلیل است.');
                if($edited) abort_unless(PermissionCatalog::userHasPermission(auth()->user(),'products.price_changes.apply'),403);
                $row['buy_cny_units']=$edited?$units:(int)$item->buy_cny_units;
                $row['cny_policy']=$edited?$quote['policy']:$item->cny_policy;
                $row['buy_price']=$edited?$quote['buy_rial']:(int)$item->buy_price;
                $row['sell_price']=$edited?$quote['sell_rial']:(int)$item->sell_price;
                $row['product_buy_price']=$row['buy_price'];$row['product_sell_price']=$row['sell_price'];
                $this->assertUniformBasis($bases,$row);
            }
            unset($row);$data['cny_rate_id']=$purchase->cny_rate_id;return $data;
        }
        if(empty($data['cny_rate_id']))$this->fail('نرخ نمایش‌داده‌شده باید همراه سند ارسال شود.');
        if ((int)($data['cny_settings_version']??0)!==$settings['version']) $this->fail('تنظیمات قیمت‌گذاری تغییر کرده است؛ صفحه را تازه کنید.');
        $data['cny_settings_version']=$settings['version'];
        $rate=$this->currentRate((int)$data['cny_rate_id'],$settings);
        foreach($data['items'] as &$row){
            try{$quote=$calculator->calculate((string)($row['buy_cny']??''),$rate->rate_rial,(string)($row['cny_margin']??''),$settingsService->formula($settings));}
            catch(InvalidArgumentException $e){$this->fail($e->getMessage());}
            if($quote['sell_rial']<1)$this->fail('قیمت محاسبه‌شده پس از گردکردن باید بیشتر از صفر باشد.');
            $row['buy_cny_units']=$quote['buy_cny_units'];$row['cny_policy']=$quote['policy'];
            $this->assertUniformBasis($bases,$row);
            $row['buy_price']=$quote['buy_rial'];$row['sell_price']=$quote['sell_rial'];
            $row['product_buy_price']=$row['buy_price'];$row['product_sell_price']=$row['sell_price'];
        }
        unset($row);return $data;
    }

    private function assertUniformBasis(array &$bases,array $row): void
    {
        $id=(int)$row['product_id']; $basis=[$row['buy_cny_units'],$row['cny_policy']];
        if(isset($bases[$id]) && $bases[$id]!==$basis)$this->fail('مبنای یوانی و درصد سود تمام تنوع‌های یک کالا باید یکسان باشد.');
        $bases[$id]=$basis;
    }

    /** Inside the purchase transaction; the parent lock serializes all catalog price writes. */
    public function activate(array $data,User $actor): void
    {
        if(($data['purchase_origin']??'domestic')!=='china')return;
        abort_unless(PermissionCatalog::userHasPermission($actor,'products.price_changes.apply'),403,'مجوز فعال‌کردن قیمت‌گذاری یوانی را ندارید.');
        if(empty($data['sale_price_change_confirmed']) || trim($data['sale_price_change_reason']??'')==='')$this->fail('فعال‌کردن قیمت‌گذاری خودکار یوانی نیازمند تأیید قیمت و ثبت دلیل است.');
        $settingsService=app(CnyPricingSettings::class);
        // Lock catalog parents in ID order first, then the active settings/rate (same order as the worker).
        $groups=collect($data['items'])->groupBy('product_id')->sortKeys();
        $products=Product::whereIn('id',$groups->keys())->orderBy('id')->lockForUpdate()->get()->keyBy('id');
        $settings=$settingsService->current(true);
        if ((int)($data['cny_settings_version']??0)!==$settings['version']) $this->fail('تنظیمات قیمت‌گذاری تغییر کرده است؛ صفحه را تازه کنید.');
        $rate=$this->currentRate((int)$data['cny_rate_id'],$settings,true);
        foreach($groups as $id=>$rows){
            $product=$products->get($id); if (!$product) $this->fail('کالا یافت نشد.');
            $variants=$product->variants()->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            app(UniformPurchasePriceService::class)->assertVersion($product,$variants,$rows,['uniform_product_prices'=>true]);
            foreach($rows as $row){
                $variant=$variants->get((int)$row['variant_id']);
                if(!$variant || !isset($row['expected_current_sell_price']) || (int)$row['expected_current_sell_price']!==(int)$variant->sell_price)$this->fail('قیمت کالا پس از بازشدن فرم تغییر کرده است؛ صفحه را تازه و مجدداً تأیید کنید.');
            }
            $row=$rows->first();
            $quote=['sell_rial'=>(int)$row['sell_price'],'policy'=>$row['cny_policy']];
            $this->writePrice($product,$rate,(int)$row['buy_cny_units'],$quote,'purchase',$actor->id);
            $product->forceFill(['uniform_buy_price'=>(int)$row['buy_price']])->save();
            $product->variants()->update(['buy_price'=>(int)$row['buy_price'],'updated_at'=>now()]);
            ProductCnyPricing::updateOrCreate(['product_id'=>$id],['buy_cny_units'=>$row['buy_cny_units'],'enabled'=>true,'applied_rate_id'=>$rate->id,'approved_by'=>$actor->id,'policy'=>$row['cny_policy'],'formula_version'=>$settings['formula_version']]);
        }
    }

    /** One eligibility and quote path for read-only preview and the locked writer. */
    public function eligibleForReprice(ProductCnyPricing $policy, CnyExchangeRate $rate, ?CnyExchangeRate $previous, ?array $settings=null): bool
    {
        return $this->skipReason($policy,$rate,$previous,$settings??app(CnyPricingSettings::class)->defaults())===null;
    }

    private function skipReason(ProductCnyPricing $policy,CnyExchangeRate $rate,?CnyExchangeRate $previous,array $settings): ?string
    {
        if (!$policy->enabled) return 'paused';
        if (app(CnyPriceCalculator::class)->marginFromPolicy($policy->policy)===null) return 'unknown_policy';
        if (!$previous || $previous->rate_rial<1 || $policy->buy_cny_units<1) return 'missing_basis';
        if ($previous->quoted_at->gt($rate->quoted_at) || ($previous->quoted_at->eq($rate->quoted_at) && $previous->id>$rate->id) || (int)$policy->formula_version>$settings['formula_version']) return 'older_input';
        if ((int)$policy->formula_version<$settings['formula_version']) return null;
        if ((int)$policy->applied_rate_id===(int)$rate->id) return 'already_applied';
        return abs((int)$rate->rate_rial-(int)$previous->rate_rial)>=$settings['threshold_rial']?null:'below_threshold';
    }

    public function quotePolicy(ProductCnyPricing $policy,CnyExchangeRate $rate,array $settings): ?array
    {
        $calculator=app(CnyPriceCalculator::class); $margin=$calculator->marginFromPolicy($policy->policy);
        if ($margin===null) return null;
        try {
            $quote=$calculator->calculate($calculator->amount($policy->buy_cny_units),$rate->rate_rial,$margin,app(CnyPricingSettings::class)->formula($settings));
            return $quote['sell_rial']>0?$quote:null;
        } catch (InvalidArgumentException) { return null; }
    }

    public function previewReprice(int $limit=25,?array $settings=null): array
    {
        $settings??=app(CnyPricingSettings::class)->current(); $rate=$this->currentRate(null,$settings);
        $count=0; $rows=[]; $skipped=[]; $checked=0;
        ProductCnyPricing::query()->where('enabled',true)->with(['product:id,name,price','appliedRate:id,rate_rial,quoted_at'])
            ->orderBy('id')->chunkById(100,function($policies)use($rate,$settings,$limit,&$rows,&$count,&$skipped,&$checked){
                foreach($policies as $policy){
                    $checked++; $reason=$policy->product?$this->skipReason($policy,$rate,$policy->appliedRate,$settings):'missing_product';
                    $quote=$reason===null?$this->quotePolicy($policy,$rate,$settings):null;
                    if (!$quote) { $key=$reason??'invalid_calculation'; $skipped[$key]=($skipped[$key]??0)+1; continue; }
                    $count++; if(count($rows)>=$limit)continue;
                    $old=(int)$policy->product->price; $new=$quote['sell_rial'];
                    $rows[]=['id'=>$policy->product_id,'name'=>$policy->product->name,'old_rial'=>$old,'new_rial'=>$new,'difference_rial'=>$new-$old,'difference_percent'=>$old>0?round(100*($new-$old)/$old,2):null];
                }
            });
        return ['rate_id'=>$rate->id,'settings_version'=>$settings['version'],'count'=>$count,'checked'=>$checked,'skipped'=>$skipped,'samples'=>$rows];
    }

    public function reprice(bool $dryRun=false,?int $expectedRateId=null,?int $actorId=null,?int $expectedSettingsVersion=null): int
    {
        if ($dryRun) { $settings=app(CnyPricingSettings::class)->current(); $this->currentRate($expectedRateId,$settings); return $this->previewReprice(0,$settings)['count']; }
        return app(CnyPricingRunner::class)->manualApply($expectedRateId,$actorId,$expectedSettingsVersion);
    }

    /** Only the runner invokes this method under the common execution lock. */
    public function applyRun(CnyExchangeRate $rate,array $settings,int $runId): array
    {
        $stats=['checked'=>0,'changed'=>0,'skipped'=>[],'skipped_details'=>[]];
        ProductCnyPricing::where('enabled',true)->orderBy('id')->chunkById(100,function($policies)use($rate,$settings,$runId,&$stats){
            foreach($policies as $policy){
                $outcome=DB::transaction(function()use($policy,$rate,$settings,$runId){
                    $product=Product::whereKey($policy->product_id)->lockForUpdate()->first();
                    if(!$product)return 'missing_product';
                    $locked=ProductCnyPricing::whereKey($policy->id)->lockForUpdate()->first();
                    if(!$locked)return 'missing_basis';
                    if (DB::table('cny_pricing_runs')->where('id',$runId)->value('apply_status')!=='running') $this->fail('اجرای قبلی دیگر معتبر نیست.');
                    $active=app(CnyPricingSettings::class)->current(true);
                    if ($active['version']!==$settings['version']) $this->fail('نسخه تنظیمات در طول اجرا تغییر کرده است.');
                    $this->currentRate($rate->id,$settings,true);
                    $previous=CnyExchangeRate::find($locked->applied_rate_id);
                    $reason=$this->skipReason($locked,$rate,$previous,$settings);
                    if($reason!==null)return $reason;
                    $quote=$this->quotePolicy($locked,$rate,$settings);
                    if(!$quote)return 'invalid_calculation';
                    $changed=(int)$product->price!==$quote['sell_rial'] || (int)$product->uniform_sale_price!==$quote['sell_rial']
                        || $product->variants()->where(fn($q)=>$q->whereNull('sell_price')->orWhere('sell_price','!=',$quote['sell_rial']))->exists();
                    if($changed)$this->writePrice($product,$rate,$locked->buy_cny_units,$quote,(int)$locked->formula_version<$settings['formula_version']?'formula':'rate',null,$runId);
                    $locked->update(['applied_rate_id'=>$rate->id,'policy'=>$quote['policy'],'formula_version'=>$settings['formula_version']]);
                    return $changed?'changed':'unchanged_price';
                },3);
                $stats['checked']++;
                if($outcome==='changed')$stats['changed']++; else {
                    $stats['skipped'][$outcome]=($stats['skipped'][$outcome]??0)+1;
                    if (in_array($outcome,['unknown_policy','missing_basis','missing_product','invalid_calculation','older_input'],true)) $stats['skipped_details'][]=['product_id'=>$policy->product_id,'reason'=>$outcome];
                }
                // Persist progress so an interrupted run is never reported as a complete success.
                DB::table('cny_pricing_runs')->where('id',$runId)->update(['checked'=>$stats['checked'],'changed'=>$stats['changed'],'skipped'=>json_encode($stats['skipped']), 'skipped_details'=>json_encode($stats['skipped_details']), 'updated_at'=>now()]);
            }
        });
        return $stats;
    }

    private function writePrice(Product $product,CnyExchangeRate $rate,int $units,array $quote,string $reason,?int $actorId,?int $runId=null): void
    {
        if($quote['sell_rial']<1)$this->fail('قیمت نهایی معتبر نیست.');
        $old=(int)$product->price;
        $revision=['product_id'=>$product->id,'buy_cny_units'=>$units,'rate_id'=>$rate->id,'old_price'=>$old,'new_price'=>$quote['sell_rial'],'policy'=>$quote['policy'],'reason'=>$reason,'approved_by'=>$actorId,'created_at'=>now(),'updated_at'=>now()];
        if(Schema::hasColumn('cny_price_revisions','run_id'))$revision+=['run_id'=>$runId,'site_sync_status'=>'pending'];
        DB::table('cny_price_revisions')->insert($revision);
        $product->forceFill(['uniform_sale_price'=>$quote['sell_rial'],'price'=>$quote['sell_rial']])->save();
        $product->variants()->orderBy('id')->lockForUpdate()->get();
        $product->variants()->where(fn($q)=>$q->whereNull('sell_price')->orWhere('sell_price','!=',$quote['sell_rial']))->update(['sell_price'=>$quote['sell_rial'],'updated_at'=>now()]);
        // The existing product observer already marks changed parent prices. Only add the marker for variant-only changes.
        if($old===$quote['sell_rial'])SiteStockChangeMarker::mark((int)$product->id);
    }

    public function pauseForManualPrice(int $productId): void
    {
        if(Schema::hasTable('product_cny_pricings'))ProductCnyPricing::where('product_id',$productId)->where('enabled',true)->update(['enabled'=>false,'updated_at'=>now()]);
    }
}
