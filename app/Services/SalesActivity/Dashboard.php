<?php

namespace App\Services\SalesActivity;

use App\Models\CustomerFollowup;
use App\Models\CustomerInteraction;
use App\Support\JalaliDate;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** All aggregates and drilldowns are built from the same authorized base queries. */
class Dashboard
{
    public const ACTIVITY = 'COALESCE(customer_interactions.activity_at,customer_interactions.created_at)';
    public const RECORDED = 'COALESCE(customer_interactions.revision_recorded_at,customer_interactions.created_at)';
    public const OUTCOME = "COALESCE(customer_interactions.outcome,'legacy')";
    public const WAITING = ['pending','clarification'];

    public function __construct(private readonly Documents $documents) {}

    public static function date(string $value, string $field): Carbon
    {
        $date = JalaliDate::toGregorianDate($value);
        if (!$date) throw ValidationException::withMessages([$field=>'تاریخ شمسی معتبر وارد کنید.']);
        return Carbon::parse($date,config('app.timezone'))->startOfDay();
    }

    public static function range(array $filters): array
    {
        $today = now()->startOfDay();
        return match ($filters['period']??'week') {
            'today'=>[$today,$today->copy()->addDay()],
            'month'=>self::month($today),
            'custom'=>self::custom($filters),
            default=>[$today->copy()->subDays(($today->dayOfWeek+1)%7),$today->copy()->subDays(($today->dayOfWeek+1)%7)->addDays(7)],
        };
    }

    public static function month(Carbon $date): array
    {
        [$year,$month] = array_map('intval',explode('/',JalaliDate::format($date,'Y/m')));
        $first = self::date(sprintf('%04d/%02d/01',$year,$month),'date');
        $next = self::date(sprintf('%04d/%02d/01',$month===12?$year+1:$year,$month===12?1:$month+1),'date');
        return [$first,$next];
    }

    private static function custom(array $filters): array
    {
        $start = self::date($filters['from']??'','from');
        $end = self::date($filters['to']??'','to')->addDay();
        if ($end <= $start || $start->diffInDays($end)>366) throw ValidationException::withMessages(['to'=>'بازه باید معتبر و حداکثر ۳۶۶ روز باشد.']);
        return [$start,$end];
    }

    public static function between($query,string $column,array $range)
    {
        return $query->where(DB::raw($column),'>=',$range[0])->where(DB::raw($column),'<',$range[1]);
    }

    public function reports(array $ids,array $range,bool $recorded=false)
    {
        return self::between(CustomerInteraction::query()->whereIn('author_id',$ids),$recorded?self::RECORDED:self::ACTIVITY,$range);
    }

    public function tasks(array $ids)
    {
        return CustomerFollowup::query()->whereIn('assigned_to',$ids);
    }

    public function overdue(array $ids,array $range,bool $old=false)
    {
        $base = $this->tasks($ids)->where('status','open')->where('due_at','<',now());
        return $old?$base->where('due_at','<',$range[0]):self::between($base,'due_at',$range);
    }

    public function pending(array $ids,array $range)
    {
        return $this->reports($ids,$range,true)->whereIn('review_status',self::WAITING);
    }

    public function documentRows(array $ids,array $range)
    {
        return self::between($this->documents->query($ids),'document_at',$range);
    }

    /** Query grouped counts; distinct customer counts are computed independently for every slice. */
    private function counts($query, bool $docs, ?string $dayExpr, ?string $bucketExpr): array
    {
        $q = (clone $query)->selectRaw('COUNT(*) as total, COUNT(DISTINCT customer_id) as customers');
        if ($dayExpr) $q->selectRaw("{$dayExpr} as day")->groupByRaw($dayExpr);
        if ($bucketExpr) $q->selectRaw("{$bucketExpr} as bucket")->groupByRaw($bucketExpr);
        if (!$docs) {
            foreach (CustomerInteraction::reviews() as $key=>$label) {
                $condition = $key==='legacy'?'review_status IS NULL':"review_status = '{$key}'";
                $q->selectRaw("SUM(CASE WHEN {$condition} THEN 1 ELSE 0 END) as {$key}");
            }
        }
        return $q->get()->map(function ($row) use ($docs) {
            $stats = ['total'=>(int)$row->total,'customers'=>(int)$row->customers,'reviews'=>[]];
            if (!$docs) foreach (CustomerInteraction::reviews() as $key=>$label) if ((int)$row->{$key}>0) $stats['reviews'][$key]=(int)$row->{$key};
            return $stats + ['day'=>$row->day??null,'bucket'=>$row->bucket??null];
        })->all();
    }

    private static function byKey($query,string $key,bool $distinct=false): array
    {
        return (clone $query)->selectRaw($key.' as member, COUNT('.($distinct?'DISTINCT customer_id':'*').') as total')->groupBy($key)->pluck('total','member')->map(fn ($n)=>(int)$n)->all();
    }

    public function overview(array $ids,$members,array $range,string $mode,string $sort): array
    {
        $activity=$this->reports($ids,$range);$pending=$this->pending($ids,$range);$overdue=$this->overdue($ids,$range);$old=$this->overdue($ids,$range,true);
        $orders=$this->documents->validLinkedReports(clone $activity,$ids);
        $kpis=['customers'=>(clone $activity)->distinct()->count('customer_id'),'pending'=>(clone $pending)->count(),'overdue'=>(clone $overdue)->count(),'orders'=>$orders->distinct()->count('customer_id')];
        $docs=$mode==='documents';
        $definitions=$docs?$this->documents->definitions():CustomerInteraction::outcomes();
        $query=$docs?$this->documentRows($ids,$range):$activity;
        $dayExpr=$docs?'DATE(document_at)':'DATE('.self::ACTIVITY.')';$bucketExpr=$docs?'bucket':self::OUTCOME;
        $buckets=collect($this->counts($query,$docs,null,$bucketExpr))->keyBy('bucket');
        $daily=collect($this->counts($query,$docs,$dayExpr,$bucketExpr))->groupBy('day')->map(fn ($rows)=>$rows->keyBy('bucket'));
        $dayTotals=collect($this->counts($query,$docs,$dayExpr,null))->keyBy('day');
        $zero=['total'=>0,'customers'=>0,'reviews'=>[]];$days=[];
        for ($date=$range[0]->copy();$date<$range[1];$date->addDay()) {
            $day=$date->toDateString();$days[]=['date'=>$day,'label'=>JalaliDate::format($date,'m/d'),'full'=>JalaliDate::format($date,'l Y/m/d'),'stats'=>$dayTotals->get($day,$zero),'buckets'=>$daily->get($day,collect())];
        }
        $total=$buckets->sum('total');$legacy=$docs?0:(int)($buckets->get('legacy')['total']??0);
        $customerCounts=self::byKey($activity,'author_id',true);$pendingCounts=self::byKey($pending,'author_id');$overdueCounts=self::byKey($overdue,'assigned_to');
        $teamRows=$members->whereIn('id',$ids)->map(fn ($member)=>['id'=>$member->id,'name'=>$member->name,'customers'=>$customerCounts[$member->id]??0,'pending'=>$pendingCounts[$member->id]??0,'overdue'=>$overdueCounts[$member->id]??0])->sortByDesc($sort)->values();
        $reportActions=(clone $pending)->with(['customer:id,name,first_name,last_name','author:id,name'])->orderByRaw(self::RECORDED.' ASC')->limit(3)->get();
        $taskActions=(clone $overdue)->with(['customer:id,name,first_name,last_name','assignee:id,name'])->orderBy('due_at')->limit(3)->get();
        return compact('kpis','definitions','buckets','days','total','legacy','teamRows','reportActions','taskActions','docs') + [
            'oldOverdue'=>$old->count(),'approved'=>(clone $activity)->where('review_status','approved')->count(),'activityTotal'=>(clone $activity)->count(),
            'unlinked'=>(clone $activity)->whereNull('sales_document_id')->count(),
        ];
    }

    public function detailQuery(array $ids,array $range,array $filter): array
    {
        $slice=$filter['slice'];$bucket=$filter['bucket']??null;$day=$filter['day']??null;
        $docs=($filter['mode']??'outcomes')==='documents' && in_array($slice,['trend','distribution'],true);
        if (isset($filter['member'])) {
            abort_unless(in_array((int)$filter['member'],$ids,true),403);
            $ids=[(int)$filter['member']];
        }
        $kind='reports';
        if (in_array($slice,['overdue','old_overdue','calendar'],true)) {
            $kind='tasks';$q=$slice==='calendar'?self::between($this->tasks($ids),'due_at',$range):$this->overdue($ids,$range,$slice==='old_overdue');
        } elseif ($slice==='pending') $q=$this->pending($ids,$range);
        elseif ($slice==='orders') $q=$this->documents->validLinkedReports($this->reports($ids,$range),$ids);
        elseif ($docs) { $kind='documents';$q=$this->documentRows($ids,$range); }
        else $q=$this->reports($ids,$range);
        if ($day!==null && $slice==='trend') {
            $date=Carbon::createFromFormat('!Y-m-d',$day,config('app.timezone'));
            abort_unless($date >= $range[0] && $date < $range[1],422);
            self::between($q,$docs?'document_at':self::ACTIVITY,[$date,$date->copy()->addDay()]);
        }
        if ($bucket!==null && in_array($slice,['trend','distribution'],true)) {
            $definitions=$docs?Stages::definitions():CustomerInteraction::outcomes();
            abort_unless(isset($definitions[$bucket]),422);
            $q->where(DB::raw($docs?'bucket':self::OUTCOME),$bucket);
        }
        return [$kind,$q];
    }
}
