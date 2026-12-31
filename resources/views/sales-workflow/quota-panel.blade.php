@php
    $num = [\App\Support\SalesActivityFormat::class, 'number'];
    $updatedAt = \App\Support\SalesActivityFormat::fa(now()->format('H:i:s'));
@endphp
<section id="sf-panel" class="sw-sheet" data-sf-refresh-url="{{ request()->fullUrl() }}" data-sf-fetched="{{ $updatedAt }}">
    <div class="sq-toolbar">
        @include('sales-workflow.queue-tabs')
        <div class="sf-refresh">
            <span id="sf-freshness" role="status">به‌روز شده در {{ $updatedAt }}</span>
            <button type="button" class="sf-button sf-icon-button" data-sf-refresh aria-label="تازه‌سازی سهمیه">↻</button>
        </div>
    </div>
    <p class="sf-request-error" id="sf-request-error" role="alert" hidden></p>
    @include('commercial.sales-activity.quota-requests')
</section>
