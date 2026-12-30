@php
    $quotaStatusLabels = [
        'pending' => 'در انتظار اقدام',
        'approved' => 'تأیید شده',
        'rejected' => 'رد شده',
        'expired' => 'منقضی شده',
        'cancelled' => 'لغو شده',
        'stale' => 'نیازمند درخواست جدید',
        'consumed' => 'ارسال شده',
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
    $otp = $approval->otpFor((int) auth()->id());
    $resendDelay = (int) config('sales-quota.otp_resend_seconds', 60);
    $burstLimit = (int) config('sales-quota.otp_max_sends', 3);
    $burstExpires = $otp->otp_last_sent_at ? $otp->otp_last_sent_at->timestamp + 900 : 0;
    $sendCount = $burstExpires > now()->timestamp ? (int) $otp->otp_send_count : 0;
    $resendIn = $sendCount >= $burstLimit
        ? max(0, $burstExpires - now()->timestamp)
        : max(0, ($otp->otp_last_sent_at?->timestamp ?? 0) + $resendDelay - now()->timestamp);
    $expectedDeliveryEvent = ['pending' => 'request', 'approved' => 'decision_approved', 'rejected' => 'decision_rejected'][$displayStatus] ?? '';
    $captureReasons = [
        'immediate_activation' => 'ثبت هنگام فعال‌سازی قانون',
        'scheduled' => 'ثبت ابتدای هفته',
        'scheduled_weekly' => 'ثبت ابتدای هفته',
        'manual_recovery' => 'بازیابی مدیریتی',
        'initial_activation' => 'ثبت هنگام فعال‌سازی قانون',
    ];
    $historyLabels = [
        'sales_quota_forwarded' => 'ارجاع به مدیر اجرایی',
        'sales_quota_requested' => 'درخواست ثبت شد',
        'sales_quota_sms_sent' => 'پذیرش پیامک اطلاع‌رسانی',
        'sales_quota_sms_pending' => 'تلاش مجدد خودکار',
        'sales_quota_sms_failed' => 'ارسال ناموفق پیامک اطلاع‌رسانی',
        'sales_quota_sms_skipped' => 'بایگانی پیامک اطلاع‌رسانی',
        'sales_quota_sms_retry' => 'درخواست ارسال مجدد پیامک',
        'sales_quota_otp_sent' => 'کد تأیید برای مدیر ارسال شد',
        'sales_quota_otp_delivery_failed' => 'ارسال کد تأیید ناموفق بود',
        'sales_quota_otp_failed' => 'تلاش ناموفق برای تأیید کد',
        'sales_quota_approved' => $approval->system_approved_at ? 'تأیید سیستمی' : 'درخواست توسط مدیر تأیید شد',
        'sales_quota_rejected' => 'درخواست توسط مدیر رد شد',
        'sales_quota_consumed' => 'مجوز هنگام ثبت رسمی مصرف شد',
        'sales_quota_cancelled' => 'درخواست لغو شد',
        'sales_quota_expired' => 'مهلت درخواست یا مجوز پایان یافت',
        'sales_quota_stale' => 'اطلاعات درخواست تغییر کرد',
    ];
    $otpBlocked = (int) $otp->otp_attempts >= (int) config('sales-quota.otp_max_attempts', 5);
    $otpLeft = $otpSent ? max(0, min($otp->otp_expires_at->timestamp, $approval->expires_at->timestamp) - now()->timestamp) : 0;
    $otpSent = $otpLeft > 0 && !$otpBlocked;
    $otpStatusLabel = match (true) {
        $otpBlocked => 'تعداد تلاش‌های ناموفق به حد مجاز رسیده است. از فروشنده بخواهید درخواست را لغو و دوباره ثبت کند.',
        $otpSent => 'آخرین کد پیامک‌شده را وارد کنید. با تکمیل شش رقم، دکمهٔ تأیید فعال می‌شود.',
        $otp->otp_delivery_status === 'pending' => 'ارسال هنوز تأیید نشده است. چند لحظه بعد وضعیت کد را بررسی کنید.',
        $otp->otp_delivery_status === 'failed' => 'ارسال قبلی ناموفق بود. برای فعال شدن کادر، کد جدید بگیرید.',
        $otp->otp_delivery_status === 'sent' && $otp->otp_expires_at?->isFuture() => 'کد قبلی در این پنجره قابل استفاده نیست. در همین پنجره کد جدید بگیرید.',
        $otp->otp_delivery_status === 'sent' => 'مهلت کد قبلی تمام شده است. کد جدید بگیرید.',
        default => 'کد تأیید به شمارهٔ ثبت‌شدهٔ شما پیامک می‌شود.',
    };
    $faNumber = [\App\Support\SalesActivityFormat::class, 'fa'];
    $money = [\App\Support\SalesActivityFormat::class, 'number'];
    $time = [\App\Support\SalesActivityFormat::class, 'dateTime'];
    $exceptions = $quotaItems->whereIn('result', ['approval_required','absolute_limit','stock']);
    $pending = $displayStatus === 'pending';
    $forward = $approval->requiresExecutive();
    $proposal = !empty($approval->document_snapshot[0]['proposed']);
    $canDecide = $pending && !$approval->executive_id && $liveAssessment
        && $exceptions->isNotEmpty() && !$exceptions->contains('result', 'stock');
    $customerName = $approval->customer?->display_name ?: ($approval->customer?->company_name ?: 'مشتری '.$approval->customer_id);
    $statusText = !$pending ? ($quotaStatusLabels[$displayStatus] ?? 'بسته شده')
        : ($approval->executive_id ? 'نزد مدیر اجرایی' : ($forward ? 'نیاز به ارجاع' : 'در انتظار بررسی'));
@endphp

<section
    class="sf-quota-detail"
    data-sf-fragment
    data-sq-root
    data-sq-request
    data-sq-uuid="{{ $approval->uuid }}"
    data-sq-version="{{ (int) $approval->version }}"
    @if($canDecide && !$systemApproval && !$forward)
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
    @endif
    data-sq-approve-url="{{ route('commercial.sales-activity.quota-requests.approve', $approval->uuid) }}"
    data-sq-reject-url="{{ route('commercial.sales-activity.quota-requests.reject', $approval->uuid) }}"
>
    <header class="sf-quota-detail__header">
        <div>
            <h3>{{ $faNumber($customerName) }}</h3>
            <p>پیش‌فاکتور <bdi>{{ $faNumber($documentNumber) }}</bdi> · {{ $approval->seller?->name ?: $approval->requester?->name ?: '—' }}</p>
        </div>
        <span data-sq-status class="sf-quota-status {{ $quotaStatusClasses[$displayStatus] ?? '' }}">{{ $statusText }}</span>
    </header>
    <div class="q-facts">
        @if($approval->order)
            <div><small>{{ $proposal ? 'مبلغ ذخیره‌شده' : 'مبلغ پیش‌فاکتور' }}</small><strong>{{ $money($approval->order->total_price) }} ریال</strong></div>
        @endif
        @if($pending || $displayStatus === 'approved')
            <div><small>{{ $pending ? 'مهلت بررسی' : 'مهلت ثبت نهایی' }}</small><strong><bdi dir="ltr">{{ $time($deadline) }}</bdi></strong></div>
        @elseif($approval->decided_by)
            <div><small>{{ $approval->system_approved_at ? 'تأیید سیستمی' : 'تصمیم‌گیرنده' }}</small><strong>{{ $approval->decidedBy?->name ?: '—' }}</strong></div>
        @endif
    </div>
    <div class="q-reasons">
        <p><strong>دلیل فروشنده</strong> {{ $faNumber($approval->reason) }}</p>
        @if($approval->forward_note)<p><strong>یادداشت ارجاع</strong> {{ $faNumber($approval->forward_note) }}</p>@endif
        @if($approval->decision_reason)<p><strong>دلیل تصمیم</strong> {{ $faNumber($approval->decision_reason) }}</p>@endif
    </div>
    @if($proposal)
        <p class="sf-quota-note">این تغییرات پیشنهادی فروشنده برای پیش‌فاکتور برگشتی است. پس از تأیید، فروشنده باید اقلام را ثبت نهایی کند.</p>
    @endif
    <section class="q-lines">
        <div class="sf-quota-card__head">
            <h4>{{ $faNumber($exceptions->count()) }} تنوع مازاد</h4>
            <small>{{ $liveAssessment ? 'موجودی فعلی قابل فروش' : 'موجودی زمان درخواست' }}</small>
        </div>
        <div class="sf-quota-item-list">
            @foreach($exceptions as $item)
                @php
                    $requested = (int) ($item['requested'] ?? 0);
                    $available = (int) ($item['available_stock'] ?? 0);
                    $allowed = (int) ($item['normal_available'] ?? $item['normal_remaining'] ?? 0);
                    $above = $item['result'] === 'absolute_limit';
                @endphp
                <article class="sf-quota-item">
                    <div class="sf-quota-item__head">
                        <div>
                            <strong>{{ $faNumber($item['product'] ?? '—') }}</strong>
                            <small>{{ $faNumber($item['variant'] ?? '—') }} · <bdi>{{ $faNumber($item['code'] ?? '') }}</bdi></small>
                        </div>
                        <span class="sf-quota-status {{ $above ? 'is-pending' : 'is-direct' }}">
                            {{ $item['result'] === 'stock' ? 'کسری موجودی' : ($above ? 'بیش از ۵۰٪' : 'تا ۵۰٪') }}
                        </span>
                    </div>
                    <dl class="sf-quota-item-metrics">
                        <div><dt>موجودی</dt><dd>{{ $faNumber($available) }}</dd></div>
                        <div><dt>مجاز عادی</dt><dd>{{ $faNumber($allowed) }}</dd></div>
                        <div class="q-requested"><dt>درخواست</dt><dd>{{ $faNumber($requested) }}</dd></div>
                        <div class="is-stock"><dt>پس از فروش</dt><dd>{{ $faNumber(max(0, $available - $requested)) }}</dd></div>
                    </dl>
                    <div class="q-used"><span>مصرف هفته {{ $faNumber($item['used'] ?? 0) }} از {{ $faNumber($item['base_quantity'] ?? 0) }} عدد</span>
                        <b>{{ $faNumber(max(0, $requested - $allowed)) }} عدد مازاد</b>
                    </div>
                </article>
            @endforeach
        </div>
    </section>
    @if($canDecide)
        <div class="sf-quota-actions" data-sq-actions>
            <section class="sf-quota-otp-box">
                @if($forward)
                    <label>یادداشت برای مدیر اجرایی (اختیاری)
                        <textarea rows="2" maxlength="1500" data-sq-forward-reason></textarea>
                    </label>
                    <button type="button" class="sf-button sf-primary" data-sq-forward data-url="{{ route('commercial.special-sales.decide', $approval->uuid) }}">تأیید و ارجاع به مهندس دست‌آموز</button>
                @elseif($systemApproval)
                    <button type="button" class="sf-button sf-primary" data-sq-system-approve>تأیید سیستمی</button>
                @else
                    <p class="sf-quota-otp-status" id="sq-otp-status" data-sq-otp-status aria-live="polite">{{ $otpStatusLabel }}</p>
                    <div class="q-otp-line">
                        <button type="button" class="sf-button sf-primary" data-sq-send-otp @disabled($otpBlocked || $resendIn > 0)>{{ $otpSent ? 'ارسال مجدد کد' : 'ارسال کد یک‌بارمصرف' }}</button>
                        <label class="q-code-label"><span class="visually-hidden">کد شش‌رقمی</span>
                            <input type="text" inputmode="numeric" pattern="[0-9۰-۹٠-٩]{6}" maxlength="6" autocomplete="one-time-code" aria-describedby="sq-otp-status" dir="ltr" class="sf-quota-code" data-sq-code @disabled(!$otpSent)>
                        </label>
                        <button type="button" class="sf-button sf-success" data-sq-approve disabled>تأیید با کد</button>
                    </div>
                    <small class="sf-quota-resend-hint" data-sq-resend-hint hidden></small>
                    <button type="button" class="sf-quota-check-code" data-sq-check-code data-url="{{ route('commercial.sales-activity.quota-requests.show', $approval->uuid) }}">بررسی وضعیت کد بدون ارسال مجدد</button>
                @endif
            </section>
            <details class="sf-quota-reject-box">
                <summary>رد درخواست</summary>
                <label>دلیل رد برای فروشنده
                    <textarea rows="2" placeholder="حداقل ۵ نویسه" maxlength="1500" data-sq-reject-reason></textarea>
                </label>
                <button type="button" class="sf-button sf-danger" data-sq-reject>ثبت رد درخواست</button>
            </details>
        </div>
    @elseif($pending && !$approval->executive_id)
        <p class="sf-quota-note">بررسی موجودی به نتیجه نرسید. پیش از تصمیم، وضعیت درخواست را دوباره بررسی کنید.</p>
    @endif
    <p class="sf-quota-feedback" data-sq-feedback role="status" aria-live="polite" hidden></p>
    <div data-sq-reload @if(!$pending || $canDecide || $approval->executive_id) hidden @endif>
        <a class="sf-button" data-sf-open href="{{ route('commercial.sales-activity.quota-requests.show', $approval->uuid) }}">مشاهده آخرین وضعیت درخواست</a>
    </div>
    <details class="q-fold">
        <summary>همهٔ اقلام پیش‌فاکتور <small>{{ $faNumber(count($approval->document_snapshot ?? [])) }} ردیف</small></summary>
        <div class="sf-table-wrap">
            <table class="sf-table sf-quota-document-table">
                <thead><tr><th>کالا</th><th>تنوع / کد</th><th>انبار</th><th>تعداد</th></tr></thead>
                <tbody>
                    @forelse(($approval->document_snapshot ?? []) as $item)
                        <tr>
                            <td>{{ $faNumber($item['product'] ?? '—') }}</td>
                            <td>{{ $faNumber($item['variant'] ?? '—') }} <small dir="ltr">{{ $faNumber($item['code'] ?? '') }}</small></td>
                            <td>{{ $item['warehouse'] ?? '—' }}</td>
                            <td>{{ $faNumber($item['quantity'] ?? 0) }}</td>
                        </tr>
                    @empty
                        <tr><td colspan="4">تصویر اقلام در دسترس نیست.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </details>
    <details class="q-fold">
        <summary>محاسبهٔ سهمیه و مشخصات درخواست</summary>
        <dl class="sf-quota-meta">
            <div><dt>شمارهٔ درخواست</dt><dd>{{ $faNumber($approval->id) }}</dd></div>
            <div><dt>کد مشتری</dt><dd>{{ $faNumber($approval->customer_id) }}</dd></div>
            <div><dt>درخواست‌کننده</dt><dd>{{ $approval->requester?->name ?: '—' }}</dd></div>
            <div><dt>مدیر فروش</dt><dd>{{ $approval->approver?->name ?: '—' }}</dd></div>
            <div><dt>زمان ثبت درخواست</dt><dd>{{ $time($approval->requested_at) }}</dd></div>
            <div><dt>پایان مهلت درخواست</dt><dd>{{ $time($approval->expires_at) }}</dd></div>
            <div><dt>بازه سهمیه هفتگی</dt><dd>{{ $period ? $time($period->starts_at).' تا '.$time($period->ends_at) : '—' }}</dd></div>
            <div><dt>زمان ثبت مبنای موجودی</dt><dd>{{ $period ? $time($period->captured_at) : '—' }} · {{ $captureReasons[$period->capture_reason ?? ''] ?? 'ثبت دوره' }}</dd></div>
            @if($approval->approval_expires_at)<div><dt>اعتبار مجوز پس از تأیید</dt><dd>{{ $time($approval->approval_expires_at) }}</dd></div>@endif
        </dl>
        @foreach($quotaItems as $item)
            <p class="q-limits">
                <strong>{{ $faNumber($item['variant'] ?? $item['product'] ?? '—') }} · {{ $faNumber($item['code'] ?? '') }}</strong>
                @if(!empty($item['low_stock_exempt']))
                    معاف به دلیل موجودی کم
                @else
                    سقف عادی {{ $faNumber($item['normal_cap'] ?? 0) }} · سقف مدیر فروش {{ $faNumber($item['absolute_cap'] ?? 0) }}
                @endif
                <br>مصرف قبلی {{ $faNumber($item['used'] ?? 0) }} · مصرف پس از درخواست {{ $faNumber(($item['used'] ?? 0) + ($item['requested'] ?? 0)) }} · موجودی {{ $faNumber($item['available_stock'] ?? 0) }}
            </p>
        @endforeach
    </details>
    <details class="q-fold" data-sq-history>
        <summary>سوابق درخواست</summary>
        @if($history->isNotEmpty())
            <ol class="sf-quota-history">
                @foreach($history as $event)
                    <li>
                        <div>
                            <strong>{{ $historyLabels[$event->action] ?? 'رویداد ثبت‌شده' }}</strong>
                            <small>{{ $event->user?->name ?: 'سامانه' }} · {{ $time($event->occurred_at) }}</small>
                        </div>
                        @if($event->description)<p>{{ str_replace('OTP', 'کد یک‌بارمصرف', $event->description) }}</p>@endif
                    </li>
                @endforeach
            </ol>
        @else
            <p class="sf-quota-muted">هنوز رویداد دیگری برای این درخواست ثبت نشده است.</p>
        @endif
    </details>
    <details class="q-fold">
        <summary>وضعیت پیامک‌ها @if($deliveries->contains('status','failed'))<small>ارسال ناموفق</small>@endif</summary>
        <div class="sf-table-wrap">
            <table class="sf-table sf-quota-delivery-table">
                <thead><tr><th>رویداد</th><th>وضعیت</th><th>تلاش</th><th>زمان ارسال</th><th>پیگیری</th><th></th></tr></thead>
                <tbody>
                    @forelse($deliveries as $delivery)
                        <tr>
                            <td>{{ ['request' => 'اعلان درخواست به مدیر', 'decision_approved' => 'اعلان تأیید به فروشنده', 'decision_rejected' => 'اعلان رد به فروشنده'][$delivery->event_type] ?? 'پیامک اطلاع‌رسانی' }}</td>
                            <td>{{ ['pending' => 'در صف', 'sent' => 'پذیرفته‌شده توسط سامانه پیامک', 'failed' => 'ناموفق', 'skipped' => 'بایگانی بدون ارسال'][$delivery->status] ?? 'نامشخص' }}</td>
                            <td>{{ $faNumber($delivery->attempts) }}</td>
                            <td>{{ $delivery->sent_at ? $time($delivery->sent_at) : '—' }}</td>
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
    </details>
</section>
