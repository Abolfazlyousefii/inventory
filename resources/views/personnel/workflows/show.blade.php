@extends('layouts.app')
@php($paymentTitle = \App\Models\PersonnelEntry::PAYMENT_REQUESTS[$kind] ?? null)
@section('title',$paymentTitle ?? ($kind==='leave'?'پیگیری مرخصی':'جزئیات گزارش کار'))
@include('personnel.workflows.assets')
@section('content')
<div @class(['hr', 'hr-form-page', 'hr-kind-'.$kind, 'hr-kind-payment' => $paymentTitle]) data-hr-workspace><header class="hr-heading"><div><small>پرسنل و همکاری</small><h1>{{ $paymentTitle ?? ($kind==='leave'?'پیگیری مرخصی':'جزئیات گزارش کار') }}</h1></div><a class="hr-button hr-secondary" href="{{ $paymentTitle ? route('personnel.payments.index', ['tab' => $owner ? 'mine' : 'team']) : route(\App\Models\PersonnelEntry::routePrefix($kind).'.index') }}">بازگشت به سوابق</a></header><div class="hr-card">@include('personnel.workflows.detail')</div></div>
@endsection
