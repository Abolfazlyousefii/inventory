@extends('layouts.app')

@section('title', 'دسترسی غیرمجاز')

@section('content')
@php
    $creditAccessDenied = auth()->check() && request()->routeIs('sales-credit.*');
@endphp
<div class="container py-5" dir="rtl">
    <div class="row justify-content-center">
        <div class="col-lg-7">
            <div class="card border-0 shadow-sm text-center overflow-hidden">
                <div class="card-body p-5">
                    <div class="display-1 fw-bold text-danger mb-3">{{ $creditAccessDenied ? '۴۰۳' : '403' }}</div>
                    <h1 class="h4 fw-bold mb-3">دسترسی غیرمجاز</h1>
                    @if($creditAccessDenied)
                        <p class="mb-2">حساب فعلی <strong><bdi>{{ auth()->user()->name }}</bdi></strong> (کد {{ \App\Support\SalesActivityFormat::fa(auth()->id()) }})</p>
                        <p class="text-muted mb-4">
                            این حساب به بخش مشتریان دایموند دسترسی ندارد. برای تغییر حساب، خارج شوید و با حساب مجاز وارد شوید.
                        </p>
                    @else
                    <p class="text-muted mb-4">
                        {{ $exception->getMessage() ?: 'متأسفیم، اما شما اجازه مشاهده این منبع را ندارید. در صورت نیاز به دسترسی، لطفاً با مدیر سیستم تماس بگیرید.' }}
                    </p>
                    @endif
                    <div class="d-flex gap-2 justify-content-center flex-wrap">
                        @if($creditAccessDenied)
                            <form method="POST" action="{{ route('logout') }}">
                                @csrf
                                <button type="submit" class="btn btn-primary px-4">خروج برای تغییر حساب</button>
                            </form>
                        @elseif(auth()->check())
                            <a href="{{ route('dashboard') }}" class="btn btn-primary px-4">بازگشت به داشبورد</a>
                        @else
                            <a href="{{ route('login') }}" class="btn btn-primary px-4">ورود به حساب کاربری</a>
                        @endif
                        <button type="button" onclick="history.back()" class="btn btn-outline-secondary px-4">بازگشت</button>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>
@endsection
