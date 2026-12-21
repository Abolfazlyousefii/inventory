@php
    use App\Support\TopProductsPresentation as Presentation;
    $fa = static fn ($value) => strtr((string) $value, ['0'=>'۰','1'=>'۱','2'=>'۲','3'=>'۳','4'=>'۴','5'=>'۵','6'=>'۶','7'=>'۷','8'=>'۸','9'=>'۹',','=>'٬','.'=>'٫']);
    $number = static fn ($value, $precision = 0) => $value === null ? '—' : $fa($precision
        ? rtrim(rtrim(number_format($value, $precision), '0'), '.')
        : number_format($value));
    $rows = $report['rows'];
    $mode = $filters['sales'] ?? 'sold';
    $unsold = in_array($mode, ['unsold', 'stagnant'], true);
    $label = Presentation::title($filters);
    if (!isset($filters['scope']) && $mode === 'sold') {
        $label = ($filters['ranking'] ?? 'most') === 'least' ? 'کالاهای کم‌فروش' : 'کالاهای پرفروش';
    }
    $metric = $filters['metric'];
    $showShare = in_array($metric, ['quantity', 'revenue'], true) && $mode === 'sold';
    $hasHistory = !empty($filters['observed_days']) || in_array($metric, ['velocity', 'coverage'], true);
    $hasPhotos = (bool) array_filter(array_column($rows, 'image_path'));
    $showStatus = ($filters['scope'] ?? 'active') === 'all';
@endphp
<!doctype html>
<html lang="fa" dir="rtl">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>تحلیل فروش و گردش موجودی | {{ $label }}</title>
    <link rel="stylesheet" href="{{ asset('css/Vazirmatn.css') }}">
    <style>
        @page { size: A4 landscape; margin: 10mm 11mm 12mm; }
        body { margin: 24px auto; padding: 0 16px; max-width: 1180px; color: #111; background: #fff; font: 10pt/1.65 Vazirmatn,Tahoma,sans-serif; }
        nav, header, .meta { display: flex; align-items: center; flex-wrap: wrap; gap: 4px 20px; }
        nav { margin-bottom: 20px; }
        button { font: inherit; background: white; border: 1px solid; border-radius: 4px; padding: 4px 18px; cursor: pointer; }
        header { justify-content: space-between; border-bottom: 1.5pt solid; padding-bottom: 5px; }
        h1 { font-size: 15pt; line-height: 1.6; margin: 0; }
        .meta { margin-top: 6px; font-size: 9pt; }
        p { margin: 4px 0; font-size: 8.5pt; }
        table { width: 100%; margin-top: 12px; table-layout: fixed; border-collapse: collapse; }
        th, td { padding: 4px 3px; text-align: center; border-bottom: .5pt solid #bbb; }
        th { border-block: 1pt solid #111; line-height: 1.45; font-size: 8.5pt; }
        td { font-size: 9pt; line-height: 1.5; white-space: nowrap; font-variant-numeric: tabular-nums; }
        tr, img { break-inside: avoid; }
        .name { text-align: right; overflow-wrap: anywhere; white-space: normal; }
        .name small { font-size: 8pt; display: inline-block; margin-inline-start: 4px; max-width: 100%; }
        .name img { display: none; width: 9mm; height: 9mm; object-fit: contain; filter: grayscale(1); margin-inline-end: 2mm; float: right; }
        .photos .name img[src] { display: block; }
        [data-sorted] { font-weight: bold; }
        .no-data { margin: 12mm 0; text-align: center; }
        @media print {
            body { margin: 0; padding: 0; max-width: none; color: black; }
            nav { display: none; }
            thead { display: table-header-group; }
        }
    </style>
</head>
<body>
<nav>
    <button id="print" type="button">چاپ / ذخیره PDF</button>
    @if($hasPhotos)<label><input id="photos" type="checkbox"> نمایش تصویر کالا</label>@endif
</nav>
<header>
    <h1>تحلیل فروش و گردش موجودی</h1>
    <strong>{{ $label }} · {{ $fa($filters['date_from']) }} تا {{ $fa($filters['date_to']) }}</strong>
</header>
<div class="meta">
    <span>{{ $filters['warehouse_name'] ?? 'انبار مرکزی' }}</span>
    <span>{{ Presentation::scope($filters) }}</span>
    <span>{{ ($filters['group'] ?? 'product') === 'product' ? 'به تفکیک کالا' : 'به تفکیک مدل و رنگ' }}</span>
    <span>دستهٔ منتخب · {{ $filters['category_name'] ?? 'همه' }}</span>
    <span>فروشنده · {{ $filters['seller_name'] ?? 'همه' }}</span>
    <span>{{ Presentation::order($filters) }}</span>
</div>
<div class="meta">
    <strong>{{ $number(count($rows)) }} ردیف</strong>
    @if(!$unsold)
        <span>مجموع فروش این فهرست <strong>{{ $number(array_sum(array_column($rows, 'quantity'))) }} عدد</strong></span>
        <span><strong>{{ $number(array_sum(array_column($rows, 'revenue'))) }} ریال</strong> پس از تخفیف، پیش از کسر مرجوعی و بدون هزینهٔ ارسال</span>
    @endif
</div>
<p>{{ $fa(Presentation::monitoring($filters)) }} @if($filters['observed_days'] ?? 0) · @endif
    @if($hasHistory)مبنای سرعت، تاریخ سفارش‌های ارسال‌شده و حداقل ۷ روز عرضه در روزهای پایش‌شده است.@endif
    خط تیره یعنی دادهٔ قابل اتکا در دسترس نیست.
</p>
@if($report['undated_invoices'] ?? 0)
    <p>{{ $number($report['undated_invoices']) }} فاکتور بدون تاریخ ارسال در کل سوابق این فیلترها از محاسبه کنار گذاشته شد.</p>
@endif
@if(count($rows))
<table>
    <thead>
        <tr>
            <th style="width: 3%">ردیف</th>
            <th class="name" style="width: {{ $unsold ? 40 : 24 }}%">کالا و تنوع</th>
            @unless($unsold)
                <th>تعداد<br>فروش</th>
                <th style="width: 14%">مبلغ فروش<br>ریال</th>
                @if($showShare)<th>سهم از {{ $metric === 'quantity' ? 'تعداد' : 'مبلغ' }}<br>درصد</th>@endif
                <th>تعداد<br>مشتری</th>
                <th>تعداد<br>فاکتور</th>
                <th>روزهای<br>ارسال</th>
                <th>سهم بزرگ‌ترین<br>فاکتور (٪)</th>
            @endunless
            <th>موجودی<br>آزاد فعلی</th>
            @if($hasHistory)<th>روزهای<br>قابل سفارش</th>@endif
            @if($unsold || !$hasHistory)
                <th>فروش دورهٔ قبل<br>عدد</th>
                @unless($unsold)<th>مرجوعی مرتبط<br>عدد</th>@endunless
            @else
                <th>سرعت فروش<br>عدد در روز</th>
                <th>پوشش موجودی<br>روز</th>
            @endif
        </tr>
    </thead>
    <tbody>
    @foreach($rows as $r)
        <tr>
            <td>{{ $number($loop->iteration) }}</td>
            <td class="name">
                @if($r['image_path'] ?? null)
                    <img alt="" data-src="{{ route('finance.reports.top-products.image', $r['product_id']) }}">
                @endif
                <bdi>{{ $r['name'] }}</bdi>
                @if(!empty($r['variant_name'])) · <bdi>{{ $r['variant_name'] }}</bdi>@endif
                <small>
                    @if(!empty($r['code']))<bdi dir="ltr">{{ $r['code'] }}</bdi>@endif
                    @if($showStatus && isset($r['is_active'])) {{ $r['is_active'] ? 'فعال' : 'غیرفعال' }} @endif
                </small>
            </td>
            @unless($unsold)
                <td @if($metric === 'quantity') data-sorted @endif>{{ $number($r['quantity']) }}</td>
                <td @if($metric === 'revenue') data-sorted @endif>{{ $number($r['revenue']) }}</td>
                @if($showShare)<td>{{ $number($r['share'] ?? null, 2) }}</td>@endif
                <td @if($metric === 'buyers') data-sorted @endif>{{ $number($r['buyers'] ?? null) }}</td>
                <td>{{ $number($r['invoice_count'] ?? null) }}</td>
                <td @if($metric === 'days_sold') data-sorted @endif>{{ $number($r['days_sold'] ?? null) }}</td>
                <td>{{ $number($r['largest_share'] ?? null, 1) }}</td>
            @endunless
            <td>{{ $number($r['stock'] ?? null) }}</td>
            @if($hasHistory)<td>{{ $number($r['available_days'] ?? null) }}</td>@endif
            @if($unsold || !$hasHistory)
                <td>{{ $number($r['previous_quantity'] ?? null) }}</td>
                @unless($unsold)<td>{{ $number($r['return_qty'] ?? null) }}</td>@endunless
            @else
                <td @if($metric === 'velocity') data-sorted @endif>{{ $number($r['velocity'] ?? null, 2) }}</td>
                <td @if($metric === 'coverage') data-sorted @endif>{{ $number($r['coverage'] ?? null, 1) }}</td>
            @endif
        </tr>
    @endforeach
    </tbody>
</table>
@else
    <p class="no-data">ردیفی با این شرایط پیدا نشد.</p>
@endif
<script>
    const pictures = document.getElementById('photos');
    pictures?.addEventListener('change', () => {
        document.body.classList.toggle('photos', pictures.checked);
        if (pictures.checked) {
            document.querySelectorAll('img[data-src]:not([src])').forEach(image => image.src = image.dataset.src);
        }
    });
    async function printReport() {
        if (document.fonts) await document.fonts.ready;
        if (pictures?.checked) await Promise.allSettled(Array.from(document.images, image => image.decode()));
        window.print();
    }
    document.getElementById('print').addEventListener('click', printReport);
    window.addEventListener('load', printReport, {once: true});
</script>
</body>
</html>
