@php
    $link=fn($slice,$extra=[])=>route('commercial.sales-activity.details',array_replace($base,['slice'=>$slice],$extra));
    $unit=$docs?'سند':'ارتباط';
    $reviews=\App\Models\CustomerInteraction::reviews();
    $tip=fn($label,$context,$stats,$color,$denominator=null)=>json_encode(['heading'=>$label,'context'=>$context,'color'=>$color,'metrics'=>array_values(array_filter([['count'=>$stats['total'],'label'=>$unit],['count'=>$stats['customers'],'label'=>'مشتری یکتا']],fn($m)=>$m['count']>0)),'share'=>$denominator&&$stats['total']?['part'=>$stats['total'],'total'=>$denominator,'unit'=>$unit]:null,'breakdown'=>collect($stats['reviews']??[])->filter()->map(fn($value,$key)=>['label'=>$reviews[$key],'count'=>$value,'tone'=>$key])->values()->all()],JSON_UNESCAPED_UNICODE);
    $definitionsOrder=array_keys($definitions);
    $maxDay=max(1,max(array_column(array_column($days,'stats'),'total')));
    $step=$maxDay<=5?1:($maxDay<=20?5:($maxDay<=60?10:ceil($maxDay/40)*10));
    $intervals=max(3,(int)ceil($maxDay/$step));$chartMax=$step*$intervals;
    $donutTotal=$total-$legacy;$angle=0;
    $activeKeys=array_values(array_filter($definitionsOrder,fn($key)=>($buckets->get($key)['total']??0)>0));
    $kpiDefs=[
        'customers'=>['مشتری‌های پیگیری‌شده','مشتری یکتا با فعالیت ثبت‌شده','users','blue'],
        'pending'=>['منتظر تأیید مدیر','منتظر تأیید یا توضیح · تاریخ ثبت','check','amber'],
        'overdue'=>['پیگیری‌های معطل','موعد گذشته و وضعیت باز در بازه','clock','red'],
        'orders'=>['مشتری‌های دارای سفارش مرتبط','پیوند صریح به سند معتبر','cart','green'],
    ];
@endphp
@if($members->isEmpty())<div class="sf-notice">فروشنده‌ای در زیرمجموعهٔ مجاز یافت نشد. ساختار سازمانی و گزینهٔ فروشنده بودن اعضای تیم را در مدیریت پرسنل بررسی کنید. دسترسی به کل مجموعه به‌صورت مستقل اعطا می‌شود.</div>@endif
<div class="sf-kpis">
    @foreach($kpiDefs as $key=>[$label,$subtitle,$symbol,$tone])
    <a class="sf-kpi" data-sf-open href="{{ $link($key) }}">
        <span class="sf-kpi-icon sf-tone-{{ $tone }}" aria-hidden="true">@if($symbol==='users')<svg viewBox="0 0 24 24"><circle cx="9" cy="7" r="3"/><path d="M2 21v-3a7 7 0 0 1 14 0v3M16 4a3 3 0 0 1 0 6m2 3a5 5 0 0 1 4 5v3"/></svg>@elseif($symbol==='check')<svg viewBox="0 0 24 24"><path d="m5 12 4 4L19 6"/></svg>@elseif($symbol==='clock')<svg viewBox="0 0 24 24"><circle cx="12" cy="12" r="9"/><path d="M12 6v6l4 2"/></svg>@else<svg viewBox="0 0 24 24"><path d="M3 4h3l3 12h10l3-9H7M10 20h.01M18 20h.01"/></svg>@endif</span>
        <span><span class="sf-kpi-label">{{ $label }}</span><strong>{{ $num($kpis[$key]) }}</strong><small>{{ $subtitle }}</small></span>
    </a>
    @endforeach
</div>
<div class="sf-chart-controls">
    <div class="sf-mode-switch" role="group" aria-label="نوع تحلیل">
        <a data-sf-nav href="{{ $url(['mode'=>'outcomes']) }}" aria-pressed="{{ $docs?'false':'true' }}">نتیجهٔ ارتباط</a>
        <a data-sf-nav href="{{ $url(['mode'=>'documents']) }}" aria-pressed="{{ $docs?'true':'false' }}">وضعیت اسناد فروش</a>
    </div>
    <span class="sf-muted">{{ $date($range[0]) }} تا {{ $date($range[1]->copy()->subDay()) }}</span>
</div>
<div class="sf-charts">
    <article class="sf-panel sf-trend-panel">
        <div class="sf-panel-head"><div><h2>{{ $docs?'روند اسناد فروش':'روند ارتباط با مشتری' }}</h2><p>{{ $docs?'تاریخ سند · مرحلهٔ فعلی از پیش‌فاکتور و فاکتور':'تاریخ واقعی فعالیت · تعداد ارتباط به تفکیک نتیجه' }}</p></div></div>
        <div class="sf-legend">@foreach($activeKeys as $key)<span title="{{ $definitions[$key]['description'] }}"><i style="--sf-color:{{ $definitions[$key]['color'] }}"></i>{{ $definitions[$key]['label'] }}</span>@endforeach</div>
        <details class="sf-guide"><summary>راهنمای {{ $docs?'مراحل اسناد فروش':'نتیجه‌ها' }} و منبع داده <span>؟</span></summary>
            <p>{{ $docs?'وضعیت‌ها از مدل‌های پیش‌فاکتور و فاکتور نرم‌افزار خوانده می‌شوند. هر زنجیرهٔ تبدیل فقط یک بار، با فاکتور موجود، شمرده می‌شود؛ تاریخ سندِ نمایش‌داده‌شده مبناست. این نمودار وضعیت فعلی سند را نشان می‌دهد، نه سابقهٔ تغییر وضعیت یا نتیجهٔ مکالمه.':'نتیجه از گزارش ثبت‌شده توسط فروشنده خوانده می‌شود؛ نه وضعیت سند یا تأیید مدیر. سوابق قدیمی فاقد نتیجه یا زمان واقعی فعالیت، با برچسب جدا و بر اساس تاریخ ثبت نمایش داده می‌شوند.' }}</p>
            <dl>@foreach($definitions as $def)<div><dt><i style="--sf-color:{{ $def['color'] }}"></i>{{ $def['label'] }}</dt><dd>{{ $def['description'] }}@if(!empty($def['statuses']))<small>{{ implode('؛ ',$def['statuses']) }}</small>@endif</dd></div>@endforeach</dl>
        </details>
        @if($total>0)
        <div class="sf-trend"><div class="sf-axis" aria-hidden="true">@for($i=$intervals;$i>=0;$i--)<span>{{ $num($i*$step) }}</span>@endfor</div><div class="sf-plot-scroll"><div class="sf-plot" style="--sf-days:{{ count($days) }}">
            <div class="sf-gridlines" aria-hidden="true">@for($i=0;$i<=$intervals;$i++)<i></i>@endfor</div>
            @foreach($days as $day)
                <div class="sf-day-bar">
                    <a class="sf-day-total" data-sf-open data-sf-tip="{{ $tip('همهٔ '.$unit.'‌های روز',$fa($day['full']),$day['stats'],'#4278df') }}" href="{{ $link('trend',['day'=>$day['date']]) }}" aria-label="{{ $fa($day['full']) }}، {{ $num($day['stats']['total']) }} {{ $unit }}"></a>
                    <div class="sf-column">@foreach($activeKeys as $key) @php($stats=$day['buckets']->get($key)) @if($stats && $stats['total'])<a class="sf-segment" style="height:{{ $stats['total']/$chartMax*100 }}%;--sf-color:{{ $definitions[$key]['color'] }}" data-sf-open data-sf-tip="{{ $tip($definitions[$key]['label'],$fa($day['full']),$stats,$definitions[$key]['color'],$day['stats']['total']) }}" href="{{ $link('trend',['day'=>$day['date'],'bucket'=>$key]) }}" aria-label="{{ $definitions[$key]['label'] }}، {{ $num($stats['total']) }} {{ $unit }}"></a>@endif @endforeach</div>
                    <span class="sf-day-label">{{ $fa($day['label']) }}</span>
                </div>
            @endforeach
        </div></div></div>
        @else <div class="sf-empty"><strong>داده‌ای در این بازه ثبت نشده است.</strong><p>بازهٔ دیگری انتخاب کنید یا فیلتر فروشنده را تغییر دهید.</p></div>@endif
        <footer class="sf-chart-foot">واحد: تعداد {{ $unit }} · کلیک رنگ: جزئیات همان دسته · کلیک روز: همهٔ موارد روز@if(!$docs) · {{ $num($activityTotal) }} ثبت‌شده@if($approved) · {{ $num($approved) }} تأییدشده@endif @endif</footer>
    </article>
    <article class="sf-panel sf-donut-panel">
        <div class="sf-panel-head"><div><h2>{{ $docs?'توزیع وضعیت اسناد فروش':'نتیجهٔ ارتباط‌ها' }}</h2><p>{{ $docs?'وضعیت فعلی اسناد یکتا':'سهم نتایج ساختاریافته' }}</p></div></div>
        <div class="sf-donut-layout">
            <div class="sf-donut"><svg viewBox="0 0 120 120" aria-label="توزیع {{ $unit }}‌ها"><circle cx="60" cy="60" r="47" stroke="var(--sf-rail)" stroke-width="13" fill="none"/>
                @foreach($activeKeys as $key)
                    @if(($docs||$key!=='legacy')&&$donutTotal)
                        @php($stats=$buckets->get($key))
                        @php($length=$stats['total']/$donutTotal*100)
                        <a data-sf-open data-sf-tip="{{ $tip($definitions[$key]['label'],$fa(\App\Support\JalaliDate::date($range[0])).' تا '.$fa(\App\Support\JalaliDate::date($range[1]->copy()->subDay())),$stats,$definitions[$key]['color'],$donutTotal) }}" href="{{ $link('distribution',['bucket'=>$key]) }}" aria-label="{{ $definitions[$key]['label'] }}، {{ $num($stats['total']) }} {{ $unit }}"><circle class="sf-donut-segment" cx="60" cy="60" r="47" pathLength="100" stroke="{{ $definitions[$key]['color'] }}" stroke-dasharray="{{ $length-min(.5,$length*.15) }} {{ 100-$length+min(.5,$length*.15) }}" stroke-dashoffset="{{ -$angle }}" transform="rotate(-90 60 60)"/></a>
                        @php($angle+=$length)
                    @endif
                @endforeach
            </svg><div class="sf-donut-center"><strong>{{ $num($donutTotal) }}</strong><small>{{ $unit }}</small></div></div>
            <div class="sf-donut-legend">
                @foreach($activeKeys as $key) @if(($docs||$key!=='legacy')&&$donutTotal) @php($stats=$buckets->get($key))
                <a data-sf-open data-sf-tip="{{ $tip($definitions[$key]['label'],$fa(\App\Support\JalaliDate::date($range[0])).' تا '.$fa(\App\Support\JalaliDate::date($range[1]->copy()->subDay())),$stats,$definitions[$key]['color'],$donutTotal) }}" href="{{ $link('distribution',['bucket'=>$key]) }}"><i style="--sf-color:{{ $definitions[$key]['color'] }}"></i><span>{{ $definitions[$key]['label'] }}</span><strong>{{ $num($stats['total']) }} <small>({{ $fa(round($stats['total']/$donutTotal*100,1)) }}٪)</small></strong></a>
                @endif @endforeach
                @if(!$donutTotal)<p class="sf-muted">{{ $docs?'سندی در بازه یافت نشد.':'نتیجهٔ ساختاریافته‌ای ثبت نشده است.' }}</p>@endif
            </div>
        </div>
        <footer class="sf-chart-foot">@if($docs) فقط اسناد واقعی مشتریان دارای فروشندهٔ مجاز؛ پیش‌نویس خودکار حذف شده است. @else مبنا: ارتباط‌های دارای نتیجهٔ ساختاریافته. @if($legacy)<a data-sf-open href="{{ $link('distribution',['bucket'=>'legacy']) }}">{{ $num($legacy) }} فاقد نتیجه</a>@endif @endif</footer>
    </article>
</div>
<div class="sf-bottom-grid">
    <article class="sf-panel"><div class="sf-panel-head"><div><h2>فعالیت فروشندگان</h2><p>مشتری یکتای پیگیری‌شده در بازه · بدون رتبه‌بندی خودکار</p></div></div>
        <div class="sf-team-list">@php($teamMax=max(1,$teamRows->max('customers')??0))
        @foreach($teamRows as $member)
            <div class="sf-team-row"><div><a data-sf-nav href="{{ $url(['seller'=>$member['id']]) }}"><strong>{{ $member['name'] }}</strong></a><span class="sf-team-values">@if($member['pending'])<a class="sf-badge pending" data-sf-open href="{{ $link('pending',['member'=>$member['id']]) }}">{{ $num($member['pending']) }} منتظر تصمیم</a>@endif @if($member['overdue'])<a class="sf-badge overdue" data-sf-open href="{{ $link('overdue',['member'=>$member['id']]) }}">{{ $num($member['overdue']) }} معطل</a>@endif <span>{{ $num($member['customers']) }} مشتری</span></span></div>
                <a class="sf-track" data-sf-open data-sf-tip="{{ json_encode(['heading'=>$member['name'],'context'=>'فعالیت در بازه','color'=>'#7098e8','metrics'=>array_values(array_filter([['count'=>$member['customers'],'label'=>'مشتری یکتا'],['count'=>$member['pending'],'label'=>'منتظر تصمیم'],['count'=>$member['overdue'],'label'=>'پیگیری معطل']],fn($m)=>$m['count']>0))],JSON_UNESCAPED_UNICODE) }}" href="{{ $link('team',['member'=>$member['id']]) }}" aria-label="{{ $member['name'] }}، {{ $num($member['customers']) }} مشتری"><i style="width:{{ $member['customers']/$teamMax*100 }}%"></i></a>
            </div>
        @endforeach @if($teamRows->isEmpty())<div class="sf-empty">فروشنده‌ای در این دامنه نیست.</div>@endif</div>
    </article>
    <article class="sf-panel"><div class="sf-panel-head"><div><h2>نیازمند اقدام مدیر</h2><p>گزارش‌های نیازمند تصمیم و پیگیری‌های معطل</p></div><a data-sf-nav href="{{ $url(['tab'=>'queue','status'=>'waiting']) }}">مشاهدهٔ همه ←</a></div>
        <div class="sf-actions">
            @if($oldOverdue)<a class="sf-warning" data-sf-open href="{{ $link('old_overdue') }}">{{ $num($oldOverdue) }} پیگیری عقب‌افتاده قبل از بازه · مشاهده ←</a>@endif
            @foreach($reportActions as $report)<a data-sf-open class="sf-action" href="{{ route('commercial.sales-activity.report',$report->id) }}"><span class="sf-badge {{ $report->review_status }}">{{ $report->review_label }}</span><span><strong>{{ $report->customer?->display_name }}</strong><small>{{ $report->author?->name }} · {{ $fa($report->recorded_date?->diffForHumans()) }}</small></span><span class="sf-action-link">{{ $report->review_status==='clarification'?'مشاهده توضیح':'بررسی گزارش' }}</span></a>@endforeach
            @foreach($taskActions as $task)<a data-sf-open class="sf-action" href="{{ route('commercial.sales-activity.task',[$task->id,'team'=>1]) }}"><span class="sf-badge overdue">معطل</span><span><strong>{{ $task->title }}</strong><small>{{ $task->customer?->display_name }} · {{ $task->assignee?->name }} · {{ $fa($task->due_at->diffForHumans()) }}</small></span><span class="sf-action-link">مشاهده</span></a>@endforeach
            @if($reportActions->isEmpty()&&$taskActions->isEmpty()&&!$oldOverdue)<div class="sf-empty">مورد نیازمند اقدام در بازه نیست.</div>@endif
            @if($unlinked)<p class="sf-chart-foot">{{ $num($unlinked) }} ارتباط فاقد پیوند ثبت‌شده به سند؛ از روی نام مشتری یا نتیجهٔ مکالمه، سفارش مرتبط حدس زده نمی‌شود.</p>@endif
        </div>
    </article>
</div>
