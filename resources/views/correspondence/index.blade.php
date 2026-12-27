@extends('layouts.app')
@section('title','مکاتبات اداری')
@include('correspondence.assets')
@push('styles')
    @include('correspondence.inbox-styles')
@endpush
@section('content')
@php
    $correspondenceUnreadCount = $counts['unread'];
    $boxes = \App\Http\Controllers\CorrespondenceController::BOXES;
    $priorities = \App\Models\Letter::PRIORITIES;
    $statuses = \App\Models\Letter::STATUSES;
    $paymentLabels = \App\Services\Correspondence\MailboxPayments::LABELS;
    $paymentOnly = isset($paymentLabels[$entryKind]);
    $mailboxContext = array_filter($filters) + ['box' => $box];
    if ($letters->currentPage() > 1) $mailboxContext['page'] = $letters->currentPage();
    $includesPayments = $showPaymentFilters && !$recipientKind && $entryKind !== 'letter';
    $filterStatuses = $paymentOnly ? \Illuminate\Support\Arr::only(\App\Models\PersonnelEntry::STATUSES, ['pending','approved','rejected','cancelled']) : $statuses;
    if ($includesPayments) {
        $filterStatuses += \Illuminate\Support\Arr::only(\App\Models\PersonnelEntry::STATUSES, match ($box) {
            'archive' => ['paid'], 'search' => ['paid','awaiting_payment'], default => ['awaiting_payment'],
        });
    }
    if ($includesPayments && !$paymentOnly) {
        $filterStatuses += \Illuminate\Support\Arr::only(\App\Models\PersonnelEntry::STATUSES, ['approved','rejected','cancelled']);
    }
    $fa = fn ($value) => strtr((string) $value, ['0'=>'۰','1'=>'۱','2'=>'۲','3'=>'۳','4'=>'۴','5'=>'۵','6'=>'۶','7'=>'۷','8'=>'۸','9'=>'۹']);
    $advancedCount = collect($filters)->only(['number','sender','priority','status','read','from','until','near','attention'])->filter()->count();
    $hasFilters = collect($filters)->except(['box','entry_kind','recipient_kind'])->filter()->isNotEmpty();
    $emptyIsFiltered = $hasFilters || $box === 'search';
@endphp
<div class="co co-inbox" dir="rtl">
    @include('correspondence.inbox-heading',['headingActionUrl'=>route('correspondence.choose-type'),'headingActionLabel'=>'نامه جدید','headingAccent'=>$box])
    <section class="co-panel co-inbox-panel ci-panel">
        <form method="get" action="{{ route('correspondence.index') }}" class="co-filters ci-filters">
            <input type="hidden" name="box" value="{{ $box }}">
            @if($box === 'inbox' && $recipientKind !== null)<input type="hidden" name="recipient_kind" value="{{ $recipientKind }}">@endif
            @if($entryKind !== null)<input type="hidden" name="entry_kind" value="{{ $entryKind }}">@endif
            @if(!empty($filters['attention']))<input type="hidden" name="attention" value="1">@endif
            @if(!empty($filters['near']))<input type="hidden" name="near" value="1">@endif
            <div class="co-searchbar ci-searchbar">
                <label class="ci-search-main"><span class="co-sr-only">جست‌وجو</span><span class="co-search-field">@include('correspondence.icon',['icon'=>'search'])<input class="co-input" type="search" name="subject" maxlength="255" value="{{ $filters['subject'] ?? '' }}" placeholder="{{ $paymentOnly ? 'جست‌وجوی درخواست…' : ($includesPayments ? 'جست‌وجوی موضوع نامه یا شرح درخواست…' : 'جست‌وجوی موضوع نامه…') }}"></span></label>
                <button class="co-button co-primary ci-search-submit" type="submit">جست‌وجو</button>
            </div>
            <details class="ci-filter-disclosure">
                <summary class="co-button ci-filter-toggle">@include('correspondence.icon',['icon'=>'sliders']) <span>فیلترها</span>@if($advancedCount)<span class="ci-filter-count">{{ $fa($advancedCount) }}</span>@endif</summary>
                <section class="ci-filter-options" aria-labelledby="ci-filter-title">
                <div class="ci-filter-heading">
                    <h2 id="ci-filter-title">فیلترهای جست‌وجو</h2>
                    <div class="ci-filter-actions">
                        @if($box !== 'search')<a class="ci-filter-all" href="{{ route('correspondence.index', array_merge(\Illuminate\Support\Arr::except($filters, ['recipient_kind','entry_kind']), ['box'=>'search'])) }}">همه مکاتبات</a>@endif
                        @if($hasFilters)<a class="ci-filter-clear" href="{{ route('correspondence.index',['box'=>$box,'entry_kind'=>$entryKind,'recipient_kind'=>$recipientKind]) }}">پاک کردن فیلترها</a>@endif
                    </div>
                </div>
                @if(!empty($filters['near']))<p class="co-muted">فقط نامه‌های دارای مهلت نزدیک</p>@endif
                <div class="co-filter-grid">
                    <label>{{ $includesPayments ? 'شماره سند' : 'شماره نامه' }}<input class="co-input" name="number" maxlength="40" value="{{ $filters['number'] ?? '' }}" placeholder="{{ $paymentOnly ? '' : '1405-M-…' }}" dir="ltr"></label>
                    <label>نام فرستنده<input class="co-input" name="sender" maxlength="255" value="{{ $filters['sender'] ?? '' }}" placeholder="نام و نام خانوادگی"></label>
                    @unless($paymentOnly)
                    <label>اولویت<select class="co-input" name="priority"><option value="">همه اولویت‌ها</option>@foreach($priorities as $key=>$label)<option value="{{ $key }}" @selected(($filters['priority']??'')===$key)>{{ $label }}</option>@endforeach</select></label>
                    @endunless
                    @if(empty($filters['attention']))
                    <label>{{ $box === 'sent' ? 'وضعیت مطالعه من' : 'وضعیت مطالعه' }}<select class="co-input" name="read"><option value="">همه</option><option value="no" @selected(($filters['read']??'')==='no')>خوانده‌نشده</option><option value="yes" @selected(($filters['read']??'')==='yes')>خوانده شده</option></select></label>
                    @endif
                    <label>وضعیت اقدام<select class="co-input" name="status"><option value="">همه وضعیت‌ها</option>@foreach($filterStatuses as $key=>$label)<option value="{{ $key }}" @selected(($filters['status']??'')===$key)>{{ $label }}</option>@endforeach</select></label>
                    <label>از تاریخ<input class="co-input" type="date" name="from" value="{{ $filters['from']??'' }}"></label>
                    <label>تا تاریخ<input class="co-input" type="date" name="until" value="{{ $filters['until']??'' }}"></label>
                </div>
                </section>
            </details>
        </form>
        @include('correspondence.mailbox-nav')
        <div class="ci-overview">
            <div class="ci-title">
                <h2>{{ !empty($filters['attention']) ? 'نیازمند مشاهده' : ($box === 'sent' && $includesPayments ? 'ارسالی‌ها' : $boxes[$box]) }}</h2>
                <span>{{ $fa($letters->total()) }} {{ $includesPayments ? 'مورد' : 'نامه' }}</span>
                @if(!empty($filters['attention']))
                    <a class="ci-filter-clear" href="{{ route('correspondence.index', \Illuminate\Support\Arr::except($filters, ['attention','read'])) }}">حذف فیلتر مشاهده</a>
                @endif
            </div>
            <div class="ci-quick" aria-label="فیلترهای سریع">
                @if($counts['payouts'] > 0)
                    <a class="ci-quick-link ci-quick-link--payouts ci-quick-link--payment ci-attention" href="{{ route('correspondence.index',['box'=>'inbox','status'=>'awaiting_payment']) }}">
                        @include('correspondence.icon',['icon'=>'file'])<span>در انتظار واریز</span><strong>{{ $fa($counts['payouts']) }}</strong>
                    </a>
                @endif
                @foreach([
                    ['unread','نیازمند مشاهده',['box'=>'search','attention'=>1]],
                    ['urgent','فوری',['box'=>'search','priority'=>'urgent']],
                    ['pending','ارجاع در انتظار اقدام',['box'=>'received','status'=>'pending']],
                    ['near','مهلت نزدیک',['box'=>'search','near'=>1]],
                ] as [$key,$label,$params])
                    <a @class(['ci-quick-link', 'ci-quick-link--'.$key, 'ci-attention' => $key==='unread']) href="{{ route('correspondence.index',$params) }}" @if($key==='unread') data-co-unread-count="{{ $counts[$key] }}" @endif>@include('correspondence.icon',['icon'=>$key==='unread'?'mail':$key])<span>{{ $label }}</span><strong>{{ $fa($counts[$key]) }}</strong></a>
                @endforeach
            </div>
        </div>
        @if($box === 'inbox' || $showPaymentFilters)
            @include('correspondence.inbox-tabs')
        @endif
        @if($letters->isEmpty())
            <div class="co-empty ci-empty-state" data-co-empty-state>
                <span class="co-empty-icon ci-empty-icon">@include('correspondence.icon',['icon'=>$emptyIsFiltered?'search':($paymentOnly?'file':'mail')])</span>
                <div class="ci-empty-copy">
                    <h3>{{ $emptyIsFiltered ? 'نتیجه‌ای پیدا نشد' : ($includesPayments ? 'درخواستی در این فهرست نیست' : 'نامه‌ای در این صندوق نیست') }}</h3>
                    <p>{{ $emptyIsFiltered ? 'عبارت جست‌وجو یا فیلترهای انتخاب‌شده را تغییر دهید یا فیلترها را پاک کنید.' : 'در حال حاضر موردی برای نمایش در این بخش وجود ندارد.' }}</p>
                </div>
                @if($hasFilters)
                    <a class="co-button ci-empty-action" href="{{ route('correspondence.index',['box'=>$box,'entry_kind'=>$entryKind,'recipient_kind'=>$recipientKind]) }}">پاک کردن فیلترها</a>
                @elseif($box === 'search')
                    <a class="co-button ci-empty-action" href="{{ route('correspondence.index',['box'=>'inbox']) }}">بازگشت به صندوق ورودی</a>
                @endif
            </div>
        @else
            <div class="ci-infinite-scroll" data-co-infinite-scroll data-next-page-url="{{ $letters->nextPageUrl() ?? '' }}">
                <div class="co-mail-list">
                    <div class="co-mail-head" aria-hidden="true"><span>{{ $includesPayments ? 'موضوع / شرح درخواست' : 'موضوع نامه' }}</span><span>فرستنده</span><span>{{ $paymentOnly ? 'وضعیت' : 'وضعیت / اولویت' }}</span><span>تاریخ ارسال</span><span></span></div>
                    <ul class="co-mail-items" data-co-mail-items>
                        @include('correspondence.mail-items')
                    </ul>
                </div>
                <div class="ci-infinite-status" role="status" aria-live="polite">
                    <span class="ci-infinite-loading" data-co-infinite-loading hidden>
                        <span class="ci-infinite-spinner" aria-hidden="true"></span>
                        در حال بارگذاری نامه‌های بعدی…
                    </span>
                    <span class="ci-infinite-end" data-co-infinite-end @if($letters->hasMorePages()) hidden @endif>همه موارد نمایش داده شدند.</span>
                    <span class="ci-infinite-sentinel" data-co-infinite-sentinel aria-hidden="true"></span>
                    <a class="ci-load-more" data-co-load-more href="{{ $letters->nextPageUrl() ?: '#' }}" @if(!$letters->hasMorePages()) hidden @endif>بارگذاری بیشتر</a>
                </div>
            </div>
        @endif
    </section>
</div>
@endsection
