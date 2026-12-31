@extends('layouts.app')

@section('title', 'سرعت پیش‌فرض پخش')
@section('content_class', 'app-content-wide')

@section('content')
<div class="learning-page learning-settings-page">
    <nav class="learning-breadcrumb" aria-label="مسیر صفحه"><a href="{{ route('learning.index') }}">آموزش سامانه</a><span>/</span><span>سرعت پیش‌فرض</span></nav>
    <header class="learning-heading"><div class="learning-heading__copy"><span class="learning-eyebrow">شخصی‌سازی حساب کاربری</span><h1>سرعت پیش‌فرض پخش</h1><p>سرعت شروع ویدئوهای آموزشی را انتخاب کنید. تنظیمات پنجره کوچک و تصویر در تصویر، داخل تنظیمات هر ویدئو قرار دارد.</p></div></header>

    <form class="learning-settings-card" method="POST" action="{{ route('learning.preferences.update') }}">
        @csrf
        @method('PUT')
        <div class="learning-setting-row learning-setting-row--rate">
            <div><strong>سرعت شروع ویدئوها</strong><p>این سرعت هنگام شروع ویدئوهای آموزشی اعمال می‌شود و در هر ویدئو نیز می‌توانید آن را تغییر دهید.</p></div>
            <select name="playback_rate" aria-label="سرعت پیش‌فرض پخش">
                @foreach([0.5, 0.75, 1, 1.25, 1.5, 1.75, 2] as $rate)
                    <option value="{{ $rate }}" @selected((float) $preferences->playback_rate === (float) $rate)>{{ $rate }}×</option>
                @endforeach
            </select>
        </div>
        <div class="learning-settings-footer"><a class="learning-button learning-button--quiet" href="{{ route('learning.index') }}">بازگشت</a><button class="learning-button learning-button--primary" type="submit">ذخیره سرعت</button></div>
    </form>
</div>
@endsection

@push('styles')
<link rel="stylesheet" href="{{ asset('css/learning.css') }}?v={{ filemtime(public_path('css/learning.css')) }}">
@endpush
