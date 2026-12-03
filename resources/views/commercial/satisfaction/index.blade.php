@extends('layouts.app')
@section('title','ثبت رضایت مشتریان')
@include('commercial.satisfaction.assets')
@section('content')
<div class="sat"><header><div><small>بازرگانی و فروش · پشتیبانی</small><h1>ثبت رضایت مشتریان</h1><p>{{ number_format($total) }} فرم ثبت‌شده</p></div><a class="btn btn-primary" href="{{ route('commercial.satisfaction.customers') }}">انتخاب مشتری و ثبت رضایت</a></header>
@if(session('success'))<article role="status">{{ session('success') }}</article>@endif
<form class="filters actions" method="get"><label>جستجو<input name="q" value="{{ request('q') }}" placeholder="نام یا شماره مشتری"></label><label>وضعیت خرید<select name="status"><option value="">همه</option>@foreach(['purchased'=>'خریدار','not_purchased'=>'خرید نکرده','legacy'=>'فرم قدیمی'] as $v=>$l)<option value="{{ $v }}" @selected(request('status')===$v)>{{ $l }}</option>@endforeach</select></label><button class="btn btn-primary">جستجو</button></form>
@forelse($forms as $form)<article><div class="actions"><strong>{{ $form->customer_name }}</strong><span dir="ltr">{{ $form->customer_phone }}</span><small>{{ \App\Services\Personnel\PersonnelDates::display($form->submitted_at) }} · {{ $form->creator_name ?: 'ثبت‌کننده قدیمی' }}</small><span>{{ ['purchased'=>'خریدار','not_purchased'=>'خرید نکرده'][$form->purchase_status] ?? 'فرم قدیمی' }}</span><a class="btn btn-outline-primary" href="{{ route('commercial.satisfaction.show',$form) }}">جزئیات</a></div></article>@empty<article>فرمی پیدا نشد.</article>@endforelse {{ $forms->links() }}</div>
@endsection