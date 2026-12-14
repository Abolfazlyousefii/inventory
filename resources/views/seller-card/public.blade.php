<!doctype html>
<html lang="fa" dir="rtl">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <title>ارتباط با فروش | آریا گستر</title>
    <link rel="icon" href="{{ asset('logo.png') }}">
    <link rel="stylesheet" href="{{ asset('css/seller-business-card.css') }}">
</head>
<body class="seller-card-ui public-page">
    @include('seller-card.icons')
    <header class="topbar">
        <div class="topbar-inner">
            <div class="brand"><img src="{{ asset('logo.png') }}" alt="" width="40" height="40"><span>آریا گستر<small>ارتباط با فروش</small></span></div>
        </div>
    </header>
    <main class="customer-view">
        <article class="contact-card surface">
            <div class="customer-cover"><div class="cover-orbit" aria-hidden="true"></div><div class="customer-brand"><img src="{{ asset('logo.png') }}" alt="" width="34" height="34"> آریا گستر</div></div>
            @if($submitted)
                <div class="success-panel" role="status">
                    <span class="success-mark"><svg class="icon" aria-hidden="true"><use href="#seller-card-icon-check"/></svg></span>
                    <h1>درخواست شما ثبت شد</h1>
                    <p>درخواست برای {{ $seller->name }} فرستاده شد. همکار فروش با شما تماس می‌گیرد.</p>
                    <a class="button button-line" href="{{ route('seller-card.public.show', $card->public_key) }}">بازگشت به کارت فروشنده</a>
                </div>
            @else
                <div class="contact-content">
                    <header class="customer-identity">
                        <span class="portrait contact-portrait" aria-hidden="true">{{ mb_substr($seller->name, 0, 1) }}</span>
                        <div><h1>{{ $seller->name }}</h1><p>کارشناس فروش لوازم جانبی موبایل</p></div>
                    </header>
                    <div class="customer-actions">
                        <a class="button button-green" href="#seller-request"><svg class="icon" aria-hidden="true"><use href="#seller-card-icon-phone"/></svg> درخواست تماس</a>
                        @if($publishedPhone)
                            <a class="button button-line" href="{{ route('seller-card.public.contact', $card->public_key) }}"><svg class="icon" aria-hidden="true"><use href="#seller-card-icon-download"/></svg> ذخیره شماره فروشنده</a>
                        @endif
                    </div>
                    @if($publishedPhone)
                        <a class="public-card-phone" href="tel:+98{{ substr($publishedPhone, 1) }}"><svg class="icon" aria-hidden="true"><use href="#seller-card-icon-phone"/></svg><bdi dir="ltr">{{ \Morilog\Jalali\CalendarUtils::convertNumbers($publishedPhone) }}</bdi></a>
                    @endif
                    <form id="seller-request" method="POST" action="{{ route('seller-card.public.store', $card->public_key) }}">
                        @csrf
                        <input type="hidden" name="request_key" value="{{ $requestKey }}">
                        <h2>درخواست تماس با فروش</h2>
                        @if($errors->any())<p class="field-error request-errors" role="alert">لطفاً موارد مشخص‌شده را اصلاح کنید.</p>@endif
                        <fieldset class="request-topics">
                            <legend>موضوع درخواست</legend>
                            <div class="topic-options">
                                @foreach(\App\Models\SellerBusinessCardLead::TOPICS as $value => $topic)
                                    <label><input type="radio" name="topic" value="{{ $value }}" @checked(old('topic', 'wholesale') === $value) required><span>{{ $topic }}</span></label>
                                @endforeach
                            </div>
                            @error('topic')<span class="field-error">{{ $message }}</span>@enderror
                        </fieldset>
                        @php($oldText = fn ($key) => is_string(old($key)) ? old($key) : '')
                        <div class="form-grid">
                            <label class="field" for="request-name">نام و نام خانوادگی
                                <input id="request-name" name="name" value="{{ $oldText('name') }}" required minlength="2" maxlength="70" autocomplete="name" placeholder="نام کامل شما" @if($errors->has('name')) aria-invalid="true" aria-describedby="request-name-error" @endif>
                                @error('name')<span class="field-error" id="request-name-error">{{ $message }}</span>@enderror
                            </label>
                            <label class="field" for="request-mobile">شماره همراه
                                <input id="request-mobile" name="mobile" value="{{ $oldText('mobile') }}" type="tel" inputmode="tel" autocomplete="tel" dir="ltr" maxlength="24" required placeholder="۰۹…" @if($errors->has('mobile')) aria-invalid="true" aria-describedby="request-mobile-error" @endif>
                                @error('mobile')<span class="field-error" id="request-mobile-error">{{ $message }}</span>@enderror
                            </label>
                            <label class="field" for="request-shop"><span>نام فروشگاه <small>اختیاری</small></span>
                                <input id="request-shop" name="shop" value="{{ $oldText('shop') }}" maxlength="70" autocomplete="organization" placeholder="نام مجموعه" @if($errors->has('shop')) aria-invalid="true" @endif>
                                @error('shop')<span class="field-error">{{ $message }}</span>@enderror
                            </label>
                            <label class="field" for="request-city"><span>شهر <small>اختیاری</small></span>
                                <input id="request-city" name="city" value="{{ $oldText('city') }}" maxlength="40" autocomplete="address-level2" placeholder="شهر محل فعالیت" @if($errors->has('city')) aria-invalid="true" @endif>
                                @error('city')<span class="field-error">{{ $message }}</span>@enderror
                            </label>
                        </div>
                        <button class="button button-dark form-submit" type="submit">ارسال درخواست <svg class="icon" aria-hidden="true"><use href="#seller-card-icon-arrow"/></svg></button>
                        <p class="form-note">اطلاعات فرم برای پیگیری همین درخواست در اختیار فروشنده قرار می‌گیرد.</p>
                    </form>
                </div>
            @endif
        </article>
    </main>
</body>
</html>
