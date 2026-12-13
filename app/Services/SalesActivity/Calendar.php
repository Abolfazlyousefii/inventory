<?php

namespace App\Services\SalesActivity;

use App\Support\JalaliDate;
use Carbon\Carbon;

class Calendar
{
    public static function range(Carbon $anchor,string $view): array
    {
        if ($view==='day') return [$anchor->copy(),$anchor->copy()->addDay()];
        if ($view==='week') {
            $first=$anchor->copy()->subDays(($anchor->dayOfWeek+1)%7);
            return [$first,$first->copy()->addDays(7)];
        }
        [$first,$next]=Dashboard::month($anchor);
        $start=$first->copy()->subDays(($first->dayOfWeek+1)%7);
        $end=$next->copy()->addDays((7-($next->dayOfWeek+1)%7)%7);
        return [$start,$end];
    }

    public static function data($query,Carbon $anchor,string $view,array $authorIds): array
    {
        $range=self::range($anchor,$view);
        $tasks=Dashboard::between($query,'due_at',$range)->with(['customer:id,name,first_name,last_name','assignee:id,name','completionInteraction'=>fn ($q)=>$q->whereIn('author_id',$authorIds)->select('id','review_status'),'interaction'=>fn ($q)=>$q->whereIn('author_id',$authorIds)->select('id','review_status')])->orderBy('due_at')->orderBy('id')->get()->groupBy(fn ($t)=>$t->due_at->toDateString());
        $days=[];
        for ($d=$range[0]->copy();$d<$range[1];$d->addDay()) {
            $days[]=['date'=>JalaliDate::date($d),'number'=>JalaliDate::format($d,'d'),'label'=>JalaliDate::format($d,'l Y/m/d'),'today'=>$d->isToday(),'outside'=>JalaliDate::format($d,'Y/m')!==JalaliDate::format($anchor,'Y/m'),'tasks'=>$tasks->get($d->toDateString(),collect())];
        }
        if ($view==='month') { [$first,$next]=Dashboard::month($anchor);$previous=$first->copy()->subDay(); }
        else { $previous=$anchor->copy()->subDays($view==='week'?7:1);$next=$anchor->copy()->addDays($view==='week'?7:1); }
        return ['days'=>$days,'previous'=>JalaliDate::date($previous),'next'=>JalaliDate::date($next),'anchor'=>JalaliDate::date($anchor),'label'=>$view==='month'?JalaliDate::format($anchor,'F Y'):JalaliDate::date($range[0]).' تا '.JalaliDate::date($range[1]->copy()->subDay()),'view'=>$view];
    }
}
