<x-app-layout>
    @php
        $labels = \App\Support\TopProductsPresentation::class;
        $fa = fn($value) => strtr((string)$value, ['0'=>'۰','1'=>'۱','2'=>'۲','3'=>'۳','4'=>'۴','5'=>'۵','6'=>'۶','7'=>'۷','8'=>'۸','9'=>'۹',','=>'٬','.'=>'٫']);
        $num = fn($value) => $fa(number_format($value));
        $query = request()->only(['period','year','month','quarter','date_from','date_to','scope','warehouse','group','seller_id','category_id','sales','ranking','metric']);
        $link = fn($changes) => route('finance.reports.top-products', array_merge($query, $changes));
        $overview = $chart['dashboard'];
        $view = $filters['sales'];
        $speed = $view==='sold' && $filters['metric']==='velocity';
        $stockViews = !$filters['seller_id'] && $report['stock_available'];
        $metricOptions = ['buyers','quantity','revenue','days_sold'];
        if ($stockViews) $metricOptions[] = 'coverage';
        $tabs = [
            ['sold', 'فروش دوره', $report['summary']['items'], 'buyers'],
            ['velocity', 'سرعت فروش', $overview['rated_count'], 'velocity'],
        ];
        if ($stockViews) {
            $tabs[] = ['supply', 'نیازمند تأمین', count($report['supply']??[]), 'coverage'];
            $tabs[] = ['unsold', 'بدون فروش', count($report['unsold']??[]), 'quantity'];
            $tabs[] = ['stagnant', 'موجودی راکد', count($report['stagnant']??[]), 'quantity'];
        }
        $tabs[] = ['insufficient','سابقهٔ ناکافی',count($report['insufficient']??[]),'quantity'];
        $note = match($view) {
            'supply' => 'با سرعت ثبت‌شده، موجودی آزاد این اقلام حداکثر برای ۷ روز کافی است. زمان تأمین را هم در نظر بگیرید.',
            'unsold' => 'این اقلام اکنون موجودی آزاد دارند و در بازهٔ انتخابی ارسال نشده‌اند. ممکن است تازه وارد انبار شده باشند.',
            'stagnant' => 'موجودی مثبت با حداقل ۲۱ روز عرضه، پایش کامل بازه و بدون سفارش منجر به ارسال یا فروش ارسالی در دوره.',
            'insufficient' => 'برای این اقلام هنوز ۷ روز عرضه یا سابقهٔ قابل اتکای سفارش وجود ندارد. این موارد در رتبه‌بندی سرعت وارد نمی‌شوند.',
            default => $speed ? 'تعداد کالای فروخته‌شده به‌ازای هر روز قابل سفارش. حداقل ۷ روز عرضه لازم است.' : 'برای بررسی خریدهای عمده، مقایسه با دورهٔ قبل و جزئیات فاکتورها، ردیف کالا را باز کنید.',
        };
    @endphp
    <x-slot name="title">تحلیل فروش و گردش موجودی</x-slot>
    @push('styles')
    @foreach(['top-products-report','top-products-dashboard','product-turnover'] as $sheet)
        <link rel="stylesheet" href="{{ asset('css/'.$sheet.'.css') }}?v={{ filemtime(public_path('css/'.$sheet.'.css')) }}">
    @endforeach
    @endpush
    <section class="tp-report tp-turnover" data-chart-mode="{{ $view==='sold'?$filters['ranking']:$view }}"
        data-detail-url="{{ route('finance.reports.top-products.detail', $query) }}" data-index-url="{{ route('finance.reports.top-products') }}">
        <header class="tp-heading">
            <div><h1>تحلیل فروش و گردش موجودی</h1>
            <p>تاریخ ارسال از {{ $fa($filters['date_from']) }} تا {{ $fa($filters['date_to']) }} &nbsp;·&nbsp; {{ $filters['warehouse_name'] }}</p></div>
            <div class="tp-actions">
                <button type="button" id="tp-filter-open">فیلترهای بیشتر</button>
                <a href="{{ route('finance.reports.top-products.export',$query+['format'=>'xlsx']) }}">خروجی اکسل</a>
                <a id="tp-print" target="_blank" rel="noopener" href="{{ route('finance.reports.top-products.export',$query+['format'=>'print']) }}">چاپ / PDF</a>
            </div>
        </header>
        @if($errors->any())<div class="tp-notice" role="alert">{{ $errors->first() }}</div>@endif
        <form method="get" class="tp-period" aria-label="بازه و وضعیت فروش">
            @foreach(['ranking','metric','category_id','seller_id','sales','warehouse'] as $field)
                @if($filters[$field]!==null)<input type="hidden" name="{{ $field }}" value="{{ $filters[$field] }}">@endif
            @endforeach
            <label>بازه<select name="period" id="tp-period"><option value="month" @selected($filters['period']==='month')>ماهانه</option><option value="quarter" @selected($filters['period']==='quarter')>فصلی</option><option value="year" @selected($filters['period']==='year')>سالانه</option><option value="custom" @selected($filters['period']==='custom')>دلخواه</option></select></label>
            <label data-period-field="calendar" @if($filters['period']==='custom') hidden @endif>سال<input name="year" value="{{ $fa($filters['year']) }}" inputmode="numeric" maxlength="4" aria-label="سال شمسی"></label>
            <label data-period-field="month" @if($filters['period']!=='month') hidden @endif>ماه<select name="month">@foreach(['فروردین','اردیبهشت','خرداد','تیر','مرداد','شهریور','مهر','آبان','آذر','دی','بهمن','اسفند'] as $name)<option value="{{ $loop->iteration }}" @selected($filters['month']===$loop->iteration)>{{ $name }}</option>@endforeach</select></label>
            <label data-period-field="quarter" @if($filters['period']!=='quarter') hidden @endif>فصل<select name="quarter">@foreach(['بهار','تابستان','پاییز','زمستان'] as $name)<option value="{{ $loop->iteration }}" @selected($filters['quarter']===$loop->iteration)>{{ $name }}</option>@endforeach</select></label>
            <label data-period-field="custom" @if($filters['period']!=='custom') hidden @endif>از<input name="date_from" value="{{ $fa($filters['date_from']) }}" inputmode="numeric" dir="ltr" aria-label="از تاریخ شمسی"></label>
            <label data-period-field="custom" @if($filters['period']!=='custom') hidden @endif>تا<input name="date_to" value="{{ $fa($filters['date_to']) }}" inputmode="numeric" dir="ltr" aria-label="تا تاریخ شمسی"></label>

            <label>وضعیت فعلی فروش<select name="scope"><option value="active" @selected($filters['scope']==='active')>فقط فروش فعال</option><option value="all" @selected($filters['scope']==='all')>همهٔ وضعیت‌ها</option></select></label>
            <label>سطح گزارش<select name="group"><option value="product" @selected($filters['group']==='product')>کالا</option><option value="variant" @selected($filters['group']==='variant')>مدل و رنگ</option></select></label>
            <button type="submit">نمایش</button>
        </form>
        <dialog id="tp-filter-dialog" aria-labelledby="tp-filter-title">
            <header class="tp-heading"><h2 id="tp-filter-title">فیلترهای گزارش</h2><button type="button" class="tp-dialog-close" data-close-filters aria-label="بستن">×</button></header>
            <form method="get" class="tp-filters">
                @foreach(['ranking','metric','period','year','month','quarter','date_from','date_to','sales','scope','group'] as $field)
                    <input type="hidden" name="{{ $field }}" value="{{ $filters[$field] }}">
                @endforeach
                <label>انبار مبدأ<select name="warehouse">@foreach(['all'=>'انبار مرکزی و شوروم','central'=>'انبار مرکزی','showroom'=>'شوروم'] as $key=>$name)
                    <option value="{{ $key }}" @selected($key===$filters['warehouse'])>{{ $name }}</option>
                @endforeach</select></label>
            <label>دسته / زیر‌دسته<select name="category_id"><option value="">همهٔ دسته‌ها</option>@foreach($categories as $c)<option value="{{ $c->id }}" @selected((int)$filters['category_id']===$c->id)>{{ $c->parent_id ? '↳ ' : '' }}{{ $c->name }}</option>@endforeach</select></label>
            <label>فروشنده<select name="seller_id"><option value="">همهٔ فروشندگان</option>@foreach($sellers as $s)<option value="{{ $s->id }}" @selected((int)$filters['seller_id']===$s->id)>{{ $s->name }}</option>@endforeach</select></label>

                <div class="tp-actions"><button type="submit">اعمال فیلترها</button><a href="{{ route('finance.reports.top-products') }}">بازنشانی</a></div>
            </form>
        </dialog>
        @if($filters['category_id'] || $filters['seller_id'] || $filters['warehouse']!=='all')
            <div class="tp-filter-summary">
                @if($filters['category_id'])<a href="{{ $link(['category_id'=>null]) }}">{{ $categories->firstWhere('id',(int)$filters['category_id'])?->name }} ×</a>@endif
                @if($filters['seller_id'])<a href="{{ $link(['seller_id'=>null]) }}">{{ $sellers->firstWhere('id',(int)$filters['seller_id'])?->name }} ×</a>@endif
                @if($filters['warehouse']!=='all')<a href="{{ $link(['warehouse'=>'all']) }}">{{ $filters['warehouse_name'] }} ×</a>@endif
            </div>
        @endif
        <div class="tp-live-status" id="tp-live-status" role="status" aria-live="polite" hidden></div>
        <div class="tp-totals" aria-label="جمع فروش فیلترهای انتخابی">
            @foreach(['revenue'=>'فروش پس از تخفیف (ریال)','quantity'=>'تعداد فروش','invoices'=>'فاکتور ارسال‌شده','buyers'=>'مشتری متمایز'] as $field=>$label)
                <div><span>{{ $label }}</span><strong>{{ $num($report['summary'][$field]??0) }}</strong></div>
            @endforeach
        </div>
        <details class="tp-overview">
            <summary>روند و ترکیب فروش <span>سهم {{ $num($overview['top_count']) }} مورد اول از {{ $overview['metric']==='quantity'?'تعداد':'مبلغ' }} فروش &nbsp; {{ $fa($overview['concentration']) }}٪</span></summary>
            <div class="tp-management">
                <article class="tp-panel"><h2>ترکیب فروش</h2><p class="tp-section-sub">سهم دسته‌ها از {{ $overview['metric']==='quantity'?'تعداد':'مبلغ' }} فروش</p><div id="tp-donut"></div><div id="tp-category-legend"></div></article>
                <article class="tp-panel"><h2>روند فروش</h2><p class="tp-section-sub">{{ $overview['monthly']?'ماهانه':'روزانه' }} · مبلغ به ریال</p><div class="tp-trend-total">{{ $num($report['summary']['revenue']) }} <small>ریال</small></div><div id="tp-trend"></div></article>
            </div>
        </details>
        <article class="tp-panel tp-list">
            <nav class="tp-tabbar" aria-label="نمای گزارش">
                @foreach($tabs as [$key,$label,$count,$metric])
                    @php
                        $pending = ($key==='stagnant' && (!$filters['history_complete'] || $filters['observed_days']<21))
                            || (in_array($key,['velocity','supply']) && $filters['observed_days']<7);
                    @endphp
                    <a href="{{ $link(['sales'=>$key==='velocity'?'sold':$key,'ranking'=>'most','metric'=>$metric]) }}" @if(($speed?'velocity':$view)===$key) aria-current="page" @endif>
                        {{ $label }} <span @if($pending) aria-label="پایش هنوز کامل نیست" @endif>{{ $pending ? '—' : $num($count) }}</span>
                    </a>
                @endforeach
            </nav>
            <div class="tp-context">
                <span>{{ $note }}</span>
                @if($speed || in_array($view,['stagnant','supply','insufficient']))
                    <span>{{ $fa($labels::monitoring($filters)) }} @if($filters['observed_days'] && !$filters['history_complete']) · فقط روزهای دارای سابقهٔ کافی @endif</span>
                @elseif($view==='sold' && $overview['bulk_count'])
                    <span>در {{ $num($overview['bulk_count']) }} {{ $filters['group']==='product'?'کالا':'تنوع' }} بیش از نصف فروش از یک فاکتور بوده است.</span>
                @endif
            </div>
            @if($rows->total())
                <div class="tp-chart-tools">
                    <label class="tp-search"><span class="tp-sr-only">جست‌وجوی کالا</span><input type="search" id="tp-chart-search" placeholder="نام، مدل یا کد کالا" autocomplete="off"></label>
                    @if($view==='sold')
                        @if(!$speed)
                            <label>مرتب‌سازی <select id="tp-sort">
                                @foreach($metricOptions as $metric)
                                    <option value="{{ $metric }}" @selected($filters['metric']===$metric)>{{ $labels::metric($metric) }}</option>
                                @endforeach
                            </select></label>
                        @endif
                        <nav class="tp-metric" aria-label="ترتیب نمایش">
                            @foreach(['most'=>($speed?'سریع‌گردش':'بیشترین'),'least'=>($speed?'کندگردش':'کمترین')] as $key=>$text)
                                <a href="{{ $link(['ranking'=>$key]) }}" @if($filters['ranking']===$key) aria-current="page" @endif>{{ $text }}</a>
                            @endforeach
                        </nav>
                    @endif
                    <label class="tp-chart-size">نمایش<select id="tp-chart-size">@foreach([20,50,100] as $n)<option value="{{ $n }}">{{ $num($n) }}</option>@endforeach</select></label>
                </div>
                <div id="tp-bars" aria-label="مقایسه کالاها"></div>
                <div class="tp-chart-footer"><span id="tp-chart-count" role="status" aria-live="polite"></span><button type="button" id="tp-load-more" aria-controls="tp-bars">نمایش بیشتر</button></div>
            @else
                <div class="tp-empty">
                    @if((($speed || $view==='supply' || $view==='stagnant') && $filters['observed_days']<($view==='stagnant'?21:7)) || ($view==='stagnant' && !$filters['history_complete']))
                        سابقهٔ عرضه برای این ارزیابی کافی نیست. <a href="{{ $link(['sales'=>'sold','metric'=>'buyers']) }}">مشاهدهٔ فروش و مشتریان دوره</a>
                    @else
                        موردی با این فیلترها پیدا نشد.
                    @endif
                </div>
            @endif
        </article>
        @if($report['undated_invoices'])<p class="tp-data-note">{{ $num($report['undated_invoices']) }} فاکتور ارسال‌شده بدون تاریخ ارسال در محاسبه وارد نشده‌اند.</p>@endif
        <details class="tp-calculation-note"><summary>روش محاسبه و محدودیت داده‌ها</summary>
            <p>جمع بالای صفحه مربوط به کل فروش دوره با فیلترهای انتخابی است. در حالت فعال، تنها فروش کالای مجاز و تنوع فعال با اجازهٔ فروش محاسبه می‌شود، حتی اگر امروز ناموجود باشد. برای تطبیق مالی، همهٔ وضعیت‌ها را انتخاب کنید. جست‌وجوی سریع فقط فهرست روی صفحه را محدود می‌کند.</p>
            <p>مبلغ، فروش ارسال‌شده پس از تخفیف و بدون هزینهٔ ارسال است. مرجوعی قطعی مرتبط با همان ردیف جداگانه نمایش داده می‌شود. دورهٔ قبل به تعداد روزهای سپری‌شده در دورهٔ جاری محاسبه می‌شود. مشتریان با کد مشتری متمایز شده‌اند.</p>
            <p>هر ۱۵ دقیقه موجودی آزاد بررسی می‌شود. روزی که کالا حداقل یک‌بار در انبار انتخابی قابل سفارش بوده، حتی بدون فروش، یک روز عرضه است. روز جاری و روزهای ناقص کنار می‌روند. روزهای مشترک مدل‌ها یا انبارها یک‌بار شمارش می‌شوند.</p>
            <p>سرعت فروش، تعداد کالا در سفارش‌های منجر به ارسال تقسیم بر روزهای عرضهٔ پایش‌شده است. تاریخ ثبت نهایی سفارش و در نبود آن تاریخ ایجاد فاکتور مبناست. تا ۷ روز عرضه، سرعت اعلام نمی‌شود. پوشش موجودی از تقسیم موجودی آزاد فعلی بر سرعت فروش به دست می‌آید. برآورد تأمین با فیلتر فروشنده نمایش داده نمی‌شود.</p>
        </details>
        <dialog id="tp-detail-dialog" aria-labelledby="tp-detail-title"><header class="tp-heading"><div><h2 id="tp-detail-title"></h2></div><button type="button" id="tp-close" aria-label="بستن">×</button></header><div id="tp-detail-body" aria-live="polite"></div></dialog>
    <div id="tp-tooltip" class="tp-tooltip" role="tooltip" hidden></div><script id="tp-chart-data" type="application/json">{!! json_encode($chart+['summary'=>$report['summary']],JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT|JSON_UNESCAPED_UNICODE) !!}</script></section>
    @push('scripts')<script src="{{ asset('js/top-products-report.js') }}?v={{ filemtime(public_path('js/top-products-report.js')) }}" defer></script>@endpush
</x-app-layout>
