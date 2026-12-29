@php
    $fa = static fn ($value) => \App\Support\SalesActivityFormat::fa(strtr((string) $value, [
        '٠'=>'۰','١'=>'۱','٢'=>'۲','٣'=>'۳','٤'=>'۴','٥'=>'۵','٦'=>'۶','٧'=>'۷','٨'=>'۸','٩'=>'۹',
    ]));
    $qty = static fn ($value) => $fa(str_replace(',', '٬', number_format((int) $value)));
    $rows = $printData['items'];
    $buyer = $printData['customer'];
    $isDraft = $printData['documentType'] === 'preinvoice';
    $docNo = $fa($printData['number']);
    $caption = $isDraft ? 'برگه بررسی موجودی' : 'برگه جمع‌آوری و تحویل';
    $hasShowroom = $rows->contains(fn ($row) => filled($row['sourceWarehouseId'] ?? null));
    $totalQuantity = $qty($rows->sum('quantity'));
@endphp
<!doctype html>
<html lang="fa" dir="rtl">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ $caption }} · {{ $docNo }}</title>
    <style>
        @font-face { font-family:Slip;src:url("{{ asset('fonts/vazirmatn/Vazirmatn-Regular.woff2') }}") format('woff2');font-weight:400 }
        @font-face { font-family:Slip;src:url("{{ asset('fonts/vazirmatn/Vazirmatn-Bold.woff2') }}") format('woff2');font-weight:700 900 }
        @page {
            size:A4 portrait; margin:9mm 10mm 12mm;
            @bottom-right {
                content:"نسخه انبار   /   {{ $printData['numberLabel'] }} {{ preg_replace('/[^۰-۹A-Za-z-]/u', '', $docNo) }}";
                direction:rtl;text-align:right;font:8pt Slip,Tahoma,sans-serif;color:#465969;
            }
            @bottom-left {
                content:"صفحه " counter(page, persian) " از " counter(pages, persian);
                direction:rtl;text-align:left;font:8pt Slip,Tahoma,sans-serif;color:#465969;
            }
        }
        * { box-sizing:border-box }
        body { margin:0;background:#edf1f4;color:#202b33;font:9.5pt/1.5 Slip,Tahoma,sans-serif;font-variant-numeric:tabular-nums }
        .warehouse-sheet,.toolbar { margin:4mm auto;width:min(210mm,100%);background:#fff }
        .warehouse-sheet { padding:9mm 10mm 12mm;box-shadow:0 2px 10px #18394a10 }
        .toolbar { background:transparent;display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:6px;font-size:10pt }
        .toolbar .customer-copy { margin-inline-start:auto }
        .toolbar a,.toolbar button { font:inherit;text-decoration:none;padding:2mm 5mm;border-radius:1.6mm;color:#163c51;border:1px solid #bbcad2;background:#fff;cursor:pointer }
        .toolbar button { color:#fff;background:#174762;border-color:#174762 }
        header,.identity,.ref,.stats,footer { display:flex;align-items:center;gap:3mm }
        header { padding-bottom:2mm;border-bottom:1pt solid #374550;justify-content:space-between }
        h1,p { margin:0 }
        h1 { font-size:13pt;line-height:1.4 }
        .identity img { width:10mm;height:10mm;object-fit:contain;filter:grayscale(1) }
        .identity p,.ref span,.recipient span,.stats span,footer span { font-size:8pt;color:#475560 }
        .ref { text-align:left;gap:6mm }
        .ref strong { display:block;font-size:10pt;line-height:1.4 }
        .ref .serial { font-size:13pt;line-height:1.3 }
        .recipient { display:grid;grid-template-columns:1.5fr .9fr 1fr;gap:1mm 4mm;margin:2mm 0;overflow-wrap:anywhere }
        .recipient span { margin-left:2mm }
        .address { grid-column:1/-1 }
        .caution { margin:2mm 0;padding:1mm;border:.8pt solid #333;font-weight:bold;text-align:center }
        .stats { flex-wrap:wrap;border-top:.5pt solid #acb5bb;padding:1.6mm 0;gap:1mm 5mm;font-size:9pt }
        .stats strong { margin-right:1mm }
        .stats .status { margin-right:auto }
        table { width:100%;border-collapse:collapse;table-layout:fixed }
        th,td { padding:1.15mm 1mm;vertical-align:middle;border-bottom:.5pt solid #bbc3c9;text-align:center;line-height:1.4;overflow-wrap:anywhere }
        th { border-block:.7pt solid #56616b;background:#f1f3f4;font-size:8.5pt;padding-block:1.45mm }
        .row-number { width:6%;color:#48545c }
        .sku { width:19% }
        td.sku { font-size:8.5pt;unicode-bidi:isolate }
        .source { width:10% }
        .amount { width:8% }
        .control { width:12% }
        td.amount { font-size:10.5pt }
        .item { text-align:right }
        .variant,.contents { font-size:9pt;color:#374550 }
        .contents { display:block;font-size:8.5pt }
        .collection-checkbox { display:inline-block;vertical-align:middle;width:4.2mm;height:4.2mm;border:.85pt solid #36434d;border-radius:.45mm }
        .total { display:flex;align-items:center;justify-content:space-between;gap:3mm;border-top:.8pt solid #475560;padding:1.5mm 1mm }
        .total strong { font-size:10.5pt;white-space:nowrap }
        footer { align-items:stretch;margin-top:3mm;gap:5mm }
        footer div { flex:1;border-top:.6pt solid #8a9ba6;padding-top:1.2mm;min-height:15mm }
        footer span { display:inline-block;margin-right:1.5mm }
        thead { display:table-header-group }
        tr,footer,header,.recipient,.stats,.total,.end,.caution { break-inside:avoid;page-break-inside:avoid }
        header,.recipient,.stats,thead,.caution { break-after:avoid }
        .end { break-before:avoid;page-break-before:avoid }
        @media screen and (max-width:680px) {
            body { font-size:9pt }
            .toolbar { padding:0 3mm }
            .warehouse-sheet { padding:4mm 3mm }
            header,.ref,.stats { flex-wrap:wrap;gap:2mm }
            .ref { width:100%;justify-content:space-between;text-align:right }
            .recipient { grid-template-columns:1fr 1fr }
            .recipient div:first-child { grid-column:1/-1 }
            th,td,td.sku,td.amount { font-size:8pt;padding:1.5mm .6mm }
            .variant,.contents { font-size:8pt }
            footer { gap:3mm }
        }
        @media print {
            body { background:#fff;color:#161d23;print-color-adjust:exact;-webkit-print-color-adjust:exact }
            .toolbar { display:none }
            .warehouse-sheet { width:auto;margin:0;padding:0;box-shadow:none }
        }
    </style>
</head>
<body>
<nav class="toolbar" aria-label="عملیات برگه">
    <a href="{{ $printData['backUrl'] }}">بازگشت</a>
    @isset($printData['customerPrintUrl'])
        <a class="customer-copy" href="{{ $printData['customerPrintUrl'] }}">نسخه مشتری</a>
    @endisset
    <button type="button" onclick="window.print()">چاپ برگه انبار</button>
</nav>
<main class="warehouse-sheet">
    <header>
        <div class="identity">
            @if(filled($printData['logo'] ?? null))<img src="{{ $printData['logo'] }}" alt="">@endif
            <div><p>{{ $fa($printData['company']['name']) }}  /  واحد انبار</p><h1>{{ $caption }}</h1></div>
        </div>
        <div class="ref">
            <div><span>تاریخ سند</span><strong dir="ltr">{{ $fa(\App\Support\JalaliDate::date($printData['registeredAt'])) }}</strong></div>
            <div><span>{{ $printData['numberLabel'] }}</span><strong class="serial" dir="ltr">{{ $docNo }}</strong></div>
        </div>
    </header>
    @if($isDraft)<p class="caution">این پیش‌فاکتور مجوز تحویل کالا نیست.</p>@endif
    <section class="recipient" aria-label="اطلاعات گیرنده">
        <div><span>گیرنده</span><strong>{{ $fa($buyer['name'] ?: '—') }}</strong></div>
        <div><span>تماس</span><bdi dir="ltr">{{ $fa($buyer['mobile'] ?: '—') }}</bdi></div>
        <div><span>ارسال</span>{{ $fa($printData['shipping']['method'] ?: 'تعیین نشده') }}</div>
        @if(filled($buyer['address']))<div class="address"><span>نشانی</span>{{ $fa($buyer['address']) }}</div>@endif
    </section>
    <div class="stats">
        <div><span>ردیف</span> <strong>{{ $qty($rows->count()) }}</strong></div>
        <div><span>تعداد کل</span> <strong>{{ $totalQuantity }} عدد</strong></div>
        @if(filled($printData['seller']))<div><span>فروشنده</span> <strong>{{ $fa($printData['seller']) }}</strong></div>@endif
        <div class="status">{{ $fa($printData['status']) }}</div>
    </div>
    <table aria-label="فهرست اقلام انبار">
        <thead>
            <tr>
                <th class="row-number">ردیف</th>
                <th class="item">نام کالا و تنوع</th>
                <th class="sku">کد انبار</th>
                <th class="source">مبدأ</th>
                <th class="amount">تعداد</th>
                <th class="control">کنترل انبار</th>
            </tr>
        </thead>
        <tbody>
        @forelse($rows as $item)
            <tr>
                <td class="row-number">{{ $qty($loop->iteration) }}</td>
                <td class="item">
                    <strong><bdi>{{ $fa($item['productName'] ?? $item['description']) }}</bdi></strong>
                    @if(filled($item['variantDescription'] ?? '') && $item['variantDescription'] !== 'بدون تنوع')
                        <span class="variant"> / <bdi>{{ $fa($item['variantDescription']) }}</bdi></span>
                    @endif
                    @foreach($item['bundle_contents'] ?? [] as $part)
                        <span class="contents">{{ $fa($part['name']) }}@if($part['variant'] && $part['variant'] !== $part['name']) — {{ $fa($part['variant']) }}@endif × {{ $qty($part['quantity']) }} در هر بسته</span>
                    @endforeach
                </td>
                <td class="sku" dir="ltr">{{ $fa($item['inventoryCode'] ?? '—') }}</td>
                <td>@if(filled($item['sourceWarehouseId'] ?? null))<strong>شوروم</strong>@else مرکزی @endif</td>
                <td class="amount"><strong>{{ $qty($item['quantity']) }}</strong></td>
                <td><span class="collection-checkbox" aria-label="کنترل جمع‌آوری"></span></td>
            </tr>
        @empty
            <tr><td colspan="6">هیچ کالایی ثبت نشده است.</td></tr>
        @endforelse
        </tbody>
    </table>
    <section class="end">
        <div class="total">
            <span>جمع تعداد اقلام @if($hasShowroom) · مرکزی {{ $qty($rows->whereNull('sourceWarehouseId')->sum('quantity')) }} · شوروم {{ $qty($rows->whereNotNull('sourceWarehouseId')->sum('quantity')) }}@endif</span>
            <strong>{{ $totalQuantity }} عدد</strong>
        </div>
        <footer>
            <div><strong>{{ $isDraft ? 'بررسی موجودی' : 'جمع‌آوری‌کننده' }}</strong><span>نام و امضا</span></div>
            <div><strong>کنترل نهایی</strong><span>نام و امضا</span></div>
            @unless($isDraft)<div><strong>تحویل‌گیرنده</strong><span>نام، ساعت و امضا</span></div>@endunless
        </footer>
    </section>
</main>
</body>
</html>
