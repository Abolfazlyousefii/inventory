<button type="button" class="slp-open" id="catalog-open" aria-haspopup="dialog" aria-controls="catalog-dialog" hidden>
    <svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="10.5" cy="10.5" r="7"/><path d="m16 16 5 5"/></svg>
    <span id="catalog-open-label"></span>
    <svg viewBox="0 0 24 24" aria-hidden="true"><path d="m14 6-6 6 6 6"/></svg>
</button>
<div id="catalog-inline">
    <div id="catalog-pane">
        <label id="catalog-label" for="catalog-search" class="slp-label"></label>
        <div class="slp-input">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true">
                <circle cx="10.5" cy="10.5" r="7"/><path d="M16 16l5 5"/>
            </svg>
            <input id="catalog-search" type="search" role="combobox" autocomplete="off" maxlength="100"
                enterkeyhint="search" aria-autocomplete="list" aria-expanded="false"
                aria-controls="catalog-results" aria-describedby="catalog-hint catalog-status">
            <button type="button" class="slp-x" id="catalog-reset" aria-label="پاک‌کردن جست‌وجو" hidden>×</button>
        </div>
        <span class="sr-only" id="catalog-hint">با کلیدهای بالا و پایین حرکت کنید و با اینتر انتخاب را تغییر دهید.</span>
        <div class="slp-panel" id="catalog-panel" hidden>
            <div class="slp-head">
                <span id="catalog-status" role="status" aria-atomic="true"></span>
                <button type="button" class="slp-link" id="catalog-select-all" hidden></button>
                <button type="button" class="slp-link" id="catalog-retry" hidden>تلاش دوباره</button>
            </div>
            <div class="slp-list" id="catalog-results" role="listbox" aria-label="نتایج جست‌وجو" aria-multiselectable="true"></div>
            <button type="button" id="lookup-more" class="slp-link slp-more" hidden>نتایج بیشتر</button>
        </div>
    </div>
</div>
<div class="slp-picked" id="catalog-selection" hidden>
    <div class="slp-picked-head" id="catalog-actions">
        <button type="button" class="slp-link" id="catalog-review" aria-pressed="false"></button>
        <button type="button" class="slp-link slp-clear" id="catalog-clear">پاک‌کردن انتخاب‌ها</button>
    </div>
    <div id="catalog-chips" class="slp-chips"></div>
</div>
<div id="catalog-feedback">
    <div id="catalog-error" class="slp-error" role="alert" hidden></div>
    <span id="catalog-announcement" class="sr-only" role="status"></span>
</div>

<dialog id="catalog-dialog" aria-labelledby="catalog-title" dir="rtl">
    <header class="slp-title">
        <h2 id="catalog-title"></h2>
        <button type="button" id="catalog-close" aria-label="بستن بدون تأیید">
            <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M6 6l12 12M6 18 18 6"/></svg>
        </button>
    </header>
    <div class="slp-toolstrip">
        <div id="catalog-mode" role="group" aria-label="روش پیدا کردن تنوع">
            <button type="button" id="catalog-by-product" aria-pressed="true">از روی کالا</button>
            <button type="button" id="catalog-flat" aria-pressed="false">همهٔ تنوع‌ها</button>
        </div>
        <button type="button" id="catalog-filters-toggle" aria-expanded="false" aria-controls="catalog-filters">
            <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M3 6h4m4 0h10M3 17h10m4 0h4"/><circle cx="9" cy="6" r="2"/><circle cx="15" cy="17" r="2"/></svg>
            <span>فیلترها</span>
        </button>
    </div>
    <div class="slp-filters" id="catalog-filters" hidden>
        <label>دستهٔ اصلی<select id="catalog-main"><option value="">همهٔ دسته‌ها</option></select></label>
        <label>زیردسته<select id="catalog-category" disabled></select></label>
        <div class="slp-filter-row">
            <label class="stock-filter"><input type="checkbox" id="catalog-stock"> فقط کالاهای موجود</label>
            <button type="button" class="slp-link" id="catalog-filter-reset">پاک‌کردن فیلترها</button>
        </div>
    </div>
    <div class="slp-workspace" id="catalog-workspace">
        <section id="catalog-parents" aria-label="فهرست کالاها">
            <label for="catalog-product-search" class="slp-label">کالا</label>
            <div class="slp-input">
                <svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="10.5" cy="10.5" r="7"/><path d="M16 16l5 5"/></svg>
                <input type="search" autocomplete="off" id="catalog-product-search" maxlength="100" placeholder="نام یا کد کالا…">
                <button type="button" class="slp-x" id="catalog-product-reset" aria-label="پاک‌کردن جست‌وجوی کالا" hidden>×</button>
            </div>
            <div class="slp-head">
                <span id="catalog-product-status" role="status"></span>
                <button type="button" class="slp-link" id="catalog-product-retry" hidden>تلاش دوباره</button>
            </div>
            <div id="catalog-products"></div>
            <button type="button" class="slp-link slp-more" id="catalog-products-more" hidden>کالاهای بیشتر</button>
        </section>
        <section id="catalog-choices" aria-label="اقلام قابل انتخاب">
            <button type="button" id="catalog-products-back" class="slp-link">
                <svg viewBox="0 0 24 24" aria-hidden="true"><path d="m10 6 6 6-6 6"/></svg>
                تغییر کالا
            </button>
            <div id="catalog-placeholder">
                <svg viewBox="0 0 24 24" aria-hidden="true"><path d="m3 7 9-5 9 5v10l-9 5-9-5zM3 7l9 5 9-5m-9 5v10M7.5 4.5l9 5"/></svg>
                یک کالا را برای مشاهدهٔ تنوع‌ها انتخاب کنید.
            </div>
        </section>
    </div>
    <div id="catalog-notice"></div>
    <footer class="slp-foot">
        <div id="catalog-basket"></div>
        <div class="slp-buttons">
            <button class="button" type="button" id="catalog-cancel">انصراف</button>
            <button class="button primary" type="button" id="catalog-apply">تأیید انتخاب‌ها</button>
        </div>
    </footer>
</dialog>
