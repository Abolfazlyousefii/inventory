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
        <div><span class="co-eyebrow">دبیرخانه / کارتابل</span><h1>مکاتبات اداری</h1></div>
        <a class="co-button co-primary" href="{{ route('correspondence.create') }}"><span aria-hidden="true">＋</span> نامه جدید</a>
    </header>
    <div class="co-stats">
        @foreach([
            ['unread','خوانده‌نشده','✉',['box'=>'search','read'=>'no']],
            ['urgent','فوری','!',['box'=>'search','priority'=>'urgent']],
            ['pending','در انتظار اقدام','↳',['box'=>'received','status'=>'pending']],
            ['near','مهلت نزدیک (۲۴ ساعت)','◷',['box'=>'search','near'=>1]],
        ] as [$key,$label,$symbol,$params])
            <a class="co-stat co-stat-{{ $key }}" href="{{ route('correspondence.index',$params) }}"><span class="co-stat-icon" aria-hidden="true">{{ $symbol }}</span><div><strong>{{ number_format($counts[$key]) }}</strong><span>{{ $label }}</span></div></a>
        @endforeach
    </div>
    <div class="co-workspace"><nav class="co-tabs" aria-label="صندوق‌های مکاتبات">
        <span class="co-nav-caption">کارتابل من</span>
        @foreach($boxes as $key=>$label)
            <a href="{{ route('correspondence.index',['box'=>$key]) }}" @class(['is-active'=>$box===$key]) @if($box===$key) aria-current="page" @endif><span class="co-nav-icon" aria-hidden="true">{{ ['inbox'=>'▤','sent'=>'↗','received'=>'↙','referred'=>'↳','drafts'=>'✎','archive'=>'▣','search'=>'⌕'][$key] ?? '•' }}</span>{{ $label }}</a>
        @endforeach
    </nav>
    <section class="co-panel">
        <div class="co-section-heading"><div><h2>{{ $boxes[$box] }}</h2><p>{{ number_format($letters->total()) }} نامه</p></div></div>
        <form method="get" action="{{ route('correspondence.index') }}" class="co-filters">
            <input type="hidden" name="box" value="{{ $box }}">
            @if(!empty($filters['near']))<input type="hidden" name="near" value="1">@endif
            <div class="co-searchbar">
            <label>موضوع<input class="co-input" type="search" name="subject" maxlength="255" value="{{ $filters['subject'] ?? '' }}" placeholder="جست‌وجو در موضوع نامه‌ها"></label>
                <button class="co-button co-primary" type="submit">جست‌وجو</button>
                <a class="co-button co-quiet" href="{{ route('correspondence.index',['box'=>$box]) }}">پاک کردن</a>
            </div>
            <details class="co-disclosure co-filter-more" @if(collect($filters)->only(['number','sender','priority','status','read','from','until','near'])->filter()->isNotEmpty()) open @endif>
                <summary>فیلترهای بیشتر</summary>
                @if(!empty($filters['near']))<p class="co-muted">فقط نامه‌های دارای مهلت نزدیک</p>@endif
                <div class="co-filter-grid">
            <label>شماره نامه<input class="co-input" name="number" maxlength="40" value="{{ $filters['number'] ?? '' }}" placeholder="1405-M-…" dir="ltr"></label>
            <label>نام فرستنده<input class="co-input" name="sender" maxlength="255" value="{{ $filters['sender'] ?? '' }}" placeholder="نام و نام خانوادگی"></label>
            <label>اولویت<select class="co-input" name="priority"><option value="">همه اولویت‌ها</option>@foreach($priorities as $key=>$label)<option value="{{ $key }}" @selected(($filters['priority']??'')===$key)>{{ $label }}</option>@endforeach</select></label>
            <label>وضعیت اقدام<select class="co-input" name="status"><option value="">همه وضعیت‌ها</option>@foreach($statuses as $key=>$label)<option value="{{ $key }}" @selected(($filters['status']??'')===$key)>{{ $label }}</option>@endforeach</select></label>
            <label>وضعیت مطالعه<select class="co-input" name="read"><option value="">همه</option><option value="no" @selected(($filters['read']??'')==='no')>خوانده‌نشده</option><option value="yes" @selected(($filters['read']??'')==='yes')>خوانده شده</option></select></label>
            <label>از تاریخ<input class="co-input" type="date" name="from" value="{{ $filters['from']??'' }}"></label>
            <label>تا تاریخ<input class="co-input" type="date" name="until" value="{{ $filters['until']??'' }}"></label>
                </div>
            </details>
        </form>
        @if($letters->isEmpty())
            <div class="co-empty"><span aria-hidden="true">✉</span><h3>نامه‌ای در این فهرست نیست</h3><p>فیلترها را تغییر دهید یا نامه جدیدی ثبت کنید.</p><a class="co-button" href="{{ route('correspondence.create') }}">نوشتن نامه</a></div>
        @else
            <div class="co-table-wrap"><table class="co-table">
                <thead><tr><th>شماره / موضوع</th><th>فرستنده</th><th>تاریخ ارسال</th><th>اولویت</th><th>وضعیت اقدام</th><th>عملیات</th></tr></thead>
                <tbody>
                @foreach($letters as $letter)
                    @php
                        $mail = $letter->mailboxes->first();
                        $referral = in_array($box,['received','referred']) ? $letter->referrals->first(fn($r)=> (int) ($box==='received'?$r->to_user_id:$r->from_user_id)===(int)auth()->id()) : null;
                        $status = $letter->closed_at ? 'closed' : ($referral?->status ?? $mail?->status ?? 'sent');
                        $unread = $letter->sent_at && $mail && !$mail->read_at;
                        $url = route($letter->sent_at?'correspondence.show':'correspondence.edit',$letter);
                    @endphp
                    <tr @class(['co-unread'=>$unread])>
                        <td data-label="شماره / موضوع"><a class="co-letter-link" href="{{ $url }}">@if($unread)<span class="co-dot" title="خوانده‌نشده"></span>@endif{{ $letter->subject ?: 'بدون موضوع' }}</a><small class="co-number" dir="ltr">{{ $letter->number ?: 'پیش‌نویس' }}</small>@if($unread)<span class="co-unread-label">خوانده‌نشده</span>@elseif($letter->sent_at)<span class="co-sr-only">خوانده شده</span>@endif</td>
                        <td data-label="فرستنده">{{ $letter->sender->name }}</td>
                        <td data-label="تاریخ ارسال">{{ \App\Support\JalaliDate::dateTime($letter->sent_at) }}@if($referral?->due_at || $letter->due_at)<small>مهلت: {{ \App\Support\JalaliDate::dateTime($referral?->due_at ?? $letter->due_at) }}</small>@endif</td>
                        <td data-label="اولویت"><span class="co-pill co-{{ $letter->priority }}">{{ $priorities[$letter->priority] }}</span></td>
                        
                        <td data-label="وضعیت اقدام">{{ !$letter->sent_at?'پیش‌نویس':$statuses[$status] }}</td>
                        <td data-label="عملیات"><a class="co-button co-small" href="{{ $url }}">{{ $letter->sent_at?'مشاهده':'ادامه ویرایش' }}</a></td>
                    </tr>
                @endforeach
                </tbody>
            </table></div>
            <div class="co-pagination">{{ $letters->links() }}</div>
        @endif
    </section></div>
</div>
@endsection
