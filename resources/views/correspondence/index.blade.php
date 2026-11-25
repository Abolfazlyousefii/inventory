@extends('layouts.app')
@section('title','مکاتبات اداری')
@include('correspondence.assets')
@section('content')
@php
    $boxes = \App\Http\Controllers\CorrespondenceController::BOXES;
    $priorities = \App\Models\Letter::PRIORITIES;
    $statuses = \App\Models\Letter::STATUSES;
@endphp
<div class="co" dir="rtl">
    <header class="co-heading">
        <div><span class="co-eyebrow">دبیرخانه سازمانی · آریا گستر</span><h1>مکاتبات اداری</h1><p>ارسال، پیگیری و مدیریت نامه‌های رسمی در یک فضای امن.</p></div>
        <a class="co-button co-primary" href="{{ route('correspondence.create') }}"><span aria-hidden="true">＋</span> نامه جدید</a>
    </header>
    <div class="co-stats">
        @foreach([
            ['unread','خوانده‌نشده','نامه‌های نیازمند مطالعه',['box'=>'search','read'=>'no']],
            ['urgent','نامه‌های فوری','اولویت بالای مکاتبات',['box'=>'search','priority'=>'urgent']],
            ['pending','ارجاع‌های در انتظار اقدام','پیگیری وظایف ارجاع‌شده',['box'=>'received','status'=>'pending']],
            ['near','مهلت اقدام نزدیک','در ۲۴ ساعت آینده',['box'=>'search','near'=>1]],
        ] as [$key,$label,$hint,$params])
            <a class="co-stat co-stat-{{ $key }}" href="{{ route('correspondence.index',$params) }}"><span>{{ $label }}</span><strong>{{ number_format($counts[$key]) }}</strong><small>{{ $hint }}</small></a>
        @endforeach
    </div>
    <nav class="co-tabs" aria-label="صندوق‌های مکاتبات">
        @foreach($boxes as $key=>$label)
            <a href="{{ route('correspondence.index',['box'=>$key]) }}" @class(['is-active'=>$box===$key]) @if($box===$key) aria-current="page" @endif>{{ $label }}</a>
        @endforeach
    </nav>
    <section class="co-panel">
        <div class="co-section-heading"><div><h2>{{ $boxes[$box] }}</h2><p>{{ number_format($letters->total()) }} نامه</p></div></div>
        <form method="get" action="{{ route('correspondence.index') }}" class="co-filters">
            <input type="hidden" name="box" value="{{ $box }}">
            @if(!empty($filters['near']))<input type="hidden" name="near" value="1">@endif
            <label>شماره نامه<input class="co-input" name="number" maxlength="40" value="{{ $filters['number'] ?? '' }}" placeholder="1405-M-…" dir="ltr"></label>
            <label>موضوع<input class="co-input" type="search" name="subject" maxlength="255" value="{{ $filters['subject'] ?? '' }}" placeholder="جست‌وجوی موضوع"></label>
            <label>نام فرستنده<input class="co-input" name="sender" maxlength="255" value="{{ $filters['sender'] ?? '' }}" placeholder="نام و نام خانوادگی"></label>
            <label>اولویت<select class="co-input" name="priority"><option value="">همه اولویت‌ها</option>@foreach($priorities as $key=>$label)<option value="{{ $key }}" @selected(($filters['priority']??'')===$key)>{{ $label }}</option>@endforeach</select></label>
            <label>وضعیت اقدام<select class="co-input" name="status"><option value="">همه وضعیت‌ها</option>@foreach($statuses as $key=>$label)<option value="{{ $key }}" @selected(($filters['status']??'')===$key)>{{ $label }}</option>@endforeach</select></label>
            <label>وضعیت مطالعه<select class="co-input" name="read"><option value="">همه</option><option value="no" @selected(($filters['read']??'')==='no')>خوانده‌نشده</option><option value="yes" @selected(($filters['read']??'')==='yes')>خوانده شده</option></select></label>
            <label>از تاریخ (میلادی)<input class="co-input" type="date" name="from" value="{{ $filters['from']??'' }}"></label>
            <label>تا تاریخ (میلادی)<input class="co-input" type="date" name="until" value="{{ $filters['until']??'' }}"></label>
            <div class="co-actions"><button class="co-button co-primary" type="submit">جست‌وجو</button><a class="co-button" href="{{ route('correspondence.index',['box'=>$box]) }}">پاک کردن</a></div>
        </form>
        @if($letters->isEmpty())
            <div class="co-empty"><span aria-hidden="true">✉</span><h3>نامه‌ای در این فهرست نیست</h3><p>فیلترها را تغییر دهید یا نامه جدیدی ثبت کنید.</p><a class="co-button" href="{{ route('correspondence.create') }}">نوشتن نامه</a></div>
        @else
            <div class="co-table-wrap"><table class="co-table">
                <thead><tr><th>شماره / موضوع</th><th>فرستنده</th><th>تاریخ ارسال</th><th>اولویت</th><th>مطالعه</th><th>وضعیت اقدام</th><th>عملیات</th></tr></thead>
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
                        <td data-label="شماره / موضوع"><a class="co-letter-link" href="{{ $url }}">@if($unread)<span class="co-dot" title="خوانده‌نشده"></span>@endif{{ $letter->subject ?: 'بدون موضوع' }}</a><small class="co-number" dir="ltr">{{ $letter->number ?: 'پیش‌نویس' }}</small></td>
                        <td data-label="فرستنده">{{ $letter->sender->name }}</td>
                        <td data-label="تاریخ ارسال">{{ \App\Support\JalaliDate::dateTime($letter->sent_at) }}@if($referral?->due_at || $letter->due_at)<small>مهلت: {{ \App\Support\JalaliDate::dateTime($referral?->due_at ?? $letter->due_at) }}</small>@endif</td>
                        <td data-label="اولویت"><span class="co-pill co-{{ $letter->priority }}">{{ $priorities[$letter->priority] }}</span></td>
                        <td data-label="مطالعه">{{ !$letter->sent_at?'—':($unread?'خوانده‌نشده':'خوانده شده') }}</td>
                        <td data-label="وضعیت اقدام">{{ !$letter->sent_at?'پیش‌نویس':$statuses[$status] }}</td>
                        <td data-label="عملیات"><a class="co-button co-small" href="{{ $url }}">{{ $letter->sent_at?'مشاهده':'ادامه ویرایش' }}</a></td>
                    </tr>
                @endforeach
                </tbody>
            </table></div>
            <div class="co-pagination">{{ $letters->links() }}</div>
        @endif
    </section>
</div>
@endsection
