@extends('layouts.app')
@section('title', 'قیمت‌گذاری یوآنی')
@section('page-title', 'قیمت‌گذاری یوآنی')
@push('styles')
    <link rel="stylesheet" href="{{ asset('css/cny-pricing.css') }}?v=20261220-ui2">
@endpush
@push('scripts')
    <script defer src="{{ asset('js/cny-pricing-admin.js') }}?v=20261220-ui2"></script>
@endpush
@section('content')
@php
    $jalali = fn($dateTime) => $dateTime ? \App\Support\JalaliDate::dateTime(\Carbon\Carbon::parse($dateTime)->setTimezone('Asia/Tehran')) : '—';
    $dateOnly = fn($dateTime) => \App\Support\JalaliDate::date(\Carbon\Carbon::parse($dateTime, 'Asia/Tehran'));
    $cnyStatuses = [
        'stored'=>'دریافت موفق', 'unchanged'=>'نرخ بدون تغییر', 'not_requested'=>'درخواست نشده',
        'failed'=>'خطا', 'running'=>'در حال اجرا', 'applied'=>'اعمال تکمیل شد',
        'partial'=>'اعمال ناقص', 'deferred_disabled'=>'معوق؛ توقف کلی',
        'deferred_no_rate'=>'معوق؛ نرخ نامعتبر', 'interrupted'=>'اجرای قطع‌شده',
        'pending'=>'در انتظار انتقال', 'synced'=>'تأیید انتقال',
        'superseded'=>'جایگزین شده', 'not_publishable'=>'غیرقابل انتشار',
    ];
    $cnyReasons = ['scheduled'=>'زمان‌بندی روزانه', 'activation'=>'فعال‌سازی / ادامه معوق', 'manual'=>'اجرای دستی', 'manual_fetch'=>'دریافت دستی'];
    $skipLabels = [
        'paused'=>'قیمت‌گذاری کالا متوقف است', 'unknown_policy'=>'سیاست سود ناشناخته',
        'missing_basis'=>'مبنای یوآنی یا نرخ قبلی موجود نیست', 'missing_product'=>'کالا یافت نشد',
        'invalid_calculation'=>'محاسبه قیمت معتبر نبود', 'older_input'=>'ورودی قدیمی‌تر از نسخه فعال است',
        'below_threshold'=>'تغییر نرخ کمتر از آستانه است', 'already_applied'=>'این نرخ قبلاً اعمال شده',
        'unchanged_price'=>'قیمت نهایی تغییری نکرد',
    ];
    $historyLabels = [
        'buffer_bp'=>'ضریب اضافه (%)', 'default_margin'=>'سود پیش‌فرض خرید (%)',
        'rounding_mode'=>'روش گردکردن', 'rounding_step_rial'=>'گام گردکردن (تومان)',
        'threshold_rial'=>'آستانه تغییر نرخ (تومان)', 'auto_fetch'=>'دریافت خودکار نرخ',
        'auto_apply'=>'اعمال خودکار قیمت', 'max_rate_age_minutes'=>'حداکثر عمر نرخ نهایی (دقیقه)',
        'max_quote_age_minutes'=>'حداکثر عمر قیمت بازار (دقیقه)',
        'max_fx_age_hours'=>'حداکثر عمر مرجع USD/CNY (ساعت)',
        'max_spread_percent'=>'سقف اختلاف خرید و فروش (%)', 'max_change_percent'=>'سقف جهش نرخ (%)',
        'slots'=>'نوبت‌های روزانه', 'exceptions'=>'استثناهای تاریخ‌دار',
    ];
    $roundingLabels = ['ceil'=>'رو به بالا', 'nearest'=>'نزدیک‌ترین مضرب؛ نیم به بالا', 'floor'=>'رو به پایین'];
    $formatSetting = function ($key, $settingValue, $allSettings) use ($roundingLabels, $dateOnly) {
        if ($settingValue === null) return '—';
        if ($key === 'buffer_bp') return rtrim(rtrim(number_format($settingValue / 100, 2), '0'), '.');
        if (in_array($key, ['rounding_step_rial', 'threshold_rial'], true)) return number_format($settingValue / 10);
        if (is_bool($settingValue)) return $settingValue ? 'فعال' : 'غیرفعال';
        if ($key === 'rounding_mode') return $roundingLabels[$settingValue] ?? $settingValue;
        if ($key === 'slots') return implode('، ', array_map(fn($scheduleSlot) => $scheduleSlot['time'].' ('.($scheduleSlot['enabled'] ? 'فعال' : 'غیرفعال').')', $settingValue));
        if ($key === 'exceptions') {
            $slotTimes = array_column($allSettings['slots'] ?? [], 'time', 'id');
            return implode('، ', array_map(fn($exception) => $dateOnly($exception['date']).' / '.($slotTimes[$exception['slot_id']] ?? $exception['slot_id']).' ('.($exception['enabled'] ? 'فعال' : 'غیرفعال').')', $settingValue)) ?: '—';
        }
        return $settingValue;
    };
    $statusTone = fn($key) => in_array($key, ['stored','unchanged','applied','synced'], true) ? 'success'
        : (in_array($key, ['failed'], true) ? 'danger'
        : (in_array($key, ['partial','deferred_no_rate','pending','running'], true) ? 'warning' : 'muted'));
    $siteSynced = (int) ($siteTotals['synced'] ?? 0);
    $sitePending = (int) ($siteTotals['pending'] ?? 0);
    $siteFailed = (int) ($siteTotals['failed'] ?? 0);
    $siteSuperseded = (int) ($siteTotals['superseded'] ?? 0);
    $siteNotPublishable = (int) ($siteTotals['not_publishable'] ?? 0);
    $cnyFetchAvailable = (bool) config('nobitex.enabled');
    $cnyApplyAvailable = (bool) config('cny_pricing.enabled');
    $cnyFetchRunning = $cnyFetchAvailable && $settings['auto_fetch'];
    $cnyApplyRunning = $cnyApplyAvailable && $settings['auto_apply'];
    $cnyHasAutomation = $cnyFetchRunning || $cnyApplyRunning;
    $cnyTodayLabel = $dateOnly($tehran);
@endphp
<div class="cny-admin" dir="rtl">
    <header class="cny-header">
        <div class="cny-header__copy">
            <div class="cny-eyebrow">پیکربندی <span aria-hidden="true">/</span> قیمت‌گذاری</div>
            <h1>قیمت‌گذاری یوآنی</h1>
            <p>کنترل فرمول فروش و برنامه به‌روزرسانی خودکار قیمت کالاهای یوآنی.</p>
        </div>
        <div class="cny-header__actions">
            <div class="cny-version-chip">
                <span>نسخه تنظیمات</span><strong>{{ number_format($settings['version']) }}</strong>
                <span class="cny-version-chip__divider"></span>
                <span>فرمول</span><strong>{{ number_format($settings['formula_version']) }}</strong>
            </div>
            <a class="cny-button cny-button--quiet" href="{{ route('admin.cny-pricing.index') }}" aria-label="تازه‌سازی وضعیت صفحه">
                <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M20 7v5h-5M4 17v-5h5M5.6 9a7 7 0 0 1 11.7-2L20 12M4 12l2.7 5a7 7 0 0 0 11.7-2"/></svg>
                تازه‌سازی
            </a>
        </div>
    </header>

    @if(!$cnyFetchAvailable || !$cnyApplyAvailable || !$rate || $pending)
        <section class="cny-health" aria-label="موارد نیازمند بررسی">
            <div class="cny-health__icon" aria-hidden="true"><svg viewBox="0 0 24 24"><circle cx="12" cy="12" r="9"/><path d="M12 7v5m0 4h.01"/></svg></div>
            <div class="cny-health__body">
                <strong>وضعیت فعلی نیاز به توجه دارد</strong>
                <ul>
                    @if(!$rate)<li>نرخ معتبر در دسترس نیست؛ قیمت‌های قبلی حفظ می‌شوند.</li>@endif
                    @if(!$cnyFetchAvailable)<li>منبع نوبیتکس در زیرساخت خاموش است؛ دریافت جدید ممکن نیست.</li>@endif
                    @if(!$cnyApplyAvailable)<li>قیمت‌گذاری یوآنی در زیرساخت خاموش است؛ فعال‌سازی تنظیمات قیمت‌ها را تغییر نمی‌دهد.</li>@endif
                    @if($pending)<li>{{ number_format($pending) }} کالا در انتظار اعمال نسخه فرمول هستند.</li>@endif
                </ul>
            </div>
        </section>
    @endif

    <section class="cny-metrics" aria-label="وضعیت فعلی قیمت‌گذاری">
        <article class="cny-metric cny-metric--rate">
            <div class="cny-metric__top"><span>نرخ معتبر فعلی</span><span class="cny-metric__mark" aria-hidden="true"><svg viewBox="0 0 24 24"><path d="M4 17l5-5 4 3 7-8M15 7h5v5"/></svg></span></div>
            <strong class="cny-metric__main cny-metric__main--number">{{ $rate ? number_format($rate['rate_rial'] / 10, $rate['rate_rial'] % 10 ? 1 : 0) : 'نامعتبر / موجود نیست' }} @if($rate)<small>تومان / یوآن</small>@endif</strong>
            <small class="cny-metric__detail">{{ $rate ? $jalali($rate['quoted_at']) : 'نرخ معتبر در دسترس نیست' }}</small>
            @if($rate)<small class="cny-metric__detail">{{ $rate['sample'] ? 'نرخ نمونه آزمایشی؛ نه نرخ واقعی' : ($rate['estimated'] ? 'برآورد از USDT/IRT و مرجع USD/CNY' : 'منبع نرخ ثبت‌شده') }}</small>@endif
        </article>
        <article class="cny-metric cny-metric--automation">
            <div class="cny-metric__top"><span>وضعیت اجرای خودکار</span><span class="cny-metric__mark" aria-hidden="true"><svg viewBox="0 0 24 24"><path d="M3 12h4l3-7 4 14 3-7h4"/></svg></span></div>
            <strong class="cny-metric__main">{{ $cnyHasAutomation ? 'فعال' : 'متوقف' }}</strong>
            <div class="cny-metric__pills">
                <span class="cny-pill {{ $cnyFetchRunning ? 'cny-pill--success' : ($settings['auto_fetch'] ? 'cny-pill--warning' : 'cny-pill--muted') }}">دریافت: {{ !$settings['auto_fetch'] ? 'متوقف' : (config('nobitex.enabled') ? 'فعال' : 'منبع خاموش') }}</span>
                <span class="cny-pill {{ $cnyApplyRunning ? 'cny-pill--success' : ($settings['auto_apply'] ? 'cny-pill--warning' : 'cny-pill--muted') }}">اعمال: {{ !$settings['auto_apply'] ? 'متوقف' : (config('cny_pricing.enabled') ? 'فعال' : 'توقف زیرساخت') }}</span>
            </div>
            <small class="cny-metric__detail">کالاهای معوق فرمول: {{ number_format($pending) }}</small>
        </article>
        <article class="cny-metric">
            <div class="cny-metric__top"><span>نوبت بعدی</span><span class="cny-metric__mark" aria-hidden="true"><svg viewBox="0 0 24 24"><circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 2"/></svg></span></div>
            <strong class="cny-metric__main cny-metric__main--date">{{ $next && $cnyHasAutomation ? $jalali($next) : ($cnyHasAutomation ? 'نوبت فعالی نیست' : 'زمان‌بندی متوقف است') }}</strong>
            <small class="cny-metric__detail">بر اساس ساعت تهران و استثناهای روزانه</small>
        </article>
        <details class="cny-status-detail" id="cny-status-detail" open>
            <summary><span>جزئیات دریافت، اعمال و انتقال سایت</span><svg viewBox="0 0 24 24" aria-hidden="true"><path d="m6 9 6 6 6-6"/></svg></summary>
            <div class="cny-metric-detail-grid">
        <article class="cny-metric cny-metric--secondary">
            <div class="cny-metric__top"><span>آخرین دریافت موفق</span><span class="cny-metric__mark" aria-hidden="true"><svg viewBox="0 0 24 24"><path d="M12 3v12m-5-5 5 5 5-5M4 16v4h16v-4"/></svg></span></div>
            <strong class="cny-metric__main cny-metric__main--date">{{ $lastFetch ? $jalali($lastFetch) : 'هنوز ثبت نشده' }}</strong>
            <small class="cny-metric__detail">زمان واقعی دریافت منبع؛ نه زمان تغییر برنامه</small>
        </article>
        <article class="cny-metric cny-metric--secondary">
            <div class="cny-metric__top"><span>آخرین اعمال قیمت</span><span class="cny-metric__mark" aria-hidden="true"><svg viewBox="0 0 24 24"><path d="M5 12l4 4 10-10"/><rect x="3" y="3" width="18" height="18" rx="4"/></svg></span></div>
            <strong class="cny-metric__main cny-metric__main--date">{{ $lastApply ? $jalali($lastApply->updated_at) : 'هنوز ثبت نشده' }}</strong>
            <small class="cny-metric__detail">{{ $lastApply ? number_format((int) $lastApply->changed).' کالا تغییر کرد' : 'هنوز قیمت جدیدی اعمال نشده است' }} @if($lastApply)<span class="cny-pill cny-pill--{{ $lastApply->apply_status === 'partial' ? 'warning' : 'success' }}">{{ $lastApply->apply_status === 'partial' ? 'ناقص' : 'تکمیل' }}</span>@endif</small>
        </article>
        <article class="cny-metric cny-metric--secondary cny-metric--site" data-site-synced="{{ $siteSynced }}" data-site-pending="{{ $sitePending }}" data-site-failed="{{ $siteFailed }}">
            <div class="cny-metric__top"><span>انتقال قیمت به سایت</span><span class="cny-metric__mark" aria-hidden="true"><svg viewBox="0 0 24 24"><rect x="3" y="4" width="18" height="16" rx="3"/><path d="M3 9h18m-12 5h6"/></svg></span></div>
            <strong class="cny-metric__main cny-metric__main--number">{{ number_format($siteSynced) }} <small>تأییدشده</small></strong>
            <div class="cny-metric__pills">
                <span class="cny-pill {{ $sitePending ? 'cny-pill--warning' : 'cny-pill--muted' }}">انتظار: {{ number_format($sitePending) }}</span>
                <span class="cny-pill {{ $siteFailed ? 'cny-pill--danger' : 'cny-pill--muted' }}">خطا: {{ number_format($siteFailed) }}</span>
                @if($siteSuperseded)<span class="cny-pill cny-pill--muted">جایگزین‌شده: {{ number_format($siteSuperseded) }}</span>@endif
                @if($siteNotPublishable)<span class="cny-pill cny-pill--muted">غیرقابل انتشار: {{ number_format($siteNotPublishable) }}</span>@endif
            </div>
        </article>
            </div>
        </details>
    </section>

    <div class="cny-workspace" id="cny-workspace">
        <nav class="cny-nav" aria-label="بخش‌های قیمت‌گذاری" id="cny-nav">
            <a href="#cny-formula" aria-current="location"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M4 6h16M4 12h16M4 18h16"/><circle cx="8" cy="6" r="2"/><circle cx="15" cy="12" r="2"/><circle cx="10" cy="18" r="2"/></svg> تنظیمات</a>
            <a href="#cny-schedule"><svg viewBox="0 0 24 24" aria-hidden="true"><rect x="3" y="5" width="18" height="16" rx="3"/><path d="M7 3v4m10-4v4M3 10h18"/></svg> زمان‌بندی</a>
            <a href="#cny-preview"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M2 12s4-7 10-7 10 7 10 7-4 7-10 7-10-7-10-7Z"/><circle cx="12" cy="12" r="3"/></svg> پیش‌نمایش</a>
            <a href="#cny-run-history"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M4 19V5m0 14h16M8 15l4-5 4 3 4-6"/></svg> گزارش اجرا <span class="cny-nav__count">{{ number_format($runs->total()) }}</span></a>
            <a href="#cny-settings-history"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M3 12a9 9 0 1 1 2.6 6.4M3 12V6m0 6h6m3-5v5l4 2"/></svg> تاریخچه <span class="cny-nav__count">{{ number_format($history->total()) }}</span></a>
        </nav>
        <div class="cny-draft-banner" id="cny-nav-draft" role="status" hidden>تغییرات ذخیره نشده در بخش تنظیمات یا زمان‌بندی وجود دارد. <a href="#cny-preview" id="cny-return-preview">ادامه بررسی</a></div>
        <noscript><p class="cny-notice cny-notice--warning">برای پیش‌نمایش و فعال‌سازی تنظیمات، JavaScript مرورگر را فعال کنید.</p></noscript>
    <form id="cny-settings-form" class="cny-workflow" action="{{ route('admin.cny-pricing.update') }}" method="post" data-preview-url="{{ route('admin.cny-pricing.preview') }}" data-skip-labels="{{ json_encode($skipLabels, JSON_UNESCAPED_UNICODE) }}" data-today="{{ $cnyTodayLabel }}" data-fetch-available="{{ (int) $cnyFetchAvailable }}" data-apply-available="{{ (int) $cnyApplyAvailable }}">
        @csrf
        <input type="hidden" name="version" value="{{ $settings['version'] }}">
        <input type="hidden" name="preview_token" id="cny-preview-token">

        <section class="cny-panel" id="cny-formula" data-cny-panel aria-labelledby="cny-formula-heading">
            <header class="cny-section-heading">
                <span class="cny-section-number">۱</span>
                <div><h2 id="cny-formula-heading">فرمول عمومی و تنظیمات نرخ</h2><p>پارامترهایی که قیمت فروش کالاهای فعال یوآنی را تعیین می‌کنند.</p></div>
            </header>
            <div class="cny-automation" aria-label="کلیدهای کنترل خودکار">
                <div class="cny-control-card">
                    <div class="cny-control-card__copy"><label for="cny-auto-fetch">دریافت خودکار نرخ</label><p>در نوبت‌های فعال، نرخ جدید از منبع معتبر دریافت شود.</p></div>
                    <select class="form-select cny-state-select" id="cny-auto-fetch" name="auto_fetch" required>
                        <option value="1" @selected($settings['auto_fetch'])>فعال</option><option value="0" @selected(!$settings['auto_fetch'])>متوقف</option>
                    </select>
                    @if(!$cnyFetchAvailable)<small class="cny-control-card__note">منبع زیرساخت خاموش است؛ برای فعال‌کردن دریافت با مدیر IT هماهنگ کنید.</small>@endif
                </div>
                <div class="cny-control-card">
                    <div class="cny-control-card__copy"><label for="cny-auto-apply">اعمال خودکار قیمت</label><p>با نرخ معتبر، قیمت کالاهای مشمول بدون تأیید مجدد محاسبه شود.</p></div>
                    <select class="form-select cny-state-select" id="cny-auto-apply" name="auto_apply" required>
                        <option value="1" @selected($settings['auto_apply'])>فعال</option><option value="0" @selected(!$settings['auto_apply'])>متوقف</option>
                    </select>
                    @if(!$cnyApplyAvailable)<small class="cny-control-card__note">اعمال قیمت در زیرساخت خاموش است.</small>@endif
                </div>
            </div>
            <div class="cny-block-title"><h3>پارامترهای فروش</h3><span>واحد مبالغ: تومان</span></div>
            <div class="cny-formula-note">
                <span class="cny-formula-note__label">روش محاسبه (حاشیه سود)</span>
                <strong>مبلغ خرید یوآنی × نرخ یوآن × (۱ + ضریب اضافه ÷ ۱۰۰) ÷ (۱ − سود ÷ ۱۰۰)</strong>
                <small>گردکردن در پایان محاسبه انجام می‌شود. سود اختصاصی کالاهای قبلی محفوظ است؛ تغییر سود پیش‌فرض فقط روی خرید جدید اثر دارد.</small>
            </div>

            <div class="cny-field-grid">
                @foreach([
                    'buffer_percent'=>['label'=>'ضریب اضافه روی مبنای یوآن','help'=>'برای حذف این ضریب، مقدار صفر وارد کنید.','value'=>$settings['buffer_bp'] / 100,'min'=>0,'max'=>100,'step'=>'0.01','suffix'=>'٪'],
                    'default_margin'=>['label'=>'سود پیش‌فرض خرید جدید','help'=>'فقط مقدار اولیه خریدهای جدید را تعیین می‌کند.','value'=>$settings['default_margin'],'min'=>0.01,'max'=>99,'step'=>'0.01','suffix'=>'٪'],
                    'rounding_step_toman'=>['label'=>'گام گردکردن فروش','help'=>'مبلغ بر حسب تومان است؛ برای مثال ۱٬۰۰۰.','value'=>$settings['rounding_step_rial'] / 10,'min'=>1,'max'=>100000000,'step'=>1,'suffix'=>'تومان'],
                    'threshold_toman'=>['label'=>'حداقل تغییر نرخ برای بازقیمت‌گذاری','help'=>'اختلاف مطلق با آخرین نرخ اعمال‌شده هر کالا؛ افزایش و کاهش هر دو محاسبه می‌شوند.','value'=>$settings['threshold_rial'] / 10,'min'=>0,'max'=>10000000,'step'=>1,'suffix'=>'تومان / هر یوآن'],
                ] as $fieldName=>$fieldConfig)
                    <label class="cny-field" for="cny-{{ $fieldName }}">
                        <span class="cny-field__label">{{ $fieldConfig['label'] }}</span>
                        <span class="cny-field__control"><input id="cny-{{ $fieldName }}" name="{{ $fieldName }}" aria-describedby="cny-help-{{ $fieldName }}" type="number" dir="ltr" inputmode="decimal" value="{{ $fieldConfig['value'] }}" min="{{ $fieldConfig['min'] }}" max="{{ $fieldConfig['max'] }}" step="{{ $fieldConfig['step'] }}" required><span>{{ $fieldConfig['suffix'] }}</span></span>
                        <small id="cny-help-{{ $fieldName }}">{{ $fieldConfig['help'] }}</small>
                    </label>
                @endforeach
                <label class="cny-field" for="cny-rounding">
                    <span class="cny-field__label">روش گردکردن قیمت فروش</span>
                    <select class="form-select" id="cny-rounding" name="rounding_mode" required>
                        @foreach($roundingLabels as $mode=>$roundingLabel)<option value="{{ $mode }}" @selected($settings['rounding_mode'] === $mode)>{{ $roundingLabel }}</option>@endforeach
                    </select>
                    <small>روش انتخاب‌شده در پیش‌نمایش و محاسبه سرور یکسان است.</small>
                </label>
            </div>

            <details class="cny-advanced">
                <summary><span><strong>کنترل‌های پیشرفته اعتبار نرخ</strong><small>محدودیت‌های زمانی و تجاری منبع فعلی</small></span><span class="cny-advanced__toggle" aria-hidden="true"><svg viewBox="0 0 24 24"><path d="m6 9 6 6 6-6"/></svg></span></summary>
                <div class="cny-field-grid cny-field-grid--advanced">
                    @foreach([
                        'max_rate_age_minutes'=>['label'=>'حداکثر عمر نرخ نهایی یوآن','help'=>'نرخ قدیمی‌تر از این زمان برای محاسبه پذیرفته نمی‌شود.','max'=>10080,'suffix'=>'دقیقه'],
                        'max_quote_age_minutes'=>['label'=>'حداکثر عمر قیمت بازار','help'=>'زمان به‌روزرسانی دفتر سفارش منبع بازار.','max'=>30,'suffix'=>'دقیقه'],
                        'max_fx_age_hours'=>['label'=>'حداکثر عمر مرجع USD/CNY','help'=>'اعتبار نرخ مرجع تبدیل دلار به یوآن.','max'=>168,'suffix'=>'ساعت'],
                        'max_spread_percent'=>['label'=>'سقف اختلاف خرید و فروش منبع','help'=>'اگر فاصله قیمت خرید و فروش از این حد بیشتر باشد، نرخ رد می‌شود.','max'=>10,'suffix'=>'٪'],
                        'max_change_percent'=>['label'=>'سقف جهش نرخ نسبت به نرخ قبلی','help'=>'جهش خارج از این محدوده پذیرفته نمی‌شود.','max'=>100,'suffix'=>'٪'],
                    ] as $advancedName=>$advancedField)
                        <label class="cny-field" for="cny-{{ $advancedName }}">
                            <span class="cny-field__label">{{ $advancedField['label'] }}</span>
                            <span class="cny-field__control"><input id="cny-{{ $advancedName }}" name="{{ $advancedName }}" aria-describedby="cny-help-{{ $advancedName }}" type="number" dir="ltr" inputmode="numeric" value="{{ $settings[$advancedName] }}" min="1" max="{{ $advancedField['max'] }}" step="1" required><span>{{ $advancedField['suffix'] }}</span></span>
                            <small id="cny-help-{{ $advancedName }}">{{ $advancedField['help'] }}</small>
                        </label>
                    @endforeach
                </div>
                <p class="cny-advanced__footnote">نشانی سرویس، کلید API و سایر تنظیمات زیرساختی در این صفحه قابل تغییر نیستند. تغییر زمان‌بندی یا توقف دریافت، زمان منبع نرخ را تازه نمی‌کند.</p>
            </details>
        </section>

        <section class="cny-panel" id="cny-schedule" data-cny-panel aria-labelledby="cny-schedule-heading">
            <header class="cny-section-heading">
                <span class="cny-section-number">۲</span>
                <div><h2 id="cny-schedule-heading">برنامه روزانه و استثناهای یک‌روزه</h2><p>نوبت‌ها با ساعت تهران اجرا می‌شوند؛ برای تعطیلی یا تغییر موقت، استثنا ثبت کنید.</p></div>
            </header>
            <div class="cny-schedule-context"><span>امروز به وقت تهران: <strong>{{ $cnyTodayLabel }}</strong></span><span>استثنا فقط بر همان تاریخ اثر دارد. توقف کلی همیشه اولویت دارد.</span></div>
            <div class="cny-schedule-grid">
                <div class="cny-schedule-block">
                    <div class="cny-subheading"><div><h3>نوبت‌های روزانه</h3><p>برای حذف موقت یک نوبت، آن را غیرفعال کنید.</p></div><span class="cny-count" id="cny-slot-count">{{ count($settings['slots']) }} نوبت</span></div>
                    <div class="cny-slot-list" id="cny-slots">
                        @foreach($settings['slots'] as $i=>$scheduleSlot)
                            <div class="cny-slot-row">
                                <input type="hidden" name="slots[{{ $i }}][id]" value="{{ $scheduleSlot['id'] }}">
                                <label><span>ساعت اجرا</span><input class="form-control" aria-label="ساعت نوبت" type="time" dir="ltr" name="slots[{{ $i }}][time]" value="{{ $scheduleSlot['time'] }}" required></label>
                                <label><span>وضعیت</span><select class="form-select" aria-label="وضعیت روزانه" name="slots[{{ $i }}][enabled]"><option value="1" @selected($scheduleSlot['enabled'])>فعال</option><option value="0" @selected(!$scheduleSlot['enabled'])>غیرفعال</option></select></label>
                                <span class="cny-slot-tag">روزانه</span>
                            </div>
                        @endforeach
                    </div>
                    <button type="button" class="cny-button cny-button--add" id="cny-add-slot"><span aria-hidden="true">+</span> افزودن نوبت</button>
                    <p class="cny-helper">نوبت ثبت‌شده را می‌توانید غیرفعال کنید؛ نوبت جدید را تا قبل از ذخیره می‌توان حذف کرد. فعال‌کردن ساعت گذشته اجرای جبرانی فوری ایجاد نمی‌کند.</p>
                </div>
                <div class="cny-schedule-block cny-schedule-block--exceptions">
                    <div class="cny-subheading"><div><h3>استثناهای تاریخ‌دار</h3><p>فقط همان نوبت در همان تاریخ تغییر می‌کند.</p></div><span class="cny-count" id="cny-exception-count">{{ count($settings['exceptions']) }} استثنا</span></div>
                    <div class="cny-exception-list" id="cny-exceptions">
                        @foreach($settings['exceptions'] as $i=>$exception)
                            <div class="cny-exception-row">
                                <label><span>نوبت</span><select class="form-select" aria-label="نوبت استثنا" name="exceptions[{{ $i }}][slot_id]">@foreach($settings['slots'] as $scheduleSlot)<option value="{{ $scheduleSlot['id'] }}" @selected($scheduleSlot['id'] === $exception['slot_id'])>{{ $scheduleSlot['time'] }}</option>@endforeach</select></label>
                                <label><span>تاریخ شمسی</span><input class="form-control" type="text" data-jdp data-jdp-only-date dir="ltr" inputmode="numeric" autocomplete="off" aria-label="تاریخ شمسی" name="exceptions[{{ $i }}][date]" value="{{ $dateOnly($exception['date']) }}" maxlength="12" placeholder="۱۴۰۵/۰۹/۲۸" required></label>
                                <label><span>وضعیت این روز</span><select class="form-select" aria-label="وضعیت استثنا" name="exceptions[{{ $i }}][enabled]"><option value="1" @selected($exception['enabled'])>فعال</option><option value="0" @selected(!$exception['enabled'])>غیرفعال</option></select></label>
                                <button type="button" class="cny-icon-button cny-remove" aria-label="حذف استثنا">×</button>
                            </div>
                        @endforeach
                    </div>
                    <div class="cny-empty-inline" id="cny-exceptions-empty" @if(count($settings['exceptions'])) hidden @endif>هنوز استثنایی برای برنامه ثبت نشده است.</div>
                    <button type="button" class="cny-button cny-button--add" id="cny-add-exception"><span aria-hidden="true">+</span> افزودن استثنا</button>
                    <p class="cny-helper">تاریخ اولیه، روز باز شدن این صفحه است و قابل تغییر است. برای نوبت تازه، ابتدا تنظیمات را ذخیره کنید و سپس استثنا بسازید.</p>
                </div>
            </div>
        </section>

        <section class="cny-panel cny-panel--preview" id="cny-preview" data-cny-panel aria-labelledby="cny-preview-heading">
            <header class="cny-section-heading">
                <span class="cny-section-number">۳</span>
                <div><h2 id="cny-preview-heading">پیش‌نمایش و فعال‌سازی</h2><p>پیش از ذخیره، اثر تنظیمات جدید روی کالاهای مشمول را بررسی کنید.</p></div>
            </header>
            <div class="cny-preview-intro">
                <strong>پیش‌نمایش فقط خواندنی است.</strong>
                <span>هیچ قیمت، موجودی، سابقه قیمت یا نشانگر انتقال به سایت با این مرحله تغییر نمی‌کند.</span>
            </div>
            <div id="cny-preview-message" class="cny-preview-message" role="status" aria-live="polite" data-tone="neutral">برای مشاهده اثر تنظیمات، روی «محاسبه پیش‌نمایش» بزنید.</div>
            <div id="cny-preview-errors" class="cny-form-errors" role="alert" hidden><strong>لطفاً موارد زیر را بررسی کنید</strong><ul></ul></div>
            <div id="cny-preview-summary" class="cny-preview-summary" hidden>
                <div><span>کالاهای بررسی‌شده</span><strong id="cny-preview-checked">—</strong></div>
                <div><span>واجد شرایط محاسبه</span><strong id="cny-preview-eligible">—</strong></div>
                <div><span>کنار گذاشته‌شده</span><strong id="cny-preview-skipped">—</strong></div>
            </div>
            <details id="cny-preview-reasons" class="cny-advanced cny-preview-reasons" hidden><summary><span><strong>علت کنارگذاری کالاها</strong></span><span class="cny-advanced__toggle" aria-hidden="true"><svg viewBox="0 0 24 24"><path d="m6 9 6 6 6-6"/></svg></span></summary><ul id="cny-preview-reason-list"></ul></details>
            <p class="cny-helper" id="cny-preview-samples" hidden></p>
            <div id="cny-preview-results" class="cny-table-wrap" tabindex="0" role="region" aria-label="نمونه قیمت‌های پیش‌نمایش" hidden>
                <table class="cny-table cny-table--preview">
                    <thead><tr><th scope="col">کالا</th><th scope="col">فعلی (تومان)</th><th scope="col">پیشنهادی (تومان)</th><th scope="col">اختلاف (تومان)</th><th scope="col">اختلاف درصد</th></tr></thead>
                    <tbody id="cny-preview-rows"></tbody>
                </table>
            </div>
        </section>
        <div class="cny-actionbar" id="cny-actionbar">
            <div class="cny-actionbar__copy"><div class="cny-actionbar__title"><strong id="cny-draft-state" role="status" aria-live="polite">تنظیمات فعال فعلی</strong><button class="cny-button cny-button--text" type="button" id="cny-reset-button" disabled>بازنشانی</button></div><small id="cny-draft-hint">تغییرات فقط پس از پیش‌نمایش و فعال‌سازی اعمال می‌شوند.</small></div>
            <div class="cny-actionbar__buttons">
                <button class="cny-button cny-button--quiet" type="button" id="cny-preview-button">محاسبه پیش‌نمایش</button>
                <button class="cny-button cny-button--primary" type="submit" id="cny-save-button" disabled>ذخیره و فعال‌سازی</button>
            </div>
        </div>
    </form>

    <section class="cny-panel" id="cny-run-history" data-cny-panel aria-labelledby="cny-run-history-heading">
        <header class="cny-section-heading cny-section-heading--compact">
            <span class="cny-section-number">۴</span>
            <div><h2 id="cny-run-history-heading">وضعیت اجرا و انتقال به سایت</h2><p>انتقال فقط پس از تطبیق قیمت ذخیره‌شده در پایگاه داده سایت، تأیید می‌شود.</p></div>
        </header>
        <div class="cny-table-wrap" tabindex="0" role="region" aria-label="جدول گزارش اجرا">
            <table class="cny-table">
                <thead><tr><th scope="col">زمان و علت</th><th scope="col">اجراکننده</th><th scope="col">نسخه</th><th scope="col">نرخ منبع</th><th scope="col">دریافت</th><th scope="col">اعمال</th><th scope="col">بررسی / تغییر / کنارگذاری</th><th scope="col">انتقال سایت</th></tr></thead>
                <tbody>
                    @forelse($runs as $run)
                        @php($runSkipped = json_decode($run->skipped ?? '[]', true) ?: [])
                        <tr>
                            <td><strong>{{ $jalali($run->created_at) }}</strong><small class="cny-table__sub">{{ $cnyReasons[$run->reason] ?? $run->reason }}</small>@if($run->scheduled_minute)<small class="cny-table__sub">نوبت: {{ \App\Support\JalaliDate::dateTime(\Carbon\Carbon::parse($run->scheduled_minute, 'Asia/Tehran')) }}</small>@endif</td>
                            <td>{{ $run->actor_id ? ($run->actor_name ?? '#'.$run->actor_id) : 'سیستم' }}</td>
                            <td><span class="cny-version-cell">{{ $run->settings_version }} / {{ $run->formula_version }}</span></td>
                            <td>{{ $run->rate_rial ? number_format($run->rate_rial / 10).' تومان' : '—' }}<small class="cny-table__sub">{{ $jalali($run->rate_quoted_at) }} @if($run->rate_id) · #{{ $run->rate_id }} @endif</small></td>
                            <td><span class="cny-pill cny-pill--{{ $statusTone($run->fetch_status) }}">{{ $cnyStatuses[$run->fetch_status] ?? $run->fetch_status }}</span></td>
                            <td><span class="cny-pill cny-pill--{{ $statusTone($run->apply_status) }}">{{ $cnyStatuses[$run->apply_status] ?? $run->apply_status }}</span>@if($run->error_code)<small class="cny-table__error" dir="ltr">{{ $run->error_code }}</small>@endif</td>
                            <td><strong>{{ number_format((int) $run->checked) }} / {{ number_format((int) $run->changed) }} / {{ number_format(array_sum($runSkipped)) }}</strong>
                                @if($runSkipped)<details class="cny-row-details"><summary>جزئیات کنارگذاری</summary><div>@foreach($runSkipped as $skipKey=>$skipCount)<span>{{ $skipLabels[$skipKey] ?? $skipKey }}: {{ number_format($skipCount) }}</span>@endforeach</div></details>@endif
                            </td>
                            <td>@forelse($site->get($run->id, collect()) as $siteStatus)<div class="cny-site-line"><span class="cny-pill cny-pill--{{ $statusTone($siteStatus->site_sync_status) }}">{{ $cnyStatuses[$siteStatus->site_sync_status] ?? $siteStatus->site_sync_status }}</span><strong>{{ number_format($siteStatus->total) }}</strong></div>@empty<span class="cny-table__sub">هنوز نتیجه‌ای ثبت نشده</span>@endforelse</td>
                        </tr>
                    @empty
                        <tr><td colspan="8" class="cny-empty-table">هنوز اجرایی ثبت نشده است. اجرای خودکار پس از فعال‌سازی و رسیدن نوبت بعدی در این بخش نمایش داده می‌شود.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        <div class="cny-pagination">{{ $runs->fragment('cny-run-history')->links() }}</div>
    </section>

    <section class="cny-panel" id="cny-settings-history" data-cny-panel aria-labelledby="cny-settings-history-heading">
        <header class="cny-section-heading cny-section-heading--compact">
            <span class="cny-section-number">۵</span>
            <div><h2 id="cny-settings-history-heading">تاریخچه تغییر تنظیمات</h2><p>مقادیر قبلی و جدید، نسخه فرمول و شخص فعال‌کننده نگهداری می‌شوند.</p></div>
        </header>
        <div class="cny-table-wrap" tabindex="0" role="region" aria-label="جدول تغییرات تنظیمات">
            <table class="cny-table cny-table--history">
                <thead><tr><th scope="col">نسخه</th><th scope="col">فعال‌کننده</th><th scope="col">زمان</th><th scope="col">تغییرات</th></tr></thead>
                <tbody>
                    @forelse($history as $revision)
                        @php($beforeSettings = json_decode($revision->previous_settings, true) ?: [])
                        @php($afterSettings = json_decode($revision->settings, true) ?: [])
                        <tr>
                            <td><strong>نسخه {{ $revision->id }}</strong><small class="cny-table__sub">فرمول {{ $revision->formula_version }}</small></td>
                            <td>{{ $revision->actor_name ?? '#'.$revision->activated_by }}</td>
                            <td>{{ $jalali($revision->created_at) }}</td>
                            <td><details class="cny-row-details"><summary>مشاهده مقادیر قبل و بعد</summary><div class="cny-history-diff"><table class="cny-table cny-table--nested"><thead><tr><th scope="col">پارامتر</th><th scope="col">قبل</th><th scope="col">بعد</th></tr></thead><tbody>
                                @foreach($historyLabels as $historyKey=>$historyLabel)
                                    @if(($beforeSettings[$historyKey] ?? null) != ($afterSettings[$historyKey] ?? null))
                                        <tr><td>{{ $historyLabel }}</td><td>{{ $formatSetting($historyKey, $beforeSettings[$historyKey] ?? null, $beforeSettings) }}</td><td>{{ $formatSetting($historyKey, $afterSettings[$historyKey] ?? null, $afterSettings) }}</td></tr>
                                    @endif
                                @endforeach
                            </tbody></table></div></details></td>
                        </tr>
                    @empty
                        <tr><td colspan="4" class="cny-empty-table">تنظیمات اولیه از پیکربندی معتبر فعلی خوانده می‌شود؛ هنوز نسخه‌ای از پنل ذخیره نشده است.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        <div class="cny-pagination">{{ $history->fragment('cny-settings-history')->links() }}</div>
    </section>
    </div>
    <dialog id="cny-activation-dialog" class="cny-dialog" aria-labelledby="cny-dialog-title" aria-describedby="cny-dialog-copy">
        <div class="cny-dialog__body">
            <div class="cny-dialog__symbol" aria-hidden="true"><svg viewBox="0 0 24 24"><path d="M12 3 4 6v5c0 5 3 8 8 10 5-2 8-5 8-10V6l-8-3Z"/><path d="m9 12 2 2 4-5"/></svg></div>
            <h2 id="cny-dialog-title">فعال‌سازی تنظیمات جدید</h2>
            <p id="cny-dialog-copy">نسخه جدید ثبت می‌شود. اجرای لازم طبق اعتبار نرخ و کلیدهای کنترل خودکار انجام خواهد شد.</p>
            <ul id="cny-dialog-impact" class="cny-dialog__impact"></ul>
            <p class="cny-helper">سود ذخیره‌شده کالاهای قبلی، موجودی و اسناد تاریخی با این فعال‌سازی بازنویسی نمی‌شوند.</p>
            <div class="cny-dialog__actions"><button class="cny-button" type="button" id="cny-dialog-cancel" autofocus>بازگشت به بررسی</button><button class="cny-button cny-button--primary" type="button" id="cny-dialog-confirm">تأیید و فعال‌سازی</button></div>
        </div>
    </dialog>
</div>

<template id="cny-slot-template">
    <div class="cny-slot-row">
        <input type="hidden" data-name="id">
        <label><span>ساعت اجرا</span><input class="form-control" aria-label="ساعت نوبت" type="time" dir="ltr" data-name="time" required></label>
        <label><span>وضعیت</span><select class="form-select" aria-label="وضعیت روزانه" data-name="enabled"><option value="1">فعال</option><option value="0">غیرفعال</option></select></label>
        <button type="button" class="cny-icon-button cny-remove-new-slot" aria-label="حذف نوبت جدید">×</button>
    </div>
</template>
<template id="cny-exception-template">
    <div class="cny-exception-row">
        <label><span>نوبت</span><select class="form-select" aria-label="نوبت استثنا" data-name="slot_id">@foreach($settings['slots'] as $scheduleSlot)<option value="{{ $scheduleSlot['id'] }}">{{ $scheduleSlot['time'] }}</option>@endforeach</select></label>
        <label><span>تاریخ شمسی</span><input class="form-control" type="text" data-jdp data-jdp-only-date dir="ltr" inputmode="numeric" autocomplete="off" aria-label="تاریخ شمسی" data-name="date" value="{{ $dateOnly($tehran) }}" maxlength="12" placeholder="۱۴۰۵/۰۹/۲۸" required></label>
        <label><span>وضعیت این روز</span><select class="form-select" aria-label="وضعیت استثنا" data-name="enabled"><option value="0">غیرفعال</option><option value="1">فعال</option></select></label>
        <button type="button" class="cny-icon-button cny-remove" aria-label="حذف استثنا">×</button>
    </div>
</template>
@endsection
