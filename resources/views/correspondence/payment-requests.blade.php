@extends('layouts.app')
@section('title', 'مکاتبات اداری')
@include('correspondence.assets')
@push('styles')
    @include('correspondence.inbox-styles')
@endpush
@push('scripts')
    <script defer src="{{ asset('js/personnel-workflows.js') }}?v={{ filemtime(public_path('js/personnel-workflows.js')) }}"></script>
@endpush
@section('content')
@php($label = $kind === 'advance' ? 'مساعده' : 'تأییدیه پرداخت')
<div class="co co-inbox" dir="rtl" data-hr-workspace>
    @include('correspondence.inbox-heading',['headingActionUrl'=>$canUse ? route($workflowPrefix.'.create') : null,'headingActionLabel'=>'درخواست جدید'])
    <section class="co-panel co-inbox-panel ci-panel">
        <form class="co-filters ci-filters" data-hr-filters action="{{ route($workflowPrefix.'.index') }}" method="get">
            <input type="hidden" name="tab" value="{{ $team ? 'team' : 'mine' }}">
            <div class="co-searchbar ci-searchbar">
                <label class="ci-search-main"><span class="co-sr-only">جست‌وجوی درخواست</span><span class="co-search-field">@include('correspondence.icon',['icon'=>'search'])<input class="co-input" type="search" name="q" value="{{ request('q') }}" maxlength="100" placeholder="جست‌وجوی بابت، نام یا دریافت‌کننده…"></span></label>
                <button class="co-button co-primary ci-search-submit" type="submit">جست‌وجو</button>
            </div>
            <details class="ci-filter-disclosure">
                <summary class="co-button ci-filter-toggle">@include('correspondence.icon',['icon'=>'sliders']) <span>فیلترها</span></summary>
                <div class="ci-filter-options">
                    <label class="ci-request-status">وضعیت درخواست
                        <select class="co-input" name="status">
                            <option value="">همه وضعیت‌ها</option>
                            @foreach(\App\Models\PersonnelEntry::STATUSES as $status=>$title)<option value="{{ $status }}" @selected(request('status') === $status)>{{ $title }}</option>@endforeach
                        </select>
                    </label>
                </div>
            </details>
        </form>
        @include('correspondence.mailbox-nav',['box'=>'inbox'])
        <div class="ci-overview">
            <div class="ci-title"><h2>{{ $label }}</h2></div>
            <nav class="ci-quick" aria-label="سوابق درخواست">
                @if($canUse)<a href="{{ route($workflowPrefix.'.index', ['tab'=>'mine']) }}" @class(['ci-quick-link','ci-attention'=>!$team]) @if(!$team) aria-current="page" @endif>@include('correspondence.icon',['icon'=>'person']) درخواست‌های من</a>@endif
                @if($canReview)<a href="{{ route($workflowPrefix.'.index', ['tab'=>'team']) }}" @class(['ci-quick-link','ci-attention'=>$team]) @if($team) aria-current="page" @endif>@include('correspondence.icon',['icon'=>'referral-in']) ارجاع‌شده به من</a>@endif
            </nav>
        </div>
        @include('correspondence.inbox-tabs')
        <div class="ci-request-feedback" data-hr-feedback role="status"></div>
        @include('correspondence.payment-request-list')
    </section>
</div>
@endsection
