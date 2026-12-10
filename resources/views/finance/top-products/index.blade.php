<x-app-layout>
    <x-slot name="title">کالاهای پرفروش و کم‌فروش</x-slot>
    @push('styles')
    <link rel="stylesheet" href="{{ asset('css/top-products-report.css') }}?v={{ filemtime(public_path('css/top-products-report.css')) }}">
    @endpush
    <section class="tp-report" data-detail-url="{{ route('finance.reports.top-products.detail',request()->except('page')) }}">
        <header class="tp-heading"><div><span class="tp-eyebrow">گزارش مالی · فروش ارسال‌شده</span><h1>کالاهای پرفروش و کم‌فروش</h1><p>از {{ $filters['date_from'] }} تا {{ $filters['date_to'] }} · بر اساس تاریخ ارسال</p></div>
            <div class="tp-actions"><button type="button" id="tp-filter-open">فیلتر گزارش</button><a href="{{ route('finance.reports.top-products.export',request()->except('page')+['format'=>'xlsx']) }}">دریافت اکسل</a><a target="_blank" rel="noopener" href="{{ route('finance.reports.top-products.export',request()->except('page')+['format'=>'print']) }}">چاپ / PDF</a></div>
        </header>
        @if($errors->any())<div class="tp-notice" role="alert">{{ $errors->first() }}</div>@endif
        <nav class="tp-actions tp-ranking" aria-label="نوع رتبه‌بندی">
            <a href="{{ route('finance.reports.top-products', array_merge(request()->except('page'), ['ranking'=>'most'])) }}" @if($filters['ranking']==='most') aria-current="page" @endif>پرفروش‌ترین‌ها</a>
            <a href="{{ route('finance.reports.top-products', array_merge(request()->except('page'), ['ranking'=>'least'])) }}" @if($filters['ranking']==='least') aria-current="page" @endif>کم‌فروش‌ترین‌ها</a>
        </nav>
        <dialog id="tp-filter-dialog" aria-labelledby="tp-filter-title"><header class="tp-heading"><div><span class="tp-eyebrow">تنظیم نمایش گزارش</span><h2 id="tp-filter-title">فیلتر گزارش</h2></div><button type="button" class="tp-dialog-close" data-close-filters aria-label="بستن">×</button></header><form method="get" class="tp-filters">
            <input type="hidden" name="ranking" value="{{ $filters['ranking'] }}"><label>از تاریخ ارسال<input name="date_from" value="{{ $filters['date_from'] }}" placeholder="1405/07/01" dir="ltr" inputmode="numeric" required></label>
            <label>تا تاریخ ارسال<input name="date_to" value="{{ $filters['date_to'] }}" placeholder="1405/07/30" dir="ltr" inputmode="numeric" required></label>
            <label>رتبه‌بندی بر اساس<select name="metric"><option value="quantity" @selected($filters['metric']==='quantity')>تعداد فروش</option><option value="revenue" @selected($filters['metric']==='revenue')>مبلغ فروش</option></select></label>
            <label>نمایش<select name="group"><option value="product" @selected($filters['group']==='product')>کالا</option><option value="variant" @selected($filters['group']==='variant')>تنوع / مدل و رنگ</option></select></label>
            <label>دسته / زیر‌دسته<select name="category_id"><option value="">همهٔ دسته‌ها</option>@foreach($categories as $c)<option value="{{ $c->id }}" @selected((int)$filters['category_id']===$c->id)>{{ $c->parent_id ? '↳ ' : '' }}{{ $c->name }}</option>@endforeach</select></label>
            <label>فروشنده<select name="seller_id"><option value="">همهٔ فروشندگان</option>@foreach($sellers as $s)<option value="{{ $s->id }}" @selected((int)$filters['seller_id']===$s->id)>{{ $s->name }}</option>@endforeach</select></label>
            <div class="tp-actions"><button type="submit">نمایش گزارش</button><a href="{{ route('finance.reports.top-products') }}">ماه جاری</a></div>
        </form></dialog><div class="tp-filter-summary"><span>{{ $filters['metric']==='quantity'?'بر اساس تعداد فروش':'بر اساس مبلغ فروش' }}</span><span>{{ $filters['group']==='product'?'نمایش کالاها':'نمایش تنوع‌ها' }}</span>@if($filters['category_id'])<span>{{ $categories->firstWhere('id',(int)$filters['category_id'])?->name }}</span>@endif @if($filters['seller_id'])<span>{{ $sellers->firstWhere('id',(int)$filters['seller_id'])?->name }}</span>@endif</div>
        <div class="tp-summary"><article><span>مبلغ فروش کالاها</span><strong>{{ number_format($report['summary']['revenue']) }} <small>ریال</small></strong></article><article><span>تعداد فروش</span><strong>{{ number_format($report['summary']['quantity']) }} <small>عدد</small></strong></article><article><span>فاکتور ارسال‌شده</span><strong>{{ number_format($report['summary']['invoices']) }}</strong></article><article><span>{{ $filters['group']==='product'?'کالای فروخته‌شده':'تنوع فروخته‌شده' }}</span><strong>{{ number_format($report['summary']['items']) }}</strong></article></div>
        @if(!$report['stock_available'])<p class="tp-notice">موجودی انبار مرکزی در دسترس نیست.</p>@endif
        @if($report['undated_invoices'])<p class="tp-notice">{{ number_format($report['undated_invoices']) }} فاکتور بدون تاریخ ارسال در این گزارش محاسبه نشده‌اند.</p>@endif
        @if($rows->total())
        <article class="tp-panel tp-results">
            <header class="tp-heading"><div><h2>فهرست {{ $filters['ranking']==='least'?'کم‌فروش‌ترین‌ها':'پرفروش‌ترین‌ها' }}</h2><p>{{ number_format($rows->total()) }} {{ $filters['group']==='product'?'کالا':'تنوع' }} · مرتب‌شده بر اساس {{ $filters['metric']==='quantity'?'تعداد':'مبلغ' }} فروش، از {{ $filters['ranking']==='least'?'کم به زیاد':'زیاد به کم' }}</p></div></header>
            <div class="tp-table-wrap"><table class="tp-table"><thead><tr><th scope="col">رتبه</th><th scope="col">کالا{{ $filters['group']==='variant'?' / تنوع':'' }}</th><th scope="col">تعداد فروش</th><th scope="col">مبلغ فروش (ریال)</th><th scope="col">موجودی فعلی</th><th scope="col">جزئیات</th></tr></thead><tbody>
            @foreach($rows as $row)
                <tr><td data-label="رتبه">{{ number_format($rows->firstItem()+$loop->index) }}</td><td data-label="کالا" class="tp-product-cell"><strong>{{ $row['name'] }}</strong>@if($row['variant_name'])<small>{{ $row['variant_name'] }}</small>@endif</td><td data-label="تعداد فروش">{{ number_format($row['quantity']) }}</td><td data-label="مبلغ فروش (ریال)">{{ number_format($row['revenue']) }}</td><td data-label="موجودی فعلی">{{ $row['stock']===null?'—':number_format($row['stock']) }}</td><td data-label="جزئیات"><button type="button" class="tp-row-detail" data-product-detail="{{ $row['product_id'] }}" data-product-name="{{ $row['name'] }}" aria-label="جزئیات فروش {{ $row['name'] }}">مشاهده</button></td></tr>
            @endforeach
            </tbody></table></div>
            <div class="tp-pagination">{{ $rows->links() }}</div>
        </article>
        <details class="tp-optional-chart"><summary>نمایش نمودار ۱۰ مورد اول</summary><article class="tp-panel"><div id="tp-bars" aria-label="نمودار رتبه‌بندی فروش"></div></article></details>
        @else <div class="tp-panel tp-empty">در این بازه و فیلترها، فروش ارسال‌شده‌ای وجود ندارد.</div> @endif
        <details class="tp-calculation-note"><summary>مبنای محاسبه گزارش</summary><p>فقط فاکتورهای ارسال‌شده در بازه انتخابی محاسبه می‌شوند. مبلغ فروش پس از تخفیف و بدون هزینه ارسال و کسر مرجوعی است. موجودی، مقدار آزاد فعلی انبار مرکزی است و مربوط به پایان بازه نیست. کالاهای بدون فروش در فهرست کم‌فروش‌ها نمایش داده نمی‌شوند.</p></details>
        <dialog id="tp-detail-dialog" aria-labelledby="tp-detail-title"><header class="tp-heading"><div><span class="tp-eyebrow">جزئیات فروش در بازهٔ انتخابی</span><h2 id="tp-detail-title"></h2></div><button type="button" id="tp-close" aria-label="بستن">×</button></header><div id="tp-detail-body" aria-live="polite"></div></dialog>
    <div id="tp-tooltip" class="tp-tooltip" role="tooltip" hidden></div></section>
    @push('scripts')<script id="tp-chart-data" type="application/json">{!! json_encode($chart+['summary'=>$report['summary']],JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT|JSON_UNESCAPED_UNICODE) !!}</script><script src="{{ asset('js/top-products-report.js') }}?v={{ filemtime(public_path('js/top-products-report.js')) }}" defer></script>@endpush
</x-app-layout>
