@php($cal=$calendarData)
<section class="sf-panel sf-calendar-panel">
    <div class="sf-panel-head"><div><h2>{{ $team?'تقویم تیم':'تقویم پیگیری من' }}</h2><p>{{ $team?'فقط مشاهدهٔ موعدهای اعضای مجاز':'برنامه‌ریزی و انجام پیگیری‌های مشتریان شما' }}</p></div>@if(!$team)<a class="sf-button sf-primary" data-sf-open href="{{ route('commercial.sales-activity.schedule-form',['date'=>$cal['anchor']]) }}">＋ ثبت پیگیری</a>@endif</div>
    <div class="sf-calendar-tools">
        <div class="sf-calendar-nav"><a class="sf-button" data-sf-nav href="{{ $url(['date'=>$cal['previous']]) }}" aria-label="بازه قبل">›</a><a class="sf-button" data-sf-nav href="{{ $url(['date'=>\App\Support\JalaliDate::date(now())]) }}">امروز</a><a class="sf-button" data-sf-nav href="{{ $url(['date'=>$cal['next']]) }}" aria-label="بازه بعد">‹</a><strong>{{ $fa($cal['label']) }}</strong></div>
        <div class="sf-mode-switch" role="group" aria-label="نمای تقویم">@foreach(['month'=>'ماه','week'=>'هفته','day'=>'روز'] as $key=>$label)<a data-sf-nav href="{{ $url(['calendar'=>$key,'date'=>$cal['anchor']]) }}" aria-pressed="{{ $cal['view']===$key?'true':'false' }}">{{ $label }}</a>@endforeach</div>
    </div>
    <div class="sf-calendar-legend">@foreach(['open'=>'برنامه‌ریزی‌شده','overdue'=>'عقب‌افتاده','done'=>'انجام‌شده','cancelled'=>'لغوشده'] as $key=>$label)<span class="sf-badge {{ $key }}">{{ $label }}</span>@endforeach <span class="sf-muted">تأیید گزارش جداگانه نمایش داده می‌شود.</span></div>
    @if($cal['view']==='day')
        @php($day=$cal['days'][0])
        <div class="sf-agenda">
        @foreach(collect(range(8,19))->merge($day['tasks']->map(fn($t)=>(int)$t->due_at->format('H')))->unique()->sort() as $hour)
            @php($time=sprintf('%02d:00',$hour))
            <div class="sf-agenda-row" @if(!$team) data-sf-drop-date="{{ $day['date'] }}" data-sf-drop-time="{{ $time }}" @endif><div><time>{{ $fa($time) }}</time>@if(!$team)<a class="sf-button sf-add" data-sf-open href="{{ route('commercial.sales-activity.schedule-form',['date'=>$day['date'],'time'=>$time]) }}" aria-label="ثبت پیگیری ساعت {{ $fa($time) }}">＋</a>@endif</div><div>@forelse($day['tasks']->filter(fn($t)=>(int)$t->due_at->format('H')===$hour) as $task)@include('commercial.sales-activity.calendar-event')@empty<span class="sf-muted">—</span>@endforelse</div></div>
        @endforeach
        </div>
    @else
        <div class="sf-calendar-grid {{ $cal['view']==='week'?'sf-week':'sf-month' }}">
            @foreach(['شنبه','یکشنبه','دوشنبه','سه‌شنبه','چهارشنبه','پنجشنبه','جمعه'] as $weekday)<div class="sf-weekday">{{ $weekday }}</div>@endforeach
            @foreach($cal['days'] as $day)
                <div @class(['sf-calendar-cell','sf-outside'=>$day['outside']&&$cal['view']==='month','sf-today'=>$day['today']]) @if(!$team) data-sf-drop-date="{{ $day['date'] }}" @endif>
                    <div class="sf-cell-head"><a data-sf-nav href="{{ $url(['calendar'=>'day','date'=>$day['date']]) }}" aria-label="نمای روز {{ $fa($day['label']) }}" @if($day['today']) aria-current="date" @endif>{{ $fa($day['number']) }}</a>@if(!$team)<a data-sf-open class="sf-add" href="{{ route('commercial.sales-activity.schedule-form',['date'=>$day['date']]) }}" aria-label="ثبت پیگیری {{ $fa($day['label']) }}">＋</a>@endif</div>
                    <div class="sf-cell-events">@foreach($cal['view']==='month'?$day['tasks']->take(2):$day['tasks'] as $task)@include('commercial.sales-activity.calendar-event')@endforeach</div>
                    @if($day['tasks']->count()>2&&$cal['view']==='month')<a class="sf-more" data-sf-nav href="{{ $url(['calendar'=>'day','date'=>$day['date']]) }}">{{ $num($day['tasks']->count()-2) }} مورد دیگر</a>@endif
                    @if($day['tasks']->isNotEmpty())<a class="sf-mobile-count" data-sf-nav href="{{ $url(['calendar'=>'day','date'=>$day['date']]) }}">{{ $num($day['tasks']->count()) }} مورد</a>@endif
                </div>
            @endforeach
        </div>
    @endif
</section>
