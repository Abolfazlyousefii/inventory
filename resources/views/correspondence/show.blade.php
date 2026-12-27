@extends('layouts.app')
@section('title','جزئیات نامه')
@include('correspondence.assets')
@push('styles')
    @include('correspondence.detail-styles')
@endpush
@section('content')
@php
    $priorities=\App\Models\Letter::PRIORITIES;
    $statuses=\App\Models\Letter::STATUSES;
    $isSender=(int)$letter->sender_id===(int)$actor->id;
    $open=!$letter->closed_at;
    $letterStatus=$letter->closed_at ? 'closed' : ($mailbox?->status ?? 'sent');
    $incoming=$letter->referrals->where('to_user_id',$actor->id)->whereIn('status',['pending','reviewing']);
    $fa = fn ($value) => strtr((string) $value, ['0'=>'۰','1'=>'۱','2'=>'۲','3'=>'۳','4'=>'۴','5'=>'۵','6'=>'۶','7'=>'۷','8'=>'۸','9'=>'۹']);
    $names=$letter->mailboxes->mapWithKeys(fn($m)=>[$m->user_id=>$m->user->name]);
    $parentLetter=$relatedLetters->firstWhere('id',$letter->related_letter_id);
    $children=$relatedLetters->where('related_letter_id',$letter->id);
    $legacyReplies=$letter->events->where('type','reply')->sortBy('id');
@endphp
<div class="co co-detail cw" dir="rtl">
    <header class="cw-top co-no-print">
        <a class="cw-back" href="{{ route('correspondence.index') }}">@include('correspondence.icon',['icon'=>'back']) مکاتبات اداری</a>
        <span class="cw-breadcrumb">/</span><span class="cw-kicker">{{ $letter->relation_type === 'reply' ? 'پاسخ نامه' : 'پرونده نامه' }}</span>
        <button class="co-button cw-print cw-top-print" type="button" data-co-print>@include('correspondence.icon',['icon'=>'print']) چاپ</button>
        @if($open && $letter->related_letter_id === null)
            <a class="co-button co-primary cw-top-primary" href="#co-discussion-body">@include('correspondence.icon',['icon'=>'referred']) پاسخ به همه</a>
        @endif
        @unless($isSender)
            <a class="co-button" data-co-reply-action href="{{ route('correspondence.create',['related'=>$letter->id,'type'=>'reply']) }}">@include('correspondence.icon',['icon'=>'referred']) نامهٔ پاسخ جداگانه</a>
        @endunless
    </header>
    <div class="cw-workspace">
        <article class="co-document cw-paper">
            <header class="cw-letter-head">
                <div class="cw-letter-overview">
                    <div class="cw-letter-tag">
                        <span class="cw-letter-icon">@include('correspondence.icon',['icon'=>'file'])</span>
                        <div class="cw-letter-ident">
                            <span class="cw-kicker">{{ $letter->relation_type === 'reply' ? 'پاسخ نامه' : ($letter->relation_type==='correction' ? 'اصلاحیه نامه' : 'نامه رسمی آریا گستر') }}</span>
                            <bdi class="cw-number">{{ $letter->number }}</bdi>
                        </div>
                    </div>
                    <div class="cw-tags">
                        <span class="co-pill co-{{ $letter->priority }}">{{ $priorities[$letter->priority] }}</span>
                        <span class="co-pill cw-letter-status cw-letter-status--{{ $letterStatus }}">
                            <span class="cw-status-dot" aria-hidden="true"></span>
                            {{ $letter->closed_at ? 'مختومه' : ($statuses[$letterStatus] ?? 'ارسال‌شده') }}
                        </span>
                    </div>
                </div>
                <div class="cw-letter-title-wrap">
                    <span class="cw-kicker cw-subject-label">موضوع نامه</span>
                    <h1>{{ $letter->subject }}</h1>
                </div>
                @if($parentLetter)
                    <a class="cw-parent-link co-no-print" href="{{ route('correspondence.show',$parentLetter) }}">@include('correspondence.icon',['icon'=>'referred'])<span><small>نامه مبنا · <bdi>{{ $parentLetter->number }}</bdi></small><strong>{{ $parentLetter->subject }}</strong></span>@include('correspondence.icon',['icon'=>'arrow'])</a>
                @endif
                <div class="cw-author"><span class="cw-avatar">@include('correspondence.icon',['icon'=>'person'])</span><div><span class="cw-kicker">فرستنده</span><strong>{{ $letter->sender->name }}</strong></div><time>{{ \App\Support\JalaliDate::dateTime($letter->sent_at) }}</time></div>
            </header>
<dl class="co-meta cw-meta-grid" aria-label="مشخصات نامه">
            <div class="cw-meta-card cw-meta-card--to">
                <dt><span class="cw-meta-icon">@include('correspondence.icon',['icon'=>'person'])</span><span>گیرندگان اصلی</span></dt>
                <dd>{{ $letter->recipients->where('kind','to')->pluck('user.name')->implode('، ') }}</dd>
            </div>
            <div class="cw-meta-card cw-meta-card--cc">
                <dt><span class="cw-meta-icon">@include('correspondence.icon',['icon'=>'copy'])</span><span>رونوشت</span></dt>
                <dd>{{ $letter->recipients->where('kind','cc')->pluck('user.name')->implode('، ') ?: '—' }}</dd>
            </div>
            <div class="cw-meta-card cw-meta-card--due">
                <dt><span class="cw-meta-icon">@include('correspondence.icon',['icon'=>'near'])</span><span>مهلت اقدام</span></dt>
                <dd>{{ \App\Support\JalaliDate::dateTime($letter->due_at) }}</dd>
            </div>
            <div class="cw-meta-card cw-meta-card--status">
                <dt><span class="cw-meta-icon">@include('correspondence.icon',['icon'=>'check'])</span><span>وضعیت نامه</span></dt>
                <dd>{{ $letter->closed_at?'مختومه در '.\App\Support\JalaliDate::dateTime($letter->closed_at):'در جریان' }}</dd>
            </div>
        </dl>
<div class="co-body-area cw-body-card">
            <div class="cw-body-heading">
                <span class="cw-body-icon">@include('correspondence.icon',['icon'=>'file'])</span>
                <div>
                    <h3 class="cw-kicker">متن نامه</h3>
                    <p class="cw-body-caption">محتوای رسمی این مکاتبه</p>
                </div>
            </div>
            <div class="co-letter-body">{{ $letter->body }}</div>
        </div>
        <section class="co-files cw-attachments-card"><h3>@include('correspondence.icon',['icon'=>'clip']) پیوست‌ها <span class="co-detail-count">{{ $fa($letter->attachments->whereNull('removed_at')->count()) }}</span></h3>
            @forelse($letter->attachments->whereNull('removed_at') as $file)
                <a class="co-file" href="{{ route('correspondence.download',[$letter,$file->id]) }}">@include('correspondence.icon',['icon'=>'download'])<strong>{{ $file->name }}</strong><small>{{ number_format($file->size/1024,1) }} KB</small><span>دریافت</span></a>
            @empty<p class="co-muted">پیوستی ندارد</p>@endforelse
        </section>
        </article>
        <aside class="cw-side co-no-print" aria-label="اقدامات نامه">
            <div class="cw-side-top">
                <div class="cw-side-heading">
                    <h2>اقدامات</h2>
                    <p class="cw-help">مدیریت و پیگیری این نامه</p>
                </div>
                <span class="cw-side-state {{ $open ? 'is-open' : 'is-closed' }}">
                    <span aria-hidden="true"></span>{{ $open ? 'در جریان' : 'مختومه' }}
                </span>
            </div>
            <div class="cw-tools co-actions">
            @if($letter->editableBy($actor))
                <a class="co-button cw-action-primary" href="{{ route('correspondence.edit',$letter) }}">
                    @include('correspondence.icon',['icon'=>'drafts'])
                    <span>ویرایش نامه</span>
                    <small>تا {{ \App\Support\JalaliDate::dateTime($letter->sent_at->copy()->addMinutes(15)) }}</small>
                </a>
            @elseif($isSender)
                <a class="co-button cw-action-primary" href="{{ route('correspondence.create',['related'=>$letter->id,'type'=>'correction']) }}">
                    @include('correspondence.icon',['icon'=>'file'])
                    <span>نامه تکمیلی / اصلاحیه</span>
                </a>
            @endif
            <form method="post" action="{{ route($mailbox?->archived_at?'correspondence.restore':'correspondence.archive',$letter) }}">@csrf<button class="co-button cw-action-archive" type="submit">@include('correspondence.icon',['icon'=>'archive']) {{ $mailbox?->archived_at?'خروج از بایگانی':'بایگانی شخصی' }}</button></form>
            @if($isSender && $open)<form method="post" action="{{ route('correspondence.close',$letter) }}" data-co-confirm="نامه مختومه شود؟ تمام سوابق حفظ خواهند شد.">@csrf<button class="co-button co-danger cw-action-danger" type="submit">@include('correspondence.icon',['icon'=>'check']) مختومه کردن</button></form>@endif
            </div>
            @if($canEditRecipients)
                <details class="cw-side-section" @if($errors->has('to') || $errors->has('to.*') || $errors->has('cc') || $errors->has('cc.*')) open @endif>
                    <summary>ویرایش گیرندگان و رونوشت</summary>
                    <form class="co-stack" method="post" action="{{ route('correspondence.recipients.update',$letter) }}" data-co-confirm="تغییر گیرندگان ذخیره شود؟ افراد حذف‌شده دسترسی به این مکاتبه را از دست می‌دهند.">
                        @csrf @method('PUT')
                        <input type="hidden" name="recipient_version" value="{{ $letter->recipientVersion() }}">
                        @include('correspondence.people-picker',['people'=>$recipientChoices,'name'=>'to','label'=>'گیرندگان اصلی','selected'=>old('to', old('recipient_version') ? [] : $letter->recipients->where('kind','to')->pluck('user_id')->all())])
                        @include('correspondence.people-picker',['people'=>$recipientChoices,'name'=>'cc','label'=>'رونوشت','selected'=>old('cc', old('recipient_version') ? [] : $letter->recipients->where('kind','cc')->pluck('user_id')->all())])
                        @error('to')<p role="alert">{{ $message }}</p>@enderror
                        @error('to.*')<p role="alert">{{ $message }}</p>@enderror
                        @error('cc')<p role="alert">{{ $message }}</p>@enderror
                        @error('cc.*')<p role="alert">{{ $message }}</p>@enderror
                        <button class="co-button co-primary" type="submit">ذخیره گیرندگان</button>
                    </form>
                </details>
            @endif
            @if($isSender && $letter->relationLoaded('readReceipts'))
                @include('correspondence.read-receipts',['letter'=>$letter,'expanded'=>true])
            @endif
            @if($open)
                @if(!$isSender)
                    <section class="cw-side-section"><div class="cw-section-title"><h3>وضعیت اقدام من</h3><span class="co-detail-state co-detail-state-{{ $mailbox?->status ?? 'pending' }}">{{ $statuses[$mailbox?->status ?? 'pending'] }}</span></div>
                        <form class="co-detail-status-form" method="post" action="{{ route('correspondence.status',$letter) }}">@csrf
                    <label class="cw-sr" for="co-personal-status">وضعیت فعلی</label>
                    <select id="co-personal-status" name="status" class="co-input">@foreach(['pending','reviewing','answered','completed'] as $key)<option value="{{ $key }}" @selected($mailbox?->status===$key)>{{ $statuses[$key] }}</option>@endforeach</select>
                    <button class="co-button co-primary" type="submit">@include('correspondence.icon',['icon'=>'check']) ثبت وضعیت</button>
                </form>
                        <p class="cw-help">مطالعه نامه به معنای انجام اقدام نیست.</p>
                    </section>
                @endif
                @if(!$isSender || $letter->referrals->where('to_user_id',$actor->id)->isNotEmpty())
                    <details class="cw-side-section cw-referral-form" @if($errors->has('targets') || $errors->has('targets.*') || $errors->has('note') || $errors->has('due_at') || $errors->has('parent_referral_id')) open @endif>
                        <summary>@include('correspondence.icon',['icon'=>'referred']) ارجاع نامه</summary>
                        <p class="cw-help">نامه را برای پیگیری به همکار ارجاع دهید.</p>
                        <form method="post" action="{{ route('correspondence.refer',$letter) }}" class="co-stack">@csrf
                    @include('correspondence.people-picker',['name'=>'targets','label'=>'ارجاع به','selected'=>old('targets',[])])
                    @if($incoming->isNotEmpty())<label>مرحله مبنا<select name="parent_referral_id" class="co-input">@foreach($incoming as $ref)<option value="{{ $ref->id }}">ارجاع #{{ $ref->id }} از {{ $ref->fromUser->name }}</option>@endforeach</select></label>@endif
                    <label>توضیحات<textarea class="co-input" name="note" required maxlength="10000" rows="3">{{ old('note') }}</textarea></label><label>مهلت ارجاع <input type="datetime-local" class="co-input" name="due_at" value="{{ old('due_at') }}"></label><button class="co-button co-primary" type="submit">ثبت ارجاع</button>
                        </form>
                    </details>
                @endif
            @endif
        </aside>
    </div>
    <section class="cw-thread co-no-print" id="co-replies" aria-label="پاسخ‌ها و نامه‌های مرتبط">
        <header class="cw-thread-head"><h2>پاسخ‌ها و نامه‌های مرتبط</h2></header>
        @if($children->isEmpty() && $legacyReplies->isEmpty())
            <p class="cw-thread-empty">هنوز پاسخ یا نامه مرتبط قابل مشاهده‌ای ثبت نشده است.</p>
        @endif
        @if($legacyReplies->isNotEmpty())
            <div class="cw-legacy" id="co-legacy-replies"><h3>گفت‌وگوی مشترک</h3>
                @foreach($legacyReplies as $reply)
                    <div @class(['cw-legacy-row', 'is-mine' => (int) $reply->user_id === (int) $actor->id])>
                        <div class="cw-legacy-meta">
                            <span class="cw-message-avatar">@include('correspondence.icon',['icon'=>'person'])</span>
                            <div class="cw-message-author">
                                <strong>{{ $reply->user->name }}</strong>
                                <small>پاسخ در گفت‌وگوی مشترک</small>
                            </div>
                            <time>{{ \App\Support\JalaliDate::dateTime($reply->created_at) }}</time>
                        </div>
                        <p class="co-pre">{{ $reply->data['body'] ?? '' }}</p>
                    </div>
                @endforeach
            </div>
        @endif
        @if($open && $letter->related_letter_id === null)
            <form class="cw-reply-composer" method="post" action="{{ route('correspondence.discussion.store', $letter) }}" data-co-discussion-composer>
                @csrf
                <header class="cw-reply-composer-head">
                    <span class="cw-reply-composer-icon">@include('correspondence.icon',['icon'=>'send'])</span>
                    <div>
                        <h3>پاسخ در گفت‌وگوی مشترک</h3>
                        <p>پیام شما برای فرستنده، گیرندگان و افراد رونوشت نمایش داده می‌شود.</p>
                    </div>
                    <span class="cw-reply-composer-badge">پاسخ مشترک</span>
                </header>
                <div class="cw-reply-field">
                    <label for="co-discussion-body">متن پاسخ</label>
                    <textarea id="co-discussion-body" class="co-input" name="discussion_body" rows="4" maxlength="50000" required data-co-discussion-body aria-describedby="co-discussion-help">{{ old('discussion_body') }}</textarea>
                    <div class="cw-reply-tools">
                        @include('correspondence.emoji-picker', ['panelId' => 'co-discussion-emoji-panel', 'emojiLabel' => 'پاسخ مشترک'])
                        <small id="co-discussion-help">حداکثر ۵۰٬۰۰۰ نویسه · متن پاسخ پس از ارسال در سوابق نامه حفظ می‌شود.</small>
                    </div>
                    @error('discussion_body')<p class="cw-reply-error" role="alert">{{ $message }}</p>@enderror
                </div>
                <footer class="cw-reply-composer-foot">
                    <span class="cw-reply-footnote">@include('correspondence.icon',['icon'=>'info']) پاسخ برای همه اعضای مجاز این مکاتبه قابل مشاهده است.</span>
                    <button class="co-button co-primary" type="submit">@include('correspondence.icon',['icon'=>'send']) ارسال پاسخ</button>
                </footer>
            </form>
        @endif
        <div class="cw-thread-list">
            @foreach($children as $child)
                @php($childUnread = $relatedUnreadIds->has($child->id))
                <a @class(['cw-thread-row','is-unread'=>$childUnread]) href="{{ route('correspondence.show',$child) }}" @if($child->relation_type==='reply') data-co-linked-reply="{{ $child->id }}" @endif>
                    <span class="cw-thread-icon">@include('correspondence.icon',['icon'=>$child->relation_type==='reply'?'referred':'file'])</span>
                    <span class="cw-thread-main"><span class="cw-thread-meta"><span class="cw-thread-type">{{ $child->relation_type==='reply'?'پاسخ':'اصلاحیه' }}</span>@if($childUnread)<span class="co-unread-label"><span class="co-dot"></span>نیازمند مشاهده</span>@endif <bdi>{{ $child->number }}</bdi></span><strong>{{ $child->subject }}</strong><small>از {{ $child->sender->name }} · به {{ $child->recipients->where('kind','to')->pluck('user.name')->implode('، ') }}@if($child->recipients->where('kind','cc')->isNotEmpty()) · رونوشت: {{ $child->recipients->where('kind','cc')->pluck('user.name')->implode('، ') }}@endif</small></span>
                    <span class="cw-thread-end"><time>{{ \App\Support\JalaliDate::dateTime($child->sent_at) }}</time>@include('correspondence.icon',['icon'=>'arrow'])</span>
                </a>
            @endforeach
        </div>
    </section>
    <section class="cw-tracking co-no-print" aria-label="پیگیری نامه" data-cw-tabs data-default="{{ ($incoming->isNotEmpty() || $errors->has('result') || $letter->referrals->contains(fn($ref)=> (int)$ref->from_user_id===(int)$actor->id && $ref->status==='answered')) ? 'referrals' : 'events' }}">
        <header class="cw-tracking-head"><div><h2>پیگیری نامه</h2><p class="cw-help">گردش کار و سوابق این پرونده</p></div></header>
        <div class="cw-tabbar cw-track-tabs" data-cw-tablist aria-label="سوابق نامه">
            <button type="button" data-cw-tab="events">@include('correspondence.icon',['icon'=>'near']) تاریخچه مکاتبه <span>{{ $fa($letter->events->count()) }}</span></button>
            <button type="button" data-cw-tab="people">@include('correspondence.icon',['icon'=>'person']) مطالعه و اقدام <span>{{ $fa($letter->mailboxes->count()) }}</span></button>
            <button type="button" data-cw-tab="referrals">@include('correspondence.icon',['icon'=>'referred']) ارجاع‌ها <span>{{ $fa($letter->referrals->count()) }}</span></button>
            <button type="button" data-cw-tab="versions">@include('correspondence.icon',['icon'=>'drafts']) نسخه‌ها <span>{{ $fa($letter->versions->count()) }}</span></button>
        </div>
        <div class="cw-track-content">
            <section id="cw-events" data-cw-panel="events"><h3 class="cw-fallback-title">تاریخچه مکاتبه</h3><ol class="co-timeline">
        @foreach($letter->events->sortBy('id') as $event)
            <li><div class="co-timeline-dot"></div><div><strong>{{ \App\Models\Letter::EVENTS[$event->type] ?? $event->type }}</strong><small>{{ $event->user->name }} · {{ \App\Support\JalaliDate::dateTime($event->created_at) }}</small>
                @if(isset($event->data['version']))<p>نسخه {{ $event->data['version'] }}</p>@endif
                @if(isset($event->data['target_id']))<p>گیرنده: {{ $names[$event->data['target_id']] ?? '—' }}</p>@endif
                @if(isset($event->data['referral_id']))<p><a href="#referral-{{ $event->data['referral_id'] }}">ارجاع #{{ $event->data['referral_id'] }}</a></p>@endif
                @if(isset($event->data['status']))<p>{{ $statuses[$event->data['status']] ?? '' }}</p>@endif
                @if($event->type==='reply')<p><a href="#co-legacy-replies">مشاهده پاسخ متنی پیشین</a></p>@endif
                @foreach($event->type==='reply'?['note','result']:['body','note','result'] as $field)@if(!empty($event->data[$field]))<p class="co-pre">{{ $event->data[$field] }}</p>@endif @endforeach
                @if(isset($event->data['related_letter_id']) && ($linked=$relatedLetters->firstWhere('id',$event->data['related_letter_id'])))<p><a href="{{ route('correspondence.show',$linked) }}">{{ $linked->number }}</a></p>@endif
            </div></li>
        @endforeach
    </ol></section>
            <section id="cw-people" data-cw-panel="people"><h3 class="cw-fallback-title">وضعیت مطالعه و اقدام افراد</h3><div class="co-table-wrap"><table class="co-table"><thead><tr><th>شخص</th><th>زمان مطالعه</th><th>وضعیت اقدام</th></tr></thead><tbody>@foreach($letter->mailboxes as $box)<tr><td data-label="شخص">{{ $box->user->name }}</td><td data-label="زمان مطالعه"><span @class(['co-detail-read', 'is-read'=>(bool)$box->read_at])>@include('correspondence.icon',['icon'=>$box->read_at?'check-double':'near']) {{ $box->read_at?\App\Support\JalaliDate::dateTime($box->read_at):'خوانده‌نشده' }}</span></td><td data-label="وضعیت اقدام"><span class="co-detail-state co-detail-state-{{ $box->status }}">{{ $statuses[$box->status] }}</span></td></tr>@endforeach</tbody></table></div></section>
            <section id="cw-referrals" data-cw-panel="referrals"><h3 class="cw-fallback-title">گردش ارجاع‌ها</h3>@forelse($letter->referrals->sortBy('id') as $ref)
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
</section>
            <section id="cw-versions" data-cw-panel="versions"><h3 class="cw-fallback-title">تاریخچه نسخه‌ها</h3><p class="co-muted">هر نسخه همراه با زمان، ویرایش‌کننده و پیوست‌های همان نسخه محفوظ است.</p>
        @foreach($letter->versions->sortByDesc('version') as $version)
            <details class="co-version"><summary>نسخه {{ $version->version }} · {{ $version->user->name }} · {{ \App\Support\JalaliDate::dateTime($version->created_at) }}</summary><div class="co-version-content"><strong>{{ $version->snapshot['subject'] }}</strong><p>اولویت: {{ $priorities[$version->snapshot['priority']] }} · مهلت: {{ \App\Support\JalaliDate::dateTime($version->snapshot['due_at'] ?? null) }}</p><p class="co-pre">{{ $version->snapshot['body'] }}</p>@foreach($version->snapshot['attachments'] ?? [] as $file)<a class="co-file" href="{{ route('correspondence.download',[$letter,$file['id']]) }}">{{ $file['name'] }} · دریافت</a>@endforeach</div></details>
        @endforeach
</section>
        </div>
    </section>
</div>
@endsection
@push('scripts')
<script>
(() => {
    const init = () => {
        document.querySelectorAll('.cw [data-cw-tabs]').forEach(group => {
            const list = group.querySelector('[data-cw-tablist]');
            const tabs = [...list.querySelectorAll('[data-cw-tab]')];
            const panels = [...group.querySelectorAll('[data-cw-panel]')];
            const activate = (key, focus = false) => {
                const selected = tabs.find(tab => tab.dataset.cwTab === key) || tabs[0];
                tabs.forEach(tab => {const active = tab === selected; tab.setAttribute('aria-selected', String(active)); tab.tabIndex = active ? 0 : -1;});
                panels.forEach(panel => { panel.hidden = panel.dataset.cwPanel !== selected.dataset.cwTab; });
                if (focus) selected.focus();
            };
            list.setAttribute('role','tablist');
            tabs.forEach(tab => {
                const panel = panels.find(p => p.dataset.cwPanel === tab.dataset.cwTab);
                tab.id = panel.id + '-tab'; tab.setAttribute('role','tab'); tab.setAttribute('aria-controls',panel.id);
                panel.setAttribute('role','tabpanel'); panel.setAttribute('aria-labelledby',tab.id);
                tab.addEventListener('click', () => activate(tab.dataset.cwTab));
                tab.addEventListener('keydown', event => {
                    const index = tabs.indexOf(tab); let next;
                    if (event.key === 'ArrowLeft') next = (index + 1) % tabs.length;
                    else if (event.key === 'ArrowRight') next = (index + tabs.length - 1) % tabs.length;
                    else if (event.key === 'Home') next = 0;
                    else if (event.key === 'End') next = tabs.length - 1;
                    else return;
                    event.preventDefault(); activate(tabs[next].dataset.cwTab,true);
                });
            });
            group.classList.add('cw-enhanced'); activate(group.dataset.default);
            const reveal = (hash = location.hash) => {
                const target = document.getElementById(hash.slice(1));
                if (!target || !group.contains(target)) return;
                const panel = target.closest('[data-cw-panel]');
                if (!panel) return;
                activate(panel.dataset.cwPanel);
                target.scrollIntoView({block:'start'});
            };
            window.addEventListener('hashchange', () => reveal());
            group.addEventListener('click', event => {
                const link = event.target.closest('a[href^="#referral-"]');
                if (link) reveal(link.hash);
            });
            reveal();
        });
    };
    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded',init,{once:true}); else init();
})();
</script>
@endpush
