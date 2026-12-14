document.addEventListener('DOMContentLoaded', () => {
    'use strict';

    const app = document.getElementById('stocktakeCategoryApp');
    if (!app) return;

    const embedded = app.dataset.embedded === '1';
    const category = document.getElementById(embedded ? 'category' : 'scCategory');
    const subcategory = document.getElementById(embedded ? 'subcategory' : 'scSubcategory');
    const show = document.getElementById('scShow');
    const date = embedded ? document.querySelector('[name="document_date"]') : document.getElementById('scDate');
    const more = document.getElementById('scMore');
    const fillExpected = document.getElementById('scFillExpected');
    const zeroUncounted = document.getElementById('scZeroUncounted');
    const statusNode = document.getElementById('scStatus');
    const productsNode = document.getElementById('scProducts');
    const liveSearch = document.getElementById('scLiveSearch');
    const saveAll = document.getElementById('scSaveAll');
    const draftList = document.getElementById('scDraftList');
    const finalizeAll = document.getElementById('scFinalizeAll');
    const reviewSummary = document.getElementById('scReviewSummary');
    const toolbarStatus = document.getElementById('scToolbarStatus');
    const reviewButton = document.getElementById('scReview');
    const toolbar = document.getElementById('scBulkToolbar');
    const recoveryPanel = document.getElementById('scRecovery');
    const restoreButton = document.getElementById('scRestore');
    const discardRecovery = document.getElementById('scDiscardRecovery');
    const autosave = app.dataset.autosave === '1';
    const conflictList = document.getElementById('scConflictList');
    const conflictPanel = document.getElementById('scConflictPanel');
    const conflictJump = document.getElementById('scConflictJump');
    const comparison = document.getElementById('scComparison');
    const comparisonTitle = document.getElementById('scComparisonTitle');
    const comparisonRows = document.getElementById('scComparisonRows');
    const comparisonNote = document.getElementById('scComparisonNote');
    const comparisonApply = document.getElementById('scComparisonApply');
    const comparisonMore = document.getElementById('scComparisonMore');
    const saveStatus = autosave ? document.getElementById('scSaveStatus') : null;
    const rowFilter = autosave ? document.getElementById('scRowFilter') : null;
    const ownerId = String(app.dataset.userId || '');
    const storageKey = ownerId ? 'inventory.stocktake.workspace.v1:' + ownerId : '';
    const durableKey = storageKey + ':recovery';

    const groups = new Map();
    // Retain unsaved counts and saved draft links between searches.
    const entered = new Map();
    const saved = new Map();
    const documentIds = new Map();
    const knownProducts = new Map();
    const invalidCounts = new Map();
    const dirtyProducts = new Set();
    const conflicts = new Map();
    const confirmedRecounts = new Map();
    const savedQuantities = new Map();
    const savedMetadata = new Map();
    const finalized = new Set();
    const loadedRows = new Map();
    const knownVariantCounts = new Map();
    let bulkSaving = false;
    let bulkFinalizing = false;
    let bulkZeroing = false;
    let allCategoryLoaded = false;
    let reviewAcknowledged = false;
    let activeQuery = '';
    let searchTimer = null;
    let selectionId = 0;
    let afterId = 0;
    let hasMore = false;
    let loading = false;
    let loadingController = null;
    let sequence = 0;
    let pendingOperation = null;
    let scopeCategory = '';
    let scopeSubcategory = '';
    let scopeSubcategoryName = '';
    let autosaveTimer = null;
    let lastSavedAt = null;
    let saveError = '';
    let retries = 0;
    let comparing = null;
    let comparisonLimit = 50;
    let recoveredSnapshot = readWorkspace();

    function readWorkspace() {
        if (!storageKey) return null;
        let durable = null;
        try { if (autosave) durable = globalThis.localStorage?.getItem(durableKey); } catch (_) {}
        try {
            const value = JSON.parse(durable || globalThis.sessionStorage.getItem(storageKey) || 'null');
            return value && value.version === 1 && value.ownerId === ownerId &&
                Number.isSafeInteger(value.selectionId) && value.selectionId > 0 &&
                Array.isArray(value.rows) && value.rows.length <= 20000 && Array.isArray(value.entered) &&
                Array.isArray(value.metadata) ? value : null;
        } catch (_) { return null; }
    }

    function persistWorkspace() {
        if (!storageKey || !selectionId) return true;
        try {
            const snapshot = JSON.stringify({
                version:1, ownerId, selectionId, scopeCategory, scopeSubcategory, scopeSubcategoryName, date:date.value,
                rows:autosave ? [...loadedRows.values()].slice(0, 60) : [...loadedRows.values()],
                entered:[...entered].map(([id, values]) => [id,[...values]]),
                metadata:[...savedMetadata], knownProducts:[...knownProducts], invalidCounts:[...invalidCounts],
                dirtyProducts:[...dirtyProducts], finalized:[...finalized], saved:[...saved],
                savedQuantities:[...savedQuantities].map(([id, values]) => [id,[...values]]),
                conflicts:[...conflicts], confirmedRecounts:[...confirmedRecounts],
                pendingOperation, lastSavedAt,
            });
            if (autosave) {
                try {
                    globalThis.localStorage.setItem(durableKey, snapshot);
                } catch (_) {
                    globalThis.sessionStorage.setItem(storageKey, snapshot);
                }
            } else globalThis.sessionStorage.setItem(storageKey, snapshot);
            return true;
        } catch (_) { return false; }
    }

    function clearRecovery() {
        if (storageKey) {
            try {
                if (autosave) globalThis.localStorage.removeItem(durableKey);
                globalThis.sessionStorage.removeItem(storageKey);
            } catch (_) {}
        }
        recoveredSnapshot = null;
        if (recoveryPanel) recoveryPanel.hidden = true;
    }

    function checkpointWorkspace() {
        if (!persistWorkspace()) {
            notice('نسخه بازیابی شمارش در مرورگر حفظ نشد؛ فضای ذخیره این مرورگر را بررسی کنید و فعلاً صفحه را نبندید.',true);
        }
    }

    function requestId() {
        const value = globalThis.crypto?.randomUUID?.();
        if (!value) throw new Error('ایجاد شناسه امن درخواست ممکن نشد؛ صفحه را در اتصال امن باز کنید.');
        return value;
    }

    const fa = n => Number(n || 0).toLocaleString('fa-IR');
    const make = (tag, className, value) => {
        const node = document.createElement(tag);
        if (className) node.className = className;
        if (value !== undefined && value !== null) node.textContent = String(value);
        return node;
    };
    const notice = (message, error = false) => {
        statusNode.textContent = message;
        statusNode.classList.toggle('is-error', error);
        if (toolbarStatus) toolbarStatus.textContent = message;
    };

    function containsUnsavedCounts() {
        return Boolean(pendingOperation) || dirtyProducts.size > 0 || invalidCounts.size > 0 || [...entered].some(([productId, values]) => !saved.has(productId) &&
            [...values.values()].some(v => v !== ''));
    }

    function reset() {
        clearRecovery();
        clearTimeout(searchTimer);
        clearTimeout(autosaveTimer);
        autosaveTimer = null;
        entered.clear();
        saved.clear();
        documentIds.clear();
        knownProducts.clear();
        invalidCounts.clear();
        dirtyProducts.clear();
        conflicts.clear();
        confirmedRecounts.clear();
        if (comparison?.open) comparison.close();
        savedQuantities.clear();
        savedMetadata.clear();
        finalized.clear();
        loadedRows.clear();
        knownVariantCounts.clear();
        pendingOperation = null;
        lastSavedAt = null;
        saveError = '';
        allCategoryLoaded = false;
        reviewAcknowledged = false;
        date.disabled = false;
        draftList?.replaceChildren();
        if (liveSearch) liveSearch.value = '';
        activeQuery = '';
        clearListing();
        selectionId = 0;
    }

    function clearListing() {
        sequence++;
        loadingController?.abort();
        loadingController = null;
        loading = false;
        afterId = 0;
        hasMore = false;
        groups.clear();
        productsNode.replaceChildren();
        more.hidden = true;
        more.disabled = false;
    }

    function groupFor(row) {
        const id = Number(row.product_id);
        knownProducts.set(id, row.product_name);
        if (groups.has(id)) return groups.get(id);

        const card = make('section','sc-product');
        const header = make('header','sc-product-head');
        const headerTitle = make('div');
        headerTitle.append(make('strong','',row.product_name));
        const meta = make('div','sc-product-meta','محصول شماره ' + fa(id));
        headerTitle.append(meta);
        header.append(headerTitle);
        const flag = make('span','sc-muted','در انتظار شمارش');
        header.append(flag);
        card.append(header);

        const wrap = make('div','sc-table-wrap');
        const table = make('table');
        const head = make('thead');
        const trHead = make('tr');
        ['تنوع کالا','موجودی انبار مرکزی','رزرو فعال','موجودی در صف جمع‌آوری','صف ورودی موجودی','موجودی واقعی','اختلاف'].forEach(label =>
            trHead.append(make('th','',label)));
        head.append(trHead);
        const tbody = make('tbody');
        table.append(head,tbody);
        wrap.append(table);
        card.append(wrap);

        const footer = make('div','sc-footer');
        const feedback = make('div','sc-feedback','هنوز پیش‌نویسی ذخیره نشده است.');
        footer.append(feedback);
        card.append(footer);
        productsNode.append(card);

        const stored = saved.get(id);
        const group = {id,name:row.product_name,rows:new Map(),quantities:entered.get(id) || new Map(),
            card,tbody,feedback,flag,diffCells:new Map(),saved:Boolean(stored),saving:false};
        if (!entered.has(id)) entered.set(id,group.quantities);
        if (stored) {
            flag.textContent = finalized.has(id) ? 'نهایی شد' : 'پیش‌نویس ذخیره شد';
            feedback.replaceChildren();
            const link = make('a','sc-success',finalized.has(id) ? 'مشاهده سند نهایی این محصول' : 'بازکردن پیش‌نویس این محصول');
            link.href = stored;
            feedback.append(link);
        }
        if (conflicts.has(id)) flag.textContent = 'پیش‌نویس نیازمند بررسی';
        groups.set(id,group);
        return group;
    }

    function addRow(row) {
        const group = groupFor(row);
        const id = Number(row.variant_id);
        if (group.rows.has(id)) return;
        group.rows.set(id,row);
        if (!loadedRows.has(id)) {
            reviewAcknowledged = false;
            knownVariantCounts.set(group.id,(knownVariantCounts.get(group.id) || 0) + 1);
            if (!autosave && saved.has(group.id) && !finalized.has(group.id)) dirtyProducts.add(group.id);
        }
        loadedRows.set(id,row);
        const tr = make('tr');
        const description = make('td','sc-variant',row.name || 'تنوع بدون نام');
        description.dataset.label = 'تنوع کالا';
        description.append(make('small','',row.sku || ''));
        const warning = make('div', 'stocktake-catalog-warnings');
        for (const label of row.catalog_warnings || []) warning.append(make('span', '', label));
        description.append(warning);
        if (Number(row.bundle_memberships) > 0) {
            description.append(make('small','sc-bundle-context',
                'عضو بسته ترکیبی: ' + fa(row.bundle_memberships) + ' بسته'));
        }
        tr.append(description);
        const centralCell = make('td','sc-number',fa(row.system_available));
        centralCell.dataset.label = 'موجودی انبار مرکزی';
        tr.append(centralCell);
        const reservedCell = make('td','sc-number',fa(row.active_reserved));
        reservedCell.dataset.label = 'رزرو فعال';
        tr.append(reservedCell);
        const queue = make('td','sc-number');
        queue.dataset.label = 'موجودی در صف جمع‌آوری';
        queue.append(make('span',Number(row.queue_total)>0?'sc-badge':'sc-muted',fa(row.queue_total)));
        if (Number(row.queue_total) > 0) {
            queue.append(make('small','sc-flow-details','انتظار: '+fa(row.pending_collection)+
                ' · تحویل انبار: '+fa(row.warehouse_received)+' · جمع‌آوری: '+fa(row.collecting)));
        }
        tr.append(queue);
        const inbound = make('td','sc-number');
        inbound.dataset.label = 'صف ورودی موجودی';
        const incoming = row.incoming_queue || {central:0,other:0,documents:[]};
        const details = make('details');
        details.append(make('summary','sc-badge','مرکزی: '+fa(incoming.central)+' · سایر: '+fa(incoming.other)));
        details.append(make('small','sc-flow-details','صرفاً اطلاع‌رسانی؛ تا ثبت دریافت به موجودی شمارش اضافه نمی‌شود.'));
        for (const doc of incoming.documents || []) {
            details.append(make('small','sc-flow-details',String(doc.number)+' · سند '+String(doc.source || '—')+' · '+String(doc.warehouse)+' · '+fa(doc.quantity)+' عدد'));
        }
        inbound.append(details);
        tr.append(inbound);
        const actualCell = make('td');
        actualCell.dataset.label = 'موجودی واقعی';
        const input = make('input','sc-actual');
        input.type = 'text';
        input.inputMode = 'numeric';
        input.autocomplete = 'off';
        input.placeholder = 'ثبت تعداد';
        input.maxLength = 12;
        input.dataset.product = String(group.id);
        input.dataset.variant = String(id);
        input.setAttribute('aria-label','موجودی واقعی ' + group.name + ' - ' + (row.name || 'تنوع'));
        const remembered = group.quantities.get(id);
        if (remembered !== undefined) input.value = remembered;
        if (invalidCounts.has(id)) {
            input.value = invalidCounts.get(id).value;
            input.setCustomValidity('فقط عدد صحیح نامنفی مجاز است.');
        }
        if (finalized.has(group.id) || bulkZeroing) input.disabled = true;
        actualCell.append(input);
        tr.append(actualCell);
        const diff = make('td','sc-number sc-difference','—');
        diff.dataset.label = 'اختلاف';
        diff.dataset.differenceFor = String(id);
        tr.append(diff);
        group.diffCells.set(id, diff);
        group.tbody.append(tr);
        tr.dataset.variantRow = String(id);
        if (!group.saved) group.flag.textContent = fa(group.rows.size) + ' تنوع';
        updateDifference(group,id);
    }

    function updateDifference(group, variantId) {
        const variant = group.rows.get(variantId);
        const actual = group.quantities.get(variantId);
        const cell = group.diffCells.get(variantId);
        if (!cell || !variant) return;
        const row = cell.parentElement;
        const hasCount = actual !== undefined && actual !== '';
        const positive = hasCount ? Number(actual) > 0 : Number(variant.expected_physical) > 0;
        const flagged = positive && Boolean(variant.catalog_warnings?.length);
        if (row && autosave) {
            const warning = row.querySelector('.stocktake-catalog-warnings');
            warning.hidden = !flagged;
            const filter = rowFilter?.value;
            const excluded = (filter === 'uncounted' && hasCount) ||
                (filter === 'diff' && (!hasCount || Number(actual) === Number(variant.expected_physical))) ||
                (filter === 'warnings' && !flagged);
            row.hidden = excluded && !row.contains(document.activeElement);
            group.card.hidden = filter && filter !== 'all' ? [...group.tbody.children].every(tr => tr.hidden) : false;
        }
        if (actual === undefined || actual === '') {
            cell.textContent = '—';
            cell.classList.remove('sc-diff-up','sc-diff-down');
            return;
        }
        const difference = Number(actual) - Number(variant.expected_physical);
        cell.textContent = (difference > 0 ? '+' : '') + fa(difference);
        cell.classList.toggle('sc-diff-up',difference > 0);
        cell.classList.toggle('sc-diff-down',difference < 0);
    }

    function updateButtons() {
        for (const group of groups.values()) {
            const counted = [...group.quantities.values()].filter(v => v !== '').length;
            if (conflicts.has(group.id)) group.flag.textContent = 'پیش‌نویس نیازمند بررسی';
            if (!group.saved || dirtyProducts.has(group.id)) group.feedback.textContent = fa(counted) + ' از ' + fa(group.rows.size)
                + ' تنوع شمارش شده · ' + (hasMore || loading ? 'ابتدا همه ردیف‌های دسته را دریافت کنید.' :
                'شمارش‌ها را با دکمه ذخیره یکجا ثبت کنید. مقدار خالی یعنی شمارش‌نشده.');
        }
        if (fillExpected) fillExpected.disabled = !selectionId || loading || bulkSaving || bulkFinalizing || bulkZeroing || Boolean(pendingOperation);
        if (zeroUncounted) {
            zeroUncounted.disabled = !selectionId || loading || bulkSaving || bulkFinalizing || bulkZeroing || Boolean(pendingOperation) ||
                (allCategoryLoaded && !activeQuery && uncountedRows().length === 0);
            zeroUncounted.textContent = bulkZeroing ? 'در حال دریافت کل دسته…' : 'صفرکردن همهٔ شمارش‌نشده‌ها';
        }
        more.hidden = !hasMore && allCategoryLoaded;
        more.textContent = hasMore ? 'دریافت ادامه کالاها' : 'دریافت ادامه کل دسته';
        more.disabled = loading || bulkSaving || bulkFinalizing || bulkZeroing || Boolean(pendingOperation);
        if (saveAll) saveAll.disabled = pendingOperation?.operation === 'drafts'
            ? bulkSaving || bulkFinalizing || bulkZeroing : !selectionId || (!autosave && (loading || hasMore)) || bulkSaving || bulkFinalizing || bulkZeroing || Boolean(pendingOperation) ||
            invalidCounts.size > 0 ||
            (autosave ? changedProducts().length === 0 && !(allCategoryLoaded && saved.size > 0) : pendingProducts().length === 0 || pendingProducts().length > 500);
        if (saveAll) saveAll.textContent = pendingOperation?.operation === 'drafts' ? 'تلاش دوباره برای ذخیره' : (autosave ? 'ذخیره شمارش‌ها' : 'ذخیره یکجای پیش‌نویس‌ها');
        if (finalizeAll) {
            finalizeAll.disabled = pendingOperation?.operation === 'finalize' ? bulkSaving || bulkFinalizing || bulkZeroing : !canFinalize();
            finalizeAll.textContent = pendingOperation?.operation === 'finalize' ? 'بازیابی نتیجه ثبت نهایی' : 'ثبت نهایی همه';
        }
        if (reviewButton) reviewButton.disabled = savedMetadata.size === 0 || bulkSaving || bulkFinalizing || bulkZeroing || Boolean(pendingOperation);
        if (toolbar) toolbar.hidden = !selectionId;
        if (conflictJump) {
            conflictJump.hidden = conflicts.size === 0;
            conflictJump.textContent = 'بررسی تداخل‌ها (' + fa(conflicts.size) + ')';
        }
        if (saveStatus) {
            const counted = [...entered.values()].reduce((total, values) => total + [...values.values()].filter(value => value !== '').length, 0);
            const pending = changedProducts().length;
            const status = saveError || (bulkSaving ? 'در حال ذخیره پیش‌نویس…' : pending ? fa(pending) + ' کالا در انتظار ذخیره' :
                lastSavedAt ? 'آخرین ذخیره ' + new Date(lastSavedAt).toLocaleTimeString('fa-IR', {hour:'2-digit', minute:'2-digit'}) : 'ذخیره خودکار با ورود تعداد شروع می‌شود.');
            saveStatus.textContent = fa(counted) + ' تنوع شمارش‌شده · ' + status +
                (conflicts.size ? ' · ' + fa(conflicts.size) + ' کالا منتظر بررسی پیش‌نویس' : '');
        }
    }

    function pendingProducts() {
        return [...knownProducts.keys()].filter(id => !finalized.has(id) && (!saved.has(id) || dirtyProducts.has(id)));
    }

    function changesForProduct(id) {
        const confirmed = savedQuantities.get(id);
        return [...(entered.get(id) || [])]
            .filter(([variant, value]) => (confirmed?.get(variant) ?? '') !== value);
    }

    function changedProducts() {
        return [...dirtyProducts].filter(id => !finalized.has(id) && (!conflicts.has(id) || confirmedRecounts.has(id)) &&
            (confirmedRecounts.has(id) || changesForProduct(id).length > 0));
    }

    function scheduleSave(delay = 1600) {
        if (!autosave) return;
        if (autosaveTimer && delay > 0) return;
        clearTimeout(autosaveTimer);
        autosaveTimer = setTimeout(() => {
            autosaveTimer = null;
            saveAllDrafts(true);
        }, delay);
    }

    function completeDraft(meta) {
        return Number.isInteger(Number(meta?.variants_count)) && Number(meta.variants_count) > 0 &&
            Number(meta.counted_count) === Number(meta.variants_count) && Boolean(meta.review_token) &&
            (!allCategoryLoaded || Number(meta.variants_count) === (knownVariantCounts.get(Number(meta.product_id)) || 0));
    }

    function canFinalize() {
        return reviewAcknowledged && Boolean(selectionId) && allCategoryLoaded && !loading && (!hasMore || Boolean(activeQuery)) && !bulkSaving &&
            !bulkFinalizing && !bulkZeroing && conflicts.size === 0 && !containsUnsavedCounts() && pendingProducts().length === 0 &&
            savedMetadata.size > 0 && savedMetadata.size <= 500 &&
            [...savedMetadata.entries()].every(([id, meta]) => !finalized.has(id) && completeDraft(meta));
    }

    function renderDraftList() {
        renderConflictList();
        if (!draftList) return;
        draftList.replaceChildren();
        const totals = {variants:0, counted:0, before:0, actual:0, increase:0, decrease:0};
        const flagged = autosave ? [...loadedRows.values()].filter(row =>
            row.catalog_warnings?.length && Number(entered.get(Number(row.product_id))?.get(Number(row.variant_id))) > 0).length : 0;
        for (const [id, url] of saved) {
            const meta = savedMetadata.get(id) || {};
            const completed = completeDraft(meta);
            const item = make('li', 'mb-2');
            const link = make('a', 'sc-success', (knownProducts.get(id) || 'محصول') +
                ' — سند ' + fa(documentIds.get(id)) + ' · ' + fa(meta.counted_count) + ' از ' + fa(meta.variants_count) +
                ' تنوع · ' + (finalized.has(id) ? 'نهایی شد' : dirtyProducts.has(id) ? 'تغییرات ذخیره‌نشده' : completed ? 'آماده تأیید' : 'شمارش ناقص'));
            link.href = url;
            item.append(link);
            draftList.append(item);
            totals.variants += Number(meta.variants_count || 0);
            totals.counted += Number(meta.counted_count || 0);
            totals.before += Number(meta.total_before || 0);
            totals.actual += Number(meta.total_actual || 0);
            totals.increase += Number(meta.total_increase || 0);
            totals.decrease += Number(meta.total_decrease || 0);
        }
        if (reviewSummary) reviewSummary.textContent = fa(saved.size) + (finalized.size ? ' سند · ' : ' پیش‌نویس · ') + fa(totals.counted) +
            ' از ' + fa(totals.variants) + ' تنوع شمارش شده · موجودی قبل: ' + fa(totals.before) +
            ' · شمارش واقعی: ' + fa(totals.actual) + ' · افزایش: ' + fa(totals.increase) + ' · کاهش: ' + fa(totals.decrease) +
            (flagged ? ' · ' + fa(flagged) + ' تنوع موجودِ نیازمند پیگیری' : '') +
            (allCategoryLoaded ? '' : ' · دریافت کل دسته هنوز کامل نیست.') +
            (conflicts.size ? ' · ' + fa(conflicts.size) + ' پیش‌نویس قبلی نیازمند بررسی است.' : '') +
            (dirtyProducts.size > conflicts.size ? ' · بخشی از شمارش هنوز ذخیره نشده است.' : '') +
            ([...savedMetadata.values()].some(meta => !completeDraft(meta)) ? ' · برای ثبت نهایی، تمام تنوع‌های شمارش‌نشده را تکمیل کنید.' : '');
    }

    function renderConflictList() {
        if (!autosave || !conflictList) return;
        conflictPanel.hidden = conflicts.size === 0;
        conflictList.replaceChildren();
        for (const [id, item] of conflicts) {
            const row = make('li', 'sc-conflict-row');
            const label = make('div');
            label.append(make('strong', '', item.product_name));
            const drafts = item.drafts || [];
            label.append(make('small', '', drafts.length === 1 ? drafts[0].number + ' · ' + drafts[0].date :
                drafts.length ? fa(drafts.length) + ' پیش‌نویس باز' : 'پیش‌نویس قبلی بسته شده است'));
            const button = make('button', 'btn btn-sm btn-outline-primary', confirmedRecounts.has(id) ? 'در انتظار ذخیره' : 'مقایسه شمارش');
            button.type = 'button';
            button.dataset.compareProduct = String(id);
            button.disabled = confirmedRecounts.has(id);
            row.append(label, button);
            conflictList.append(row);
        }
    }

    function currentCounts(id) {
        return [...(entered.get(id) || [])].filter(([, value]) => value !== '');
    }

    function renderComparison() {
        const conflict = conflicts.get(comparing);
        if (!conflict) return;
        const drafts = conflict.drafts || [];
        const previous = new Map((conflict.previous_counts || []).map(row => [Number(row.id), row]));
        const current = new Map(currentCounts(comparing));
        const invalid = [...invalidCounts.values()].some(row => Number(row.productId) === comparing);
        const ids = [...new Set([...previous.keys(), ...current.keys()])];
        const hasDraft = drafts.length === 1 && Boolean(conflict.review_token);
        comparisonTitle.textContent = conflict.product_name;
        comparisonNote.replaceChildren();
        const detail = hasDraft
            ? 'مقدارهای شمارش فعلی در همان سند ذخیره می‌شوند. ردیف‌هایی که این بار شمارش نشده‌اند، خالی می‌مانند.'
            : drafts.length > 1
                ? 'چند پیش‌نویس باز وجود دارد. پس از تعیین تکلیف اسناد در آرشیو، دوباره وضعیت را بررسی کنید.'
                : 'پیش‌نویس قبلی بسته شده است. می‌توانید شمارش فعلی را در پیش‌نویس جدید ادامه دهید.';
        comparisonNote.append(make('p', 'mb-2', detail));
        for (const draft of drafts) {
            const link = make('a', 'btn btn-sm btn-outline-secondary me-1', draft.number + ' · ' + draft.date);
            link.href = draft.url;
            link.target = '_blank';
            link.rel = 'noopener';
            comparisonNote.append(link);
        }
        comparisonRows.replaceChildren();
        for (const id of ids.slice(0, comparisonLimit)) {
            const old = previous.get(id);
            const liveRow = loadedRows.get(id);
            const tr = make('tr');
            const name = make('td', '', liveRow?.name || old?.name || 'تنوع ' + fa(id));
            if (liveRow?.sku || old?.sku) name.append(make('small', 'd-block text-muted', liveRow?.sku || old.sku));
            tr.append(name, make('td', '', old ? fa(old.count) : '—'), make('td', '', current.has(id) ? fa(current.get(id)) : '—'));
            comparisonRows.append(tr);
        }
        comparisonMore.hidden = ids.length <= comparisonLimit;
        comparisonApply.textContent = hasDraft ? 'جایگزینی با شمارش فعلی' : drafts.length ? 'بررسی دوباره پیش‌نویس‌ها' : 'ذخیره در پیش‌نویس جدید';
        comparisonApply.disabled = invalid || current.size === 0 || current.size > 5000;
    }

    conflictJump?.addEventListener('click', () => conflictPanel.scrollIntoView({behavior: 'smooth', block: 'center'}));
    conflictList?.addEventListener('click', event => {
        const button = event.target.closest('[data-compare-product]');
        if (!button || !comparison) return;
        comparing = Number(button.dataset.compareProduct);
        comparisonLimit = 50;
        renderComparison();
        comparison.showModal();
    });
    comparisonMore?.addEventListener('click', () => {
        comparisonLimit += 50;
        renderComparison();
    });
    comparisonApply?.addEventListener('click', () => {
        const id = comparing;
        const conflict = conflicts.get(id);
        const values = currentCounts(id);
        if (!conflict || comparisonApply.disabled || !values.length) return;
        const draft = conflict.drafts?.length === 1 ? conflict.drafts[0] : null;
        if (draft && conflict.review_token) {
            if (!window.confirm(fa(values.length) + ' تعداد از شمارش فعلی روی پیش‌نویس ' + draft.number +
                ' ذخیره شود؟ سایر ردیف‌های آن سند خالی می‌مانند.')) return;
            confirmedRecounts.set(id, {
                product_id:id, document_id:draft.id, expected_review_token:conflict.review_token,
                recount_confirmed:true, actual_quantities:Object.fromEntries(values),
            });
        } else {
            conflicts.delete(id);
            saved.delete(id);
            documentIds.delete(id);
            savedMetadata.delete(id);
            savedQuantities.delete(id);
        }
        dirtyProducts.add(id);
        reviewAcknowledged = false;
        comparison.close();
        updateButtons();
        renderDraftList();
        checkpointWorkspace();
        scheduleSave(0);
    });

    function markSaved(id, result) {
        saved.set(id, result.edit_url);
        documentIds.set(id, Number(result.document_id));
        savedMetadata.set(id, result);
        dirtyProducts.delete(id);
        const group = groups.get(id);
        if (!group) return;
        group.saved = true;
        group.flag.textContent = 'پیش‌نویس ذخیره شد';
        group.feedback.replaceChildren();
        const link = make('a', 'sc-success', 'مشاهده و بررسی سند شماره ' + fa(result.document_id));
        link.href = result.edit_url;
        group.feedback.append(link);
    }

    function setBulkControls(disabled) {
        disabled = disabled || bulkZeroing || Boolean(pendingOperation);
        const freezeInputs = disabled && !pendingOperation?.auto;
        [show, more, category, subcategory, date, liveSearch, document.getElementById('scClose')]
            .filter(Boolean).forEach(node => { node.disabled = disabled; });
        date.disabled = disabled || (knownProducts.size > 0 && finalized.size === knownProducts.size);
        for (const group of groups.values()) {
            group.tbody.querySelectorAll('.sc-actual').forEach(input => {
                input.disabled = freezeInputs || finalized.has(group.id);
            });
        }
    }

    function acceptDraftResult(result, ids) {
        const reportedConflicts = autosave ? result.conflicts ?? [] : [];
        const reportedIds = [...(result.documents || []), ...reportedConflicts].map(item => Number(item.product_id));
        if (!Array.isArray(result.documents) || reportedIds.length !== ids.length ||
            new Set(reportedIds).size !== ids.length || reportedIds.some(id => !ids.includes(id)) ||
            result.documents.some(item => !ids.includes(Number(item.product_id)) ||
                !item.document_id || !item.edit_url)) throw new Error('پاسخ ثبت پیش‌نویس‌ها معتبر نبود.');
        for (const conflict of reportedConflicts) {
            const id = Number(conflict.product_id);
            conflicts.set(id, conflict);
            confirmedRecounts.delete(id);
            if (comparing === id && comparison?.open) renderComparison();
        }
        result.documents.forEach(item => {
            const id = Number(item.product_id);
            markSaved(id, item);
            if (!autosave) return;
            const sent = pendingOperation?.payload.products.find(product => Number(product.product_id) === id);
            const confirmed = (sent?.recount_confirmed ? null : savedQuantities.get(id)) || new Map();
            for (const [variant, value] of Object.entries(sent?.actual_quantities || {})) {
                confirmed.set(Number(variant), value === null ? '' : String(value));
            }
            savedQuantities.set(id, confirmed);
            conflicts.delete(id);
            confirmedRecounts.delete(id);
            if (changesForProduct(id).length) dirtyProducts.add(id);
        });
        if (autosave && result.documents.length) lastSavedAt = Date.now();
        reviewAcknowledged = false;
    }

    function acceptFinalResult(result) {
        if (!Array.isArray(result.documents) || result.documents.length !== savedMetadata.size ||
            new Set(result.documents.map(item => Number(item.product_id))).size !== savedMetadata.size ||
            result.documents.some(item => !savedMetadata.has(Number(item.product_id)) || !item.view_url ||
                Number(savedMetadata.get(Number(item.product_id)).document_id) !== Number(item.document_id))) {
            throw new Error('پاسخ ثبت نهایی معتبر نیست؛ وضعیت اسناد را در آرشیو بررسی کنید.');
        }
        result.documents.forEach(item => {
            const id = Number(item.product_id);
            finalized.add(id);
            saved.set(id,item.view_url);
            const group = groups.get(id);
            if (group) {
                group.flag.textContent = 'نهایی شد';
                const link = make('a','sc-success','مشاهده سند نهایی این محصول');
                link.href = item.view_url;
                group.feedback.replaceChildren(link);
            }
        });
    }

    async function recoverPendingResult() {
        if (!pendingOperation) return;
        const operation = pendingOperation;
        const url = new URL('/stock-count-documents/requests/' + encodeURIComponent(operation.payload.request_id),location.origin);
        url.searchParams.set('operation',operation.auto ? 'category_save' : operation.operation);
        const response = await fetch(url,{credentials:'same-origin',headers:{'Accept':'application/json'}});
        if (response.status === 404) {
            notice('هنوز نتیجه‌ای برای درخواست قبلی ثبت نشده است؛ برای ادامه فقط دکمه بازیابی نتیجه را بزنید. مقادیر قفل می‌مانند.');
            return;
        }
        const result = await response.json();
        if (!response.ok) throw new Error(result.message || 'دریافت نتیجه درخواست قبلی ممکن نشد؛ مقادیر قفل می‌مانند.');
        if (operation.operation === 'drafts') acceptDraftResult(result,operation.ids);
        else acceptFinalResult(result);
        pendingOperation = null;
        renderDraftList();
        notice(operation.operation === 'drafts' ? 'نتیجه ذخیره قبلی بازیابی شد؛ جمع‌بندی را دوباره بررسی کنید.' : 'ثبت نهایی قبلاً انجام شده بود؛ نتیجه بدون تغییر دوباره موجودی بازیابی شد.');
    }

    async function restoreWorkspace() {
        const snapshot = recoveredSnapshot;
        if (!snapshot || bulkSaving || bulkFinalizing || bulkZeroing || pendingOperation) return;
        try {
            const restoredEntered = snapshot.entered.map(([id, values]) => [Number(id),new Map(values)]);
            const restoredMeta = snapshot.metadata.map(([id, meta]) => [Number(id),meta]);
            const restoredRows = snapshot.rows;
            if (restoredRows.some(row => !Number.isSafeInteger(Number(row.variant_id)) || !Number.isSafeInteger(Number(row.product_id)))) throw new Error('نسخه بازیابی معتبر نیست.');
            const pending = snapshot.pendingOperation;
            if (pending && (!['drafts','finalize'].includes(pending.operation) ||
                !/^[0-9a-f-]{36}$/i.test(pending.payload?.request_id || '') ||
                Number(pending.payload?.category_id) !== snapshot.selectionId)) throw new Error('شناسه درخواست ذخیره‌شده معتبر نیست.');
            reset();
            selectionId = snapshot.selectionId;
            scopeCategory = String(snapshot.scopeCategory || '');
            scopeSubcategory = String(snapshot.scopeSubcategory || '');
            scopeSubcategoryName = String(snapshot.scopeSubcategoryName || '');
            category.value = scopeCategory;
            if (scopeSubcategory) {
                const option = make('option','', scopeSubcategoryName || 'زیردسته بازیابی‌شده');
                option.value = scopeSubcategory;
                subcategory.append(option);
            }
            subcategory.value = scopeSubcategory;
            for (const [id, values] of restoredEntered) entered.set(id,values);
            for (const [id, values] of snapshot.savedQuantities || []) savedQuantities.set(Number(id), new Map(values));
            for (const [id, conflict] of snapshot.conflicts || []) conflicts.set(Number(id), conflict);
            for (const [id, confirmed] of snapshot.confirmedRecounts || []) confirmedRecounts.set(Number(id), confirmed);
            lastSavedAt = snapshot.lastSavedAt || null;
            for (const [id, name] of snapshot.knownProducts || []) knownProducts.set(Number(id),String(name));
            for (const [id, meta] of restoredMeta) {
                const url = new URL(meta.edit_url,location.origin);
                if (url.origin !== location.origin || !['http:','https:'].includes(url.protocol)) continue;
                savedMetadata.set(id,meta);
                documentIds.set(id,Number(meta.document_id));
                saved.set(id,url.href);
            }
            for (const id of snapshot.dirtyProducts || []) dirtyProducts.add(Number(id));
            for (const [id, value] of snapshot.invalidCounts || []) invalidCounts.set(Number(id),value);
            for (const id of snapshot.finalized || []) finalized.add(Number(id));
            for (const [id, url] of snapshot.saved || []) {
                const target = new URL(url,location.origin);
                if (target.origin === location.origin && ['http:','https:'].includes(target.protocol)) saved.set(Number(id),target.href);
            }
            restoredRows.forEach(row => {
                loadedRows.set(Number(row.variant_id),row);
                const id = Number(row.product_id);
                knownVariantCounts.set(id,(knownVariantCounts.get(id) || 0) + 1);
            });
            restoredRows.forEach(addRow);
            pendingOperation = pending || null;
            reviewAcknowledged = false;
            allCategoryLoaded = false;
            app.hidden = false;
            if (embedded) {
                document.querySelectorAll('[data-stocktake-single]').forEach(node => {node.hidden = true;});
                document.getElementById('stocktakeForm').dataset.categoryMode = '1';
                if (autosave) document.getElementById('stocktakeDocumentType').value = 'انبارگردانی دسته‌ای';
            }
            renderDraftList();
            persistWorkspace();
            setBulkControls(false);
            updateButtons();
            if (pendingOperation) await recoverPendingResult();
            if (!pendingOperation) {
                hasMore = true;
                notice('شمارش قبلی بازیابی شد؛ فهرست دسته دوباره دریافت می‌شود. پیش از ثبت نهایی جمع‌بندی را بررسی کنید.');
                await requestPage();
            }
            if (pendingOperation?.auto || changedProducts().length) scheduleSave();
        } catch (error) {
            notice(error.message || 'بازیابی انجام نشد؛ هیچ درخواستی برای تغییر موجودی ارسال نشد.',true);
        } finally {
            setBulkControls(false);
            updateButtons();
            renderDraftList();
            persistWorkspace();
        }
    }

    function validationMessage(errors) {
        return Object.entries(errors).map(([key, messages]) => {
            const match = key.match(/^products\.\d+\.actual_quantities\.(\d+)$/);
            const row = match ? loadedRows.get(Number(match[1])) : null;
            const label = row ? row.product_name + ' / ' + row.name + ': ' : '';
            return label + [messages].flat().join('، ');
        }).join('، ');
    }

    async function saveAllDrafts(trigger = false) {
        const automatic = trigger === true;
        if (!automatic) retries = 0;
        if (!saveAll || bulkSaving || bulkFinalizing || bulkZeroing || !selectionId) return;
        if (!automatic && saveAll.disabled) return;
        if (automatic && (recoveredSnapshot || navigator.onLine === false || invalidCounts.size)) return;
        if (pendingOperation && pendingOperation.operation !== 'drafts') return;
        const changed = autosave ? changedProducts() : pendingProducts();
        const manuallyGroup = autosave && !automatic && allCategoryLoaded && saved.size > 0;
        const ids = pendingOperation?.ids || (manuallyGroup
            ? [...new Set([...saved.keys(), ...changed])].filter(id => !finalized.has(id) && (!conflicts.has(id) || confirmedRecounts.has(id)))
            : autosave ? changed.slice(0, 6) : changed);
        if (!pendingOperation && (!ids.length || ids.length > 500 || invalidCounts.size)) return;
        bulkSaving = true;
        saveError = '';
        try {
            if (!pendingOperation) pendingOperation = {operation:'drafts', ids, auto: autosave && !manuallyGroup,
                payload:{request_id:requestId(), category_id:selectionId, document_date:date.value,
                    ...(autosave ? {review_conflicts:true} : {}),
                    ...(autosave && !manuallyGroup ? {autosave:true} : {}),
                    products:ids.map(id => confirmedRecounts.has(id) ? confirmedRecounts.get(id) : ({product_id:id,
                        ...(documentIds.has(id) ? {document_id:documentIds.get(id),
                            expected_review_token:savedMetadata.get(id)?.review_token} : {}),
                        actual_quantities:Object.fromEntries((autosave ? changesForProduct(id).slice(0, 200) : [...(entered.get(id) || [])])
                            .map(([variant,value]) => [variant,value === '' ? null : value]))})),
                }};
            setBulkControls(true);
            updateButtons();
            if (!persistWorkspace()) throw new Error('حفظ نسخه بازیابی در مرورگر ممکن نشد؛ قبل از ارسال، فضای ذخیره این مرورگر را بررسی کنید.');
            notice('در حال ذخیره پیش‌نویس‌ها…');
            const response = await fetch(app.dataset.bulkStoreUrl, {
                method: 'POST', credentials: 'same-origin',
                headers: {'Accept': 'application/json', 'Content-Type': 'application/json',
                    'X-CSRF-TOKEN': document.querySelector('meta[name=csrf-token]')?.content || ''},
                body:JSON.stringify(pendingOperation.payload),
            });
            const result = await response.json().catch(() => ({}));
            if (!response.ok) {
                if (response.status >= 400 && response.status < 500) pendingOperation = null;
                throw new Error(result.errors && validationMessage(result.errors) ||
                    result.message || 'ذخیره یکجای پیش‌نویس‌ها ناموفق بود. مقادیر واردشده حفظ شده‌اند.');
            }
            acceptDraftResult(result,ids);
            retries = 0;
            pendingOperation = null;
            reviewAcknowledged = false;
            renderDraftList();
            notice((result.documents.length ? fa(result.documents.length) + ' پیش‌نویس ذخیره شد. ' : '') +
                (result.conflicts?.length ? 'شمارش موارد دارای پیش‌نویس قبلی در فرم حفظ شد.' : ''));
            if (autosave && changedProducts().length) scheduleSave(180);
        } catch (error) {
            saveError = error.message || 'ارتباط با سرور برقرار نشد؛ شمارش در مرورگر حفظ شده است.';
            if (pendingOperation?.auto && navigator.onLine !== false && retries < 3) {
                retries++;
                scheduleSave(2000 * retries);
            }
            notice((error.message || 'پاسخ ذخیره دریافت نشد.') + (pendingOperation ? ' نتیجه درخواست هنوز مشخص نیست؛ برای جلوگیری از سند تکراری، «بازیابی نتیجه ذخیره» را بزنید.' : ''), true);
        } finally {
            bulkSaving = false;
            setBulkControls(false);
            if (!embedded) subcategory.disabled = !category.value;
            updateButtons();
            persistWorkspace();
        }
    }

    async function finalizeAllDrafts() {
        if (bulkSaving || bulkFinalizing || bulkZeroing || (pendingOperation && pendingOperation.operation !== 'finalize')) return;
        if (!pendingOperation && !canFinalize()) return;
        if (!pendingOperation && !window.confirm('جمع‌بندی شمارش و اختلاف‌ها را بررسی کرده‌اید؟ همه ' + fa(savedMetadata.size) +
            ' پیش‌نویس با یک عملیات ثبت نهایی می‌شوند و موجودی مرکزی تغییر می‌کند. دستهٔ بسته‌شده همچنان تا بازگشایی صریح بسته می‌ماند.')) return;
        bulkFinalizing = true;
        try {
            if (!pendingOperation) pendingOperation = {operation:'finalize', payload:{request_id:requestId(),category_id:selectionId,
                document_ids:[...savedMetadata.values()].map(meta => Number(meta.document_id)),
                review_tokens:Object.fromEntries([...savedMetadata.values()].map(meta => [String(meta.document_id),meta.review_token])),
            }};
            setBulkControls(true);
            updateButtons();
            if (!persistWorkspace()) throw new Error('حفظ نسخه بازیابی در مرورگر ممکن نشد؛ ثبت نهایی ارسال نشد.');
            notice('در حال ثبت نهایی همه پیش‌نویس‌ها؛ صفحه را نبندید...');
            const response = await fetch(app.dataset.bulkFinalizeUrl, {
                method:'POST', credentials:'same-origin',
                headers:{'Accept':'application/json','Content-Type':'application/json',
                    'X-CSRF-TOKEN':document.querySelector('meta[name=csrf-token]')?.content || ''},
                body:JSON.stringify(pendingOperation.payload),
            });
            const result = await response.json().catch(() => ({}));
            if (!response.ok) {
                if (response.status >= 400 && response.status < 500) pendingOperation = null;
                const conflicts = Array.isArray(result.conflicts) ? result.conflicts.map(item => item.reason || item.message || '').filter(Boolean).join('، ') : '';
                throw new Error([result.message, result.errors && validationMessage(result.errors), conflicts]
                    .filter(Boolean).join(' · ') || 'ثبت نهایی انجام نشد؛ پیش‌نویس‌ها حفظ شده‌اند.');
            }
            acceptFinalResult(result);
            pendingOperation = null;
            renderDraftList();
            notice('همه ' + fa(result.documents.length) + ' سند یکجا ثبت نهایی شدند. دسته‌های بسته‌شده تا بازگشایی صریح همچنان بسته‌اند.');
        } catch (error) {
            notice((error.message || 'پاسخ ثبت نهایی دریافت نشد.') + (pendingOperation ? ' ممکن است ثبت نهایی انجام شده باشد؛ فقط «بازیابی نتیجه ثبت نهایی» را بزنید.' : ''),true);
        } finally {
            bulkFinalizing = false;
            setBulkControls(false);
            updateButtons();
            persistWorkspace();
        }
    }

    async function requestPage() {
        if (loading || !hasMore || !selectionId) return false;
        loading = true;
        const current = sequence;
        const controller = new AbortController();
        loadingController = controller;
        show.disabled = true;
        updateButtons();
        notice('در حال دریافت تنوع‌های دسته... (هر درخواست حداکثر ۶۰ ردیف)');
        try {
            const url = new URL(app.dataset.rowsUrl, location.origin);
            url.searchParams.set('category_id',String(selectionId));
            url.searchParams.set('after_id',String(afterId));
            url.searchParams.set('limit','60');
        if (activeQuery) url.searchParams.set('q',activeQuery);
            const response = await fetch(url, {
                method:'GET',credentials:'same-origin',
                headers:{'Accept':'application/json'},signal:controller.signal,
            });
            const payload = await response.json().catch(() => ({}));
            if (!response.ok) throw new Error(payload.message || 'دریافت محصولات دسته ناموفق بود.');
            if (!Array.isArray(payload.rows) || (payload.has_more && payload.rows.length === 0)) {
                throw new Error('صفحه‌بندی دسته معتبر نیست.');
            }
            const next = Number(payload.next_cursor);
            if (payload.has_more && (!Number.isSafeInteger(next) || next <= afterId)) {
                throw new Error('شناسه ادامه دریافت کالاها نامعتبر است.');
            }
            if (current !== sequence) return false;

            payload.rows.forEach(addRow);
            afterId = next;
            hasMore = Boolean(payload.has_more);
            if (!activeQuery && !hasMore) allCategoryLoaded = true;
            notice(hasMore
                ? fa([...groups.values()].reduce((n,g)=>n+g.rows.size,0)) + ' تنوع دریافت شد. برای ادامه «نمایش تنوع‌های بیشتر» را بزنید.'
                : (activeQuery ? 'نتایج جستجو کامل شد. مقادیر شمارش در جستجوهای بعدی حفظ می‌شوند.' :
                    'همه تنوع‌های دسته دریافت شدند. شمارش‌ها را وارد کنید و در پایان «ذخیره یکجای پیش‌نویس‌ها» را بزنید.'));
            return true;
        } catch(error) {
            if (current===sequence && error.name !== 'AbortError') {
                notice(error.message || 'دریافت ناموفق بود؛ برای تلاش مجدد روی نمایش بیشتر کلیک کنید.',true);
                // Preserve cursor and already loaded inputs.
                hasMore = true;
            }
            return false;
        } finally {
            if (current===sequence) {
                loading = false;
                loadingController = null;
                show.disabled = bulkZeroing;
                if (bulkZeroing) setBulkControls(true);
                updateButtons();
                renderDraftList();
                persistWorkspace();
            }
        }
    }

    function uncountedRows() {
        return [...loadedRows.values()].filter(row => {
            const productId = Number(row.product_id);
            const variantId = Number(row.variant_id);
            const value = entered.get(productId)?.get(variantId);
            return !finalized.has(productId) && !invalidCounts.has(variantId) &&
                (value === undefined || value === '');
        });
    }

    async function fillUncountedWithZero(useExpected = false) {
        const trigger = useExpected ? fillExpected : zeroUncounted;
        if (!trigger || trigger.disabled || !selectionId || loading ||
            bulkSaving || bulkFinalizing || bulkZeroing || pendingOperation) return;
        bulkZeroing = true;
        clearTimeout(searchTimer);
        setBulkControls(true);
        updateButtons();
        try {
            // Fetch the full selected category, never only the current search results.
            // Do not fill any blanks unless every page has been received successfully.
            if (activeQuery || !allCategoryLoaded) {
                if (liveSearch) liveSearch.value = '';
                activeQuery = '';
                clearListing();
                hasMore = true;
                while (hasMore) {
                    if (!await requestPage()) throw new Error('دریافت کل دسته کامل نشد؛ هیچ مقدار خالی صفر نشد. دوباره تلاش کنید.');
                }
            }
            if (!allCategoryLoaded) throw new Error('ابتدا باید دریافت کل دسته کامل شود؛ هیچ مقدار خالی صفر نشد.');
            const rows = useExpected ? [...loadedRows.values()].filter(row => !finalized.has(Number(row.product_id))) : uncountedRows();
            if (!rows.length) {
                notice('همهٔ تنوع‌های این دسته مقدار دارند؛ مورد شمارش‌نشده‌ای برای صفرکردن نیست.');
                return;
            }
            if (!window.confirm(useExpected ? 'موجودی فعلی همهٔ ' + fa(rows.length) + ' تنوع جایگزین شمارش شود؟ مقدارهای واردشده بازنویسی می‌شوند؛ موجودی انبار فقط پس از ثبت نهایی تغییر می‌کند.' : 'موجودی واقعیِ ' + fa(rows.length) + ' تنوع شمارش‌نشده در کل دستهٔ انتخاب‌شده صفر شود؟ ' +
                'عددهای واردشده حفظ می‌شوند. این کار فقط فرم را تکمیل می‌کند؛ موجودی انبار تنها پس از ذخیره، بررسی جمع‌بندی و ثبت نهایی تغییر می‌کند.')) {
                notice('صفرکردن انجام نشد؛ شمارش‌های واردشده حفظ شدند.');
                return;
            }
            reviewAcknowledged = false;
            for (const row of rows) {
                const productId = Number(row.product_id);
                const variantId = Number(row.variant_id);
                const values = entered.get(productId) || new Map();
                const value = useExpected ? String(row.expected_physical) : '0';
                values.set(variantId, value);
                invalidCounts.delete(variantId);
                entered.set(productId, values);
                dirtyProducts.add(productId);
                const group = groups.get(productId);
                if (group) {
                    group.quantities = values;
                    group.flag.textContent = 'تغییرات ذخیره‌نشده';
                    group.tbody.querySelectorAll('.sc-actual').forEach(input => {
                        if (input.dataset.variant === String(variantId)) input.value = value;
                    });
                    updateDifference(group, variantId);
                }
            }
            notice(useExpected ? fa(rows.length) + ' تنوع با موجودی فعلی تکمیل شد؛ پیش‌نویس‌ها را ذخیره و جمع‌بندی را بررسی کنید.' : fa(rows.length) + ' تنوع شمارش‌نشده صفر شد؛ عددهای قبلی حفظ شدند. اکنون پیش‌نویس‌ها را ذخیره و جمع‌بندی را بررسی کنید.');
            checkpointWorkspace();
            scheduleSave();
        } catch (error) {
            notice(error.message || 'صفرکردن انجام نشد؛ دوباره تلاش کنید.', true);
        } finally {
            bulkZeroing = false;
            setBulkControls(false);
            if (!embedded) subcategory.disabled = !category.value;
            updateButtons();
            renderDraftList();
        }
    }

    async function begin() {
        if (bulkSaving || bulkFinalizing || bulkZeroing || pendingOperation) return;
        const selected = Number(subcategory.value || category.value);
        if (!Number.isSafeInteger(selected) || selected < 1) {
            notice('ابتدا دسته‌بندی یا زیردسته‌بندی را انتخاب کنید.',true);
            return;
        }
        if (autosave && embedded && !document.getElementById('stocktakeForm').dispatchEvent(
            new Event('stocktake:before-category', {cancelable: true})
        )) return;
        if (containsUnsavedCounts() &&
            !window.confirm('شمارش‌های ذخیره‌نشده این دسته از بین می‌روند. دسته جدید نمایش داده شود؟')) return;
        if (recoveredSnapshot && !window.confirm('یک شمارش قبلی برای بازیابی وجود دارد. شروع شمارش جدید و کنارگذاشتن نسخه مرورگر؟ اسناد ذخیره‌شده در آرشیو باقی می‌مانند.')) return;
        reset();
        if (embedded) {
            app.hidden = false;
            document.querySelectorAll('[data-stocktake-single]').forEach(node => { node.hidden = true; });
            document.getElementById('stocktakeForm').dataset.categoryMode = '1';
            if (autosave) document.getElementById('stocktakeDocumentType').value = 'انبارگردانی دسته‌ای';
        }
        selectionId = selected;
        scopeCategory = String(category.value || '');
        scopeSubcategory = String(subcategory.value || '');
        scopeSubcategoryName = subcategory.selectedOptions?.[0]?.textContent || '';
        hasMore = true;
        await requestPage();
    }

    if (liveSearch) liveSearch.addEventListener('input', () => {
        clearTimeout(searchTimer);
        searchTimer = setTimeout(() => {
            if (!selectionId || bulkSaving || bulkFinalizing || bulkZeroing || pendingOperation) return;
            const next = liveSearch.value.trim();
            if (next === activeQuery) return;
            activeQuery = next;
            clearListing();
            hasMore = true;
            requestPage();
        }, 320);
    });

    if (!embedded) category.addEventListener('change',async () => {
        subcategory.replaceChildren(new Option('همه زیردسته‌ها',''));
        subcategory.disabled = !category.value;
        if (!category.value) return;
        const id = category.value;
        try {
            const url = new URL(app.dataset.subcategoriesUrl,location.origin);
            url.searchParams.set('category_id',id);
            const response = await fetch(url,{credentials:'same-origin',headers:{'Accept':'application/json'}});
            if (!response.ok) throw new Error('بارگذاری زیردسته‌ها ممکن نشد.');
            const entries = await response.json();
            if (category.value !== id) return;
            for(const child of entries) subcategory.add(new Option(child.name,child.id));
        } catch(error) { notice(error.message,true); }
    });

    productsNode.addEventListener('input', event => {
        const field = event.target.closest('.sc-actual');
        if (!field) return;
        const group = groups.get(Number(field.dataset.product));
        if (!group || finalized.has(group.id) || bulkFinalizing || bulkZeroing ||
            ((bulkSaving || pendingOperation) && !pendingOperation?.auto)) return;
        const normalized = field.value.replace(/[۰-۹]/g, d => String('۰۱۲۳۴۵۶۷۸۹'.indexOf(d)))
            .replace(/[٠-٩]/g,d => String('٠١٢٣٤٥٦٧٨٩'.indexOf(d))).trim().replace(/^0+(?=\d)/,'');
        const valid = normalized === '' || (/^\d+$/.test(normalized) &&
            Number.isSafeInteger(Number(normalized)) && Number(normalized) <= 2147483647);
        field.setCustomValidity(valid?'':'فقط عدد صحیح نامنفی مجاز است.');
        reviewAcknowledged = false;
        if (!valid) {
            invalidCounts.set(Number(field.dataset.variant), {value: field.value, productId: group.id});
            group.feedback.textContent = 'مقدار شمارش معتبر نیست.';
            updateButtons();
            checkpointWorkspace();
            return;
        }
        invalidCounts.delete(Number(field.dataset.variant));
        field.value = normalized;
        group.quantities.set(Number(field.dataset.variant),normalized);
        entered.set(group.id,group.quantities);
        if (autosave && !pendingOperation && changesForProduct(group.id).length === 0) dirtyProducts.delete(group.id);
        else dirtyProducts.add(group.id);
        group.flag.textContent = 'تغییرات ذخیره‌نشده';
        updateDifference(group,Number(field.dataset.variant));
        updateButtons();
        renderDraftList();
        checkpointWorkspace();
        scheduleSave();
    });

    if (autosave) {
        rowFilter?.addEventListener('change', () => {
            for (const group of groups.values()) {
                for (const variant of group.rows.keys()) updateDifference(group, variant);
            }
        });
        productsNode.addEventListener('keydown', event => {
            const field = event.target.closest('.sc-actual');
            if (!field || event.key !== 'Enter') return;
            event.preventDefault();
            const fields = [...productsNode.querySelectorAll('.sc-actual')]
                .filter(input => !input.disabled && !input.closest('tr')?.hidden);
            fields[fields.indexOf(field) + 1]?.focus();
        });
        productsNode.addEventListener('focusout', event => {
            const field = event.target.closest('.sc-actual');
            const group = field && groups.get(Number(field.dataset.product));
            if (group && rowFilter?.value !== 'all') {
                queueMicrotask(() => updateDifference(group, Number(field.dataset.variant)));
            }
        });
        window.addEventListener('online', () => {
            retries = 0;
            scheduleSave(0);
        });
    }

    show.addEventListener('click',begin);
    more.addEventListener('click',async () => {
        if (loading || bulkSaving || bulkFinalizing || bulkZeroing || pendingOperation) return;
        if (!hasMore && !allCategoryLoaded) {
            clearTimeout(searchTimer);
            if (liveSearch) liveSearch.value = '';
            activeQuery = '';
            clearListing();
            hasMore = true;
        }
        await requestPage();
    });
    zeroUncounted?.addEventListener('click', () => fillUncountedWithZero(false));
    fillExpected?.addEventListener('click', () => fillUncountedWithZero(true));
    saveAll?.addEventListener('click',saveAllDrafts);
    date.addEventListener('change',() => {
        if (bulkSaving || bulkFinalizing || bulkZeroing || pendingOperation) return;
        reviewAcknowledged = false;
        for (const id of knownProducts.keys()) {
            if (!finalized.has(id)) dirtyProducts.add(id);
        }
        updateButtons();
        renderDraftList();
        persistWorkspace();
    });
    finalizeAll?.addEventListener('click',finalizeAllDrafts);
    reviewButton?.addEventListener('click',() => {
        if (!savedMetadata.size || bulkSaving || bulkFinalizing || bulkZeroing || pendingOperation) return;
        reviewAcknowledged = true;
        document.getElementById('scReviewPanel')?.scrollIntoView?.({behavior:'smooth',block:'center'});
        updateButtons();
    });
    updateButtons();
    if (recoveryPanel) recoveryPanel.hidden = !recoveredSnapshot;
    restoreButton?.addEventListener('click',restoreWorkspace);
    discardRecovery?.addEventListener('click',() => {
        if (window.confirm('فقط نسخه بازیابی این مرورگر کنار گذاشته شود؟ اسناد ذخیره‌شده در آرشیو باقی می‌مانند.')) clearRecovery();
    });

    if (embedded) {
        const originalForm = document.getElementById('stocktakeForm');
        originalForm.addEventListener('submit', event => {
            if (originalForm.dataset.categoryMode !== '1') return;
            event.preventDefault();
            event.stopImmediatePropagation();
            notice('برای ذخیره همه شمارش‌ها، دکمه «ذخیره یکجای پیش‌نویس‌ها» را بزنید؛ سپس جمع‌بندی را بررسی و همه را یکجا ثبت نهایی کنید.', true);
        }, true);
        document.getElementById('scClose').addEventListener('click', () => {
            if (bulkSaving || bulkFinalizing || bulkZeroing || pendingOperation) return;
            if (containsUnsavedCounts() && !window.confirm('شمارش‌های ذخیره‌نشده رها می‌شوند. به فرم محصول تکی برگردیم؟')) return;
            reset();
            app.hidden = true;
            document.querySelectorAll('[data-stocktake-single]').forEach(node => { node.hidden = false; });
            delete originalForm.dataset.categoryMode;
            if (autosave) document.getElementById('stocktakeDocumentType').value = 'انبارگردانی محصولی';
            show.focus();
        });
    }

    window.addEventListener('beforeunload',event => {
        if (!containsUnsavedCounts() && invalidCounts.size === 0 && !bulkSaving && !bulkFinalizing && !bulkZeroing) return;
        event.preventDefault();
        event.returnValue = '';
    });
});
