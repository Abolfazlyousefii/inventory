(() => {
    const byId = id => document.getElementById('cf-' + id);
    const endDialog = byId('end-dialog');
    byId('end-open')?.addEventListener('click', () => endDialog.showModal());

    const form = document.getElementById('freeze-form');
    if (!form) return;

    const scope = byId('scope');
    const modeButtons = [...scope.querySelectorAll('button[data-mode]')];
    const confirm = byId('confirm');
    const enable = byId('enable');
    const result = byId('result');
    const preview = byId('preview');
    const search = byId('product-search');
    const categoryFilter = byId('product-category');
    const list = byId('product-results');
    const status = byId('product-status');
    const more = byId('product-more');
    const clear = byId('product-clear');
    const selected = new Map(JSON.parse(form.dataset.selected || '[]').map(product => [product.id, product]));
    const fa = number => number.toLocaleString('fa-IR');
    let mode = modeButtons.find(button => button.getAttribute('aria-pressed') === 'true').dataset.mode;
    let revision = 0;
    let searchRevision = 0;
    let resultPage = 1;
    let timer;

    function invalidate() {
        revision++;
        confirm.checked = false;
        confirm.disabled = true;
        enable.disabled = true;
        result.textContent = '';
    }

    function updateScope() {
        for (const type of ['category', 'product']) {
            const panel = byId(type + '-panel');
            panel.hidden = panel.disabled = mode !== type;
        }
        for (const button of modeButtons) {
            button.setAttribute('aria-pressed', String(mode === button.dataset.mode));
        }
        byId('all-panel').hidden = mode !== 'all';
        byId('all').value = mode === 'all' ? '1' : '0';
        invalidate();
    }

    function showReview(show) {
        byId('choose').hidden = show;
        byId('review').hidden = !show;
        byId(show ? 'step-scope' : 'step-review').removeAttribute('aria-current');
        byId(show ? 'step-review' : 'step-scope').setAttribute('aria-current', 'step');
        byId(show ? 'review-heading' : 'choose-heading').focus();
    }

    function renderImpact(data) {
        byId('review-scope').textContent = mode === 'all'
            ? 'تمام انبار مرکزی'
            : mode === 'category' ? 'دسته‌ها و زیردسته‌های انتخابی' : 'کالاهای انتخابی';
        byId('impact-products').textContent = fa(data.scope_count);
        byId('impact-bundles').textContent = fa(data.dependent_bundle_count);
        byId('impact-orders').textContent = fa(data.orders);
        byId('impact-note').textContent = `${fa(data.release_rows)} ردیف رزرو آزاد و ${fa(data.historical_rows)} ردیف تاریخی بایگانی می‌شود. نتیجه هنگام شروع دوباره بررسی می‌شود.`;
        byId('site-block').hidden = data.site_hold_count === 0;
        byId('site-orders').textContent = data.site_hold_count
            ? 'سفارش‌های سایت با رزرو فعال: ' + data.site_order_ids.map(fa).join('، ') + '.'
            : '';

        const messages = [];
        if (data.has_converted_orders) messages.push('رزرو مرتبط با فاکتور صادرشده نیاز به بررسی دارد.');
        if (data.invalid_rows) messages.push(fa(data.invalid_rows) + ' ردیف رزرو نیاز به بررسی دارد.');
        if (!data.products) messages.push('در این محدوده کالایی پیدا نشد.');
        byId('data-block').textContent = messages.join(' ');
        byId('data-block').hidden = messages.length === 0;

        const rows = byId('order-rows');
        rows.replaceChildren();
        for (const order of data.documents) {
            const row = rows.insertRow();
            const reference = document.createElement('bdi');
            reference.textContent = order.reference;
            row.insertCell().append(reference);
            row.insertCell().textContent = order.release_rows
                ? 'بازگشت به پیش‌نویس و آزادسازی رزرو کل پیش‌فاکتور'
                : 'بازگشت به پیش‌نویس';
        }
        byId('order-table').hidden = data.documents.length === 0;
        byId('order-limit').hidden = data.orders <= data.documents.length;
        byId('start-controls').hidden = !data.can_activate;
        confirm.disabled = !data.can_activate;
        showReview(true);
    }

    function productDetails(product) {
        const details = document.createElement('span');
        details.className = 'cf-product-details';
        details.textContent = product.name;
        if (product.code) {
            const code = document.createElement('bdi');
            code.className = 'cf-product-code';
            code.textContent = product.code;
            details.append(code);
        }
        return details;
    }

    function renderSelected() {
        const container = byId('product-selected');
        container.replaceChildren();
        byId('product-count').textContent = selected.size.toLocaleString('fa-IR');
        clear.hidden = !selected.size;
        if (!selected.size) {
            const empty = document.createElement('p');
            empty.className = 'cf-selection-empty';
            empty.textContent = 'برای انتخاب، کنار نام کالا تیک بزنید.';
            container.append(empty);
        }
        for (const product of selected.values()) {
            const input = document.createElement('input');
            input.type = 'hidden';
            input.name = 'product_ids[]';
            input.value = product.id;
            const row = document.createElement('div');
            row.className = 'cf-selection-row';
            const remove = document.createElement('button');
            remove.type = 'button';
            remove.textContent = '×';
            remove.setAttribute('aria-label', 'برداشتن انتخاب ' + product.name);
            remove.addEventListener('click', () => {
                selected.delete(product.id);
                const checkbox = list.querySelector('[data-product-id="' + product.id + '"]');
                if (checkbox) checkbox.checked = false;
                renderSelected();
                invalidate();
                (container.querySelector('button') || search).focus();
            });
            row.append(input, productDetails(product), remove);
            container.append(row);
        }
    }

    clear.addEventListener('click', () => {
        selected.clear();
        for (const checkbox of list.querySelectorAll('input:checked')) checkbox.checked = false;
        renderSelected();
        invalidate();
        search.focus();
    });

    function renderResult(product) {
        const row = document.createElement('label');
        const checkbox = document.createElement('input');
        checkbox.type = 'checkbox';
        checkbox.dataset.productId = product.id;
        checkbox.checked = selected.has(product.id);
        checkbox.addEventListener('change', () => {
            if (checkbox.checked && selected.size >= 100) {
                checkbox.checked = false;
                status.textContent = 'در هر بار حداکثر ۱۰۰ کالا انتخاب کنید.';
                return;
            }
            if (checkbox.checked) selected.set(product.id, product);
            else selected.delete(product.id);
            renderSelected();
            invalidate();
        });
        row.append(checkbox, productDetails(product));
        list.append(row);
    }

    async function fetchProducts(page, current) {
        const params = new URLSearchParams({ q: search.value.trim(), page });
        if (categoryFilter.value) params.set('category_id', categoryFilter.value);
        more.disabled = true;
        status.textContent = 'در حال جست‌وجو…';
        try {
            const response = await fetch(search.dataset.url + '?' + params, {
                headers: { Accept: 'application/json' },
            });
            if (!response.ok) throw new Error();
            const data = await response.json();
            if (current !== searchRevision) return;
            data.products.forEach(renderResult);
            resultPage = page;
            more.hidden = !data.has_more;
            byId('product-actions').hidden = more.hidden;
            status.textContent = list.childElementCount ? '' : 'کالایی پیدا نشد. نام، کد یا دستهٔ دیگری را امتحان کنید.';
        } catch {
            if (current === searchRevision) status.textContent = 'جست‌وجو انجام نشد. دوباره امتحان کنید.';
        } finally {
            if (current === searchRevision) more.disabled = false;
        }
    }

    function resetSearch(delay) {
        const current = ++searchRevision;
        clearTimeout(timer);
        const q = search.value.trim();
        list.replaceChildren();
        more.hidden = true;
        byId('product-actions').hidden = true;
        status.textContent = '';
        if (q.length === 1) {
            status.textContent = 'حداقل دو حرف یا رقم وارد کنید.';
            return;
        }
        if (!q && !categoryFilter.value) {
            status.textContent = 'یک دسته انتخاب کنید یا نام یا کد کالا را بنویسید.';
            return;
        }
        timer = setTimeout(() => fetchProducts(1, current), delay);
    }

    search.addEventListener('input', () => resetSearch(250));
    categoryFilter.addEventListener('change', () => resetSearch(0));
    more.addEventListener('click', () => fetchProducts(resultPage + 1, searchRevision));

    const normalize = value => value.replace(/[يى]/g, 'ی').replace(/ك/g, 'ک');
    byId('search').addEventListener('input', event => {
        const q = normalize(event.target.value.trim());
        for (const category of form.querySelectorAll('[data-category]')) {
            category.hidden = !normalize(category.dataset.category).includes(q);
        }
    });
    form.addEventListener('change', event => {
        if (event.target === confirm) {
            enable.disabled = confirm.disabled || !confirm.checked;
        } else if (event.target.name === 'category_ids[]') {
            invalidate();
        }
    });
    for (const button of modeButtons) {
        button.addEventListener('click', () => {
            mode = button.dataset.mode;
            updateScope();
        });
    }
    byId('edit-scope').addEventListener('click', () => {
        invalidate();
        showReview(false);
    });
    preview.addEventListener('click', async () => {
        invalidate();
        if (mode === 'product' && !selected.size ||
            mode === 'category' && !form.querySelector('[name="category_ids[]"]:checked')) {
            result.textContent = 'ابتدا محدودهٔ شمارش را انتخاب کنید.';
            return;
        }
        const current = revision;
        result.textContent = 'در حال بررسی…';
        try {
            const response = await fetch(form.dataset.preview, {
                method: 'POST',
                headers: { Accept: 'application/json' },
                body: new FormData(form),
            });
            const data = await response.json();
            if (current !== revision) return;
            if (!response.ok) throw new Error(data.message || 'بررسی انجام نشد.');
            renderImpact(data);
        } catch (error) {
            if (current === revision) result.textContent = error.message || 'بررسی انجام نشد.';
        }
    });
    form.addEventListener('submit', event => {
        if (enable.disabled || event.submitter !== enable) {
            event.preventDefault();
            return;
        }
        enable.disabled = true;
        enable.textContent = 'در حال فعال‌سازی…';
    });
    renderSelected();
    updateScope();
})();
