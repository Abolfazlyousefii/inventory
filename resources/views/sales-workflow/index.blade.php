@extends('layouts.app')
@section('title', 'صف مدیر فروش')
@push('styles')
    <link rel="stylesheet" href="{{ asset('css/sales-workflow.css') }}?v={{ filemtime(public_path('css/sales-workflow.css')) }}">
    <link rel="stylesheet" media="screen" href="{{ asset('css/sales-queue-theme.css') }}?v={{ filemtime(public_path('css/sales-queue-theme.css')) }}">
@endpush
@section('content')
@php
    $fa = static fn ($value) => \App\Support\SalesActivityFormat::fa(\App\Support\PhoneNormalizer::normalizeDigits((string) $value));
    $num = static fn ($value) => $fa(number_format($value, 0, '.', '٬'));
    $canCreate = \App\Support\PageAccessCatalog::userCan(auth()->user(), 'page.sales.preinvoices');
    $archive = $filter === 'archive';
    $tabs = ['all'=>['در انتظار بررسی', $counts->total], 'returned'=>['برگشت از مالی', $counts->returned_count],
             'urgent'=>['کمتر از ۲ ساعت', $counts->urgent_count], 'archive'=>['بایگانی', $counts->archive_count]];
@endphp
<div class="sales-queue" dir="rtl">
    <header class="sw-header">
        <h2>پیش‌فاکتورهای فروش</h2>
        @if($canCreate)
            <a class="sw-link" href="{{ route('preinvoice.create') }}">
                <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path d="M12 5v14M5 12h14"/></svg>
                ثبت پیش‌فاکتور
            </a>
        @endif
    </header>
    <section class="sw-sheet">
        <div class="sq-toolbar">
            <nav class="sq-tabs" aria-label="فیلتر صف">
                @foreach($tabs as $key => [$title, $value])
                    <a href="{{ route('sales-workflow.index', ['filter' => $key, 'q' => $q]) }}" @if($filter === $key) aria-current="page" @endif>{{ $title }} <b>{{ $num($value) }}</b></a>
                @endforeach
            </nav>
            <form action="{{ route('sales-workflow.index') }}" method="GET" role="search">
                <input type="hidden" name="filter" value="{{ $filter }}">
                <input type="search" name="q" value="{{ $fa($q) }}" maxlength="120" placeholder="شماره، نام مشتری یا موبایل" aria-label="جست‌وجو در صف مدیر فروش">
                @if($q !== '')<a class="sw-link" href="{{ route('sales-workflow.index', ['filter'=>$filter]) }}">پاک کردن</a>@endif
                <button class="sw-link" type="submit" aria-label="جست‌وجو">
                    <svg width="19" height="19" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" aria-hidden="true"><circle cx="10.5" cy="10.5" r="7"/><path d="m16 16 5 5"/></svg>
                </button>
            </form>
        </div>
        @if($orders->count())
            <div class="sq-frame">
                <table class="sq-table" aria-label="{{ $tabs[$filter][0] }}">
                    <thead><tr>
                        <th>شماره</th><th>مشتری</th><th>ثبت‌کننده</th><th>تعداد</th><th>مبلغ (ریال)</th>
                        <th>{{ $archive ? 'وضعیت و آخرین تغییر' : 'مهلت بررسی' }}</th><th><span class="visually-hidden">عملیات</span></th>
                    </tr></thead>
                    <tbody>
                    @foreach($orders as $order)
                        @php
                            $last = collect($order->sales_history)->last();
                            $urgent = !$archive && $order->stock_frozen_until->lte($deadline);
                            $minutes = $archive ? 0 : max(0, (int) ceil(($order->stock_frozen_until->timestamp - now()->timestamp) / 60));
                            $note = $fa($last['note'] ?? $order->description ?? '');
                        @endphp
                        <tr>
                            <td data-label="شماره" class="sq-number">
                                @if($archive){{ $fa($order->uuid) }}
                                @else<a href="{{ route('sales-workflow.show', $order) }}">{{ $fa($order->uuid) }}</a>@endif
                            </td>
                            <td class="sq-name"><strong>{{ $fa($order->customer_name) }}</strong>
                                @if(!$archive && $order->sales_terms)<span class="sq-return">برگشت از مالی</span>@endif
                                @if($note !== '')<span class="sq-note" title="{{ $note }}">{{ \Illuminate\Support\Str::limit($note, 140) }}</span>@endif
                            </td>
                            <td data-label="ثبت‌کننده">{{ $fa($order->creator?->name ?: $order->seller?->name) }}</td>
                            <td data-label="تعداد">{{ $num($order->items_sum_quantity ?? 0) }}</td>
                            <td data-label="مبلغ (ریال)"><bdi class="sq-amount">{{ $num($order->total_price) }}</bdi></td>
                            @if($archive)
                                <td data-label="وضعیت" class="sq-deadline"><div>{{ $fa($order->status_label) }}<small>{{ $fa(\App\Support\JalaliDate::dateTime($order->updated_at)) }}</small></div></td>
                                <td><button class="sw-link" type="button" data-history-open="sq-history-{{ $order->id }}">تاریخچه</button>
                                    @include('sales-workflow.history', ['dialogId'=>'sq-history-'.$order->id,'history'=>array_reverse($order->sales_history ?? [])])
                                </td>
                            @else
                                <td data-label="مهلت بررسی" class="sq-deadline {{ $urgent ? 'is-urgent' : '' }}">
                                    <div><strong>{{ intdiv($minutes,60) ? $num(intdiv($minutes,60)).' ساعت و ' : '' }}{{ $num($minutes%60) }} دقیقه</strong>
                                    <small>{{ $fa(\App\Support\JalaliDate::dateTime($order->stock_frozen_until)) }}</small></div>
                                </td>
                                <td><a class="sw-link sq-open" href="{{ route('sales-workflow.show', $order) }}">تعیین شرایط
                                    <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path d="M15 5l-7 7 7 7"/></svg>
                                </a></td>
                            @endif
                        </tr>
                    @endforeach
                    </tbody>
                </table>
            </div>
            @if($orders->hasPages())
                <nav class="sq-pages" aria-label="صفحه‌های صف">
                    @if($orders->previousPageUrl())<a href="{{ $orders->previousPageUrl() }}">قبلی</a>@endif
                    <span>صفحهٔ {{ $num($orders->currentPage()) }} از {{ $num($orders->lastPage()) }}</span>
                    @if($orders->nextPageUrl())<a href="{{ $orders->nextPageUrl() }}">بعدی</a>@endif
                </nav>
            @endif
        @else
            <div class="sq-empty">
                <h3>{{ $q ? 'نتیجه‌ای برای این جست‌وجو پیدا نشد' : match($filter) {
                    'all' => 'پیش‌فاکتوری در انتظار بررسی نیست', 'returned' => 'مالی موردی برای اصلاح برنگردانده است',
                    'urgent' => 'پیش‌فاکتوری با مهلت کمتر از دو ساعت ندارید', default => 'هنوز پیش‌فاکتوری در بایگانی نیست'
                } }}</h3>
                @if($filter !== 'all' || $q !== '')<a class="sw-link" href="{{ route('sales-workflow.index') }}">بازگشت به صف بررسی</a>@endif
            </div>
        @endif
    </section>
</div>
@endsection
@push('scripts')
    <script defer src="{{ asset('js/sales-workflow-review.js') }}?v={{ filemtime(public_path('js/sales-workflow-review.js')) }}"></script>
@endpush
