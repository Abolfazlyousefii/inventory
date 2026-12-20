@php
    $fa = static fn ($value) => strtr((string) $value, ['0'=>'۰','1'=>'۱','2'=>'۲','3'=>'۳','4'=>'۴','5'=>'۵','6'=>'۶','7'=>'۷','8'=>'۸','9'=>'۹',','=>'٬','.'=>'٫']);
    $num = static fn ($value) => $fa(number_format($value));
    $percent = static fn ($value) => $value === null ? '—' : $fa(number_format($value, 2)).'٪';
    $summary = $report['summary'];
    $period = $fa($filters['date_from']).' تا '.$fa($filters['date_to']);
    $conditions = ['healthy' => 'سالم', 'damaged' => 'معیوب', 'unknown' => 'نامشخص'];
    $summaries = ['seller' => [...$report['sellers'], ['seller' => 'جمع کل'] + $summary]];
    if (count($report['months'] ?? []) > 1) {
        $summaries['month'] = $report['months'];
    }
@endphp
<!doctype html>
<html lang="fa" dir="rtl">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>فروش و برگشت فروشندگان | {{ $period }}</title>
    <link rel="stylesheet" href="{{ asset('css/Vazirmatn.css') }}">
    <style>
        @page { size: A4 landscape; margin: 11mm; }
        body { margin: 20px auto; max-width: 1150px; padding: 0 16px; background: #fff; color: #141414; font: 10pt/1.65 Vazirmatn,Tahoma,sans-serif; }
        nav, header, .meta { display: flex; align-items: center; flex-wrap: wrap; gap: 5px 22px; }
        nav { margin-bottom: 22px; }
        nav button { font: inherit; background: #fff; border: 1px solid; padding: 5px 18px; border-radius: 4px; cursor: pointer; }
        header { justify-content: space-between; border-bottom: 1.5pt solid; padding-bottom: 7px; }
        h1 { margin: 0; font-size: 15pt; }
        p { margin: 6px 0; font-size: 9pt; }
        .meta { margin: 8px 0; overflow-wrap: anywhere; }
        .table-wrap { overflow-x: auto; margin: 20px 0; }
        table { border-collapse: collapse; width: 100%; min-width: 1010px; table-layout: fixed; }
        th, td { padding: 5px 3px; text-align: center; line-height: 1.5; border-bottom: .5pt solid #bbb; }
        th { border-block: 1pt solid; font-size: 8.5pt; }
        td { white-space: nowrap; font-size: 9pt; font-variant-numeric: tabular-nums; }
        .section th { text-align: right; border: 0; font-size: 11pt; padding-block: 0 8px; }
        .section span { margin-inline-start: 14px; font-size: 8.5pt; font-weight: normal; }
        .text { text-align: right; white-space: normal; overflow-wrap: anywhere; }
        .identifier { white-space: normal; overflow-wrap: anywhere; }
        small { display: block; font-size: 8pt; color: #444; }
        .total td { border-block: 1pt solid; font-weight: bold; }
        .empty { text-align: center; margin: 12mm 0; }
        @media print {
            body { margin: 0; padding: 0; max-width: none; color: #000; }
            nav { display: none; }
            .table-wrap { overflow: visible; }
            table { min-width: 0; }
            thead { display: table-header-group; }
            tr { break-inside: avoid; }
        }
    </style>
</head>
<body>
<nav aria-label="تنظیمات چاپ">
    <button id="print" type="button">چاپ / ذخیره PDF</button>
    @if($report['invoices'])
        <label><input type="checkbox" data-section="invoices"> افزودن ریز فاکتورهای فروش</label>
        @if($summary['returned_count'])
            <label><input type="checkbox" data-section="returns"> افزودن اقلام برگشتی</label>
        @endif
    @endif
</nav>
<header>
    <h1>فروش و برگشت فروشندگان</h1>
    <strong>تاریخ فاکتور از {{ $period }}</strong>
</header>
<div class="meta">
    <span>فروشنده · {{ $filters['seller_name'] }}</span>
    <span>{{ $filters['status_label'] }}</span>
    <span>وضعیت برگشت · {{ $filters['condition_label'] }}</span>
    <span>{{ $filters['invoice_filter_label'] }}</span>
    @if(filled($filters['q'] ?? null))<span>جست‌وجو · <bdi>{{ $filters['q'] }}</bdi></span>@endif
</div>
@if($report['invoices'])
    <p>مبالغ به ریال و تعدادها به عدد هستند. هر برگشت به فاکتور فروش اصلی نسبت داده شده است. درصدها از تقسیم مبلغ یا تعداد برگشت انتخابی بر مبلغ یا تعداد فروش محاسبه می‌شوند.</p>
    @foreach($summaries as $group => $rows)
    <div class="table-wrap">
        <table aria-label="{{ $group === 'seller' ? 'خلاصه فروشندگان' : 'خلاصه ماهانه' }}">
            <thead>
            <tr>
                <th class="text" style="width: 14%">{{ $group === 'seller' ? 'فروشنده' : 'ماه فاکتور' }}</th>
                <th style="width: 5%">تعداد<br>فاکتور</th>
                <th style="width: 6%">فاکتور دارای<br>برگشت</th>
                <th style="width: 15%">مبلغ فاکتورها</th>
                <th>تعداد<br>فروش</th>
                <th>تعداد<br>برگشت</th>
                <th style="width: 14%">مبلغ برگشت</th>
                <th>درصد<br>ریالی</th>
                <th>درصد<br>تعدادی</th>
                <th style="width: 15%">مبلغ پس از برگشت</th>
            </tr>
            </thead>
            <tbody>
            @foreach($rows as $row)
                <tr @class(['total' => $group === 'seller' && $loop->last])>
                    <td class="text">{{ $group === 'seller' ? $row['seller'] : $fa($row['month']) }}</td>
                    <td>{{ $num($row['count']) }}</td>
                    <td>{{ $num($row['returned_count']) }}</td>
                    <td>{{ $num($row['sales']) }}</td>
                    <td>{{ $num($row['quantity']) }}</td>
                    <td>{{ $num($row['return_quantity']) }}</td>
                    <td><strong>{{ $num($row['return_amount']) }}</strong></td>
                    <td>{{ $percent($row['rate']) }}</td>
                    <td>{{ $percent($row['quantity_rate']) }}</td>
                    <td><bdi>{{ $num($row['net']) }}</bdi></td>
                </tr>
            @endforeach
            </tbody>
        </table>
    </div>
    @endforeach
    <div class="meta">
        <strong>از مبلغ فاکتورها، {{ $num($summary['shipped']) }} ریال ارسال شده است.</strong>
        @foreach($conditions as $key => $label)
            @if($summary[$key.'_amount'])
                <span>برگشت {{ $label }} · {{ $num($summary[$key.'_amount']) }} ریال</span>
            @endif
        @endforeach
    </div>
    <div class="table-wrap" id="invoices" hidden>
        <table aria-label="فاکتورهای فروش">
            <thead>
            <tr class="section"><th colspan="9">فاکتورهای فروش <span>{{ $period }} · {{ $filters['condition_label'] }} · مبالغ به ریال</span></th></tr>
            <tr>
                <th style="width: 10%">شماره و تاریخ</th>
                <th class="text" style="width: 18%">مشتری و فروشنده</th>
                <th style="width: 11%">وضعیت فاکتور</th>
                <th style="width: 14%">مبلغ فاکتور</th>
                <th>تعداد فروش</th>
                <th>تعداد برگشت</th>
                <th style="width: 13%">مبلغ برگشت</th>
                <th>درصد ریالی</th>
                <th style="width: 14%">پس از برگشت</th>
            </tr>
            </thead>
            <tbody>
            @foreach($report['invoices'] as $invoice)
                <tr>
                    <td class="identifier"><bdi dir="ltr">{{ $fa($invoice['number']) }}</bdi><small dir="ltr">{{ $fa($invoice['date']) }}</small></td>
                    <td class="text">{{ $invoice['customer'] }}<small>{{ $invoice['seller'] }}</small></td>
                    <td class="identifier">{{ $invoice['status'] }}</td>
                    <td>{{ $num($invoice['sales']) }}</td>
                    <td>{{ $num($invoice['quantity']) }}</td>
                    <td>{{ $num($invoice['return_quantity']) }}</td>
                    <td>{{ $num($invoice['return_amount']) }}</td>
                    <td>{{ $percent($invoice['rate']) }}</td>
                    <td><bdi>{{ $num($invoice['net']) }}</bdi></td>
                </tr>
            @endforeach
            </tbody>
        </table>
    </div>
    @if($summary['returned_count'])
        <div class="table-wrap" id="returns" hidden>
            <table aria-label="اقلام برگشتی">
                <thead>
                <tr class="section"><th colspan="8">اقلام برگشتی <span>فاکتورهای {{ $period }} · {{ $filters['condition_label'] }} · مبالغ به ریال</span></th></tr>
                <tr>
                    <th style="width: 10%">فاکتور فروش</th>
                    <th class="text" style="width: 18%">مشتری و فروشنده</th>
                    <th style="width: 16%">سند و تاریخ برگشت</th>
                    <th class="text" style="width: 21%">کالا و تنوع</th>
                    <th>وضعیت کالا</th>
                    <th>تعداد ردیف<br>فروش اصلی</th>
                    <th>تعداد<br>برگشت</th>
                    <th style="width: 14%">مبلغ برگشت</th>
                </tr>
                </thead>
                <tbody>
                @foreach($report['invoices'] as $invoice)
                    @foreach($invoice['returns'] as $line)
                        <tr>
                            <td class="identifier"><bdi dir="ltr">{{ $fa($invoice['number']) }}</bdi><small dir="ltr">{{ $fa($invoice['date']) }}</small></td>
                            <td class="text">{{ $invoice['customer'] }}<small>{{ $invoice['seller'] }}</small></td>
                            <td class="identifier">{{ $line['source'] === 'legacy' ? 'حواله' : 'سند' }} <bdi dir="ltr">{{ $fa($line['number']) }}</bdi><small dir="ltr">{{ $fa($line['date']) }}</small></td>
                            <td class="text">{{ $line['product'] }}<small>{{ $line['variant'] }}</small></td>
                            <td>{{ $conditions[$line['condition']] ?? 'نامشخص' }}</td>
                            <td>{{ isset($line['sold_quantity']) ? $num($line['sold_quantity']) : '—' }}</td>
                            <td>{{ $num($line['quantity']) }}</td>
                            <td>{{ $num($line['amount']) }}</td>
                        </tr>
                    @endforeach
                @endforeach
                </tbody>
            </table>
        </div>
    @endif
@else
    <p class="empty">فاکتوری با این شرایط پیدا نشد.</p>
@endif
<script>
    document.querySelectorAll('[data-section]').forEach(control => {
        control.addEventListener('change', () => {
            document.getElementById(control.dataset.section).hidden = !control.checked;
        });
    });
    document.getElementById('print').addEventListener('click', async () => {
        if (document.fonts) await document.fonts.ready;
        window.print();
    });
</script>
</body>
</html>
