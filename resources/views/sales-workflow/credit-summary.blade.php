<section id="sw-credit-summary" class="sw-limit" aria-label="وضعیت اعتبار"
         data-checks="{{ (int) $credit['include_pending_cheques'] }}"
         @unless($manager)
             data-base-projected="{{ $credit['projected'] }}" data-prior-offset="{{ $credit['prior_offset'] ?? 0 }}" data-limit="{{ $credit['limit'] }}"
         @endunless
         data-has-rate="{{ (int) ($credit['rate'] > 0 && $credit['months'] > 0) }}"
         @if($manager) hidden @endif>
    <div class="sw-limit-head">
        <strong>{{ filled($credit['group']) ? 'اعتبار مشترک · '.$fa($credit['group']) : 'اعتبار مشتری' }} <small>ریال</small></strong>
        @if($credit['include_pending_cheques'])
            <small>با احتساب چک‌های وصول‌نشده · <bdi data-credit="pending">{{ $num($credit['pending']) }}</bdi> ریال</small>
        @endif
    </div>
    <dl>
        <div><dt>سقف اعتبار</dt><dd><bdi data-credit="limit">{{ $num($credit['limit']) }}</bdi></dd></div>
        <div><dt>استفاده‌شده</dt><dd><bdi data-credit="exposure">{{ $num($credit['exposure']) }}</bdi></dd></div>
        <div><dt>اعتبار باقی‌مانده</dt><dd><bdi data-credit="available">{{ $num($credit['available']) }}</bdi></dd></div>
        <div><dt>مصرف پس از صدور</dt><dd><bdi data-credit="projected">{{ $num($credit['projected']) }}</bdi></dd></div>
    </dl>
    <div class="sw-limit-terms" @if(!$open) hidden @endif>
        <span>ماندهٔ حساب‌باز
            @if($credit['months'] > 0) · {{ $num($credit['months']) }} ماه @endif
            @if($credit['rate'] > 0)
                · ماهانه {{ str_replace('.', '٫', $fa((float) $credit['rate'])) }}٪ {{ $credit['fee_mode'] === 'simple' ? 'ساده' : 'مرکب' }}
            @endif
        </span>
        @if($credit['rate'] > 0)
            <strong>کارمزد حساب‌باز <bdi data-credit="fee">{{ $num($plan['open_fee'] ?? 0) }}</bdi> ریال</strong>
        @else
            <strong>بدون کارمزد</strong>
        @endif
    </div>
    @unless($manager)
        <div role="status" class="sw-limit-status" @if(empty($credit['excess'])) hidden @endif>
            <strong>عبور از سقف اعتبار</strong>
            <span><bdi dir="ltr" data-credit="excess">{{ $num($credit['excess']) }}</bdi> ریال مازاد</span>
        </div>
    @endunless
</section>
