@extends('layouts.app')
@section('title', $team?'نمای مدیریت فروش':'تقویم پیگیری من')
@section('content_class','app-content-wide')
@include('commercial.sales-activity.assets')
@section('content')
<div class="sf-page" data-sf-root dir="rtl">
    <header class="sf-header">
        <div><p class="sf-eyebrow">بازرگانی و فروش</p><h1>{{ $team?'نمای مدیریت فروش':'پیگیری‌های من' }}</h1><p class="sf-muted">{{ $team?($allCompany?'عملکرد فروشندگان کل مجموعه · مجوز مستقل':'پیگیری مشتریان و عملکرد زیرمجموعهٔ مجاز شما'):'برنامه‌ریزی پیگیری و ثبت نتیجهٔ ارتباط با مشتری' }}</p></div>
        <div class="sf-head-actions">
            @if(!$team)<a class="sf-button" href="{{ route('commercial.customers.index') }}">مشتریان من</a><a class="sf-button" href="{{ route('commercial.followups.index',['scope'=>'all']) }}">فهرست پیگیری‌ها</a><a class="sf-button sf-primary" data-sf-open href="{{ route('commercial.sales-activity.schedule-form') }}">＋ ثبت پیگیری</a>@endif
            @if($team)<span class="sf-scope-label">{{ $allCompany?'کل مجموعه':'تیم سازمانی من' }}</span>@endif
        </div>
    </header>
    @include('commercial.sales-activity.panel')
    @include('commercial.sales-activity.dialog')
</div>
@endsection
