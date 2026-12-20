@php
    $digits = ['0'=>'۰','1'=>'۱','2'=>'۲','3'=>'۳','4'=>'۴','5'=>'۵','6'=>'۶','7'=>'۷','8'=>'۸','9'=>'۹',','=>'٬','-'=>'−'];
    $number = fn ($value) => strtr(number_format((int) $value), $digits);
    $isCategory = $document->type === 'category';
    $scope = $document->scope_name ?: ($isCategory ? $document->category?->name : ($rows->first()?->product_name_snapshot ?: $document->product?->name));
@endphp
<!doctype html>
<html lang="fa" dir="rtl">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <title>سند انبارگردانی {{ $document->document_number }}</title>
    <style>
        @font-face{font-family:Vazirmatn;src:url('{{ asset('fonts/vazirmatn/Vazirmatn-Regular.woff2') }}') format('woff2');font-weight:400;font-display:swap}
        @font-face{font-family:Vazirmatn;src:url('{{ asset('fonts/vazirmatn/Vazirmatn-Bold.woff2') }}') format('woff2');font-weight:700;font-display:swap}
        *{box-sizing:border-box}
        body{margin:0;background:#f3f5f7;color:#18232a;font:13px/1.65 Vazirmatn,Tahoma,sans-serif}
        .toolbar,.sheet{max-width:210mm;margin-inline:auto}
        .toolbar{display:flex;flex-wrap:wrap;gap:8px;align-items:center;padding:12px 0}
        .toolbar a,.toolbar button{font:inherit;text-decoration:none;background:#fff;color:#18232a;border:1px solid #aeb8bf;border-radius:6px;padding:5px 12px;cursor:pointer}
        .toolbar button{font-weight:700;border-color:#26363e}
        .sheet{background:#fff;padding:11mm;box-shadow:0 2px 12px #172c4318}
        header{display:flex;justify-content:space-between;align-items:start;gap:10px;border-bottom:1px solid #65737d;padding-bottom:7px}
        h1{font-size:21px;margin:0;line-height:1.35}p{margin:0}
        .brand,.hint,.row-note{color:#4b575e}
        .meta,.totals{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:4px 10px;margin:9px 0}
        .meta div,.totals div{display:flex;flex-wrap:wrap;gap:0 5px}
        dt,dd{margin:0}dd{font-weight:700;overflow-wrap:anywhere}
        .totals{border-block:1px solid #aeb8bf;padding:6px 0}
        .table-wrap{overflow:auto}
        table{width:100%;border-collapse:collapse;table-layout:fixed}
        col.variant{width:40%}col.code{width:21%}
        th,td{border-bottom:1px solid #b9c3c9;padding:4px 5px;text-align:right;overflow-wrap:anywhere}
        th{background:#f4f6f7;font-size:.92em}td{padding-block:3px}
        th.num,td.num{text-align:center}.num{font-variant-numeric:tabular-nums}
        .row-note{display:block;font-size:.9em}.hint{margin-top:7px;font-size:.9em}
        @media screen and (max-width:820px){.toolbar{padding-inline:10px}.sheet{padding:14px}}
        @media screen and (max-width:520px){.meta,.totals{grid-template-columns:repeat(2,minmax(0,1fr))}table{min-width:450px}}
        @page{size:A4 portrait;margin:11mm}
        @media print{
            body{background:#fff;color:#000;font-size:9.5pt;line-height:1.4}
            .toolbar{display:none}.sheet{padding:0;max-width:none;box-shadow:none}.table-wrap{overflow:visible}
            h1{font-size:15pt}.meta,.totals{margin:5pt 0;gap:2pt 6pt}
            th,td{padding:2pt 4pt;border-color:#999}th{background:#fff;border-block:1px solid #555}
            thead{display:table-header-group}tr,header,.totals{break-inside:avoid}
        }
    </style>
</head>
<body>
    <nav class="toolbar" aria-label="گزینه‌های چاپ">
        <button type="button" onclick="window.print()">چاپ / ذخیره PDF</button>
        <a href="{{ route('stock-count-documents.view', ['stockCountDocument'=>$document, 'print'=>1, 'all_rows'=>$allRows ? 0 : 1]) }}">{{ $allRows ? 'نمایش فشرده' : 'همهٔ ردیف‌های شمارش‌شده' }}</a>
        <a href="{{ route('stock-count-documents.view', $document) }}">بازگشت به سند</a>
    </nav>
    <main class="sheet">
        <header>
            <div><p class="brand">آریا گستر</p><h1>سند انبارگردانی</h1></div>
            <div><strong><bdi>{{ $document->document_number }}</bdi></strong><p>اعمال‌شده</p></div>
        </header>
        <dl class="meta">
            <div><dt>{{ $isCategory ? 'محدوده' : 'کالا' }}</dt><dd>{{ $scope ?: '—' }}</dd></div>
            <div><dt>انبار</dt><dd>{{ $document->warehouse?->name ?? '—' }}</dd></div>
            <div><dt>تاریخ سند</dt><dd><bdi>{{ strtr(\App\Support\JalaliDate::date($document->document_date), $digits) }}</bdi></dd></div>
            <div><dt>ثبت‌کننده</dt><dd>{{ $document->creator?->name ?? '—' }}</dd></div>
            <div><dt>تعداد تنوع شمارش‌شده</dt><dd>{{ $number($document->counted_count) }}</dd></div>
        </dl>
        <dl class="totals" aria-label="جمع کل سند">
            <div><dt>جمع شمارش واقعی</dt><dd>{{ $number($document->total_actual) }}</dd></div>
            <div><dt>جمع افزایش</dt><dd>{{ $number($document->total_increase) }}</dd></div>
            <div><dt>جمع کاهش</dt><dd>{{ $number($document->total_decrease) }}</dd></div>
        </dl>
        <div class="table-wrap">
            <table aria-label="ردیف‌های سند انبارگردانی">
                <colgroup><col class="variant"><col class="code"><col><col><col></colgroup>
                <thead><tr><th>{{ $isCategory ? 'کالا / تنوع' : 'تنوع' }}</th><th>کد تنوع</th><th class="num">فیزیکی مبنا</th><th class="num">شمارش</th><th class="num">اختلاف</th></tr></thead>
                <tbody>
                    @forelse($rows as $item)
                        <tr>
                            <td>@if($isCategory && $item->product_name_snapshot)<strong>{{ $item->product_name_snapshot }}</strong><br>@endif{{ $item->variant_name_snapshot ?: '—' }}@if($item->description)<span class="row-note">{{ $item->description }}</span>@endif</td>
                            <td><bdi>{{ $item->sku_snapshot ?: '—' }}</bdi></td>
                            <td class="num">{{ $number($item->expected_physical_at_start) }}</td>
                            <td class="num"><strong>{{ $number($item->actual_quantity) }}</strong></td>
                            <td class="num"><bdi>{{ $item->difference_quantity > 0 ? '+' : '' }}{{ $number($item->difference_quantity) }}</bdi></td>
                        </tr>
                    @empty
                        <tr><td colspan="5">{{ $omittedRows ? 'همهٔ ردیف‌های شمارش‌شده صفر و بدون اختلاف‌اند.' : 'ردیف شمارش‌شده‌ای در سند وجود ندارد.' }}</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        @if($omittedRows > 0)<p class="hint">{{ $number($omittedRows) }} ردیف با شمارش صفر و بدون اختلاف در نمای فشرده نمایش داده نشده است.</p>@endif
        @if($document->description)<p class="hint">توضیحات سند {{ $document->description }}</p>@endif
    </main>
</body>
</html>
