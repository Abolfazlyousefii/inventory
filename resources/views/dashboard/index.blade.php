@extends('layouts.app')
@section('title', 'میز کار من')
@push('styles')
<link rel="stylesheet" href="{{ asset('css/dashboard-workspace.css') }}?v={{ filemtime(public_path('css/dashboard-workspace.css')) }}">
<link rel="stylesheet" href="{{ asset('css/dashboard-personal.css') }}?v={{ filemtime(public_path('css/dashboard-personal.css')) }}">
@endpush
@section('content')
@php
    $fa = static fn ($value) => strtr((string) $value, array_combine(range(0, 9), preg_split('//u', '۰۱۲۳۴۵۶۷۸۹', -1, PREG_SPLIT_NO_EMPTY)));
    $cardsByRoute = collect($workspaceCards)->keyBy('route');
    $personalCards = collect($workspaceLayout['selected'])->map(fn ($id) => $cardsByRoute->get($id))->filter();
    $mainAction = collect($mobileWorkNav ?? [])->firstWhere('primary', true);
@endphp
<div class="workspace workspace-personal" id="personal-workspace" data-preferences-url="{{ route('dashboard.preferences.update') }}">
    <header class="workspace-heading">
        <div class="wp-welcome">
            <h1>سلام، <bdi>{{ $userName }}</bdi></h1>
            <time datetime="{{ today()->toDateString() }}">
                @include('dashboard.partials.workspace-icon', ['icon' => 'calendar'])
                {{ $fa($todayDateLabel) }}
            </time>
        </div>
        <div class="wp-head-actions">
            <button type="button" class="wp-button" data-wp-open="tools">
                @include('dashboard.partials.workspace-icon', ['icon' => 'tools'])
                همهٔ ابزارها
            </button>
            @if($mainAction)
                <a class="wp-button wp-primary wp-main-action" href="{{ $mainAction['url'] }}">
                    @include('dashboard.partials.workspace-icon', ['icon' => $mainAction['icon']])
                    {{ $mainAction['label'] }}
                </a>
            @endif
        </div>
    </header>
    <div class="wp-layout">
    <div class="wp-agenda">
    @include('dashboard.partials.correspondence-popup', ['popup' => $correspondencePopup])
    @if(isset($siteFollowUps) && ($siteFollowUps->isNotEmpty() || $siteFollowUps->previousPageUrl()))
        <details class="wp-sales" id="site-follow-ups" @if($siteFollowUps->currentPage() > 1) open @endif>
            <summary>سفارش‌های سایت با مسئولیت من <span>مشاهدهٔ فاکتورها</span></summary>
            @foreach($siteFollowUps as $siteInvoice)
                <div class="d-flex flex-wrap gap-2 justify-content-between align-items-center border-top py-2 small">
                    <span>فاکتور <bdi>{{ $fa($siteInvoice->uuid) }}</bdi> · سفارش <bdi>{{ $fa($siteInvoice->external_order_id) }}</bdi></span>
                    <strong>{{ $siteInvoice->customer_name }}</strong>
                    <span>{{ \App\Models\Invoice::statusLabels()[$siteInvoice->status] ?? 'در حال بررسی' }}</span>
                </div>
            @endforeach
            @if($siteFollowUps->hasPages())
                <nav aria-label="صفحه‌های سفارش‌های سایت" class="d-flex gap-3">
                    @if($previous = $siteFollowUps->previousPageUrl())<a href="{{ $previous }}#site-follow-ups">قبلی</a>@endif
                    @if($next = $siteFollowUps->nextPageUrl())<a href="{{ $next }}#site-follow-ups">بعدی</a>@endif
                </nav>
            @endif
        </details>
    @endif
    @if(count($workspaceAttention))
        <section class="wp-attention" aria-label="کارهای نیازمند اقدام">
            @foreach($workspaceAttention as $item)
                <a href="{{ $item['url'] }}">
                    @include('dashboard.partials.workspace-icon', ['icon' => 'attention'])
                    <b>{{ $fa(number_format($item['count'])) }}</b>
                    <span>{{ $item['title'] }}</span>
                    @include('dashboard.partials.workspace-icon', ['icon' => 'arrow'])
                </a>
            @endforeach
        </section>
    @endif
    @if(isset($callTasks))
        @include('dashboard.partials.call-tasks')
    @endif
    </div>
    <section class="wp-shortcuts" aria-labelledby="wp-shortcut-heading">
        <div class="wp-section-heading">
            <h2 id="wp-shortcut-heading">میانبرهای من <small id="wp-count">{{ $fa($personalCards->count()) }}</small></h2>
            <button type="button" class="wp-text-button" data-wp-open="edit">
                @include('dashboard.partials.workspace-icon', ['icon' => 'customize'])
                شخصی‌سازی
            </button>
        </div>
        <nav class="workspace-grid" id="wp-grid" aria-label="دسترسی‌های من">
            @foreach($personalCards as $card)
                @include('dashboard.partials.workspace-card', ['card' => $card])
            @endforeach
        </nav>
        <div class="wp-empty" id="wp-empty" @if($personalCards->isNotEmpty()) hidden @endif>
            <button type="button" class="wp-button" data-wp-open="edit">افزودن میانبر</button>
        </div>
    </section>
    <div class="wp-extras">
    @if($sellerMonthSummary)
        <details class="wp-sales">
            <summary>
                @include('dashboard.partials.workspace-icon', ['icon' => 'chart'])
                عملکرد فروش من
                <span>{{ $sellerMonthSummary['month_label'] }}</span>
                @include('dashboard.partials.workspace-icon', ['icon' => 'chevron'])
            </summary>
            @include('dashboard.partials.seller-monthly-sales')
        </details>
    @endif
    @include('stock-thresholds.widget')
    </div>
    </div>
    <template id="wp-card-templates">@foreach($workspaceCards as $card)@include('dashboard.partials.workspace-card', ['card' => $card])@endforeach</template>
    <script id="wp-data" type="application/json">{!! json_encode(['catalog' => $workspaceCards, 'selected' => $workspaceLayout['selected'], 'defaults' => $workspaceLayout['defaults']], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE) !!}</script>
    <dialog id="wp-drawer" class="wp-drawer" aria-labelledby="wp-drawer-title"><header class="wp-drawer-head"><div><small>میز کار، به سلیقهٔ شما</small><h2 id="wp-drawer-title">شخصی‌سازی میانبرها</h2></div><button type="button" class="wp-icon-button" id="wp-close" aria-label="بستن بدون ذخیره" autofocus>×</button></header>
        <div class="wp-drawer-scroll"><p class="wp-help" id="wp-help">میانبرها را انتخاب کنید و ترتیبشان را تغییر دهید.</p>
            <section id="wp-chosen-section"><h3>میانبرهای انتخاب‌شده <span id="wp-chosen-count"></span></h3><div id="wp-chosen"></div><p class="wp-help">با کشیدن یا دکمه‌های بالا و پایین مرتب کنید.</p></section>
            <h3 id="wp-catalog-title">افزودن ابزار</h3><label class="wp-search"><span class="visually-hidden">جستجوی ابزار</span><input id="wp-search" type="search" placeholder="نام ابزار را جستجو کنید…" autocomplete="off"></label><div class="wp-filters" id="wp-filters" aria-label="دسته‌بندی ابزارها"></div><div id="wp-catalog"></div>
        </div><footer class="wp-drawer-footer"><p id="wp-error" class="wp-error" role="alert" hidden></p><div id="wp-edit-actions"><button type="button" class="wp-text-button" id="wp-reset">چیدمان پیش‌فرض</button><div><button type="button" class="wp-button" id="wp-cancel">انصراف</button><button type="button" class="wp-button wp-primary" id="wp-save">ذخیرهٔ چیدمان</button></div></div><small id="wp-storage-note">چیدمان در حساب شما و روی همهٔ دستگاه‌ها نگه داشته می‌شود.</small></footer>
    </dialog><div class="wp-toast" id="wp-toast" role="status" hidden></div>
</div>
@endsection
@push('scripts')
<script src="{{ asset('js/dashboard-personal.js') }}?v={{ filemtime(public_path('js/dashboard-personal.js')) }}" defer></script>
@endpush
