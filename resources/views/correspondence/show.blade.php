@extends('layouts.app')
@section('title','جزئیات نامه')
@include('correspondence.assets')
@section('content')
@php
    $priorities=\App\Models\Letter::PRIORITIES;
    $statuses=\App\Models\Letter::STATUSES;
    $isSender=(int)$letter->sender_id===(int)$actor->id;
    $open=!$letter->closed_at;
    $incoming=$letter->referrals->where('to_user_id',$actor->id)->whereIn('status',['pending','reviewing']);
    $names=$letter->mailboxes->mapWithKeys(fn($m)=>[$m->user_id=>$m->user->name]);
@endphp
<div class="co co-detail" dir="rtl">
    <header class="co-heading co-no-print"><div><span class="co-eyebrow">دبیرخانه / پرونده نامه</span><h1>جزئیات نامه</h1></div><div class="co-actions"><a class="co-button" href="{{ route('correspondence.index') }}">@include('correspondence.icon',['icon'=>'back']) بازگشت به صندوق</a><button class="co-button" type="button" data-co-print>@include('correspondence.icon',['icon'=>'print']) چاپ نامه</button></div></header>
    <div class="co-detail-grid">
    <article class="co-panel co-document">
        <div class="co-document-top"><div><span class="co-eyebrow">نامه رسمی آریا گستر</span><h2>{{ $letter->subject }}</h2><span class="co-number" dir="ltr">{{ $letter->number }}</span></div><div class="co-actions"><span class="co-pill co-{{ $letter->priority }}">{{ $priorities[$letter->priority] }}</span><span class="co-pill">{{ $letter->closed_at?'مختومه':($statuses[$mailbox?->status ?? 'sent']) }}</span></div></div>
        <dl class="co-meta">
            <div><dt>فرستنده</dt><dd>{{ $letter->sender->name }}</dd></div>
            <div><dt>تاریخ و ساعت ارسال</dt><dd>{{ \App\Support\JalaliDate::dateTime($letter->sent_at) }}</dd></div>
            <div><dt>گیرندگان اصلی</dt><dd>{{ $letter->recipients->where('kind','to')->pluck('user.name')->implode('، ') }}</dd></div>
            <div><dt>رونوشت</dt><dd>{{ $letter->recipients->where('kind','cc')->pluck('user.name')->implode('، ') ?: '—' }}</dd></div>
            <div><dt>مهلت اقدام</dt><dd>{{ \App\Support\JalaliDate::dateTime($letter->due_at) }}</dd></div>
            <div><dt>وضعیت نامه</dt><dd>{{ $letter->closed_at?'مختومه در '.\App\Support\JalaliDate::dateTime($letter->closed_at):'در جریان' }}</dd></div>
        </dl>
        @if($isSender && $letter->relationLoaded('readReceipts'))
            @include('correspondence.read-receipts',['letter'=>$letter,'expanded'=>true])
        @endif
        <div class="co-body-area"><h3>متن نامه</h3><div class="co-letter-body">{{ $letter->body }}</div></div>
        <section class="co-files"><h3>@include('correspondence.icon',['icon'=>'clip']) پیوست‌ها <span class="co-muted">{{ $letter->attachments->whereNull('removed_at')->count() }}</span></h3>
            @forelse($letter->attachments->whereNull('removed_at') as $file)
                <a class="co-file" href="{{ route('correspondence.download',[$letter,$file->id]) }}">@include('correspondence.icon',['icon'=>'download'])<strong>{{ $file->name }}</strong><small>{{ number_format($file->size/1024,1) }} KB</small><span>دریافت</span></a>
            @empty<p class="co-muted">پیوستی ثبت نشده است.</p>@endforelse
        </section>
        <div class="co-actions co-document-actions co-no-print">
            @if($letter->editableBy($actor))<a class="co-button" href="{{ route('correspondence.edit',$letter) }}">ویرایش (تا {{ \App\Support\JalaliDate::dateTime($letter->sent_at->copy()->addMinutes(15)) }})</a>@elseif($isSender)<a class="co-button" href="{{ route('correspondence.create',['related'=>$letter->id,'type'=>'correction']) }}">نامه تکمیلی / اصلاحیه</a>@endif
            <a class="co-button co-primary" href="{{ route('correspondence.create',['related'=>$letter->id,'type'=>'reply']) }}">@include('correspondence.icon',['icon'=>'send']) پاسخ رسمی جدید</a>
            <form method="post" action="{{ route($mailbox?->archived_at?'correspondence.restore':'correspondence.archive',$letter) }}">@csrf<button class="co-button" type="submit">{{ $mailbox?->archived_at?'خروج از بایگانی':'بایگانی شخصی' }}</button></form>
            @if($isSender && $open)<form method="post" action="{{ route('correspondence.close',$letter) }}" data-co-confirm="نامه مختومه شود؟ تمام سوابق حفظ خواهند شد.">@csrf<button class="co-button co-danger" type="submit">مختومه کردن</button></form>@endif
        </div>
    </article>
    @if($open)
        <aside class="co-detail-aside co-no-print"><div class="co-aside-title"><h2>اقدامات نامه</h2><p>پاسخ، ارجاع و پیگیری</p></div>
        <div class="co-action-grid co-no-print">
            <details class="co-panel co-fold" @if($errors->has('body')) open @endif><summary>@include('correspondence.icon',['icon'=>'mail']) پاسخ متنی</summary><div class="co-fold-body"><form method="post" action="{{ route('correspondence.reply',$letter) }}" class="co-stack">@csrf<label>متن پاسخ<textarea class="co-input" name="body" required maxlength="50000" rows="5" placeholder="متن پاسخ…"></textarea></label><button class="co-button co-primary" type="submit">ثبت پاسخ</button></form></div></details>
            @if(!$isSender || $letter->referrals->where('to_user_id',$actor->id)->isNotEmpty())
                <details class="co-panel co-fold" @if($errors->any()) open @endif><summary>@include('correspondence.icon',['icon'=>'referred']) ارجاع نامه</summary><div class="co-fold-body"><form method="post" action="{{ route('correspondence.refer',$letter) }}" class="co-stack">@csrf
                    @include('correspondence.people-picker',['name'=>'targets','label'=>'ارجاع به','selected'=>old('targets',[])])
                    @if($incoming->isNotEmpty())<label>مرحله مبنا<select name="parent_referral_id" class="co-input">@foreach($incoming as $ref)<option value="{{ $ref->id }}">ارجاع #{{ $ref->id }} از {{ $ref->fromUser->name }}</option>@endforeach</select></label>@endif
                    <label>توضیحات<textarea class="co-input" name="note" required maxlength="10000" rows="3">{{ old('note') }}</textarea></label><label>مهلت ارجاع <input type="datetime-local" class="co-input" name="due_at"></label><button class="co-button co-primary" type="submit">ثبت ارجاع</button>
                </form></div></details>
            @endif
        </div>
        @if(!$isSender)<section class="co-panel co-no-print"><h2>وضعیت اقدام من</h2><p class="co-muted">مطالعه نامه به معنای انجام اقدام نیست.</p><form class="co-actions" method="post" action="{{ route('correspondence.status',$letter) }}">@csrf<label class="co-grow">وضعیت<select name="status" class="co-input">@foreach(['pending','reviewing','answered','completed'] as $key)<option value="{{ $key }}" @selected($mailbox?->status===$key)>{{ $statuses[$key] }}</option>@endforeach</select></label><button class="co-button co-primary" type="submit">ثبت وضعیت</button></form></section>@endif
        </aside>
    @endif
    </div>
    <section class="co-history co-no-print" aria-label="سوابق نامه"><div class="co-aside-title"><h2>سوابق و پیگیری</h2><p>گردش نامه، نسخه‌ها و تاریخچه اقدامات</p></div>
    <details class="co-panel co-fold" @if($incoming->isNotEmpty() || $errors->any() || $letter->referrals->contains(fn($ref)=> (int)$ref->from_user_id===(int)$actor->id && $ref->status==='answered')) open @endif><summary>گردش ارجاع‌ها <span class="co-muted">{{ $letter->referrals->count() }} ارجاع</span></summary><div class="co-fold-body">
        @forelse($letter->referrals->sortBy('id') as $ref)
            <div class="co-referral" id="referral-{{ $ref->id }}"><div class="co-section-heading"><strong>#{{ $ref->id }} · {{ $ref->fromUser->name }} ← {{ $ref->toUser->name }}</strong><span class="co-pill">{{ $statuses[$ref->status] }}</span></div>
                <small class="co-muted">{{ \App\Support\JalaliDate::dateTime($ref->created_at) }} · مهلت: {{ \App\Support\JalaliDate::dateTime($ref->due_at) }} @if($ref->parent_referral_id) · <a href="#referral-{{ $ref->parent_referral_id }}">زیرمجموعه ارجاع #{{ $ref->parent_referral_id }}</a>@endif</small>
                <p class="co-pre">{{ $ref->note }}</p>@if($ref->result)<div class="co-notice"><strong>نتیجه:</strong> <span class="co-pre">{{ $ref->result }}</span></div>@endif
                @if($open && (int)$ref->to_user_id===(int)$actor->id && in_array($ref->status,['pending','reviewing']))
                    <div class="co-stack co-no-print">
                        @if($ref->status==='pending')<form method="post" action="{{ route('correspondence.referral-status',[$letter,$ref->id]) }}">@csrf<input type="hidden" name="status" value="reviewing"><button class="co-button co-small" type="submit">شروع بررسی</button></form>@endif
                        <form method="post" class="co-stack" action="{{ route('correspondence.referral-status',[$letter,$ref->id]) }}">@csrf<input type="hidden" name="status" value="answered"><label>نتیجه اقدام<textarea class="co-input" name="result" rows="3" required maxlength="10000"></textarea></label><button class="co-button co-primary" type="submit">ارسال نتیجه به ارجاع‌دهنده</button></form>
                    </div>
                @elseif($open && (int)$ref->from_user_id===(int)$actor->id && $ref->status==='answered')
                    <form method="post" class="co-no-print" action="{{ route('correspondence.referral-status',[$letter,$ref->id]) }}">@csrf<input type="hidden" name="status" value="completed"><button class="co-button co-primary" type="submit">تأیید نتیجه و تکمیل ارجاع</button></form>
                @endif
            </div>
        @empty<p class="co-muted">هنوز ارجاعی ثبت نشده است.</p>@endforelse
    </div></details>
    <details class="co-panel co-fold"><summary>وضعیت فعلی مطالعه و اقدام افراد</summary><div class="co-fold-body"><div class="co-table-wrap"><table class="co-table"><thead><tr><th>شخص</th><th>زمان مطالعه</th><th>وضعیت اقدام</th></tr></thead><tbody>@foreach($letter->mailboxes as $box)<tr><td data-label="شخص">{{ $box->user->name }}</td><td data-label="زمان مطالعه">{{ $box->read_at?\App\Support\JalaliDate::dateTime($box->read_at):'خوانده‌نشده' }}</td><td data-label="وضعیت اقدام">{{ $statuses[$box->status] }}</td></tr>@endforeach</tbody></table></div></div></details>
    <details class="co-panel co-fold"><summary>نامه‌های مرتبط <span class="co-muted">{{ $relatedLetters->count() }}</span></summary><div class="co-fold-body">@forelse($relatedLetters as $related)<a class="co-file" href="{{ route('correspondence.show',$related) }}"><span dir="ltr">{{ $related->number }}</span><strong>{{ $related->subject }}</strong></a>@empty<p class="co-muted">نامه مرتبط قابل مشاهده‌ای وجود ندارد.</p>@endforelse</div></details>
    <details class="co-panel co-fold"><summary>تاریخچه نسخه‌ها <span class="co-muted">{{ $letter->versions->count() }}</span></summary><div class="co-fold-body"><p class="co-muted">هر نسخه همراه با زمان، ویرایش‌کننده و پیوست‌های همان نسخه محفوظ است.</p>
        @foreach($letter->versions->sortByDesc('version') as $version)
            <details class="co-version"><summary>نسخه {{ $version->version }} · {{ $version->user->name }} · {{ \App\Support\JalaliDate::dateTime($version->created_at) }}</summary><div class="co-version-content"><strong>{{ $version->snapshot['subject'] }}</strong><p>اولویت: {{ $priorities[$version->snapshot['priority']] }} · مهلت: {{ \App\Support\JalaliDate::dateTime($version->snapshot['due_at'] ?? null) }}</p><p class="co-pre">{{ $version->snapshot['body'] }}</p>@foreach($version->snapshot['attachments'] ?? [] as $file)<a class="co-file" href="{{ route('correspondence.download',[$letter,$file['id']]) }}">{{ $file['name'] }} · دریافت</a>@endforeach</div></details>
        @endforeach
    </div></details>
    <details class="co-panel co-fold"><summary>تاریخچه مکاتبه <span class="co-muted">{{ $letter->events->count() }}</span></summary><div class="co-fold-body"><ol class="co-timeline">
        @foreach($letter->events->sortBy('id') as $event)
            <li><div class="co-timeline-dot"></div><div><strong>{{ \App\Models\Letter::EVENTS[$event->type] ?? $event->type }}</strong><small>{{ $event->user->name }} · {{ \App\Support\JalaliDate::dateTime($event->created_at) }}</small>
                @if(isset($event->data['version']))<p>نسخه {{ $event->data['version'] }}</p>@endif
                @if(isset($event->data['target_id']))<p>گیرنده: {{ $names[$event->data['target_id']] ?? '—' }}</p>@endif
                @if(isset($event->data['referral_id']))<p><a href="#referral-{{ $event->data['referral_id'] }}">ارجاع #{{ $event->data['referral_id'] }}</a></p>@endif
                @if(isset($event->data['status']))<p>{{ $statuses[$event->data['status']] ?? '' }}</p>@endif
                @foreach(['body','note','result'] as $field)@if(!empty($event->data[$field]))<p class="co-pre">{{ $event->data[$field] }}</p>@endif @endforeach
                @if(isset($event->data['related_letter_id']) && ($linked=$relatedLetters->firstWhere('id',$event->data['related_letter_id'])))<p><a href="{{ route('correspondence.show',$linked) }}">{{ $linked->number }}</a></p>@endif
            </div></li>
        @endforeach
    </ol></div></details>
    </section>
</div>
@endsection
