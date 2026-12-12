@unless($document)
<link rel="stylesheet" href="{{ asset('css/customer-purchase-return.css') }}?v={{ filemtime(public_path('css/customer-purchase-return.css')) }}">
<dialog id="customerPurchasesDialog" class="cpr" dir="rtl" aria-labelledby="cprTitle"
    data-url="{{ url('/sales-return-purchases') }}"
    data-categories="{{ route('vouchers.return-from-sale.categories.index') }}"
    data-warehouses="{{ $warehouses->map(fn($w) => ['id'=>$w->id, 'name'=>$w->name, 'type'=>$w->type])->toJson() }}">
    <div class="cpr-layout">
        <header class="cpr-head">
            <div>
                <h2 id="cprTitle" tabindex="-1">انتخاب کالای برگشتی</h2>
                <p id="cprCustomer"></p>
            </div>
            <button type="button" id="cprClose" aria-label="بستن پنجره">×</button>
        </header>
        <div class="cpr-tools" id="cprFilters">
            <label class="cpr-search">
                <span>جست‌وجوی کالا</span>
                <input type="search" id="cprSearch" placeholder="نام، مدل، کد یا بارکد">
            </label>
            <details class="cpr-filter-menu">
                <summary>فیلتر و انتخاب سریع</summary>
                <div class="cpr-filter-fields">
                    <label>دسته‌بندی
                        <select id="cprCategory"><option value="">همهٔ دسته‌ها</option></select>
                    </label>
                    <label>زیردسته
                        <select id="cprSubcategory"><option value="">همهٔ زیردسته‌ها</option></select>
                    </label>
                    <label class="cpr-bulk" id="cprSelectionBar">
                        <input type="checkbox" id="cprSelectPage">
                        <span>انتخاب ردیف‌های تک‌فاکتوری این صفحه</span>
                    </label>
                </div>
            </details>
        </div>
        <div id="cprMessage" class="cpr-message" role="status"></div>
        <div class="cpr-scroll" id="cprResults"></div>
        <footer class="cpr-foot">
            <div class="cpr-total">
                <strong id="cprCount" aria-live="polite">کالایی انتخاب نشده</strong>
                <small id="cprAmount"></small>
            </div>
            <div class="cpr-actions">
                <button type="button" id="cprClearSelections" class="cpr-quiet" disabled>پاک کردن انتخاب‌ها</button>
                <button type="button" id="cprBack" hidden>بازگشت به کالاها</button>
                <button type="button" id="cprPreview" class="cpr-primary" disabled>بررسی و ادامه</button>
                <button type="button" id="cprDraft" class="cpr-quiet" hidden>ذخیره پیش‌نویس</button>
                <button type="button" id="cprSave" class="cpr-primary cpr-confirm" hidden>ثبت برگشت</button>
            </div>
        </footer>
    </div>
</dialog>
<script src="{{ asset('js/customer-purchase-return.js') }}?v={{ filemtime(public_path('js/customer-purchase-return.js')) }}" defer></script>
@endunless
