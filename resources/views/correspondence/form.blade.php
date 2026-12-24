@extends('layouts.app')
@section('title',$letter->sent_at?'ویرایش نامه رسمی':($letter->exists?'ویرایش پیش‌نویس':($related && $relationType==='reply'?'پاسخ به نامه':'نامه جدید')))
@include('correspondence.assets')
@section('content')
@php
    $isReply = $related && $relationType==='reply';
    $defaultSubject = !$letter->exists && $isReply
        ? \Illuminate\Support\Str::limit(\Illuminate\Support\Str::startsWith($related->subject,'پاسخ:') ? $related->subject : 'پاسخ: '.$related->subject,255,'')
        : $letter->subject;
    $replyBlocked = $isReply && !$letter->sent_at && !$relatedSenderCanReceiveReply;
    $replyToSelf = $isReply && (int) $related->sender_id === (int) auth()->id();
    $selectedPriority = old('priority', $letter->priority);
    $priorityUnavailable = !array_key_exists((string) $selectedPriority, $availablePriorities);
    if ($priorityUnavailable) {
        $selectedPriority = '';
    }
@endphp
<div @class(['co','co-compose-page','co-reply-compose'=>$isReply && !$letter->sent_at]) dir="rtl">
    <header class="co-compose-hero">
        <div class="co-compose-hero-main">
            <span class="co-compose-hero-icon">@include('correspondence.icon',['icon'=>'office-mail'])</span>
            <div class="co-compose-hero-copy">
                <span class="co-eyebrow">دبیرخانه سازمانی</span>
                <h1>{{ $letter->sent_at?'ویرایش نامه رسمی':($letter->exists?'ویرایش پیش‌نویس':($isReply?'پاسخ به نامه':'نامه جدید')) }}</h1>
                <p>{{ $isReply ? 'پاسخ رسمی به مکاتبه ثبت‌شده' : 'اطلاعات مکاتبه را تکمیل و برای گیرندگان مجاز ارسال کنید.' }}</p>
            </div>
            <span class="co-compose-state"><span></span>{{ $letter->sent_at ? 'نسخه رسمی' : ($letter->exists ? 'پیش‌نویس' : 'آماده ثبت') }}</span>
        </div>
        <a class="co-button co-compose-back" href="{{ $letter->sent_at?route('correspondence.show',$letter):($related?route('correspondence.show',$related):route('correspondence.index',['box'=>$letter->exists?'drafts':'inbox'])) }}">@include('correspondence.icon',['icon'=>'back']) بازگشت به کارتابل</a>
    </header>
    @if($letter->sent_at)
        <div class="co-notice">شماره {{ $letter->number }} ثابت است. فرصت ویرایش تا <strong>{{ \App\Support\JalaliDate::dateTime($letter->sent_at->copy()->addMinutes(15)) }}</strong>؛ تغییر گیرندگان مجاز نیست.</div>
    @endif
    @if($related)<div class="co-notice">{{ $relationType==='correction'?'اصلاحیه / نامه تکمیلی':'پاسخ به نامه' }} <a href="{{ route('correspondence.show',$related) }}">{{ $related->number }} · {{ $related->subject }}</a>@if($isReply)<p class="co-muted">پاسخ با شماره مستقل به فرستنده نامه مبنا ارسال می‌شود.</p>@endif</div>@endif
    <form method="post" action="{{ $letter->exists?route('correspondence.update',$letter):route('correspondence.store') }}" enctype="multipart/form-data" class="co-compose co-compose-form" data-co-compose>
        <input type="hidden" name="compose_form" value="1">
        @csrf
        @if($letter->exists) @method('PUT') @else <input type="hidden" name="submission_key" value="{{ old('submission_key',$submissionKey) }}"> @endif
        @if($related && !$letter->exists)<input type="hidden" name="related_letter_id" value="{{ $related->id }}"><input type="hidden" name="relation_type" value="{{ $relationType }}">@endif
        @if($isReply && !$letter->sent_at)
            <section class="co-compose-card co-compose-card--recipients co-compose-section co-reply-recipient-section" aria-label="گیرنده پاسخ">
                <div class="co-block-title">
                    <span class="co-block-icon">@include('correspondence.icon',['icon'=>'person'])</span>
                    <div><h2>گیرنده پاسخ</h2><p>گیرنده اصلی به‌صورت خودکار از نامه مبنا تعیین شده است.</p></div>
                    <span class="co-section-step">۰۱</span>
                </div>
                <div class="co-reply-recipient">
                    <span class="co-reply-avatar">@include('correspondence.icon',['icon'=>'person'])</span>
                    <div class="co-reply-recipient-text">
                        <small>گیرنده پاسخ · فرستنده نامه مبنا</small>
                        <strong>{{ $replyRecipient?->name ?? 'فرستنده نامه' }}</strong>
                        @if($replyRecipient)<small>{{ implode(' · ', array_filter([$replyRecipient->position,$replyRecipient->department])) }}</small>@endif
                    </div>
                    @if(!$replyBlocked)
                        <span class="co-reply-fixed">@include('correspondence.icon',['icon'=>'check']) خودکار</span>
                        <input type="hidden" name="to[]" value="{{ $related->sender_id }}" data-co-fixed-recipient>
                    @endif
                </div>
                @if($replyBlocked)
                    <p class="co-reply-blocked" role="alert" data-co-reply-blocked>
                        @if($replyToSelf)
                            پاسخ به نامه خودتان مجاز نیست؛ از <a href="{{ route('correspondence.create',['related'=>$related->id,'type'=>'correction']) }}">نامه تکمیلی یا اصلاحیه</a> استفاده کنید.
                        @else
                            فرستنده نامه مبنا طبق چارت فعلی در فهرست گیرندگان مجاز نیست؛ ارسال پاسخ امکان‌پذیر نیست.
                        @endif
                    </p>
                @endif
                @error('to')<p class="co-reply-blocked" role="alert">{{ $message }}</p>@enderror
                @error('related_letter_id')<p class="co-reply-blocked" role="alert">{{ $message }}</p>@enderror
                @error('relation_type')<p class="co-reply-blocked" role="alert">{{ $message }}</p>@enderror
                @if(!$replyBlocked)
                    @php
                        $copyPeople = $people->reject(fn ($person) => (int) $person->id === (int) $related->sender_id);
                        $copySelected = array_values(array_intersect(array_map('intval',(array)old('cc',old('compose_form')?[]:$letter->recipients->where('kind','cc')->pluck('user_id')->all())), $copyPeople->pluck('id')->map(fn ($id)=>(int)$id)->all()));
                    @endphp
                    @include('correspondence.people-picker',['name'=>'cc','label'=>'افزودن رونوشت (اختیاری)','selected'=>$copySelected,'people'=>$copyPeople,'collapsed'=>true])
                    @error('cc')<p class="co-reply-blocked" role="alert">{{ $message }}</p>@enderror
                @endif
            </section>
        @elseif(!$letter->sent_at)
            <section class="co-compose-card co-compose-card--recipients co-compose-section" aria-labelledby="co-recipients-heading">
                <div class="co-block-title">
                    <span class="co-block-icon">@include('correspondence.icon',['icon'=>'person'])</span>
                    <div><h2 id="co-recipients-heading">{{ $isReply ? 'گیرندگان پاسخ' : 'گیرندگان نامه' }}</h2><p>{{ $isReply ? 'گیرندگان پاسخ بر اساس چارت سازمانی و واحد کاری شما نمایش داده می‌شوند.' : 'فقط همکاران مجاز بر اساس چارت سازمانی در این فهرست نمایش داده می‌شوند.' }}</p></div>
                    <span class="co-section-step">۰۱</span>
                </div>
                <div class="co-recipient-stack">
                    @include('correspondence.people-picker',['name'=>'to','label'=>'گیرندگان اصلی','selected'=>old('to',old('compose_form')?[]:($letter->exists?$letter->recipients->where('kind','to')->pluck('user_id')->all():($related && (int)$related->sender_id!==(int)auth()->id() && $relatedSenderCanReceiveReply?[$related->sender_id]:[]))),'collapsed'=>true])
                    @include('correspondence.people-picker',['name'=>'cc','label'=>'رونوشت (اختیاری)','selected'=>old('cc',old('compose_form')?[]:$letter->recipients->where('kind','cc')->pluck('user_id')->all()),'collapsed'=>true])
                </div>
            </section>
        @else
            <div class="co-notice">گیرندگان و رونوشت‌ها در نسخه ارسال‌شده ثابت می‌مانند.</div>
        @endif
        <section class="co-compose-card co-compose-card--content co-compose-section" aria-labelledby="co-content-heading">
            <div class="co-block-title">
                <span class="co-block-icon">@include('correspondence.icon',['icon'=>'file'])</span>
                <div><h2 id="co-content-heading">{{ $isReply ? 'محتوای پاسخ' : 'محتوای نامه' }}</h2><p>موضوع و متن مکاتبه را با دقت تکمیل کنید.</p></div>
                <span class="co-section-step">{{ $letter->sent_at ? '۰۱' : '۰۲' }}</span>
            </div>
            <label class="co-compose-field co-compose-field--subject">
                <span class="co-field-label">{{ $isReply ? 'موضوع پاسخ' : 'موضوع نامه' }} <span class="co-required-mark">الزامی</span></span>
                <input class="co-input" name="subject" maxlength="255" value="{{ old('subject',$defaultSubject) }}" placeholder="عنوان کوتاه و روشن مکاتبه را وارد کنید" data-co-required>
                <small class="co-field-hint">موضوع باید به‌روشنی هدف نامه را مشخص کند.</small>
            </label>
            <div class="co-compose-field co-compose-field--body">
                <div class="co-body-toolbar">
                    <label class="co-field-label" for="co-letter-body">
                        {{ $isReply ? 'متن پاسخ' : 'متن نامه' }} <span class="co-required-mark">الزامی</span>
                    </label>
                    <div class="co-emoji-control" data-co-emoji-picker>
                        <button class="co-emoji-toggle" type="button" data-co-emoji-toggle aria-expanded="false" aria-controls="co-emoji-panel" aria-haspopup="true">
                            @include('correspondence.icon',['icon'=>'smile'])
                            <span>افزودن ایموجی</span>
                        </button>
                        <div class="co-emoji-panel" id="co-emoji-panel" data-co-emoji-panel hidden role="group" aria-label="انتخاب ایموجی برای متن نامه">
                            <div class="co-emoji-panel-head">
                                <div>
                                    <strong>ایموجی‌های پرکاربرد</strong>
                                    <small>در محل نشانگر تایپ درج می‌شوند.</small>
                                </div>
                                <button class="co-emoji-close" type="button" data-co-emoji-close aria-label="بستن پنل ایموجی">×</button>
                            </div>
                            <div class="co-emoji-grid">
                                @foreach(['😊','🙂','🙏','🤝','❤️','👍','✨','🎉','📌','📎','📝','📄','📅','⏰','⚠️','✅','❌','💡','📦','🚚','💰','🔔','📍','🌹'] as $emoji)
                                    <button class="co-emoji-option" type="button" data-co-emoji="{{ $emoji }}" aria-label="درج ایموجی {{ $emoji }}" title="{{ $emoji }}">{{ $emoji }}</button>
                                @endforeach
                            </div>
                        </div>
                    </div>
                </div>
                <textarea id="co-letter-body" class="co-input co-editor" name="body" rows="{{ $isReply && !$letter->sent_at ? 7 : 12 }}" maxlength="50000" placeholder="{{ $isReply ? 'پاسخ خود را بنویسید…' : 'با سلام و احترام، …' }}" data-co-letter-body data-co-required aria-describedby="co-letter-body-help">{{ old('body',$letter->body) }}</textarea>
                <small id="co-letter-body-help" class="co-field-hint">متن رسمی نامه را کامل و شفاف بنویسید. حداکثر ۵۰٬۰۰۰ نویسه.</small>
            </div>
        </section>
        <details class="co-disclosure co-compose-card co-compose-card--settings" @if(old('priority',$letter->priority) !== 'normal' || old('due_at',$letter->due_at) || $errors->has('priority') || $errors->has('due_at')) open @endif>
            <summary>
                <span class="co-block-icon">@include('correspondence.icon',['icon'=>'sliders'])</span>
                <span class="co-compose-summary-copy"><strong>اولویت و مهلت اقدام</strong><small>تنظیمات اختیاری نامه</small></span>
                <span class="co-section-step">{{ $letter->sent_at ? '۰۲' : '۰۳' }}</span>
            </summary>
        <div class="co-grid">
            <label>اولویت<select class="co-input" name="priority" required>
                @if($priorityUnavailable)<option value="" selected disabled>اولویت مجاز را انتخاب کنید</option>@endif
                @foreach($availablePriorities as $key=>$label)<option value="{{ $key }}" @selected($selectedPriority===$key)>{{ $label }}</option>@endforeach
            </select>
            @if($canIssueDirective)<small class="co-directive-hint">ابلاغی: مکاتبه رسمی مدیریتی</small>@endif
            @if($priorityUnavailable)<small class="co-muted">اولویت قبلی با جایگاه فعلی شما قابل ثبت نیست؛ لطفاً اولویت دیگری انتخاب کنید.</small>@endif
            @error('priority')<small class="co-danger" role="alert">{{ $message }}</small>@enderror
            </label>
            <label>مهلت اقدام (اختیاری)<input class="co-input" type="datetime-local" name="due_at" value="{{ old('due_at',$letter->due_at?->format('Y-m-d\TH:i')) }}"></label>
        </div>
        </details>
        <section class="co-compose-card co-compose-card--attachments co-attachment-editor co-compose-section" aria-labelledby="co-attachments-heading">
            <div class="co-block-title">
                <span class="co-block-icon">@include('correspondence.icon',['icon'=>'clip'])</span>
                <div><h2 id="co-attachments-heading">پیوست‌های نامه</h2><p>اسناد و فایل‌های مرتبط را به مکاتبه اضافه کنید.</p></div>
                <span class="co-section-step">{{ $letter->sent_at ? '۰۳' : '۰۴' }}</span>
            </div>
            <div class="co-upload-wrap">
                <input id="co-attachments-input" type="file" class="co-upload-input" name="attachments[]" multiple accept=".pdf,.doc,.docx,.xls,.xlsx,.ppt,.pptx,.txt,.csv,.jpg,.jpeg,.png,.webp,.zip" data-co-files aria-describedby="co-attachment-help">
                <label class="co-upload-zone" for="co-attachments-input">
                    <span class="co-upload-symbol">@include('correspondence.icon',['icon'=>'upload'])</span>
                    <span class="co-upload-copy"><strong>فایل‌های موردنظر را انتخاب کنید</strong><small>PDF، Word، Excel، تصویر و ZIP</small></span>
                    <span class="co-upload-action">انتخاب فایل</span>
                </label>
            </div>
            <small id="co-attachment-help" class="co-field-hint">حداکثر ۱۰ فایل؛ حجم هر فایل حداکثر ۲۰ مگابایت.</small>
            <div class="co-upload-selected" data-co-file-list aria-live="polite"></div>
            @foreach($letter->attachments as $file)
                <label class="co-file"><input type="checkbox" name="remove_attachments[]" value="{{ $file->id }}" @checked(in_array($file->id,(array)old('remove_attachments',[])))><span>حذف از نسخه جاری: {{ $file->name }}</span><a href="{{ route('correspondence.download',[$letter,$file->id]) }}">دریافت</a></label>
            @endforeach
        </section>
        <footer class="co-actions co-form-actions co-compose-actions">
            <div class="co-compose-footer-copy">
                <span class="co-compose-footer-icon">@include('correspondence.icon',['icon'=>'info'])</span>
                <span><strong>قبل از ارسال بررسی کنید</strong><small>موضوع، متن و گیرندگان نامه را بازبینی کنید.</small></span>
            </div>
            <div class="co-compose-footer-actions">
                @if($letter->sent_at)
                    <button class="co-button co-primary" type="submit" name="intent" value="update" data-co-send>ثبت نسخه جدید</button>
                @else
                    <button class="co-button co-primary" type="submit" name="intent" value="send" data-co-send @disabled($replyBlocked)>@include('correspondence.icon',['icon'=>'send']) {{ $isReply ? 'ارسال پاسخ' : 'ارسال نامه' }}</button>
                    <button class="co-button co-draft-action" type="submit" name="intent" value="draft" @disabled($replyBlocked)>@include('correspondence.icon',['icon'=>'drafts']) ذخیره پیش‌نویس</button>
                @endif
                <a class="co-button co-cancel-action" href="{{ $related?route('correspondence.show',$related):route('correspondence.index') }}">انصراف</a>
            </div>
        </footer>
    </form>
    @if($letter->exists && !$letter->sent_at)
        <form method="post" action="{{ route('correspondence.destroy',$letter) }}" data-co-confirm="این پیش‌نویس برای همیشه حذف شود؟" class="co-delete-draft">@csrf @method('DELETE')<button class="co-button co-danger" type="submit">حذف پیش‌نویس</button></form>
    @endif
</div>
@endsection
