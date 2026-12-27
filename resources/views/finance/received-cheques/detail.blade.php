@php
    use App\Services\InvoiceChequeSettlement as State;
    use App\Support\SalesActivityFormat as Fmt;
    use App\Support\PageAccessCatalog;
    $stage = $record->conflict ? 'conflict' : $record->bank_state;
    $sayad = ['registered'=>'ثبت‌شده','unregistered'=>'ثبت‌نشده','pending'=>'در انتظار ثبت'][$cheque->status] ?? 'نامشخص';
    $name = $payment?->customer?->display_name ?: $cheque->customer_name ?: $payment?->invoice?->customer_name ?: 'مشتری نامشخص';
    $canAdd = $supportsDetails && $canManage && (!$extra?->sayad_id || (!$extra?->image_path && !$cheque->image));
@endphp
<div class="rc-detail-card" data-rc-record>
    <div class="rc-focus">
        <div>
            @if($payment?->customer && PageAccessCatalog::userCanRoute(auth()->user(), 'account-statements.show'))
                <a class="rc-link" href="{{ route('account-statements.show', $payment->customer) }}">{{ Fmt::fa($name) }}</a>
            @else
                <b>{{ Fmt::fa($name) }}</b>
            @endif
            <strong>{{ Fmt::number($cheque->amount) }} <small>ریال</small></strong>
        </div>
        <span class="rc-chip rc-{{ $archive && $stage==='unknown' ? 'historical' : $stage }}">{{ $archive && $stage==='unknown' ? 'وصول نامشخص' : State::LABELS[$stage] }}</span>
    </div>
    <dl class="rc-facts">
        <div><dt>شماره چک</dt><dd><bdi>{{ Fmt::fa($cheque->cheque_number ?: '—') }}</bdi></dd></div>
        <div><dt>بانک</dt><dd>{{ Fmt::fa($cheque->bank_name ?: $payment?->bank_name ?: '—') }}</dd></div>
        <div><dt>ثبت صیادی</dt><dd>{{ $sayad }}</dd></div>
        <div><dt>تاریخ دریافت</dt><dd><bdi>{{ Fmt::date($record->received_on) }}</bdi></dd></div>
        <div><dt>سررسید</dt><dd><bdi>{{ Fmt::date($record->due_on) }}</bdi></dd></div>
        <div><dt>شناسه صیادی</dt><dd><bdi>{{ Fmt::fa($extra?->sayad_id ?: '—') }}</bdi></dd></div>
        @if($cheque->branch_name)<div><dt>شعبه</dt><dd>{{ Fmt::fa($cheque->branch_name) }}</dd></div>@endif
        @if($cheque->account_holder)<div><dt>صاحب حساب</dt><dd>{{ Fmt::fa($cheque->account_holder) }}</dd></div>@endif
        @if($cheque->collection_date)<div><dt>تاریخ وضعیت</dt><dd>{{ Fmt::date($cheque->collection_date) }}</dd></div>@endif
    </dl>
    @if($archive)
        <p class="rc-note">سوابق قبلی · فقط برای مشاهده{{ $record->cancelled ? ' · فاکتور لغوشده' : '' }}</p>
    @elseif($record->conflict || $record->cancelled)
        <p class="rc-note rc-warn">{{ $record->cancelled ? 'این چک به فاکتور لغوشده متصل است. پیش از هر اقدام، وضعیت دریافت را با مالی بررسی کنید.' : 'اطلاعات چک و سند دریافت هم‌خوانی ندارد. امکان تغییر وضعیت تا بررسی مالی وجود ندارد.' }}</p>
    @elseif($stage === 'unknown')
        <p class="rc-note rc-warn">وضعیت وصول در سوابق مشخص نیست. فقط با مدرک بانکی یا بررسی اصل چک وضعیت را تعیین کنید.</p>
    @elseif($stage === 'bounced')
        <p class="rc-note rc-warn">برگشت چک ثبت شده است. این وضعیت به‌تنهایی بدهی مشتری را تغییر نمی‌دهد.</p>
    @endif
    <section class="rc-shares">
        <div class="rc-between"><h3>سهم فاکتورها <small>ریال</small></h3>
            @if($canViewReceipt)<a class="rc-link" href="{{ route('account-statements.documents.payments.show', $payment) }}">سند دریافت {{ Fmt::fa($payment->id) }}</a>@endif
        </div>
        @foreach($invoices as $part)
            <div class="rc-share">
                <div>@if($part['url'])<a href="{{ $part['url'] }}" class="rc-link">@endif
                    فاکتور <bdi>{{ Fmt::fa($part['number']) }}</bdi>
                    @if($part['url'])</a>@endif
                    @if($part['cancelled'])<small class="rc-late">لغوشده</small>@endif
                </div>
                <span>{{ Fmt::fa($part['seller'] ?: '—') }}</span><strong>{{ Fmt::number($part['amount']) }}</strong>
            </div>
        @endforeach
        @if($record->unallocated > 0 && !$record->conflict)
            <div class="rc-share"><div>{{ $record->is_split ? 'بدون ارجاع از کل سند' : 'تخصیص‌نیافته' }}</div><span>@if($canAllocate)<a class="rc-link" href="{{ route('account-statements.payments.edit', [$payment->customer_id, $payment, 'return_to'=>'account-statement', 'allocate'=>1]) }}">تخصیص به فاکتور</a>@endif</span><strong>{{ Fmt::number($record->unallocated) }}</strong></div>
        @endif
    </section>
    @if($calendarUrl || $hasImage)
        <nav class="rc-links">
            @if($calendarUrl)<a class="rc-link" href="{{ $calendarUrl }}"><svg aria-hidden="true"><use href="#rc-calendar"/></svg>{{ $entry ? 'مشاهده در تقویم مالی' : 'واگذاری در تقویم مالی' }}</a>@endif
            @if($hasImage)<a class="rc-link" target="_blank" rel="noopener" href="{{ route('finance.cheques.image', $cheque) }}">مشاهدهٔ تصویر چک</a>@endif
        </nav>
    @endif
    @include('finance.received-cheques.resolution')
    @if($canManage)
        <details data-rc-update class="rc-fold {{ $canResolve ? '' : 'rc-change' }}">
            <summary>{{ $canResolve ? 'اصلاح وضعیت اشتباه' : 'ثبت وضعیت چک' }}</summary>
            <form method="post" id="rc-state-form" class="rc-fields" action="{{ route('finance.cheques.collection', $cheque) }}" data-before="{{ $stage }}">
                @csrf
                @method('PATCH')
                <input type="hidden" name="version" value="{{ $version }}">
                <label>وضعیت جدید<select required name="collection_state"><option value="">انتخاب کنید</option>
                    @foreach(State::STATES as $key=>$label)<option value="{{ $key }}">{{ $label }}</option>@endforeach
                </select></label>
                <label>تاریخ تغییر <input name="collection_date" dir="ltr" type="text" required maxlength="10" value="{{ Fmt::date(now('Asia/Tehran')) }}" placeholder="۱۴۰۵/۰۱/۰۱"></label>
                <label class="rc-wide">توضیح <small data-rc-reason>برای برگشت یا اصلاح الزامی است</small><input type="text" name="reason" maxlength="500"></label>
                <div class="rc-wide rc-note">این تغییر برای کل چک{{ $invoices->count()>1 ? ' و همهٔ فاکتورهای مرتبط' : '' }} ثبت می‌شود. ماندهٔ حساب مشتری تغییری نمی‌کند.</div>
                <label class="rc-wide rc-confirm"><input type="checkbox" name="confirmed" required value="1">وضعیت را با اصل چک یا مستندات بانکی بررسی کردم.</label>
                <div class="rc-wide rc-error" role="alert" hidden></div>
                <button class="rc-btn rc-primary" type="submit">ثبت وضعیت</button>
            </form>
        </details>
    @endif
    @if($canAdd)
        <details class="rc-fold"><summary>تکمیل شناسه یا تصویر چک</summary>
            <form method="post" enctype="multipart/form-data" action="{{ route('finance.cheques.details', $cheque) }}" class="rc-fields">
                @csrf
                <input type="hidden" name="version" value="{{ $version }}">
                @if(!$extra?->sayad_id)<label class="rc-wide">شناسه صیادی <input type="text" name="sayad_id" inputmode="numeric" dir="ltr" maxlength="16" minlength="16" placeholder="۱۶ رقم"></label>@endif
                @if(!$extra?->image_path && !$cheque->image)<label class="rc-wide">تصویر چک <small>حداکثر ۴ مگابایت</small><input type="file" name="scan" accept="image/jpeg,image/png,image/webp"></label>@endif
                <small class="rc-wide">پس از ذخیره، این اطلاعات از این صفحه قابل جایگزینی نیستند.</small>
                <div class="rc-wide rc-error" role="alert" hidden></div>
                <button class="rc-btn rc-primary" type="submit">ذخیرهٔ مشخصات</button>
            </form>
        </details>
    @endif
    <details class="rc-fold"><summary>تاریخچهٔ چک</summary>
        <ol class="rc-history">
            @foreach($history as $event)
                @php($p = $event->properties ?? [])
                <li>
                    @if($event->action === 'cheque.collection_changed')
                        <b>{{ State::LABELS[$p['before'] ?? ''] ?? 'نامشخص' }} ← {{ State::LABELS[$p['after'] ?? ''] ?? 'نامشخص' }}</b>
                        <span>تاریخ تغییر {{ Fmt::date($p['date'] ?? null) }}</span>
                        @if(!empty($p['reason']))<p>{{ Fmt::fa($p['reason']) }}</p>@endif
                    @else
                        <b>افزودن {{ implode(' و ', array_filter([!empty($p['sayad']) ? 'شناسه صیادی' : null, !empty($p['image']) ? 'تصویر چک' : null])) }}</b>
                    @endif
                    <small>{{ $event->user?->name ?: 'کاربر نامشخص' }} · {{ Fmt::dateTime($event->occurred_at) }}</small>
                </li>
            @endforeach
            @if($entry)<li><b>واگذاری در تقویم مالی</b><span>{{ Fmt::date($entry->effective_date) }}</span><small>وضعیت تقویم به‌تنهایی تأیید وصول نیست.</small></li>@endif
            <li><b>ثبت دریافت</b><small>{{ $payment?->creator?->name ?: 'کاربر نامشخص' }} · {{ Fmt::dateTime($payment?->created_at ?? $cheque->created_at) }}</small></li>
        </ol>
    </details>
</div>
