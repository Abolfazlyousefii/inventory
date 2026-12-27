(() => {
    'use strict';
    const root = document.getElementById('rc-register');
    if (!root) return;
    const search = root.querySelector('#rc-search');
    const toggle = root.querySelector('#rc-toggle');
    const more = root.querySelector('#rc-more');
    toggle.onclick = () => {
        more.hidden = !more.hidden;
        toggle.setAttribute('aria-expanded', String(!more.hidden));
    };
    search.elements.sort.onchange = () => search.requestSubmit();
    search.addEventListener('formdata', e => {
        for (const [key, value] of [...e.formData]) {
            if (!value || (key === 'sort' && value === 'received')) e.formData.delete(key);
        }
        if (e.formData.get('due') !== 'upcoming' && (e.formData.get('due_from') || e.formData.get('due_to'))) e.formData.delete('due');
    });

    const dialog = root.querySelector('#rc-detail');
    const content = root.querySelector('#rc-content');
    const saved = root.querySelector('#rc-saved');
    const flash = sessionStorage.getItem('rc-flash');
    if (flash) {
        saved.textContent = flash;
        saved.hidden = false;
        sessionStorage.removeItem('rc-flash');
    }
    const digits = text => text.replace(/[۰-۹٠-٩]/g, digit => digit.charCodeAt(0) & 15);
    const money = field => {
        const value = digits(field.value.trim());
        if (!value) return 0n;
        if (!/^(?:\d+|\d{1,3}(?:[,،٬\s]\d{3})+)$/.test(value)) return null;
        return BigInt(value.replace(/[,،٬\s]/g, ''));
    };
    const format = value => value.toLocaleString('fa-IR');

    function initResolution(form) {
        const {kind, cash_amount: cash, confirmed} = form.elements;
        const split = form.querySelector('.rc-split');
        const face = BigInt(split.dataset.face);
        const rows = split.querySelector('[data-rc-cheques]');
        const add = split.querySelector('[data-rc-add]');
        const summary = split.querySelector('[data-rc-remainder]');
        const hint = split.querySelector('[data-rc-split-hint]');
        const reference = form.querySelector('[data-rc-cash-reference]');
        const amount = row => row.querySelector('[data-field=amount]');
        const show = (part, visible) => {
            part.hidden = !visible;
            part.querySelectorAll('input,select').forEach(field => field.disabled = !visible);
        };
        const renumber = () => {
            [...rows.children].forEach((row, i) => {
                const title = 'چک ' + format(i + 1);
                row.setAttribute('aria-label', title);
                row.querySelector('[data-rc-title]').textContent = title;
                row.querySelectorAll('[data-field]').forEach(field => {
                    field.name = 'replacements[' + i + '][' + field.dataset.field + ']';
                });
                const remove = row.querySelector('[data-rc-remove]');
                remove.hidden = rows.childElementCount === 1;
                remove.setAttribute('aria-label', 'حذف ' + title);
            });
            add.hidden = rows.childElementCount >= 20;
        };
        function appendCheque() {
            if (rows.childElementCount >= 20) return;
            rows.append(split.querySelector('template').content.cloneNode(true));
            renumber();
            return rows.lastElementChild;
        }
        function refresh() {
            confirmed.checked = false;
            form.querySelector('[role=alert]').hidden = true;
            const active = kind.value === 'split';
            const paid = active ? money(cash) : 0n;
            reference.classList.toggle('rc-wide', !active);
            show(reference, kind.value === 'cash' || (active && paid > 0n));
            cash.closest('label').classList.toggle('rc-wide', reference.hidden);
            if (!active) return;

            const cheques = [...rows.children];
            const fields = cheques.map(amount);
            cash.setCustomValidity(paid === null ? 'مبلغ نقدی را به ریال وارد کنید.' :
                paid >= face ? 'برای پرداخت کامل، تسویه نقدی را انتخاب کنید.' : '');
            let remainder = face - (paid ?? 0n);
            let invalid = paid === null;
            for (const field of fields) {
                const value = money(field);
                field.setCustomValidity(value === null || (value === 0n && field.value) ? 'مبلغ مثبت به ریال وارد کنید.' : '');
                if (value === null) invalid = true;
                else remainder -= value;
            }
            const single = cheques.length === 1 && paid === 0n;
            const mismatch = remainder !== 0n;
            const output = invalid ? 'مبلغ نامعتبر' : remainder < 0n ? 'اضافه ' + format(-remainder) + ' ریال' :
                remainder > 0n ? 'مانده ' + format(remainder) + ' ریال' : 'مبلغ کامل شد';
            if (summary.textContent !== output) summary.textContent = output;
            summary.classList.toggle('is-over', invalid || remainder < 0n);
            summary.classList.toggle('is-balanced', !invalid && !mismatch && !single);
            hint.textContent = single ? 'چک دوم یا مبلغ نقدی را وارد کنید.' : 'پرداخت مجدد ثبت نکنید. سهم فاکتورها ثابت می‌ماند.';
            const last = fields[fields.length - 1];
            if (last.validity.valid && (single || mismatch)) {
                last.setCustomValidity(single ? hint.textContent : 'جمع نقدی و چک‌ها باید برابر مبلغ چک برگشتی باشد.');
            }
            cheques.forEach(row => {
                const fill = row.querySelector('[data-rc-fill]');
                const remainingHere = remainder + (money(amount(row)) ?? 0n);
                fill.hidden = invalid || !mismatch || remainingHere <= 0n || single;
                fill.dataset.amount = String(remainingHere);
            });
        }
        function sync() {
            if (kind.value === 'split' && !rows.childElementCount) appendCheque();
            form.querySelectorAll('[data-rc-kind]').forEach(part => show(part, part.dataset.rcKind === kind.value));
            refresh();
        }
        split.addEventListener('click', event => {
            const button = event.target.closest('button');
            if (!button || form.getAttribute('aria-busy') === 'true') return;
            const row = button.closest('.rc-split-row');
            if (button === add) {
                appendCheque()?.querySelector('input').focus();
            } else if (button.hasAttribute('data-rc-remove') && rows.childElementCount > 1) {
                row.remove();
                renumber();
            } else if (button.hasAttribute('data-rc-fill')) {
                amount(row).value = format(BigInt(button.dataset.amount));
                amount(row).focus();
            } else return;
            refresh();
        });
        kind.addEventListener('change', () => {
            sync();
            if (kind.value === 'split') form.closest('details').scrollIntoView({block:'start'});
        });
        form.addEventListener('input', event => {
            if (event.target !== confirmed && event.target !== kind) refresh();
        });
        form.addEventListener('focusout', ({target}) => {
            if (target.matches('[data-rc-money]') && target.value && money(target) !== null) {
                target.value = format(money(target));
            }
        });
        form.addEventListener('formdata', ({formData}) => {
            if (kind.value !== 'split') return;
            for (const field of form.querySelectorAll('[data-rc-money]')) {
                const value = money(field);
                if (value !== null) formData.set(field.name, String(value));
            }
        });
        sync();
    }

    let pending;
    async function openDetail(button) {
        pending?.abort();
        const active = pending = new AbortController();
        content.textContent = 'در حال دریافت مشخصات چک…';
        button.focus({preventScroll: true});
        if (!dialog.open) dialog.showModal();
        try {
            const response = await fetch(button.dataset.rcDetail, {
                signal: active.signal, cache: 'no-store', headers: {'X-Requested-With':'XMLHttpRequest'}
            });
            if (!response.ok || response.redirected) throw Error();
            const fragment = document.createElement('template');
            fragment.innerHTML = await response.text();
            if (active.signal.aborted) return;
            if (!fragment.content.querySelector('[data-rc-record]')) throw Error();
            content.replaceChildren(fragment.content);
            content.scrollTop = 0;
            const resolution = content.querySelector('#rc-resolution-form');
            if (resolution) initResolution(resolution);
            const form = content.querySelector('#rc-state-form');
            if (form) {
                const state = form.elements.collection_state;
                const reason = form.elements.reason;
                form.addEventListener('input', e => {
                    if (e.target.name !== 'confirmed') form.elements.confirmed.checked = false;
                });
                state.addEventListener('change', () => {
                    const before = form.dataset.before;
                    reason.required = state.value === 'bounced' || ['cleared','bounced'].includes(before)
                        || (before === 'deposited' && state.value === 'in_hand') || state.value === before;
                    reason.minLength = reason.required ? 3 : 0;
                    form.querySelector('[data-rc-reason]').textContent = reason.required ? 'الزامی' : 'اختیاری';
                });
            }
        } catch (e) {
            if (!active.signal.aborted) content.textContent = 'نمایش چک انجام نشد. صفحه را تازه کنید و دوباره تلاش کنید.';
        }
    }
    root.querySelectorAll('[data-rc-row]').forEach(row => row.addEventListener('click', e => {
        if (e.target.closest('a') || window.getSelection()?.toString()) return;
        openDetail(row.querySelector('[data-rc-detail]'));
    }));
    const busy = () => !!dialog.querySelector('[aria-busy="true"]');
    dialog.addEventListener('click', e => {
        const related = e.target.closest('[data-rc-detail]');
        if (!busy() && related) openDetail(related);
        if (!busy() && (e.target.closest('[data-rc-close]') || e.target === dialog)) dialog.close();
    });
    dialog.addEventListener('cancel', e => { if (busy()) e.preventDefault(); });
    dialog.addEventListener('close', () => {pending?.abort();content.replaceChildren();});
    content.addEventListener('toggle', e => {
        if (e.target.matches('details[open]')) {
            for (const other of content.querySelectorAll('details[open]')) if (other !== e.target) other.open = false;
            requestAnimationFrame(() => e.target.scrollIntoView({block:'nearest'}));
        }
    }, true);
    content.addEventListener('submit', async e => {
        e.preventDefault();
        if (busy()) return;
        const form = e.target;
        const feedback = form.querySelector('[role=alert]');
        const submit = form.querySelector('[type=submit]');
        feedback.hidden = true;
        form.setAttribute('aria-busy','true');
        submit.disabled = true;
        try {
            const data = new FormData(form);
            if (data.has('scan') && !data.get('scan').name) data.delete('scan');
            const response = await fetch(form.action, {
                method:'POST', body:data, headers:{'Accept':'application/json','X-Requested-With':'XMLHttpRequest'}
            });
            const json = await response.json();
            if (!response.ok || response.redirected) {
                feedback.textContent = response.status === 422
                    ? Object.values(json.errors || {}).flat().join(' ') || json.message
                    : 'ثبت انجام نشد. دسترسی و اعتبار صفحه را بررسی کنید.';
                feedback.hidden = false;
                return;
            }
            sessionStorage.setItem('rc-flash', json.message);
            location.reload();
        } catch {
            feedback.textContent = 'پاسخ ثبت دریافت نشد. پیش از تلاش دوباره وضعیت چک را از فهرست بررسی کنید.';
            feedback.hidden = false;
        } finally {
            form.removeAttribute('aria-busy');
            submit.disabled = false;
        }
    });
})();
