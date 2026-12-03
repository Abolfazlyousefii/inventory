@extends('layouts.app')
@section('title','ثبت رضایت مشتریان')
@include('commercial.satisfaction.assets')
@section('content')
<div class="sat"><header><div><h1>انتخاب مشتری</h1><p>همه مشتریان، مستقل از فروشنده مسئول</p></div><a href="{{ route('commercial.satisfaction.index') }}">سوابق رضایت‌ها</a></header><form class="filters actions"><label>نام، موبایل یا کد مشتری<input name="q" value="{{ request('q') }}"></label><button class="btn btn-primary">جستجو</button></form>
@forelse($customers as $customer)<article class="actions"><strong>{{ $customer->display_name }}</strong><span dir="ltr">{{ $customer->mobile }}</span><small>کد {{ $customer->id }} · مسئول: {{ $customer->assignment?->seller?->name ?: 'بدون مسئول' }} {{ !$customer->is_active ? '· غیرفعال' : '' }}</small><a class="btn btn-outline-primary" href="{{ route('commercial.satisfaction.create',['customer'=>$customer->id]) }}">ثبت رضایت</a></article>@empty<article>مشتری پیدا نشد.</article>@endforelse {{ $customers->links() }}</div>
@endsection