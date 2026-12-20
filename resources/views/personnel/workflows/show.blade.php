@extends('layouts.app')
@php
    $paymentTitle = isset($workflowPrefix) ? \App\Services\Correspondence\MailboxPayments::LABELS[$kind] : (\App\Models\PersonnelEntry::PAYMENT_REQUESTS[$kind] ?? null);
    $backUrl = match (true) {
        !empty($mailboxContext) => route('correspondence.index', $mailboxContext),
        isset($workflowPrefix) => route('correspondence.index', ['box'=>in_array($entry->status, \App\Models\PersonnelEntry::PAYMENT_ARCHIVE, true) ? 'archive' : ($owner && !$canRecordPayment ? 'sent' : 'inbox'), 'entry_kind'=>$kind]),
        $paymentTitle !== null => route('personnel.payments.index', ['tab'=>$owner ? 'mine' : 'team']),
        default => route(\App\Models\PersonnelEntry::routePrefix($kind).'.index'),
    };
@endphp
@section('title',$paymentTitle ?? ($kind==='leave'?'پیگیری مرخصی':'جزئیات گزارش کار'))
@include('personnel.workflows.assets')
@if(isset($workflowPrefix))
    @include('correspondence.assets')
    @push('styles')@include('correspondence.inbox-styles')@endpush
@endif
@section('content')
@if(isset($workflowPrefix))
    <div class="co co-inbox ci-request-form" dir="rtl">
    @include('correspondence.inbox-heading',['headingSubtitle'=>$paymentTitle,'headingActionUrl'=>$backUrl,'headingActionLabel'=>'بازگشت به سوابق','headingActionIcon'=>'back'])
@endif
<div @class(['hr', 'hr-form-page', 'hr-kind-'.$kind, 'hr-kind-payment' => $paymentTitle]) data-hr-workspace>
    @unless(isset($workflowPrefix))
        <header class="hr-heading"><div><small>پرسنل و همکاری</small><h1>{{ $paymentTitle ?? ($kind==='leave'?'پیگیری مرخصی':'جزئیات گزارش کار') }}</h1></div><a class="hr-button hr-secondary" href="{{ $backUrl }}">بازگشت به سوابق</a></header>
    @endunless
    <div class="hr-card">@include('personnel.workflows.detail')</div>
</div>
@if(isset($workflowPrefix))</div>@endif
@endsection
