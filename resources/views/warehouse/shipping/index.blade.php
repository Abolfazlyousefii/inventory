@extends('layouts.app')
@section('title', 'صف ارسال بار')
@push('styles')
    <link rel="stylesheet" href="{{ asset('css/collection-queue.css') }}?v={{ filemtime(public_path('css/collection-queue.css')) }}">
    <link rel="stylesheet" href="{{ asset('css/dispatch-queue.css') }}?v={{ filemtime(public_path('css/dispatch-queue.css')) }}">
    <link rel="stylesheet" media="screen" href="{{ asset('css/sales-queue-theme.css') }}?v={{ filemtime(public_path('css/sales-queue-theme.css')) }}">
@endpush
@php
    use App\Models\Invoice;
    use App\Support\PageAccessCatalog;
    use App\Support\SalesActivityFormat as Fmt;
    use Illuminate\Support\Carbon;

    $stages = [
        'incoming' => 'در حال آماده‌سازی',
        'ready' => 'آماده ارسال',
        'finance' => 'در بررسی مالی',
        'today' => 'ارسال‌شده امروز',
    ];
    $shipped = in_array($bucket, ['today', 'archive'], true);
    $readOnly = in_array($bucket, ['incoming', 'finance'], true);
    $searchLabel = $shipped ? 'فاکتور، نام، موبایل یا کد رهگیری' : 'شماره فاکتور، نام یا موبایل مشتری';
    $queueUrl = static fn (string $stage) => route('warehouse.shipping.index', array_filter([
        'bucket' => $stage === 'ready' ? '' : $stage, 'q' => $q,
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
<div class="cq dq" id="dispatch-queue" dir="rtl" data-stage="{{ $bucket }}">
    <header class="cq-header">
        <h1>صف ارسال بار</h1>
        <nav aria-label="دسترسی‌های انبار">
            @if(PageAccessCatalog::userCanRoute(auth()->user(), 'vouchers.sales.queue'))
                <a href="{{ route('vouchers.sales.queue') }}">صف جمع‌آوری</a>
            @endif
            <a href="{{ $queueUrl('archive') }}" data-bucket="archive" @if($bucket === 'archive') aria-current="page" @endif>سوابق ارسال</a>
        </nav>
    </header>

    <nav id="dq-stages" class="cq-stages" aria-label="فیلتر وضعیت">
        @foreach($stages as $key => $label)
            <a data-bucket="{{ $key }}" href="{{ $queueUrl($key) }}" @if($bucket === $key) aria-current="page" @endif>
                <svg viewBox="0 0 24 24" aria-hidden="true">
                    @switch($key)
                        @case('incoming')
                            <path d="m3 7 9-5 9 5v10l-9 5-9-5V7Zm0 0 9 5 9-5m-9 5v10M7.5 4.5l9 5"/>
                            @break
                        @case('ready')
                            <path d="M4 17H2V5h12v12H9m5 0h2m4 0h2v-5l-3-4h-5M5 10l2 2 4-4"/>
                            <circle cx="6.5" cy="17" r="2.4"/><circle cx="18" cy="17" r="2.4"/>
                            @break
                        @case('finance')
                            <path d="M10 21H5a1 1 0 0 1-1-1V4a1 1 0 0 1 1-1h12a1 1 0 0 1 1 1v5M8 8h6m-6 4h3m8.5 7.5 3 3"/>
                            <circle cx="16.5" cy="16.5" r="4.3"/>
                            @break
                        @case('today')
                            <circle cx="12" cy="12" r="9"/><path d="m8 12 3 3 5-6"/>
                            @break
                    @endswitch
                </svg>
                <span>{{ $label }}</span>
                <b>{{ Fmt::number($counts[$key]) }}</b>
            </a>
        @endforeach
    </nav>

    <section class="cq-panel" aria-label="فهرست فاکتورهای ارسال">
        <div class="cq-toolbar">
            <div class="cq-heading" id="dq-heading">
                <h2>{{ $stages[$bucket] ?? 'سوابق ارسال' }}</h2>
                <span>{{ Fmt::number($invoices->total()) }} فاکتور</span>
                @if($bucket !== 'ready')
                    <a href="{{ $queueUrl('ready') }}">بازگشت به آماده ارسال</a>
                @endif
            </div>
            <form class="cq-search" action="{{ route('warehouse.shipping.index') }}" method="GET" role="search">
                @if($bucket !== 'ready')
                    <input type="hidden" name="bucket" value="{{ $bucket }}">
                @endif
                <div class="cq-search-field">
                    <input type="search" name="q" value="{{ Fmt::fa($q) }}" maxlength="100" placeholder="{{ $searchLabel }}" aria-label="{{ $searchLabel }}">
                    <button type="submit" title="جستجو" aria-label="جستجو">
                        <svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="10.5" cy="10.5" r="7"/><path d="m16 16 5 5"/></svg>
                    </button>
                </div>
                @if($q !== '')
                    <a href="{{ route('warehouse.shipping.index', $bucket === 'ready' ? [] : ['bucket' => $bucket]) }}">حذف جستجو</a>
                @endif
                <a class="cq-icon" title="تازه‌سازی صف" aria-label="تازه‌سازی صف" href="{{ route('warehouse.shipping.index', $context) }}">
                    <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M21 5v6h-6m-12 8v-6h6M3.3 9A9 9 0 0 1 18 5.3L21 11M3 13l3 5.6A9 9 0 0 0 20.7 15"/></svg>
                </a>
            </form>
        </div>

        <div id="cq-refresh-message" role="status" hidden></div>
        <div id="dq-records">
            @if($invoices->isNotEmpty())
                <table class="cq-table" aria-label="فاکتورهای ارسال">
                    <thead>
                        <tr>
                            <th scope="col">فاکتور و مشتری</th>
                            <th scope="col">{{ $shipped ? 'روش ارسال و مقصد' : 'مقصد' }}</th>
                            <th scope="col">اقلام</th>
                            <th scope="col">{{ $shipped ? 'زمان و مسئول ارسال' : 'زمان انتظار و مسئول' }}</th>
                            <th scope="col">{{ $readOnly ? 'وضعیت' : 'عملیات' }}</th>
                        </tr>
                    </thead>
                    <tbody>
                    @foreach($invoices as $invoice)
                        @php
                            $params = ['invoice' => $invoice->uuid] + $context;
                            $canShipEarly = $earlyDispatch[$invoice->id] ?? null;
                            $receipt = $shipped ? $invoice->dispatchReceipt : null;
                            $units = (int) $invoice->units_count;
                            $showroom = (int) $invoice->showroom_units;
                            $central = $units - $showroom;
                            $seller = $invoice->effectiveSeller()?->name;
                            $since = $shipped ? ($receipt?->dispatched_at ?? $invoice->shipped_at) : ($invoice->status_changed_at ?? $invoice->created_at);
                            $clerk = $shipped
                                ? ($receipt?->operator_name ?? $invoice->shippedBy?->name)
                                : ($invoice->collectedBy ?? $invoice->collectionStartedBy)?->name;
                            // A profile address is a suggestion, never a historic delivery address.
                            $address = match (true) {
                                $bucket === 'ready' => $invoice->display_customer_address,
                                $receipt !== null => trim((string) $receipt->address),
                                default => trim((string) $invoice->customer_address),
                            };
                            $profile = $bucket === 'ready' && $address !== '' && blank($invoice->customer_address);
                            $method = $shipped ? ($receipt?->method_name ?? $invoice->dispatchShippingMethod?->name) : null;
                        @endphp
                        <tr data-invoice-uuid="{{ $invoice->uuid }}">
                            <td class="cq-order">
                                <div class="dq-customer">
                                    <bdi>{{ Fmt::fa($invoice->uuid) }}</bdi>
                                    <strong>{{ Fmt::fa($invoice->customer_name ?: 'بدون نام') }}</strong>
                                </div>
                                <small>
                                    @if($invoice->customer_mobile)<bdi dir="ltr">{{ Fmt::fa($invoice->customer_mobile) }}</bdi>@endif
                                    @if($seller)<span>فروشنده {{ Fmt::fa($seller) }}</span>@endif
                                </small>
                                @if($canShipEarly !== null)
                                    <span class="dq-receipts {{ $canShipEarly ? 'is-approved' : '' }}">{{ $canShipEarly ? 'ارسال با مجوز مالی' : 'منتظر تکمیل دریافت‌ها' }}</span>
                                @endif
                            </td>
                            <td class="dq-destination">
                                @if($shipped)
                                    <strong>{{ Fmt::fa($method ?: 'روش نامشخص') }}</strong>
                                    @if($receipt?->recipient && $receipt->recipient !== $invoice->customer_name)
                                        <small>گیرنده {{ Fmt::fa($receipt->recipient) }}</small>
                                    @endif
                                @endif
                                @if($address !== '')
                                    <div class="dq-address" title="{{ Fmt::fa($address) }}">{{ Fmt::fa($address) }}</div>
                                    @if($profile)<small class="dq-profile">نشانی پرونده · نیاز به تأیید</small>@endif
                                @elseif(!$shipped)
                                    <span class="dq-missing">بدون نشانی</span>
                                @endif
                                @if($receipt?->tracking_code !== null)
                                    <small>رهگیری <bdi dir="ltr">{{ Fmt::fa($receipt->tracking_code) }}</bdi></small>
                                @endif
                            </td>
                            <td class="cq-items">
                                <strong>{{ Fmt::number($invoice->lines_count) }} ردیف، {{ Fmt::number($units) }} عدد</strong>
                                <small>
                                    @if($central > 0)مرکزی {{ Fmt::number($central) }}@endif
                                    @if($central > 0 && $showroom > 0) · @endif
                                    @if($showroom > 0)<b>شوروم {{ Fmt::number($showroom) }}</b>@endif
                                </small>
                                @if($receipt?->packages)<small>{{ Fmt::number($receipt->packages) }} بسته</small>@endif
                            </td>
                            <td class="cq-age">
                                <time title="{{ Fmt::dateTime($since) }}" @if($shipped) dir="ltr" @endif>
                                    @if(!$shipped)
                                        <svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 2"/></svg>
                                    @endif
                                    {{ $shipped ? Fmt::dateTime($since) : $elapsed($since) }}
                                </time>
                                @if($clerk)
                                    <small>{{ $shipped ? 'ارسال' : 'جمع‌آوری' }} · {{ Fmt::fa($clerk) }}</small>
                                @endif
                            </td>
                            @if($readOnly)
                                <td class="cq-status" data-bucket="{{ $bucket }}">
                                    <span>{{ match ($invoice->status) {
                                        Invoice::STATUS_PENDING_COLLECTION => 'در انتظار جمع‌آوری',
                                        Invoice::STATUS_WAREHOUSE_RECEIVED => 'دریافت‌شده در انبار',
                                        Invoice::STATUS_COLLECTING => 'در حال جمع‌آوری',
                                        default => 'در بررسی مالی',
                                    } }}</span>
                                </td>
                            @else
                                <td class="cq-actions">
                                    <div>
                                        @if($shipped)
                                            <a data-dispatch-receipt class="cq-primary cq-view" href="{{ route('warehouse.shipping.receipt', $params) }}">مشاهده رسید</a>
                                        @elseif($canShipEarly === false)
                                            <a data-dispatch-inspect class="cq-primary cq-view" href="{{ route('warehouse.shipping.inspect', $params) }}">بررسی</a>
                                        @else
                                            <a data-dispatch-inspect class="cq-primary" href="{{ route('warehouse.shipping.inspect', $params) }}">بررسی و ارسال</a>
                                        @endif
                                        <a class="cq-icon" href="{{ route('warehouse.shipping.sheet', $params) }}" target="_blank" rel="noopener" data-dispatch-print title="چاپ نسخه مشتری" aria-label="چاپ نسخه مشتری فاکتور {{ Fmt::fa($invoice->uuid) }}">
                                            <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M6 9V3h12v6M6 17H4a2 2 0 0 1-2-2v-4a2 2 0 0 1 2-2h16a2 2 0 0 1 2 2v4a2 2 0 0 1-2 2h-2M6 14h12v7H6zM18 12h1"/></svg>
                                        </a>
                                    </div>
                                </td>
                            @endif
                        </tr>
                    @endforeach
                    </tbody>
                </table>
            @else
                <div class="cq-empty">
                    @if($q !== '') فاکتوری با این مشخصات پیدا نشد.
                    @elseif($invoices->currentPage() > 1) فاکتوری در این صفحه نمانده است.
                    @elseif($bucket === 'ready') در حال حاضر فاکتوری برای ارسال ندارید.
                    @elseif($bucket === 'today') امروز هنوز ارسالی ثبت نشده است.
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
    <script defer src="{{ asset('js/dispatch-queue.js') }}?v={{ filemtime(public_path('js/dispatch-queue.js')) }}"></script>
@endpush
