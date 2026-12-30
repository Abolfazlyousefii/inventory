<nav class="sq-tabs" aria-label="فیلتر صف">
    @foreach($tabs as $key => [$title, $value])
        <a href="{{ route('sales-workflow.index', ['filter' => $key, 'q' => $q]) }}" @if($filter === $key) aria-current="page" @endif>{{ $title }} <b>{{ $num($value) }}</b></a>
        @if($key === 'all' && !empty($canViewQuotaRequests))
            <a class="sq-quota-tab" href="{{ route('sales-workflow.index', ['filter' => 'quota']) }}" @if($filter === 'quota') aria-current="page" @endif>
                سهمیه فروش
                <b data-sales-quota-pending-count data-endpoint="{{ route('commercial.sales-activity.quota-requests.pending-count') }}"
                    @if(!$quotaPendingCount) hidden @endif>{{ $num($quotaPendingCount) }}</b>
            </a>
        @endif
    @endforeach
</nav>
