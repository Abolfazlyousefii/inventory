<form class="asd-range" method="get" action="{{ $rangeAction }}">
    @if(isset($rangeTab))<input type="hidden" name="tab" value="{{ $rangeTab }}">@endif
    <label for="statement-from">از تاریخ (شمسی)<input id="statement-from" class="form-control" name="from" data-jdp data-jdp-only-date dir="ltr" autocomplete="off" maxlength="10" placeholder="۱۴۰۵/۰۹/۰۱" value="{{ request('from') }}"></label>
    <label for="statement-to">تا تاریخ (شمسی)<input id="statement-to" class="form-control" name="to" data-jdp data-jdp-only-date dir="ltr" autocomplete="off" maxlength="10" placeholder="۱۴۰۵/۰۹/۳۰" value="{{ request('to') }}"></label>
    <button class="btn asd-primary" type="submit">اعمال فیلتر</button>
    <a class="btn asd-secondary" href="{{ $rangeAction }}{{ isset($rangeTab) ? '?tab='.$rangeTab : '' }}">پاک‌کردن</a>
    @if(!isset($rangeTab))
        <a class="btn asd-secondary" target="_blank" rel="noopener" href="{{ $rangeAction.'?'.http_build_query(array_merge(request()->only('from','to'), ['print'=>1])) }}">چاپ / PDF</a>
        <a class="btn asd-secondary" href="{{ $rangeAction.'?'.http_build_query(array_merge(request()->only('from','to'), ['export'=>'csv'])) }}">خروجی CSV</a>
        @if($printStatement ?? false)<button type="button" class="btn asd-primary" onclick="window.print()">چاپ گزارش</button>@endif
    @endif
</form>
