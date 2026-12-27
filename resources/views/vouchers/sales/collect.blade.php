@extends('layouts.app')
@php
    use App\Models\Invoice;
    use App\Support\BundleContentsDisplay;
    use App\Support\SalesActivityFormat as Fmt;

    $items = $invoice->items;
    $units = $items->sum('quantity');
    $showroom = $items->whereNotNull('source_warehouse_id')->sum('quantity');
    $central = $units - $showroom;
    $params = ['uuid' => $invoice->uuid] + $context;
    $collector = $invoice->collectionStartedBy?->name;
    $title = $active ? 'کنترل اقلام انبار' : 'اقلام فاکتور';
@endphp
@section('title', $title)
@push('styles')
<link rel="stylesheet" href="{{ asset('css/collection-workspace.css') }}?v={{ filemtime(public_path('css/collection-workspace.css')) }}">
@endpush
@section('content')
<div class="cw" dir="rtl" id="cw">
    <header class="cw-heading">
        <div>
            <div class="cw-identity">
                <h1>فاکتور <bdi>{{ Fmt::fa($invoice->uuid) }}</bdi></h1>
                <span>{{ Fmt::fa($invoice->customer_name ?: 'بدون نام') }}</span>
            </div>
            <div class="cw-info">
                <strong>{{ Fmt::fa($statusLabel) }}</strong>
                @if($collector)<span>جمع‌آورنده {{ Fmt::fa($collector) }}</span>@endif
                <span>{{ Fmt::number($items->count()) }} ردیف، {{ Fmt::number($units) }} عدد</span>
            </div>
        </div>
        <div class="cw-links">
            @php
                $action = match ($invoice->status) {
                    Invoice::STATUS_PENDING_COLLECTION => 'vouchers.sales.queue.receive',
                    Invoice::STATUS_WAREHOUSE_RECEIVED => 'vouchers.sales.queue.start-collection',
                    default => null,
                };
            @endphp
            @if($action && \App\Support\PageAccessCatalog::userCanRoute(auth()->user(), $action))
                <form method="post" action="{{ route($action, $params) }}">
                    @csrf
                    <button class="cw-btn cw-start" type="submit">{{ $invoice->status === Invoice::STATUS_PENDING_COLLECTION ? 'دریافت انبار' : 'شروع جمع‌آوری' }}</button>
                </form>
            @endif
            @if($canPrint)
                <a class="cw-btn" href="{{ route('vouchers.sales.queue.pick-sheet', $params) }}" target="_blank" rel="noopener">
                    <svg aria-hidden="true" viewBox="0 0 24 24"><path d="M6 9V3h12v6M6 17H3V9h18v8h-3M6 14h12v7H6zM17 11.5h1"/></svg>
                    چاپ انبار
                </a>
            @endif
            <a class="cw-btn cw-back" href="{{ route('vouchers.sales.queue', $context) }}">
                بازگشت به صف
                <svg aria-hidden="true" viewBox="0 0 24 24"><path d="m15 6-6 6 6 6"/></svg>
            </a>
        </div>
    </header>

    @if($invoice->collection_note)
        <p class="cw-notice"><b>آخرین توضیح</b> {{ Fmt::fa($invoice->collection_note) }}</p>
    @endif
    @if($active)
        <noscript><p class="cw-notice">برای تأیید اقلام، جاوااسکریپت مرورگر را فعال کنید. فهرست را می‌توانید چاپ کنید.</p></noscript>
        <form id="cw-form" method="post" autocomplete="off" data-page-loading
              data-draft="warehouse-pick:{{ auth()->id() }}:{{ $invoice->id }}"
              action="{{ route('vouchers.sales.queue.complete-collection', $params) }}">
            @csrf
            <input type="hidden" name="version" value="{{ $version }}">
            <input type="hidden" name="quantities_json">
    @endif
        <section class="cw-sheet" aria-label="اقلام فاکتور">
            <div class="cw-tools">
                <label class="cw-search">
                    <svg aria-hidden="true" viewBox="0 0 24 24"><circle cx="10.5" cy="10.5" r="7"/><path d="m16 16 5 5"/></svg>
                    <input type="search" id="cw-search" autocomplete="off" aria-label="جست‌وجوی کالا، تنوع یا کد" placeholder="نام کالا، تنوع یا کد کالا" disabled>
                </label>
                @if($central && $showroom)
                    <select id="cw-source" aria-label="محل جمع‌آوری" disabled>
                        <option value="">هر دو انبار</option>
                        <option value="central">مرکزی ({{ Fmt::number($central) }} عدد)</option>
                        <option value="showroom">شوروم ({{ Fmt::number($showroom) }} عدد)</option>
                    </select>
                @endif
                @if($active)
                    <label class="cw-remaining"><input id="cw-remaining" type="checkbox" disabled> فقط باقی‌مانده</label>
                    <button class="cw-btn cw-bulk" type="button" id="cw-bulk" disabled>
                        <svg aria-hidden="true" viewBox="0 0 24 24"><path d="m2 12 4.5 4.5 10-10M11 15l2 2 9-10"/></svg>
                        <span>تأیید ردیف‌های بدون تغییر</span>
                    </button>
                @endif
            </div>
            <table class="cw-table {{ $active ? 'cw-interactive' : '' }}">
                <thead>
                    <tr>
                        <th scope="col">کالا و تنوع</th>
                        <th scope="col">انبار</th>
                        <th scope="col">تعداد فاکتور</th>
                        @if($active)
                            <th scope="col">تعداد واقعی</th>
                            <th scope="col">کنترل</th>
                        @endif
                    </tr>
                </thead>
                <tbody>
                    @foreach($items as $item)
                        @php
                            $name = $item->product?->name ?: 'کالای شمارهٔ '.$item->product_id;
                            $variant = $item->variant?->variant_name ?: $item->variant?->variety_name;
                            $code = $item->variant?->variant_code ?: $item->variant?->sku ?: $item->product?->sku ?: $item->product?->code;
                            $expected = (int) $item->quantity;
                            $source = $item->source_warehouse_id === null ? 'central' : 'showroom';
                            $rowName = Fmt::fa('ردیف '.$loop->iteration.'، '.$name.' '.$variant);
                            $parts = $item->bundle_components_snapshot || $item->product?->is_bundle
                                ? BundleContentsDisplay::rows($item->bundle_components_snapshot, $item->variant_id, $item->product_id)
                                : [];
                        @endphp
                        <tr data-item-id="{{ $item->id }}" data-source="{{ $source }}" data-expected="{{ $expected }}">
                            <th scope="row">
                                <span class="cw-index">{{ Fmt::fa($loop->iteration) }}</span>
                                <div class="cw-item">
                                    <b>{{ Fmt::fa($name) }}</b>
                                    @if($variant && $name !== $variant)<span>{{ Fmt::fa($variant) }}</span>@endif
                                    @if($code)<bdi dir="ltr">{{ Fmt::fa($code) }}</bdi>@endif
                                    @if($parts)
                                        <details>
                                            <summary>اجزای {{ Fmt::number($expected) }} بسته</summary>
                                            @foreach($parts as $part)
                                                <div>{{ Fmt::fa($part['name']) }}
                                                    @if($part['variant'] && $part['variant'] !== $part['name']){{ Fmt::fa($part['variant']) }}@endif
                                                    <b>× {{ Fmt::number($part['quantity'] * $expected) }}</b>
                                                </div>
                                            @endforeach
                                        </details>
                                    @endif
                                </div>
                            </th>
                            <td class="cw-warehouse"><span>{{ $source === 'central' ? 'مرکزی' : 'شوروم' }}</span></td>
                            <td class="cw-expected"><span class="cw-mobile">سفارش</span><strong>{{ Fmt::number($expected) }}</strong></td>
                            @if($active)
                                <td class="cw-actual">
                                    <label><span class="cw-mobile">واقعی</span>
                                        <input type="text" inputmode="numeric" dir="ltr" maxlength="16" data-actual disabled
                                               value="{{ Fmt::fa($expected) }}" aria-label="تعداد واقعی {{ $rowName }}"
                                               aria-describedby="cw-hint-{{ $item->id }}" autocomplete="off">
                                    </label>
                                </td>
                                <td class="cw-check">
                                    <button class="cw-btn" type="button" data-confirm aria-label="تأیید {{ $rowName }}" aria-pressed="false" disabled>
                                        <svg aria-hidden="true" viewBox="0 0 24 24"><path d="m4 12 5 5L20 6"/></svg>
                                        <span>تأیید</span>
                                    </button>
                                    <span id="cw-hint-{{ $item->id }}" data-hint hidden></span>
                                </td>
                            @endif
                        </tr>
                    @endforeach
                </tbody>
            </table>
            <p id="cw-empty" role="status" @if($items->isNotEmpty()) hidden @endif>ردیفی برای نمایش وجود ندارد.</p>
            @if($active)
                <details class="cw-note" @if($errors->has('collection_note')) open @endif>
                    <summary>یادداشت جمع‌آوری <span>(اختیاری)</span></summary>
                    <textarea id="cw-note" name="collection_note" maxlength="2000" rows="2" aria-label="یادداشت جمع‌آوری">{{ old('version') === $version && is_string(old('collection_note')) ? old('collection_note') : '' }}</textarea>
                </details>
            @endif
        </section>

    @if($active)
            <footer class="cw-dock">
                <div class="cw-progress">
                    <div class="cw-line" role="status">
                        <strong id="cw-progress">۰ از {{ Fmt::number($items->count()) }} ردیف تأیید شد</strong>
                        <button id="cw-warning" type="button" title="رفتن به ردیف نیازمند بررسی" hidden></button>
                    </div>
                    <progress id="cw-meter" value="0" max="{{ max(1, $items->count()) }}" aria-label="پیشرفت جمع‌آوری"></progress>
                </div>
                <div class="cw-actions">
                    @if($canReport)
                        <button id="cw-report" class="cw-btn" type="submit" disabled
                                formaction="{{ route('vouchers.sales.queue.prepare', $params) }}">اعلام مغایرت</button>
                    @elseif($legacyEditUrl)
                        <a id="cw-legacy" class="cw-btn" href="{{ $legacyEditUrl }}">حذف و اضافه</a>
                    @endif
                    <button class="cw-btn" id="cw-finish" type="submit" disabled>
                        اتمام جمع‌آوری
                        <svg aria-hidden="true" viewBox="0 0 24 24"><path d="M20 12H4m6-6-6 6 6 6"/></svg>
                    </button>
                </div>
            </footer>
        </form>
    @endif
</div>
@endsection
@push('scripts')
<script src="{{ asset('js/collection-workspace.js') }}?v={{ filemtime(public_path('js/collection-workspace.js')) }}" defer></script>
@endpush
