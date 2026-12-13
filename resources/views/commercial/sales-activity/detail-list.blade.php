<div data-sf-fragment>
<h2 class="sf-detail-title">{{ $title }}</h2><p class="sf-muted">{{ $basis }}</p>
<p class="sf-detail-count">@if($unique!==null){{ \App\Support\SalesActivityFormat::number($unique) }} مشتری یکتا · @endif {{ \App\Support\SalesActivityFormat::number($rows->total()) }} {{ $kind==='reports'?'ارتباط':($kind==='documents'?'سند':'پیگیری') }}</p>
<div class="sf-list">@include('commercial.sales-activity.rows')</div>
<nav class="sf-pagination">@if($rows->previousPageUrl())<a data-sf-open href="{{ $rows->previousPageUrl() }}">قبلی</a>@endif <span>صفحه {{ \App\Support\SalesActivityFormat::number($rows->currentPage()) }} از {{ \App\Support\SalesActivityFormat::number($rows->lastPage()) }}</span> @if($rows->nextPageUrl())<a data-sf-open href="{{ $rows->nextPageUrl() }}">بعدی</a>@endif</nav>
</div>
