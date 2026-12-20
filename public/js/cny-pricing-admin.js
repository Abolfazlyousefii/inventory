/* CNY management UI. The server remains the sole source of pricing and approval. */
(function () {
    'use strict';
    const draftFingerprint = entries => JSON.stringify(Array.from(entries).filter(([key]) => key !== '_token' && key !== 'preview_token'));
    const canActivate = (approval, snapshot, now = Date.now()) => Boolean(approval?.token && approval.snapshot === snapshot && now < approval.expiresAt);
    function duplicateTimes(times) {
        const seen = new Set(), duplicates = new Set();
        for (const time of times) if (time) { if (seen.has(time)) duplicates.add(time); seen.add(time); }
        return [...duplicates];
    }
    const inputName = key => { const [first, ...rest] = String(key).split('.'); return first + rest.map(part => `[${part}]`).join(''); };
    if (typeof module !== 'undefined' && module.exports) module.exports = { draftFingerprint, canActivate, duplicateTimes, inputName };
    if (typeof document === 'undefined') return;

    function initialize() {
        const byId = id => document.getElementById(id);
        const form = byId('cny-settings-form');
        if (!form) return;
        const nav = byId('cny-nav'), panels = [...byId('cny-workspace').querySelectorAll('[data-cny-panel]')];
        const draftBanner = byId('cny-nav-draft');
        const statusDetail = byId('cny-status-detail');
        if (document.querySelector('.cny-admin').getBoundingClientRect().width <= 460) statusDetail.open = false;
        const token = byId('cny-preview-token'), previewButton = byId('cny-preview-button'), saveButton = byId('cny-save-button');
        const resetButton = byId('cny-reset-button'), message = byId('cny-preview-message'), errorBox = byId('cny-preview-errors');
        const results = byId('cny-preview-results'), previewRows = byId('cny-preview-rows'), summary = byId('cny-preview-summary');
        const reasons = byId('cny-preview-reasons'), sampleNote = byId('cny-preview-samples');
        const slots = byId('cny-slots'), exceptions = byId('cny-exceptions'), dialog = byId('cny-activation-dialog');
        const draftState = byId('cny-draft-state'), draftHint = byId('cny-draft-hint');
        const addSlot = byId('cny-add-slot'), addException = byId('cny-add-exception');
        const format = number => number === null || number === undefined ? '—' : Number(number).toLocaleString('fa-IR', {maximumFractionDigits: 2});
        const readSnapshot = () => draftFingerprint(new FormData(form));
        const initial = readSnapshot(), initialSlots = slots.cloneNode(true), initialExceptions = exceptions.cloneNode(true);
        const initialVersion = form.elements.namedItem('version').value;
        const skipLabels = JSON.parse(form.dataset.skipLabels || '{}');
        const nextIndex = (body, type) => Math.max(-1, ...[...body.querySelectorAll('[name]')].map(field => Number(field.name.match(new RegExp(`^${type}\\[(\\d+)\\]`))?.[1] ?? -1))) + 1;
        let slotIndex = nextIndex(slots, 'slots'), exceptionIndex = nextIndex(exceptions, 'exceptions');
        let lastSnapshot = initial, generation = 0, approval = null, previewData = null, expiryTimer = null;
        let busy = false, submitting = false, confirmed = false, invalidHandled = false;

        function selectPanel(id, {scroll = false, writeHash = false} = {}) {
            const panel = panels.find(item => item.id === id) || panels[0];
            // Hidden fields still belong to this single form and are submitted normally.
            for (const item of panels) item.hidden = item !== panel;
            form.hidden = !form.contains(panel);
            draftBanner.hidden = !form.hidden || readSnapshot() === initial;
            for (const link of nav.querySelectorAll('a')) {
                if (link.hash === '#' + panel.id) link.setAttribute('aria-current', 'location');
                else link.removeAttribute('aria-current');
            }
            if (writeHash && window.location.hash !== '#' + panel.id) window.history.replaceState(null, '', '#' + panel.id);
            if (scroll) nav.scrollIntoView({block: 'start', behavior: 'instant'});
        }
        nav.addEventListener('click', event => {
            const link = event.target.closest('a[href^="#"]');
            if (!link || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey || event.button !== 0) return;
            event.preventDefault();
            selectPanel(link.hash.slice(1), {scroll: true, writeHash: true});
        });
        byId('cny-return-preview').addEventListener('click', event => { event.preventDefault(); selectPanel('cny-preview', {scroll: true, writeHash: true}); });
        window.addEventListener('hashchange', () => selectPanel(window.location.hash.slice(1)));
        const query = new URLSearchParams(location.search);
        selectPanel(location.hash.slice(1) || (query.has('history') ? 'cny-settings-history' : query.has('runs') ? 'cny-run-history' : 'cny-formula'));

        function setMessage(text, tone = 'neutral') { message.textContent = text; message.dataset.tone = tone; }
        function clearFieldErrors() {
            for (const field of form.querySelectorAll('[data-cny-server-error]')) {
                field.removeAttribute('data-cny-server-error'); field.removeAttribute('aria-invalid');
            }
            errorBox.hidden = true;
            errorBox.querySelector('ul').replaceChildren();
        }
        function showFieldErrors(errors) {
            const list = errorBox.querySelector('ul');
            list.replaceChildren();
            for (const [key, values] of Object.entries(errors || {})) {
                const field = form.elements.namedItem(inputName(key));
                if (field && field instanceof HTMLElement && field.type !== 'hidden') {
                    field.dataset.cnyServerError = '1'; field.setAttribute('aria-invalid', 'true');
                }
                for (const text of [].concat(values)) {
                    const li = document.createElement('li');
                    if (field && field instanceof HTMLElement && field.type !== 'hidden') {
                        const button = document.createElement('button'); button.type = 'button'; button.className = 'cny-error-link'; button.textContent = text;
                        button.addEventListener('click', () => { revealField(field); field.focus(); }); li.append(button);
                    } else li.textContent = text;
                    list.append(li);
                }
            }
            errorBox.hidden = !list.children.length;
        }
        function clearResults() {
            results.hidden = summary.hidden = reasons.hidden = sampleNote.hidden = true;
            previewRows.replaceChildren(); byId('cny-preview-reason-list').replaceChildren();
        }
        function updateActionState() {
            const snapshot = readSnapshot(), dirty = snapshot !== initial, ready = canActivate(approval, snapshot);
            draftBanner.hidden = !form.hidden || !dirty;
            resetButton.disabled = !dirty || submitting;
            previewButton.disabled = busy || submitting;
            saveButton.disabled = busy || submitting || !ready || (!dirty && initialVersion !== '0');
            previewButton.textContent = busy ? 'در حال محاسبه…' : (ready ? 'پیش‌نمایش مجدد' : 'محاسبه پیش‌نمایش');
            draftState.dataset.state = busy ? 'busy' : ready ? 'ready' : dirty ? 'dirty' : 'clean';
            draftState.textContent = submitting ? 'در حال ثبت…' : busy ? 'در حال دریافت پیش‌نمایش' : ready ? (dirty || initialVersion === '0' ? 'پیش‌نمایش آماده است' : 'تغییری برای ذخیره وجود ندارد') : dirty ? 'تغییرات ذخیره نشده' : 'تنظیمات فعال فعلی';
            draftHint.textContent = ready ? (dirty || initialVersion === '0' ? 'نتیجه را بررسی و در صورت تأیید فعال کنید.' : 'پیش‌نمایش با تنظیمات فعال یکسان است.') : dirty ? 'برای ذخیره، ابتدا اثر تغییرات را بررسی کنید.' : 'ویرایش تنظیمات به‌تنهایی قیمت‌ها را تغییر نمی‌دهد.';
        }
        function clearApproval(text, tone = 'neutral') {
            generation++;
            approval = null; previewData = null; token.value = '';
            clearTimeout(expiryTimer); expiryTimer = null;
            clearResults(); clearFieldErrors();
            setMessage(text, tone); updateActionState();
        }
        function synchronizeDraft() {
            const snapshot = readSnapshot();
            if (snapshot !== lastSnapshot) {
                lastSnapshot = snapshot;
                clearApproval('تنظیمات تغییر کرده است. پیش‌نمایش تازه بگیرید.');
            } else updateActionState();
        }
        function expirePreview() {
            if (approval && !canActivate(approval, readSnapshot())) {
                clearApproval('اعتبار پیش‌نمایش پایان یافته یا تنظیمات تغییر کرده است. دوباره پیش‌نمایش بگیرید.', 'warning');
            }
        }
        function scheduleRows() {
            return [...slots.querySelectorAll('.cny-slot-row')].map(row => ({
                id: row.querySelector('input[type="hidden"]').value,
                time: row.querySelector('input[type="time"]').value,
                enabled: row.querySelector('select').value,
            }));
        }
        function updateSchedule() {
            const rows = scheduleRows(), savedRows = rows.filter(row => row.id);
            for (const select of exceptions.querySelectorAll('select[name$="[slot_id]"]')) {
                const selected = select.value;
                select.replaceChildren(...savedRows.map(row => new Option(row.time || 'ساعت تعیین نشده', row.id)));
                if (savedRows.some(row => row.id === selected)) select.value = selected;
            }
            byId('cny-slot-count').textContent = format(rows.length) + ' نوبت';
            byId('cny-exception-count').textContent = format(exceptions.children.length) + ' استثنا';
            byId('cny-exceptions-empty').hidden = exceptions.children.length > 0;
            addSlot.disabled = rows.length >= 48;
            addException.disabled = exceptions.children.length >= 200 || !savedRows.length;
            const duplicates = duplicateTimes(rows.map(row => row.time));
            for (const field of slots.querySelectorAll('input[type="time"]')) field.setCustomValidity(duplicates.includes(field.value) ? 'دو نوبت با ساعت یکسان مجاز نیست.' : '');
            // A saved exception always refers to a saved slot ID, not an unsaved draft ID.
        }
        function updateAutomation() {
            const fetchField = form.elements.namedItem('auto_fetch');
            fetchField.setCustomValidity(fetchField.value === '1' && form.dataset.fetchAvailable !== '1' ? 'منبع نوبیتکس در زیرساخت خاموش است.' : '');
            for (const select of form.querySelectorAll('.cny-state-select')) select.dataset.enabled = select.value === '1' ? 'true' : 'false';
        }
        function revealField(field) {
            const panel = field.closest('[data-cny-panel]');
            if (panel) selectPanel(panel.id, {scroll: true, writeHash: true});
            for (let parent = field.parentElement; parent && parent !== form; parent = parent.parentElement) if (parent.tagName === 'DETAILS') parent.open = true;
        }
        form.addEventListener('invalid', event => {
            if (invalidHandled) return;
            invalidHandled = true; setTimeout(() => { invalidHandled = false; }, 0);
            revealField(event.target);
        }, true);
        function handleChange(event) {
            if (slots.contains(event.target) && event.target.matches('input[type="time"],select')) updateSchedule();
            if (event.target.matches('.cny-state-select')) updateAutomation();
            synchronizeDraft();
        }
        form.addEventListener('input', handleChange);
        form.addEventListener('change', handleChange);
        // Datepicker or other scripts may update a field without dispatching input/change.
        // Recheck on focus/visibility and before activation; poll only while a preview is held.
        window.addEventListener('focus', () => { synchronizeDraft(); expirePreview(); });
        document.addEventListener('visibilitychange', () => { if (!document.hidden) { synchronizeDraft(); expirePreview(); } });
        setInterval(() => { if (approval && !document.hidden) { synchronizeDraft(); expirePreview(); } }, 1000);

        function appendRow(type, index) {
            const isSlot = type === 'slots', body = isSlot ? slots : exceptions;
            if (body.children.length >= (isSlot ? 48 : 200)) return;
            const fragment = byId(isSlot ? 'cny-slot-template' : 'cny-exception-template').content.cloneNode(true);
            fragment.querySelectorAll('[data-name]').forEach(field => { field.name = `${type}[${index}][${field.dataset.name}]`; });
            const row = fragment.firstElementChild;
            body.append(fragment);
            updateSchedule(); synchronizeDraft();
            row.querySelector('input:not([type="hidden"]),select')?.focus();
        }
        addSlot.addEventListener('click', () => appendRow('slots', slotIndex++));
        addException.addEventListener('click', () => appendRow('exceptions', exceptionIndex++));
        form.addEventListener('click', event => {
            const remove = event.target.closest('.cny-remove,.cny-remove-new-slot');
            if (!remove) return;
            const row = remove.closest('.cny-exception-row,.cny-slot-row');
            if (row.classList.contains('cny-slot-row') && row.querySelector('input[type="hidden"]').value) return;
            row.remove(); updateSchedule(); synchronizeDraft();
            (remove.classList.contains('cny-remove-new-slot') ? addSlot : addException).focus();
        });
        resetButton.addEventListener('click', () => {
            if (!window.confirm('تمام تغییرات ذخیره‌نشده کنار گذاشته شود؟')) return;
            form.reset(); slots.replaceChildren(...initialSlots.cloneNode(true).children); exceptions.replaceChildren(...initialExceptions.cloneNode(true).children);
            slotIndex = nextIndex(slots, 'slots'); exceptionIndex = nextIndex(exceptions, 'exceptions');
            updateSchedule(); updateAutomation(); lastSnapshot = readSnapshot();
            clearApproval('تنظیمات فعال بازیابی شد. در صورت نیاز پیش‌نمایش بگیرید.');
        });
        window.addEventListener('beforeunload', event => {
            if (!submitting && readSnapshot() !== initial) { event.preventDefault(); event.returnValue = ''; }
        });

        function renderPreview(data) {
            previewData = data;
            if (!data.valid_rate) {
                setMessage(data.message || 'نرخ معتبر موجود نیست. ثبت تنظیمات ممکن است، ولی اعمال قیمت تا دریافت نرخ معتبر معوق می‌ماند.', 'warning');
                return;
            }
            const skipped = Object.values(data.skipped || {}).reduce((sum, count) => sum + Number(count || 0), 0);
            byId('cny-preview-checked').textContent = format(data.checked);
            byId('cny-preview-eligible').textContent = format(data.count);
            byId('cny-preview-skipped').textContent = format(skipped);
            summary.hidden = false;
            const samples = data.samples || [];
            setMessage(Number(data.count) ? 'پیش‌نمایش آماده است. قیمت‌های زیر نتیجه محاسبه با نرخ معتبر فعلی هستند، نه قیمت‌های اعمال‌شده.' : 'با این ورودی‌ها، کالای واجد شرایط محاسبه یافت نشد.', 'success');
            for (const [key, count] of Object.entries(data.skipped || {})) {
                const li = document.createElement('li');
                li.textContent = `${skipLabels[key] || key}: ${format(count)}`; byId('cny-preview-reason-list').append(li);
            }
            reasons.hidden = skipped === 0;
            const rows = document.createDocumentFragment();
            for (const item of samples) {
                const row = document.createElement('tr');
                const cells = [item.name, format(item.old_rial / 10), format(item.new_rial / 10), format(item.difference_rial / 10), item.difference_percent === null ? '—' : format(item.difference_percent) + '٪'];
                for (const [index, cellValue] of cells.entries()) {
                    const cell = document.createElement('td'); cell.textContent = cellValue;
                    if (index > 0) cell.classList.add('cny-amount');
                    if (index >= 3) cell.dataset.delta = item.difference_rial > 0 ? 'up' : item.difference_rial < 0 ? 'down' : 'flat';
                    if (index === 2) cell.classList.add('cny-proposed-price');
                    row.append(cell);
                }
                rows.append(row);
            }
            previewRows.append(rows); results.hidden = !samples.length;
            sampleNote.hidden = !samples.length;
            sampleNote.textContent = `نمایش ${format(samples.length)} نمونه از ${format(data.count)} کالای واجد شرایط${data.rate_id ? ` · شناسه نرخ: ${format(data.rate_id)}` : ''}`;
        }
        previewButton.addEventListener('click', async () => {
            if (busy || submitting) return;
            updateSchedule(); updateAutomation(); synchronizeDraft();
            if (!form.reportValidity()) return;
            selectPanel('cny-preview', {scroll: true, writeHash: true});
            clearApproval('در حال محاسبه پیش‌نمایش…');
            const requestSnapshot = readSnapshot(), requestGeneration = generation;
            const startedAt = Date.now();
            busy = true; updateActionState();
            const controller = new AbortController(), timeout = setTimeout(() => controller.abort(), 45000);
            try {
                const response = await fetch(form.dataset.previewUrl, {
                    method: 'POST', headers: {Accept: 'application/json'},
                    body: new URLSearchParams(new FormData(form)), credentials: 'same-origin', signal: controller.signal,
                });
                if (generation !== requestGeneration || readSnapshot() !== requestSnapshot) return;
                if (response.status === 419 || response.status === 401 || response.redirected) throw new Error('نشست کاربری پایان یافته است. صفحه را تازه‌سازی کنید.');
                if (response.status === 403) throw new Error('شما مجوز این عملیات را ندارید.');
                if (!response.headers.get('content-type')?.includes('application/json')) throw new Error('پاسخ سرور معتبر نبود. دوباره تلاش کنید.');
                const data = await response.json();
                if (generation !== requestGeneration || readSnapshot() !== requestSnapshot) return;
                if (!response.ok) {
                    if (data.errors && response.status === 422) showFieldErrors(data.errors);
                    throw new Error(response.status === 422 ? 'پیش‌نمایش انجام نشد. ورودی‌ها را بررسی کنید.' : 'خطا در دریافت پیش‌نمایش. دوباره تلاش کنید.');
                }
                renderPreview(data);
                if (typeof data.preview_token !== 'string' || !data.preview_token) throw new Error('تأییدیه پیش‌نمایش دریافت نشد. دوباره تلاش کنید.');
                // The server expires tokens after 15 minutes. A conservative client limit also covers request latency.
                approval = {token: data.preview_token, snapshot: requestSnapshot, expiresAt: startedAt + 14 * 60 * 1000};
                token.value = approval.token;
                expiryTimer = setTimeout(expirePreview, Math.max(0, approval.expiresAt - Date.now()));
            } catch (error) {
                if (generation === requestGeneration && readSnapshot() === requestSnapshot) setMessage(error.name === 'AbortError' ? 'زمان انتظار پیش‌نمایش پایان یافت. دوباره تلاش کنید.' : error.message, 'danger');
            } finally {
                clearTimeout(timeout); busy = false; synchronizeDraft(); expirePreview(); updateActionState();
            }
        });
        function confirmationLines() {
            const values = new FormData(form), lines = [];
            lines.push(values.get('auto_fetch') === '1' ? 'دریافت خودکار نرخ: فعال' : 'دریافت خودکار نرخ: متوقف');
            lines.push(values.get('auto_apply') === '1' && form.dataset.applyAvailable === '1' ? 'اعمال خودکار قیمت: فعال' : 'اعمال خودکار قیمت: متوقف (در پنل یا زیرساخت)');
            lines.push(previewData?.valid_rate ? `کالاهای واجد شرایط در پیش‌نمایش: ${format(previewData.count)}؛ اجرای نهایی با نرخ معتبر زمان اجرا انجام می‌شود.` : 'نرخ معتبر موجود نیست؛ ثبت تنظیمات به معنای تغییر قیمت نیست.');
            return lines;
        }
        form.addEventListener('submit', event => {
            if (submitting) { event.preventDefault(); return; }
            synchronizeDraft(); expirePreview();
            if (busy || !canActivate(approval, readSnapshot()) || token.value !== approval.token || (readSnapshot() === initial && initialVersion !== '0')) {
                event.preventDefault(); confirmed = false; selectPanel('cny-preview', {scroll: true, writeHash: true});
                setMessage('ابتدا پیش‌نمایش معتبر همین تنظیمات را دریافت کنید؛ تغییر ذخیره‌نشده نیز لازم است.', 'warning'); return;
            }
            if (confirmed) { submitting = true; confirmed = false; updateActionState(); return; }
            event.preventDefault();
            const lines = confirmationLines(), list = byId('cny-dialog-impact');
            list.replaceChildren(...lines.map(text => { const li = document.createElement('li'); li.textContent = text; return li; }));
            if (typeof dialog.showModal === 'function') dialog.showModal();
            else if (window.confirm('تنظیمات فعال شود؟\n' + lines.join('\n'))) confirmActivation();
        });
        function confirmActivation() {
            if (dialog.open) dialog.close();
            synchronizeDraft(); expirePreview();
            if (!canActivate(approval, readSnapshot()) || busy || submitting) return;
            updateSchedule(); updateAutomation();
            if (!form.reportValidity()) return;
            confirmed = true; form.requestSubmit(); confirmed = false;
        }
        byId('cny-dialog-cancel').addEventListener('click', () => dialog.close());
        byId('cny-dialog-confirm').addEventListener('click', confirmActivation);
        updateSchedule(); updateAutomation(); updateActionState();
    }
    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', initialize, {once: true}); else initialize();
})();
