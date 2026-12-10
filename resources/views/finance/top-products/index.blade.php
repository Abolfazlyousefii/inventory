<x-app-layout>
    @php
        $fa = fn($value) => strtr((string)$value, ['0'=>'۰','1'=>'۱','2'=>'۲','3'=>'۳','4'=>'۴','5'=>'۵','6'=>'۶','7'=>'۷','8'=>'۸','9'=>'۹',','=>'٬']);
        $num = fn($value) => $fa(number_format($value));
    @endphp
    <x-slot name="title">کالاهای پرفروش و کم‌فروش</x-slot>
    @push('styles')
    <link rel="stylesheet" href="{{ asset('css/top-products-report.css') }}?v={{ filemtime(public_path('css/top-products-report.css')) }}">
    <link rel="stylesheet" href="{{ asset('css/top-products-dashboard.css') }}?v={{ filemtime(public_path('css/top-products-dashboard.css')) }}">
    @endpush
    <section class="tp-report" data-chart-mode="{{ $filters['sales']==='unsold'?'unsold':$filters['ranking'] }}" data-detail-url="{{ route('finance.reports.top-products.detail',request()->except('page','sales')) }}" data-index-url="{{ route('finance.reports.top-products') }}">
        <header class="tp-heading"><div><span class="tp-eyebrow">گزارش مدیریتی</span><h1>نبض فروش آریا</h1><p>{{ $fa($filters['date_from']) }} تا {{ $fa($filters['date_to']) }}</p></div>
            <div class="tp-actions"><button type="button" id="tp-filter-open">فیلتر</button><a href="{{ route('finance.reports.top-products.export',request()->except('page')+['format'=>'xlsx']) }}">اکسل</a><button type="button" id="tp-print">چاپ / PDF</button></div>
        </header>
        @if($errors->any())<div class="tp-notice" role="alert">{{ $errors->first() }}</div>@endif
        <form method="get" class="tp-period" aria-label="بازه گزارش">
            @foreach(['ranking','metric','group','category_id','seller_id','sales'] as $field)@if($filters[$field]!==null)<input type="hidden" name="{{ $field }}" value="{{ $filters[$field] }}">@endif @endforeach
            <label>بازه<select name="period" id="tp-period"><option value="month" @selected($filters['period']==='month')>ماهانه</option><option value="quarter" @selected($filters['period']==='quarter')>فصلی</option><option value="year" @selected($filters['period']==='year')>سالانه</option><option value="custom" @selected($filters['period']==='custom')>دلخواه</option></select></label>
            <label data-period-field="calendar" @if($filters['period']==='custom') hidden @endif>سال<input name="year" value="{{ $fa($filters['year']) }}" inputmode="numeric" maxlength="4" aria-label="سال شمسی"></label>
            <label data-period-field="month" @if($filters['period']!=='month') hidden @endif>ماه<select name="month">@foreach(['فروردین','اردیبهشت','خرداد','تیر','مرداد','شهریور','مهر','آبان','آذر','دی','بهمن','اسفند'] as $name)<option value="{{ $loop->iteration }}" @selected($filters['month']===$loop->iteration)>{{ $name }}</option>@endforeach</select></label>
            <label data-period-field="quarter" @if($filters['period']!=='quarter') hidden @endif>فصل<select name="quarter">@foreach(['بهار','تابستان','پاییز','زمستان'] as $name)<option value="{{ $loop->iteration }}" @selected($filters['quarter']===$loop->iteration)>{{ $name }}</option>@endforeach</select></label>
            <label data-period-field="custom" @if($filters['period']!=='custom') hidden @endif>از<input name="date_from" value="{{ $fa($filters['date_from']) }}" inputmode="numeric" dir="ltr" aria-label="از تاریخ شمسی"></label>
            <label data-period-field="custom" @if($filters['period']!=='custom') hidden @endif>تا<input name="date_to" value="{{ $fa($filters['date_to']) }}" inputmode="numeric" dir="ltr" aria-label="تا تاریخ شمسی"></label>
            <button type="submit">نمایش</button>
        </form>
        <nav class="tp-actions tp-ranking" aria-label="نوع رتبه‌بندی">
            <a href="{{ route('finance.reports.top-products', array_merge(request()->except('page'), ['ranking'=>'most','sales'=>'sold'])) }}" @if($filters['ranking']==='most'&&$filters['sales']==='sold') aria-current="page" @endif>پرفروش</a>
            <a href="{{ route('finance.reports.top-products', array_merge(request()->except('page'), ['ranking'=>'least','sales'=>'sold'])) }}" @if($filters['ranking']==='least'&&$filters['sales']==='sold') aria-current="page" @endif>کم‌فروش</a>
            @if(!$filters['seller_id']&&$report['stock_available'])<a href="{{ route('finance.reports.top-products', array_merge(request()->except('page'), ['sales'=>'unsold'])) }}" @if($filters['sales']==='unsold') aria-current="page" @endif>بدون فروش ({{ $num(count($report['unsold']??[])) }})</a>@endif
        </nav>
        <dialog id="tp-filter-dialog" aria-labelledby="tp-filter-title"><header class="tp-heading"><div><span class="tp-eyebrow">تنظیم گزارش</span><h2 id="tp-filter-title">فیلتر گزارش</h2></div><button type="button" class="tp-dialog-close" data-close-filters aria-label="بستن">×</button></header><form method="get" class="tp-filters">
            @foreach(['ranking','period','year','month','quarter','date_from','date_to','sales'] as $field)<input type="hidden" name="{{ $field }}" value="{{ $filters[$field] }}">@endforeach
            <label>رتبه‌بندی بر اساس<select name="metric"><option value="quantity" @selected($filters['metric']==='quantity')>تعداد فروش</option><option value="revenue" @selected($filters['metric']==='revenue')>مبلغ فروش</option></select></label>
            <label>نمایش<select name="group"><option value="product" @selected($filters['group']==='product')>کالا</option><option value="variant" @selected($filters['group']==='variant')>تنوع / مدل و رنگ</option></select></label>
            <label>دسته / زیر‌دسته<select name="category_id"><option value="">همهٔ دسته‌ها</option>@foreach($categories as $c)<option value="{{ $c->id }}" @selected((int)$filters['category_id']===$c->id)>{{ $c->parent_id ? '↳ ' : '' }}{{ $c->name }}</option>@endforeach</select></label>
            <label>فروشنده<select name="seller_id"><option value="">همهٔ فروشندگان</option>@foreach($sellers as $s)<option value="{{ $s->id }}" @selected((int)$filters['seller_id']===$s->id)>{{ $s->name }}</option>@endforeach</select></label>
            <div class="tp-actions"><button type="submit">نمایش گزارش</button><a href="{{ route('finance.reports.top-products') }}">ماه جاری</a></div>
        </form></dialog>
        @if($filters['category_id'] || $filters['seller_id'])<div class="tp-filter-summary">@if($filters['category_id'])<a href="{{ route('finance.reports.top-products',array_merge(request()->except('page','category_id'),['category_id'=>null])) }}">{{ $fa($categories->firstWhere('id',(int)$filters['category_id'])?->name) }} ×</a>@endif @if($filters['seller_id'])<span>{{ $fa($sellers->firstWhere('id',(int)$filters['seller_id'])?->name) }}</span>@endif</div>@endif
        <div class="tp-summary"><article><span>فروش (ریال)</span><strong>{{ $num($report['summary']['revenue']) }}</strong></article><article><span>تعداد</span><strong>{{ $num($report['summary']['quantity']) }}</strong></article><article><span>{{ $filters['group']==='product'?'کالا':'تنوع' }}</span><strong>{{ $num($report['summary']['items']) }}</strong></article></div>
        <div class="tp-live-status" id="tp-live-status" role="status" aria-live="polite" hidden></div>
        <div class="tp-management">
            <article class="tp-panel"><h2>ترکیب فروش</h2><p class="tp-section-sub">سهم دسته‌ها از {{ $filters['metric']==='quantity'?'تعداد':'مبلغ' }} فروش</p><div id="tp-donut"></div><div id="tp-category-legend"></div></article>
            <article class="tp-panel"><h2>روند فروش</h2><p class="tp-section-sub">{{ $chart['dashboard']['monthly']?'ماهانه':'روزانه' }} · مبلغ به ریال</p><div class="tp-trend-total">{{ $num($report['summary']['revenue']) }} <small>ریال</small></div><div id="tp-trend"></div></article>
        </div>
        <article class="tp-panel tp-decisions"><h2>در یک نگاه</h2><div class="tp-insights">
            <section><div class="tp-insight-heading"><h3>تمرکز فروش</h3><strong>{{ $fa($chart['dashboard']['concentration']) }}٪</strong></div><p>سهم {{ $num($chart['dashboard']['top_count']) }} {{ $filters['group']==='variant'?'تنوع':'کالای' }} اول از {{ $filters['metric']==='quantity'?'تعداد':'مبلغ' }} فروش</p></section>
            <section><div class="tp-insight-heading"><h3>بررسی تأمین</h3><strong>{{ $report['stock_available']?$num($chart['dashboard']['supply_count']):'—' }}</strong></div><p>{{ $report['stock_available']?'موجودی آزاد کمتر از یک‌چهارم تعداد فروش دوره':'موجودی مرکزی قابل تشخیص نیست' }}</p><div class="tp-insight-links">@foreach($chart['dashboard']['supply'] as $item)<button type="button" data-product="{{ $item['product_id'] }}" data-name="{{ $item['name'] }}">{{ $fa($item['name']) }}</button>@endforeach</div></section>
            <section><div class="tp-insight-heading"><h3>بررسی فروش</h3><strong>{{ $report['stock_available']?$num(count($chart['dashboard']['slow'])):'—' }}</strong></div><p>کمترین فروش دوره با موجودی آزاد مثبت</p><div class="tp-insight-links">@foreach($chart['dashboard']['slow'] as $item)<button type="button" data-product="{{ $item['product_id'] }}" data-name="{{ $item['name'] }}">{{ $fa($item['name']) }}</button>@endforeach</div></section>
        </div><p class="tp-insight-note">معیار تأمین، راهنمای بررسی است؛ زمان تأمین و فروش آینده در آن محاسبه نشده‌اند.</p></article>
        @if($filters['sales']==='unsold')<p class="tp-data-note">کالاهای دارای موجودی آزاد مرکزی که در این بازه هیچ فروش ارسال‌شده ندارند؛ مرتب‌شده بر اساس موجودی. این بخش به فروشنده نسبت داده نمی‌شود.</p>@endif
        @if($rows->total())
        <article class="tp-panel tp-main-chart">
            <header class="tp-heading"><h2>{{ $filters['sales']==='unsold'?'کالاهای بدون فروش':($filters['ranking']==='least'?'کالاهای کم‌فروش':'کالاهای پرفروش') }}</h2><nav class="tp-metric" aria-label="معیار فروش"><a href="{{ route('finance.reports.top-products',array_merge(request()->except('page'),['metric'=>'quantity'])) }}" @if($filters['metric']==='quantity') aria-current="page" @endif>تعداد</a><a href="{{ route('finance.reports.top-products',array_merge(request()->except('page'),['metric'=>'revenue'])) }}" @if($filters['metric']==='revenue') aria-current="page" @endif>مبلغ</a></nav></header>
            <p class="tp-chart-hint">{{ $filters['sales']==='unsold'?'موجودی آزاد فعلی (عدد)':($filters['metric']==='quantity'?'عدد':'ریال') }} · برای جزئیات روی کالا بزنید</p>
            <div class="tp-chart-tools"><label class="tp-search"><span class="tp-sr-only">جست‌وجوی کالا</span><input type="search" id="tp-chart-search" placeholder="جست‌وجوی کالا" autocomplete="off"></label><label class="tp-chart-size">نمایش<select id="tp-chart-size"><option value="20">۲۰ کالا</option><option value="50">۵۰ کالا</option><option value="100">۱۰۰ کالا</option></select></label></div>
            <div id="tp-bars" aria-label="نمودار رتبه‌بندی فروش"></div>
            <div class="tp-chart-footer"><span id="tp-chart-count" role="status" aria-live="polite"></span><button type="button" id="tp-load-more" aria-controls="tp-bars">نمایش بیشتر</button></div>
        </article>
        @else <div class="tp-panel tp-empty">{{ $filters['sales']==='unsold'?'کالای دارای موجودی و بدون فروش پیدا نشد.':'فروشی ثبت نشده است.' }}</div> @endif
        @if($report['undated_invoices'])<p class="tp-data-note">{{ $num($report['undated_invoices']) }} فاکتور بدون تاریخ ارسال محاسبه نشده‌اند.</p>@endif
        <details class="tp-calculation-note"><summary>درباره اعداد</summary><p>فروش ارسال‌شده بر اساس تاریخ ارسال، پس از تخفیف؛ بدون هزینه ارسال و کسر مرجوعی. موجودی، مقدار آزاد فعلی انبار مرکزی است. نمودارهای بالا و کارت‌ها، فروش کل فیلتر انتخابی را نشان می‌دهند؛ کالاهای بدون فروش جدا هستند. جست‌وجوی کالا تنها رتبه‌بندی پایین را محدود می‌کند.</p></details>
        <dialog id="tp-detail-dialog" aria-labelledby="tp-detail-title"><header class="tp-heading"><div><h2 id="tp-detail-title"></h2></div><button type="button" id="tp-close" aria-label="بستن">×</button></header><div id="tp-detail-body" aria-live="polite"></div></dialog>
    <div id="tp-tooltip" class="tp-tooltip" role="tooltip" hidden></div><script id="tp-chart-data" type="application/json">{!! json_encode($chart+['summary'=>$report['summary']],JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT|JSON_UNESCAPED_UNICODE) !!}</script></section>
    @push('scripts')<script src="{{ asset('js/top-products-report.js') }}?v={{ filemtime(public_path('js/top-products-report.js')) }}" defer></script>@endpush
</x-app-layout>
