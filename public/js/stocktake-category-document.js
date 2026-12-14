document.addEventListener('DOMContentLoaded', () => {
    'use strict';
    const app = document.getElementById('categoryCountApp');
    if (!app) return;

    let seed;
    try {
        seed = JSON.parse(document.getElementById('categoryDocumentSeed').textContent);
    } catch (_) {
        return;
    }

    const ids = ['Category','Subcategory','Show','Search','Rows','More','LoadAll','Save','Status','Summary','Recovery','Restore','Discard'];
    const ui = Object.fromEntries(ids.map(id => ['cd' + id, document.getElementById('cd' + id)]).map(([key, value]) => [key.replace('cd', ''), value]));
    const counts = new Map();
    const savedVariantIds = new Set();
    const removed = new Set();
    const invalid = new Map();
    const rows = new Map();

    let documentId = Number(seed.id) || null;
    let reviewToken = seed.review_token || null;
    let categoryId = Number(seed.category_id) || 0;
    let afterId = 0;
    let hasMore = false;
    let loading = false;
    let saving = false;
    let loadingAll = false;
    let dirty = false;
    let query = '';
    let timer = null;
    let controller = null;
    let generation = 0;
    let pending = null;
    let navigating = false;
    let autosaveTimer = null;

    const storagePrefix = 'inventory.stocktake.category-document.v2:' + seed.user_id + ':';
    let storageKey = storagePrefix + (documentId || 'new');
    const fa = value => Number(value || 0).toLocaleString('fa-IR');
    const make = (tag, className, text) => {
        const node = document.createElement(tag);
        if (className) node.className = className;
        if (text !== undefined) node.textContent = String(text);
        return node;
    };
    const normalize = value => String(value ?? '')
        .replace(/[۰-۹]/g, digit => String('۰۱۲۳۴۵۶۷۸۹'.indexOf(digit)))
        .replace(/[٠-٩]/g, digit => String('٠١٢٣٤٥٦٧٨٩'.indexOf(digit)))
        .trim();
    const validCount = value => /^\d+$/.test(value)
        && Number.isSafeInteger(Number(value))
        && Number(value) <= 2147483647;

    for (const item of seed.items || []) {
        const id = Number(item.variant_id);
        const quantity = normalize(item.actual_quantity);
        if (Number.isSafeInteger(id) && id > 0 && validCount(quantity)) {
            counts.set(id, quantity);
            savedVariantIds.add(id);
        }
    }

    function notice(message, error = false) {
        ui.Status.textContent = message;
        ui.Status.classList.toggle('is-error', error);
    }

    function readRecovery() {
        let durable = null;
        try { durable = globalThis.localStorage.getItem(storageKey); } catch (_) {}
        try {
            const snapshot = JSON.parse(durable || globalThis.sessionStorage.getItem(storageKey) || 'null');
            return snapshot
                && snapshot.version === 2
                && snapshot.user_id === seed.user_id
                && Number(snapshot.document_id || 0) === Number(seed.id || 0)
                && Array.isArray(snapshot.counts)
                && snapshot.counts.length <= 50000
                && Array.isArray(snapshot.removed)
                && Array.isArray(snapshot.rows)
                ? snapshot : null;
        } catch (_) {
            return null;
        }
    }

    let recovery = readRecovery();

    function persist() {
        if (!categoryId || recovery || (!dirty && !pending)) return true;
        try {
            const snapshot = JSON.stringify({
                version: 2,
                user_id: seed.user_id,
                document_id: documentId,
                category_id: categoryId,
                review_token: reviewToken,
                counts: [...counts],
                removed: [...removed],
                invalid: [...invalid],
                rows: [...rows.values()].slice(0, 60),
                pending,
            });
            try {
                globalThis.localStorage.setItem(storageKey, snapshot);
            } catch (_) {
                globalThis.sessionStorage.setItem(storageKey, snapshot);
            }
            return true;
        } catch (_) {
            return false;
        }
    }

    function checkpoint() {
        if (!persist()) {
            notice('نسخه بازیابی مرورگر حفظ نشد؛ فضای ذخیره را بررسی کنید و فعلاً صفحه را نبندید.', true);
        }
    }

    function showCategoryOption(id, name) {
        if (![...(ui.Category.options || [])].some(option => Number(option.value) === Number(id))) {
            const option = make('option', '', name || 'دسته بازیابی‌شده');
            option.value = String(id);
            ui.Category.append(option);
        }
        ui.Category.value = String(id);
    }

    function controls() {
        const fieldsLocked = saving || Boolean(pending) || navigating || Boolean(recovery);
        ui.Category.disabled = Boolean(documentId) || fieldsLocked || loadingAll;
        ui.Subcategory.disabled = Boolean(documentId) || fieldsLocked || loadingAll || !ui.Category.value;
        ui.Show.disabled = Boolean(documentId) || fieldsLocked || loading || loadingAll;
        ui.Search.disabled = fieldsLocked || loadingAll || !categoryId;
        ui.More.hidden = !hasMore;
        ui.More.disabled = loading || fieldsLocked || loadingAll;
        ui.LoadAll.hidden = !hasMore && !loadingAll;
        ui.LoadAll.disabled = fieldsLocked;
        ui.LoadAll.textContent = loadingAll ? 'توقف دریافت' : 'نمایش همه کالاها';
        ui.Save.disabled = saving || navigating || Boolean(recovery) || invalid.size > 0
            || !categoryId || (!pending && counts.size === 0);
        ui.Save.textContent = pending ? 'بازیابی نتیجه ذخیره' : 'ذخیره یک سند و بررسی شمارش';
        ui.Discard.disabled = Boolean(recovery?.pending);
        for (const input of ui.Rows.querySelectorAll('[data-count]')) {
            input.disabled = fieldsLocked;
        }

        const zeroCount = [...counts.values()].filter(value => Number(value) === 0).length;
        ui.Summary.textContent = fa(rows.size) + ' تنوع نمایش‌داده‌شده · '
            + fa(counts.size) + ' تنوع صریحاً شمارش‌شده · '
            + fa(zeroCount) + ' شمارش با مقدار صفر · خانه خالی یعنی شمارش‌نشده و در سند اعمال نمی‌شود.';
    }

    function renderRow(row) {
        const id = Number(row.variant_id);
        if (rows.has(id)) return;
        rows.set(id, row);

        const tr = make('tr');
        const name = make('td', 'cd-name');
        name.dataset.label = 'کالا و تنوع';
        name.append(
            make('strong', '', row.product_name),
            make('span', '', row.name || ''),
            make('small', '', row.sku || '')
        );
        const warnings = make('div', 'cd-warnings');
        warnings.hidden = Number(counts.get(id) ?? row.expected_physical) <= 0;
        for (const label of row.catalog_warnings || []) warnings.append(make('span', '', label));
        name.append(warnings);
        tr.append(name);

        const figures = [
            ['موجودی انبار مرکزی', row.system_available],
            ['رزرو فعال', row.active_reserved],
            ['صف جمع‌آوری', row.queue_total],
        ];
        for (const [label, value] of figures) {
            const cell = make('td', 'cd-number', fa(value));
            cell.dataset.label = label;
            tr.append(cell);
        }

        const inbound = make('td', 'cd-number');
        inbound.dataset.label = 'صف ورودی موجودی';
        const incoming = row.incoming_queue || {central:0,other:0,documents:[]};
        const details = make('details');
        details.append(make('summary','','مرکزی: '+fa(incoming.central)+' · سایر: '+fa(incoming.other)));
        details.append(make('small','','تحویل‌نشده؛ به موجودی شمارش اضافه نمی‌شود.'));
        for (const doc of incoming.documents || []) details.append(make('p','',String(doc.number)+' · سند '+String(doc.source || '—')+' · '+String(doc.warehouse)+' · '+fa(doc.quantity)+' عدد'));
        inbound.append(details); tr.append(inbound);
        const actual = make('td', 'cd-actual');
        actual.dataset.label = 'شمارش واقعی';
        const input = make('input', 'form-control');
        input.type = 'text';
        input.inputMode = 'numeric';
        input.autocomplete = 'off';
        input.maxLength = 12;
        input.dataset.count = String(id);
        input.value = invalid.get(id) ?? counts.get(id) ?? '';
        input.setAttribute('aria-label', 'شمارش ' + row.product_name + ' ' + (row.name || ''));
        if (invalid.has(id)) input.setCustomValidity('عدد صحیح نامنفی وارد کنید.');
        actual.append(input);
        tr.append(actual);

        const diff = make('td', 'cd-diff');
        diff.dataset.label = 'اختلاف';
        diff.dataset.diff = String(id);
        if (counts.has(id)) {
            const difference = Number(counts.get(id)) - Number(row.expected_physical || 0);
            diff.textContent = (difference > 0 ? '+' : '') + fa(difference);
        } else {
            diff.textContent = '—';
        }
        tr.append(diff);
        ui.Rows.append(tr);
    }

    function resetListing() {
        generation++;
        controller?.abort();
        controller = null;
        loading = false;
        afterId = 0;
        hasMore = true;
        rows.clear();
        ui.Rows.replaceChildren();
    }

    async function page() {
        if (loading || !hasMore || !categoryId || saving || pending) return false;
        loading = true;
        const current = generation;
        controller = new AbortController();
        controls();

        try {
            const url = new URL(seed.rows_url, location.origin);
            url.searchParams.set('category_id', String(categoryId));
            url.searchParams.set('after_id', String(afterId));
            url.searchParams.set('limit', '60');
            if (documentId) url.searchParams.set('document_id', String(documentId));
            if (query) url.searchParams.set('q', query);

            const response = await fetch(url, {
                credentials: 'same-origin',
                headers: {Accept: 'application/json'},
                signal: controller.signal,
            });
            const result = await response.json();
            if (!response.ok) throw new Error(result.message || 'دریافت کالاها ناموفق بود.');

            const next = Number(result.next_cursor);
            if (!Array.isArray(result.rows)
                || (result.has_more && (!result.rows.length || !Number.isSafeInteger(next) || next <= afterId))) {
                throw new Error('صفحه‌بندی کالاها معتبر نیست.');
            }
            if (current !== generation) return false;

            result.rows.forEach(renderRow);
            afterId = Number.isFinite(next) ? next : afterId;
            hasMore = Boolean(result.has_more);
            notice(documentId
                ? 'شمارش‌های ذخیره‌شده از سند خوانده شدند؛ خانه خالی به معنی شمارش‌نشده است و فقط عددهای صریح ذخیره می‌شوند.'
                : hasMore
                    ? 'بخش اول کالاها دریافت شد. می‌توانید ادامه را ببینید یا فقط تنوع‌هایی را که شمارش کرده‌اید ذخیره کنید.'
                    : 'کالاها دریافت شدند. هیچ مقداری به‌صورت پیش‌فرض صفر نیست؛ صفر را فقط برای موجودی واقعاً صفر وارد کنید.');
            checkpoint();
            return true;
        } catch (error) {
            if (current === generation) {
                notice(error.name === 'AbortError'
                    ? 'دریافت متوقف شد؛ شمارش‌های واردشده حفظ شدند.'
                    : error.message, true);
            }
            return false;
        } finally {
            if (current === generation) {
                loading = false;
                controller = null;
                controls();
            }
        }
    }

    async function start(selected) {
        if (saving || pending || (documentId && categoryId && selected !== categoryId)) return;
        if (categoryId && selected !== categoryId && dirty
            && !window.confirm('شمارش‌های ذخیره‌نشده این دسته کنار گذاشته شوند؟')) return;

        if (selected !== categoryId) {
            counts.clear();
            savedVariantIds.clear();
            removed.clear();
            invalid.clear();
            dirty = false;
        }
        categoryId = selected;
        query = '';
        ui.Search.value = '';
        loadingAll = false;
        resetListing();
        await page();
    }

    function accept(result, review = true) {
        const id = Number(result.document_id || result.document?.id);
        const target = new URL(result.view_url || '', location.origin);
        if (!Number.isSafeInteger(id) || id < 1 || !result.view_url
            || target.origin !== location.origin
            || !['http:', 'https:'].includes(target.protocol)
            || !target.pathname.startsWith('/stock-count-documents/')) {
            throw new Error('پاسخ ذخیره معتبر نیست؛ نتیجه درخواست را بازیابی کنید.');
        }

        pending = null;
        dirty = false;
        documentId = id;
        reviewToken = result.review_token || result.document?.review_token;
        seed.review_url = target.href;
        savedVariantIds.clear();
        for (const variant of counts.keys()) savedVariantIds.add(variant);
        removed.clear();
        try {
            globalThis.localStorage.removeItem(storageKey);
            globalThis.sessionStorage.removeItem(storageKey);
        } catch (_) {
        }
        if (!review) {
            const edit = new URL(result.document?.edit_url || '/stock-count-documents/' + id + '/edit', location.origin);
            if (edit.origin === location.origin) {
                storageKey = storagePrefix + id;
                history.replaceState(null, '', edit.href);
            }
            notice(fa(counts.size) + ' تنوع ذخیره شد · ' +
                new Date().toLocaleTimeString('fa-IR', {hour:'2-digit', minute:'2-digit'}));
            controls();
            return;
        }
        navigating = true;
        notice('یک سند برای تنوع‌های شمارش‌شده ذخیره شد؛ صفحه بررسی در حال بازشدن است.');
        const link = make('a', 'ms-2', 'بازکردن صفحه بررسی');
        link.href = target.href;
        ui.Status.append(link);
        controls();
        location.assign(target.href);
    }

    function scheduleSave() {
        clearTimeout(autosaveTimer);
        autosaveTimer = setTimeout(() => save(true), 1700);
    }

    async function save(trigger = false) {
        const automatic = trigger === true;
        if (ui.Save.disabled || saving || navigating) return;
        if (automatic && (!dirty || navigator.onLine === false)) return;
        if (!automatic && documentId && !dirty && !pending && seed.review_url) {
            location.assign(seed.review_url);
            return;
        }
        saving = true;
        try {
            if (!pending) {
                const uuid = globalThis.crypto?.randomUUID?.();
                if (!uuid) throw new Error('ایجاد شناسه امن درخواست ممکن نیست؛ از اتصال امن استفاده کنید.');
                pending = {
                    request_id: uuid,
                    category_id: categoryId,
                    ...(documentId ? {
                        document_id: documentId,
                        expected_review_token: reviewToken,
                    } : {}),
                    actual_quantities: Object.fromEntries(counts),
                    removed_variant_ids: [...removed],
                };
            }

            controls();
            if (!persist()) throw new Error('حفظ نسخه بازیابی ممکن نشد؛ درخواست ارسال نشد.');
            notice('در حال ذخیره یک سند فقط برای تنوع‌های شمارش‌شده؛ موجودی مرکزی هنوز تغییر نمی‌کند...');
            const response = await fetch(seed.save_url, {
                method: 'POST',
                credentials: 'same-origin',
                headers: {
                    Accept: 'application/json',
                    'Content-Type': 'application/json',
                    'X-CSRF-TOKEN': document.querySelector('meta[name=csrf-token]')?.content || '',
                },
                body: JSON.stringify(pending),
            });
            const result = await response.json().catch(() => ({}));
            if (!response.ok) {
                if (response.status >= 400 && response.status < 500) pending = null;
                throw new Error([
                    result.message,
                    result.errors && Object.values(result.errors).flat().join('، '),
                ].filter(Boolean).join(' · ') || 'ذخیره انجام نشد.');
            }
            accept(result, !automatic);
        } catch (error) {
            notice((error.message || 'پاسخ ذخیره دریافت نشد.')
                + (pending ? ' نتیجه هنوز مشخص نیست؛ برای جلوگیری از سند تکراری فقط «بازیابی نتیجه ذخیره» را بزنید.' : ''), true);
            checkpoint();
        } finally {
            saving = false;
            controls();
        }
    }

    async function restore() {
        if (!recovery || saving || pending) return;
        try {
            const snapshot = recovery;
            const restored = new Map(snapshot.counts.map(([id, value]) => [Number(id), String(value)]));
            if ([...restored].some(([id, value]) => !Number.isSafeInteger(id) || id < 1 || !validCount(value))) {
                throw new Error('نسخه بازیابی شمارش معتبر نیست.');
            }
            const restoredRemoved = new Set(snapshot.removed.map(Number));
            if ([...restoredRemoved].some(id => !Number.isSafeInteger(id) || id < 1 || !savedVariantIds.has(id))
                || [...restored.keys()].some(id => restoredRemoved.has(id))) {
                throw new Error('فهرست تنوع‌های حذف‌شده در نسخه بازیابی معتبر نیست.');
            }
            if (snapshot.pending && (!/^[0-9a-f-]{36}$/i.test(snapshot.pending.request_id || '')
                || Number(snapshot.pending.category_id) !== Number(snapshot.category_id))) {
                throw new Error('شناسه درخواست بازیابی معتبر نیست.');
            }

            counts.clear();
            for (const [id, value] of restored) counts.set(id, value);
            removed.clear();
            for (const id of restoredRemoved) removed.add(id);
            invalid.clear();
            for (const [id, value] of snapshot.invalid || []) invalid.set(Number(id), String(value));
            categoryId = Number(snapshot.category_id);
            documentId = Number(snapshot.document_id) || null;
            reviewToken = snapshot.review_token || null;
            pending = snapshot.pending || null;
            dirty = true;

            showCategoryOption(categoryId, seed.category_name || 'دسته بازیابی‌شده');
            ui.Subcategory.value = '';
            ui.Recovery.hidden = true;
            recovery = null;
            query = '';
            ui.Search.value = '';
            resetListing();
            for (const row of snapshot.rows || []) renderRow(row);
            controls();
            checkpoint();

            if (pending) {
                const url = new URL('/stock-count-documents/requests/' + encodeURIComponent(pending.request_id), location.origin);
                url.searchParams.set('operation', 'unified_save');
                const response = await fetch(url, {
                    credentials: 'same-origin',
                    headers: {Accept: 'application/json'},
                });
                if (response.ok) {
                    accept(await response.json());
                    return;
                }
                if (response.status !== 404) {
                    const result = await response.json().catch(() => ({}));
                    throw new Error(result.message || 'بازیابی نتیجه ذخیره قبلی ناموفق بود.');
                }
                notice('نتیجه ذخیره قبلی هنوز ثبت نشده است؛ مقادیر قفل هستند. برای تکرار امن همان درخواست، «بازیابی نتیجه ذخیره» را بزنید.', true);
            } else {
                await page();
            }
        } catch (error) {
            notice(error.message || 'بازیابی انجام نشد؛ هیچ موجودی تغییر نکرد.', true);
        } finally {
            controls();
        }
    }

    ui.Rows.addEventListener('input', event => {
        const field = event.target.closest('[data-count]');
        if (!field || saving || pending || navigating || recovery) return;

        const id = Number(field.dataset.count);
        const value = normalize(field.value);
        dirty = true;

        if (value === '') {
            invalid.delete(id);
            field.setCustomValidity('');
            counts.delete(id);
            if (savedVariantIds.has(id)) removed.add(id);
            else removed.delete(id);
        } else if (!validCount(value)) {
            invalid.set(id, field.value);
            field.setCustomValidity('فقط عدد صحیح نامنفی مجاز است.');
        } else {
            invalid.delete(id);
            field.setCustomValidity('');
            field.value = value;
            counts.set(id, value);
            removed.delete(id);
        }

        const row = rows.get(id);
        const warnings = field.closest('tr')?.querySelector('.cd-warnings');
        if (warnings) warnings.hidden = Number(counts.get(id) ?? row?.expected_physical) <= 0;
        for (const tr of ui.Rows.children || []) {
            for (const cell of tr.children || []) {
                if (cell.dataset?.diff === String(id)) {
                    if (invalid.has(id) || !counts.has(id)) {
                        cell.textContent = '—';
                    } else {
                        const difference = Number(counts.get(id)) - Number(row?.expected_physical || 0);
                        cell.textContent = (difference > 0 ? '+' : '') + fa(difference);
                    }
                }
            }
        }

        controls();
        checkpoint();
        scheduleSave();
    });

    window.addEventListener('online', scheduleSave);
    ui.Rows.addEventListener('keydown', event => {
        const field = event.target.closest('[data-count]');
        if (!field || event.key !== 'Enter') return;
        event.preventDefault();
        const fields = [...ui.Rows.querySelectorAll('[data-count]')];
        fields[fields.indexOf(field) + 1]?.focus();
    });

    ui.Show.addEventListener('click', async () => {
        const selected = Number(ui.Subcategory.value || ui.Category.value);
        if (!Number.isSafeInteger(selected) || selected < 1) {
            notice('ابتدا دسته‌بندی را انتخاب کنید.', true);
            return;
        }
        if (recovery && !window.confirm('نسخه قبلی مرورگر کنار گذاشته شود و شمارش جدیدی شروع شود؟ اسناد ذخیره‌شده روی سرور باقی می‌مانند.')) return;
        recovery = null;
        ui.Recovery.hidden = true;
        await start(selected);
    });

    ui.More.addEventListener('click', page);
    ui.LoadAll.addEventListener('click', async () => {
        if (loadingAll) {
            loadingAll = false;
            controller?.abort();
            controls();
            return;
        }
        if (saving || pending || loading) return;
        loadingAll = true;
        controls();
        try {
            while (loadingAll && hasMore) {
                if (!await page()) break;
            }
        } finally {
            loadingAll = false;
            controls();
        }
    });

    ui.Search.addEventListener('input', () => {
        clearTimeout(timer);
        timer = setTimeout(async () => {
            if (!categoryId || saving || pending || loadingAll) return;
            const next = ui.Search.value.trim();
            if (next === query) return;
            query = next;
            resetListing();
            await page();
        }, 320);
    });

    ui.Category.addEventListener('change', async () => {
        if (documentId || pending || saving) return;
        ui.Subcategory.replaceChildren(make('option', '', 'همه زیردسته‌ها'));
        ui.Subcategory.value = '';
        controls();
        if (!ui.Category.value) return;
        const selected = ui.Category.value;
        try {
            const url = new URL(app.dataset.subcategoriesUrl, location.origin);
            url.searchParams.set('category_id', selected);
            const response = await fetch(url, {
                headers: {Accept: 'application/json'},
                credentials: 'same-origin',
            });
            const result = await response.json();
            if (!response.ok) throw new Error('دریافت زیردسته‌ها ناموفق بود.');
            if (ui.Category.value !== selected) return;
            for (const item of result) {
                const option = make('option', '', item.name);
                option.value = String(item.id);
                ui.Subcategory.append(option);
            }
        } catch (error) {
            notice(error.message, true);
        }
    });

    ui.Save.addEventListener('click', save);
    ui.Restore.addEventListener('click', restore);
    ui.Discard.addEventListener('click', () => {
        if (recovery?.pending) return;
        if (!window.confirm('فقط نسخه مرورگر کنار گذاشته شود؟ سند ذخیره‌شده روی سرور باقی می‌ماند.')) return;
        try {
            globalThis.localStorage.removeItem(storageKey);
            globalThis.sessionStorage.removeItem(storageKey);
        } catch (_) {
        }
        recovery = null;
        ui.Recovery.hidden = true;
        controls();
        checkpoint();
    });

    ui.Recovery.hidden = !recovery;
    controls();
    window.addEventListener('beforeunload', event => {
        if (navigating || (!dirty && !pending && !saving)) return;
        event.preventDefault();
        event.returnValue = '';
    });

    if (categoryId) {
        showCategoryOption(categoryId, seed.category_name || 'دسته انتخابی');
        hasMore = true;
        page();
    }
});
