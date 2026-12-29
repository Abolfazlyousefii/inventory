<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\CnyExchangeRate;
use App\Services\{CnyPricingRunner,CnyPricingService,CnyPricingSettings};
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class CnyPricingSettingsController extends Controller
{
    public function __construct(private CnyPricingSettings $settings,private CnyPricingService $pricing,private CnyPricingRunner $runner) {}

    public function index()
    {
        $settings=$this->settings->current(); $rate=$this->pricing->previewRate();
        $tehran=CarbonImmutable::now(CnyPricingSettings::TIMEZONE);
        $todayRuns=DB::table('cny_pricing_runs')->where('scheduled_minute','like',$tehran->toDateString().'%')->get(['scheduled_key','scheduled_minute']);
        $next=$this->settings->next($settings,$tehran,$todayRuns->pluck('scheduled_key')->all(),$todayRuns->pluck('scheduled_minute')->all());
        $pending=$this->runner->pending($settings);
        $runs=DB::table('cny_pricing_runs')->leftJoinSub(\App\Support\ArchivedUsers::names(),'users','users.id','=','cny_pricing_runs.actor_id')
            ->select('cny_pricing_runs.*','users.name as actor_name')->orderByDesc('cny_pricing_runs.id')->paginate(15,['*'],'runs')->withQueryString();
        $site=DB::table('cny_price_revisions')->whereIn('run_id',$runs->pluck('id'))->selectRaw('run_id, site_sync_status, COUNT(*) as total')
            ->groupBy('run_id','site_sync_status')->get()->groupBy('run_id');
        $latestCnyRevisionIds=DB::table('cny_price_revisions')->selectRaw('MAX(id) as id')->groupBy('product_id');
        $siteTotals=DB::table('cny_price_revisions as latest_revisions')
            ->joinSub($latestCnyRevisionIds,'latest_cny_revisions',fn($join)=>$join->on('latest_revisions.id','=','latest_cny_revisions.id'))
            ->whereNotNull('latest_revisions.site_sync_status')
            ->selectRaw('latest_revisions.site_sync_status as site_sync_status, COUNT(*) as total')
            ->groupBy('latest_revisions.site_sync_status')->pluck('total','site_sync_status');
        $history=DB::table('cny_pricing_settings')->leftJoinSub(\App\Support\ArchivedUsers::names(),'users','users.id','=','cny_pricing_settings.activated_by')
            ->select('cny_pricing_settings.*','users.name as actor_name')->orderByDesc('cny_pricing_settings.id')->paginate(10,['*'],'history')->withQueryString();
        $lastFetch=DB::table('cny_pricing_runs')->whereNotNull('fetched_at')->orderByDesc('fetched_at')->value('fetched_at');
        if (!$lastFetch) $lastFetch=CnyExchangeRate::query()->whereNotNull('fetched_at')->orderByDesc('fetched_at')->value('fetched_at');
        $lastApply=DB::table('cny_pricing_runs')->whereIn('apply_status',['applied','partial'])->where('changed','>',0)->latest('id')->first();
        return view('admin.cny-pricing.index',compact('settings','rate','next','pending','runs','site','siteTotals','history','lastFetch','lastApply','tehran'));
    }

    public function preview(Request $request)
    {
        $input=$this->input($request);
        $proposed=$this->settings->validate($input,$this->settings->current());
        try { $preview=$this->pricing->previewReprice(25,$proposed); $preview['valid_rate']=true; }
        catch (ValidationException $e) { $preview=['valid_rate'=>false,'count'=>null,'samples'=>[],'message'=>'نرخ معتبر در دسترس نیست؛ قیمت‌ها حفظ می‌شوند و تغییرات معوق خواهند بود.']; }
        $token=Str::random(48);
        $request->session()->put('cny_settings_preview',['token'=>$token,'hash'=>$this->fingerprint($input),'actor'=>(int)$request->user()->id,'expires'=>now()->addMinutes(15)->timestamp]);
        return response()->json($preview+['preview_token'=>$token]);
    }

    public function update(Request $request)
    {
        $input=$this->input($request); $approval=$request->session()->get('cny_settings_preview');
        if (!$approval || $approval['actor']!==(int)$request->user()->id || $approval['expires']<now()->timestamp
            || !hash_equals($approval['token'],(string)$request->input('preview_token')) || !hash_equals($approval['hash'],$this->fingerprint($input))) {
            throw ValidationException::withMessages(['settings'=>'ابتدا پیش‌نمایش همین تنظیمات را مشاهده کنید.']);
        }
        $version=$this->settings->save($input,(int)$request->user()->id);
        $request->session()->forget('cny_settings_preview');
        return redirect()->route('admin.cny-pricing.index')->with('success','نسخه '.$version.' ثبت شد. اجرای لازم طبق کلیدهای توقف و اعتبار نرخ توسط scheduler انجام می‌شود.');
    }

    private function input(Request $request): array { return $request->except(['_token','preview_token']); }
    private function fingerprint(array $input): string { return hash('sha256',json_encode($input,JSON_THROW_ON_ERROR)); }
}
