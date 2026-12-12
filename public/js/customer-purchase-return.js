(() => {
    'use strict';

    const dialog = document.querySelector('#customerPurchasesDialog');
    const trigger = document.querySelector('#openCustomerPurchases');
    const customerInput = document.querySelector('#customerId');
    const form = document.querySelector('#salesReturnForm');
    if (!dialog || !trigger || !customerInput || !form) return;

    document.body.appendChild(dialog);
    const $ = selector => dialog.querySelector(selector);
    const format = new Intl.NumberFormat('fa-IR');
    const fa = number => format.format(number);
    const persian = value => String(value ?? '').replace(/[0-9]/g, digit => '۰۱۲۳۴۵۶۷۸۹'[Number(digit)]);
    const esc = value => String(value ?? '').replace(/[&<>"']/g, character => ({
        '&':'&amp;', '<':'&lt;', '>':'&gt;', '"':'&quot;', "'":'&#39;',
    }[character]));

    const selected = new Map();
    const availableSources = new Map();
    const expanded = new Set();
    let existing = new Set();
    let customer = '';
    let products = [];
    let page = 1;
    let lastPage = 1;
    let loading = false;
    let requestId = 0;
    let categoryId = 0;
    let requestController;
    let searchTimer;

    function announce(text, error = false) {
        $('#cprMessage').textContent = text;
        $('#cprMessage').classList.toggle('cpr-error', error);
    }

    async function read(url, signal) {
        const response = await fetch(url, {headers:{Accept:'application/json'}, signal});
        if (!response.ok) throw new Error('دریافت اطلاعات ناموفق بود. دوباره تلاش کنید.');
        return response.json();
    }

    function bulkKeys() {
        return products.flatMap(product => {
            const eligible = product.sources.filter(source => source.available > 0);
            const key = Number(eligible[0]?.invoice_item_id);
            return eligible.length === 1 && !existing.has(key) ? [key] : [];
        });
    }

    function updateControls() {
        const keys = bulkKeys();
        const checked = keys.filter(key => selected.has(key)).length;
        const bulk = $('#cprSelectPage');
        bulk.disabled = loading || !keys.length;
        bulk.checked = !!keys.length && checked === keys.length;
        bulk.indeterminate = checked > 0 && checked < keys.length;
        $('#cprCount').textContent = selected.size ? fa(selected.size) + ' قلم انتخاب‌شده' : 'کالایی انتخاب نشده';
        $('#cprAddItems').disabled = !selected.size;
        $('#cprClearSelections').disabled = !selected.size;
    }

    function title(product) {
        const name = product.name ?? '';
        const description = String(product.variant ?? '');
        const model = description.startsWith(name + ' ') ? description.slice(name.length).trim() : description;
        const metadata = [model === '—' || model === name ? '' : model, product.sku ? 'کد ' + persian(product.sku) : ''].filter(Boolean);
        return '<div class="cpr-product"><strong>' + esc(name) + '</strong>'
            + (metadata.length ? '<small>' + esc(metadata.join(' · ')) + '</small>' : '') + '</div>';
    }

    function availability(quantity) {
        return '<span class="cpr-availability' + (quantity > 0 ? '' : ' is-empty') + '">'
            + (quantity > 0 ? fa(quantity) + ' عدد قابل برگشت' : 'قابل برگشت نیست') + '</span>';
    }

    function renderInvoice(source, product, showProduct = false) {
        const key = Number(source.invoice_item_id);
        const alreadyAdded = existing.has(key);
        const checked = selected.has(key);
        const label = esc(product.name) + ' از فاکتور ' + esc(persian(source.invoice_number));
        return '<div class="cpr-source' + (checked ? ' is-selected' : '') + '" data-key="' + key + '">'
            + '<div class="cpr-source-main"><div class="cpr-source-info">'
            + (showProduct ? title(product) : '')
            + '<div class="cpr-invoice"><strong>فاکتور <bdi>' + esc(persian(source.invoice_number)) + '</bdi></strong>'
            + (source.date ? '<span><bdi>' + esc(persian(source.date)) + '</bdi></span>' : '')
            + '</div><div class="cpr-facts">' + availability(source.available)
            + '<span class="cpr-price">هر عدد ' + fa(source.unit_price) + ' ریال</span>'
            + '<span>خرید ' + fa(source.sold) + ' عدد</span>'
            + (source.returned > 0 ? '<span>برگشتی قبلی ' + fa(source.returned) + ' عدد</span>' : '')
            + '</div></div>'
            + (alreadyAdded ? '<span class="cpr-availability">در فرم است</span>' : '<label class="cpr-pick">'
                + '<input type="checkbox" data-pick aria-label="انتخاب ' + label + '" '
                + (checked ? 'checked ' : '') + (source.available > 0 ? '' : 'disabled')
                + '><span class="cpr-unchecked">انتخاب</span><span class="cpr-checked">انتخاب شد</span></label>')
            + '</div></div>';
    }

    function render() {
        const results = $('#cprResults');
        if (!products.length) {
            results.innerHTML = '<div class="cpr-empty">کالایی پیدا نشد.<br><button type="button" id="cprClear">پاک کردن فیلترها</button></div>';
            updateControls();
            return;
        }
        results.innerHTML = products.map(product => {
            if (product.sources.length === 1) {
                return '<article class="cpr-row cpr-single">' + renderInvoice(product.sources[0], product, true) + '</article>';
            }
            const open = expanded.has(product.key) || product.sources.some(source => selected.has(Number(source.invoice_item_id)));
            const invoiceCount = new Set(product.sources.map(source => source.invoice_number)).size;
            return '<details class="cpr-row cpr-product-group" data-product-key="' + esc(product.key) + '" ' + (open ? 'open' : '')
                + '><summary><div class="cpr-group-info">' + title(product)
                + '<div class="cpr-facts">' + availability(product.available) + '<span>' + fa(invoiceCount) + ' فاکتور خرید</span></div></div>'
                + '<span class="cpr-disclosure"><span class="cpr-disclosure-open">انتخاب فاکتور</span><span class="cpr-disclosure-close">بستن فاکتورها</span></span></summary>'
                + '<div class="cpr-invoice-list">' + product.sources.map(source => renderInvoice(source, product)).join('') + '</div></details>';
        }).join('') + (lastPage > 1 ? '<nav class="cpr-page" aria-label="صفحه‌بندی خریدها"><button type="button" data-page="'
            + (page - 1) + '" ' + (page <= 1 ? 'disabled' : '') + '>قبلی</button><span>' + fa(page) + ' / ' + fa(lastPage)
            + '</span><button type="button" data-page="' + (page + 1) + '" ' + (page >= lastPage ? 'disabled' : '') + '>بعدی</button></nav>' : '');
        updateControls();
    }

    function invalidateRequest() {
        requestId++;
        requestController?.abort();
        clearTimeout(searchTimer);
    }

    async function load(nextPage = 1) {
        invalidateRequest();
        const id = requestId;
        requestController = new AbortController();
        page = nextPage;
        loading = true;
        products = [];
        updateControls();
        announce('در حال دریافت خریدهای مشتری…');
        const results = $('#cprResults');
        results.replaceChildren();
        const params = new URLSearchParams({q:$('#cprSearch').value, category_id:$('#cprSubcategory').value || $('#cprCategory').value, page});
        try {
            const data = await read(dialog.dataset.url + '/' + customer + '?' + params, requestController.signal);
            if (id !== requestId || !dialog.open) return;
            products = data.data;
            lastPage = data.last_page;
            for (const product of products) {
                for (const source of product.sources) {
                    const key = Number(source.invoice_item_id);
                    const row = {...source, product_id:product.product_id, variant_id:product.variant_id, name:product.name, variant:product.variant, sku:product.sku};
                    availableSources.set(key, row);
                    if (selected.has(key)) {
                        if (row.available > 0) selected.set(key, row);
                        else selected.delete(key);
                    }
                }
            }
            loading = false;
            announce(data.total ? fa(data.total) + ' کالا' : '');
            render();
            results.scrollTop = 0;
        } catch (error) {
            if (error.name === 'AbortError' || id !== requestId) return;
            loading = false;
            announce(error.message, true);
            results.innerHTML = '<div class="cpr-empty"><button type="button" id="cprRetry">تلاش مجدد</button></div>';
            updateControls();
        }
    }

    async function categories(parent, select) {
        const id = ++categoryId;
        try {
            const data = await read(dialog.dataset.categories + (parent ? '?parent_id=' + encodeURIComponent(parent) : ''));
            if (id !== categoryId || !dialog.open) return;
            select.innerHTML = '<option value="">همهٔ ' + (parent ? 'زیردسته‌ها' : 'دسته‌ها') + '</option>'
                + data.data.map(item => '<option value="' + Number(item.id) + '">' + esc(item.name) + '</option>').join('');
        } catch (error) {
            if (id === categoryId && dialog.open) announce('دریافت دسته‌بندی‌ها ناموفق بود. جست‌وجوی کالا همچنان در دسترس است.', true);
        }
    }

    trigger.addEventListener('click', () => {
        if (!customerInput.value) {
            alert('ابتدا مشتری را انتخاب کنید.');
            document.querySelector('#customerSearch')?.focus();
            return;
        }
        customer = customerInput.value;
        const details = {existingIds:[]};
        form.dispatchEvent(new CustomEvent('purchase-picker:open', {detail:details}));
        existing = new Set(details.existingIds.map(Number));
        selected.clear();
        availableSources.clear();
        expanded.clear();
        dialog.returnValue = '';
        $('.cpr-filter-menu').open = false;
        $('#cprCustomer').textContent = document.querySelector('#selectedCustomerLabel')?.textContent || '';
        $('#cprSearch').value = '';
        $('#cprCategory').value = '';
        $('#cprSubcategory').innerHTML = '<option value="">همهٔ زیردسته‌ها</option>';
        dialog.showModal();
        $('#cprSearch').focus();
        load();
        categories(null, $('#cprCategory'));
    });

    $('#cprClose').onclick = () => dialog.close();
    dialog.addEventListener('close', () => {
        invalidateRequest();
        categoryId++;
        const target = dialog.returnValue === 'added' ? document.querySelector('#returnItemsTitle') : trigger;
        (target || trigger).focus();
    });
    dialog.addEventListener('click', event => {
        const rect = dialog.getBoundingClientRect();
        if (event.target === dialog && (event.clientX < rect.left || event.clientX > rect.right
            || event.clientY < rect.top || event.clientY > rect.bottom)) dialog.close();
    });
    customerInput.addEventListener('change', () => {
        if (dialog.open && customerInput.value !== customer) dialog.close();
    });

    $('#cprSearch').addEventListener('input', () => {
        invalidateRequest();
        products = [];
        loading = true;
        updateControls();
        searchTimer = setTimeout(() => load(), 250);
    });
    $('#cprCategory').onchange = () => {
        const parent = $('#cprCategory').value;
        categoryId++;
        $('#cprSubcategory').innerHTML = '<option value="">همهٔ زیردسته‌ها</option>';
        load();
        if (parent) categories(parent, $('#cprSubcategory'));
    };
    $('#cprSubcategory').onchange = () => load();
    $('#cprResults').addEventListener('click', event => {
        const next = event.target.closest('[data-page]');
        if (next) load(Number(next.dataset.page));
        if (event.target.id === 'cprRetry') load(page);
        if (event.target.id === 'cprClear') {
            categoryId++;
            $('#cprSearch').value = '';
            $('#cprCategory').value = '';
            $('#cprSubcategory').innerHTML = '<option value="">همهٔ زیردسته‌ها</option>';
            load();
        }
    });
    $('#cprResults').addEventListener('toggle', event => {
        const group = event.target;
        if (!group.matches('[data-product-key]')) return;
        if (group.open) expanded.add(group.dataset.productKey);
        else expanded.delete(group.dataset.productKey);
    }, true);
    $('#cprResults').addEventListener('change', event => {
        if (!event.target.matches('[data-pick]') || loading) return;
        const row = event.target.closest('[data-key]');
        const key = Number(row.dataset.key);
        if (event.target.checked) selected.set(key, availableSources.get(key));
        else selected.delete(key);
        row.classList.toggle('is-selected', event.target.checked);
        updateControls();
    });
    $('#cprSelectPage').onchange = event => {
        for (const key of bulkKeys()) {
            if (event.target.checked) selected.set(key, availableSources.get(key));
            else selected.delete(key);
        }
        render();
    };
    $('#cprClearSelections').onclick = () => { selected.clear(); render(); };
    $('#cprAddItems').onclick = () => {
        if (!selected.size || customerInput.value !== customer) return;
        const detail = {customerId:customer, items:[...selected.values()], added:0};
        form.dispatchEvent(new CustomEvent('purchase-picker:add', {detail}));
        if (detail.added > 0) dialog.close('added');
        else announce('این اقلام قبلاً به فرم اضافه شده‌اند.', true);
    };
})();
