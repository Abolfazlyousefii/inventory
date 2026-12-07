@extends('layouts.app')
@section('title','مکاتبات اداری')
@include('correspondence.assets')
@push('styles')
    @include('correspondence.inbox-styles')
@endpush
@section('content')
@php
    $boxes = \App\Http\Controllers\CorrespondenceController::BOXES;
    $priorities = \App\Models\Letter::PRIORITIES;
    $statuses = \App\Models\Letter::STATUSES;
    $fa = fn ($value) => strtr((string) $value, ['0'=>'۰','1'=>'۱','2'=>'۲','3'=>'۳','4'=>'۴','5'=>'۵','6'=>'۶','7'=>'۷','8'=>'۸','9'=>'۹']);
    $moreBoxes = ['received','referred','archive'];
@endphp
<div class="co co-inbox" dir="rtl">
    <header class="co-heading ci-heading">
        <div><h1>مکاتبات اداری</h1><p>کارتابل من</p></div>
        <a class="co-button co-primary" href="{{ route('correspondence.create') }}">@include('correspondence.icon',['icon'=>'plus']) نامه جدید</a>
    </header>
    <section class="co-panel co-inbox-panel ci-panel">
        <form method="get" action="{{ route('correspondence.index') }}" class="co-filters ci-filters">
            @if(!empty($filters['attention']))<input type="hidden" name="attention" value="1">@endif
            @if(!empty($filters['near']))<input type="hidden" name="near" value="1">@endif
            <div class="co-searchbar ci-searchbar">
                <label class="ci-search-main"><span class="co-sr-only">موضوع نامه</span><span class="co-search-field">@include('correspondence.icon',['icon'=>'search'])<input class="co-input" type="search" name="subject" maxlength="255" value="{{ $filters['subject'] ?? '' }}" placeholder="جست‌وجوی موضوع نامه…"></span></label>
                <label class="ci-search-scope"><span class="co-sr-only">محدوده جست‌وجو</span><select name="box" class="co-input" aria-label="محدوده جست‌وجو"><option value="search" @selected($box==='search')>همه مکاتبات</option>@foreach($boxes as $key=>$label)@if($key!=='search')<option value="{{ $key }}" @selected($box===$key)>{{ $label }}</option>@endif @endforeach</select></label>
                <button class="co-button co-primary" type="submit">جست‌وجو</button>
                @if(collect($filters)->except('box')->filter()->isNotEmpty())<a class="co-button co-quiet" href="{{ route('correspondence.index',['box'=>$box]) }}">پاک کردن</a>@endif
            </div>
            <details class="co-disclosure co-filter-more" @if(collect($filters)->only(['number','sender','priority','status','read','from','until','near'])->filter()->isNotEmpty()) open @endif>
                <summary>@include('correspondence.icon',['icon'=>'filter']) فیلترهای بیشتر</summary>
                @if(!empty($filters['near']))<p class="co-muted">فقط نامه‌های دارای مهلت نزدیک</p>@endif
                <div class="co-filter-grid">
            <label>شماره نامه<input class="co-input" name="number" maxlength="40" value="{{ $filters['number'] ?? '' }}" placeholder="1405-M-…" dir="ltr"></label>
            <label>نام فرستنده<input class="co-input" name="sender" maxlength="255" value="{{ $filters['sender'] ?? '' }}" placeholder="نام و نام خانوادگی"></label>
            <label>اولویت<select class="co-input" name="priority"><option value="">همه اولویت‌ها</option>@foreach($priorities as $key=>$label)<option value="{{ $key }}" @selected(($filters['priority']??'')===$key)>{{ $label }}</option>@endforeach</select></label>
            <label>وضعیت اقدام<select class="co-input" name="status"><option value="">همه وضعیت‌ها</option>@foreach($statuses as $key=>$label)<option value="{{ $key }}" @selected(($filters['status']??'')===$key)>{{ $label }}</option>@endforeach</select></label>
            <label>{{ $box === 'sent' ? 'وضعیت مطالعه من' : 'وضعیت مطالعه' }}<select class="co-input" name="read"><option value="">همه</option><option value="no" @selected(($filters['read']??'')==='no')>خوانده‌نشده</option><option value="yes" @selected(($filters['read']??'')==='yes')>خوانده شده</option></select></label>
            <label>از تاریخ<input class="co-input" type="date" name="from" value="{{ $filters['from']??'' }}"></label>
            <label>تا تاریخ<input class="co-input" type="date" name="until" value="{{ $filters['until']??'' }}"></label>
                </div>
            </details>
        </form>
        <nav class="ci-nav" aria-label="صندوق‌های مکاتبات">
            @foreach(['inbox'=>'ورودی','sent'=>'ارسالی','drafts'=>'پیش‌نویس'] as $key=>$label)
                <a class="ci-tab {{ $box===$key?'is-active':'' }}" href="{{ route('correspondence.index',['box'=>$key]) }}" @if($box===$key) aria-current="page" @endif>@include('correspondence.icon',['icon'=>$key==='sent'?'send':$key])<span>{{ $label }}</span></a>
            @endforeach
            <details class="ci-more">
                <summary @class(['ci-tab','is-active'=>in_array($box,$moreBoxes,true)])>بیشتر</summary>
                <div class="ci-more-menu">
                    @foreach($moreBoxes as $key)<a class="ci-tab {{ $box===$key?'is-active':'' }}" href="{{ route('correspondence.index',['box'=>$key]) }}" @if($box===$key) aria-current="page" @endif>@include('correspondence.icon',['icon'=>$key])<span>{{ $boxes[$key] }}</span></a>@endforeach
                </div>
            </details>
        </nav>
        <div class="ci-overview">
            <div class="ci-title"><h2>{{ !empty($filters['attention']) ? 'نامه‌های نیازمند مشاهده' : $boxes[$box] }}</h2><span>{{ $fa($letters->total()) }} نامه</span></div>
            <div class="ci-quick" aria-label="فیلترهای سریع">
                @foreach([
                    ['unread','نیازمند مشاهده',['box'=>'search','attention'=>1]],
                    ['urgent','فوری',['box'=>'search','priority'=>'urgent']],
                    ['pending','ارجاع در انتظار اقدام',['box'=>'received','status'=>'pending']],
                    ['near','مهلت نزدیک',['box'=>'search','near'=>1]],
                ] as [$key,$label,$params])
                    <a class="ci-quick-link {{ $key==='unread'?'ci-attention':'' }}" href="{{ route('correspondence.index',$params) }}" @if($key==='unread') data-co-unread-count="{{ $counts[$key] }}" @endif><span>{{ $label }}</span><strong>{{ $fa($counts[$key]) }}</strong></a>
                @endforeach
            </div>
        </div>
        @if($letters->isEmpty())
            <div class="co-empty"><span class="co-empty-icon">@include('correspondence.icon',['icon'=>'mail'])</span><h3>نامه‌ای در این فهرست نیست</h3><p>فیلترها را تغییر دهید یا نامه جدیدی ثبت کنید.</p><a class="co-button" href="{{ route('correspondence.create') }}">نوشتن نامه</a></div>
        @else
            <div class="co-mail-list">
                <div class="co-mail-head" aria-hidden="true"><span>موضوع نامه</span><span>فرستنده</span><span>وضعیت / اولویت</span><span>تاریخ ارسال</span><span></span></div>
                <ul class="co-mail-items">
                @foreach($letters as $letter)
                    @php
                        $mail = $letter->mailboxes->first();
                        $referral = in_array($box,['received','referred']) ? $letter->referrals->first(fn($r)=> (int) ($box==='received'?$r->to_user_id:$r->from_user_id)===(int)auth()->id()) : null;
                        $status = $letter->closed_at ? 'closed' : ($referral?->status ?? $mail?->status ?? 'sent');
                        $unread = $unreadIds->has($letter->id);
                        $isReply = $letter->relation_type === 'reply' && $letter->related_letter_id;
                        $url = route($letter->sent_at?'correspondence.show':'correspondence.edit',$letter);
                    @endphp
                    <li @class(['co-mail-item','co-unread'=>$unread,'ci-reply-item'=>$isReply]) data-co-attention="{{ $unread ? '1' : '0' }}" @if($isReply) data-co-reply-id="{{ $letter->id }}" @endif>
                        <a class="co-mail-row" href="{{ $url }}">
                            <div class="co-mail-main">
                                <span class="co-mail-icon">@include('correspondence.icon',['icon'=>$isReply?'referred':($letter->sent_at?'mail':'drafts')])</span>
                                <div class="co-mail-text">
                                    <strong class="co-letter-link">{{ $letter->subject ?: 'بدون موضوع' }}</strong>
                                    <span class="co-mail-sub">@if($isReply)<span class="ci-reply-label">پاسخ نامه</span>@elseif($letter->relation_type==='correction')<span class="ci-reply-label">اصلاحیه</span>@endif<bdi>{{ $letter->number ?: 'پیش‌نویس' }}</bdi>@if($unread)<span class="co-unread-label"><span class="co-dot"></span>{{ $mail && !$mail->read_at ? 'خوانده‌نشده' : 'نیازمند مشاهده' }}</span>@elseif($letter->sent_at && $box !== 'sent')<span class="co-sr-only">خوانده شده</span>@endif</span>
                                    @if($box === 'sent' && $letter->relationLoaded('readReceipts'))
                                        @include('correspondence.read-receipts',['letter'=>$letter,'expanded'=>false])
                                    @endif
                                </div>
                            </div>
                            <div class="co-mail-sender"><span class="co-mobile-label">فرستنده</span>{{ $letter->sender->name }}</div>
                            <div class="co-mail-status"><span class="co-status co-status-{{ $status }}">{{ !$letter->sent_at?'پیش‌نویس':$statuses[$status] }}</span><span class="co-pill co-{{ $letter->priority }}">{{ $priorities[$letter->priority] }}</span></div>
                            <div class="co-mail-date"><span class="co-mobile-label">تاریخ ارسال</span>{{ \App\Support\JalaliDate::dateTime($letter->sent_at) }}@if($referral?->due_at || $letter->due_at)<small>مهلت: {{ \App\Support\JalaliDate::dateTime($referral?->due_at ?? $letter->due_at) }}</small>@endif</div>
                            <span class="co-mail-open"><span class="co-sr-only">{{ $letter->sent_at?'مشاهده نامه':'ادامه ویرایش' }}</span>@include('correspondence.icon',['icon'=>'arrow'])</span>
                        </a>
                    </li>
                @endforeach
                </ul>
            </div>
            <div class="co-pagination">{{ $letters->links() }}</div>
        @endif
    </section>
</div>
@endsection
