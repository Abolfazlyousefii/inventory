@extends('layouts.erp-login')
@section('title', 'ورود با کد پیامکی')
@section('auth-content')
    <div class="erp-auth-heading">
        <span class="erp-auth-symbol"><x-erp-auth-icon name="mail" /></span>
        <h1 id="erp-auth-title">{{ $challenge ? 'کد ورود را وارد کنید' : 'ورود با کد پیامکی' }}</h1>
        <p>{{ $challenge ? 'کد شش‌رقمی پیامک را وارد کنید؛ پس از تکمیل، به‌صورت خودکار بررسی می‌شود.' : 'برای دریافت کد ورود، شماره موبایل خود را وارد کنید.' }}</p>
    </div>
    @if($challenge)
        <div class="erp-auth-options erp-auth-destination">
            <bdi dir="ltr">{{ substr($challenge['phone'], 0, 2).'•• ••• ••'.substr($challenge['phone'], -2) }}</bdi>
            <form method="POST" action="{{ route('login.otp.edit') }}" data-erp-auth-form>
                @csrf
                <input type="hidden" name="challenge" value="{{ $challenge['id'] }}">
                <button class="erp-auth-link" type="submit" data-erp-auth-submit>ویرایش شماره</button>
            </form>
        </div>
        <p class="erp-auth-notice" role="status"><x-erp-auth-icon name="check" /> {{ $publicNotice }}</p>
        @if($errors->has('phone'))<p class="erp-auth-error" role="alert">{{ $errors->first('phone') }}</p>@endif
        <form method="POST" action="{{ route('login.otp.verify') }}" id="erp-otp-verify-form" data-erp-auth-form data-erp-auth-auto-verify class="erp-auth-form">
            @csrf
            <input type="hidden" name="challenge" value="{{ $challenge['id'] }}">
            <div class="erp-auth-field">
                <label for="code">کد تأیید</label>
                <div class="erp-auth-code" data-erp-auth-code dir="ltr">
                    <input class="erp-auth-input" id="code" type="text" name="code" inputmode="numeric" autocomplete="one-time-code" maxlength="6" minlength="6" pattern="[0-9۰-۹٠-٩]{6}" required autofocus dir="ltr" aria-describedby="otp-help otp-code-error" @if($errors->has('code')) aria-invalid="true" @endif>
                    <div class="erp-auth-code-cells" aria-hidden="true" hidden>@for($i = 0; $i < 6; $i++)<span></span>@endfor</div>
                </div>
                <p class="erp-auth-error" id="otp-code-error" role="alert" aria-live="polite" data-erp-auth-otp-feedback @if(!$errors->has('code')) hidden @endif>{{ $errors->first('code') }}</p>
            </div>
            <p class="erp-auth-hint" id="otp-help">اعتبار هر کد از زمان صدور: {{ strtr((string) $expiresMinutes, ['0'=>'۰','1'=>'۱','2'=>'۲','3'=>'۳','4'=>'۴','5'=>'۵','6'=>'۶','7'=>'۷','8'=>'۸','9'=>'۹']) }} دقیقه.</p>
        </form>
        <form method="POST" action="{{ route('login.otp.request') }}" data-erp-auth-form class="erp-auth-resend">
            @csrf
            <input type="hidden" name="challenge" value="{{ $challenge['id'] }}">
            <span class="erp-auth-hint" data-erp-auth-countdown="{{ $retryAfter }}">{{ $retryAfter > 0 ? 'زمان ارسال مجدد: '.$retryAfter.' ثانیه' : 'می‌توانید کد دیگری دریافت کنید.' }}</span>
            <button type="submit" class="erp-auth-link" data-erp-auth-resend data-erp-auth-submit>ارسال مجدد کد</button>
        </form>
        <button type="submit" form="erp-otp-verify-form" class="erp-auth-primary" data-erp-auth-submit>تأیید خودکار و ورود <x-erp-auth-icon name="arrow" /></button>
        <p class="erp-auth-hint">اگر پیامک نرسید یا سرویس موقتاً در دسترس نبود، پس از پایان شمارنده دوباره درخواست دهید یا شماره را ویرایش کنید.</p>
    @else
        @if($errors->has('code'))<p class="erp-auth-error" role="alert">{{ $errors->first('code') }}</p>@endif
        <form method="POST" action="{{ route('login.otp.request') }}" data-erp-auth-form class="erp-auth-form">
            @csrf
            <x-erp-auth-field name="phone" label="شماره موبایل" type="tel" icon="phone" :value="old('phone')" autocomplete="username" inputmode="tel" required placeholder="09123456789" />
            <button type="submit" class="erp-auth-primary" data-erp-auth-submit>دریافت کد ورود <x-erp-auth-icon name="arrow" /></button>
        </form>
    @endif
    <a class="erp-auth-back" href="{{ route('login') }}">بازگشت به ورود با رمز عبور</a>
    <p class="erp-auth-security"><x-erp-auth-icon name="shield" /> کد ورود را در اختیار دیگران قرار ندهید.</p>
@endsection
