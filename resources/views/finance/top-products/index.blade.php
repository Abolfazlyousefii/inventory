<x-app-layout>
    @php
        $fa = fn($value) => strtr((string)$value, ['0'=>'۰','1'=>'۱','2'=>'۲','3'=>'۳','4'=>'۴','5'=>'۵','6'=>'۶','7'=>'۷','8'=>'۸','9'=>'۹',','=>'٬']);
        $num = fn($value) => $fa(number_format($value));
    @endphp
    <x-slot name="title">کالاهای پرفروش و کم‌فروش</x-slot>
    @push('styles')
    <link rel="stylesheet" href="{{ asset('css/top-products-report.css') }}?v={{ filemtime(public_path('css/top-products-report.css')) }}">
    @endpush
    <section class="tp-report" data-chart-mode="{{ $filters['ranking'] }}" data-detail-url="{{ route('finance.reports.top-products.detail',request()->except('page')) }}">
        <header class="tp-heading"><div><h1>فروش کالاها</h1><p>{{ $fa($filters['date_from']) }} تا {{ $fa($filters['date_to']) }}</p></div>
            <div class="tp-actions"><button type="button" id="tp-filter-open">فیلتر</button><a href="{{ route('finance.reports.top-products.export',request()->except('page')+['format'=>'xlsx']) }}">اکسل</a><a target="_blank" rel="noopener" href="{{ route('finance.reports.top-products.export',request()->except('page')+['format'=>'print']) }}">چاپ / PDF</a></div>
        </header>
        @if($errors->any())<div class="tp-notice" role="alert">{{ $errors->first() }}</div>@endif
        <form method="get" class="tp-period" aria-label="بازه گزارش">
            @foreach(['ranking','metric','group','category_id','seller_id'] as $field)@if($filters[$field]!==null)<input type="hidden" name="{{ $field }}" value="{{ $filters[$field] }}">@endif @endforeach
            <label>بازه<select name="period" id="tp-period"><option value="month" @selected($filters['period']==='month')>ماهانه</option><option value="quarter" @selected($filters['period']==='quarter')>فصلی</option><option value="year" @selected($filters['period']==='year')>سالانه</option><option value="custom" @selected($filters['period']==='custom')>دلخواه</option></select></label>
            <label data-period-field="calendar" @if($filters['period']==='custom') hidden @endif>سال<input name="year" value="{{ $fa($filters['year']) }}" inputmode="numeric" maxlength="4" aria-label="سال شمسی"></label>
            <label data-period-field="month" @if($filters['period']!=='month') hidden @endif>ماه<select name="month">@foreach(['فروردین','اردیبهشت','خرداد','تیر','مرداد','شهریور','مهر','آبان','آذر','دی','بهمن','اسفند'] as $name)<option value="{{ $loop->iteration }}" @selected($filters['month']===$loop->iteration)>{{ $name }}</option>@endforeach</select></label>
            <label data-period-field="quarter" @if($filters['period']!=='quarter') hidden @endif>فصل<select name="quarter">@foreach(['بهار','تابستان','پاییز','زمستان'] as $name)<option value="{{ $loop->iteration }}" @selected($filters['quarter']===$loop->iteration)>{{ $name }}</option>@endforeach</select></label>
            <label data-period-field="custom" @if($filters['period']!=='custom') hidden @endif>از<input name="date_from" value="{{ $fa($filters['date_from']) }}" inputmode="numeric" dir="ltr" aria-label="از تاریخ شمسی"></label>
            <label data-period-field="custom" @if($filters['period']!=='custom') hidden @endif>تا<input name="date_to" value="{{ $fa($filters['date_to']) }}" inputmode="numeric" dir="ltr" aria-label="تا تاریخ شمسی"></label>
            <button type="submit">نمایش</button>
        </form>
        <nav class="tp-actions tp-ranking" aria-label="نوع رتبه‌بندی">
            <a href="{{ route('finance.reports.top-products', array_merge(request()->except('page'), ['ranking'=>'most'])) }}" @if($filters['ranking']==='most') aria-current="page" @endif>پرفروش</a>
            <a href="{{ route('finance.reports.top-products', array_merge(request()->except('page'), ['ranking'=>'least'])) }}" @if($filters['ranking']==='least') aria-current="page" @endif>کم‌فروش</a>
        </nav>
        <dialog id="tp-filter-dialog" aria-labelledby="tp-filter-title"><header class="tp-heading"><div><span class="tp-eyebrow">تنظیم گزارش</span><h2 id="tp-filter-title">فیلتر گزارش</h2></div><button type="button" class="tp-dialog-close" data-close-filters aria-label="بستن">×</button></header><form method="get" class="tp-filters">
            @foreach(['ranking','period','year','month','quarter','date_from','date_to'] as $field)<input type="hidden" name="{{ $field }}" value="{{ $filters[$field] }}">@endforeach
            <label>رتبه‌بندی بر اساس<select name="metric"><option value="quantity" @selected($filters['metric']==='quantity')>تعداد فروش</option><option value="revenue" @selected($filters['metric']==='revenue')>مبلغ فروش</option></select></label>
            <label>نمایش<select name="group"><option value="product" @selected($filters['group']==='product')>کالا</option><option value="variant" @selected($filters['group']==='variant')>تنوع / مدل و رنگ</option></select></label>
            <label>دسته / زیر‌دسته<select name="category_id"><option value="">همهٔ دسته‌ها</option>@foreach($categories as $c)<option value="{{ $c->id }}" @selected((int)$filters['category_id']===$c->id)>{{ $c->parent_id ? '↳ ' : '' }}{{ $c->name }}</option>@endforeach</select></label>
            <label>فروشنده<select name="seller_id"><option value="">همهٔ فروشندگان</option>@foreach($sellers as $s)<option value="{{ $s->id }}" @selected((int)$filters['seller_id']===$s->id)>{{ $s->name }}</option>@endforeach</select></label>
            <div class="tp-actions"><button type="submit">نمایش گزارش</button><a href="{{ route('finance.reports.top-products') }}">ماه جاری</a></div>
        </form></dialog>
        @if($filters['category_id'] || $filters['seller_id'])<div class="tp-filter-summary">@if($filters['category_id'])<span>{{ $fa($categories->firstWhere('id',(int)$filters['category_id'])?->name) }}</span>@endif @if($filters['seller_id'])<span>{{ $fa($sellers->firstWhere('id',(int)$filters['seller_id'])?->name) }}</span>@endif</div>@endif
        <div class="tp-summary"><article><span>فروش (ریال)</span><strong>{{ $num($report['summary']['revenue']) }}</strong></article><article><span>تعداد</span><strong>{{ $num($report['summary']['quantity']) }}</strong></article><article><span>{{ $filters['group']==='product'?'کالا':'تنوع' }}</span><strong>{{ $num($report['summary']['items']) }}</strong></article></div>
        @if($rows->total())
        <article class="tp-panel tp-main-chart">
            <header class="tp-heading"><h2>{{ $filters['ranking']==='least'?'کم‌فروش':'پرفروش' }}</h2><nav class="tp-metric" aria-label="معیار فروش"><a href="{{ route('finance.reports.top-products',array_merge(request()->except('page'),['metric'=>'quantity'])) }}" @if($filters['metric']==='quantity') aria-current="page" @endif>تعداد</a><a href="{{ route('finance.reports.top-products',array_merge(request()->except('page'),['metric'=>'revenue'])) }}" @if($filters['metric']==='revenue') aria-current="page" @endif>مبلغ</a></nav></header>
            <p class="tp-chart-hint">{{ $filters['metric']==='quantity'?'عدد':'ریال' }} · برای جزئیات روی کالا بزنید</p>
            <div class="tp-chart-tools"><label class="tp-search"><span class="tp-sr-only">جست‌وجوی کالا</span><input type="search" id="tp-chart-search" placeholder="جست‌وجوی کالا" autocomplete="off"></label><label class="tp-chart-size">نمایش<select id="tp-chart-size"><option value="20">۲۰ کالا</option><option value="50">۵۰ کالا</option><option value="100">۱۰۰ کالا</option></select></label></div>
            <div id="tp-bars" aria-label="نمودار رتبه‌بندی فروش"></div>
            <div class="tp-chart-footer"><span id="tp-chart-count" role="status" aria-live="polite"></span><button type="button" id="tp-load-more" aria-controls="tp-bars">نمایش بیشتر</button></div>
        </article>
        @else <div class="tp-panel tp-empty">فروشی ثبت نشده است.</div> @endif
        @if($report['undated_invoices'])<p class="tp-data-note">{{ $num($report['undated_invoices']) }} فاکتور بدون تاریخ ارسال محاسبه نشده‌اند.</p>@endif
        <details class="tp-calculation-note"><summary>درباره اعداد</summary><p>فروش ارسال‌شده، پس از تخفیف؛ بدون هزینه ارسال و کسر مرجوعی. کالاهای بدون فروش در رتبه‌بندی نیستند. موجودی، مقدار آزاد فعلی انبار مرکزی است.</p></details>
        <dialog id="tp-detail-dialog" aria-labelledby="tp-detail-title"><header class="tp-heading"><div><h2 id="tp-detail-title"></h2></div><button type="button" id="tp-close" aria-label="بستن">×</button></header><div id="tp-detail-body" aria-live="polite"></div></dialog>
    <div id="tp-tooltip" class="tp-tooltip" role="tooltip" hidden></div></section>
    @push('scripts')<script id="tp-chart-data" type="application/json">{!! json_encode($chart+['summary'=>$report['summary']],JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT|JSON_UNESCAPED_UNICODE) !!}</script><script src="{{ asset('js/top-products-report.js') }}?v={{ filemtime(public_path('js/top-products-report.js')) }}" defer></script>@endpush
</x-app-layout>
