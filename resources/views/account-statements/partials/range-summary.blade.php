<section class="asd-period" aria-label="خلاصه بازه گردش حساب">
    @unless(isset($rangeLabel))<div class="asd-period-title">{{ ($dateRange['from'] || $dateRange['to']) ? 'گردش بازه انتخاب‌شده' : 'گردش تمام دوره' }} · {{ $dateRange['from'] ? \App\Support\JalaliDate::date($dateRange['from']) : 'از ابتدا' }} تا {{ $dateRange['to'] ? \App\Support\JalaliDate::date($dateRange['to']) : 'آخرین سند' }}</div>@endunless
    <div class="asd-summary">
        <div><span>مانده ابتدای بازه</span><strong>{{ $rial($rangeTotals['opening']) }}</strong><small>{{ $balanceText($rangeTotals['opening']) }}</small></div>
        <div class="asd-summary-debt"><span>بدهکار بازه</span><strong>{{ $rial($rangeTotals['debit']) }}</strong><small>گردش مؤثر · ریال</small></div>
        <div class="asd-summary-credit"><span>بستانکار بازه</span><strong>{{ $rial($rangeTotals['credit']) }}</strong><small>گردش مؤثر · ریال</small></div>
        <div><span>مانده پایان بازه</span><strong>{{ $rial($rangeTotals['closing']) }}</strong><small>{{ $balanceText($rangeTotals['closing']) }}</small></div>
    </div>
</section>
