@php
    // Chart totals must follow the full filter set, even when only one invoice page is visible.
    $metricLabels = ['return_amount'=>'مبلغ برگشت', 'rate'=>'درصد ریالی', 'return_quantity'=>'تعداد برگشت', 'quantity_rate'=>'درصد تعدادی', 'sales'=>'مبلغ فروش'];
    $chartData = [
        'condition' => $kind,
        'summary' => $summary,
        'sellers' => array_map(fn($seller) => $seller + [
            'url' => $url(['seller_ids'=>[$seller['seller_id']]]).'#sr-invoices',
            'print' => $export('print', ['seller_ids'=>[$seller['seller_id']]]),
            'xlsx' => $export('xlsx', ['seller_ids'=>[$seller['seller_id']]]),
        ], $report['sellers']),
    ];
@endphp
<div class="sr-chart">
    <script type="application/json" id="sr-chart-data">{!! \Illuminate\Support\Js::encode($chartData) !!}</script>
    <section id="sr-chart" aria-label="نمودار مقایسهٔ فروشندگان" hidden>
        <header class="sr-tools sr-chart-head">
            <div class="sr-chart-modes" role="group" aria-label="معیار مقایسه">
                @foreach($metricLabels as $metric=>$title)
                    <button type="button" data-metric="{{ $metric }}" aria-pressed="{{ $loop->first?'true':'false' }}">{{ $title }}</button>
                @endforeach
            </div>
            <select id="sr-metric" aria-label="معیار مقایسه">
                @foreach($metricLabels as $metric=>$title)
                    <option value="{{ $metric }}">{{ $title }}</option>
                @endforeach
            </select>
            <button id="sr-depth" type="button" aria-pressed="true" aria-label="نمای سه‌بعدی" title="تغییر بین نمای سه‌بعدی و تخت">
                <svg viewBox="0 0 24 24" aria-hidden="true"><path d="m12 2 9 5v10l-9 5-9-5V7zM3 7l9 5 9-5m-9 5v10"/></svg>
                سه‌بعدی
            </button>
        </header>
        <div class="sr-chart-main">
            <div class="sr-tools sr-chart-key">
                <span id="sr-unit"></span>
                <div id="sr-legend"></div>
            </div>
            <div class="sr-chart-plot" id="sr-plot">
                <div id="sr-axis" aria-hidden="true"></div>
                <div id="sr-columns" role="group" aria-label="ریز فاکتورهای هر فروشنده"></div>
            </div>
            <div class="sr-tools sr-chart-foot">
                <span>برای دیدن ریز فاکتورها، روی ستون فروشنده بزنید.</span>
                <div class="sr-chart-pager">
                    <button id="sr-prev" type="button" aria-label="فروشندگان قبلی"><svg viewBox="0 0 20 20" aria-hidden="true"><path d="m8 5 5 5-5 5"/></svg></button>
                    <span id="sr-range" aria-live="polite"></span>
                    <button id="sr-next" type="button" aria-label="فروشندگان بعدی"><svg viewBox="0 0 20 20" aria-hidden="true"><path d="m12 5-5 5 5 5"/></svg></button>
                </div>
            </div>
        </div>
    </section>
    <section id="sr-detail" aria-labelledby="sr-focus-title" hidden>
        <div class="sr-tools sr-inset">
            <h2 id="sr-focus-title" tabindex="-1"></h2>
            <button type="button" class="sr-link" id="sr-show-all">بازگشت به جدول</button>
        </div>
        <div class="sr-detail-body">
            <div class="sr-detail-stats">
                <dl>
                    <div><dt>فروش</dt><dd id="sr-sales"></dd></div>
                    <div><dt>مبلغ {{ $returnLabel }}</dt><dd id="sr-return-amount"></dd></div>
                    <div><dt>فروش پس از کسر {{ $returnLabel }}</dt><dd id="sr-net"></dd></div>
                    <div><dt>درصد ریالی برگشت</dt><dd id="sr-rate"></dd></div>
                    <div><dt>تعداد کالاهای برگشتی</dt><dd id="sr-units"></dd></div>
                    <div><dt>فاکتورهای دارای برگشت</dt><dd id="sr-returned"></dd></div>
                    <div><dt>فاکتورهای ارسال‌شده</dt><dd id="sr-sent"></dd></div>
                </dl>
                <a class="sr-btn sr-primary" id="sr-drill" href="#sr-invoices">ریز فاکتورها</a>
            </div>
            <div class="sr-mix">
                <h3 id="sr-mix-label"></h3>
                <div class="sr-ring" id="sr-ring" aria-hidden="true"></div>
                <div id="sr-split"></div>
            </div>
        </div>
    </section>
</div>
