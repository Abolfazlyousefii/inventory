(() => {
    'use strict';
    const byId = id => document.getElementById(id);
    const panel = byId('salesQuotaRequestPanel');
    if (!panel) return;
    const destination = panel.dataset.review === 'manager' ? 'مدیر فروش' : 'مالی';

    const dialog = byId('salesQuotaRequestDialog');
    const open = byId('salesQuotaRequestOpen');
    const close = byId('salesQuotaRequestClose');
    const send = byId('salesQuotaRequestSubmit');
    const cancel = byId('salesQuotaRequestCancel');
    const retry = byId('salesQuotaReviewRetry');
    const refresh = byId('salesQuotaRequestRefresh');
    const reason = byId('salesQuotaRequestReason');
    const help = byId('salesQuotaRequestHelp');
    const fields = byId('salesQuotaRequestFields');
    const feedback = byId('salesQuotaRequestFeedback');
    const items = byId('salesQuotaRequestItems');
    const levels = byId('salesQuotaLevels');
    const documentLabel = byId('salesQuotaDocument');
    const adjustment = byId('salesQuotaAdjustment');
    const undo = byId('salesQuotaUndo');
    const heading = panel.querySelector('[data-sales-quota-title]');
    const status = panel.querySelector('[data-sales-quota-status]');
    const submittedReason = panel.querySelector('[data-sales-quota-reason]');
    const followUp = byId('salesQuotaRequestFollowUp');
    const connection = panel.querySelector('[data-sales-quota-connection]');
    const bridge = () => window.PreinvoiceQuotaBridge;
    const fa = value => new Intl.NumberFormat('fa-IR').format(Number(value));
    const digits = value => String(value).replace(/[0-9]/g, digit => '۰۱۲۳۴۵۶۷۸۹'[digit]);
    const text = (value, fallback) => typeof value === 'string' && /[\u0600-\u06ff]/.test(value) ? value : fallback;
    const labels = {
        pending: 'در انتظار تأیید مدیر فروش',
        approved: 'مجوز افزایش سهمیه صادر شد',
        rejected: 'درخواست رد شد',
        expired: 'مهلت درخواست یا مجوز پایان یافت',
        cancelled: 'درخواست لغو شد',
        stale: 'سهمیه باید دوباره بررسی شود',
        consumed: 'مجوز هنگام ثبت نهایی پیش‌فاکتور مصرف شد',
    };
    let active = null;
    let signature = '';
    let review = null;
    let busy = false;
    let timer = null;
    let read = null;
    let failures = 0;
    let dirty = false;
    let hasRequestHistory = false;
    let offerKey = '';
    let lastChange = null;

    const submitted = data => data?.status === 'consumed' && data.submitted_to_manager === true;
    const isSubmitted = () => submitted(active);
    const isPending = () => active?.status === 'pending' && !proposalMismatch(active);
    function setActive(data) {
        const wasSubmitted = isSubmitted();
        const wasPending = active?.status === 'pending';
        active = data;
        if (wasSubmitted !== isSubmitted() || wasPending !== (active?.status === 'pending')) {
            bridge().onStateChange?.();
        }
    }

    // Ignore prices, notes and line ordering. The server independently checks the saved document.
    function lineKey(rows) {
        const totals = new Map();
        for (const row of rows) {
            const key = [Number(row.id), Number(row.variety_id), Number(row.source_warehouse_id || 0)].join(':');
            totals.set(key, (totals.get(key) || 0) + Number(row.quantity));
        }
        return Array.from(totals).sort();
    }
    function keyOf(snapshot) {
        return JSON.stringify([snapshot.draft_uuid, snapshot.customer_id, lineKey(snapshot.products)]);
    }
    function currentKey() {
        try { return keyOf(bridge().snapshot()); } catch { return ''; }
    }
    function stopReading() {
        clearTimeout(timer);
        timer = null;
        read?.abort();
        read = null;
    }
    function schedule(delay) {
        clearTimeout(timer);
        if (!document.hidden && navigator.onLine !== false) timer = setTimeout(refreshStatus, delay);
    }
    function requestKey() {
        if (window.crypto.randomUUID) return window.crypto.randomUUID();
        const bytes = window.crypto.getRandomValues(new Uint8Array(16));
        bytes[6] = (bytes[6] & 15) | 64;
        bytes[8] = (bytes[8] & 63) | 128;
        return Array.from(bytes, (b,i) => ([4,6,8,10].includes(i) ? '-' : '') + b.toString(16).padStart(2,'0')).join('');
    }

    async function api(url, payload, controller = new AbortController()) {
        const timeout = setTimeout(() => controller.abort(), 15000);
        try {
            const headers = {'Accept':'application/json','X-Requested-With':'XMLHttpRequest'};
            const options = {headers, credentials:'same-origin', cache:'no-store', signal:controller.signal};
            if (payload) {
                headers['X-CSRF-TOKEN'] = bridge().csrf();
                headers['Content-Type'] = 'application/json';
                options.method = 'POST';
                options.body = JSON.stringify(payload);
            }
            const response = await fetch(url, options);
            const data = await response.json().catch(() => null);
            if (response.redirected || [401,403,419].includes(response.status)) {
                const message = response.status === 403
                    ? 'برای بررسی دسترسی به این پیش‌فاکتور با مدیر فروش هماهنگ کنید. اطلاعات فرم حفظ شده است.'
                    : 'نشست شما پایان یافته است. این صفحه را نبندید. در زبانه‌ای دیگر با همین حساب وارد شوید و وضعیت را دوباره بررسی کنید.';
                throw Object.assign(new Error(message), {session:true, status:response.status});
            }
            if (!response.ok || data?.ok !== true) {
                const detail = Object.values(data?.errors || {}).flat()[0] || data?.message;
                const fallback = response.status === 429 ? 'کمی صبر کنید و دوباره وضعیت را بررسی کنید.' : 'پاسخ معتبر دریافت نشد. دوباره تلاش کنید.';
                throw Object.assign(new Error(text(detail, fallback)), {status: response.status});
            }
            return data;
        } finally { clearTimeout(timeout); }
    }

    function panelMessage(title, message, tone = 'warning') {
        panel.hidden = false;
        panel.dataset.tone = tone;
        heading.textContent = title;
        status.textContent = message;
        submittedReason.hidden = followUp.hidden = true;
        connection.hidden = true;
        open.hidden = cancel.hidden = true;
    }
    function showReviewButton(label = 'بررسی سهمیه') {
        open.textContent = label;
        open.hidden = false;
    }
    function note(value) {
        connection.hidden = !value;
        connection.textContent = value;
    }
    function dialogMessage(message, tone = 'warning') {
        feedback.dataset.tone = tone;
        feedback.textContent = message;
        feedback.hidden = !message;
    }
    function allowRequest(allowed) {
        fields.hidden = send.hidden = send.disabled = !allowed;
    }
    function lock(value) {
        busy = value;
        open.disabled = refresh.disabled = cancel.disabled = retry.disabled = close.disabled = value;
        send.disabled = value || !review;
        reason.disabled = value;
        undo.disabled = value;
        items.inert = value;
        dialog.setAttribute('aria-busy', String(value));
    }
    function proposalMismatch(data) {
        return data.proposed_only && Array.isArray(data.proposed_lines)
            && JSON.stringify(lineKey(data.proposed_lines)) !== JSON.stringify(lineKey(bridge().snapshot().products));
    }
    function statusUrl(draft) {
        return panel.dataset.statusUrl.replace('__UUID__', encodeURIComponent(draft));
    }
    function updateStatus(data) {
        if (data.status !== 'none' && !Object.hasOwn(labels, data.status)) throw new Error('وضعیت درخواست مشخص نیست. دوباره بررسی کنید.');
        stopReading();
        failures = 0;
        note('');
        hasRequestHistory = data.status !== 'none';
        if (data.status === 'none') {
            setActive(null);
            panel.hidden = true;
            if (panel.dataset.errorCode === 'SALES_QUOTA_APPROVAL_REQUIRED' || (offerKey && offerKey === currentKey())) {
                panelMessage('بررسی سهمیه هفتگی', 'برای ارسال درخواست، ابتدا تعداد و مانده سهمیه را بررسی کنید.');
                showReviewButton('بررسی و درخواست سهمیه');
            }
            return;
        }
        offerKey = '';
        setActive(data);
        const mismatch = proposalMismatch(data);
        const number = data.request_id ? ' · درخواست ' + fa(data.request_id) : '';
        const approved = data.status === 'approved';
        const pending = data.status === 'pending';
        const executive = data.stage === 'executive';
        let label = labels[data.status];
        let message = text(data.message, labels[data.status]);
        if (pending) {
            if (executive) {
                label = 'در انتظار تأیید مدیر داخلی';
                message = 'مدیر فروش درخواست را تأیید کرده است.';
            } else {
                message = data.requires_executive
                    ? 'پس از تأیید مدیر فروش، درخواست به مدیر داخلی می‌رسد.'
                    : 'درخواست در صف فروش ویژه و سهمیه است.';
            }
            message += ' وضعیت خودکار به‌روز می‌شود.';
        }
        if (isSubmitted()) {
            label = 'سهمیه تأیید و پیش‌فاکتور ارسال شد';
            message = 'پیش‌فاکتور برای بررسی شرایط فروش به مدیر فروش ارسال شد. نیازی به ارسال مجدد نیست.';
        }
        if (approved) {
            message = 'همین پیش‌فاکتور را بدون تغییر اقلام به ' + destination + ' ارسال کنید.';
            const until = Date.parse(data.approval_expires_at);
            if (Number.isFinite(until)) {
                message += ' اعتبار تا ' + new Date(until).toLocaleString('fa-IR', {timeZone:'Asia/Tehran', dateStyle:'short', timeStyle:'short', hourCycle:'h23'}) + ' به وقت تهران.';
                const remaining = until - Date.parse(data.server_time);
                if (remaining > 0) message += ' حدود ' + fa(Math.ceil(remaining / 60000)) + ' دقیقه باقی مانده است.';
                schedule(Number.isFinite(remaining) ? Math.min(60000, Math.max(1000, remaining + 250)) : 30000);
            } else schedule(30000);
        }
        const teamBlocked = data.review_blocker === 'team';
        const retryable = ['rejected','cancelled','expired','stale'].includes(data.status);
        if (data.status === 'rejected' && data.decision_reason) {
            message = (executive ? 'دلیل رد مدیر داخلی: ' : 'دلیل رد مدیر فروش: ') + data.decision_reason;
        }
        if (retryable && !teamBlocked) {
            if (data.status === 'stale') message = 'درخواست قبلی در حال حاضر معتبر نیست.';
            message += ' برای همین پیش‌فاکتور «بررسی و درخواست مجدد» را بزنید. پس از بررسی سهمیه، دلیل را بنویسید و درخواست تازه را ارسال کنید.';
        }
        if (mismatch && (pending || approved)) {
            message = 'اقلام فعلی با درخواست ثبت‌شده یکسان نیستند. پیش از ارسال، تعدادها را بررسی کنید.';
        }
        const title = teamBlocked ? 'عضویت در تیم فروش باید بررسی شود'
            : mismatch && (pending || approved) ? 'اقلام پیش‌فاکتور تغییر کرده‌اند' : label;
        panelMessage(title + number,
            message, isSubmitted() || (approved && !mismatch) ? 'approved' : 'warning');
        followUp.hidden = !isSubmitted();
        if (pending && data.reason) {
            submittedReason.textContent = 'دلیل درخواست شما: ' + data.reason;
            submittedReason.hidden = false;
        }
        cancel.hidden = !(data.can_cancel ?? (pending || approved)) || !data.uuid;
        if (teamBlocked) showReviewButton('بررسی دوباره سهمیه');
        else if (retryable) showReviewButton('بررسی و درخواست مجدد');
        else if (mismatch && (pending || approved)) showReviewButton();
        if (pending) schedule(5000);
    }
    async function refreshStatus() {
        if (busy || read || dialog.open || document.hidden || !bridge() || dirty) return;
        const draft = bridge().draftUuid();
        if (!draft) return;
        if (navigator.onLine === false) {
            if (!panel.hidden) note('ارتباط قطع است. پس از اتصال، وضعیت دوباره بررسی می‌شود.');
            return;
        }
        const controller = new AbortController();
        read = controller;
        const key = currentKey();
        try {
            const result = await api(statusUrl(draft), null, controller);
            if (controller !== read || key !== currentKey()) return;
            updateStatus(result);
        } catch (error) {
            if (controller !== read || key !== currentKey()) return;
            if (panel.hidden) panelMessage('وضعیت سهمیه', 'هنوز وضعیت درخواست مشخص نیست.');
            note(text(error.message, 'ارتباط برقرار نیست. آخرین وضعیت نمایش داده شده است. دوباره بررسی کنید.'));
            if (!error.session) schedule([10000, 20000, 30000][Math.min(2, failures++)]);
        } finally { if (read === controller) read = null; }
    }

    function element(tag, value) {
        const node = document.createElement(tag);
        node.textContent = value;
        return node;
    }
    function clearAdjustment() {
        lastChange = null;
        adjustment.hidden = true;
    }
    async function adjust(change, reverse = false) {
        if (busy || !dialog.open || isSubmitted() || isPending()) return;
        const {key, productId, variantId, from, to, name} = change;
        if (key !== currentKey() || !bridge().setQuotaQuantity(productId, variantId, from, to)) {
            clearAdjustment();
            review = null;
            allowRequest(false);
            showItems([]);
            retry.hidden = false;
            dialogMessage('اقلام تغییر کرده‌اند. سهمیه را دوباره بررسی کنید.');
            return;
        }
        // Recalculate from the new draft. Never reuse a previous version, request key or approval.
        changed();
        if (!reverse) {
            lastChange = {key:currentKey(), productId, variantId, from:to, to:from, name};
            byId('salesQuotaAdjustmentText').textContent = name + ' به ' + fa(to) + ' عدد کاهش یافت.';
            adjustment.hidden = false;
        }
        await check();
    }
    undo.addEventListener('click', () => lastChange && adjust(lastChange, true));

    function showItems(rows, snapshot) {
        items.replaceChildren();
        items.scrollTop = 0;
        items.hidden = true;
        levels.hidden = true;
        const exceptions = rows.filter(row => ['approval_required','absolute_limit','stock'].includes(row.result));
        if (!exceptions.length) return;
        const calculation = document.createElement('details');
        calculation.append(element('summary', 'مبنای محاسبه'));
        const key = keyOf(snapshot);
        for (const row of exceptions) {
            const stock = row.result === 'stock';
            const executive = row.result === 'absolute_limit';
            const allowed = stock ? row.available_stock : row.normal_available ?? row.normal_remaining;
            const excess = stock ? row.requested - allowed : row.excess ?? row.requested - allowed;
            const card = document.createElement('article');
            card.dataset.level = stock ? 'stock' : executive ? 'executive' : 'manager';
            const variant = String(row.variant || '').trim();
            const product = String(row.product || '').trim();
            const name = digits(product && variant.startsWith(product) ? variant : [product,variant].filter(Boolean).join(' · '));
            const info = document.createElement('div');
            info.append(element('h4', name));
            info.append(element('span', stock ? 'کسری موجودی' : executive ? 'بیش از ۵۰٪ · مدیر داخلی' : 'تا ۵۰٪ · مدیر فروش'));
            if (stock && row.low_stock_exempt) info.append(element('small', 'معاف از سهمیه'));
            const metrics = document.createElement('dl');
            for (const [label, value] of [
                [stock ? 'موجودی' : 'بدون تأیید', allowed], ['درخواست', row.requested],
                [stock ? 'کسری' : 'مازاد', excess],
            ]) {
                const metric = document.createElement('div');
                metric.append(element('dt', label), element('dd', Number.isSafeInteger(value) ? fa(value) : '—'));
                metrics.append(metric);
            }
            card.append(info, metrics);
            const productId = Number(row.product_id);
            const variantId = Number(row.variant_id);
            const lines = snapshot.products.filter(line => Number(line.id) === productId &&
                Number(line.variety_id) === variantId && !line.source_warehouse_id);
            if (bridge().setQuotaQuantity && lines.length === 1 && lines[0].quantity === row.requested &&
                Number.isSafeInteger(allowed) && allowed > 0 && allowed < row.requested) {
                const reduce = element('button', 'کاهش به ' + fa(allowed) + ' عدد');
                reduce.type = 'button';
                reduce.setAttribute('aria-label', name + '، ' + reduce.textContent);
                reduce.addEventListener('click', () => adjust({key, productId, variantId, from:row.requested, to:allowed, name}));
                card.append(reduce);
            }
            const description = element('p', '');
            description.append(element('b', name + (row.code ? ' · کد ' + digits(row.code) : '')));
            const basis = stock ? 'موجودی قابل فروش پیش از سفارش ' + fa(row.available_stock) + ' عدد است.'
                : 'مبنای هفته ' + fa(row.base_quantity) + '، مصرف قبلی ' + fa(row.used) +
                    '، پس از سفارش ' + fa(row.projected_usage ?? row.used + row.requested) +
                    ' عدد. سقف فروشنده ' + fa(row.normal_cap) + ' و سقف مدیر فروش ' + fa(row.absolute_cap) + ' عدد است.';
            description.append(element('span', basis));
            calculation.append(description);
            items.append(card);
        }
        calculation.append(element('p', 'اگر پیش از این سفارش فقط ۱ تا ۴ عدد قابل فروش باشد، سهمیه اعمال نمی‌شود.'));
        items.append(calculation);
        items.hidden = false;
    }
    function changed() {
        if (isSubmitted()) return;
        const key = currentKey();
        if (signature === key) return;
        signature = key;
        clearAdjustment();
        offerKey = '';
        stopReading();
        if (!active && !review && panel.hidden && !dialog.open) return;
        review = null;
        setActive(null);
        dirty = true;
        panelMessage('اقلام یا مشتری تغییر کرده‌اند', 'برای اطلاع از سهمیه فعلی، پیش‌فاکتور را دوباره بررسی کنید.');
        showReviewButton();
        if (dialog.open) {
            allowRequest(false);
            showItems([]);
            retry.hidden = false;
            dialogMessage('اطلاعات پیش‌فاکتور تغییر کرده است. ابتدا سهمیه را دوباره بررسی کنید.');
        }
    }

    // Only an explicit seller click may continue to the existing submit path.
    // Preview failures never authorize a sale. The transaction always runs SalesLimitGuard.
    async function check(beforeSubmit = false) {
        if (busy || isSubmitted()) return false;
        stopReading();
        lock(true);
        review = null;
        allowRequest(false);
        retry.hidden = true;
        showItems([]);
        if (!beforeSubmit) {
            byId('salesQuotaDialogTitle').textContent = 'بررسی سهمیه مشتری';
            documentLabel.textContent = '';
            if (!dialog.open) dialog.showModal();
            dialogMessage('در حال بررسی اقلام و سهمیه مشتری…');
        }
        let key;
        let previewReceived = false;
        try {
            if (!beforeSubmit) await bridge().ensureSaved();
            const snapshot = bridge().snapshot();
            if (!snapshot.draft_uuid || !snapshot.customer_id || !snapshot.products.length) {
                if (beforeSubmit) return true;
                throw new Error('ابتدا مشتری و اقلام پیش‌فاکتور را انتخاب کنید.');
            }
            key = signature = keyOf(snapshot);
            if (lastChange && lastChange.key !== key) clearAdjustment();
            const result = await api(panel.dataset.previewUrl, snapshot);
            previewReceived = true;
            if (key !== currentKey() || String(result.draft_uuid) !== String(snapshot.draft_uuid)) {
                throw Object.assign(new Error('اقلام یا پیش‌فاکتور تغییر کرده است. دوباره بررسی کنید.'), {status:409});
            }
            dirty = false;
            offerKey = '';
            if (!['blocked','normal','approval_required'].includes(result.status)) throw new Error('بررسی سهمیه امکان‌پذیر نیست.');
            const required = result.status === 'approval_required';
            const blocked = result.status === 'blocked';
            const rows = Array.isArray(result.items) ? result.items : [];
            const needsExecutive = result.requires_executive === true || rows.some(row => row.result === 'absolute_limit');
            if (required && (!result.document_version || !rows.some(row => ['approval_required','absolute_limit'].includes(row.result))
                || rows.some(row => row.result === 'stock'))) {
                throw Object.assign(new Error('جزئیات سهمیه کامل نیست. دوباره بررسی کنید.'), {status:409});
            }
            if (result.active_request_status || isPending()) {
                const fresh = await api(statusUrl(snapshot.draft_uuid));
                if (key !== currentKey()) throw Object.assign(new Error('اقلام تغییر کرده‌اند. دوباره بررسی کنید.'), {status:409});
                const current = ['pending','approved'].includes(fresh.status) && !proposalMismatch(fresh);
                if (current || submitted(fresh) || result.active_request_status) {
                    if (dialog.open) dialog.close();
                    updateStatus(fresh);
                    panel.scrollIntoView({block:'center'});
                    return beforeSubmit && current && fresh.status === 'approved';
                }
            }
            setActive(null);
            if (result.status === 'normal' && beforeSubmit) return true;
            const hardLimit = blocked && rows.some(row => row.result === 'stock');
            const requestType = needsExecutive ? 'فروش ویژه' : 'افزایش سهمیه';
            const title = required ? (hasRequestHistory ? 'درخواست مجدد ' : 'درخواست ') + requestType
                : hardLimit ? 'اصلاح تعداد اقلام' : 'بررسی سهمیه';
            const guidance = needsExecutive
                ? 'درخواست را به مدیر فروش بفرستید تا در صورت تأیید به مدیر داخلی ارجاع دهد.'
                : 'برای تعداد درخواستی، تأیید مدیر فروش کافی است.';
            const message = required ? guidance
                : hardLimit ? 'تعداد را تا موجودی قابل فروش کم کنید. تأیید سهمیه، کسری موجودی را برطرف نمی‌کند.'
                : blocked ? text(result.message, 'شرایط ثبت این اقلام فراهم نیست. تعدادها را بررسی کنید.')
                : 'نیازی به تأیید سهمیه نیست. به پیش‌فاکتور برگردید و آن را به ' + destination + ' ارسال کنید.';
            panelMessage(title, message, hardLimit ? 'blocked' : required || blocked ? 'warning' : 'approved');
            if (required) {
                offerKey = key;
                showReviewButton(hasRequestHistory ? 'بررسی و درخواست مجدد' : 'بررسی و درخواست سهمیه');
            } else if (result.review_blocker === 'team' || (blocked && hasRequestHistory && !hardLimit)) {
                showReviewButton('بررسی دوباره سهمیه');
                retry.hidden = false;
            }
            if (!dialog.open) dialog.showModal();
            byId('salesQuotaDialogTitle').textContent = title;
            documentLabel.textContent = 'پیش‌فاکتور ' + digits(snapshot.draft_uuid);
            dialogMessage(message, required ? 'route' : panel.dataset.tone);
            showItems(rows, snapshot);
            levels.hidden = !required;
            levels.dataset.stage = needsExecutive ? 'executive' : 'manager';
            if (required) {
                review = {key, payload: {...snapshot, document_version: String(result.document_version), request_key: requestKey()}};
                const autoSubmit = bridge().canAutoSubmit?.() && !result.proposed_only;
                if (autoSubmit) review.payload.auto_submit = 1;
                help.textContent = autoSubmit
                    ? 'پس از تأیید، در صورت امکان پیش‌فاکتور خودکار به صف بررسی شرایط فروش می‌رود.'
                    : 'پس از تأیید، پیش‌فاکتور را به ' + destination + ' ارسال کنید. با درخواست سهمیه موجودی رزرو نمی‌شود.';
                send.textContent = hasRequestHistory ? 'ارسال درخواست مجدد' : 'ارسال به مدیر فروش';
                allowRequest(true);
            }
            return false;
        } catch (error) {
            // A failed status lookup must not override a preview that has already identified a pending request.
            if (beforeSubmit && !previewReceived && !isPending() && (!key || key === currentKey()) &&
                (active?.status === 'approved' || (!error.session && error.status !== 409))) return true;
            if (!dialog.open) dialog.showModal();
            dialogMessage(text(error.message, 'بررسی سهمیه انجام نشد. ارتباط را بررسی و دوباره تلاش کنید.'));
            retry.hidden = false;
            return false;
        } finally {
            lock(false);
            if (dialog.open) {
                // On narrow screens the keyboard would cover the quantities before review.
                const readFirst = !items.hidden && (items.scrollHeight > items.clientHeight || window.innerWidth < 560);
                (readFirst ? items : review ? reason : retry.hidden ? close : retry).focus();
            }
        }
    }

    send.addEventListener('click', async () => {
        if (busy || !review) return;
        if (review.key !== currentKey()) { changed(); return; }
        const value = reason.value.trim();
        if (value.length < 5 || value.length > 1500) {
            dialogMessage('دلیل درخواست را در ۵ تا ۱۵۰۰ نویسه توضیح دهید.');
            reason.focus();
            return;
        }
        const request = review;
        lock(true);
        dialogMessage('در حال ارسال درخواست برای مدیر فروش…');
        try {
            const data = await api(panel.dataset.requestUrl, {...request.payload, reason:value});
            if (request.key !== currentKey()) { changed(); return; }
            reason.value = '';
            review = null;
            panel.dataset.errorCode = '';
            dialog.close();
            updateStatus(data);
            panel.scrollIntoView({block:'nearest'});
        } catch (error) {
            dialogMessage(text(error.message, 'پاسخ ارسال دریافت نشد. دوباره تلاش کنید یا وضعیت را بررسی کنید.'));
            if ([409,422].includes(error.status)) {
                review = null;
                allowRequest(false);
                clearAdjustment();
                showItems([]);
                retry.hidden = false;
            }
        } finally { lock(false); }
    });
    cancel.addEventListener('click', async () => {
        if (busy || !active?.uuid || !window.confirm('درخواست افزایش سهمیه لغو شود؟')) return;
        stopReading();
        const key = currentKey();
        lock(true);
        try {
            const data = await api(panel.dataset.cancelUrlTemplate.replace('__UUID__', encodeURIComponent(active.uuid)), {version:active.version});
            if (key === currentKey()) updateStatus(data);
        } catch (error) {
            note(text(error.message, 'لغو درخواست انجام نشد. وضعیت درخواست را بررسی کنید.'));
            if (!error.session) schedule(5000);
        } finally { lock(false); }
    });
    open.addEventListener('click', () => check());
    retry.addEventListener('click', () => check());
    refresh.addEventListener('click', () => dirty ? check() : refreshStatus());
    close.addEventListener('click', () => dialog.close());
    dialog.addEventListener('cancel', event => { if (busy) event.preventDefault(); });
    dialog.addEventListener('close', () => {
        clearAdjustment();
        review = null;
        if (active && !dirty && !timer) refreshStatus();
    });
    function restored() {
        if (!bridge()) return;
        stopReading();
        dirty = false;
        signature = currentKey();
        review = null;
        setActive(null);
        hasRequestHistory = false;
        offerKey = '';
        reason.value = '';
        panel.hidden = true;
        if (dialog.open) dialog.close();
        refreshStatus();
    }
    document.addEventListener('visibilitychange', () => document.hidden ? stopReading() : refreshStatus());
    window.addEventListener('offline', () => {
        stopReading();
        if (!panel.hidden) note('ارتباط قطع است. پس از اتصال، وضعیت دوباره بررسی می‌شود.');
    });
    window.addEventListener('online', refreshStatus);
    window.addEventListener('focus', refreshStatus);
    window.addEventListener('preinvoice:quota-draft-ready', restored);
    window.addEventListener('pagehide', stopReading);
    window.PreinvoiceQuota = {beforeSubmit: () => check(true), changed, isPending, isSubmitted};
    Promise.resolve(window.PreinvoiceQuotaReady).then(restored);
})();
