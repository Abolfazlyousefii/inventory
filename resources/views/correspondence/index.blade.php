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
            <div class="co-empty"><span class="co-empty-icon">@include('correspondence.icon',['icon'=>$paymentOnly?'file':'mail'])</span><h3>{{ $includesPayments ? 'موردی در این فهرست نیست' : 'نامه‌ای در این فهرست نیست' }}</h3></div>
        @else
            <div class="co-mail-list">
                <div class="co-mail-head" aria-hidden="true"><span>{{ $includesPayments ? 'موضوع / شرح درخواست' : 'موضوع نامه' }}</span><span>فرستنده</span><span>{{ $paymentOnly ? 'وضعیت' : 'وضعیت / اولویت' }}</span><span>تاریخ ارسال</span><span></span></div>
                <ul class="co-mail-items">
                @foreach($letters as $row)
                    @if($row instanceof \App\Models\PersonnelEntry)
                        @include('correspondence.payment-row', ['item'=>$row])
                        @continue
                    @endif
                    @php
                        $letter = $row;
                        $mail = $letter->mailboxes->first();
                        $myKind = $box === 'inbox' ? $letter->recipients->first()?->kind : null;
                        $isCopy = $myKind === 'cc';
                        $referral = in_array($box,['received','referred']) ? $letter->referrals->first(fn($r)=> (int) ($box==='received'?$r->to_user_id:$r->from_user_id)===(int)auth()->id()) : null;
                        $status = $letter->closed_at ? 'closed' : ($referral?->status ?? $mail?->status ?? 'sent');
                        $unread = $unreadIds->has($letter->id);
                        $isReply = $letter->relation_type === 'reply' && $letter->related_letter_id;
                        $url = route($letter->sent_at?'correspondence.show':'correspondence.edit',$letter);
                    @endphp
                    <li @class(['co-mail-item','co-unread'=>$unread,'ci-reply-item'=>$isReply,'ci-copy-item'=>$isCopy]) @if($myKind) data-ci-recipient-kind="{{ $myKind }}" @endif data-co-attention="{{ $unread ? '1' : '0' }}" @if($isReply) data-co-reply-id="{{ $letter->id }}" @endif>
                        <a class="co-mail-row" href="{{ $url }}">
                            <div class="co-mail-main">
                                <span class="co-mail-icon">@include('correspondence.icon',['icon'=>$isCopy?'copy':($isReply?'referred':($letter->sent_at?'mail':'drafts'))])</span>
                                <div class="co-mail-text">
                                    <strong class="co-letter-link">{{ $letter->subject ?: 'بدون موضوع' }}</strong>
                                    <span class="co-mail-sub">@if($isCopy)<span class="ci-copy-label">رونوشت</span>@endif@if($isReply)<span class="ci-reply-label">پاسخ نامه</span>@elseif($letter->relation_type==='correction')<span class="ci-reply-label">اصلاحیه</span>@endif<bdi>{{ $letter->number ?: 'پیش‌نویس' }}</bdi>@if($unread)<span class="co-unread-label"><span class="co-dot"></span>{{ $mail && !$mail->read_at ? 'خوانده‌نشده' : 'نیازمند مشاهده' }}</span>@elseif($letter->sent_at && $box !== 'sent')<span class="co-sr-only">خوانده شده</span>@endif</span>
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
