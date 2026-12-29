@php
    $fa = [\App\Support\SalesActivityFormat::class,'fa'];
    $num = [\App\Support\SalesActivityFormat::class,'number'];
    $date = [\App\Support\SalesActivityFormat::class,'date'];
    $dateTime = [\App\Support\SalesActivityFormat::class,'dateTime'];
    $base = array_diff_key($filters,['page'=>true,'lead'=>true]);
    $url = fn(array $changes=[])=>route($pageRoute,array_replace($base,$changes));
    $tabs = !empty($canViewActivity) ? ($team ? ['overview'=>'نمای کلی','queue'=>'بررسی ارتباط‌ها'] : ['calendar'=>'تقویم پیگیری من','queue'=>'گزارش‌های ارتباط من']) : [];
    if ($team && !empty($canManageLeads)) $tabs['leads'] = 'فرصت‌های فروش';
    if ($team && !empty($canViewActivity)) $tabs['calendar'] = 'تقویم تیم';
    if (!empty($canViewQuotaRequests)) $tabs['quota_requests'] = 'درخواست‌های سهمیه فروش';
@endphp
<div id="sf-panel" data-sf-refresh-url="{{ request()->fullUrl() }}" data-sf-fetched="{{ $fa(now()->format('H:i:s')) }}">
    <div class="sf-control-row">
        <nav class="sf-tabs" aria-label="نمای مدیریت فروش">
            @foreach($tabs as $key=>$label)
                <a data-sf-nav href="{{ $url(['tab'=>$key]) }}" @if($filters['tab']===$key) aria-current="page" @endif>{{ $label }}
                    @if($key==='quota_requests' && !empty($quotaPendingCount)) <span class="sf-quota-counter">{{ $num($quotaPendingCount) }}</span>@endif
                    @if($key==='leads' && !empty($leadPendingCount)) <span class="sf-lead-counter" aria-label="{{ $num($leadPendingCount) }} فرصت در انتظار بررسی">{{ $num($leadPendingCount) }}</span>@endif
                </a>
            @endforeach
        </nav>
        <div class="sf-refresh"><span id="sf-freshness" role="status" aria-live="polite">آخرین دریافت: {{ $fa(now()->format('H:i:s')) }}</span><button type="button" class="sf-button sf-icon-button" data-sf-refresh aria-label="تازه‌سازی">↻</button></div>
    </div>
    @if(!in_array($filters['tab'], ['quota_requests', 'leads'], true))
    <form class="sf-filters" data-sf-filter method="get" action="{{ route($pageRoute) }}">
        @foreach(array_diff_key($base,['seller'=>1,'period'=>1,'from'=>1,'to'=>1,'sort'=>1,'status'=>1,'q'=>1]) as $key=>$value)<input type="hidden" name="{{ $key }}" value="{{ $value }}">@endforeach
        @if($team)<label>فروشنده<select name="seller"><option value="">همه فروشندگان مجاز</option>@foreach($members as $member)<option value="{{ $member->id }}" @selected((string)($filters['seller']??'')===(string)$member->id)>{{ $member->name }}@if(!$member->is_active) · غیرفعال@endif</option>@endforeach</select></label>@endif
        @if($filters['tab']!=='calendar')
            <label>بازه گزارش<select name="period" data-sf-period>@foreach(['today'=>'امروز','week'=>'هفتهٔ جاری','month'=>'ماه شمسی','custom'=>'بازهٔ دلخواه'] as $key=>$label)<option value="{{ $key }}" @selected($filters['period']===$key)>{{ $label }}</option>@endforeach</select></label>
            <div class="sf-custom-range" data-sf-custom @if($filters['period']!=='custom') hidden @endif>
                <label>از تاریخ شمسی<input name="from" value="{{ $filters['from']??\App\Support\JalaliDate::date($range[0]) }}" placeholder="۱۴۰۵/۰۹/۰۱" dir="ltr" maxlength="10" data-jdp data-jdp-only-date autocomplete="off"></label>
                <label>تا تاریخ شمسی<input name="to" value="{{ $filters['to']??\App\Support\JalaliDate::date($range[1]->copy()->subDay()) }}" dir="ltr" maxlength="10" data-jdp data-jdp-only-date autocomplete="off"></label>
            </div>
        @else
            <input type="hidden" name="period" value="{{ $filters['period'] }}">
            @foreach(['from','to'] as $key)@if(isset($filters[$key]))<input type="hidden" name="{{ $key }}" value="{{ $filters[$key] }}">@endif @endforeach
        @endif
        @if($filters['tab']==='queue')
            <label>وضعیت<select name="status">@foreach(['waiting'=>'نیازمند تصمیم','pending'=>'منتظر تأیید','clarification'=>'نیازمند توضیح','approved'=>'تأییدشده','legacy'=>'بدون سابقه تأیید','all'=>'همه ارتباط‌ها','overdue'=>'معطل در بازه','old_overdue'=>'معطل قبل از بازه'] as $key=>$label)<option value="{{ $key }}" @selected($filters['status']===$key)>{{ $label }}</option>@endforeach</select></label>
            <label class="sf-search">جستجو<input name="q" value="{{ $filters['q']??'' }}" placeholder="مشتری یا متن گزارش" maxlength="100"></label>
        @else
            <input type="hidden" name="status" value="{{ $filters['status'] }}">
        @endif
        @if($filters['tab']==='overview')<label>ترتیب تیم<select name="sort">@foreach(['customers'=>'فعالیت','overdue'=>'پیگیری معطل','pending'=>'منتظر تصمیم'] as $key=>$label)<option value="{{ $key }}" @selected($filters['sort']===$key)>{{ $label }}</option>@endforeach</select></label>@else<input type="hidden" name="sort" value="{{ $filters['sort'] }}">@endif
        <button class="sf-button sf-primary" type="submit">اعمال فیلتر</button>
    </form>
    @endif
    <p class="sf-request-error" id="sf-request-error" role="alert" hidden></p>
    @if($filters['tab']==='leads')
        @include('commercial.sales-activity.leads')
    @elseif($filters['tab']==='quota_requests')
        @include('commercial.sales-activity.quota-requests')
    @elseif($filters['tab']==='overview')
        @include('commercial.sales-activity.overview')
    @elseif($filters['tab']==='queue')
        <section class="sf-panel"><div class="sf-panel-head"><div><h2>{{ $kind==='reports'?'گزارش‌های ارتباط':'پیگیری‌های معطل' }}</h2><p>{{ $kind==='reports'?'مبنای صف: تاریخ ثبت آخرین نسخه':'مبنای صف: تاریخ موعد' }}</p></div><span class="sf-muted">{{ $num($rows->total()) }} مورد</span></div>
        <div class="sf-list">@include('commercial.sales-activity.rows')<nav class="sf-pagination">@if($rows->previousPageUrl())<a data-sf-nav href="{{ $rows->appends($base)->previousPageUrl() }}">قبلی</a>@endif <span>صفحه {{ $num($rows->currentPage()) }} از {{ $num($rows->lastPage()) }}</span> @if($rows->nextPageUrl())<a data-sf-nav href="{{ $rows->appends($base)->nextPageUrl() }}">بعدی</a>@endif</nav></div></section>
    @else
        @include('commercial.sales-activity.calendar')
    @endif
</div>
