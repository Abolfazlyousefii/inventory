@extends('layouts.app')
@section('title', 'صف جمع‌آوری فاکتور')
@push('styles')
    <link rel="stylesheet" href="{{ asset('css/collection-queue.css') }}?v={{ filemtime(public_path('css/collection-queue.css')) }}">
    <link rel="stylesheet" media="screen" href="{{ asset('css/sales-queue-theme.css') }}?v={{ filemtime(public_path('css/sales-queue-theme.css')) }}">
@endpush
@php
    use App\Models\Invoice;
    use App\Support\PageAccessCatalog;
    use App\Support\SalesActivityFormat as Fmt;
    use Illuminate\Support\Carbon;

    $stages = [
        'waiting' => 'در انتظار شروع',
        'collecting' => 'در حال جمع‌آوری',
        'finance' => 'در بررسی مالی',
        'ready' => 'آماده ارسال',
    ];
    $queueUrl = static fn (string $stage) => route('vouchers.sales.queue', array_filter([
        'bucket' => $stage === 'active' ? '' : $stage, 'q' => $q,
    ], static fn ($value) => $value !== ''));
    $now = now();
    $elapsed = static function ($since) use ($now) {
        if (!$since) return '—';
        $minutes = max(0, (int) Carbon::parse($since)->diffInMinutes($now, false));
        return match (true) {
            $minutes >= 1440 => Fmt::number(intdiv($minutes, 1440)).' روز',
            $minutes >= 60 => Fmt::number(intdiv($minutes, 60)).' ساعت'.($minutes % 60 ? ' و '.Fmt::number($minutes % 60).' دقیقه' : ''),
            $minutes > 0 => Fmt::number($minutes).' دقیقه',
            default => 'همین حالا',
        };
    };
@endphp

@section('content')
<div class="cq" dir="rtl" id="collection-queue"
    @if(session('finished_collection')) data-finished="warehouse-pick:{{ auth()->id() }}:{{ session('finished_collection') }}" @endif>
    <header class="cq-header">
        <h1>صف جمع‌آوری</h1>
        <nav aria-label="دسترسی‌های انبار">
            @foreach(['warehouse.shipping.index' => 'صف ارسال', 'vouchers.sales.shipped' => 'ارسال‌شده‌ها', 'vouchers.sales.index' => 'همه حواله‌ها'] as $name => $label)
                @if(PageAccessCatalog::userCanRoute(auth()->user(), $name))
                    <a href="{{ route($name) }}">{{ $label }}</a>
                @endif
            @endforeach
        </nav>
    </header>

    <nav class="cq-stages" aria-label="فیلتر وضعیت" id="cq-stages">
        @foreach($stages as $key => $label)
            <a data-bucket="{{ $key }}" href="{{ $queueUrl($key) }}" @if($key === $bucket) aria-current="page" @endif>
                <svg viewBox="0 0 24 24" aria-hidden="true">
                    @switch($key)
                        @case('waiting')
                            <path d="M4 13H2l3-9h14l3 9h-6l-2 3h-4l-2-3H4ZM2 13v6a1 1 0 0 0 1 1h18a1 1 0 0 0 1-1v-6"/>
                            @break
                        @case('collecting')
                            <path d="m3 7 9-5 9 5v10l-9 5-9-5V7Zm0 0 9 5 9-5m-9 5v10M7.5 4.5l9 5"/>
                            @break
                        @case('finance')
                            <path d="M10 21H5a1 1 0 0 1-1-1V4a1 1 0 0 1 1-1h12a1 1 0 0 1 1 1v5M8 8h6m-6 4h3m8.5 7.5 3 3"/>
                            <circle cx="16.5" cy="16.5" r="4.3"/>
                            @break
                        @case('ready')
                            <path d="M4 17H2V5h12v12H9m5 0h2m4 0h2v-5l-3-4h-5M5 10l2 2 4-4"/>
                            <circle cx="6.5" cy="17" r="2.4"/><circle cx="18" cy="17" r="2.4"/>
                            @break
                    @endswitch
                </svg>
                <span>{{ $label }}</span>
                <b>{{ Fmt::number($counts[$key]) }}</b>
            </a>
        @endforeach
    </nav>

    <section class="cq-panel" aria-label="فهرست فاکتورها">
        <div class="cq-toolbar">
            <div class="cq-heading" id="cq-heading">
                <h2>{{ $stages[$bucket] ?? 'کارهای صف' }}</h2>
                <span id="collectionQueueCount">{{ Fmt::number($invoices->total()) }} فاکتور</span>
                @if($bucket !== 'active')
                    <a href="{{ $queueUrl('active') }}" data-bucket="active">همهٔ کارهای صف</a>
                @endif
            </div>
            <form class="cq-search" action="{{ route('vouchers.sales.queue') }}" method="GET" role="search">
                @if($bucket !== 'active')
                    <input type="hidden" name="bucket" value="{{ $bucket }}">
                @endif
                <div class="cq-search-field">
                    <input type="search" name="q" value="{{ Fmt::fa($q) }}" maxlength="100" placeholder="شماره فاکتور، نام یا موبایل مشتری" aria-label="شماره فاکتور، نام یا موبایل مشتری">
                    <button type="submit" title="جستجو" aria-label="جستجو">
                        <svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="10.5" cy="10.5" r="7"/><path d="m16 16 5 5"/></svg>
                    </button>
                </div>
                @if($q !== '')
                    <a href="{{ route('vouchers.sales.queue', $bucket === 'active' ? [] : ['bucket' => $bucket]) }}">حذف جستجو</a>
                @endif
                <a class="cq-icon" title="تازه‌سازی صف" aria-label="تازه‌سازی صف" href="{{ route('vouchers.sales.queue', $context) }}">
                    <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M21 5v6h-6m-12 8v-6h6M3.3 9A9 9 0 0 1 18 5.3L21 11M3 13l3 5.6A9 9 0 0 0 20.7 15"/></svg>
                </a>
            </form>
        </div>
        <div id="cq-refresh-message" role="status" hidden></div>

        <div id="cq-records">
            @if($invoices->isNotEmpty())
                <table class="cq-table" aria-label="فاکتورهای انبار">
                    <thead>
                        <tr>
                            <th scope="col">فاکتور و مشتری</th>
                            <th scope="col">اقلام</th>
                            <th scope="col">وضعیت و مسئول</th>
                            <th scope="col">زمان در این وضعیت</th>
                            <th scope="col">عملیات</th>
                        </tr>
                    </thead>
                    <tbody>
                    @foreach($invoices as $inv)
                        @php
                            $params = ['uuid' => $inv->uuid] + $context;
                            $workspace = route('vouchers.sales.queue.collect', $params);
                            $units = (int) $inv->units_count;
                            $showroom = (int) $inv->showroom_units;
                            $central = $units - $showroom;
                            $stage = match ($inv->status) {
                                Invoice::STATUS_COLLECTING => 'collecting',
                                Invoice::STATUS_READY_TO_SHIP => 'ready',
                                Invoice::STATUS_PENDING_FINANCE_REAPPROVAL => 'finance',
                                default => 'waiting',
                            };
                            $received = $inv->status === Invoice::STATUS_WAREHOUSE_RECEIVED;
                            $person = match ($stage) {
                                'waiting' => $inv->warehouseReceivedBy,
                                'ready' => $inv->collectedBy ?? $inv->collectionStartedBy,
                                default => $inv->collectionStartedBy,
                            };
                            $since = $inv->status_changed_at ?: $inv->created_at;
                            $seller = $inv->effectiveSeller()?->name;
                        @endphp
                        <tr data-invoice-uuid="{{ $inv->uuid }}">
                            <td class="cq-order">
                                <a href="{{ $workspace }}" title="مشاهدهٔ فاکتور {{ Fmt::fa($inv->uuid) }}">
                                    <bdi>{{ Fmt::fa($inv->uuid) }}</bdi>
                                    <strong>{{ Fmt::fa($inv->customer_name ?: 'بدون نام') }}</strong>
                                </a>
                                @if($seller)<small>فروشنده · {{ Fmt::fa($seller) }}</small>@endif
                                @if($inv->collection_note && $inv->hasApprovedSalesTerms())
                                    <small class="cq-note" title="{{ Fmt::fa($inv->collection_note) }}">{{ Fmt::fa($inv->collection_note) }}</small>
                                @endif
                            </td>
                            <td class="cq-items">
                                <strong>{{ Fmt::number($inv->lines_count) }} ردیف، {{ Fmt::number($units) }} عدد</strong>
                                <small>
                                    @if($central > 0)مرکزی {{ Fmt::number($central) }}@endif
                                    @if($central > 0 && $showroom > 0) · @endif
                                    @if($showroom > 0)<b>شوروم {{ Fmt::number($showroom) }}</b>@endif
                                </small>
                            </td>
                            <td class="cq-status" data-bucket="{{ $stage }}">
                                <span>{{ $stage !== 'waiting' ? $stages[$stage] : ($received ? 'دریافت‌شده' : 'در انتظار دریافت') }}</span>
                                @if($person)<small>{{ Fmt::fa($person->name) }}</small>@endif
                            </td>
                            <td class="cq-age">
                                <time title="{{ Fmt::dateTime($since) }}">
                                    <svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 2"/></svg>
                                    {{ $elapsed($since) }}
                                </time>
                                <small dir="ltr">{{ Fmt::dateTime($since) }}</small>
                            </td>
                            <td class="cq-actions">
                                <div>
                                    @if($stage === 'waiting' && ($received ? $canStart : $canReceive))
                                        <form method="POST" action="{{ route($received ? 'vouchers.sales.queue.start-collection' : 'vouchers.sales.queue.receive', $params) }}">
                                            @csrf
                                            <button type="submit" class="cq-primary">{{ $received ? 'شروع جمع‌آوری' : 'دریافت انبار' }}</button>
                                        </form>
                                    @else
                                        <a href="{{ $workspace }}" class="cq-primary {{ $stage !== 'collecting' ? 'cq-view' : '' }}">{{ $stage === 'collecting' ? 'ادامه جمع‌آوری' : 'مشاهده' }}</a>
                                    @endif
                                    @if($canPrint)
                                        <a class="cq-icon" href="{{ route('vouchers.sales.queue.pick-sheet', $params) }}" target="_blank" rel="noopener" title="چاپ انبار" aria-label="چاپ انبار">
                                            <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M6 9V3h12v6M6 17H4a2 2 0 0 1-2-2v-4a2 2 0 0 1 2-2h16a2 2 0 0 1 2 2v4a2 2 0 0 1-2 2h-2M6 14h12v7H6zM18 12h1"/></svg>
                                        </a>
                                    @endif
                                </div>
                            </td>
                        </tr>
                    @endforeach
                    </tbody>
                </table>
            @else
                <div class="cq-empty">
                    @if($q !== '') فاکتوری با این مشخصات پیدا نشد.
                    @elseif($invoices->currentPage() > 1) فاکتوری در این صفحه نمانده است.
                    @elseif($bucket === 'active') در حال حاضر فاکتوری برای جمع‌آوری ندارید.
                    @else در این وضعیت فاکتوری وجود ندارد.
                    @endif
                    @if($invoices->currentPage() > 1)<a href="{{ $queueUrl($bucket) }}">بازگشت به صفحه اول</a>@endif
                </div>
            @endif
            @if($invoices->hasPages())
                <nav aria-label="صفحه‌های فاکتورها" class="cq-pages">
                    @if($invoices->previousPageUrl())<a href="{{ $invoices->previousPageUrl() }}" rel="prev">→ قبلی</a>@endif
                    <span>صفحه {{ Fmt::number($invoices->currentPage()) }} از {{ Fmt::number($invoices->lastPage()) }}</span>
                    @if($invoices->nextPageUrl())<a href="{{ $invoices->nextPageUrl() }}" rel="next">بعدی ←</a>@endif
                </nav>
            @endif
        </div>
    </section>
</div>
@endsection
@push('scripts')
    <script defer src="{{ asset('js/collection-queue.js') }}?v={{ filemtime(public_path('js/collection-queue.js')) }}"></script>
@endpush
