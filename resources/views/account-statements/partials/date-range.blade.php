@php
    $statementToolbar = !isset($rangeTab);
    $rangeError = $statementToolbar && ($errors->has('from') || $errors->has('to'));
    $fromInput = $statementToolbar ? ($rangeError ? old('from', $appliedRange['from'] ?? '') : ($appliedRange['from'] ?? '')) : request('from');
    $toInput = $statementToolbar ? ($rangeError ? old('to', $appliedRange['to'] ?? '') : ($appliedRange['to'] ?? '')) : request('to');
@endphp
@if($statementToolbar)
<div class="asd-report-toolbar" aria-label="ابزار گزارش گردش حساب" data-statement-toolbar>
    <div class="asd-range-anchor">
        <button type="button" class="btn asd-secondary asd-range-toggle" id="statement-range-toggle" aria-expanded="{{ $rangeError ? 'true' : 'false' }}" aria-controls="statement-range-panel">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="3" y="5" width="18" height="16" rx="2"/><path d="M16 3v4M8 3v4M3 10h18"/></svg>
            <span>بازه زمانی: {{ $rangeLabel }}</span>
            <svg class="asd-range-chevron" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" aria-hidden="true"><path d="m6 9 6 6 6-6"/></svg>
        </button>
        <div class="asd-range-panel" id="statement-range-panel" {{ $rangeError ? '' : 'hidden' }}>
@endif
<form class="asd-range" method="get" action="{{ $rangeAction }}">
    @if(isset($rangeTab))<input type="hidden" name="tab" value="{{ $rangeTab }}">@endif
    <label for="statement-from">از تاریخ (شمسی)<input id="statement-from" class="form-control" name="from" data-jdp data-jdp-only-date dir="ltr" autocomplete="off" maxlength="10" placeholder="۱۴۰۵/۰۹/۰۱" value="{{ is_string($fromInput) ? $fromInput : '' }}" @if($rangeError && $errors->has('from'))aria-invalid="true"@endif></label>
    <label for="statement-to">تا تاریخ (شمسی)<input id="statement-to" class="form-control" name="to" data-jdp data-jdp-only-date dir="ltr" autocomplete="off" maxlength="10" placeholder="۱۴۰۵/۰۹/۳۰" value="{{ is_string($toInput) ? $toInput : '' }}" @if($rangeError && $errors->has('to'))aria-invalid="true"@endif></label>
    <button class="btn asd-primary" type="submit">اعمال فیلتر</button>
    <a class="btn asd-secondary" href="{{ $rangeAction }}{{ isset($rangeTab) ? '?tab='.$rangeTab : '' }}">پاک کردن</a>
</form>
@if($statementToolbar)
        </div>
    </div>
    @if($appliedRange)<a class="btn asd-secondary asd-clear-range" href="{{ $rangeAction }}">حذف فیلتر</a>@endif
    <div class="asd-report-actions">
        <a class="btn asd-secondary" target="_blank" rel="noopener" href="{{ route('account-statements.show', ['customer' => $customer] + $appliedRange + ['print' => 1]) }}"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M6 9V3h12v6M6 17H4a2 2 0 0 1-2-2v-4a2 2 0 0 1 2-2h16a2 2 0 0 1 2 2v4a2 2 0 0 1-2 2h-2"/><path d="M6 14h12v7H6z"/></svg>چاپ</a>
        <a class="btn asd-secondary" href="{{ route('account-statements.show', ['customer' => $customer] + $appliedRange + ['export' => 'xlsx']) }}"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 3v12m-5-5 5 5 5-5M4 16v4h16v-4"/></svg>اکسل</a>
    </div>
</div>
@endif
