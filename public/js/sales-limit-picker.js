(() => {
    'use strict';

    const format = new Intl.NumberFormat('fa-IR');
    const num = n => format.format(n);
    const fa = s => String(s).replace(/[0-9]/g, c => '۰۱۲۳۴۵۶۷۸۹'[c]);
    const normalize = s => String(s).toLowerCase()
        .replace(/[۰-۹]/g, c => '۰۱۲۳۴۵۶۷۸۹'.indexOf(c))
        .replace(/[٠-٩]/g, c => '٠١٢٣٤٥٦٧٨٩'.indexOf(c))
        .replace(/[يى]/g, 'ی').replace(/ك/g, 'ک').replace(/ۀ/g, 'ه')
        .replace(/[\s\u200c]+/g, ' ').trim();
    const labels = {
        main: 'دستهٔ اصلی', sub: 'زیردسته', product: 'کالا', variant: 'تنوع'
    };
    const maxSelected = 10000;
    const chunk = 40;
    const byId = rows => new Map(rows.map(({id, name}) => [Number(id), String(name)]));

    function categoryPaths(categories) {
        const index = new Map(categories.map(c => [Number(c.id), c]));
        return categories.map(c => {
            const names = [], seen = new Set();
            let top = c;
            while (top && !seen.has(top.id)) {
                seen.add(top.id);
                names.unshift(top.name);
                if (!top.parent_id || !index.has(Number(top.parent_id))) break;
                top = index.get(Number(top.parent_id));
            }
            return { id: Number(c.id), name: names.join(' / '), top: Number(top.id), main: !c.parent_id };
        });
    }

    window.SalesLimitPicker = function ({root, api, categories = [], onChange}) {
        const paths = categoryPaths(categories);
        const get = name => root.querySelector('#catalog-' + name);
        const search = get('search'), list = get('results'), panel = get('panel'), more = root.querySelector('#lookup-more');
        const all = get('select-all'), retry = get('retry'), status = get('status'), reviewButton = get('review');
        const main = get('main'), sub = get('category'), stock = get('stock');
        let level, selection = new Map(), review = false, previousQuery = '';
        let page = 0, total = 0, hasMore = false, active = -1, rows = [], matches = [];
        let controller = null, timer = null, bulk = false, ready = false, bulkIds = null;
        const dialog = get('dialog'), pane = get('pane'), choices = get('choices');
        const productList = get('products'), productSearch = get('product-search');
        const productStatus = get('product-status'), productMore = get('products-more');
        const apply = get('apply'), opener = get('open'), filters = get('filters');
        const narrow = window.matchMedia('(max-width: 720px)');
        let confirmed = new Map(), byProduct = false, product = null, productPage = 0;
        let productTimer, productController, filterExpanded = false;
        const browsing = () => byProduct && !review;
        const toArray = map => Array.from(map, ([id, name]) => ({id, name}));
        const selected = () => toArray(dialog.open ? confirmed : selection);
        const isCatalog = () => level === 'product' || level === 'variant';
        const local = () => review || !isCatalog();

        function syncDialog() {
            if (!dialog.open) return;
            const split = browsing();
            dialog.dataset.split = String(split);
            dialog.dataset.detail = String(split && !!product);
            get('parents').hidden = !split;
            get('placeholder').hidden = !split || !!product;
            pane.hidden = split && !product;
            get('mode').hidden = level !== 'variant' || review;
            get('by-product').setAttribute('aria-pressed', String(byProduct));
            get('flat').setAttribute('aria-pressed', String(!byProduct));
            get('filters-toggle').hidden = review;
            filters.hidden = review || !filterExpanded;
            get('filters-toggle').setAttribute('aria-expanded', String(!filters.hidden));
            const activeFilters = [main.value, sub.value, stock.checked].filter(Boolean).length;
            get('filters-toggle').querySelector('span').textContent = 'فیلترها' + (activeFilters ? ' (' + num(activeFilters) + ')' : '');
            get('title').textContent = review ? 'بررسی انتخاب‌ها' : level === 'variant' ? 'انتخاب تنوع‌ها' : 'انتخاب کالاها';
            get('actions').hidden = !selection.size;
            apply.disabled = bulk || (!selection.size && !confirmed.size);
            apply.textContent = selection.size ? 'تأیید ' + num(selection.size) + (level === 'product' ? ' کالا' : ' تنوع') :
                confirmed.size ? 'تأیید حذف انتخاب‌ها' : 'تأیید انتخاب‌ها';
        }

        function showDialog() {
            if (dialog.open) return;
            confirmed = new Map(selection);
            selection = new Map(confirmed);
            review = false;
            filterExpanded = false;
            search.value = productSearch.value = '';
            get('product-reset').hidden = true;
            resetFilters();
            product = null;
            byProduct = level === 'variant';
            // Set the initial pane before showModal so a hidden control never takes focus.
            pane.hidden = byProduct;
            get('parents').hidden = !byProduct;
            dialog.showModal();
            drawSelection();
            if (byProduct) loadProducts();
            else refresh();
            (byProduct ? productSearch : search).focus({preventScroll:true});
        }

        function finish(save) {
            if (!dialog.open || (save && apply.disabled)) return;
            cancel();
            cancelProducts();
            if (!save) selection = confirmed;
            confirmed = new Map();
            dialog.close();
            product = null;
            review = byProduct = false;
            message();
            open(false);
            drawSelection();
            if (save) onChange(selected());
            opener.focus({preventScroll:true});
        }

        function chooseProduct(row) {
            product = row;
            for (const button of productList.children) {
                button.setAttribute('aria-pressed', String(Number(button.dataset.productId) === Number(row.id)));
            }
            search.value = '';
            syncDialog();
            refresh();
            if (narrow.matches) get('products-back').focus({preventScroll:true});
        }

        function cancelProducts() {
            clearTimeout(productTimer);
            productController?.abort();
            productController = null;
            productSearch.removeAttribute('aria-busy');
        }

        function parameters(kind, query, nextPage) {
            const params = new URLSearchParams({level:kind, q:query.trim(), page:nextPage,
                chooser:'1', stock_only:stock.checked ? '1' : '0'});
            const category = sub.value || main.value;
            if (category) params.set('category_id', category);
            return params;
        }

        function loadProducts(delay = 0, append = false) {
            cancelProducts();
            if (!append) {
                cancel();
                product = null;
                productList.replaceChildren();
                search.value = '';
                open(false);
                syncDialog();
            }
            message();
            get('product-reset').hidden = !productSearch.value;
            get('product-retry').hidden = true;
            productSearch.setAttribute('aria-busy','true');
            productStatus.textContent = 'در حال جست‌وجوی کالا…';
            productMore.hidden = true;
            productTimer = setTimeout(async () => {
                const request = new AbortController();
                productController = request;
                const params = parameters('product', productSearch.value, append ? productPage + 1 : 1);
                params.set('with_variants','1');
                try {
                    const result = await api('/lookup?' + params, 'GET', undefined, request.signal);
                    if (productController !== request) return;
                    productPage = result.page;
                    const first = productList.childElementCount;
                    for (const item of result.data) {
                        const button = document.createElement('button');
                        button.type = 'button';
                        button.dataset.productId = item.id;
                        button.setAttribute('aria-pressed','false');
                        const title = document.createElement('strong');
                        title.textContent = fa(item.label || item.name);
                        const description = document.createElement('small');
                        description.textContent = [item.code ? 'کد ' + fa(item.code) : '', num(item.variant_count) + ' تنوع'].filter(Boolean).join(' · ');
                        button.append(title, description);
                        button.onclick = () => chooseProduct(item);
                        productList.append(button);
                    }
                    productStatus.textContent = result.total ? num(result.total) + ' کالا' : 'کالایی پیدا نشد.';
                    productMore.hidden = !result.has_more;
                    if (append) productList.children[first]?.scrollIntoView({block:'nearest'});
                    else if (result.data.length && !narrow.matches && !review) chooseProduct(result.data[0]);
                } catch (e) {
                    if (productController !== request) return;
                    productStatus.textContent = 'دریافت کالاها انجام نشد.';
                    get('product-retry').hidden = false;
                    get('product-retry').onclick = () => loadProducts(0,append);
                    message(e.message);
                } finally {
                    if (productController === request) {
                        productController = null;
                        productSearch.removeAttribute('aria-busy');
                    }
                }
            }, delay);
        }

        function switchMode(value) {
            if (byProduct === value) return;
            byProduct = value;
            cancelProducts();
            product = null;
            search.value = '';
            filterExpanded = false;
            syncDialog();
            if (byProduct) loadProducts();
            else refresh();
            (byProduct ? productSearch : search).focus({preventScroll:true});
        }

        function changeFilters() {
            syncDialog();
            if (browsing()) loadProducts();
            else refresh();
        }

        opener.onclick = showDialog;
        apply.onclick = () => finish(true);
        get('cancel').onclick = get('close').onclick = () => finish(false);
        dialog.oncancel = e => { e.preventDefault(); finish(false); };
        // Search inputs otherwise consume Escape to clear their text before the dialog sees it.
        dialog.addEventListener('keydown', e => {
            if (e.key !== 'Escape' || e.isComposing) return;
            e.preventDefault();
            e.stopPropagation();
            finish(false);
        }, true);
        get('by-product').onclick = () => switchMode(true);
        get('flat').onclick = () => switchMode(false);
        get('filters-toggle').onclick = () => { filterExpanded = !filterExpanded; syncDialog(); };
        productSearch.oninput = () => loadProducts(230);
        productSearch.onkeydown = e => {
            if (!['Enter','ArrowDown'].includes(e.key) || e.isComposing) return;
            e.preventDefault();
            const first = productList.firstElementChild;
            if (e.key === 'Enter' && productList.childElementCount === 1) first.click();
            else first?.focus();
        };
        get('product-reset').onclick = () => {
            productSearch.value = '';
            loadProducts();
            productSearch.focus();
        };
        productMore.onclick = () => loadProducts(0,true);
        get('products-back').onclick = () => {
            cancel();
            const previous = productList.querySelector('[aria-pressed=true]');
            product = null;
            message();
            syncDialog();
            previous?.focus();
        };
        get('filter-reset').onclick = () => { resetFilters(); changeFilters(); };
        main.onchange = () => { setSubcategories(); changeFilters(); };
        sub.onchange = stock.onchange = changeFilters;
        function setSubcategories() {
            sub.replaceChildren(new Option('همهٔ زیردسته‌ها', ''));
            sub.disabled = !main.value;
            if (main.value) paths.filter(c => !c.main && c.top === Number(main.value))
                .forEach(c => sub.add(new Option(fa(c.name), c.id)));
        }

        function resetFilters() {
            main.value = '';
            stock.checked = false;
            setSubcategories();
        }

        function drawSelection() {
            const size = selection.size;
            get('selection').hidden = !size;
            get('open-label').textContent = size
                ? (level === 'product' ? num(size) + ' کالا' : num(size) + ' تنوع') + ' انتخاب شده · ویرایش'
                : level === 'product' ? 'جست‌وجو و انتخاب کالاها' : 'انتخاب کالا و تنوع‌های آن';
            syncDialog();
            reviewButton.textContent = review ? 'بازگشت به نتایج' : 'بررسی انتخاب‌ها (' + num(size) + ')';
            reviewButton.setAttribute('aria-pressed', String(review));
            const chips = get('chips');
            chips.replaceChildren();
            chips.hidden = review;
            if (review || !size) return;
            for (const [id, name] of selection) {
                const chip = document.createElement('button');
                chip.type = 'button';
                chip.dataset.remove = id;
                chip.title = fa(name);
                chip.setAttribute('aria-label', 'حذف ' + fa(name));
                const label = document.createElement('span');
                label.textContent = fa(name);
                chip.append(label, '×');
                chips.append(chip);
                if (chips.childElementCount === 3) break;
            }
            if (size > 3) {
                const rest = document.createElement('span');
                rest.textContent = num(size - 3) + ' مورد دیگر';
                chips.append(rest);
            }
        }

        function updateLabel() {
            syncDialog();
            get('label').textContent = review ? 'جست‌وجو در ' + num(selection.size) + ' انتخاب' :
                browsing() && product ? fa(product.label || product.name) :
                isCatalog() ? (level === 'product' ? 'نام یا کد کالا' : 'نام کالا، مدل یا کد تنوع') : 'جست‌وجو و انتخاب ' + labels[level];
            search.placeholder = review ? 'جست‌وجو در انتخاب‌ها…' :
                browsing() ? 'جست‌وجوی مدل، رنگ یا کد تنوع…' :
                level === 'variant' ? 'جست‌وجو در همهٔ تنوع‌ها…' : 'نام یا کد ' + labels[level] + '…';
            get('reset').hidden = !search.value;
        }

        function message(text = '') {
            get('error').hidden = !text;
            get('error').textContent = text;
        }

        function activate(i) {
            list.children[active]?.classList.remove('slp-active');
            active = i;
            const node = list.children[i];
            if (!node) return search.removeAttribute('aria-activedescendant');
            node.classList.add('slp-active');
            search.setAttribute('aria-activedescendant', node.id);
            node.scrollIntoView({block: 'nearest'});
        }

        function open(show) {
            panel.hidden = !show;
            search.setAttribute('aria-expanded', String(show));
            if (!show) activate(-1);
        }

        function drawStatus() {
            status.textContent = total ? (rows.length === total ? num(total) : num(rows.length) + ' از ' + num(total)) + ' نتیجه'
                : 'نتیجه‌ای پیدا نشد.';
            all.hidden = review || total < 2;
            const complete = total > 0 && (local() ? matches.every(r => selection.has(r.id)) :
                bulkIds ? bulkIds.every(id => selection.has(id)) :
                    rows.length === total && rows.every(r => selection.has(r.id)));
            all.textContent = complete ? 'همهٔ نتایج انتخاب شدند' : 'انتخاب همهٔ ' + num(total) + ' نتیجه';
            all.disabled = total > maxSelected || complete;
            if (!all.hidden && total > maxSelected) status.textContent = 'بیش از ' + num(maxSelected) + ' نتیجه، جست‌وجو را محدودتر کنید.';
            more.hidden = !hasMore;
            more.disabled = false;
        }

        function render(items, append = false) {
            if (!append) {
                activate(-1);
                rows = [];
                list.replaceChildren();
            }
            const fragment = document.createDocumentFragment();
            items.forEach(item => {
                const id = Number(item.id), name = String(item.name);
                const option = document.createElement('div');
                option.id = 'catalog-option-' + rows.length;
                option.className = 'slp-option';
                option.setAttribute('role', 'option');
                option.setAttribute('aria-selected', String(selection.has(id)));
                option.dataset.id = id;
                option.dataset.option = rows.length;
                if (isCatalog() && !review) {
                    const content = document.createElement('span');
                    const title = document.createElement('bdi');
                    title.textContent = fa(level === 'variant' && !browsing() ? name : item.label || name);
                    content.append(title);
                    if (item.code && (level === 'product' || browsing())) {
                        const code = document.createElement('small');
                        code.textContent = 'کد ' + fa(item.code);
                        content.append(code);
                    }
                    const metric = document.createElement('span');
                    metric.className = 'slp-metric';
                    metric.textContent = level === 'product' ? num(item.variant_count) + ' تنوع' :
                        item.stock > 0 ? num(item.stock) + ' عدد' : 'ناموجود';
                    metric.classList.toggle('slp-zero', level === 'variant' && !item.stock);
                    option.append(content, metric);
                } else option.textContent = fa(name);
                fragment.append(option);
                rows.push({id, name});
            });
            list.append(fragment);
            ready = true;
            drawStatus();
        }

        function localResults(size = chunk) {
            const words = normalize(search.value).split(' ');
            const source = review ? toArray(selection) : paths.filter(c => c.main === (level === 'main'));
            matches = source.filter(row => {
                const name = normalize(row.name);
                return words.every(w => name.includes(w));
            });
            total = matches.length;
            hasMore = total > size;
            render(matches.slice(0, size));
        }

        function cancel() {
            clearTimeout(timer);
            controller?.abort();
            controller = null;
            bulk = false;
            syncDialog();
            search.removeAttribute('aria-busy');
        }

        async function fetchRows(action = 'lookup') {
            cancel();
            const request = new AbortController();
            controller = request;
            bulk = action === 'all';
            const append = action === 'more';
            retry.hidden = true;
            message();
            more.disabled = all.disabled = true;
            status.textContent = bulk ? 'در حال انتخاب همهٔ نتایج…' : 'در حال جست‌وجو…';
            search.setAttribute('aria-busy', 'true');
            syncDialog();
            const params = parameters(level, search.value, append ? page + 1 : 1);
            if (browsing()) params.set('product_id', product.id);
            if (bulk) params.set('all', '1');
            try {
                const result = await api('/lookup?' + params, 'GET', undefined, request.signal);
                if (controller !== request) return;
                if (bulk) {
                    if (result.has_more || result.data.length !== result.total) throw new Error('همهٔ نتایج دریافت نشدند.');
                    bulkIds = result.data.map(item => Number(item.id));
                    bulk = false;
                    addAll(result.data);
                } else {
                    page = result.page;
                    total = result.total;
                    hasMore = result.has_more;
                    const start = rows.length;
                    render(result.data, append);
                    if (append && rows.length > start) list.children[start].scrollIntoView({block:'nearest'});
                }
            } catch (e) {
                if (controller !== request) return;
                if (ready) drawStatus();
                else status.textContent = 'دریافت نتایج انجام نشد.';
                message(e.message || 'دریافت اطلاعات انجام نشد.');
                retry.hidden = false;
                retry.onclick = () => fetchRows(action);
            } finally {
                if (controller === request) {
                    controller = null;
                    bulk = false;
                    syncDialog();
                    search.removeAttribute('aria-busy');
                }
            }
        }

        function refresh(delay = 0) {
            cancel();
            message();
            updateLabel();
            activate(-1);
            open(true);
            ready = false;
            bulkIds = null;
            page = total = 0;
            hasMore = false;
            rows = [];
            list.replaceChildren();
            more.hidden = all.hidden = retry.hidden = true;
            if (local()) return localResults();
            status.textContent = 'در حال جست‌وجو…';
            search.setAttribute('aria-busy', 'true');
            timer = setTimeout(fetchRows, delay);
        }

        function showResults() {
            if (!panel.hidden || (isCatalog() && !dialog.open)) return;
            if (ready) open(true);
            else refresh();
        }

        function setReview(value) {
            if (value) {
                cancelProducts();
                previousQuery = search.value;
            }
            review = value;
            search.value = value ? '' : previousQuery;
            drawSelection();
            if (browsing() && (!product || !productList.childElementCount)) {
                loadProducts();
                productSearch.focus({preventScroll:true});
            } else {
                refresh();
                search.focus({preventScroll:true});
            }
        }

        function changed() {
            message();
            if (review && !selection.size) setReview(false);
            else {
                drawSelection();
                if (review) {
                    const top = list.scrollTop, index = active;
                    updateLabel();
                    localResults(Math.max(chunk, rows.length));
                    list.scrollTop = top;
                    if (index >= 0) activate(Math.min(index, rows.length - 1));
                } else if (ready) {
                    for (const option of list.children) {
                        option.setAttribute('aria-selected', String(selection.has(Number(option.dataset.id))));
                    }
                    drawStatus();
                }
            }
            get('announcement').textContent = num(selection.size) + ' مورد انتخاب شده';
            if (!dialog.open) onChange(selected());
        }

        function toggle(row) {
            if (!row) return;
            if (bulk) cancel();
            if (!selection.delete(row.id)) {
                if (selection.size >= maxSelected) return message('حداکثر ' + num(maxSelected) + ' مورد قابل انتخاب است.');
                selection.set(row.id, row.name);
            }
            changed();
        }

        function addAll(items) {
            const union = new Map(selection);
            for (const item of items) union.set(Number(item.id), item.name);
            if (union.size > maxSelected) {
                drawStatus();
                return message('تعداد انتخاب‌ها از ' + num(maxSelected) + ' بیشتر می‌شود. فیلتر را محدودتر کنید.');
            }
            selection = union;
            changed();
        }

        paths.filter(c => c.main).forEach(c => main.add(new Option(fa(c.name), c.id)));
        search.onfocus = search.onclick = showResults;
        search.oninput = () => refresh(230);
        search.onkeydown = event => {
            if (event.isComposing) return;
            if (event.key === 'Escape') {
                event.preventDefault();
                if (review) setReview(false);
                else open(false);
            } else if (['ArrowDown','ArrowUp'].includes(event.key)) {
                event.preventDefault();
                showResults();
                const step = event.key === 'ArrowDown' ? 1 : -1;
                if (rows.length) activate(active < 0 ? (step > 0 ? 0 : rows.length - 1) : (active + step + rows.length) % rows.length);
            } else if (event.key === 'Enter') {
                event.preventDefault();
                if (panel.hidden) showResults();
                else if (active >= 0 || rows.length === 1) toggle(rows[Math.max(active, 0)]);
            }
        };
        get('reset').onclick = () => { search.value = ''; refresh(); search.focus(); };
        reviewButton.onclick = () => setReview(!review);
        get('clear').onclick = () => {
            if (bulk) cancel();
            selection.clear();
            changed();
            if (!pane.hidden) search.focus();
        };
        get('chips').onclick = event => {
            const chip = event.target.closest('[data-remove]');
            if (!chip) return;
            toggle({id:Number(chip.dataset.remove)});
            (isCatalog() ? opener : search).focus({preventScroll:true});
        };
        list.onmousedown = e => { if (e.target.closest('[role=option]')) e.preventDefault(); };
        list.onclick = e => {
            const node = e.target.closest('[role=option]');
            if (node) toggle(rows[node.dataset.option]);
        };
        more.onclick = () => {
            if (!local()) return fetchRows('more');
            const start = rows.length;
            hasMore = total > start + chunk;
            render(matches.slice(start, start + chunk), true);
            list.children[start]?.scrollIntoView({block:'nearest'});
        };
        all.onclick = () => {
            if (local()) addAll(matches);
            else if (rows.length === total) addAll(rows);
            else fetchRows('all');
        };
        // Closing the inline result list on pointerdown would move the wizard's Next
        // button before its click has fired.
        document.addEventListener('click', event => { if (!dialog.open && !event.composedPath().includes(root)) open(false); }, true);
        root.addEventListener('keydown', event => {
            if (event.key === 'Tab') requestAnimationFrame(() => { if (!dialog.open && !root.contains(document.activeElement)) open(false); });
        });
        return {
            setLevel(next, items = []) {
                cancel();
                open(false);
                level = next;
                byProduct = false;
                opener.hidden = !isCatalog();
                pane.hidden = false;
                if (isCatalog()) {
                    choices.append(pane);
                    get('basket').append(get('actions'));
                    get('notice').append(get('feedback'));
                } else {
                    get('inline').append(pane);
                    get('selection').prepend(get('actions'));
                    get('actions').hidden = false;
                    root.append(get('feedback'));
                }
                selection = byId(items);
                ready = review = false;
                bulkIds = null;
                search.value = previousQuery = '';
                rows = matches = [];
                list.replaceChildren();
                message();
                resetFilters();
                updateLabel();
                drawSelection();
            },
            selected,
            focus() { if (isCatalog()) showDialog(); else {search.focus(); showResults();} },
            busy: () => bulk,
            close: () => dialog.open ? finish(false) : open(false)
        };
    };
})();
