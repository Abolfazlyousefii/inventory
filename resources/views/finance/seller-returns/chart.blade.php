@php
    // Chart totals must follow the full filter set, even when only one invoice page is visible.
    $chartData = [
        'condition' => $kind,
        'summary' => $summary,
        'sellers' => array_map(fn($seller) => $seller + [
            'url' => $url(['seller_ids'=>[$seller['seller_id']]]).'#sr-invoices',
        ], $report['sellers']),
    ];
@endphp
<section id="sr-chart" class="sr-box sr-chart" aria-labelledby="sr-chart-heading" hidden>
    <script type="application/json" id="sr-chart-data">{!! \Illuminate\Support\Js::encode($chartData) !!}</script>
    <header class="sr-tools sr-chart-head">
        <h2 id="sr-chart-heading">مقایسهٔ فروشندگان</h2>
        <div class="sr-chart-modes" role="group" aria-label="معیار مقایسه">
            @foreach(['return_amount'=>'مبلغ برگشت', 'rate'=>'درصد ریالی', 'return_quantity'=>'تعداد برگشت', 'quantity_rate'=>'درصد تعدادی', 'sales'=>'مبلغ فروش'] as $metric=>$title)
                <button type="button" data-metric="{{ $metric }}" aria-pressed="{{ $loop->first?'true':'false' }}">{{ $title }}</button>
            @endforeach
        </div>
        <button id="sr-depth" type="button" aria-pressed="true" aria-label="نمای سه‌بعدی" title="تغییر بین نمای سه‌بعدی و تخت">
            <svg viewBox="0 0 24 24" aria-hidden="true"><path d="m12 2 9 5v10l-9 5-9-5V7zM3 7l9 5 9-5m-9 5v10"/></svg>
            سه‌بعدی
        </button>
    </header>
    <div class="sr-chart-body">
        <div class="sr-chart-main">
            <div class="sr-tools sr-chart-key">
                <span id="sr-unit"></span>
                <div id="sr-legend"></div>
            </div>
            <div class="sr-chart-plot" id="sr-plot">
                <div id="sr-axis" aria-hidden="true"></div>
                <div id="sr-columns" role="group" aria-label="انتخاب فروشنده برای دیدن جزئیات"></div>
            </div>
            <div class="sr-tools sr-chart-foot">
                <span>برای دیدن جزئیات، ستون فروشنده را انتخاب کنید.</span>
                <div class="sr-chart-pager">
                    <button id="sr-prev" type="button" aria-label="فروشندگان قبلی"><svg viewBox="0 0 20 20" aria-hidden="true"><path d="m8 5 5 5-5 5"/></svg></button>
                    <span id="sr-range" aria-live="polite"></span>
                    <button id="sr-next" type="button" aria-label="فروشندگان بعدی"><svg viewBox="0 0 20 20" aria-hidden="true"><path d="m12 5-5 5 5 5"/></svg></button>
                </div>
            </div>
        </div>
        <div class="sr-chart-detail" id="sr-detail" aria-live="polite" aria-atomic="true">
            <div class="sr-tools">
                <h3 id="sr-focus-title"></h3>
                <button type="button" class="sr-link" id="sr-show-all" hidden>نمای کلی</button>
            </div>
            <div class="sr-focus-value"><span id="sr-focus-label"></span><strong id="sr-focus-number"></strong></div>
            <div class="sr-ring" id="sr-ring" aria-hidden="true"></div>
            <span id="sr-mix-label"></span>
            <div id="sr-split"></div>
            <a class="sr-btn sr-compact" id="sr-drill" href="#sr-invoices">ریز فاکتورها</a>
        </div>
    </div>
</section>
