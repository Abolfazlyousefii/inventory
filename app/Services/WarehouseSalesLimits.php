<?php

namespace App\Services;

use App\Services\Sms\Drivers\LogDriver;
use App\Services\Sms\Drivers\MelipayamakDriver;
use App\Services\Sms\SmsManager;
use App\Models\{Category, WarehouseSalesLimitRule};
use App\Support\{ActivityLogger, JalaliDate, ProductFinderSearchNormalizer};
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

/** Saved quota selections, live inventory projections and explicit activation. */
class WarehouseSalesLimits
{
    private function catalog()
    {
        return DB::table('products as p')->leftJoin('product_variants as v','v.product_id','=','p.id')
            ->where('p.is_sellable',true)
            ->where(fn($q)=>$q->whereNull('v.id')->orWhere(fn($v)=>$v->where('v.is_active',true)->where('v.sales_enabled',true)))
            ->where(fn($q)=>$q->where('p.is_bundle',false)->orWhereNull('p.is_bundle')->orWhereNull('p.bundle_stock_mode')->orWhere('p.bundle_stock_mode','!=','automatic'));
    }

    public function lookup(
        string $level, string $q, ?int $category, int $page,
        bool $stockOnly = false, bool $all = false, ?int $productId = null,
        bool $chooser = false, bool $withVariants = false,
    ): array {
        $query = $this->catalog();
        if ($productId !== null) $query->where('p.id', $productId);
        if ($level === 'variant' || $withVariants) $query->whereNotNull('v.id');
        if ($stockOnly || ($chooser && $level === 'variant')) {
            $central = DB::table('warehouses')->where('type', 'central')->get(['id', 'is_active']);
            if ($central->count() !== 1 || !$central->first()->is_active) {
                throw ValidationException::withMessages(['stock_only'=>'انبار مرکزی فعال و یکتا برای نمایش موجودی لازم است.']);
            }
            // Separate indexed lookups avoid rescanning all unassigned stock rows
            // for every variant. A product's own stock never counts as variant stock.
            $stock = DB::table('warehouse_stocks as ws')->selectRaw('SUM(ws.quantity)')
                ->where('ws.warehouse_id', $central->first()->id)->whereColumn('ws.product_id', 'p.id');
            $variantStock = (clone $stock)->whereColumn('ws.product_variant_id', 'v.id');
            if ($stockOnly) {
                $query->where(function (Builder $available) use ($stock, $variantStock, $level, $withVariants) {
                    $available->where($variantStock, '>', 0);
                    if ($level === 'product' && !$withVariants) {
                        $available->orWhere(fn (Builder $simple) => $simple->whereNull('v.id')
                            ->where($stock->whereNull('ws.product_variant_id'), '>', 0));
                    }
                });
            }
        }
        if($category)$query->whereIntegerInRaw('p.category_id',Category::selfAndDescendantIds($category));
        $q=ProductFinderSearchNormalizer::normalize($q);
        // A variant code may find the product. Count all variants available when
        // opening that product, even when only one matched the product search.
        $matches = $chooser && $level === 'product' && $q !== '' ? clone $query : $query;
        if($q!=='') foreach(explode(' ',$q) as $word){
            $matches->where(function($match)use($word){
                // Literal searches keep "select all matches" safe for codes containing _ or %.
                foreach (ProductFinderSearchNormalizer::databaseVariants($word) ?: [$word] as $term) {
                    $pattern = '%'.strtr($term, ['!'=>'!!', '_'=>'!_', '%'=>'!%']).'%';
                    foreach (['p.name','p.code','p.sku','v.variant_name','v.variant_code'] as $field) {
                        $match->orWhereRaw("$field LIKE ? ESCAPE '!'", [$pattern]);
                    }
                }
            });
        }
        if ($matches !== $query) {
            // Materialize each matching product once. A correlated IN can rescan
            // every eligible variant for each row when stock filtering is enabled.
            $query->joinSub($matches->select('p.id')->distinct(), 'matched_products',
                'matched_products.id', '=', 'p.id');
        }
        if ($level === 'variant') {
            $query->select('v.id','p.name','v.variant_name','v.variant_code','p.code','p.sku')
                ->orderBy('p.name')->orderBy('v.id');
            if ($chooser) $query->selectSub($variantStock, 'stock');
        } else {
            $query->select('p.id','p.name','p.code','p.sku')->groupBy('p.id','p.name','p.code','p.sku')
                ->orderBy('p.name')->orderBy('p.id');
            if ($chooser) $query->selectRaw('COUNT(v.id) AS variant_count');
        }
        $format = fn ($row) => $this->catalogLabel($level, $row, $chooser);
        if ($all) {
            $rows = $query->limit(10001)->get();
            if ($rows->count() > 10000) {
                throw ValidationException::withMessages(['all' => 'نتایج بیش از ۱۰٬۰۰۰ مورد است. جستجو یا فیلتر دسته را محدودتر کنید.']);
            }
            return ['data'=>$rows->map($format),
                'has_more'=>false, 'page'=>1, 'total'=>$rows->count()];
        }
        $result=$query->paginate(25,['*'],'page',$page);
        return ['data'=>$result->getCollection()->map($format)->values(),
            'has_more'=>$result->hasMorePages(),'page'=>$result->currentPage(),'total'=>$result->total()];
    }

    private function catalogLabel(string $level, object $row, bool $chooser = false): array
    {
        $name = $label = $row->name;
        if ($level === 'variant') {
            $name = trim($name);
            $label = trim((string) $row->variant_name) ?: 'بدون نام تنوع';
            // Some variants already include the product title. Only strip a whole prefix.
            if ($name !== '' && str_starts_with($label, $name)) {
                $label = preg_replace('/^'.preg_quote($name, '/').'\s+(?:[·–—-]\s+)?(?=\S)/u', '', $label, 1);
            }
            if ($label !== $name) $name .= ' · '.$label;
        }
        $code = ($row->variant_code ?? null) ?: ($row->sku ?: $row->code);
        $item = ['id'=>(int) $row->id, 'name'=>$name.($code ? ' · '.$code : '')];
        if ($chooser) {
            $item += ['label'=>$label, 'code'=>(string) $code];
            if ($level === 'variant') $item['stock'] = max(0, (int) $row->stock);
            else $item['variant_count'] = (int) $row->variant_count;
        }
        return $item;
    }

    private function catalogRow(object $r): array
    {
        return ['key'=>$r->product_id.':'.($r->variant_id??0),'product_id'=>(int)$r->product_id,'variant_id'=>$r->variant_id?(int)$r->variant_id:null,
            'product'=>$r->product,'variant'=>$r->variant_name?:'بدون تنوع','code'=>(string)($r->variant_code?:$r->sku?:$r->code)];
    }

    /** Weekly membership is dynamic. Capture catalogue and central stock in a single read. */
    public function weeklyRows(?array $variantIds = null): array
    {
        $central = DB::table('warehouses')->where('type', 'central')->get(['id', 'name', 'is_active']);
        $warehouse = $central->count() === 1 && $central->first()->is_active ? $central->first() : null;
        $stock = DB::table('warehouse_stocks')->where('warehouse_id', $warehouse?->id)
            ->whereNotNull('product_variant_id');
        if ($variantIds !== null) $stock->whereIntegerInRaw('product_variant_id', $variantIds);
        $stock->groupBy('product_id', 'product_variant_id')->selectRaw('product_id, product_variant_id, SUM(quantity) as quantity');
        $query = $this->catalog()->whereNotNull('v.id')->leftJoinSub($stock, 'ws', function ($join) {
            $join->on('ws.product_id', '=', 'p.id')->on('ws.product_variant_id', '=', 'v.id');
        });
        if ($variantIds !== null) $query->whereIntegerInRaw('v.id', $variantIds);
        $records = $query->orderBy('p.id')->orderBy('v.id')->get(['p.id as product_id','p.name as product','v.id as variant_id','v.variant_name','v.variant_code','p.code','p.sku','ws.quantity']);
        return ['warehouse_id' => $warehouse ? (int) $warehouse->id : null, 'warehouse' => $warehouse?->name,
            'rows' => $records->map(fn ($r) => $this->catalogRow($r) + ['stock' => max(0, (int) $r->quantity)])->all()];
    }

    public function preview(array $s): array
    {
        if (WeeklySalesQuotaPeriod::isWeekly($s)) {
            $catalogue = $this->weeklyRows();
            if (!$catalogue['warehouse_id']) {
                throw ValidationException::withMessages(['stock' => 'یک انبار مرکزی فعال و یکتا برای محاسبه موجودی لازم است.']);
            }
            $rows = $catalogue['rows'];
            foreach ($rows as &$row) {
                $exempt = WeeklySalesQuotaPeriod::lowStockExempt($row['stock']);
                if ($exempt) $row['low_stock_exempt'] = true;
                $row['limit'] = $exempt ? $row['stock'] : WeeklySalesQuotaPeriod::cap($row['stock']);
                $row['absolute_limit'] = $exempt ? $row['stock'] : WeeklySalesQuotaPeriod::cap($row['stock'], true);
                $row['remaining'] = $row['limit'];
            }
            unset($row);
            $captured = now();
            $limit = array_sum(array_column($rows, 'limit'));
            return ['enforced' => false, 'target_name' => 'تمام تنوع‌های قابل فروش انبار مرکزی', 'targets' => [],
                'warehouse' => $catalogue['warehouse'], 'captured_at' => $captured->toIso8601String(), 'captured_label' => JalaliDate::dateTime($captured),
                'rows' => $rows, 'count' => count($rows), 'zero_count' => count(array_filter($rows, fn ($row) => $row['stock'] === 0)),
                'stock' => array_sum(array_column($rows, 'stock')), 'limit' => $limit, 'remaining' => $limit, 'conflicts' => 0, 'spent' => null];
        }
        $query = $this->catalog();
        $targets = $this->selectTargets($query, $s);
        $name = $targets[0]['name'];
        if (count($targets) > 1) $name .= ' و '.(count($targets) - 1).' مورد دیگر';
        $records=$query->select('p.id as product_id','p.name as product','v.id as variant_id','v.variant_name','v.variant_code','p.code','p.sku')
            ->orderBy('p.name')->orderBy('p.id')->orderBy('v.id')->limit(10001)->get();
        if($records->count()>10000)throw ValidationException::withMessages(['target_id'=>'محدوده بیش از ۱۰٬۰۰۰ تنوع دارد؛ دسته کوچک‌تری انتخاب کنید.']);
        if (count($targets) > 1 && in_array($s['level'], ['product', 'variant'], true)
            && $records->keyBy($s['level'].'_id')->count() !== count($targets)) {
            throw ValidationException::withMessages(['target_ids' => 'برخی کالاها یا تنوع‌های انتخاب‌شده دیگر قابل فروش نیستند. انتخاب را به‌روز کنید.']);
        }
        $rows=$records->map(fn($r)=>$this->catalogRow($r))->all();
        return $this->projectStock($s, [
            'enforced'=>false, 'target_name'=>$name, 'targets'=>$targets, 'rows'=>$rows,
        ], lock: false, preview: true);
    }

    /**
     * Recalculate only the saved selection, or the matching subset for independent limits.
     * Finance releases the draft hold first. A read-only check can add back this draft's current central holds.
     */
    public function withCurrentStock(array $settings, array $snapshot, bool $lock = false, array $ownHolds = []): array
    {
        return $this->projectStock($settings, $snapshot, $lock, preview: false, ownHolds: $ownHolds);
    }

    private function projectStock(array $settings, array $snapshot, bool $lock, bool $preview, array $ownHolds = []): array
    {
        // WarehouseStockService helpers can create a warehouse or release holds on a read.
        $central = DB::table('warehouses')->where('type', 'central')->get(['id', 'name', 'is_active']);
        if ($central->count() !== 1 || !$central->first()->is_active) {
            throw ValidationException::withMessages(['stock'=>'یک انبار مرکزی فعال و یکتا برای محاسبه موجودی لازم است.']);
        }
        $warehouse = $central->first();
        $rows = array_values($snapshot['rows']);
        $quantities = $this->stockByKey((int) $warehouse->id, $rows, $lock);
        $stock = 0;
        foreach ($rows as &$row) {
            $row['stock'] = max(0, ($quantities[$row['key']] ?? 0) + ($ownHolds[$row['key']] ?? 0));
            $stock += $row['stock'];
            unset($row['spent']);
        }
        unset($row);

        // Preview shows currently sellable units. At issue time, spending against
        // a fixed quota must not also reduce that quota via the on-hand balance.
        $fixedQuota = !$preview && $settings['mode'] === 'count';
        $shared = $settings['allocation'] === 'shared';
        $limit = $shared && $rows ? ($fixedQuota ? $settings['fixed'] : $this->ceiling($settings, $stock)) : 0;
        $minimum = $settings['minimum'];
        $conflicts = (int) ($shared && $rows && ($fixedQuota || $stock > 0) && $minimum > $limit);
        foreach ($rows as &$row) {
            $row['limit'] = $fixedQuota ? $settings['fixed']
                : ($shared ? min($row['stock'], $limit) : $this->ceiling($settings, $row['stock']));
            $row['remaining'] = $row['limit'];
            if (!$shared) {
                $limit += $row['limit'];
                if (($fixedQuota || $row['stock'] > 0) && $minimum > $row['limit']) $conflicts++;
            }
        }
        unset($row);
        $captured = now();
        return array_replace($snapshot, [
            'warehouse'=>$warehouse->name, 'captured_at'=>$captured->toIso8601String(), 'captured_label'=>JalaliDate::dateTime($captured),
            'rows'=>$rows, 'count'=>count($rows), 'stock'=>$stock, 'limit'=>$limit,
            'conflicts'=>$conflicts, 'remaining'=>$limit, 'spent'=>null,
        ]);
    }

    private function stockByKey(int $warehouseId, array $rows, bool $lock): array
    {
        if (!$rows) return [];
        $products = $variants = $simple = [];
        foreach ($rows as $row) {
            $products[$row['product_id']] = true;
            if ($row['variant_id'] ?? null) $variants[] = (int) $row['variant_id'];
            else $simple[] = (int) $row['product_id'];
        }
        $query = DB::table('warehouse_stocks')->where('warehouse_id', $warehouseId)
            ->whereIntegerInRaw('product_id', array_keys($products))
            ->where(function (Builder $q) use ($variants, $simple) {
                if ($variants) $q->whereIntegerInRaw('product_variant_id', $variants);
                if ($simple) {
                    $q->orWhere(fn (Builder $q) => $q->whereNull('product_variant_id')->whereIntegerInRaw('product_id', $simple));
                }
            })
            ->select('product_id', 'product_variant_id', 'quantity')
            ->orderBy('product_id')->orderBy('product_variant_id')->orderBy('id');
        // Lock the physical records directly for an InnoDB current read, then sum
        // duplicate legacy null-variant records without including a parent aggregate.
        if ($lock) $query->lockForUpdate();
        $quantities = [];
        foreach ($query->cursor() as $item) {
            $key = $item->product_id.':'.($item->product_variant_id ?? 0);
            $quantities[$key] = ($quantities[$key] ?? 0) + (int) $item->quantity;
        }
        return $quantities;
    }

    public function ceiling(array $s,int $stock): int
    {
        $stock=max(0,$stock);
        $cap=$s['mode']==='count'?$s['fixed']:intdiv($stock*$s['percent_bps'],10000);
        if($s['mode']==='hybrid')$cap=min($cap,$s['fixed']);
        return min($stock,$cap);
    }

    /** Restrict one physical catalogue query to the union of the chosen targets. */
    private function selectTargets(Builder $query, array $settings): array
    {
        $level = $settings['level'];
        $ids = $settings['target_ids'] ?? [$settings['target_id']];
        if (in_array($level, ['main','sub'], true)) {
            $categories = DB::table('categories')->get(['id','parent_id','name'])->keyBy('id');
            $children = $categories->groupBy('parent_id');
            $targets = [];
            foreach ($ids as $id) {
                $category = $categories->get($id);
                if (!$category || ($level === 'sub') !== (bool) $category->parent_id) {
                    throw ValidationException::withMessages(['target_id'=>'دسته معتبر و متناسب با سطح قانون انتخاب کنید.']);
                }
                $targets[] = ['id'=>(int) $id, 'name'=>$category->name];
            }
            // Read the tree once, even when parents and their descendants overlap.
            $seen = [];
            while ($ids !== []) {
                $id = array_pop($ids);
                if (isset($seen[$id])) continue;
                $seen[$id] = true;
                foreach ($children->get($id, []) as $child) $ids[] = (int) $child->id;
            }
            $query->whereIntegerInRaw('p.category_id', array_keys($seen));
            return $targets;
        }
        $query->whereIntegerInRaw($level === 'product' ? 'p.id' : 'v.id', $ids);
        $rows = $level === 'product'
            ? DB::table('products')->whereIntegerInRaw('id', $ids)->get(['id','name','code','sku'])
            : DB::table('product_variants as v')->join('products as p','p.id','=','v.product_id')
                ->whereIntegerInRaw('v.id', $ids)->get(['v.id','p.name','v.variant_name','v.variant_code','p.code','p.sku']);
        if ($rows->count() !== count($ids)) {
            throw ValidationException::withMessages(['target_id'=>'کالا یا تنوع انتخاب‌شده وجود ندارد.']);
        }
        $byId = $rows->keyBy('id');
        return array_map(fn ($id) => $this->catalogLabel($level, $byId[$id]), $ids);
    }

    public function save(array $settings,string $key,int $actor,?WarehouseSalesLimitRule $rule=null,?int $version=null): WarehouseSalesLimitRule
    {
        return DB::transaction(function()use($settings,$key,$actor,$rule,$version){
            if (!$rule) {
                // Match the existing reservation lock order: actor before rules.
                DB::table('users')->where('id',$actor)->lockForUpdate()->first();
            }
            $weekly = WeeklySalesQuotaPeriod::isWeekly($settings);
            if ($weekly || ($rule && WeeklySalesQuotaPeriod::isWeekly($rule->settings))) {
                $lockedRules = WarehouseSalesLimitRule::query()->orderBy('id')->lockForUpdate()->get(['id', 'settings', 'request_key']);
                if ($rule) {
                    $current = $lockedRules->firstWhere('id', $rule->id);
                    abort_unless($current && WeeklySalesQuotaPeriod::isWeekly($current->settings) === $weekly, 422, 'نوع قانون عمومی را تغییر ندهید؛ قانون مستقلی تنظیم کنید.');
                } else {
                    $existingWeekly = $lockedRules->first(fn ($r) => WeeklySalesQuotaPeriod::isWeekly($r->settings) && $r->request_key !== $key);
                    abort_if($existingWeekly, 409, 'یک قانون عمومی هفتگی وجود دارد؛ همان قانون را ویرایش یا از بایگانی بازگردانید.');
                }
            }
            if ($rule) {
                $rule = $this->lockRule($rule, $version, replacingWeeklySnapshot: $weekly);
                abort_if($rule->archived_at, 409, 'قانون بایگانی شده است. ابتدا آن را بازگردانید.');
                abort_if(!empty($rule->enabled_at), 409, 'برای تغییر قانون ابتدا آن را غیرفعال کنید.');
                if ($weekly && isset($rule->settings['weekly_starts_at'])) {
                    $previous = $rule->settings;
                    $mode = $previous['start_mode'] ?? 'next_week';
                    if ($mode === 'next_week' && ($settings['start_mode'] ?? null) === 'now') {
                        if (WeeklySalesQuotaPeriod::hasStarted($previous) || !WeeklySalesQuotaPeriod::available()
                            || DB::table('warehouse_sales_limit_periods')->where('rule_id', $rule->id)->lockForUpdate()->first(['id'])) {
                            throw ValidationException::withMessages(['start_mode' => 'تغییر زمان شروع فقط پیش از آغاز اولین دورهٔ هفتگی ممکن است.']);
                        }
                        // Capture time and stock together on explicit activation, never on draft save.
                        unset($settings['weekly_starts_at']);
                    } else {
                        $settings['weekly_starts_at'] = $previous['weekly_starts_at'];
                        $settings['start_mode'] = $mode;
                    }
                }
            } else {
                $existing=WarehouseSalesLimitRule::where('request_key',$key)->first();
                // Native JSON columns may reorder object keys, but list order still matters.
                if($existing){abort_unless((int)$existing->created_by===$actor&&$existing->settings==$settings&&!$existing->archived_at,409,'شناسه درخواست قبلاً استفاده شده است.');return $existing;}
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
            $rule->fill(['target_name'=>mb_substr($snapshot['target_name'],0,255),'settings'=>$settings,'snapshot'=>$snapshot,'updated_by'=>$actor,'version'=>$rule->version+1]);
            unset($snapshot);
            $rule->save();
            $this->revision($rule,$actor,$action);return $rule;
        },3);
    }

    public function archive(WarehouseSalesLimitRule $rule,int $actor,int $version,bool $archive): WarehouseSalesLimitRule
    {
        return DB::transaction(function()use($rule,$actor,$version,$archive){
            $rule = $this->lockRule($rule, $version);
            abort_if((bool) $rule->archived_at === $archive, 409, 'وضعیت بایگانی تغییر نکرد. فهرست را تازه‌سازی کنید.');
            if (!empty($rule->enabled_at)) $rule->enabled_at = null;
            $rule->fill(['archived_at'=>$archive?now():null,'updated_by'=>$actor,'version'=>$rule->version+1])->save();
            $this->revision($rule,$actor,$archive?'archived':'restored');return $rule;
        });
    }

    private function lockRule(WarehouseSalesLimitRule $rule, ?int $version, bool $replacingWeeklySnapshot = false): WarehouseSalesLimitRule
    {
        // A weekly edit rebuilds every row. Avoid decoding both large snapshots for Eloquent's dirty check.
        $columns = $replacingWeeklySnapshot
            ? ['id', 'request_key', 'target_name', 'settings', 'version', 'created_by', 'updated_by', 'archived_at', 'enabled_at', 'created_at', 'updated_at']
            : ['*'];
        $locked = WarehouseSalesLimitRule::whereKey($rule->id)->lockForUpdate()->firstOrFail($columns);
        abort_unless($locked->version === $version, 409, 'نسخهٔ قانون تغییر کرده است. فهرست را تازه‌سازی کنید.');
        return $locked;
    }

    /** Validate the fixed approver setup and both notification templates locally. Never send on activation. */
    private function checkProductionOverrides(): void
    {
        if (!app(SalesQuotaAccess::class)->usesAllSellersScope()) {
            throw ValidationException::withMessages(['enabled' => 'شناسه و شماره همراه مدیر تأییدکننده همه فروشندگان را در تنظیمات ثبت کنید.']);
        }
        if (!Schema::hasColumns('warehouse_sales_limit_approvals', ['version', 'preinvoice_uuid', 'document_snapshot', 'system_approved_at', 'manager_delegate_id', 'executive_id'])
            || !Schema::hasColumn('warehouse_sales_quota_outbox', 'status')) {
            throw ValidationException::withMessages(['enabled' => 'ابتدا ساختار درخواست‌های افزایش سقف فروش و صف پیامک را به‌روز کنید.']);
        }
        try {
            $driver = app(SmsManager::class)->driver();
        } catch (\InvalidArgumentException) {
            throw ValidationException::withMessages(['enabled' => 'تنظیمات سرویس پیامک اطلاع‌رسانی را بررسی کنید.']);
        }
        if ($driver instanceof LogDriver || ($driver instanceof MelipayamakDriver
            && blank(config('services.melipayamak.token'))
            && (blank(config('services.melipayamak.username')) || blank(config('services.melipayamak.password'))))) {
            throw ValidationException::withMessages(['enabled' => 'اتصال سرویس پیامک اطلاع‌رسانی را بررسی کنید.']);
        }

        // Keep notification patterns distinct from login and any previously configured code templates.
        $seen = [];
        foreach (['services.melipayamak.body_id', 'sales-approval.sms_pattern', 'sales-quota.otp_pattern'] as $key) {
            $seen[(int) config($key)] = true;
        }
        foreach (['request_pattern' => 'درخواست', 'result_pattern' => 'نتیجه'] as $key => $label) {
            $id = trim((string) config('sales-quota.'.$key));
            if (!ctype_digit($id) || (int) $id <= 0 || (string) (int) $id !== ltrim($id, '0')) {
                throw ValidationException::withMessages(['enabled' => "شناسه عددی الگوی پیامک {$label} را بررسی کنید."]);
            }
            if (isset($seen[(int) $id])) {
                throw ValidationException::withMessages(['enabled' => 'الگوهای اطلاع‌رسانی درخواست و نتیجه باید شناسه‌های مجزا داشته باشند.']);
            }
            $seen[(int) $id] = true;
        }
    }

    private function assertWeeklyActivationAllowed(array $settings): void
    {
        if (app()->environment('production') && config('sales-quota.allow_production_activation') !== true) {
            throw ValidationException::withMessages(['enabled' => 'فعال‌سازی سهمیه هفتگی در تولید هنوز مجاز نیست. پس از تأیید مدیریت، مجوز فعال‌سازی را در تنظیمات سرور روشن کنید.']);
        }
        $overrideEnabled = (bool) ($settings['override_enabled'] ?? false);
        if ($overrideEnabled && !app(SalesQuotaAccess::class)->assignedApprover($settings)) {
            throw ValidationException::withMessages(['enabled' => 'برای فعال‌سازی درخواست استثنا، مدیر دارای دسترسی مشاهده فعالیت فروش، مجوز مستقیم تأیید سهمیه و شماره همراه معتبر را انتخاب کنید؛ یا درخواست استثنا را غیرفعال کنید.']);
        }
        if (app()->environment('production') && $overrideEnabled) {
            $this->checkProductionOverrides();
        }
    }

    public function changeWeeklyExceptions(WarehouseSalesLimitRule $rule, int $actor, int $version,
        bool $enable, ?int $approverId): WarehouseSalesLimitRule
    {
        return DB::transaction(function () use ($rule, $actor, $version, $enable, $approverId) {
            $locked = $this->lockRule($rule, $version);
            $settings = $locked->settings;
            abort_unless(WeeklySalesQuotaPeriod::isWeekly($settings) && $locked->enabled_at && !$locked->archived_at,
                409, 'تغییر وضعیت درخواست استثنا فقط برای قانون هفتگی فعال ممکن است.');
            abort_if((bool) ($settings['override_enabled'] ?? false) === $enable, 409, 'وضعیت استثناها تغییری نکرده است.');

            $settings['override_enabled'] = $enable;
            if ($enable) {
                if ($approverId !== null) $settings[SalesQuotaAccess::APPROVER_SETTING] = $approverId;
                $this->assertWeeklyActivationAllowed($settings);
            }

            // Version and revoke open grants atomically, without restarting the weekly period.
            $locked->fill(['settings' => $settings, 'updated_by' => $actor, 'version' => $version + 1])->save();
            $this->revision($locked, $actor, $enable ? 'exceptions_enabled' : 'exceptions_disabled');
            return $locked;
        }, 3);
    }

    public function changeActivation(WarehouseSalesLimitRule $rule, int $actor, int $version, bool $enable,
        ?string $recoveryWeek = null, string $recoveryReason = ''): WarehouseSalesLimitRule
    {
        if (!Schema::hasColumn($rule->getTable(), 'enabled_at')
            || ($enable && !Schema::hasColumn('preinvoice_orders', 'sales_limit_submitted_at'))) {
            throw ValidationException::withMessages(['enabled' => 'پیش از فعال‌سازی باید ساختار پایگاه داده به‌روز شود.']);
        }
        return DB::transaction(function () use ($rule, $actor, $version, $enable, $recoveryWeek, $recoveryReason) {
            if (WeeklySalesQuotaPeriod::isWeekly($rule->settings)) {
                WarehouseSalesLimitRule::query()->orderBy('id')->lockForUpdate()->get(['id']);
            }
            $locked = $this->lockRule($rule, $version);
            $weekly = WeeklySalesQuotaPeriod::isWeekly($locked->settings);
            abort_if($locked->archived_at, 409, 'قانون بایگانی شده است. ابتدا آن را بازگردانید.');
            abort_if((bool) $locked->enabled_at === $enable, 409, 'وضعیت این قانون تغییری نکرده است.');
            if ($recoveryWeek !== null) {
                abort_unless($weekly && $enable && WeeklySalesQuotaPeriod::hasStarted($locked->settings),
                    409, 'فقط قانون هفتگی متوقف‌شده با زمان شروع قبلی قابل بازیابی و فعال‌سازی است.');
            }
            if ($weekly && $enable) {
                $this->assertWeeklyActivationAllowed($locked->settings);
                if (!WeeklySalesQuotaPeriod::available()) {
                    throw ValidationException::withMessages(['enabled' => 'ابتدا ساختار سهمیه هفتگی را به‌روز کنید.']);
                }
                $other = WarehouseSalesLimitRule::query()->where('id', '!=', $locked->id)->whereNotNull('enabled_at')->whereNull('archived_at')->lockForUpdate()->get(['settings']);
                abort_if($other->contains(fn ($r) => WeeklySalesQuotaPeriod::isWeekly($r->settings)), 409, 'قانون عمومی هفتگی دیگری فعال است.');
                $settings = $locked->settings;
                $settings['weekly_starts_at'] ??= WeeklySalesQuotaPeriod::activationStart($settings);
                $locked->settings = $settings;
            }
            if ($enable) {
                $settings = $locked->settings;
                if (!isset($settings['period'])) {
                    throw ValidationException::withMessages(['period' => 'برای فعال‌سازی قانون قدیمی، دوره و محدوده را بررسی و دوباره ذخیره کنید.']);
                }
                if (isset($settings['date_to']) && $settings['date_to'] < now()->toDateString()) {
                    throw ValidationException::withMessages(['date_to' => 'اعتبار این قانون پایان یافته است. ابتدا بازه را تغییر دهید.']);
                }
            }
            // Preserve the saved selection and audit snapshot. Submission reads live stock.
            $locked->fill(['enabled_at'=>$enable ? now() : null, 'updated_by'=>$actor, 'version'=>$version + 1])->save();
            $this->revision($locked, $actor, $enable ? 'enabled' : 'disabled');
            if ($weekly && $enable) {
                $periods = app(WeeklySalesQuotaPeriod::class);
                $period = $recoveryWeek === null
                    ? $periods->prepare($locked, $this)
                    : $periods->recover($locked, $actor, $locked->version, $recoveryReason, $recoveryWeek);
                if (app()->environment('production') && WeeklySalesQuotaPeriod::hasStarted($locked->settings)
                    && $period?->status !== 'ready') {
                    throw ValidationException::withMessages(['enabled' => 'مبنای موجودی این هفته آماده نیست. قانون فعال نشد. انبار مرکزی و زمان ثبت مبنا را بررسی کنید.']);
                }
            }
            return $locked;
        }, 3);
    }

    public function enforced(WarehouseSalesLimitRule $rule, ?string $today = null): bool
    {
        if (empty($rule->enabled_at) || $rule->archived_at) return false;
        $settings = $rule->settings;
        if (WeeklySalesQuotaPeriod::isWeekly($settings)) return WeeklySalesQuotaPeriod::hasStarted($settings);
        $today ??= now()->toDateString();
        return (!isset($settings['date_from']) || $settings['date_from'] <= $today)
            && (!isset($settings['date_to']) || $settings['date_to'] >= $today);
    }

    private function revision(WarehouseSalesLimitRule $rule,int $actor,string $action): void
    {
        // The rule lock and the revision share this transaction with all dependent state changes.
        if ($action !== 'created' && WeeklySalesQuotaPeriod::isWeekly($rule->settings)) {
            app(SalesQuotaApprovalService::class)->invalidateForRuleRevision($rule);
        }
        DB::table('warehouse_sales_limit_revisions')->insert(['rule_id'=>$rule->id,'version'=>$rule->version,'action'=>$action,
            'settings'=>json_encode($rule->settings,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR),'snapshot'=>json_encode($rule->snapshot,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR),'actor_id'=>$actor,'created_at'=>now()]);
        $description = match ($action) {
            'enabled' => 'قانون سهمیه برای دورهٔ اعتبار فعال شد.',
            'disabled' => 'اجرای قانون سهمیه متوقف شد.',
            'exceptions_enabled' => 'درخواست استثنا برای قانون هفتگی فعال شد.',
            'exceptions_disabled' => 'درخواست استثنا متوقف شد و سهمیه عادی برقرار ماند.',
            'archived' => 'قانون سهمیه بایگانی شد.',
            'restored' => 'قانون سهمیه به‌صورت غیرفعال از بایگانی بازگردانده شد.',
            default => 'پیش‌نویس قانون سهمیه ذخیره شد.',
        };
        ActivityLogger::logForActor($actor,'sales_limit_'.$action,$rule,$description,[
            'version'=>$rule->version, 'settings'=>$rule->settings,
            'enabled'=>!empty($rule->enabled_at), 'enforced'=>$this->enforced($rule),
        ]);
    }

    public function payload(WarehouseSalesLimitRule $r,bool $detail=false): array
    {
        $settings = $r->settings;
        $weekly = WeeklySalesQuotaPeriod::isWeekly($settings);
        if (!$weekly) $settings['target_ids'] ??= [(int) $settings['target_id']];
        $snapshot = $r->snapshot;
        if ($weekly) {
            $periods = app(WeeklySalesQuotaPeriod::class);
            $current = $periods->current($r);
        }
        $snapshot['targets'] ??= $weekly ? [] : [['id'=>(int) $settings['target_id'], 'name'=>$r->target_name]];
        return ['id'=>$r->id,'version'=>$r->version,'target_name'=>$r->target_name,'settings'=>$settings,
            'archived'=>(bool)$r->archived_at, 'enabled'=>!empty($r->enabled_at), 'enforced'=>$this->enforced($r),
            'created_at'=>JalaliDate::dateTime($r->created_at),'updated_at'=>JalaliDate::dateTime($r->updated_at),'basis'=>$snapshot['captured_label'] ?? null,
            'summary'=>array_intersect_key($snapshot,array_flip(['stock','limit','count','conflicts','zero_count'])),...($detail?['snapshot'=>$snapshot]:[]),
            ...($weekly ? ['weekly_period' => $current, 'weekly_recovery_week' => $periods->recoverableWeek($r, $current)] : [])];
    }
}
