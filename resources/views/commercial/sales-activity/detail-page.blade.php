@extends('layouts.app')
@section('title','جزئیات فعالیت فروش')
@section('content_class','app-content-wide')
@include('commercial.sales-activity.assets')
@section('content')
<div class="sf-page sf-detail-page" data-sf-root dir="rtl">
    <div class="sf-header"><h1>جزئیات فعالیت فروش</h1><a class="sf-button" href="{{ route(app(\App\Services\SalesActivity\Access::class)->canView(auth()->user())?'commercial.sales-activity.index':'commercial.sales-activity.personal') }}">بازگشت به مدیریت پیگیری</a></div>
    <section class="sf-panel" data-sf-standalone>@include('commercial.sales-activity.'.$fragment)</section>
    @include('commercial.sales-activity.dialog')
</div>
@endsection
