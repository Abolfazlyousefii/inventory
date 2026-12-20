/* Shared by bundle creation and recipe editing. Only the current page needs DOM rows. */
(() => {
    'use strict';
    const money = n => Number(n).toLocaleString('fa-IR');
    const validQty = value => /^\d+$/.test(value) && value >= 1 && value <= 100000;
    const productGroups = items => {
        const groups = new Map();
        for (const item of items) {
            if (!groups.has(item.product_id)) groups.set(item.product_id, []);
            groups.get(item.product_id).push(item);
        }
        return groups;
    };
    function unitPrice(item) {
        const price = Number(item.sell_price), value = Number(item.discount_value);
        if (!Number.isSafeInteger(price) || price <= 0 || !/^\d+$/.test(item.discount_value)) return NaN;
        if (item.discount_type === 'fixed' && value < price) return price - value;
        if (item.discount_type === 'percent' && value <= 99) return Math.max(1, price - Math.round(price * value / 100));
        return NaN;
    }
    function totals(items) {
        let regular = 0, base = 0, pieces = 0;
        const products = new Set();
        for (const item of items) {
            const qty = validQty(item.quantity) ? Number(item.quantity) : NaN;
            products.add(item.product_id);
            regular += item.sell_price * qty;
            base += unitPrice(item) * qty;
            pieces += qty;
        }
        return {regular, base, pieces, products:products.size};
    }
    function finalPrice(base, type, raw) {
        if (!/^\d+$/.test(raw) || !Number.isSafeInteger(base)) return NaN;
        const value = Number(raw);
        if (type === 'percent' && value <= 99) return base - Math.round(base * value / 100);
        if (type === 'final' && value > 0 && value <= base) return value;
        return NaN;
    }
    function selection(initial) {
        const selected = new Map(), checked = new Set(), removed = new Map();
        let undo = null;
        function selectItems(items, add) {
            const changed = [];
            for (const item of items) {
                const id = Number(item.id);
                if (add === selected.has(id)) continue;
                if (add) {
                    const previous = removed.get(id);
                    selected.set(id, {...item, id, quantity:previous?.quantity ?? item.quantity ?? 1,
                        discount_type:previous?.discount_type ?? item.discount_type ?? 'percent',
                        discount_value:previous?.discount_value ?? item.discount_value ?? 0});
                    removed.delete(id);
                } else {
                    removed.set(id, selected.get(id));
                    selected.delete(id);
                    checked.delete(id);
                }
                changed.push(item);
            }
            return changed;
        }
        selectItems(initial, true);
        function bulk(targets, quantity) {
            if (!targets.length || (quantity !== null && !validQty(quantity))) return false;
            const order = quantity === null ? [...selected.keys()] : null;
            const before = targets.map(item => ({item, quantity:item.quantity, checked:checked.has(item.id)}));
            if (quantity === null) selectItems(targets, false);
            else for (const item of targets) item.quantity = Number(quantity);
            undo = () => {
                for (const row of before) {
                    const id = row.item.id;
                    if (quantity === null && !selected.has(id)) {
                        selectItems([row.item], true);
                        if (row.checked) checked.add(id);
                    } else if (quantity !== null && selected.has(id)) selected.get(id).quantity = row.quantity;
                }
                // Restore page order, retaining any later additions or single-row edits.
                if (order) {
                    const rows = new Map(selected);
                    selected.clear();
                    for (const id of order) if (rows.has(id)) selected.set(id, rows.get(id));
                    for (const [id, row] of rows) selected.set(id, row);
                }
            };
            return true;
        }
        function selectGroup(items, add) {
            if (!add) return bulk(items.filter(i => selected.has(i.id)).map(i => selected.get(i.id)), null);
            const added = selectItems(items, true);
            if (added.length) undo = () => selectItems(added, false);
        }
        return {selected, checked, selectItems, selectGroup, bulk, canUndo:() => !!undo,
            undo:() => {undo?.(); undo = null;}};
    }

    function mount(form, initial, changed) {
        const root = form.querySelector('[data-bundle-items]');
        const el = id => root.querySelector('#bundle' + id);
        const search = el('CreateSearch'), results = el('CreateResults'), category = el('CategoryFilter'), stock = el('StockFilter');
        const list = el('CreateItems'), filter = el('SelectedSearch'), all = el('CheckAll'), scope = el('BulkScope');
        const recipe = selection(initial), {selected, checked} = recipe;
        const pageSize = 25;
        let page = 0, controller, timer, searchControls = [], visibleChecks = [];
        const targets = () => scope.value === 'all' ? [...selected.values()] : [...checked].map(id => selected.get(id));
        BundleFormPayload.attach(form, ['components'], () => [...selected.values()].map(item => ({
            variant_id:item.id, quantity:String(item.quantity), discount_type:item.discount_type, discount_value:String(item.discount_value),
        })));

        function updateTotals() {
            const summary = totals(selected.values());
            const pieces = Number.isFinite(summary.pieces) ? money(summary.pieces) : '—';
            el('CreateCount').textContent = `${money(summary.products)} محصول · ${money(selected.size)} تنوع · ${pieces} قطعه در هر بسته`;
            changed(summary);
        }
        function checkState(input, count, size) {
            input.checked = count > 0 && count === size;
            input.indeterminate = count > 0 && count < size;
        }
        function updateTargets() {
            checkState(all, checked.size, selected.size);
            for (const {box, items} of visibleChecks) {
                checkState(box, items.filter(i => checked.has(i.id)).length, items.length);
            }
            const count = scope.value === 'all' ? selected.size : checked.size;
            el('BulkCount').textContent = `اعمال روی ${money(count)} ردیف`;
            for (const button of root.querySelectorAll('[data-bundle-qty],#bundleBulkApply,#bundleBulkRemove')) button.disabled = !count;
            el('BulkUndo').disabled = !recipe.canUndo();
        }
        function checkItems(items, yes) {
            for (const item of items) yes ? checked.add(item.id) : checked.delete(item.id);
            scope.value = 'checked';
            updateTargets();
        }
        function renderRow(item) {
            const row = root.querySelector('[data-component-row]').content.firstElementChild.cloneNode(true);
            const pick = row.querySelector('input'), qty = row.querySelector('[data-quantity]');
            const type = row.querySelector('select'), value = row.querySelector('[data-rial]');
            const label = item.variant || 'تنوع اصلی';
            row.querySelector('[data-variant]').textContent = label;
            row.querySelector('[data-meta]').textContent = `${item.code || '—'} · آزاد: ${money(item.stock)} · ${money(item.sell_price)} ریال`;
            visibleChecks.push({box:pick, items:[item]});
            pick.onchange = () => checkItems([item], pick.checked);
            qty.setAttribute('aria-label', `تعداد ${label} در یک بسته`);
            qty.value = item.quantity;
            type.value = item.discount_type;
            value.setAttribute('aria-label', `تخفیف هر عدد ${label}`);
            value.value = item.discount_value;
            function rowPrice() {
                const amount = unitPrice(item) * Number(item.quantity);
                qty.setAttribute('aria-invalid', String(!validQty(item.quantity)));
                row.querySelector('[data-row-price]').textContent = Number.isSafeInteger(amount) && validQty(item.quantity)
                    ? `ردیف: ${money(amount)} ریال` : 'تعداد یا تخفیف نامعتبر';
                value.max = type.value === 'percent' ? '99' : String(Math.max(0, item.sell_price - 1));
            }
            qty.oninput = () => { item.quantity = qty.value = RialInput.raw(qty.value); rowPrice(); updateTotals(); };
            for (const button of row.querySelectorAll('[data-step]')) button.onclick = () => {
                qty.value = Math.max(1, Math.min(100000, (Number(qty.value) || 0) + Number(button.dataset.step)));
                qty.oninput();
            };
            type.onchange = () => { item.discount_type = type.value; value.value = '0'; value.oninput(); };
            value.oninput = () => { item.discount_value = RialInput.raw(value.value); rowPrice(); updateTotals(); };
            row.querySelector('[data-remove]').onclick = () => {recipe.selectItems([item], false); refresh();};
            rowPrice();
            list.append(row);
        }
        function refresh() {
            const groups = productGroups(selected.values()), query = filter.value.trim().toLowerCase();
            const rows = [...groups.values()].flat().filter(i => [i.name,i.variant,i.code].join(' ').toLowerCase().includes(query));
            const pages = Math.max(1, Math.ceil(rows.length / pageSize));
            page = Math.max(0, Math.min(page, pages - 1));
            el('SelectedPage').textContent = `صفحه ${money(page + 1)} از ${money(pages)} · ${money(rows.length)} مورد`;
            el('SelectedPrev').disabled = page === 0;
            el('SelectedNext').disabled = page >= pages - 1;
            visibleChecks = [];
            list.replaceChildren();
            for (const [productId, visible] of productGroups(rows.slice(page * pageSize, (page + 1) * pageSize))) {
                const items = groups.get(productId);
                const label = document.createElement('label'), box = document.createElement('input');
                label.className = 'fw-bold my-2';
                box.type = 'checkbox';
                visibleChecks.push({box, items});
                box.onchange = () => checkItems(items, box.checked);
                label.append(box, ` ${items[0].name} · انتخاب همه تنوع‌های این کالا در بسته (${money(items.length)} ردیف)`);
                list.append(label);
                visible.forEach(renderRow);
            }
            el('CreateEmpty').hidden = selected.size > 0;
            for (const {box, items, status} of searchControls) {
                const n = items.filter(i => selected.has(i.id)).length;
                checkState(box, n, items.length);
                if (status) status.textContent = `${money(n)} از ${money(items.length)} انتخاب شده`;
            }
            updateTargets();
            updateTotals();
        }
        function apply(quantity) {
            if (!recipe.bulk(targets(), quantity)) return alert('تعداد گروهی باید بین ۱ تا ۱۰۰۰۰۰ باشد.');
            refresh();
        }
        scope.onchange = updateTargets;
        all.onchange = () => checkItems(selected.values(), all.checked);
        filter.oninput = () => {page = 0; refresh();};
        el('SelectedPrev').onclick = () => {page--; refresh();};
        el('SelectedNext').onclick = () => {page++; refresh();};
        for (const button of root.querySelectorAll('[data-bundle-qty]')) button.onclick = () => apply(button.dataset.bundleQty);
        el('BulkApply').onclick = () => apply(RialInput.raw(el('BulkQuantity').value));
        el('BulkRemove').onclick = () => apply(null);
        el('BulkUndo').onclick = () => {recipe.undo(); refresh();};

        function showResults(message = '') {
            searchControls = [];
            results.textContent = message;
            results.hidden = false;
            search.setAttribute('aria-expanded', 'true');
        }
        function hide() {
            clearTimeout(timer);
            controller?.abort();
            results.hidden = true;
            search.setAttribute('aria-expanded', 'false');
        }
        function selectionLabel(items, group) {
            const label = document.createElement('label'), box = document.createElement('input');
            label.className = 'kit-select';
            box.type = 'checkbox';
            box.onchange = () => {
                if (group) recipe.selectGroup(items, box.checked);
                else recipe.selectItems(items, box.checked);
                refresh();
            };
            label.append(box);
            const status = group ? document.createElement('span') : null;
            if (group) {
                status.className = 'kit-group-status';
                label.append(stock.value === 'available' ? 'همه تنوع‌های دارای موجودی آزاد' : 'همه تنوع‌های مجاز محصول', status);
            }
            searchControls.push({box, items, status});
            return label;
        }
        async function lookup() {
            hide();
            const term = search.value.trim();
            if (term.length < 2 && !(category.value && !term)) return;
            controller = new AbortController();
            const {signal} = controller;
            showResults('در حال جستجو…');
            try {
                const url = new URL(root.dataset.searchUrl, location.origin);
                url.searchParams.set('q', term);
                url.searchParams.set('stock_filter', stock.value);
                url.searchParams.set('complete_products', '1');
                if (category.value) url.searchParams.set('category_id', category.value);
                if (form.elements.bundle_variant_id) url.searchParams.set('exclude_variant_id', form.elements.bundle_variant_id.value);
                const response = await fetch(url, {headers:{Accept:'application/json'}, signal});
                if (!response.ok) throw Error();
                const data = await response.json();
                if (signal.aborted) return;
                for (const item of data.results) {
                    const chosen = selected.get(item.id);
                    if (chosen) {
                        chosen.stock = item.stock;
                        chosen.sell_price = item.sell_price;
                    }
                }
                const groups = productGroups(data.results);
                if (!groups.size) return showResults('کالایی پیدا نشد.');
                showResults();
                for (const items of groups.values()) {
                    const wrap = document.createElement('div'), head = document.createElement('div');
                    const toggle = document.createElement('button'), variants = document.createElement('div');
                    wrap.className = 'kit-product';
                    head.className = 'kit-product-head';
                    toggle.className = 'kit-product-toggle';
                    toggle.type = 'button';
                    toggle.textContent = `${items[0].name} · ${money(items.length)} تنوع`;
                    variants.hidden = groups.size !== 1;
                    toggle.setAttribute('aria-expanded', String(!variants.hidden));
                    toggle.onclick = () => {variants.hidden = !variants.hidden; toggle.setAttribute('aria-expanded', String(!variants.hidden));};
                    head.append(selectionLabel(items, true), toggle);
                    for (const item of items) {
                        const label = selectionLabel([item], false);
                        const text = document.createElement('span');
                        text.className = 'kit-variant-copy';
                        text.textContent = `${item.variant || 'تنوع اصلی'} · ${item.code || '—'} · آزاد: ${money(item.stock)} · ${money(item.sell_price)} ریال`;
                        label.append(text);
                        variants.append(label);
                    }
                    wrap.append(head, variants);
                    results.append(wrap);
                }
                refresh();
            } catch (error) {
                if (!signal.aborted) showResults('جستجو انجام نشد. دسترسی یا اتصال را بررسی کنید.');
            }
        }
        category.onchange = stock.onchange = lookup;
        search.oninput = () => {hide(); timer = setTimeout(lookup, 250);};
        search.onfocus = () => {if (results.hidden) lookup();};
        root.onkeydown = event => {
            if (event.key === 'Escape') hide();
            if (event.key === 'Enter' && event.target.matches('input:not([type=checkbox])')) {
                event.preventDefault();
                if (event.target === el('BulkQuantity')) el('BulkApply').click();
                if (event.target === search) lookup();
            }
        };
        document.addEventListener('click', event => {if (!root.querySelector('.kit-search-panel').contains(event.target)) hide();});
        form.addEventListener('submit', event => {
            if (form.elements.product_type?.value === 'regular') return;
            let message;
            if (!selected.size) message = 'ابتدا حداقل یک تنوع انتخاب کنید.';
            else if ([...selected.values()].some(i => !validQty(i.quantity))) message = 'تعداد هر تنوع باید عدد صحیح بین ۱ تا ۱۰۰۰۰۰ باشد.';
            else if ([...selected.values()].some(i => !Number.isFinite(unitPrice(i)) && (!form.elements.bundle_variant_id || Number(i.discount_value) !== 0))) message = 'قیمت یا تخفیف یکی از اقلام معتبر نیست. تنظیمات پیشرفته را بررسی کنید.';
            if (message) {
                event.preventDefault();
                form.querySelector('[data-kit-go="1"]')?.click();
                alert(message);
            }
        });
        return {selected, refresh, updateTotals};
    }
    const api = {mount, selection, totals, finalPrice};
    if (typeof module !== 'undefined') module.exports = api;
    else window.BundleItems = api;
})();
