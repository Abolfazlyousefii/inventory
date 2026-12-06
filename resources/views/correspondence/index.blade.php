@extends('layouts.app')
@section('title','مکاتبات اداری')
@include('correspondence.assets')
@section('content')
@php
    $boxes = \App\Http\Controllers\CorrespondenceController::BOXES;
    $priorities = \App\Models\Letter::PRIORITIES;
    $statuses = \App\Models\Letter::STATUSES;
@endphp
<div class="co co-inbox" dir="rtl">
    <header class="co-heading">
        <div><span class="co-eyebrow">دبیرخانه سازمانی</span><h1>مکاتبات اداری</h1><p>نامه‌ها، ارجاع‌ها و پیگیری‌های شما در یک کارتابل.</p></div>
        <a class="co-button co-primary" href="{{ route('correspondence.create') }}">@include('correspondence.icon',['icon'=>'plus']) نامه جدید</a>
    </header>
    <div class="co-stats">
        @foreach([
            ['unread','خوانده‌نشده','mail',['box'=>'search','read'=>'no']],
            ['urgent','فوری','urgent',['box'=>'search','priority'=>'urgent']],
            ['pending','در انتظار اقدام','pending',['box'=>'received','status'=>'pending']],
            ['near','مهلت نزدیک (۲۴ ساعت)','near',['box'=>'search','near'=>1]],
        ] as [$key,$label,$symbol,$params])
            <a class="co-stat co-stat-{{ $key }}" href="{{ route('correspondence.index',$params) }}"><span class="co-stat-icon" aria-hidden="true">@include('correspondence.icon',['icon'=>$symbol])</span><div><strong>{{ number_format($counts[$key]) }}</strong><span>{{ $label }}</span></div></a>
        @endforeach
    </div>
    <div class="co-workspace"><nav class="co-tabs" aria-label="صندوق‌های مکاتبات">
        <span class="co-nav-caption">کارتابل من</span>
        @foreach($boxes as $key=>$label)
            <a href="{{ route('correspondence.index',['box'=>$key]) }}" @class(['is-active'=>$box===$key]) @if($box===$key) aria-current="page" @endif>@include('correspondence.icon',['icon'=>$key==='sent'?'send':$key])<span>{{ $label }}</span></a>
        @endforeach
    </nav>
    <section class="co-panel co-inbox-panel">
        <div class="co-section-heading"><div><h2>{{ !empty($filters['attention']) ? 'نامه‌های نیازمند مشاهده' : $boxes[$box] }}</h2><p>{{ number_format($letters->total()) }} نامه</p></div></div>
        <form method="get" action="{{ route('correspondence.index') }}" class="co-filters">
            <input type="hidden" name="box" value="{{ $box }}">
            @if(!empty($filters['attention']))<input type="hidden" name="attention" value="1">@endif
            @if(!empty($filters['near']))<input type="hidden" name="near" value="1">@endif
            <div class="co-searchbar">
            <label><span class="co-sr-only">موضوع</span><span class="co-search-field">@include('correspondence.icon',['icon'=>'search'])<input class="co-input" type="search" name="subject" maxlength="255" value="{{ $filters['subject'] ?? '' }}" placeholder="جست‌وجو در موضوع نامه‌ها"></span></label>
                <button class="co-button co-primary" type="submit">جست‌وجو</button>
                <a class="co-button co-quiet" href="{{ route('correspondence.index',['box'=>$box]) }}">پاک کردن</a>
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
                        $unread = $letter->sent_at && $mail && !$mail->read_at;
                        $url = route($letter->sent_at?'correspondence.show':'correspondence.edit',$letter);
                    @endphp
                    <li @class(['co-mail-item','co-unread'=>$unread])>
                        <a class="co-mail-row" href="{{ $url }}">
                            <div class="co-mail-main">
                                <span class="co-mail-icon">@include('correspondence.icon',['icon'=>$letter->sent_at?'mail':'drafts'])</span>
                                <div class="co-mail-text">
                                    <strong class="co-letter-link">{{ $letter->subject ?: 'بدون موضوع' }}</strong>
                                    <span class="co-mail-sub"><bdi>{{ $letter->number ?: 'پیش‌نویس' }}</bdi>@if($unread)<span class="co-unread-label"><span class="co-dot"></span>{{ $box === 'sent' ? 'خوانده‌نشده توسط شما' : 'خوانده‌نشده' }}</span>@elseif($letter->sent_at && $box !== 'sent')<span class="co-sr-only">خوانده شده</span>@endif</span>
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
    </section></div>
</div>
@endsection
