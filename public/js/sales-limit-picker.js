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
        root.classList.add('slp');
        root.innerHTML = `
            <div class="slp-filters" id="catalog-filters" hidden>
                <label>دستهٔ اصلی<select id="catalog-main"><option value="">همهٔ دسته‌ها</option></select></label>
                <label>زیردسته<select id="catalog-category" disabled></select></label>
                <div class="slp-filter-row">
                    <label class="stock-filter"><input type="checkbox" id="catalog-stock"> فقط کالاهای موجود</label>
                    <button type="button" class="slp-link" id="catalog-filter-reset">پاک‌کردن فیلترها</button>
                </div>
            </div>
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
            <div class="slp-picked" id="catalog-selection" hidden>
                <div class="slp-picked-head">
                    <button type="button" class="slp-link" id="catalog-review" aria-pressed="false"></button>
                    <button type="button" class="slp-link slp-clear" id="catalog-clear">پاک‌کردن انتخاب‌ها</button>
                </div>
                <div id="catalog-chips" class="slp-chips"></div>
            </div>
            <div id="catalog-error" class="slp-error" role="alert" hidden></div>
            <span id="catalog-announcement" class="sr-only" role="status"></span>`;

        const get = name => root.querySelector('#catalog-' + name);
        const search = get('search'), list = get('results'), panel = get('panel'), more = root.querySelector('#lookup-more');
        const all = get('select-all'), retry = get('retry'), status = get('status'), reviewButton = get('review');
        const main = get('main'), sub = get('category'), stock = get('stock');
        let level, selection = new Map(), review = false, previousQuery = '';
        let page = 0, total = 0, hasMore = false, active = -1, rows = [], matches = [];
        let controller = null, timer = null, bulk = false, ready = false, bulkIds = null;
        const selected = () => Array.from(selection, ([id, name]) => ({id, name}));
        const isCatalog = () => level === 'product' || level === 'variant';
        const local = () => review || !isCatalog();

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
            get('filters').hidden = review || !isCatalog();
            get('label').textContent = review ? 'جست‌وجو در ' + num(selection.size) + ' انتخاب' : 'جست‌وجو و انتخاب ' + labels[level];
            search.placeholder = review ? 'جست‌وجو در انتخاب‌ها…' :
                isCatalog() ? 'نام یا کد ' + labels[level] + '…' : 'نام ' + labels[level] + '…';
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
                option.textContent = fa(name);
                fragment.append(option);
                rows.push({id, name});
            });
            list.append(fragment);
            ready = true;
            drawStatus();
        }

        function localResults(size = chunk) {
            const words = normalize(search.value).split(' ');
            const source = review ? selected() : paths.filter(c => c.main === (level === 'main'));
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
            const params = new URLSearchParams({level, q: search.value.trim(), page: append ? page + 1 : 1});
            if (isCatalog()) {
                const category = sub.value || main.value;
                if (category) params.set('category_id', category);
                params.set('stock_only', stock.checked ? '1' : '0');
            }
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
                drawStatus();
                message(e.message || 'دریافت اطلاعات انجام نشد.');
                retry.hidden = false;
                retry.onclick = () => fetchRows(action);
            } finally {
                if (controller === request) {
                    controller = null;
                    bulk = false;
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
            rows = [];
            list.replaceChildren();
            more.hidden = all.hidden = retry.hidden = true;
            if (local()) return localResults();
            status.textContent = 'در حال جست‌وجو…';
            search.setAttribute('aria-busy', 'true');
            timer = setTimeout(fetchRows, delay);
        }

        function showResults() {
            if (!panel.hidden) return;
            if (ready) open(true);
            else refresh();
        }

        function setReview(value) {
            if (value) previousQuery = search.value;
            review = value;
            search.value = value ? '' : previousQuery;
            drawSelection();
            refresh();
            search.focus({preventScroll:true});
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
            onChange(selected());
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
        main.onchange = () => { setSubcategories(); refresh(); };
        sub.onchange = stock.onchange = () => refresh();
        get('filter-reset').onclick = () => { resetFilters(); refresh(); };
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
            search.focus();
        };
        get('chips').onclick = event => {
            const chip = event.target.closest('[data-remove]');
            if (!chip) return;
            toggle({id:Number(chip.dataset.remove)});
            search.focus({preventScroll:true});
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
        document.addEventListener('click', event => { if (!event.composedPath().includes(root)) open(false); }, true);
        root.addEventListener('keydown', event => {
            if (event.key === 'Tab') requestAnimationFrame(() => { if (!root.contains(document.activeElement)) open(false); });
        });
        return {
            setLevel(next, items = []) {
                cancel();
                open(false);
                level = next;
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
            focus() { search.focus(); showResults(); },
            busy: () => bulk,
            close: () => open(false)
        };
    };
})();
