<x-app-layout>
<x-slot name="title">سهمیه و حدود فروش کالا</x-slot>
@push('styles')
    @foreach (['warehouse-sales-limits', 'sales-limit-picker'] as $sheet)
        <link rel="stylesheet" href="{{ asset("css/$sheet.css") }}?v={{ filemtime(public_path("css/$sheet.css")) }}">
    @endforeach
@endpush
<div class="sl-app" id="sales-limits-app">
<div class="sl-main">
    <header class="page-heading">
        <div><h1>سهمیه و حدود فروش کالا</h1><p>انبار مرکزی · کنترل سهمیه هنگام ارسال پیش‌فاکتور</p></div>
        <div class="heading-actions"><button class="button" id="reset-demo">قانون جدید</button></div>
    </header>
    <nav class="tabs" aria-label="مدیریت سهمیه">
        <button data-tab="builder" aria-pressed="true">تنظیم قانون</button>
        <button data-tab="rules" aria-pressed="false">قوانین ذخیره‌شده <span id="rules-count">۰</span></button>
    </nav>
    <section id="builder" data-panel>
        <nav class="wizard-steps" aria-label="مراحل تنظیم سهمیه"><span data-wizard-indicator="1" aria-current="step"><b>۱</b>انتخاب محدوده</span><span data-wizard-indicator="2"><b>۲</b>تنظیم سهمیه</span><span data-wizard-indicator="3"><b>۳</b>بررسی و ذخیره</span></nav>
        <div class="builder-grid">
            <form class="panel rule-form" id="rule-form" novalidate>
                <h2 id="wizard-title" tabindex="-1">کدام کالاها را محدود کنیم؟</h2>
                <p class="wizard-selection" id="wizard-selection" hidden></p>
                <p class="wizard-help" id="wizard-help">می‌توانید چند مورد را با هم انتخاب کنید.</p>
                <div data-wizard-panel="1">
                    <label class="field">انتخاب بر اساس
                        <select id="level">
                            <option value="main">دستهٔ اصلی</option>
                            <option value="sub">زیردسته</option>
                            <option value="product">کالا</option>
                            <option value="variant">تنوع</option>
                            <option value="all_variants">تمام تنوع‌های قابل فروش انبار مرکزی</option>
                        </select>
                    </label>
                    <div id="scope-picker" class="slp">
                        @include('warehouse.sales-limits.picker')
                    </div>
                    <input id="target" type="hidden">
                </div>
                <div data-wizard-panel="2" hidden>
                    <div class="fields two audience-fields">
                        <label>سهمیه برای چه کسی است؟
                            <select id="scope">
                                <option value="seller" selected>هر فروشنده</option>
                                <option value="customer">هر مشتری</option>
                                <option value="company">کل مجموعه</option>
                                <option value="document">هر پیش‌فاکتور</option>
                            </select>
                        </label>
                        <label id="period-group">دورهٔ محاسبه
                            <select id="period">
                                <option value="range">کل بازهٔ انتخابی</option>
                                <option value="day">روزانه</option>
                                <option value="week" hidden>هفتگی (شنبه تا جمعه)</option>
                            </select>
                        </label>
                    </div>
                    <p class="field-help" id="period-help"></p>
                    <div id="weekly-settings" hidden>
                        <label class="field">زمان شروع<select id="weekly-start"><option value="next_week">شنبه هفته بعد</option><option value="now">شروع همین حالا (دوره اول کوتاه)</option></select></label>
                        <label class="field weekly-override-toggle"><input id="weekly-override-enabled" type="checkbox" checked> اجازه درخواست استثنا تا سقف قطعی ۵۰٪</label>
                        <label class="field" id="weekly-approver-field">مدیر تأییدکننده استثنا
                            <select id="weekly-approver">
                                <option value="">انتخاب مدیر دارای مجوز مستقیم</option>
                                @foreach($quotaApprovers as $approver)
                                    <option value="{{ $approver->id }}">{{ $approver->name }}</option>
                                @endforeach
                            </select>
                        </label>
                        <p class="field-help" id="weekly-override-help">سهمیه عادی ۳۰٪ همیشه اعمال می‌شود. در صورت فعال بودن این گزینه، عبور از ۳۰٪ فقط با درخواست فروشنده و تأیید همین مدیر از طریق OTP ممکن است. مدیر باید مجوز مستقیم و شماره همراه معتبر داشته باشد.</p>
                    </div>
                    <div class="fields two validity">
                        <label>از تاریخ شمسی<input id="date-from" data-jdp data-jdp-only-date placeholder="شروع بازه" autocomplete="off" dir="ltr"></label>
                        <label>تا تاریخ شمسی<input id="date-to" data-jdp data-jdp-only-date placeholder="پایان بازه" autocomplete="off" dir="ltr"></label>
                    </div>
                    <div class="sl-durations" role="group" aria-label="انتخاب سریع بازه">
                        <span>از تاریخ شروع</span>
                        <button type="button" data-days="4">۴ روز</button>
                        <button type="button" data-days="7">۷ روز</button>
                        <button type="button" data-days="15">۱۵ روز</button>
                        <button type="button" data-days="30">۳۰ روز</button>
                        <button type="button" id="clear-dates">پاک کردن</button>
                    </div>
                    <div id="period-summary" class="sl-period-summary" role="status"></div>
                    <div class="form-divider"></div>
                    <label class="field">سهمیه بین کالاها<select id="allocation"><option value="each">سقف جدا برای هر تنوع</option><option value="shared">سقف مشترک مجموع محدوده</option></select></label><p class="field-help" id="allocation-help"></p>
<div class="field-label">نوع سقف فروش</div><div class="segment" id="cap-modes" aria-label="نوع سقف"><button type="button" data-mode="percent" aria-pressed="true">درصد موجودی</button><button type="button" data-mode="count" aria-pressed="false">تعداد ثابت</button><button type="button" data-mode="hybrid" aria-pressed="false">درصد + تعداد</button></div>
<div class="fields two cap-fields"><label id="percent-field">درصد موجودی<div class="input-unit"><input id="percent" type="text" inputmode="decimal" value="۱۰" autocomplete="off"><span>٪</span></div></label><label id="count-field" hidden>حداکثر تعداد<div class="input-unit"><input id="fixed" type="text" inputmode="numeric" value="۲۰" autocomplete="off"><span>عدد</span></div></label><label>حداقل سفارش<div class="input-unit"><input id="minimum" type="text" inputmode="numeric" value="۰" autocomplete="off"><span>عدد</span></div></label></div><p class="field-help" id="cap-help">سقف درصدی رو به پایین گرد می‌شود؛ صفر یعنی امکان سفارش ندارد.</p>
                    <details class="basis"><summary>مبنای محاسبهٔ سهمیه</summary>
                        <p id="basis-explanation">برای سقف درصدی، موجودی آزاد انبار مرکزی هنگام ارسال پیش‌فاکتور ملاک است. مثلاً اگر موجودی ۲٬۰۰۰ عدد، سهمیه ۱۰٪ و مصرف قبلی ۶۰ عدد باشد، ۱۴۰ عدد دیگر مجاز است. بسته‌های خودکار مشمول نیستند.</p>
                    </details>
                </div>
                <div id="loading-status" class="load-status" role="status" hidden></div>
            </form>
            <div class="preview-column" data-wizard-panel="3" hidden><section class="panel preview-panel"><div class="panel-heading"><div><span class="step purple">۳</span><h2>پیش‌نمایش اثر قانون</h2></div><span class="soft-badge blue" id="affected-count"></span></div><p class="rule-sentence" id="rule-sentence"></p><div class="metrics"><article><span>موجودی آزاد</span><strong id="stock-total"></strong><small>عدد در محدوده</small></article><article><span>سقف محاسبه‌شده</span><strong id="limit-total"></strong><small id="limit-caption"></small></article><article hidden><span>مانده قابل استفاده</span><strong id="remaining-total"></strong><small id="usage-caption"></small></article></div>
<p id="basis-date" class="field-help"></p><div class="preview-note" id="preview-note"></div><div class="preview-tools"><label><span class="sr-only">جستجوی تنوع در پیش‌نمایش</span><input id="preview-search" type="search" placeholder="نام تنوع یا کد…" autocomplete="off"></label><span>موجودی · سقف</span></div><div id="preview-items" class="preview-items"></div><button id="preview-more" class="lookup-more" type="button" hidden>نمایش تنوع‌های بیشتر</button></section>
<details class="panel simulator"><summary>آزمایش یک سفارش (اختیاری)</summary><div class="panel-heading"><div><span class="step green">۳</span><h2>یک سفارش را امتحان کنید</h2></div><span class="soft-badge">بدون ثبت سند</span></div><div class="simulator-fields"><label>تنوع کالا<select id="test-item"></select></label><label id="spent-field">مصرف قبلی در دوره<input id="test-spent" value="۰" inputmode="numeric" autocomplete="off"></label><label>تعداد درخواست<input id="test-quantity" value="۱۰" inputmode="numeric" autocomplete="off"></label><button class="button primary" id="test-order" type="button">بررسی سفارش</button></div><div id="test-result" class="test-result" role="status" aria-live="polite">تعداد را وارد کنید تا مجاز بودن سفارش بررسی شود.</div></details></div></div>
        <div id="form-error" class="form-error" role="alert" hidden></div>
        <div class="wizard-footer">
            <button type="button" class="button" id="wizard-back" hidden>مرحلهٔ قبل</button>
            <span id="wizard-position" role="status">مرحله ۱ از ۳</span>
            <button type="button" class="button primary" id="wizard-next">ادامه به تنظیم سهمیه</button>
            <button type="button" class="button primary" id="save-rule" hidden disabled>ذخیرهٔ پیش‌نویس</button>
        </div>
    </section>
    <section id="rules" data-panel hidden>
        <div class="panel saved-panel">
            <div class="panel-heading"><h2>قوانین ذخیره‌شده</h2><button class="button" id="new-rule">قانون جدید</button></div>
            <p class="section-description">فقط قوانین فعال در تاریخ اعتبارشان اعمال می‌شوند. اگر چند قانون هم‌زمان برقرار باشند، سفارش باید با همهٔ آن‌ها سازگار باشد.</p>
            <label class="archive-toggle"><input type="checkbox" id="show-archive"> نمایش بایگانی</label>
            <div id="saved-rules"></div>
            <button type="button" class="button" id="rules-more" hidden>نمایش بیشتر</button>
        </div>
    </section>
</div>
<div class="toast" id="toast" role="status" hidden></div>
<dialog id="rule-history">
    <header class="panel-heading"><h2 id="dialog-title">سوابق قانون</h2><button class="button" id="history-close" aria-label="بستن">بستن</button></header>
    <div id="history-content"></div>
    <div class="sl-confirm" hidden><button type="button" class="button primary" id="confirm-rule">تأیید</button></div>
</dialog>
<script type="application/json" id="sales-limits-boot">{!! json_encode(['today'=>now('Asia/Tehran')->toDateString(),'categories'=>$categories,'base'=>route('warehouse.sales-limits.index'),'csrf'=>csrf_token()],JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT|JSON_UNESCAPED_UNICODE) !!}</script>
</div>
@push('scripts')
    @foreach (['sales-limit-picker', 'warehouse-sales-limits'] as $script)
        <script src="{{ asset("js/$script.js") }}?v={{ filemtime(public_path("js/$script.js")) }}" defer></script>
    @endforeach
@endpush
</x-app-layout>
