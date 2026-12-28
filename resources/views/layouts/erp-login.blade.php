<!DOCTYPE html>
<html lang="fa" dir="rtl">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>@yield('title') | {{ config('app.name', 'آریا گستر') }}</title>
    <script src="{{ asset('js/app-theme.js') }}?v=20261025d"></script>
    @include('layouts.page-loading')
    <link rel="stylesheet" href="{{ asset('css/Vazirmatn.css') }}">
    <link rel="stylesheet" href="{{ asset('css/app-theme.css') }}?v=20261025d">
    <link rel="stylesheet" href="{{ asset('css/erp-auth.css') }}?v={{ filemtime(public_path('css/erp-auth.css')) }}">
    <script defer src="{{ asset('js/erp-auth.js') }}?v={{ filemtime(public_path('js/erp-auth.js')) }}"></script>
</head>
<body class="erp-auth-page">
    @include('layouts.theme-toggle', ['themeToggleClass' => 'guest-theme-toggle'])
    <main class="erp-auth-shell">
        <a class="erp-auth-brand" href="{{ route('login') }}">
            <x-application-logo class="erp-auth-logo" />
            <span><strong>آریا گستر</strong><small>نرم‌افزار یکپارچه سازمان</small></span>
        </a>
        <section class="erp-auth-card erp-auth-ui{{ !empty($challenge) ? ' erp-auth-card--otp-verify' : '' }}" aria-labelledby="erp-auth-title">
            <nav class="erp-auth-tabs" aria-label="روش ورود">
                <a href="{{ route('login') }}" @if(request()->routeIs('login')) aria-current="page" @endif>رمز عبور</a>
                <a href="{{ route('login.otp') }}" @if(request()->routeIs('login.otp')) aria-current="page" @endif>کد پیامکی</a>
            </nav>
            @yield('auth-content')
        </section>
        <footer class="erp-auth-footer">آریا گستر · مدیریت موجودی و فروش</footer>
    </main>
</body>
</html>
