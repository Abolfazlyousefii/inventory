@extends('layouts.app')

@section('title', 'کارت ویزیت من')

@push('styles')
    <link rel="stylesheet" href="{{ asset('css/seller-business-card.css') }}">
@endpush

@section('content')
<div class="seller-card-ui seller-card-erp">
    @include('seller-card.icons')
    @php($photoUrl = $profilePhoto?->image_key ? route('profile.photo.image', ['user' => $seller->id, 'v' => hash('sha256', $profilePhoto->image_key)]) : null)
    <section class="wrap" @if($publicUrl) data-seller-card-url="{{ $publicUrl }}" @endif>
        <div class="card-page-heading">
            <div class="section-title">
                <h2>کارت ویزیت من</h2>
                <p>کارت را به مشتری نشان بده یا لینک آن را بفرست.</p>
            </div>
            @include('seller-card.tabs')
        </div>
        <div class="studio">
            <div class="sharing">
                <article class="business-card">
                    <div class="card-lines" aria-hidden="true"></div>
                    <div class="business-info">
                        <div class="card-brand"><img src="{{ asset('logo.png') }}" alt="" width="32" height="32"> آریا گستر</div>
                        <div class="business-person">
                            <span class="portrait portrait-large" aria-hidden="true">@if($photoUrl)<img class="loaded" src="{{ $photoUrl }}" alt="">@else{{ mb_substr($seller->name, 0, 1) }}@endif</span>
                            <h2>{{ $seller->name }}</h2>
                            <p>{{ $seller->position ?: 'کارشناس فروش آریا گستر' }}</p>
                            @if($accountPhone)<span class="business-phone"><svg class="icon" aria-hidden="true"><use href="#seller-card-icon-phone"/></svg><bdi dir="ltr">{{ \Morilog\Jalali\CalendarUtils::convertNumbers($accountPhone) }}</bdi></span>@endif
                        </div>
                        <span class="business-category">لوازم جانبی موبایل</span>
                    </div>
                    @if($publicUrl)
                        <button class="qr-tile" data-expand-qr type="button" aria-label="بزرگ‌نمایی کد QR کارت">
                            <canvas data-card-qr aria-label="کد QR صفحه درخواست تماس"></canvas><span>اسکن برای ارتباط</span>
                        </button>
                    @else
                        <span class="card-offline"><svg class="icon" aria-hidden="true"><use href="#seller-card-icon-qr"/></svg> کارت غیرفعال</span>
                    @endif
                </article>
                @if($publicUrl)
                    <div class="share-panel surface">
                        <label class="field share-field">لینک اختصاصی کارت
                            <input data-share-url type="url" readonly dir="ltr" value="{{ $publicUrl }}">
                            <span class="share-feedback" data-share-feedback role="status"></span>
                        </label>
                        <div class="share-actions">
                            <button type="button" class="button button-dark" data-copy-link><svg class="icon" aria-hidden="true"><use href="#seller-card-icon-link"/></svg> کپی لینک</button>
                            <button type="button" class="button button-line" data-download-qr><svg class="icon" aria-hidden="true"><use href="#seller-card-icon-download"/></svg> دانلود QR</button>
                        </div>
                    </div>
                @endif
            </div>
            <aside class="preview-panel">
                <div class="preview-title"><svg class="icon" aria-hidden="true"><use href="#seller-card-icon-screen"/></svg><h2>پیش‌نمایش گوشی مشتری</h2></div>
                <div class="phone-preview">
                    <div class="phone-cutout" aria-hidden="true"></div>
                    <div class="mini-cover"><img src="{{ asset('logo.png') }}" width="27" height="27" alt="آریا گستر"></div>
                    <span class="portrait mini-portrait" aria-hidden="true">{{ mb_substr($seller->name, 0, 1) }}</span>
                    <div class="mini-copy"><strong>{{ $seller->name }}</strong><small>فروش لوازم جانبی موبایل</small></div>
                    @if($publicUrl)
                        <a class="button button-green mini-action" target="_blank" rel="noopener" href="{{ $publicUrl }}">باز کردن فرم مشتری <svg class="icon" aria-hidden="true"><use href="#seller-card-icon-arrow"/></svg></a>
                    @else
                        <a class="button button-line mini-action" href="#seller-card-settings">فعال‌سازی کارت</a>
                    @endif
                    @if($publishedPhone)
                        <span class="mini-sec"><svg class="icon" aria-hidden="true"><use href="#seller-card-icon-phone"/></svg> ذخیره شماره فروشنده</span>
                    @endif
                    <span class="phone-bar" aria-hidden="true"></span>
                </div>
            </aside>
        </div>

        <section class="surface card-settings" id="seller-card-settings" aria-labelledby="card-settings-title">
            <div>
                <h2 id="card-settings-title">انتشار کارت و شماره تماس</h2>
                <p>کارت ویزیت از شماره تماس ثبت‌شده در پروفایل استفاده می‌کند.</p>
                @if($publicUrl && $accountPhone && !$publishedPhone)<p role="status">فرم مشتری فعال است. برای نمایش شماره فعلی، «انتشار شماره تماس» را بزن.</p>@endif
            </div>
            <form method="POST" action="{{ route('seller-card.save') }}" class="card-settings-form">
                @csrf
                <div class="share-actions">
                    @if(!$publicUrl || ($accountPhone && !$publishedPhone))
                        <button class="button button-dark" name="is_published" value="1" type="submit">{{ $publicUrl ? 'انتشار شماره تماس' : 'فعال‌سازی کارت' }}</button>
                    @endif
                    @if($publicUrl)<button class="button button-line" name="is_published" value="0" type="submit">غیرفعال‌کردن لینک</button>@endif
                </div>
            </form>
        </section>

        @if($publicUrl)
            <dialog class="popup qr-popup" aria-labelledby="seller-qr-title">
                <div class="popup-header"><h2 id="seller-qr-title">کد کارت ویزیت</h2><button class="icon-button" type="button" data-close-qr aria-label="بستن"><svg class="icon" aria-hidden="true"><use href="#seller-card-icon-close"/></svg></button></div>
                <div class="large-qr"><canvas aria-label="کد QR کارت ویزیت"></canvas></div>
                <a href="{{ $publicUrl }}" target="_blank" rel="noopener">باز کردن فرم مشتری</a>
            </dialog>
            <script defer src="{{ asset('js/seller-card-qrcode.min.js') }}"></script>
            <script defer src="{{ asset('js/seller-card-qr.js') }}"></script>
            <script defer src="{{ asset('js/seller-business-card.js') }}"></script>
        @endif
    </section>
</div>
@endsection
