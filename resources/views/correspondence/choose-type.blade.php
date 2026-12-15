@extends('layouts.app')
@section('title','نامه جدید')
@include('correspondence.assets')
@push('styles')@include('correspondence.inbox-styles')@endpush
@section('content')
<div class="co co-inbox" dir="rtl">
    @include('correspondence.inbox-heading', ['headingSubtitle'=>'نامه جدید', 'headingActionUrl'=>route('correspondence.index'), 'headingActionLabel'=>'بازگشت به کارتابل', 'headingActionIcon'=>'back'])
    <section class="co-panel ci-panel" aria-labelledby="co-choose-type">
        <div class="ci-overview"><div class="ci-title"><h2 id="co-choose-type">نوع سند را انتخاب کنید</h2></div></div>
        <div class="co-mail-list">
            <ul class="co-mail-items">
                <li class="co-mail-item">
                    <a class="co-mail-row ci-compose-option" href="{{ route('correspondence.create') }}">
                        <div class="co-mail-main"><span class="co-mail-icon">@include('correspondence.icon',['icon'=>'office-mail'])</span><strong class="co-letter-link">مکاتبه</strong></div>
                        <span class="co-mail-open">@include('correspondence.icon',['icon'=>'arrow'])</span>
                    </a>
                </li>
                @if($canRequestPayment)
                    @foreach(\App\Services\Correspondence\MailboxPayments::LABELS as $kind => $label)
                        <li class="co-mail-item">
                            <a class="co-mail-row ci-compose-option" href="{{ route(\App\Models\PersonnelEntry::inboxRoutePrefix($kind).'.create') }}">
                                <div class="co-mail-main"><span class="co-mail-icon">@include('correspondence.icon',['icon'=>'file'])</span><strong class="co-letter-link">{{ $label }}</strong></div>
                                <span class="co-mail-open">@include('correspondence.icon',['icon'=>'arrow'])</span>
                            </a>
                        </li>
                    @endforeach
                @endif
            </ul>
        </div>
    </section>
</div>
@endsection
