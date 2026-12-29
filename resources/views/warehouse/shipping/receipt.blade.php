@extends('layouts.app')
@section('title', 'رسید ارسال بار')
@php
    use App\Support\SalesActivityFormat as Fmt;
    $fa = static fn ($value) => Fmt::fa(\App\Support\PhoneNormalizer::normalizeDigits((string) $value));
    $money = static fn ($value) => str_replace(',', '٬', Fmt::number($value)).' ریال';
    $pickup = $receipt?->method_type === 'pickup';
    $collect = $receipt?->method_type === 'collect';
    $method = $receipt?->method_name ?? $invoice->dispatchShippingMethod?->name ?? 'ثبت نشده';
    $address = $receipt ? $receipt->address : $invoice->customer_address;
    $freight = $receipt?->freight ?? $invoice->shipping_cost;
@endphp
@push('styles')
<link rel="stylesheet" href="{{ asset('css/collection-workspace.css') }}?v={{ filemtime(public_path('css/collection-workspace.css')) }}">
<link rel="stylesheet" href="{{ asset('css/dispatch-receipt.css') }}?v={{ filemtime(public_path('css/dispatch-receipt.css')) }}">
@endpush
@section('content')
<section id="dispatch-receipt" class="cw dr" dir="rtl">
    <article class="cw-sheet">
        <header class="dr-head">
            <div>
                <span class="dr-brand">{{ config('app.name') }}</span>
                <h1>رسید ارسال بار</h1>
            </div>
            <div class="dr-id">
                <strong>فاکتور <bdi>{{ $fa($invoice->uuid) }}</bdi></strong>
                <bdi>{{ Fmt::dateTime($receipt?->dispatched_at ?? $invoice->shipped_at) }}</bdi>
            </div>
        </header>
        <dl class="dr-data">
            <div><dt>گیرنده</dt><dd>{{ $fa($receipt?->recipient ?: $invoice->customer_name ?: 'ثبت نشده') }}</dd></div>
            <div><dt>تلفن تماس</dt><dd><bdi dir="ltr">{{ $fa($receipt?->mobile ?: $invoice->customer_mobile ?: '—') }}</bdi></dd></div>
            @unless($pickup)
                <div class="dr-wide"><dt>نشانی تحویل</dt><dd>{{ $fa($address ?: 'در زمان ارسال ثبت نشده') }}</dd></div>
            @endunless
            <div><dt>روش تحویل</dt><dd>{{ $fa($method) }}</dd></div>
            <div><dt>تعداد بسته</dt><dd>{{ $receipt ? Fmt::number($receipt->packages) : '—' }}</dd></div>
            @if($receipt?->tracking_code !== null)
                <div><dt>کد رهگیری یا بارنامه</dt><dd class="dr-code"><bdi dir="ltr">{{ $fa($receipt->tracking_code) }}</bdi></dd></div>
            @endif
            <div><dt>مسئول ارسال</dt><dd>{{ $fa($receipt?->operator_name ?? $invoice->shippedBy?->name ?? '—') }}</dd></div>
            @if(filled($invoice->shipping_note))
                <div class="dr-wide"><dt>یادداشت ارسال</dt><dd>{{ $fa($invoice->shipping_note) }}</dd></div>
            @endif
        </dl>
        <div class="dr-fee">
            <div>
                <strong>{{ $collect ? 'پس‌کرایه' : 'کرایهٔ ارسال' }}</strong>
                @if($receipt?->charged > 0)
                    <p>به مبلغ فاکتور و بدهی مشتری اضافه شد.</p>
                @elseif($receipt)
                    @if($collect && $freight > 0)
                        <p>پرداخت به باربری با گیرنده است. مبلغی به فاکتور اضافه نشد.</p>
                    @elseif($freight > 0)
                        <p>هزینه با شرکت است. بدهی مشتری تغییر نکرد.</p>
                    @endif
                    <p>فقط در سوابق ارسال ثبت شد.</p>
                @endif
            </div>
            <strong>{{ is_null($freight) ? 'ثبت نشده' : $money($freight) }}</strong>
        </div>
    </article>
    <div class="cw-links">
        <button type="button" class="cw-btn cw-start" onclick="window.print()">
            <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M6 9V3h12v6M6 17H3V9h18v8h-3M6 14h12v7H6zM17 11.5h1"/></svg>
            چاپ رسید
        </button>
        <a class="cw-btn" href="{{ route('warehouse.shipping.sheet', ['invoice' => $invoice->uuid] + $context) }}" target="_blank" rel="noopener">چاپ نسخه مشتری</a>
        <a class="cw-btn cw-back" href="{{ route('warehouse.shipping.index', $context) }}">بازگشت به صف ارسال</a>
    </div>
</section>
@endsection
