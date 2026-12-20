@php($prefix=$workflowPrefix ?? \App\Models\PersonnelEntry::routePrefix($kind))
@php($decisionParams = !empty($mailboxContext) ? ['entry'=>$entry->id, 'mailbox'=>$mailboxContext] : $entry->id)
@php($paymentRequest = isset(\App\Models\PersonnelEntry::PAYMENT_REQUESTS[$kind]))
@php($actions=['submitted'=>'ارسال','draft'=>'ذخیره پیش‌نویس','approve'=>'تأیید مرحله','paid'=>'ثبت انجام واریز','reject'=>'رد درخواست','cancel'=>'لغو درخواست','comment'=>'بازخورد','read'=>'بررسی گزارش','revision'=>'درخواست اصلاح','routing_updated'=>'تنظیم مسیر مطابق ساختار سازمانی'])
<div class="hr-detail">
<div class="hr-detail-title"><div><h3>{{ isset($workflowPrefix) ? \App\Services\Correspondence\MailboxPayments::LABELS[$kind] : ($entry->title ?: 'گزارش کار') }}</h3><p>{{ $entry->user?->name }} · شماره {{ $entry->id }} · {{ \App\Services\Personnel\PersonnelDates::display($entry->created_at,'Y/m/d H:i') }}</p></div><span class="hr-status hr-status-{{ $entry->status }}">{{ $entry->label() }}</span></div>
@if($kind==='leave')<div class="hr-period"><strong>{{ \App\Services\Personnel\PersonnelDates::display($entry->start_date) }}</strong><span>تا</span><strong>{{ \App\Services\Personnel\PersonnelDates::display($entry->end_date) }}</strong>@if(($entry->payload['leave_unit']??'')==='ساعتی')<span>ساعت {{ $entry->payload['start_time'] }} تا {{ $entry->payload['end_time'] }}</span>@endif</div>@endif
@if($paymentRequest)
<dl class="hr-payment-summary">
    <div><dt>مبلغ درخواستی</dt><dd>{{ number_format((int) $entry->payload['amount_rial']) }} ریال</dd></div>
    <div><dt>تاریخ پیشنهادی پرداخت</dt><dd>{{ \App\Services\Personnel\PersonnelDates::display($entry->start_date) }}</dd></div>
    <div><dt>در وجه</dt><dd>{{ $entry->payload['beneficiary'] }}</dd></div>
    @if($kind === 'advance' && $entry->status === 'paid')
        <div class="hr-payment-purpose">
            <dt>گردش حساب مساعده</dt>
            <dd>
                @if($entry->advanceDocument)
                    سند بدهکار <bdi dir="ltr">PER-{{ $entry->advanceDocument->id }}</bdi>
                    · {{ \App\Services\Personnel\PersonnelDates::display($entry->advanceDocument->document_date) }}
                @else
                    واریز پیشین · بدون ثبت خودکار در گردش حساب، برای بررسی واحد مالی
                @endif
            </dd>
        </div>
    @endif
    <div class="hr-payment-purpose"><dt>بابت</dt><dd>{{ $entry->description }}</dd></div>
</dl>
<div class="hr-form-actions"><a class="hr-button hr-secondary" href="{{ route($prefix.'.print', $entry->id) }}" target="_blank" rel="noopener">@include('personnel.workflows.icon',['name'=>'print']) چاپ فرم درخواست</a></div>
@elseif($entry->description)<div class="hr-description">{{ $entry->description }}</div>@endif
@if($kind==='report')<p class="hr-help">تماس موفق: {{ $entry->payload['successful_calls']??0 }} · تماس ناموفق: {{ $entry->payload['unsuccessful_calls']??0 }}</p>@endif
@if($entry->source==='ariya-crm')<p class="hr-help">منتقل‌شده از CRM · شماره اصلی {{ $entry->source_id }}@if($entry->payload['crm_deleted_at']??null) · بایگانی‌شده در مبدأ؛ قابل تأیید نیست@endif</p>@endif
@if($kind==='leave' && $entry->source==='ariya-crm' && ($entry->payload['crm_approval_route']??null)==='legacy' && $entry->status==='pending')<p class="hr-help">این درخواست از گردش قدیمی CRM منتقل شده است؛ تصمیم یکی از تأییدکنندگان مجاز کافی است و مراحل تأیید تازه‌ای برای آن ساخته نشده است.</p>@endif
@if($kind==='report' && filled($entry->payload['crm_feedback']??null))<div class="hr-description"><strong>بازخورد ثبت‌شده در CRM</strong><p>{{ $entry->payload['crm_feedback'] }}</p>@if($entry->payload['crm_rating']??null)<small>امتیاز: {{ $entry->payload['crm_rating'] }} از ۵</small>@endif</div>@endif
@if(!empty($entry->payload['crm_missing_attachments']))<p class="hr-help" role="status">{{ count($entry->payload['crm_missing_attachments']) }} پیوست این گزارش در فایل‌های CRM موجود نبود؛ سابقه آن حفظ شده و نیازمند بازیابی از بکاپ است.</p>@endif
@if(($entry->payload['leave_type']??'')==='ماموریت')<div class="hr-note"><strong>مقصد:</strong> {{ $entry->payload['mission_destination']??'—' }}<br><strong>موضوع:</strong> {{ $entry->payload['mission_subject']??'—' }}</div>@endif
@if($entry->attachments->isNotEmpty())<div class="hr-files">@foreach($entry->attachments as $file)<a class="hr-button hr-secondary" href="{{ route('personnel.attachments.download',$file->id) }}">↧ {{ $file->name }}</a>@endforeach</div>@endif
@if($entry->steps->isNotEmpty())
@php($historicalRoute=$entry->source==='ariya-crm' && ($entry->payload['organization_routing_version']??null)!==\App\Services\Personnel\PersonnelRoutingReconciliation::VERSION)
<section class="hr-route" aria-label="مسیر مسئولان">
<div class="hr-route-heading"><div><h4>{{ $historicalRoute?'مسیر تاریخی ثبت‌شده در CRM':($paymentRequest?'مسیر تأیید درخواست':($kind==='leave'?'مسیر تأیید مرخصی':'مسئولان دریافت گزارش')) }}</h4><p>{{ $historicalRoute?'این مسیر قدیمی برای حفظ سابقه نگه داشته شده است.':($kind!=='report'?'درخواست به ترتیب مراحل زیر بررسی می‌شود.':'گزارش برای مسئولان همین شاخه قابل مشاهده است؛ تأیید مرحله‌ای ندارد.') }}</p></div><span class="hr-route-count">{{ $entry->steps->count() }} {{ $paymentRequest ? 'مرحله' : 'مسئول' }}</span></div>
<ol class="hr-steps hr-route-list">
@foreach($entry->steps as $step)
@php($stageLabel=$step->stage==='substitute'?'جایگزین هم‌واحد':(['payout'=>'ثبت واریز','legacy_pool'=>'مسیر تاریخی CRM','rehearsal_viewer'=>'مسیر تاریخی آزمایشی','migration_observer'=>'مسیر تاریخی انتقال','manager'=>'مدیر یا سرپرست بخش','staff'=>'مسئول مستقیم بخش'][$step->stage]??\App\Services\Personnel\OrganizationHierarchy::LEVELS[$step->stage]??'مسئول بخش'))
<li class="hr-step-{{ $step->status }} hr-route-{{ in_array($step->stage,['internal_manager','executive_manager','substitute'])?$step->stage:'unit' }}"><span class="hr-step-dot" aria-hidden="true">{{ $loop->iteration }}</span><div class="hr-route-person"><small class="hr-route-role">{{ $stageLabel }}</small><strong>{{ $step->approver_name }}</strong></div><span class="hr-route-state">{{ ['pending'=>($step->stage==='payout'?'در انتظار واریز':'در انتظار اقدام'),'paid'=>'واریز انجام شد','waiting'=>'مرحله بعد','approved'=>'تأیید شده','rejected'=>'رد شده','cancelled'=>'متوقف','watching'=>'دریافت‌کننده'][$step->status]??$step->status }}</span>@if($step->decided_at)<time>{{ \App\Services\Personnel\PersonnelDates::display($step->decided_at,'Y/m/d H:i') }}</time>@endif</li>
@endforeach
</ol>
@if($entry->allSteps()->whereNotNull('superseded_at')->exists())<p class="hr-route-archive">مسیر قبلی در سوابق محفوظ است و دیگر مبنای دریافت یا تأیید نیست. تصمیم‌های ثبت‌شده حذف نشده‌اند.</p>@endif
</section>
@endif
<div class="hr-feedback" role="alert" data-hr-feedback></div>
@if($canRecordPayment ?? false)
    @php($priorReview = (bool) ($entry->payload['payout_review_required'] ?? false))
    @if($kind === 'advance' && !$advanceAccount && !$priorReview)
        <div class="hr-payout">
            <p class="hr-note" role="alert">برای {{ $entry->user?->name }} حساب مالی فعال و متصل پیدا نشد. واحد مالی باید در «گردش حساب اشخاص» پروندهٔ این کارمند را متصل کند. سپس صفحه را تازه کنید. درخواست تا آن زمان در انتظار واریز می‌ماند.</p>
        </div>
    @else
    <form class="hr-payout" data-hr-save method="post" action="{{ route($prefix.'.decision',$decisionParams) }}">
        @csrf
        <input type="hidden" name="version" value="{{ $entry->version }}">
        @if($priorReview)
            <p class="hr-note" role="alert">این درخواست از بایگانی برگشته است. پیش از هر پرداخت، سابقهٔ واریز را بررسی کنید تا وجه دوباره پرداخت نشود.</p>
        @endif
        @if($kind === 'advance')
            @if($advanceAccount)
                <input type="hidden" name="advance_account_link_id" value="{{ $advanceAccount->id }}">
                <p>با ثبت واریز جدید، مبلغ {{ number_format((int) $entry->payload['amount_rial']) }} ریال در گردش حساب
                    <strong>{{ $advanceAccount->customer->display_name }}</strong> (پروندهٔ {{ $advanceAccount->customer_id }}) به‌عنوان بدهی مساعده ثبت می‌شود.</p>
            @else
                <p class="hr-note">برای ثبت واریز جدید، ابتدا واحد مالی باید حساب کارمند را در گردش حساب اشخاص متصل کند.</p>
            @endif
            @if($priorReview)
                <label class="hr-field">نتیجهٔ بررسی واریز
                    <select name="advance_payout_period" required>
                        <option value="">انتخاب کنید</option>
                        <option value="new" @disabled(!$advanceAccount)>واریز جدید است و باید بدهی ثبت شود</option>
                        <option value="previous">واریز قبلی است و بررسی سند با واحد مالی است</option>
                    </select>
                </label>
            @endif
        @endif
        <label class="hr-field">توضیح یا شماره پیگیری (اختیاری)<textarea name="body" rows="2" maxlength="4000"></textarea></label>
        <label class="hr-payout-check">
            <input type="checkbox" name="payment_confirmed" value="1" required>
            <span>تأیید می‌کنم مبلغ {{ number_format((int) $entry->payload['amount_rial']) }} ریال در وجه {{ $entry->payload['beneficiary'] }} واریز شده است.</span>
        </label>
        <p class="hr-help">{{ $kind === 'advance' ? 'این دکمه وجهی منتقل نمی‌کند. برای واریز جدید، سند بدهکار را دوباره دستی ثبت نکنید.' : 'این ثبت فقط انجام واریز را تأیید می‌کند و وجهی منتقل نمی‌کند.' }}</p>
        <div class="hr-form-actions"><button type="submit" class="hr-button" name="action" value="paid">ثبت واریز و بایگانی</button></div>
    </form>
    @endif
@endif
@if($canDecide)
    @php($approvalLabel = $paymentRequest ? ($entry->steps->contains('status', 'waiting') ? 'تأیید و ارجاع به مرحله بعد' : 'تأیید نهایی') : 'تأیید این مرحله')
    <form data-hr-save method="post" action="{{ route($prefix.'.decision',$decisionParams) }}">@csrf<input type="hidden" name="version" value="{{ $entry->version }}"><label class="hr-field">توضیح تصمیم <small>(برای رد الزامی است)</small><textarea name="body" rows="2" maxlength="4000"></textarea></label><div class="hr-form-actions"><button type="submit" name="action" value="reject" class="hr-button hr-danger">رد درخواست</button><button type="submit" name="action" value="approve" class="hr-button">{{ $approvalLabel }}</button></div></form>
@endif
@if($owner && $kind!=='report' && $entry->status==='pending')<form data-hr-save method="post" action="{{ route($prefix.'.decision',$decisionParams) }}">@csrf<input type="hidden" name="version" value="{{ $entry->version }}"><button type="submit" name="action" value="cancel" class="hr-button hr-secondary">لغو درخواست من</button></form>@endif
@if($owner && $kind==='report' && in_array($entry->status,['draft','needs_revision']))<a class="hr-button" href="{{ route($prefix.'.edit',$entry->id) }}">ویرایش و ارسال گزارش</a>@endif
@if($canFeedback)<form data-hr-save method="post" action="{{ route($prefix.'.feedback',$entry->id) }}">@csrf<input type="hidden" name="version" value="{{ $entry->version }}"><label class="hr-field">بازخورد<textarea name="body" rows="3" maxlength="4000"></textarea></label><label class="hr-field">امتیاز <small>(اختیاری)</small><select name="rating"><option value="">بدون امتیاز</option>@foreach(range(1,5) as $number)<option value="{{ $number }}">{{ $number }} از ۵</option>@endforeach</select></label><div class="hr-form-actions"><button type="submit" name="action" value="revision" class="hr-button hr-secondary">نیاز به اصلاح</button><button type="submit" name="action" value="comment" class="hr-button hr-secondary">ثبت بازخورد</button><button type="submit" name="action" value="read" class="hr-button">بررسی شد</button></div></form>@endif
<h4>سابقه و گفت‌وگو</h4><div class="hr-events">@foreach($entry->events as $event)<article><div><strong>{{ $event->actor?->name }}</strong><span>{{ $actions[$event->action]??$event->action }}</span><time>{{ \App\Services\Personnel\PersonnelDates::display($event->created_at,'Y/m/d H:i') }}</time></div>@if($event->body)<p>{{ $event->body }}</p>@endif @if($event->meta['rating']??null)<small>امتیاز: {{ $event->meta['rating'] }} از ۵</small>@endif</article>@endforeach</div>
</div>
