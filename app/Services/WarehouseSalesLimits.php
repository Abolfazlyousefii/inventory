<?php

namespace App\Services;

use App\Models\{Category, WarehouseSalesLimitRule};
use App\Support\{ActivityLogger, JalaliDate};
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Planning only: no caller in the sales/reservation lifecycle and no inventory writes. */
class WarehouseSalesLimits
{
    private function catalog()
    {
        return DB::table('products as p')->leftJoin('product_variants as v','v.product_id','=','p.id')
            ->where('p.is_sellable',true)
            ->where(fn($q)=>$q->whereNull('v.id')->orWhere(fn($v)=>$v->where('v.is_active',true)->where('v.sales_enabled',true)))
            ->where(fn($q)=>$q->where('p.is_bundle',false)->orWhereNull('p.is_bundle')->orWhereNull('p.bundle_stock_mode')->orWhere('p.bundle_stock_mode','!=','automatic'));
    }

    public function lookup(string $level,string $q,?int $category,int $page,bool $stockOnly=false): array
    {
        $query=$this->catalog();
        if($stockOnly){
            $central=DB::table('warehouses')->where('type','central')->get(['id','is_active']);
            if($central->count()!==1||!$central->first()->is_active)throw ValidationException::withMessages(['stock_only'=>'انبار مرکزی فعال و یکتا برای فیلتر موجودی لازم است.']);
            $stocks=DB::table('warehouse_stocks')->where('warehouse_id',$central->first()->id)->selectRaw('product_id, COALESCE(product_variant_id,0) variant_id, SUM(quantity) quantity')->groupBy('product_id','product_variant_id');
            $query->joinSub($stocks,'available_stock',fn($j)=>$j->on('available_stock.product_id','=','p.id')->whereRaw('available_stock.variant_id = COALESCE(v.id,0)'))->where('available_stock.quantity','>',0);
        }
        if($category)$query->whereIn('p.category_id',Category::selfAndDescendantIds($category));
        $q=\App\Support\ProductFinderSearchNormalizer::normalize($q);
        if($q!=='') foreach(explode(' ',$q) as $word){
            $query->where(function($match)use($word){
                foreach(\App\Support\ProductFinderSearchNormalizer::databaseVariants($word) as $term){
                    $match->orWhere('p.name','like','%'.$term.'%')->orWhere('p.code','like','%'.$term.'%')->orWhere('p.sku','like','%'.$term.'%')->orWhere('v.variant_name','like','%'.$term.'%')->orWhere('v.variant_code','like','%'.$term.'%');
                }
            });
        }
        if($level==='variant')$query->whereNotNull('v.id')->select('v.id','p.name','v.variant_name')->orderBy('p.name')->orderBy('v.id');
        else $query->select('p.id','p.name')->groupBy('p.id','p.name')->orderBy('p.name')->orderBy('p.id');
        $result=$query->paginate(25,['*'],'page',$page);
        return ['data'=>$result->getCollection()->map(fn($r)=>['id'=>(int)$r->id,'name'=>$r->name.($level==='variant'?' · '.($r->variant_name?:'بدون نام تنوع'):'')])->values(),
            'has_more'=>$result->hasMorePages(),'page'=>$result->currentPage(),'total'=>$result->total()];
    }

    public function preview(array $s): array
    {
        // Avoid WarehouseStockService::available/centralWarehouseId: they can reclaim holds or create a warehouse.
        $central=DB::table('warehouses')->where('type','central')->get(['id','name','is_active']);
        if($central->count()!==1||!$central->first()->is_active)throw ValidationException::withMessages(['stock'=>'یک انبار مرکزی فعال و یکتا برای محاسبه موجودی لازم است.']);
        $name=$this->targetName($s);$query=$this->catalog();
        if(in_array($s['level'],['main','sub'],true))$query->whereIn('p.category_id',Category::selfAndDescendantIds($s['target_id']));
        elseif($s['level']==='product')$query->where('p.id',$s['target_id']);
        else $query->where('v.id',$s['target_id']);
        $stocks=DB::table('warehouse_stocks')->where('warehouse_id',$central->first()->id)
            ->selectRaw('product_id, COALESCE(product_variant_id,0) variant_id, SUM(quantity) quantity')->groupBy('product_id','product_variant_id');
        $records=$query->leftJoinSub($stocks,'w',fn($j)=>$j->on('w.product_id','=','p.id')->whereRaw('w.variant_id = COALESCE(v.id,0)'))
            ->select('p.id as product_id','p.name as product','v.id as variant_id','v.variant_name','v.variant_code','p.code','p.sku')
            ->selectRaw('COALESCE(w.quantity,0) stock')->orderBy('p.name')->orderBy('v.id')->limit(10001)->get();
        if($records->count()>10000)throw ValidationException::withMessages(['target_id'=>'محدوده بیش از ۱۰٬۰۰۰ تنوع دارد؛ دسته کوچک‌تری انتخاب کنید.']);
        $rows=$records->map(fn($r)=>['key'=>$r->product_id.':'.($r->variant_id??0),'product_id'=>(int)$r->product_id,'variant_id'=>$r->variant_id?(int)$r->variant_id:null,
            'product'=>$r->product,'variant'=>$r->variant_name?:'بدون تنوع','code'=>(string)($r->variant_code?:$r->sku?:$r->code),'stock'=>max(0,(int)$r->stock)])->all();
        $stock=array_sum(array_column($rows,'stock'));
        $shared=$s['allocation']==='shared';$sharedLimit=$shared?$this->ceiling($s,$stock):0;
        foreach($rows as &$row){$row['limit']=$shared?min($row['stock'],$sharedLimit):$this->ceiling($s,$row['stock']);$row['remaining']=$row['limit'];}unset($row);
        $limit=$shared?$sharedLimit:array_sum(array_column($rows,'limit'));
        $conflicts=$shared?(int)($stock>0&&$s['minimum']>$limit):count(array_filter($rows,fn($r)=>$r['stock']>0&&$s['minimum']>$r['limit']));
        return ['enforced'=>false,'target_name'=>$name,'captured_at'=>now()->toIso8601String(),'captured_label'=>JalaliDate::dateTime(now()),'warehouse'=>$central->first()->name,
            'rows'=>$rows,'stock'=>$stock,'limit'=>$limit,'remaining'=>$limit,'conflicts'=>$conflicts,'count'=>count($rows),'spent'=>null];
    }

    public function ceiling(array $s,int $stock): int
    {
        $stock=max(0,$stock);
        $cap=$s['mode']==='count'?$s['fixed']:intdiv($stock*$s['percent_bps'],10000);
        if($s['mode']==='hybrid')$cap=min($cap,$s['fixed']);
        return min($stock,$cap);
    }

    private function targetName(array $s): string
    {
        if(in_array($s['level'],['main','sub'],true)){
            $c=Category::find($s['target_id']);
            if(!$c||($s['level']==='main'&&$c->parent_id)||($s['level']==='sub'&&!$c->parent_id))throw ValidationException::withMessages(['target_id'=>'دسته معتبر و متناسب با سطح قانون انتخاب کنید.']);
            return $c->name;
        }
        if($s['level']==='product')$row=DB::table('products')->where('id',$s['target_id'])->first(['name']);
        else $row=DB::table('product_variants as v')->join('products as p','p.id','=','v.product_id')->where('v.id',$s['target_id'])->first(['p.name','v.variant_name']);
        if(!$row)throw ValidationException::withMessages(['target_id'=>'کالا یا تنوع انتخاب‌شده وجود ندارد.']);
        return $row->name.(isset($row->variant_name)?' · '.$row->variant_name:'');
    }

    public function save(array $settings,string $key,int $actor,?WarehouseSalesLimitRule $rule=null,?int $version=null): WarehouseSalesLimitRule
    {
        return DB::transaction(function()use($settings,$key,$actor,$rule,$version){
            if($rule){$rule=WarehouseSalesLimitRule::whereKey($rule->id)->lockForUpdate()->firstOrFail();abort_if($rule->archived_at,409,'قانون بایگانی شده است؛ ابتدا آن را بازگردانید.');abort_unless($rule->version===$version,409,'قانون توسط فرد دیگری تغییر کرده است؛ فهرست را تازه‌سازی کنید.');}
            else{
                // Stable user lock serializes retries with the same request key.
                DB::table('users')->where('id',$actor)->lockForUpdate()->first();
                $existing=WarehouseSalesLimitRule::where('request_key',$key)->first();
                if($existing){abort_unless((int)$existing->created_by===$actor&&$existing->settings===$settings&&!$existing->archived_at,409,'شناسه درخواست قبلاً استفاده شده است.');return $existing;}
            }
            $snapshot=$this->preview($settings);
            if(!$snapshot['count'])throw ValidationException::withMessages(['target_id'=>'در این محدوده کالا یا تنوع فیزیکی قابل فروش وجود ندارد.']);
            if($snapshot['conflicts']){
                $fa=fn($n)=>strtr(number_format($n),['0'=>'۰','1'=>'۱','2'=>'۲','3'=>'۳','4'=>'۴','5'=>'۵','6'=>'۶','7'=>'۷','8'=>'۸','9'=>'۹']);
                $messages=['حداقل سفارش '.$fa($settings['minimum']).' عدد با سقف فروش سازگار نیست؛ قانون ذخیره نشد.'];
                if($settings['allocation']==='shared')$messages[]='موجودی محدوده '.$fa($snapshot['stock']).' عدد است و سقف مشترک فقط '.$fa($snapshot['limit']).' عدد محاسبه شده است.';
                else foreach(array_slice(array_values(array_filter($snapshot['rows'],fn($r)=>$r['stock']>0&&$settings['minimum']>$r['limit'])),0,5) as $row)$messages[]=$row['product'].($row['variant_id']?' · '.$row['variant']:'').'؛ موجودی '.$fa($row['stock']).' عدد، سقف مجاز '.$fa($row['limit']).' عدد.';
                $messages[]='حداقل سفارش را کاهش دهید یا سقف فروش را افزایش دهید؛ اگر حداقل از موجودی بیشتر است، تأمین موجودی لازم است.';
                throw ValidationException::withMessages(['minimum'=>$messages]);
            }
            $action=$rule?'updated':'created';
            $rule??=new WarehouseSalesLimitRule(['request_key'=>$key,'created_by'=>$actor,'version'=>0]);
            $rule->fill(['target_name'=>mb_substr($snapshot['target_name'],0,255),'settings'=>$settings,'snapshot'=>$snapshot,'updated_by'=>$actor,'version'=>$rule->version+1])->save();
            $this->revision($rule,$actor,$action);return $rule;
        },3);
    }

    public function archive(WarehouseSalesLimitRule $rule,int $actor,int $version,bool $archive): WarehouseSalesLimitRule
    {
        return DB::transaction(function()use($rule,$actor,$version,$archive){
            $rule=WarehouseSalesLimitRule::whereKey($rule->id)->lockForUpdate()->firstOrFail();
            abort_unless($rule->version===$version,409,'نسخه قانون تغییر کرده است؛ فهرست را تازه‌سازی کنید.');
            $rule->fill(['archived_at'=>$archive?now():null,'updated_by'=>$actor,'version'=>$rule->version+1])->save();
            $this->revision($rule,$actor,$archive?'archived':'restored');return $rule;
        });
    }

    private function revision(WarehouseSalesLimitRule $rule,int $actor,string $action): void
    {
        DB::table('warehouse_sales_limit_revisions')->insert(['rule_id'=>$rule->id,'version'=>$rule->version,'action'=>$action,
            'settings'=>json_encode($rule->settings,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR),'snapshot'=>json_encode($rule->snapshot,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR),'actor_id'=>$actor,'created_at'=>now()]);
        ActivityLogger::logForActor($actor,'sales_limit_'.$action,$rule,'تغییر قانون سهمیه در حالت پیش‌نمایش؛ بدون اثر بر فروش یا موجودی.',['version'=>$rule->version,'settings'=>$rule->settings,'enforced'=>false]);
    }

    public function payload(WarehouseSalesLimitRule $r,bool $detail=false): array
    {
        return ['id'=>$r->id,'version'=>$r->version,'target_name'=>$r->target_name,'settings'=>$r->settings,'archived'=>(bool)$r->archived_at,'enforced'=>false,
            'created_at'=>JalaliDate::dateTime($r->created_at),'updated_at'=>JalaliDate::dateTime($r->updated_at),'basis'=>$r->snapshot['captured_label'],
            'summary'=>array_intersect_key($r->snapshot,array_flip(['stock','limit','count','conflicts'])),...($detail?['snapshot'=>$r->snapshot]:[])];
    }
}
