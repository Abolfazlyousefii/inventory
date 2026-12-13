@extends('layouts.erp-login')
@section('title', 'خطا در درخواست ورود')
@section('auth-content')
    <div class="erp-auth-heading">
        <span class="erp-auth-symbol"><x-erp-auth-icon name="shield" /></span>
        <h1 id="erp-auth-title">درخواست کامل نشد</h1>
        <p role="alert">{{ $message }}</p>
    </div>
    @auth('web')
        <a class="erp-auth-primary" href="{{ app(\App\Support\FirstAllowedPageResolver::class)->destination(auth('web')->user(), request()) }}">بازگشت به فضای کاری</a>
        <p class="erp-auth-hint">برای دریافت پیشنهاد جدید، از حساب خارج شوید و دوباره با کد پیامکی وارد شوید.</p>
    @else
        <a class="erp-auth-primary" href="{{ $returnUrl }}">بازگشت به ورود</a>
    @endauth
@endsection
