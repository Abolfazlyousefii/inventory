<!doctype html>
<html lang="fa" dir="rtl">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <script src="{{ asset('js/app-theme.js') }}?v=20261025d"></script>
    <link rel="stylesheet" href="{{ asset('css/Vazirmatn.css') }}">
    <link rel="stylesheet" href="{{ asset('css/app-theme.css') }}?v=20261025d">
    @if(\App\Support\OtpPasswordSetup::requiresSetup(request()))
        <link rel="stylesheet" href="{{ asset('css/erp-auth.css') }}?v={{ filemtime(public_path('css/erp-auth.css')) }}">
    @endif
    <title>دسترسی تعریف نشده</title>
</head>
<body>
    <main style="max-width: 42rem; margin: 10vh auto; padding: 2rem; font-family: Tahoma, sans-serif; text-align: center">
        @if(session('success'))<p role="status">{{ session('success') }}</p>@endif
        <h1>دسترسی برای شما تعریف نشده است</h1>
        <p>لطفاً برای تعیین نقش و دسترسی با مدیر سامانه تماس بگیرید.</p>
        <form method="POST" action="{{ route('logout') }}">
            @csrf
            <button type="submit">خروج</button>
        </form>
    </main>
    @include('auth.partials.otp-password-setup')
</body>
</html>
