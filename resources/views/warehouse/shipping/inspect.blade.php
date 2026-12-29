@extends('layouts.app')
@php
    use App\Support\PhoneNormalizer;
    use App\Support\SalesActivityFormat as Fmt;

    $fa = static fn ($value) => Fmt::fa(PhoneNormalizer::normalizeDigits((string) $value));
    $money = static fn ($value) => str_replace(',', '٬', Fmt::number($value)).' ریال';
    $restore = old('version') === $version;
    $field = static function ($key, $default = '') use ($restore) {
        $value = $restore ? old($key, $default) : $default;
        return is_scalar($value) ? (string) $value : '';
    };
    $items = $invoice->items;
    $order = $invoice->preinvoiceOrder;
    $sellerEvent = collect($order?->sales_history)->reverse()->first(fn ($event) =>
        in_array($event['action'] ?? '', ['ارسال به مدیر فروش', 'اصلاح و ارسال مجدد به مدیر فروش'], true));
    $notes = collect([
        'انبار' => $invoice->collection_note,
        'فروشنده' => $sellerEvent['note'] ?? null,
        'سفارش' => $order?->description,
    ])->filter(fn ($note) => is_string($note) && filled($note))->unique();
    $seller = $invoice->effectiveSeller();
    $mobile = $invoice->customer_mobile ?: $invoice->customer?->mobile;
    $dial = preg_replace('/[^0-9+]/', '', PhoneNormalizer::normalizeDigits((string) $mobile));
    $canReturn = $invoice->hasApprovedSalesTerms();
    $routeParams = ['uuid' => $invoice->uuid] + $context;
    $address = $fa($field('address', $destination));
    $suggested = $address === $fa($destination);
@endphp
@section('title', 'بررسی و ارسال بار')
@push('styles')
<link rel="stylesheet" href="{{ asset('css/collection-workspace.css') }}?v={{ filemtime(public_path('css/collection-workspace.css')) }}">
<link rel="stylesheet" href="{{ asset('css/dispatch-inspect.css') }}?v={{ filemtime(public_path('css/dispatch-inspect.css')) }}">
@endpush
@section('content')
<div class="cw di" id="dispatch-inspect" dir="rtl">
    <header class="cw-heading">
        <div>
            <div class="cw-identity">
                <h1>ارسال فاکتور <bdi>{{ $fa($invoice->uuid) }}</bdi></h1>
                <span>{{ $fa($invoice->customer_name ?: 'مشتری بدون نام') }}</span>
            </div>
            <div class="cw-info">
                <strong>{{ Fmt::number($items->count()) }} ردیف، {{ Fmt::number($items->sum('quantity')) }} عدد</strong>
                @if($invoice->collectedBy)<span>جمع‌آورنده {{ $fa($invoice->collectedBy->name) }}</span>@endif
                @if($seller)<span>فروشنده {{ $fa($seller->name) }}</span>@endif
            </div>
        </div>
        <div class="cw-links">
            <a class="cw-btn" href="{{ route('warehouse.shipping.sheet', ['invoice' => $invoice->uuid] + $context) }}" target="_blank" rel="noopener">
                <svg aria-hidden="true" viewBox="0 0 24 24"><path d="M6 9V3h12v6M6 17H3V9h18v8h-3M6 14h12v7H6zM17 11.5h1"/></svg>
                چاپ نسخه مشتری
            </a>
            <a class="cw-btn cw-back" href="{{ route('warehouse.shipping.index', $context) }}">
                بازگشت به صف
                <svg aria-hidden="true" viewBox="0 0 24 24"><path d="m15 6-6 6 6 6"/></svg>
            </a>
        </div>
    </header>
    @if($notes->isNotEmpty())
        <details class="cw-sheet di-disclosure di-remarks" @if(filled($invoice->collection_note)) open @endif>
            <summary>یادداشت‌های سفارش <small>{{ $notes->keys()->implode('، ') }}</small></summary>
            @foreach($notes as $label => $note)
                <div><b>{{ $label }}</b><p>{{ $fa($note) }}</p></div>
            @endforeach
        </details>
    @endif
    @if($dispatchWarning)
        <p class="cw-notice" role="alert"><b>ارسال متوقف است</b>{{ $fa($dispatchWarning) }}</p>
    @else
        <noscript><p class="cw-notice">برای بررسی کرایه و ثبت ارسال، جاوااسکریپت مرورگر را فعال کنید.</p></noscript>
        <form id="dispatch-form" method="post" class="di-grid shipping-ship-form" autocomplete="off" data-page-loading
              action="{{ route('warehouse.shipping.ship', ['invoice' => $invoice->uuid] + $context) }}">
            @csrf
            <input type="hidden" name="version" value="{{ $version }}">
            <section class="cw-sheet di-card" aria-labelledby="dispatch-recipient">
                <div class="di-title">
                    <h2 id="dispatch-recipient">
                        <svg aria-hidden="true" viewBox="0 0 24 24"><path d="M20 10c0 5-8 12-8 12S4 15 4 10a8 8 0 1 1 16 0Z"/><circle cx="12" cy="10" r="2.8"/></svg>
                        گیرنده و مقصد
                    </h2>
                    @if($canReturn)<span class="di-approved">{{ $canShipEarly ? 'ارسال با مجوز مالی' : 'تأیید مالی' }}</span>@endif
                </div>
                <div class="di-body">
                    <div class="di-person">
                        <strong>{{ $fa($invoice->customer_name ?: 'مشتری بدون نام') }}</strong>
                        @if($dial)
                            <a href="tel:{{ $dial }}" dir="ltr">{{ $fa($mobile) }}</a>
                        @else
                            <small>شماره تماس ثبت نشده</small>
                        @endif
                    </div>
                    <div class="di-field">
                        <label for="dispatch-method">روش ارسال</label>
                        <select id="dispatch-method" name="shipping_method_id" required>
                            <option value="">انتخاب روش ارسال</option>
                            @foreach ($shippingMethods as $method)
                                <option value="{{ $method->id }}" data-price="{{ (int) $method->price }}" data-type="{{ $method->dispatchType() }}"
                                        @selected($field('shipping_method_id') === (string) $method->id)>{{ $fa($method->name) }}</option>
                            @endforeach
                        </select>
                        @if($shippingMethods->isEmpty())<small>برای ثبت ارسال، ابتدا باید یک روش ارسال در پیکربندی تعریف شود.</small>@endif
                    </div>
                    <div id="dispatch-destination">
                        <div class="di-field">
                            <div class="di-label">
                                <label for="dispatch-address">نشانی تحویل</label>
                                @if($suggested && $addressSource !== 'missing')
                                    <small id="dispatch-source">{{ $addressSource === 'profile' ? 'پیشنهاد از پروندهٔ مشتری' : 'از روی فاکتور' }}</small>
                                @endif
                            </div>
                            @if($suggested && filled($location))<span class="di-location" id="dispatch-location">{{ $fa($location) }}</span>@endif
                            <textarea name="address" id="dispatch-address" required rows="3" maxlength="1000"
                                      aria-describedby="dispatch-address-hint" placeholder="شهر و نشانی دقیق گیرنده">{{ $address }}</textarea>
                            <small id="dispatch-address-hint">تغییر نشانی فقط برای همین ارسال ذخیره می‌شود.</small>
                        </div>
                        <label class="di-check">
                            <input id="dispatch-confirm" type="checkbox" name="address_confirmed" value="1" required
                                   @checked(filled($address) && $field('address_confirmed') === '1' && !$errors->has('address'))>
                            نام گیرنده و نشانی تحویل را بررسی کردم
                        </label>
                    </div>
                    <div class="di-pair">
                        <div class="di-field">
                            <label for="dispatch-packages">تعداد بسته</label>
                            <input type="text" inputmode="numeric" name="packages" required id="dispatch-packages"
                                   dir="ltr" value="{{ $fa($field('packages', 1)) }}">
                        </div>
                        <div class="di-field">
                            <label for="dispatch-tracking">کد رهگیری یا بارنامه <small>(اختیاری)</small></label>
                            <input type="text" id="dispatch-tracking" name="tracking_code" maxlength="100" dir="ltr"
                                   value="{{ $fa($field('tracking_code')) }}">
                        </div>
                    </div>
                </div>
            </section>
            <section class="cw-sheet di-card di-payment" aria-labelledby="dispatch-freight">
                <div class="di-title">
                    <h2 id="dispatch-freight">
                        <svg aria-hidden="true" viewBox="0 0 24 24"><path d="M3 17H2V5h12v12H7m7-9h4l4 5v4h-1m-4 0h-3m0-4h8"/><circle cx="5" cy="17" r="2"/><circle cx="19" cy="17" r="2"/></svg>
                        هزینه ارسال و بسته‌بندی
                    </h2>
                </div>
                <div class="di-body">
                    <div class="di-field">
                        <div class="di-label">
                            <label for="dispatch-cost">کرایهٔ ارسال (ریال)</label>
                            <button type="button" class="di-link" id="dispatch-zero" disabled>بدون کرایه</button>
                        </div>
                        <input type="text" name="shipping_cost" id="dispatch-cost" data-rial data-rial-display="fa"
                               dir="ltr" required min="0" max="999999999999999" inputmode="numeric" disabled
                               aria-describedby="dispatch-effect" value="{{ $fa($field('shipping_cost')) }}" placeholder="مبلغ به ریال">
                        <div class="di-change" id="dispatch-change" hidden>
                            <span>مبلغ دستی حفظ شد.</span>
                            <button type="button" class="di-link" id="dispatch-method-price"></button>
                        </div>
                    </div>
                    <p class="di-effect" id="dispatch-effect" role="status" data-collect-warning="{{ $collectWarning ?? '' }}">ابتدا روش ارسال را انتخاب کنید.</p>
                    <details id="dispatch-notes" @if($field('shipping_note') !== '' || $errors->has('shipping_note')) open @endif>
                        <summary>توضیحات ارسال <small>(اختیاری)</small></summary>
                        <textarea id="dispatch-note" name="shipping_note" aria-label="توضیحات ارسال" maxlength="2000"
                                  rows="2" placeholder="توضیحات تحویل بار">{{ $fa($field('shipping_note')) }}</textarea>
                    </details>
                    <div class="di-summary">
                        <div><span>کرایه در رسید ارسال</span><bdi id="dispatch-recorded">—</bdi></div>
                        @if($canShipEarly === null)
                            <div class="di-final"><strong>مبلغ فاکتور</strong><output id="dispatch-total" data-base="{{ (int) $invoice->total }}">{{ $money($invoice->total) }}</output></div>
                        @endif
                    </div>
                    <button class="cw-btn" type="submit" id="dispatch-submit" disabled>
                        <svg aria-hidden="true" viewBox="0 0 24 24"><path d="m4 12 5 5L20 6"/></svg>
                        تأیید و ثبت ارسال
                    </button>
                </div>
            </section>
        </form>
    @endif
    @if($canReturn)
        <details id="dispatch-refer" class="cw-sheet di-disclosure" @if(($dispatchWarning && $canShipEarly !== false) || $field('reason') !== '' || $errors->has('reason')) open @endif>
            <summary>ارجاع برای بررسی مجدد</summary>
            <form method="post" data-page-loading action="{{ route('warehouse.shipping.return', $routeParams) }}">
                @csrf
                <input type="hidden" name="version" value="{{ $version }}">
                <div class="di-field">
                    <label for="dispatch-reason">علت ارجاع</label>
                    <textarea id="dispatch-reason" name="reason" rows="2" required minlength="3" maxlength="1000"
                              placeholder="موردی را که نیاز به بررسی دارد بنویسید">{{ $fa($field('reason')) }}</textarea>
                </div>
                <div class="di-referral-actions">
                    <small>ارسال تا بررسی مجدد متوقف می‌شود.</small>
                    <button class="cw-btn" type="submit">بازگشت به جمع‌آوری</button>
                    @if($canReferPayment)
                        <button class="cw-btn" type="submit" formaction="{{ route('warehouse.shipping.review', $routeParams) }}">ارجاع به مالی</button>
                    @endif
                </div>
            </form>
        </details>
    @endif
    <details class="cw-sheet di-disclosure">
        <summary>اقلام فاکتور <small>{{ Fmt::number($items->count()) }} ردیف، {{ Fmt::number($items->sum('quantity')) }} عدد</small></summary>
        <div class="di-items">
            @foreach($items as $item)
                @php
                    $product = $item->product?->name ?: 'کالای شمارهٔ '.$item->product_id;
                    $variant = $item->variant?->variant_name ?: $item->variant?->variety_name;
                @endphp
                <div>
                    <span><b>{{ $fa($product) }}</b>@if($variant && $variant !== $product) {{ $fa($variant) }}@endif</span>
                    <small>{{ $item->source_warehouse_id === null ? 'مرکزی' : 'شوروم' }}</small>
                    <strong>{{ Fmt::number($item->quantity) }} عدد</strong>
                </div>
            @endforeach
        </div>
    </details>
</div>
@endsection
@push('scripts')
<script src="{{ asset('js/dispatch-inspect.js') }}?v={{ filemtime(public_path('js/dispatch-inspect.js')) }}" defer></script>
@endpush
