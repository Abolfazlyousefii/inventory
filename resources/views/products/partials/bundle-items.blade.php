<div data-bundle-items data-search-url="{{ route('products.bundle.search') }}">
    <h5 class="mb-1">اقلام بسته</h5>
    <p class="small text-muted">تعداد هر تنوع را در <strong>یک بسته</strong> مشخص کنید. تعداد بسته‌های قابل عرضه را جداگانه در بخش موجودی تعیین می‌کنید.</p>
    <div class="kit-search-panel mb-3">
        <label class="form-label fw-bold" for="bundleCreateSearch">جستجو و افزودن کالا</label>
        <div class="bundle-helper-grid bundle-helper-grid-3">
            <input id="bundleCreateSearch" class="form-control" type="search" autocomplete="off" placeholder="نام، کد، مدل یا تنوع (حداقل ۲ حرف)" maxlength="100" aria-expanded="false" aria-controls="bundleCreateResults">
            <select id="bundleCategoryFilter" class="form-select" aria-label="دسته‌بندی کالا">
                <option value="">همه دسته‌بندی‌ها</option>
                @foreach($categories ?? [] as $category)
                    <option value="{{ $category->id }}">{{ $category->name }}</option>
                @endforeach
            </select>
            <select id="bundleStockFilter" class="form-select" aria-label="موجودی آزاد انبار مرکزی">
                <option value="all">تمام تنوع‌های فعال</option>
                <option value="available">فقط دارای موجودی آزاد انبار مرکزی</option>
            </select>
        </div>
        <div id="bundleCreateResults" class="kit-result" role="group" aria-label="انتخاب محصولات و تنوع‌ها" hidden></div>
    </div>
    <div class="d-flex align-items-center justify-content-between mb-2 flex-wrap gap-2">
        <strong id="bundleCreateCount" role="status"></strong>
        <input id="bundleSelectedSearch" type="search" class="form-control form-control-sm" style="max-width:230px" aria-label="جستجو در اقلام بسته" placeholder="جستجو در اقلام بسته">
    </div>
    <div class="bundle-toolbar mb-2">
        <div class="d-flex flex-wrap gap-2 align-items-center mb-2">
            <label class="small"><input type="checkbox" id="bundleCheckAll"> انتخاب همه اقلام در تمام صفحات</label>
            <select class="form-select form-select-sm" id="bundleBulkScope" style="max-width:200px" aria-label="دامنه عملیات گروهی">
                <option value="checked">ردیف‌های تیک‌خورده</option>
                <option value="all">همه اقلام در تمام صفحات</option>
            </select>
            <strong class="small text-primary" id="bundleBulkCount" role="status"></strong>
        </div>
        <div class="d-flex flex-wrap align-items-center gap-2">
            @foreach([1 => '۱', 2 => '۲', 3 => '۳', 5 => '۵', 10 => '۱۰'] as $quantity => $label)
                <button type="button" class="btn btn-sm btn-outline-primary" data-bundle-qty="{{ $quantity }}">{{ $label }} عدد</button>
            @endforeach
            <input id="bundleBulkQuantity" class="form-control form-control-sm" type="text" inputmode="numeric" placeholder="تعداد دلخواه" aria-label="تعداد دلخواه در یک بسته" style="max-width:110px">
            <button type="button" class="btn btn-sm btn-primary" id="bundleBulkApply">اعمال</button>
            <button type="button" class="btn btn-sm btn-outline-danger" id="bundleBulkRemove">حذف گروهی</button>
            <button type="button" class="btn btn-sm btn-outline-secondary" id="bundleBulkUndo" disabled>بازگردانی آخرین عملیات</button>
        </div>
    </div>
    <div id="bundleCreateItems"></div>
    <div class="d-flex justify-content-between align-items-center mb-2 bundle-pagination">
        <button type="button" class="btn btn-sm btn-outline-secondary" id="bundleSelectedPrev">قبلی</button>
        <span id="bundleSelectedPage" class="small text-muted"></span>
        <button type="button" class="btn btn-sm btn-outline-secondary" id="bundleSelectedNext">بعدی</button>
    </div>
    <div id="bundleCreateEmpty" class="bundle-empty-state">هنوز محصولی انتخاب نشده است.</div>
    <template data-component-row>
        <div class="kit-selected">
            <label class="flex-grow-1"><input type="checkbox"> <strong data-variant></strong><span class="kit-variant-meta" data-meta></span></label>
            <div class="d-flex align-items-center gap-1" dir="ltr">
                <button type="button" class="btn btn-sm btn-outline-secondary" data-step="-1" aria-label="کم کردن تعداد">−</button>
                <input type="text" class="form-control form-control-sm text-center" style="width:80px" inputmode="numeric" data-quantity>
                <button type="button" class="btn btn-sm btn-outline-secondary" data-step="1" aria-label="افزودن تعداد">+</button>
                <small class="ms-1" dir="rtl">در یک بسته</small>
            </div>
            <details>
                <summary class="small">تنظیمات پیشرفته</summary>
                <div class="kit-component-discount mt-1" data-rial-discount>
                    <label class="small">تخفیف هر عدد
                        <select class="form-select form-select-sm">
                            <option value="percent">درصد ٪</option>
                            <option value="fixed">ریال</option>
                        </select>
                    </label>
                    <input type="text" class="form-control form-control-sm" inputmode="numeric" data-rial min="0" dir="ltr">
                </div>
            </details>
            <small data-row-price></small>
            <button type="button" class="btn btn-sm btn-outline-danger" data-remove>حذف</button>
        </div>
    </template>
</div>
