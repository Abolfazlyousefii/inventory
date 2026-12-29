@php
    $quotaStatusLabels = [
        'pending' => 'در انتظار اقدام',
        'approved' => 'تأیید شده',
        'rejected' => 'رد شده',
        'expired' => 'منقضی شده',
        'cancelled' => 'لغو شده',
        'stale' => 'نیازمند درخواست جدید',
        'consumed' => 'مصرف شده',
    ];
    $quotaStatusClasses = [
        'pending' => 'is-pending',
        'approved' => 'is-approved',
        'rejected' => 'is-rejected',
        'expired' => 'is-expired',
        'cancelled' => '',
        'stale' => 'is-stale',
        'consumed' => 'is-consumed',
    ];
    $documentNumber = $approval->preinvoice_uuid ?: $approval->order?->uuid ?: '—';
    $deadline = $displayStatus === 'approved' ? $approval->approval_expires_at : $approval->expires_at;
    $resendDelay = (int) config('sales-quota.otp_resend_seconds', 60);
    $burstLimit = (int) config('sales-quota.otp_max_sends', 3);
    $burstExpires = $approval->otp_last_sent_at ? $approval->otp_last_sent_at->timestamp + 900 : 0;
    $sendCount = $burstExpires > now()->timestamp ? (int) $approval->otp_send_count : 0;
    $resendIn = $sendCount >= $burstLimit
        ? max(0, $burstExpires - now()->timestamp)
        : max(0, ($approval->otp_last_sent_at?->timestamp ?? 0) + $resendDelay - now()->timestamp);
    $expectedDeliveryEvent = ['pending' => 'request', 'approved' => 'decision_approved', 'rejected' => 'decision_rejected'][$displayStatus] ?? '';
    $requestRemainingMinutes = in_array($displayStatus, ['approved', 'pending'], true) && $deadline?->isFuture()
        ? max(1, (int) ceil(now()->diffInSeconds($deadline) / 60))
        : 0;
    $captureReasons = [
        'immediate_activation' => 'ثبت هنگام فعال‌سازی قانون',
        'scheduled' => 'ثبت ابتدای هفته',
        'scheduled_weekly' => 'ثبت ابتدای هفته',
        'manual_recovery' => 'بازیابی مدیریتی',
        'initial_activation' => 'ثبت هنگام فعال‌سازی قانون',
    ];
    $historyLabels = [
        'sales_quota_requested' => 'درخواست ثبت شد',
        'sales_quota_sms_sent' => 'پذیرش پیامک اطلاع‌رسانی',
        'sales_quota_sms_pending' => 'تلاش مجدد خودکار',
        'sales_quota_sms_failed' => 'ارسال ناموفق پیامک اطلاع‌رسانی',
        'sales_quota_sms_skipped' => 'بایگانی پیامک اطلاع‌رسانی',
        'sales_quota_sms_retry' => 'درخواست ارسال مجدد پیامک',
        'sales_quota_otp_sent' => 'کد تأیید برای مدیر ارسال شد',
        'sales_quota_otp_delivery_failed' => 'ارسال کد تأیید ناموفق بود',
        'sales_quota_otp_failed' => 'تلاش ناموفق برای تأیید کد',
        'sales_quota_approved' => 'درخواست توسط مدیر تأیید شد',
        'sales_quota_rejected' => 'درخواست توسط مدیر رد شد',
        'sales_quota_consumed' => 'مجوز هنگام ثبت رسمی مصرف شد',
        'sales_quota_cancelled' => 'درخواست لغو شد',
        'sales_quota_expired' => 'مهلت درخواست یا مجوز پایان یافت',
        'sales_quota_stale' => 'اطلاعات درخواست تغییر کرد',
    ];
    $otpBlocked = (int) $approval->otp_attempts >= (int) config('sales-quota.otp_max_attempts', 5);
    $otpLeft = $otpSent ? max(0, min($approval->otp_expires_at->timestamp, $approval->expires_at->timestamp) - now()->timestamp) : 0;
    $otpSent = $otpLeft > 0 && !$otpBlocked;
    $otpStatusLabel = match (true) {
        $otpBlocked => 'تعداد تلاش‌های ناموفق به حد مجاز رسیده است. از فروشنده بخواهید درخواست را لغو و دوباره ثبت کند.',
        $otpSent => 'آخرین کد پیامک‌شده را وارد کنید. با تکمیل شش رقم، دکمهٔ تأیید فعال می‌شود.',
        $approval->otp_delivery_status === 'pending' => 'ارسال هنوز تأیید نشده است. چند لحظه بعد وضعیت کد را بررسی کنید.',
        $approval->otp_delivery_status === 'failed' => 'ارسال قبلی ناموفق بود. برای فعال شدن کادر، کد جدید بگیرید.',
        $approval->otp_delivery_status === 'sent' && $approval->otp_expires_at?->isFuture() => 'کد قبلی در این پنجره قابل استفاده نیست. در همین پنجره کد جدید بگیرید.',
        $approval->otp_delivery_status === 'sent' => 'مهلت کد قبلی تمام شده است. کد جدید بگیرید.',
        default => 'برای فعال شدن کادر، ابتدا کد یک‌بارمصرف بگیرید.',
    };
    $faNumber = static fn ($value) => strtr((string) $value, [
        '0'=>'۰','1'=>'۱','2'=>'۲','3'=>'۳','4'=>'۴',
        '5'=>'۵','6'=>'۶','7'=>'۷','8'=>'۸','9'=>'۹',
    ]);
@endphp

<section
    class="sf-quota-detail"
    data-sf-fragment
    data-sq-root
    data-sq-request
    data-sq-uuid="{{ $approval->uuid }}"
    data-sq-version="{{ (int) $approval->version }}"
    data-sq-otp-sent="{{ $otpSent ? '1' : '0' }}"
    data-sq-otp-left="{{ $otpLeft }}"
    data-sq-otp-ttl="{{ (int) config('sales-quota.otp_ttl_minutes', 5) * 60 }}"
    data-sq-otp-blocked="{{ $otpBlocked ? '1' : '0' }}"
    data-sq-request-left="{{ max(0, ($approval->expires_at?->timestamp ?? 0) - now()->timestamp) }}"
    data-sq-resend-in="{{ $resendIn }}"
    data-sq-resend-delay="{{ $resendDelay }}"
    data-sq-send-count="{{ $sendCount }}"
    data-sq-burst-left="{{ max(0, $burstExpires - now()->timestamp) }}"
    data-sq-send-limit="{{ $burstLimit }}"
    data-sq-send-url="{{ route('commercial.sales-activity.quota-requests.otp', $approval->uuid) }}"
    data-sq-approve-url="{{ route('commercial.sales-activity.quota-requests.approve', $approval->uuid) }}"
    data-sq-reject-url="{{ route('commercial.sales-activity.quota-requests.reject', $approval->uuid) }}"
>
    <header class="sf-quota-detail__header">
        <div>
            <h3>جزئیات درخواست سهمیه فروش</h3>
            <p>پیش‌فاکتور {{ $documentNumber }} · درخواست شماره {{ $faNumber($approval->id) }}</p>
        </div>
        <span data-sq-status class="sf-quota-status {{ $quotaStatusClasses[$displayStatus] ?? '' }}">
            {{ $quotaStatusLabels[$displayStatus] ?? 'وضعیت نامشخص' }}
        </span>
    </header>

    <dl class="sf-quota-meta">
        <div><dt>شناسه درخواست</dt><dd dir="ltr">{{ $approval->uuid }}</dd></div>
        <div><dt>مشتری</dt><dd>{{ trim(($approval->customer?->first_name ?? '').' '.($approval->customer?->last_name ?? '')) ?: ($approval->customer?->company_name ?: '—') }}</dd></div>
        <div><dt>کد مشتری</dt><dd>{{ $faNumber($approval->customer_id) }}</dd></div>
        <div><dt>درخواست‌کننده</dt><dd>{{ $approval->requester?->name ?: '—' }}</dd></div>
        <div><dt>فروشنده</dt><dd>{{ $approval->seller?->name ?: '—' }}</dd></div>
        <div><dt>مدیر تأییدکننده</dt><dd>{{ $approval->approver?->name ?: '—' }}</dd></div>
        <div><dt>زمان ثبت درخواست</dt><dd>{{ \App\Support\JalaliDate::dateTime($approval->requested_at) }}</dd></div>
        <div><dt>پایان مهلت درخواست</dt><dd>{{ \App\Support\JalaliDate::dateTime($approval->expires_at) }}</dd></div>
        <div><dt>{{ $displayStatus === 'approved' ? 'مهلت ثبت نهایی' : 'زمان باقی‌مانده' }}</dt><dd>{{ $requestRemainingMinutes > 0 ? $faNumber($requestRemainingMinutes).' دقیقه' : 'مهلت پایان یافته' }}</dd></div>
        <div><dt>بازه سهمیه هفتگی</dt><dd>{{ $period ? \App\Support\JalaliDate::dateTime($period->starts_at).' تا '.\App\Support\JalaliDate::dateTime($period->ends_at) : 'اطلاعات دوره در دسترس نیست' }}</dd></div>
        <div><dt>زمان ثبت مبنای موجودی</dt><dd>{{ $period ? \App\Support\JalaliDate::dateTime($period->captured_at) : '—' }}</dd></div>
        <div><dt>نوع ثبت مبنا</dt><dd>{{ $captureReasons[$period->capture_reason ?? ''] ?? 'ثبت دوره' }}</dd></div>
        <div><dt>اعتبار مجوز پس از تأیید</dt><dd>{{ $approval->approval_expires_at ? \App\Support\JalaliDate::dateTime($approval->approval_expires_at) : 'حداکثر ۳۰ دقیقه یا پایان دوره' }}</dd></div>
    </dl>

    <section class="sf-quota-card">
        <div class="sf-quota-card__head">
            <h4>اقلام مشمول سهمیه</h4>
            <small>{{ $liveAssessment ? 'موجودی و مصرف به‌روز در زمان بازبینی' : 'تصویر ثبت‌شده هنگام ایجاد درخواست' }}</small>
        </div>
        <div class="sf-quota-item-list">
            @forelse($quotaItems as $item)
                @php
                    $requested = (int) ($item['requested'] ?? 0);
                    $used = (int) ($item['used'] ?? 0);
                    $lowStockExempt = ($item['low_stock_exempt'] ?? false) === true;
                    $normalRemaining = (int) ($item['normal_remaining'] ?? 0);
                    $excess = max(0, $requested - $normalRemaining);
                    $resultLabels = [
                        'approval_required' => 'نیازمند تأیید مدیر',
                        'absolute_limit' => 'نیازمند تأیید مدیر اجرایی',
                        'stock' => 'موجودی ناکافی',
                        'normal' => 'در محدوده عادی',
                    ];
                @endphp
                <article class="sf-quota-item">
                    <div class="sf-quota-item__head">
                        <div>
                            <strong>{{ $item['product'] ?? '—' }}</strong>
                            <small>{{ $item['variant'] ?? '—' }} · <span dir="ltr">{{ $item['code'] ?? '' }}</span></small>
                        </div>
                        <span class="sf-quota-status {{ ($item['result'] ?? '') === 'approval_required' ? 'is-pending' : ((($item['result'] ?? '') === 'absolute_limit' || ($item['result'] ?? '') === 'stock') ? 'is-rejected' : 'is-approved') }}">
                            {{ $resultLabels[$item['result'] ?? ''] ?? '—' }}
                        </span>
                    </div>
                    <dl class="sf-quota-item-metrics">
                        <div><dt>مبنای هفتگی</dt><dd>{{ $faNumber($item['base_quantity'] ?? 0) }}</dd></div>
                        <div><dt>مصرف قبلی</dt><dd>{{ $faNumber($used) }}</dd></div>
                        <div><dt>تعداد درخواستی</dt><dd>{{ $faNumber($requested) }}</dd></div>
                        @if($lowStockExempt)
                            <div><dt>سهمیه هفتگی</dt><dd>معاف به دلیل موجودی کم هنگام بررسی</dd></div>
                        @else
                            <div><dt>مازاد بر سهمیه عادی</dt><dd>{{ $faNumber($excess) }}</dd></div>
                        @endif
                        <div><dt>مصرف پس از درخواست</dt><dd>{{ $faNumber($used + $requested) }}</dd></div>
                        @unless($lowStockExempt)
                            <div><dt>سقف عادی</dt><dd>{{ $faNumber($item['normal_cap'] ?? 0) }}</dd></div>
                            <div><dt>سقف مدیر فروش ۵۰٪</dt><dd>{{ $faNumber($item['absolute_cap'] ?? 0) }}</dd></div>
                        @endunless
                        <div class="is-stock"><dt>{{ $liveAssessment ? 'موجودی فعلی قابل فروش' : 'موجودی قابل فروش زمان درخواست' }}</dt><dd>{{ $faNumber($item['available_stock'] ?? 0) }}</dd></div>
                    </dl>
                </article>
            @empty
                <p class="sf-empty">اطلاعات اقلام سهمیه موجود نیست.</p>
            @endforelse
        </div>
        @if(!$liveAssessment && $displayStatus === 'pending')
            <p class="sf-quota-note">دریافت موجودی زنده ممکن نشد؛ مقادیر از تصویر زمان ثبت درخواست نمایش داده شده‌اند. پیش از صدور کد و تأیید، سرور شرایط را دوباره بررسی می‌کند.</p>
        @endif
    </section>

    <section class="sf-quota-card">
        <h4>تصویر کامل اقلام پیش‌فاکتور <small>(فقط جهت بررسی)</small></h4>
        @if(!empty($approval->document_snapshot[0]['proposed']))
            <p class="sf-quota-note">این اقلام تغییرات پیشنهادی فروشنده برای پیش‌فاکتور برگشتی هستند. پس از تأیید شما، فروشنده باید همین اقلام و تعدادها را ثبت نهایی کند.</p>
        @endif
        <div class="sf-table-wrap">
            <table class="sf-table sf-quota-document-table">
                <thead><tr><th>کالا</th><th>تنوع / کد</th><th>انبار</th><th>تعداد</th></tr></thead>
                <tbody>
                    @forelse(($approval->document_snapshot ?? []) as $item)
                        <tr>
                            <td>{{ $item['product'] ?? '—' }}</td>
                            <td>{{ $item['variant'] ?? '—' }} <small dir="ltr">{{ $item['code'] ?? '' }}</small></td>
                            <td>{{ $item['warehouse'] ?? '—' }}</td>
                            <td>{{ $faNumber($item['quantity'] ?? 0) }}</td>
                        </tr>
                    @empty
                        <tr><td colspan="4">تصویر اقلام در دسترس نیست.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </section>

    <section class="sf-quota-card">
        <h4>دلیل درخواست فروشنده</h4>
        <p class="sf-quota-reason">{{ $approval->reason }}</p>
        @if($approval->decision_reason)
            <h4 class="sf-quota-subheading">دلیل تصمیم مدیر</h4>
            <p class="sf-quota-reason">{{ $approval->decision_reason }}</p>
        @endif
    </section>

    <section class="sf-quota-card">
        <h4>وضعیت پیامک‌های اطلاع‌رسانی</h4>
        <div class="sf-table-wrap">
            <table class="sf-table sf-quota-delivery-table">
                <thead><tr><th>رویداد</th><th>وضعیت</th><th>تلاش</th><th>زمان ارسال</th><th>پیگیری</th><th></th></tr></thead>
                <tbody>
                    @forelse($deliveries as $delivery)
                        <tr>
                            <td>{{ ['request' => 'اعلان درخواست به مدیر', 'decision_approved' => 'اعلان تأیید به فروشنده', 'decision_rejected' => 'اعلان رد به فروشنده'][$delivery->event_type] ?? 'پیامک اطلاع‌رسانی' }}</td>
                            <td>{{ ['pending' => 'در صف', 'sent' => 'پذیرفته‌شده توسط سامانه پیامک', 'failed' => 'ناموفق', 'skipped' => 'بایگانی بدون ارسال'][$delivery->status] ?? 'نامشخص' }}</td>
                            <td>{{ $faNumber($delivery->attempts) }}</td>
                            <td>{{ $delivery->sent_at ? \App\Support\JalaliDate::dateTime($delivery->sent_at) : '—' }}</td>
                            <td>@if($delivery->status === 'skipped')این پیامک دیگر قابل ارسال نیست.@elseif($delivery->last_error){{ $delivery->status === 'failed' ? 'تنظیمات پیامک و شماره گیرنده بررسی شود.' : 'در انتظار تلاش مجدد' }}@else — @endif</td>
                            <td>
                                @if($delivery->status === 'failed' && $expectedDeliveryEvent === $delivery->event_type)
                                    <button type="button" class="sf-button sf-button--small" data-sq-retry-sms data-outbox-id="{{ $delivery->id }}" data-url="{{ route('commercial.sales-activity.quota-requests.sms.retry', [$approval->uuid, $delivery->id]) }}">ارسال مجدد</button>
                                @endif
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="6">پیامک اطلاع‌رسانی ثبت نشده است.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </section>

    <section class="sf-quota-card" data-sq-history>
        <h4>سوابق درخواست</h4>
        @if($history->isNotEmpty())
            <ol class="sf-quota-history">
                @foreach($history as $event)
                    <li>
                        <div>
                            <strong>{{ $historyLabels[$event->action] ?? 'رویداد ثبت‌شده' }}</strong>
                            <small>{{ $event->user?->name ?: 'سامانه' }} · {{ \App\Support\JalaliDate::dateTime($event->occurred_at) }}</small>
                        </div>
                        @if($event->description)<p>{{ str_replace('OTP', 'کد یک‌بارمصرف', $event->description) }}</p>@endif
                    </li>
                @endforeach
            </ol>
        @else
            <p class="sf-quota-muted">هنوز رویداد دیگری برای این درخواست ثبت نشده است.</p>
        @endif
    </section>

    @if($displayStatus === 'pending' && $approval->requiresExecutive())
        @if($approval->executive_id)
            <p class="sf-quota-muted">در انتظار تصمیم مهندس دست‌آموز</p>
        @else
            <a class="sf-button sf-primary" href="{{ route('commercial.special-sales.index', ['request'=>$approval->uuid]) }}">بررسی و ارجاع فروش ویژه</a>
        @endif
    @elseif($displayStatus === 'pending')
        <div class="sf-quota-actions" data-sq-actions>
            <section class="sf-quota-otp-box">
                <h4>تأیید با کد پیامکی</h4>
                <p class="sf-quota-muted">کد فقط به شمارهٔ ثبت‌شدهٔ مدیر پیامک می‌شود و تا ۵ دقیقه اعتبار دارد.</p>
                <button type="button" class="sf-button sf-primary" data-sq-send-otp @disabled($otpBlocked || $resendIn > 0)>{{ $otpSent ? 'ارسال مجدد کد' : 'ارسال کد یک‌بارمصرف' }}</button>
                <p class="sf-quota-otp-status" id="sq-otp-status" data-sq-otp-status aria-live="polite">{{ $otpStatusLabel }}</p>
                <small class="sf-quota-resend-hint" data-sq-resend-hint hidden></small>
                <label>کد شش‌رقمی
                    <input type="text" inputmode="numeric" pattern="[0-9۰-۹٠-٩]{6}" maxlength="6" autocomplete="one-time-code" aria-describedby="sq-otp-status" dir="ltr" class="sf-quota-code" data-sq-code @disabled(!$otpSent)>
                </label>
                <button type="button" class="sf-button sf-success" data-sq-approve disabled>تأیید درخواست با کد پیامکی</button>
                <button type="button" class="sf-quota-check-code" data-sq-check-code data-url="{{ route('commercial.sales-activity.quota-requests.show', $approval->uuid) }}">بررسی وضعیت کد بدون ارسال مجدد</button>
            </section>

            <section class="sf-quota-reject-box">
                <h4>رد درخواست</h4>
                <p class="sf-quota-muted">برای رد درخواست، ثبت دلیل الزامی است.</p>
                <label>دلیل رد
                    <textarea rows="4" placeholder="حداقل ۵ نویسه" maxlength="1500" data-sq-reject-reason></textarea>
                </label>
                <button type="button" class="sf-button sf-danger" data-sq-reject>رد درخواست</button>
            </section>
        </div>
    @else
        <p class="sf-quota-feedback is-muted" aria-live="polite">این درخواست در وضعیت «{{ $quotaStatusLabels[$displayStatus] ?? 'نامشخص' }}» است و امکان تصمیم جدید ندارد.</p>
    @endif
    <p class="sf-quota-feedback" data-sq-feedback role="status" aria-live="polite" hidden></p>
    <div data-sq-reload hidden>
        <a class="sf-button" data-sf-open href="{{ route('commercial.sales-activity.quota-requests.show', $approval->uuid) }}">مشاهده آخرین وضعیت درخواست</a>
    </div>
</section>
