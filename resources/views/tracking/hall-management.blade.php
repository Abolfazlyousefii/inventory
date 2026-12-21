<!doctype html>
<html lang="fa" dir="rtl">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex,nofollow,noarchive">
    <meta name="referrer" content="no-referrer">
    <meta name="hall-data-url" content="{{ $dataUrl }}">
    <meta name="hall-history-url" content="{{ route('hall.history', absolute: false) }}">
    <meta name="hall-unlock-url" content="{{ route('hall.unlock', absolute: false) }}">
    <meta name="hall-refresh-seconds" content="{{ $refreshSeconds }}">
    <title>نبض آریا | داشبورد مدیریتی</title>
    <link rel="icon" type="image/x-icon" href="{{ asset('favicon.ico') }}?v=arya-circle">
    <link rel="stylesheet" href="{{ asset('hall-management/dashboard.css') }}?v={{ filemtime(public_path('hall-management/dashboard.css')) }}">
    <script type="module" src="{{ asset('hall-management/dashboard.js') }}?v={{ filemtime(public_path('hall-management/dashboard.js')) }}"></script>
@if(config('hall_display.correspondence_enabled'))
    <meta name="hall-letters-url" content="{{ route('hall.correspondence', absolute: false) }}">
    <link rel="stylesheet" href="{{ asset('hall-management/correspondence.css') }}?v={{ filemtime(public_path('hall-management/correspondence.css')) }}">
    <script type="module" src="{{ asset('hall-management/correspondence.js') }}?v={{ filemtime(public_path('hall-management/correspondence.js')) }}"></script>
    @endif
</head>
<body>
<main class="dashboard" id="hall-dashboard" data-active-tab="orders">
    <aside class="dashboard-sidebar" aria-label="خلاصهٔ مدیریت امروز">
    <header class="masthead">
        <div class="brand"><span class="brand-mark" aria-hidden="true">آ</span><div><h1>نبض آریا</h1><p>مدیریت زندهٔ فروش و عملیات</p></div></div>
        <div class="masthead-end"><div class="connection" id="connection" data-state="loading" role="status"><span class="connection-dot"></span><span id="connection-label">در حال دریافت اطلاعات</span></div><time id="wall-clock"></time><button class="header-button" id="fullscreen" type="button">تمام‌صفحه</button><form method="get" action="{{ route('hall.unlock') }}"><button type="submit" class="header-button">قفل نمایشگر</button></form></div>
    </header>
    @if(config('hall_display.correspondence_enabled'))
    <nav class="hall-tabs" role="tablist" aria-label="جریان‌های آریا">
        <button type="button" role="tab" id="hall-tab-orders" aria-controls="hall-orders-panel" aria-selected="true" data-hall-tab="orders">جریان فاکتورها</button>
        <button type="button" role="tab" id="hall-tab-letters" aria-controls="hall-letters-panel" aria-selected="false" tabindex="-1" data-hall-tab="correspondence">جریان مکاتبات</button>
        <button type="button" role="tab" id="hall-tab-cny" aria-controls="hall-cny-panel" aria-selected="false" tabindex="-1" data-hall-tab="cny">مدیریت قیمت یوان</button>
    </nav>
    <section id="letters-rail" hidden><span class="rail-eyebrow">مکاتبات کل شرکت</span><h2>از ارسال تا نتیجه</h2><p>وضعیت گردش شرکت و پیگیری اقدام‌های باز.</p></section>
    @endif
    <section data-orders-only class="metrics" aria-label="عملکرد امروز؛ همهٔ مبلغ‌ها به ریال">
        <button type="button" class="metric" data-report="sales"><span>فروش قطعی امروز</span><div><strong id="sales-amount">—</strong><small>ریال</small></div><small id="sales-count">—</small></button>
        <button type="button" class="metric" data-report="finance"><span>وصول نقد و واریز امروز</span><div><strong id="cash-amount">—</strong><small>ریال</small></div><small>مستقل از تاریخ صدور فاکتور</small></button>
        <button type="button" class="metric" data-report="finance"><span>چک دریافت‌شدهٔ امروز</span><div><strong id="cheque-amount">—</strong><small>ریال</small></div><small id="cheque-count">—</small></button>
        <div class="metric metric-month" aria-label="فاکتورهای صادرشده ماه شمسی جاری"><span>فاکتورهای صادرشده این ماه</span><div><strong id="month-invoice-count">—</strong><small>فاکتور</small></div><small id="month-jalali">ماه شمسی جاری</small></div>
    </section>
    <nav data-orders-only class="management-nav" aria-label="گزارش‌های مدیریت">
        <span class="management-nav-label">گزارش‌های مدیریت</span>
        <button type="button" data-report="sales">فروش و فروشندگان <span>↗</span></button>
        <button type="button" data-report="finance">مالی و وصول <span>↗</span></button>
        <button type="button" data-report="warehouse">عملکرد انبار <span>↗</span></button>
        <button type="button" data-report="reapproval">تأیید مجدد مالی <span>↗</span></button>
        <button type="button" data-report="shipping">ارسال بار <span>↗</span></button>
        <a href="{{ route('warehouse.stock-flow.index') }}" target="_blank" rel="noopener noreferrer">موجودی و گردش کالا <span>↗</span></a>
        <a href="{{ url('/vouchers/section/return-from-sale') }}" target="_blank" rel="noopener noreferrer">برگشتی و اصلاحات <span>↗</span></a>
        <button type="button" class="attention-report" data-report="attention">نیازمند توجه <span id="attention-count">—</span></button>
    </nav>
    <div data-orders-only class="board-controls"><span id="last-updated">هنوز به‌روز نشده</span><button type="button" id="pause" aria-pressed="false">توقف مرور</button><button type="button" id="next">ردیف بعد ↓</button></div>
    <div data-orders-only class="event-bar" aria-live="polite"><span class="event-label">آخرین تغییر</span><span id="event-text">در انتظار اطلاعات</span></div>
    <footer data-orders-only class="page-footer"><span>شمارنده: ساعت:دقیقه:ثانیه · کل: از ثبت اولیه</span><span>قلم: ردیف کالا · زمان نامشخص: — · قرمز: تأخیر از حد تعیین‌شده</span></footer>
    </aside>
    <section class="operations" id="hall-orders-panel" @if(config('hall_display.correspondence_enabled')) role="tabpanel" aria-labelledby="hall-tab-orders" @endif aria-label="سفارش‌های در جریان">
        <div class="operations-heading"><h2>جریان سفارش‌ها <span id="document-total">—</span></h2><span class="rotation-label">مرور هر ۲ ثانیه · مبلغ‌ها به ریال</span></div>
        <div class="connection-alert" id="connection-alert" role="alert" hidden></div>
        <div class="board" id="board" aria-label="پنج صف سفارش‌ها">
            @foreach (['reserved' => 'رزرو فعال', 'finance' => 'صف مالی', 'warehouse' => 'صف انبار', 'reapproval' => 'تأیید مجدد مالی', 'shipping' => 'صف ارسال'] as $key => $label)
            <section class="lane lane-{{ $key }}" data-stage="{{ $key }}" aria-label="{{ $label }}">
                <header class="lane-heading"><h3>{{ $label }}</h3><strong data-count>—</strong></header>
                <div class="lane-summary"><span>میانگین انتظار</span><span data-average>—</span></div>
                <div class="lane-window"><div class="lane-track"></div><p class="lane-empty">در حال دریافت…</p></div>
                <footer class="lane-footer"><span data-visible></span><span data-rotation></span></footer>
            </section>
            @endforeach
        </div>
    </section>
    @if(config('hall_display.correspondence_enabled'))
    <section class="hall-letters" id="hall-letters-panel" role="tabpanel" aria-labelledby="hall-tab-letters" hidden>
        <header class="letters-heading"><div><span class="rail-eyebrow">گردش مکاتبات کل شرکت</span><h2>مکاتبات در یک نگاه</h2></div><div class="letters-refresh"><span id="letters-freshness" role="status">با ورود به این تب، اطلاعات دریافت می‌شود.</span><button type="button" id="letters-retry" class="header-button">به‌روزرسانی</button></div></header>
        <nav class="letters-view-nav" aria-label="نمای مکاتبات"><div><button type="button" id="letters-show-overview" aria-pressed="true">وضعیت و مسئولان</button><button type="button" id="letters-show-followup" aria-pressed="false">پیگیری و آخرین گردش‌ها</button><button type="button" id="letters-show-list" aria-pressed="false">همه مکاتبات <span id="letters-total">—</span></button></div><span class="letters-scope">گردش کل شرکت · به‌روزرسانی خودکار</span></nav>
        <section class="letters-stats" aria-label="خلاصه مکاتبات شرکت">
            <button type="button" data-letter-filter="open"><span>نامه‌های باز</span><strong id="letters-open">—</strong><small>مشاهده نامه‌ها ←</small></button>
            <button type="button" data-letter-filter="pending"><span>در انتظار اقدام</span><strong id="letters-pending">—</strong><small>نیازمند اقدام گیرندگان</small></button>
            <button type="button" data-letter-filter="overdue"><span>مهلت گذشته</span><strong id="letters-overdue">—</strong><small>اولویت پیگیری</small></button>
            <button type="button" data-letter-filter="closed"><span>مختومه</span><strong id="letters-closed">—</strong><small>گردش پایان‌یافته</small></button>
        </section>
        <p id="letters-error" role="alert" hidden></p>
        <section id="letters-overview" class="letters-overview-grid" aria-label="نمای مدیریتی مکاتبات">
            <article class="overview-panel distribution-panel"><header><div><span class="panel-eyebrow">وضعیت گردش</span><h3>مکاتبات در چه مرحله‌ای هستند؟</h3></div><span class="panel-tag">تمام نامه‌ها</span></header><div class="distribution-layout"><div class="letter-donut" id="letters-donut" role="img" aria-label="در حال دریافت وضعیت نامه‌ها"><div><strong id="letters-donut-total">—</strong><span>نامه ارسال‌شده</span></div></div><div id="letters-distribution" class="letter-legend"></div></div></article>
            <article class="overview-panel owners-panel"><header><div><span class="panel-eyebrow">مسئول اقدام</span><h3>اقدام‌های باز بر عهدهٔ چه کسانی است؟</h3></div></header><div class="owner-legend"><span><i></i>اقدام باز</span><span><i></i>مهلت گذشته</span></div><div id="letters-owners" class="letters-owner-bars"></div><p class="panel-note">تا ۸ مسئول با بیشترین نامهٔ باز؛ یک نامه ممکن است چند مسئول داشته باشد.</p></article>
            <article class="overview-panel attention-panel" hidden><header><div><span class="panel-eyebrow">اولویت مدیریت</span><h3>نیازمند پیگیری</h3></div><button type="button" class="panel-link" data-letter-filter="overdue">مهلت‌گذشته‌ها ←</button></header><div id="letters-attention" class="overview-rows"></div><p class="panel-note">مهلت‌گذشته‌ها، سپس اولویت نامه و قدیمی‌ترین زمان ارسال.</p></article>
            <article class="overview-panel recent-panel" hidden><header><div><span class="panel-eyebrow">آخرین تغییرها</span><h3>جریان تازهٔ مکاتبات</h3></div><span class="live-dot-label">زنده</span></header><div id="letters-recent" class="overview-rows"></div><p class="panel-note">ارسال، ارجاع، پاسخ و تغییر وضعیت؛ مشاهدهٔ نامه به معنی اقدام نیست.</p></article>
        </section>
        <section id="letters-list" hidden aria-label="همه مکاتبات"><div class="letters-list-heading"><h3>فهرست مکاتبات</h3><button type="button" id="letters-clear-filters" class="panel-link">پاک کردن فیلترها</button></div><p id="letters-owner-label" class="letters-scope" hidden></p>
        <form class="letters-filters" id="letters-filters"><label>جستجو<input id="letters-search" type="search" placeholder="موضوع، شماره نامه یا نام شخص…" maxlength="100" autocomplete="off"></label><label>وضعیت<select id="letters-status"><option value="open">نامه‌های باز</option><option value="all">همه نامه‌ها</option><option value="pending">در انتظار اقدام</option><option value="reviewing">در حال بررسی</option><option value="answered">پاسخ داده‌شده</option><option value="completed">تکمیل‌شده</option><option value="closed">مختومه</option><option value="sent">ارسال‌شده</option><option value="overdue">مهلت گذشته</option></select></label><label>اولویت<select id="letters-priority"><option value="">همه اولویت‌ها</option><option value="normal">عادی</option><option value="important">مهم</option><option value="urgent">فوری</option><option value="directive">ابلاغی</option></select></label><input type="hidden" id="letters-owner" value=""></form>
        <div class="letters-count" id="letters-count" role="status"></div><div class="letters-feed" id="letters-feed" aria-busy="false"></div><nav class="letters-pagination" aria-label="صفحه‌بندی مکاتبات"><button type="button" id="letters-previous" disabled>صفحه قبل</button><span id="letters-page">صفحه ۱</span><button type="button" id="letters-next" disabled>صفحه بعد</button></nav>
        </section>
    </section>
    <section class="hall-cny-panel" id="hall-cny-panel" role="tabpanel" aria-labelledby="hall-tab-cny" hidden>
        <iframe class="hall-cny-frame" id="hall-cny-frame" title="مدیریت قیمت یوان" data-src="{{ url('/admin/cny-pricing') }}" loading="lazy" referrerpolicy="same-origin"></iframe>
    </section>
    <dialog id="letter-flow-dialog" aria-labelledby="letter-flow-title"><header class="letter-flow-heading"><h2 id="letter-flow-title">روند نامه</h2><button type="button" id="letter-flow-close">بستن ×</button></header><div id="letter-flow-summary"></div><h3>آخرین رویدادهای ثبت‌شده</h3><p id="letter-flow-status" role="status"></p><ol id="letter-flow-events"></ol><button type="button" id="letter-flow-more" hidden>رویدادهای قدیمی‌تر</button><p class="letters-scope">این نما فقط روند نامه را نشان می‌دهد؛ متن پاسخ‌ها و پیوست‌ها در کارتابل مکاتبات قرار دارند.</p></dialog>
    @endif
    <dialog id="management-report" aria-labelledby="management-report-title">
        <div class="report-heading"><div><span class="report-eyebrow">گزارش زندهٔ مدیریت</span><h2 id="management-report-title"></h2></div><button type="button" class="report-close" id="close-management-report">بازگشت به لایو ×</button></div>
        <p id="report-freshness" role="status"></p>
        <div id="management-report-content"></div>
        <footer class="report-links">
            <a data-full-report="sales" href="{{ route('finance.reports.sales-visitors') }}" target="_blank" rel="noopener noreferrer" hidden>گزارش کامل فروشندگان ↗</a>
            <a data-full-report="sales" href="{{ route('finance.reports.top-products') }}" target="_blank" rel="noopener noreferrer" hidden>تحلیل فروش و گردش موجودی ↗</a>
            <a data-full-report="finance" href="{{ route('finance.reports.receipts') }}" target="_blank" rel="noopener noreferrer" hidden>گزارش کامل دریافت‌ها و چک‌ها ↗</a>
            <a data-full-report="finance" href="{{ url('/preinvoice/drafts') }}" target="_blank" rel="noopener noreferrer" hidden>صف بررسی مالی ↗</a>
            <a data-full-report="warehouse" href="{{ url('/vouchers/sales/queue') }}" target="_blank" rel="noopener noreferrer" hidden>صف جمع‌آوری انبار ↗</a>
            <a data-full-report="shipping" href="{{ url('/warehouse/shipping') }}" target="_blank" rel="noopener noreferrer" hidden>صف ارسال بار ↗</a>
        </footer>
        <p class="report-access-note">گزارش‌های کامل در پنجرهٔ جدا و با حساب و دسترسی نرم‌افزار باز می‌شوند.</p>
    </dialog>
    <dialog id="document-detail"><div class="detail-heading"><h2>جزئیات سفارش</h2><button id="close-detail" type="button" aria-label="بستن جزئیات">×</button></div><dl id="detail-content"></dl><section class="detail-history" aria-label="تاریخچه انتقال سند"><h3 id="history-title">تاریخچه انتقال‌ها</h3><p id="history-status" role="status">در انتظار دریافت تاریخچه</p><ol id="history-events"></ol><button type="button" id="history-more" hidden>نمایش رویدادهای قدیمی‌تر</button><p class="history-note">تنها انتقال‌های ثبت‌شده نمایش داده می‌شوند؛ برای سوابق ناقص تعداد یا زمان فرضی ساخته نمی‌شود.</p></section><p>این نمایشگر فقط برای مشاهده است.</p></dialog>
</main>
</body>
</html>
