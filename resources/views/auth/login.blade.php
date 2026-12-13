@extends('layouts.erp-login')
@section('title', 'ورود به آریا گستر')
@section('auth-content')
    <div class="erp-auth-heading">
        <span class="erp-auth-symbol"><x-erp-auth-icon name="lock" /></span>
        <h1 id="erp-auth-title">ورود به آریا گستر</h1>
        <p>خوش آمدید؛ برای شروع، وارد حساب خود شوید.</p>
    </div>
    @if(session('status'))<p class="erp-auth-notice" role="status">{{ session('status') }}</p>@endif
    <form method="POST" action="{{ route('login') }}" data-erp-auth-form class="erp-auth-form">
        @csrf
        <x-erp-auth-field name="phone" label="شماره موبایل" type="tel" icon="phone" :value="old('phone')" autocomplete="username" inputmode="tel" required placeholder="09123456789" />
        <x-erp-auth-field name="password" label="رمز عبور" type="password" icon="lock" autocomplete="current-password" required />
        <div class="erp-auth-options">
            <label class="erp-auth-remember"><input type="checkbox" checked disabled aria-describedby="remember-explanation"> مرا به خاطر بسپار</label>
            @if(Route::has('password.request'))<a href="{{ route('password.request') }}">رمز را فراموش کرده‌اید؟</a>@endif
        </div>
        <p class="erp-auth-hint erp-auth-remember-hint" id="remember-explanation">ورود ماندگار در این سامانه فعال است.</p>
        <button type="submit" class="erp-auth-primary" data-erp-auth-submit>ورود به حساب <x-erp-auth-icon name="arrow" /></button>
    </form>
    <p class="erp-auth-security"><x-erp-auth-icon name="shield" /> ورود امن به فضای کاری شما</p>
@endsection
