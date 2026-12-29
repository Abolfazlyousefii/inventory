<?php

namespace App\Http\Controllers;

use App\Support\ArchivedUsers;
use App\Http\Requests\WarehouseSalesLimitRequest;
use App\Models\WarehouseSalesLimitRule;
use App\Services\WarehouseSalesLimits;
use App\Services\WeeklySalesQuotaPeriod;
use App\Support\JalaliDate;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class WarehouseSalesLimitController extends Controller
{
    public function index()
    {
        return view('warehouse.sales-limits.index',[
            'categories' => DB::table('categories')->orderBy('name')->get(['id','name','parent_id']),
            'quotaApprovers' => app(\App\Services\SalesQuotaAccess::class)->approvers(),
        ]);
    }

    public function lookup(Request $request,WarehouseSalesLimits $service)
    {
        $d = $request->validate([
            'level'=>['required', Rule::in(['product','variant'])],
            'q'=>['nullable','string','max:100'],
            'category_id'=>['nullable','integer','exists:categories,id'],
            'product_id'=>['bail','nullable','prohibited_unless:level,variant','integer','min:1','exists:products,id'],
            'page'=>['nullable','integer','between:1,10000'],
            'stock_only'=>['nullable','boolean'],
            'all'=>['nullable','boolean'],
            'chooser'=>['nullable','boolean'],
            'with_variants'=>['nullable','boolean','prohibited_unless:level,product'],
        ], [
            'product_id.*'=>'برای جستجوی تنوع‌ها، کالای معتبر انتخاب کنید.',
            'with_variants.*'=>'فیلتر کالای دارای تنوع فقط در فهرست کالاها قابل استفاده است.',
            'chooser.*'=>'نوع نمایش فهرست معتبر نیست.',
        ]);
        return response()->json($service->lookup(
            $d['level'], $d['q'] ?? '', isset($d['category_id']) ? (int) $d['category_id'] : null,
            (int) ($d['page'] ?? 1), (bool) ($d['stock_only'] ?? false), (bool) ($d['all'] ?? false),
            isset($d['product_id']) ? (int) $d['product_id'] : null,
            (bool) ($d['chooser'] ?? false), (bool) ($d['with_variants'] ?? false)
        ))->header('Cache-Control', 'private, no-store');
    }

    public function preview(WarehouseSalesLimitRequest $request,WarehouseSalesLimits $service)
    {
        return response()->json($service->preview($request->settings()));
    }

    public function rules(Request $request,WarehouseSalesLimits $service)
    {
        $d=$request->validate(['archive'=>['nullable','boolean'],'page'=>['nullable','integer','between:1,10000']]);
        $query=WarehouseSalesLimitRule::query();($d['archive']??false)?$query->whereNotNull('archived_at'):$query->whereNull('archived_at');
        $rows=$query->orderByDesc('updated_at')->orderByDesc('id')->paginate(20);
        return response()->json(['data'=>$rows->getCollection()->map(fn($r)=>$service->payload($r)),'total'=>$rows->total(),'has_more'=>$rows->hasMorePages(),'page'=>$rows->currentPage()]);
    }

    public function show(Request $request, WarehouseSalesLimitRule $rule, WarehouseSalesLimits $service)
    {
        $history=DB::table('warehouse_sales_limit_revisions as r')->leftJoin('users as u','u.id','=','r.actor_id')->where('r.rule_id',$rule->id)
            ->orderByDesc('r.version')->limit(30)->get(['r.version','r.action','r.created_at',DB::raw(ArchivedUsers::nameSql('u.id', 'u.name').' AS name')]);
        $data = $service->payload($rule, true);
        if ($request->boolean('current')) {
            $current = WeeklySalesQuotaPeriod::isWeekly($rule->settings)
                ? $service->preview($rule->settings)
                : $service->withCurrentStock($rule->settings, $data['snapshot']);
            $data['current'] = [
                'stock' => $current['stock'],
                'limit' => $current['limit'],
                'limits' => array_column($current['rows'], 'limit', 'key'),
            ];
        }
        $data['history'] = $history->map(fn ($r) => [
            'version'=>$r->version, 'action'=>$r->action, 'at'=>JalaliDate::dateTime($r->created_at), 'actor'=>$r->name ?: 'کاربر حذف‌شده',
        ]);
        return response()->json($data)->header('Cache-Control', 'private, no-store');
    }

    public function store(WarehouseSalesLimitRequest $request,WarehouseSalesLimits $service)
    {
        $request->validate(['request_key'=>['required','uuid']]);
        return response()->json($service->payload($service->save($request->settings(),$request->request_key,(int)$request->user()->id),true),201);
    }

    public function update(WarehouseSalesLimitRequest $request,WarehouseSalesLimitRule $rule,WarehouseSalesLimits $service)
    {
        $request->validate(['version'=>['required','integer','min:1']]);
        return response()->json($service->payload($service->save($request->settings(),$rule->request_key,(int)$request->user()->id,$rule,(int)$request->version),true));
    }

    public function archive(Request $request,WarehouseSalesLimitRule $rule,WarehouseSalesLimits $service)
    {
        $d=$request->validate(['version'=>['required','integer','min:1'],'archive'=>['required','boolean']]);
        return response()->json($service->payload($service->archive($rule,(int)$request->user()->id,(int)$d['version'],(bool)$d['archive'])));
    }

    public function activation(Request $request, WarehouseSalesLimitRule $rule, WarehouseSalesLimits $service)
    {
        $action = $request->input('action');
        $recover = in_array($action, ['recover', 'recover_and_activate'], true);
        $exceptions = $action === 'exceptions';
        $data = $request->validate([
            'version'=>['required','integer','min:1'],
            'action'=>['sometimes', 'required', Rule::in(['exceptions', 'recover', 'recover_and_activate'])],
            'enabled'=>$action === null ? ['required', 'boolean'] : ['missing'],
            'override_enabled'=>$exceptions ? ['required', 'boolean'] : ['missing'],
            'override_approver_user_id'=>$exceptions && $request->boolean('override_enabled')
                ? ['nullable', 'integer', 'min:1'] : ['missing'],
            'week_start'=>$recover ? ['required', 'date_format:Y-m-d'] : ['missing'],
            'reason'=>$recover ? ['required', 'string', 'min:10', 'max:1000'] : ['missing'],
            'confirm'=>$recover ? ['required', 'accepted'] : ['missing'],
        ], [
            'version.*'=>'نسخهٔ قانون معتبر نیست. فهرست را تازه‌سازی کنید.',
            'enabled.*'=>'وضعیت فعال‌سازی را مشخص کنید.',
            'reason.*'=>'دلیل بازیابی باید بین ۱۰ تا ۱۰۰۰ نویسه باشد.',
            'week_start.*'=>'هفتهٔ بازیابی معتبر نیست. فهرست را تازه‌سازی کنید.',
            'confirm.*'=>'بازیابی مبنا نیاز به تأیید صریح دارد.',
        ]);
        $actor = (int) $request->user()->id;
        $version = (int) $data['version'];
        if ($exceptions) {
            $updated = $service->changeWeeklyExceptions($rule, $actor, $version, (bool) $data['override_enabled'],
                isset($data['override_approver_user_id']) ? (int) $data['override_approver_user_id'] : null);
        } elseif ($action === 'recover') {
            app(WeeklySalesQuotaPeriod::class)->recover($rule, $actor, $version, $data['reason'], $data['week_start']);
            $updated = $rule->refresh();
        } elseif ($action === 'recover_and_activate') {
            $updated = $service->changeActivation($rule, $actor, $version, true, $data['week_start'], $data['reason']);
        } else {
            $updated = $service->changeActivation($rule, $actor, $version, (bool) $data['enabled']);
        }
        return response()->json($service->payload($updated, true));
    }
}
