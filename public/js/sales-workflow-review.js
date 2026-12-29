(() => {
    'use strict';
    const form = document.getElementById('sw-review');
    const queue = document.querySelector('.sales-queue');
    if (!form && !queue) return;
    const one = (selector, root = form) => root.querySelector(selector);
    const all = (selector, root = form) => Array.from(root.querySelectorAll(selector));
    const input = name => form.elements.namedItem(name);
    const fa = text => String(text ?? '').replace(/[0-9٠-٩]/g, d => '۰۱۲۳۴۵۶۷۸۹'[d.charCodeAt(0) % 16]);
    const root = form || queue;
    root.addEventListener('click', event => {
        const open = event.target.closest('[data-history-open]');
        if (open) document.getElementById(open.dataset.historyOpen).showModal();
        event.target.closest('[data-history-close]')?.closest('dialog').close();
    });
    // Preserve caret and canonical form data while showing Persian digits as people type.
    root.addEventListener('input', event => {
        const field = event.target;
        if (event.isComposing || !field.matches('input[type=text],input[type=search],input:not([type]),textarea')) return;
        const localized = fa(field.value);
        if (localized === field.value) return;
        const {selectionStart, selectionEnd} = field;
        field.value = localized;
        field.setSelectionRange(selectionStart, selectionEnd);
    }, true);
    if (!form) {
        window.addEventListener('pageshow', event => {
            if (event.persisted) window.location.reload();
        });
        return;
    }
    const raw = value => window.RialInput.raw(value);
    // Grouping separators are valid for rials only. Never read a rate like
    // "3,5" as 35 percent or silently join two parts of a quantity.
    const digits = value => String(value ?? '').trim().replace(/[۰-۹]/g, d => '۰۱۲۳۴۵۶۷۸۹'.indexOf(d))
        .replace(/[٠-٩]/g, d => '٠١٢٣٤٥٦٧٨٩'.indexOf(d)).replace(/٫/g, '.');
    const formatter = new Intl.NumberFormat('fa-IR');
    const num = n => formatter.format(n);
    const amount = field => raw(field.value) || '0';
    const manager = form.dataset.stage === 'manager';
    const accept = one('#sw-accept');
    const printButtons = all('[data-print-preview]');
    const setPrintDisabled = disabled => {
        for (const button of printButtons) button.disabled = disabled;
    };
    const back = one('#sw-return');
    const cancel = one('#sw-cancel');
    const note = one('#sw-note');
    const until = Number(form.dataset.expires);
    const offset = Number(form.dataset.now) * 1000 - Date.now();
    let expired = false;
    let sending = false;
    let returning = false;
    let cancelling = false;
    let refresh = null;
    let ready = () => true;

    note.addEventListener('input', () => note.setCustomValidity(''));

    function countdown() {
        if (!until) return;
        const seconds = Math.max(0, Math.ceil((until * 1000 - Date.now() - offset) / 1000));
        const timer = one('#sw-countdown');
        timer.textContent = fa([Math.floor(seconds / 3600), Math.floor(seconds / 60) % 60, seconds % 60]
            .map(n => String(n).padStart(2, '0')).join(':'));
        timer.closest('.sw-deadline').classList.toggle('is-short', seconds < 3600);
        if (!seconds) {
            expired = true;
            back.disabled = true;
            cancel.disabled = true;
            if (accept) accept.disabled = true;
            setPrintDisabled(true);
            one('#sw-expired').hidden = false;
        }
    }

    // The form uses the ERP's grouped rial inputs. Serialize canonical values for
    // both the normal browser POST and the preview, including Persian digits.
    window.addEventListener('formdata', event => {
        if (event.target !== form) return;
        const data = event.formData;
        if (returning) {
            for (const key of [...data.keys()]) {
                if (!['_token', 'version', 'note'].includes(key)) data.delete(key);
            }
            if (cancelling) data.set('confirm_cancel', '1');
            return;
        }
        for (const field of all('[data-qty], [data-key], [data-rial], [name="payment[rate]"]')) {
            if (!field.name || !data.has(field.name)) continue;
            const value = field.hasAttribute('data-rial') ? raw(field.value) : digits(field.value);
            data.set(field.name, value || (field.hasAttribute('data-rial') ? '0' : ''));
        }
        if (data.has('follow_up_date')) data.set('follow_up_date', digits(data.get('follow_up_date')));
    });

    form.addEventListener('submit', event => {
        countdown();
        if (expired || sending) {
            event.preventDefault();
            return;
        }
        if (printButtons.includes(event.submitter)) {
            if (!ready()) event.preventDefault();
            return;
        }
        note.setCustomValidity(note.value.trim() ? '' : 'دلیل تصمیم را بنویسید.');
        if (!note.reportValidity()) {
            event.preventDefault();
            return;
        }
        if (event.submitter === cancel && !window.confirm('این پیش‌فاکتور لغو و تمام رزرو آن آزاد شود؟')) {
            event.preventDefault();
            return;
        }
        cancelling = event.submitter === cancel;
        returning = cancelling || event.submitter === back || form.hasAttribute('data-return-only');
        if (!returning && !ready()) {
            event.preventDefault();
            return;
        }
        sending = true;
        back.disabled = true;
        cancel.disabled = true;
        if (accept) accept.disabled = true;
    });

    window.addEventListener('pageshow', event => {
        if (!event.persisted) return;
        sending = returning = cancelling = false;
        countdown();
        if (!expired) {
            back.disabled = false;
            cancel.disabled = false;
            refresh?.();
        }
    });
    countdown();
    if (until && !expired) setInterval(countdown, 1000);

    if (!manager) {
        if (form.hasAttribute('data-return-only')) {
            if (location.hash === '#finance-decision') note.focus();
            return;
        }
        const received = one('[data-expected]');
        const inquiry = input('inquiry');
        const next = one('#sf-next');
        const match = one('#sw-to-match');
        const progress = one('#sf-progress');
        const defer = input('defer_receipts');
        const followUp = input('follow_up_date');
        const earlyDispatch = input('allow_early_dispatch');
        const cashRef = input('cash_reference');
        const priorCash = input('cash_receipt');
        const useCredit = one('#sf-use-credit');
        const creditAmount = input('customer_credit');
        const normalAction = accept.textContent;
        const receipts = all('[data-cheque-row]').map((row, i) => ({
            row, bank: one('[data-bank]', row), serial: one('[data-number]', row),
            registered: one('input[type=checkbox]', row), error: one('[data-cheque-error]', row),
            copyBank: one('[data-copy-bank]', row), summary: one('[data-summary-cheque="' + i + '"]'),
            skip: one('[data-defer-cheque]', row), flag: one('[data-defer-value]', row), entry: one('.sf-entry', row),
            value: BigInt(row.dataset.value),
        }));
        const due = BigInt(received?.dataset.expected || 0);
        let cashDue = due;
        // A cleared cheque reused on this order must not also fund the cash share.
        function creditLimit() {
            let available = BigInt(useCredit.closest('.sf-credit').dataset.available);
            for (const {row, skip} of receipts) {
                if (defer?.checked && skip?.getAttribute('aria-pressed') === 'true') continue;
                const cheque = one('[data-prior-receipt="cheque"]', row);
                available -= BigInt(cheque?.selectedOptions[0]?.dataset.creditReserved || 0);
            }
            return available <= 0n ? 0n : available < due ? available : due;
        }
        useCredit?.addEventListener('change', () => {
            if (useCredit.checked && !creditAmount.value) {
                creditAmount.value = num(creditLimit());
            }
        });
        function readCredit() {
            if (!useCredit) return {active:false, applied:0n, invalid:false};
            const limit = creditLimit();
            const active = useCredit.checked && !priorCash?.value;
            useCredit.disabled = !!priorCash?.value || (!active && !limit);
            useCredit.closest('.sf-credit').hidden = !!priorCash?.value;
            const fields = one('#sf-credit-fields');
            fields.hidden = fields.disabled = !active;
            if (priorCash) {
                priorCash.disabled = active;
                priorCash.closest('label').hidden = active;
            }
            one('#sf-credit-available').textContent = num(limit);
            const value = raw(creditAmount.value);
            const requested = /^\d{1,18}$/.test(value) ? BigInt(value) : 0n;
            const invalid = active && (!requested || requested > limit);
            const applied = active && !invalid ? requested : 0n;
            const error = one('#sf-credit-error');
            error.hidden = !invalid;
            error.textContent = !invalid ? '' : !limit
                ? 'با چک‌های انتخاب‌شده بستانکاری قابل استفاده نیست. تیک بستانکاری را بردارید.'
                : 'مبلغ بستانکاری باید بین ۱ و ' + num(limit) + ' ریال باشد.';
            creditAmount.setCustomValidity(error.textContent);
            creditAmount.setAttribute('aria-invalid', String(invalid));
            one('#sf-credit-due').textContent = invalid ? '—' : applied === due ? 'نیازی به دریافت نیست' : num(due - applied) + ' ریال';
            return {active, applied, invalid};
        }
        const count = receipts.length + Number(!!received);
        const comparisonKey = value => digits(value).replace(/ي/g, 'ی').replace(/ك/g, 'ک')
            .replace(/[\s\p{Cf}]+/gu, '').toLowerCase();
        const focusField = field => {
            field.focus({preventScroll: true});
            field.scrollIntoView({block: 'center'});
        };
        let missing;
        next?.addEventListener('click', () => { if (missing) focusField(missing); });
        // A referral opens the decision box. Only its explicit submit button sends anything.
        const goToDecision = () => focusField(note);
        one('[data-referral]')?.addEventListener('click', event => {
            event.preventDefault();
            goToDecision();
        });
        if (location.hash === '#finance-decision') {
            window.addEventListener('load', goToDecision, {once:true});
        }
        if (!count && form.hasAttribute('data-open-only')) {
            // The invoice itself is the debit. No cash receipt or cheque to reconcile.
            refresh = () => { accept.disabled = expired || sending; };
            refresh();
            return;
        }
        if (defer) {
            followUp.addEventListener('focus', () => {
                followUp.value = digits(followUp.value);
                try { window.jalaliDatepicker?.show(followUp); }
                finally { followUp.value = fa(followUp.value); followUp.select(); }
                // The bundled picker shows itself again at the end of its 300 ms transition.
                window.setTimeout(() => {
                    if (!defer.checked) window.jalaliDatepicker?.hide();
                }, 300);
            });
            followUp.addEventListener('jdp:change', () => {
                followUp.value = fa(followUp.value);
                refresh();
            });
            followUp.addEventListener('blur', () => refresh());
        }
        function validateFollowUp() {
            const date = digits(followUp.value);
            let message = '';
            try {
                if (!/^\d{4}\/\d{2}\/\d{2}$/.test(date)) message = 'تاریخ شمسی را مانند ۱۴۰۵/۰۹/۱۴ وارد کنید.';
                else if (window.FinanceDate.toGregorianDay(date) < window.FinanceDate.toGregorianDay(followUp.dataset.today))
                    message = 'تاریخ پیگیری باید امروز یا پس از آن باشد.';
            } catch {
                message = 'تاریخ شمسی معتبر نیست.';
            }
            followUp.setCustomValidity(message);
            const hint = one('#sf-date-error');
            hint.textContent = message;
            hint.hidden = !message || !date || (date.length < 10 && document.activeElement === followUp);
            followUp.setAttribute('aria-invalid', String(!hint.hidden));
            return !message;
        }
        receipts.forEach(({row, bank, serial, registered, copyBank, error, skip, entry}, i) => {
            skip?.addEventListener('click', () => {
                const skipping = skip.getAttribute('aria-pressed') !== 'true';
                if (skipping && all('input, select', entry).some(field => field.type === 'checkbox' ? field.checked : field.value.trim())
                    && !window.confirm('برای این چک اطلاعات وارد کرده‌اید. چک بدون ثبت بماند؟')) return;
                skip.setAttribute('aria-pressed', String(skipping));
                refresh();
            });
            copyBank?.addEventListener('click', () => {
                if (bank.value.trim()) return;
                bank.value = receipts[i - 1].bank.value.trim();
                bank.dispatchEvent(new Event('input', {bubbles:true}));
                serial.focus();
            });
            // A confirmation applies only to the details that the operator actually checked.
            row.addEventListener('input', event => {
                // Edits made after returning to normal mode supersede a previous skip decision.
                if (skip && !defer.checked) skip.setAttribute('aria-pressed', 'false');
                if (event.target === registered) return;
                registered.checked = false;
                error.textContent = '';
                error.hidden = true;
            });
        });
        refresh = () => {
            const partial = !!defer?.checked;
            const {active, applied, invalid} = readCredit();
            cashDue = due - applied;
            const entered = received ? raw(received.value) || (cashDue === 0n ? '0' : '') : '';
            const validCash = /^\d{1,18}$/.test(entered);
            const cashMatched = !!received && !invalid && validCash && BigInt(entered) === cashDue;
            const cashPaid = validCash && BigInt(entered) <= cashDue ? BigInt(entered) : 0n;
            let matched = cashMatched ? 1 : 0;
            let balance = partial ? cashDue - cashPaid : cashMatched ? 0n : cashDue;
            missing = null;
            const need = (field, label) => {
                if (missing) return;
                missing = field;
                next.textContent = label;
            };
            if (defer) {
                const options = one('#sf-defer-options');
                if (!partial && !options.hidden) window.jalaliDatepicker?.hide();
                options.hidden = options.disabled = !partial;
                if (!partial) earlyDispatch.checked = false;
                one('#sf-dispatch-hint').textContent = earlyDispatch.checked
                    ? 'ارسال مجاز است و مانده برای پیگیری مالی باقی می‌ماند.' : 'تا تکمیل دریافت‌ها، فقط جمع‌آوری مجاز است.';
                one('#sf-match-label').textContent = partial ? 'ماندهٔ فاکتور' : 'ماندهٔ تطبیق';
                accept.textContent = partial ? 'تأیید با دریافت ناقص' : normalAction;
            }
            if (inquiry && !inquiry.checked) need(inquiry, 'بررسی استعلام مشتری');
            if (received) {
                const hint = one('#sf-cash-hint');
                const prior = !!priorCash?.value;
                const allowLess = partial && !prior;
                if (invalid) need(creditAmount, 'اصلاح مبلغ بستانکاری');
                received.required = !allowLess && cashDue > 0n;
                if (useCredit) {
                    // Keep actual cash and its reference intact when a credit choice changes.
                    const covered = active && cashDue === 0n;
                    received.closest('.sw-fields').hidden = covered && cashMatched && !cashRef.value.trim();
                    one('label[for="sf-cash"]').textContent = active ? 'دریافت جدید (ریال)' : 'مبلغ دریافتی (ریال)';
                    one('#sw-received').disabled = invalid || covered;
                    one('#sw-received').textContent = active ? 'دریافت مانده' : 'دریافت کامل';
                    one('#sf-credit-summary').hidden = !active;
                    one('#sf-credit-applied').textContent = invalid ? '—' : num(applied);
                    one('#sf-cash-new').textContent = invalid || (entered && (!validCash || BigInt(entered) > cashDue)) ? '—' : num(cashPaid);
                }
                if (defer) one('#sf-cash-empty').hidden = !allowLess;
                const different = !invalid && entered && !cashMatched && (!allowLess || !validCash || BigInt(entered) > cashDue);
                hint.hidden = !different;
                if (different) {
                    const delta = validCash ? BigInt(entered) - cashDue : 0n;
                    hint.textContent = validCash
                        ? num(delta < 0n ? -delta : delta) + ' ریال ' + (delta < 0n ? 'کمتر' : 'بیشتر') + (active ? ' از نقدی موردنیاز' : ' از مبلغ مصوب')
                        : 'مبلغ نقدی را به ریال و با عدد صحیح وارد کنید.';
                }
                received.setCustomValidity(different ? hint.textContent : '');
                received.setAttribute('aria-invalid', String(!!different));
                received.closest('[data-cash-row]').classList.toggle('is-matched', cashMatched);
                if (different || (!allowLess && !cashMatched)) need(received, 'تطبیق وجه نقد');
                const orphanReference = (allowLess || !cashDue) && !cashPaid && !different && cashRef.value.trim();
                cashRef.setCustomValidity(!orphanReference ? '' : cashDue ? 'برای شناسهٔ رسید، مبلغ دریافتی را وارد کنید.'
                    : 'سهم نقدی از بستانکاری تأمین می‌شود. شناسهٔ رسید جدید را پاک کنید.');
                if (orphanReference) {
                    hint.hidden = false;
                    hint.textContent = cashRef.validationMessage;
                    need(cashDue ? received : cashRef, cashDue ? 'تکمیل مبلغ رسید' : 'حذف شناسهٔ رسید');
                }
            }
            const seen = new Map();
            receipts.forEach(({row, bank, serial, registered, error, copyBank, summary, value, skip, flag, entry}, i) => {
                if (skip) {
                    const skipped = partial && skip.getAttribute('aria-pressed') === 'true';
                    skip.hidden = !partial;
                    skip.textContent = skipped ? 'دریافت نشده · بازگشت به ثبت چک' : 'چک را نگرفته‌ام';
                    // Disabled fieldsets keep the operator's draft locally, and omit it from validation and POST.
                    flag.disabled = !skipped;
                    entry.disabled = entry.hidden = skipped;
                    row.classList.toggle('is-deferred', skipped);
                    if (skipped) {
                        row.classList.remove('is-matched');
                        summary?.classList.remove('is-matched');
                        balance += value;
                        return;
                    }
                }
                const name = comparisonKey(bank.value), number = comparisonKey(serial.value);
                const identity = JSON.stringify([name, number]);
                const filled = name && number;
                const duplicate = filled && seen.has(identity);
                if (copyBank) copyBank.hidden = !!name || receipts[i - 1].entry.disabled || !comparisonKey(receipts[i - 1].bank.value);
                if (duplicate) {
                    error.textContent = 'بانک و شماره با چک ' + num(seen.get(identity)) + ' یکسان است.';
                    error.hidden = false;
                    error.dataset.duplicate = '1';
                    registered.checked = false;
                } else if (error.dataset.duplicate) {
                    delete error.dataset.duplicate;
                    error.textContent = '';
                    error.hidden = true;
                }
                if (filled && !duplicate) seen.set(identity, i + 1);
                serial.setCustomValidity(error.hidden ? '' : error.textContent);
                serial.setAttribute('aria-invalid', String(!error.hidden));
                const complete = !!filled && error.hidden && registered.checked;
                row.classList.toggle('is-matched', complete);
                summary?.classList.toggle('is-matched', complete);
                if (complete) matched++;
                else {
                    balance += value;
                    need(!name ? bank : !number || !error.hidden ? serial : registered, 'تکمیل چک ' + num(i + 1));
                }
            });
            const done = matched === count && !missing;
            if (defer) defer.disabled = !partial && (matched === count || expired || sending);
            if (partial) {
                if (!balance) need(defer, 'دریافت‌ها کامل است؛ تأیید عادی را انتخاب کنید.');
                if (!validateFollowUp()) need(followUp, 'تاریخ پیگیری را ثبت کنید');
                if (!note.value.trim()) need(note, 'علت دریافت ناقص را بنویسید');
            }
            progress.value = matched;
            one('#sw-receipt-count').textContent = num(matched) + ' از ' + num(count) + ' مورد';
            match.closest('.sw-matching').classList.toggle('is-matched', done);
            match.closest('.sw-matching').classList.toggle('is-deferred', partial && balance > 0n);
            match.textContent = balance || partial ? num(balance) + ' ریال' : done ? 'تکمیل شد'
                : inquiry && !inquiry.checked ? 'منتظر تأیید استعلام' : 'نیاز به اصلاح';
            next.hidden = !missing || expired;
            accept.disabled = expired || sending || (partial ? !!missing : !done);
            if (useCredit) form.dispatchEvent(new CustomEvent('sw:credit-applied', {detail: applied}));
        };
        ready = () => { refresh(); return !accept.disabled; };
        form.addEventListener('input', refresh);
        form.addEventListener('change', refresh);
        if (received) {
            one('#sw-received').addEventListener('click', () => {
                received.value = String(cashDue);
                received.dispatchEvent(new Event('input', {bubbles: true}));
                received.focus();
            });
        }
        refresh();
        return;
    }

    const initial = JSON.parse(one('#sw-initial').textContent);
    const checks = one('#sw-cheques');
    const addButton = one('#sw-add');
    const mixedPanel = one('#sw-mixed');
    const splitBar = one('#sw-split-bar');
    const cash = input('payment[cash]');
    const autoCash = one('#sw-auto-cash');
    const rate = input('payment[rate]');
    const errorBox = one('#sw-preview-error');
    const retry = one('#sw-retry');
    const lines = all('[data-item]');
    const openFlag = input('payment[open_account]');
    const openHint = one('#sw-open-hint');
    const creditPanel = one('#sw-credit-summary');
    const hasOpenFee = () => open && creditPanel?.dataset.hasRate === '1';
    const showCredit = () => creditPanel && (open || (mixed && checks.childElementCount && creditPanel.dataset.checks === '1'));
    const savedModes = {
        open: {cash: '0', rate: '0', auto: false, rows: []},
        mixed: {cash: '0', rate: '', auto: false, rows: []},
    };
    const initialMode = initial.open ? 'open' : initial.checks.length ? 'mixed' : 'cash';
    if (initialMode !== 'cash') {
        savedModes[initialMode] = {cash: initial.cash, rate: initial.rate || '0', auto: autoCash.checked, rows: []};
    }
    let mode;
    let otherCash = initial.cash;
    let mixed = false;
    let open = false;
    let timer;
    let pending;
    let approvedInput = null;

    rate.value = fa(rate.value);
    window.jalaliDatepicker?.updateOptions({persianDigits:true, showCloseBtn:true, autoReadOnlyInput:false});

    const checkInput = (row, key) => one('[data-key="' + key + '"]', row);
    function numberChecks() {
        const parts = all('.sw-cheque', checks);
        parts.forEach((row, i) => {
            const title = 'چک ' + num(i + 1);
            one('h4', row).textContent = num(i + 1);
            one('h4', row).setAttribute('aria-label', title);
            one('[data-delete]', row).setAttribute('aria-label', 'حذف ' + title);
            for (const field of all('[data-key]', row)) {
                field.name = 'payment[cheques][' + i + '][' + field.dataset.key + ']';
            }
        });
        addButton.disabled = parts.length >= 40;
    }
    function nextDue() {
        const previous = checks.lastElementChild;
        if (!previous) return initial.firstDue;
        try {
            const lastDay = window.FinanceDate.dayDifference(initial.baseDate, checkInput(previous, 'due_date').value);
            return window.FinanceDate.jalaliAfterDays(initial.baseDate, lastDay + 30);
        } catch {
            // A missing or out-of-range date must be chosen by the manager.
            return '';
        }
    }
    function appendCheck(values = {}) {
        if (checks.childElementCount >= 40) return;
        const row = one('#sw-cheque-template').content.firstElementChild.cloneNode(true);
        const date = checkInput(row, 'due_date');
        date.value = fa(values.due_date ?? nextDue());
        date.addEventListener('jdp:change', () => {
            date.value = fa(date.value);
            refresh();
        });
        // The shared picker only reads ASCII. Feed it the value synchronously,
        // then restore the Persian representation before the browser paints.
        date.addEventListener('focus', () => {
            date.value = digits(date.value);
            try {
                window.jalaliDatepicker?.show(date);
            } finally {
                date.value = fa(date.value);
                date.select();
            }
        });
        date.addEventListener('blur', () => { date.value = fa(date.value); });
        checkInput(row, 'amount').value = raw(values.amount) === '0' ? '' : (values.amount ?? '');
        checkInput(row, 'weight').value = fa(values.weight ?? 1);
        checks.append(row);
    }
    function setMode(next) {
        if (next === mode || (next === 'open' && !openFlag)) return;
        // Keep each draft separate. Switching to open credit must never copy the
        // normal sale's automatic cheques or its monthly rate into the order.
        if (mixed) {
            savedModes[mode] = {cash: autoCash.checked ? otherCash : cash.value, rate: rate.value,
                auto: autoCash.checked, rows: Array.from(checks.children)};
            checks.replaceChildren();
        }
        mode = next;
        mixed = mode !== 'cash';
        open = mode === 'open';
        form.classList.toggle('sw-open', open);
        if (openFlag) {
            openFlag.disabled = !open;
            if (openHint) openHint.hidden = !open;
        }
        autoCash.checked = mode === 'mixed' && savedModes.mixed.auto;
        autoCash.disabled = mode !== 'mixed';
        one('.sw-auto-toggle').hidden = open;
        one('.sw-weight-help').hidden = open;
        one('#sw-rate-field span').textContent = open ? 'نرخ ماهانهٔ چک (درصد)' : 'نرخ ماهانه (درصد)';
        one('label[for="sw-cash"]').textContent = open ? 'نقدی اختیاری (ریال)' : 'نقدی (ریال)';
        if (mixed) {
            const draft = savedModes[mode];
            cash.value = otherCash = draft.cash;
            window.RialInput.enhance(cash);
            rate.value = fa(draft.rate);
            checks.replaceChildren(...draft.rows);
        }
        mixedPanel.hidden = !mixed;
        for (const button of all('[data-mode]')) button.setAttribute('aria-pressed', String(button.dataset.mode === mode));
        if (mode === 'mixed' && !checks.childElementCount) appendCheck();
        numberChecks();
        refresh();
    }
    function showError(text, canRetry = false) {
        one('span', errorBox).textContent = fa(text);
        errorBox.hidden = !text;
        retry.hidden = !canRetry;
        if (text) {
            one('#sw-total').textContent = canRetry ? 'محاسبه انجام نشد' : 'نیاز به اصلاح';
            all('[data-quote]').forEach(label => label.textContent = '—');
        }
    }

    function addShare(total, kind) {
        if (Number(total) > 0) {
            const segment = document.createElement('span');
            segment.className = kind;
            segment.style.flexGrow = String(Number(total));
            splitBar.append(segment);
        }
    }
    function chequeRow(check, index) {
        const row = document.createElement('div');
        row.className = index % 2 ? 'sw-cheque-even' : 'sw-cheque-odd';
        addShare(check.amount, row.className);
        const title = document.createElement('span');
        const date = document.createElement('bdi');
        date.dir = 'ltr';
        date.textContent = fa(check.due_date);
        title.append('چک ' + num(index + 1) + ' · ', date);
        const value = document.createElement('bdi');
        value.textContent = num(check.amount);
        row.append(title, value);
        return row;
    }
    // Keep the policy version from the loaded form. The server alone determines
    // exposure and fees, including the other members of a shared limit.
    function renderCredit(quote) {
        if (!creditPanel) return;
        const credit = quote?.credit;
        creditPanel.hidden = !showCredit();
        if (creditPanel.hidden) return;
        one('.sw-limit-terms', creditPanel).hidden = !open;
        for (const field of all('[data-credit]', creditPanel)) {
            const key = field.dataset.credit;
            if (credit) {
                field.textContent = num(key === 'fee' ? quote.plan.open_fee ?? 0 : credit[key]);
            } else if (['fee', 'projected', 'excess'].includes(key)) {
                field.textContent = '—';
            }
        }
    }
    function display(quote) {
        const plan = quote.plan;
        renderCredit(quote);
        const split = one('#sw-breakdown');
        one('#sw-subtotal').textContent = num(quote.subtotal);
        one('#sw-discount').textContent = num(quote.discount);
        one('#sw-before').textContent = num(quote.subtotal);
        one('#sw-net').textContent = num(quote.net);
        one('#sw-total').textContent = num(plan.total) + ' ریال';
        one('#sw-extra').hidden = !plan.cheques.length && !plan.open_fee;
        one('#sw-extra bdi').textContent = num(plan.increase);
        one('#sw-effective').textContent = num(quote.summary.increase_percent) + '٪';
        const count = plan.cheques.length;
        one('#sw-total-title').textContent = open ? 'حساب‌باز' : count ? (plan.cash ? 'نقد و چک' : 'تمام چکی') : 'نقدی';
        if (openFlag) {
            one('.sw-open-share').hidden = one('.sw-open-balance').hidden = !open;
            if (open) {
                one('#sw-open-total').textContent = num(plan.open_amount);
                const after = BigInt(initial.balance) + BigInt(plan.open_amount);
                one('#sw-open-balance').textContent = after === 0n ? 'تسویه'
                    : num(after < 0n ? -after : after) + (after > 0n ? ' بدهکار' : ' بستانکار');
            }
        }
        one('.sw-cash-share').hidden = open && !plan.cash;
        one('#sw-cash-total').textContent = num(plan.cash);
        one('#sw-cheque-count').textContent = num(count) + ' فقره';
        one('#sw-cheques-total').textContent = num(quote.summary.cheque_total);
        one('.sw-cheques-share').hidden = split.hidden = !count;
        one('#sw-agreement').hidden = false;
        if (mixed && autoCash.checked) cash.value = window.RialInput.format(String(plan.cash), 'amount', 'fa');
        const profit = quote.profit;
        const gross = one('#sw-gross');
        gross.textContent = profit.missing ? 'نامشخص' : num(profit.gross);
        gross.classList.toggle('sw-risk', profit.gross < 0);
        one('#sw-profit-detail').hidden = !!profit.missing;
        one('#sw-missing').hidden = !profit.missing;
        one('#sw-missing').textContent = profit.missing ? 'قیمت خرید معتبر برای ' + num(profit.missing) + ' ردیف موجود نیست.' : '';
        one('#sw-cost').textContent = profit.missing ? '—' : num(profit.cost);
        one('#sw-with-fee').textContent = profit.missing ? '—' : num(profit.with_fee);
        split.replaceChildren();
        splitBar.replaceChildren();
        if (count || open) addShare(plan.cash, 'sw-cash-share');
        plan.cheques.forEach((check, i) => {
            split.append(chequeRow(check, i));
            const result = one('[data-quote]', checks.children[i]);
            result.textContent = num(check.amount);
            const term = document.createElement('small');
            term.textContent = num(check.day) + ' روز';
            result.append(term);
        });
        if (open) addShare(plan.open_amount, 'sw-open-share');
    }

    const discountField = input('discount');
    const percentField = one('#sw-percent');
    let percentage = false;
    let lastSubtotal = 0;
    for (const button of all('[data-discount]')) {
        button.addEventListener('click', () => {
            const next = button.dataset.discount === 'percent';
            if (next === percentage) return;
            percentage = next;
            for (const option of all('[data-discount]')) option.setAttribute('aria-pressed', String(option === button));
            // Preserve a previously entered rial amount on switching units. Until a rate
            // is actually typed the equivalent rounded rate must not alter that amount.
            percentField.value = '';
            const equivalent = lastSubtotal ? Number(amount(discountField)) * 100 / lastSubtotal : 0;
            percentField.placeholder = equivalent > 0 ? 'حدود ' + num(equivalent) + '٪' : '۰';
            percentField.disabled = percentField.hidden = !percentage;
            discountField.hidden = percentage;
            const target = percentage ? percentField : discountField;
            one('#sw-discount-label').htmlFor = target.id;
            target.focus();
            target.select();
            refresh();
        });
    }
    percentField.addEventListener('input', () => {
        if (percentField.value === '') discountField.value = '۰';
    });
    function calculate() {
        let subtotal = 0;
        let pieces = 0;
        let issue = '';
        for (const row of lines) {
            const field = one('[data-qty]', row);
            const quantity = Number(digits(field.value));
            const available = row.dataset.available === '' ? null : Number(row.dataset.available);
            const quota = row.dataset.quota === '' ? null : Number(row.dataset.quota);
            const original = Number(row.dataset.original);
            const hint = one('[data-hint]', row);
            const valid = /^[1-9]\d{0,8}$/.test(digits(field.value));
            const overStock = valid && available !== null && quantity > available;
            const overQuota = valid && quota !== null && quantity > quota;
            const message = !valid ? 'تعداد باید عدد صحیح و مثبت باشد.' : overStock ? 'تعداد از موجودی بیشتر است.' : '';
            field.setCustomValidity(message);
            if (message) issue ||= message;
            one('[data-step="-1"]', row).disabled = valid && quantity <= 1;
            one('[data-step="1"]', row).disabled = valid && available !== null && quantity >= available;
            hint.classList.toggle('sw-risk', Boolean(message || overQuota));
            hint.textContent = message || [overQuota ? 'بیش از سهمیه' : '', quantity !== original ? 'قبلی ' + num(original) : ''].filter(Boolean).join(' · ');
            const lineTotal = valid ? quantity * Number(row.dataset.price) : 0;
            one('[data-row-total]', row).textContent = valid ? num(lineTotal) : '—';
            subtotal += lineTotal;
            pieces += valid ? quantity : 0;
        }
        one('#sw-pieces').textContent = num(pieces) + ' عدد';
        lastSubtotal = subtotal;
        const percent = digits(percentField.value);
        if (percentage && percent) {
            if (!/^\d{1,2}(?:\.\d{1,2})?$/.test(percent)) {
                issue ||= 'درصد تخفیف باید کمتر از صد و حداکثر دو رقم اعشار باشد.';
            } else if (Number.isSafeInteger(subtotal)) {
                const basisPoints = BigInt(Math.round(Number(percent) * 100));
                const rials = (BigInt(subtotal) * basisPoints + 5000n) / 10000n;
                discountField.value = window.RialInput.format(String(rials), 'amount', 'fa');
            }
        }
        const discount = Number(amount(discountField));
        const net = subtotal - discount;
        one('#sw-before').textContent = num(subtotal);
        one('#sw-subtotal').textContent = num(subtotal);
        one('#sw-discount').textContent = Number.isFinite(discount) ? num(discount) : '—';
        one('#sw-net').textContent = Number.isSafeInteger(net) && net > 0 ? num(net) : '—';
        // The server derives automatic cash only from the current quote. Never
        // post the result of a previous preview as a manual payment.
        cash.disabled = mixed && autoCash.checked;
        cash.placeholder = cash.disabled ? 'از روی مبلغ چک‌ها' : '۰';
        if (cash.disabled) cash.value = '';
        if (!mixed) {
            cash.value = String(net);
            window.RialInput.enhance(cash);
            rate.value = '0';
        }
        if (!Number.isSafeInteger(net) || net <= 0 || discount < 0 || discount >= subtotal) issue ||= 'تخفیف کل باید از جمع کالاها کمتر باشد.';
        const hasCheques = mixed && checks.childElementCount > 0;
        one('.sw-check-grid').hidden = !hasCheques;
        one('#sw-rate-field').hidden = rate.disabled = open && !hasCheques;
        const showFormat = hasOpenFee() || (hasCheques && (!open || Number(digits(rate.value)) > 0));
        one('.sw-format').hidden = one('.sw-format').disabled = !showFormat;
        if (hasCheques) {
            if (!digits(rate.value)) issue ||= 'نرخ ماهانه را وارد کنید. برای فروش بدون افزایش، صفر بنویسید.';
            else if (!/^\d{1,3}(?:\.\d{1,4})?$/.test(digits(rate.value)) || Number(digits(rate.value)) > 100) {
                issue ||= 'نرخ ماهانه باید بین صفر و صد باشد. برای اعشار از ممیز استفاده کنید.';
            }
            for (const row of checks.children) {
                const cheque = checkInput(row, 'amount');
                const fixed = Number(amount(cheque)) > 0;
                cheque.placeholder = open || autoCash.checked ? 'مبلغ چک' : 'خودکار';
                if (open && !fixed) issue ||= 'مبلغ چک را مشخص کنید یا چک نامشخص را حذف کنید.';
                const weight = checkInput(row, 'weight');
                weight.disabled = weight.hidden = fixed || autoCash.checked || open;
                one('.sw-fixed-weight', row).hidden = !weight.disabled;
                if (autoCash.checked && !fixed) issue ||= 'برای محاسبهٔ خودکار نقدی، مبلغ همهٔ چک‌ها را وارد کنید.';
                one('[data-quote]', row).textContent = '…';
                if (!checkInput(row, 'due_date').value.trim()) issue ||= 'سررسید همهٔ چک‌ها را مشخص کنید.';
            }
        }
        for (const field of all('[data-rial]')) {
            if (!field.disabled && !/^\d{1,15}$/.test(amount(field))) issue ||= 'مبلغ را به ریال و با حداکثر ۱۵ رقم صحیح وارد کنید.';
        }
        return issue;
    }

    const previewData = () => {
        const data = new FormData(form);
        data.delete('note');
        return new URLSearchParams(data).toString();
    };

    // The server's existing payment calculator is the only source of cheque
    // values. Cancel stale quotations immediately when a user edits the terms.
    refresh = () => {
        clearTimeout(timer);
        pending?.abort();
        approvedInput = null;
        accept.disabled = true;
        setPrintDisabled(true);
        if (expired || sending) return;
        for (const id of ['#sw-gross', '#sw-cost', '#sw-with-fee']) one(id).textContent = '—';
        one('#sw-missing').hidden = true;
        one('#sw-agreement').hidden = true;
        one('#sw-effective').textContent = '';
        one('#sw-breakdown').replaceChildren();
        splitBar.replaceChildren();
        renderCredit(null);
        one('#sw-extra').hidden = !mixed || (open && !checks.childElementCount && !hasOpenFee());
        one('#sw-extra bdi').textContent = '—';
        one('#sw-total-title').textContent = open ? 'حساب‌باز' : mixed ? 'نقد و چک' : 'نقدی';
        one('#sw-total').textContent = 'در حال محاسبه…';
        const issue = calculate();
        showError(issue);
        if (issue) return;
        const payload = previewData();
        const controller = new AbortController();
        pending = controller;
        timer = setTimeout(async () => {
            try {
                const response = await fetch(form.dataset.preview, {
                    method:'POST', credentials:'same-origin', signal:controller.signal,
                    headers:{'Accept':'application/json', 'Content-Type':'application/x-www-form-urlencoded;charset=UTF-8', 'X-Requested-With':'XMLHttpRequest'},
                    body:payload,
                });
                const result = await response.json().catch(() => null);
                if (controller.signal.aborted || expired || sending) return;
                if (!response.ok || !result?.plan) {
                    const error = result?.errors && Object.values(result.errors).flat()[0];
                    const fallback = response.status === 419 || response.redirected ? 'نشست شما پایان یافته است. صفحه را تازه‌سازی کنید.' : 'محاسبه انجام نشد. دوباره تلاش کنید.';
                    showError(error || (response.status < 500 && result?.message) || fallback, response.status !== 422);
                    return;
                }
                if (payload !== previewData()) return refresh();
                if ((showCredit() || result.credit) && result.credit?.fingerprint !== input('credit_version')?.value) {
                    showError('شرایط اعتبار تغییر کرده است. صفحه را تازه کنید.');
                    return;
                }
                display(result);
                approvedInput = payload;
                accept.disabled = false;
                setPrintDisabled(false);
            } catch (error) {
                if (!controller.signal.aborted) showError('ارتباط با سامانه برقرار نشد. محاسبه را دوباره انجام دهید.', true);
            }
        }, 260);
    };
    ready = () => {
        if (approvedInput && approvedInput === previewData()) return true;
        refresh();
        return false;
    };

    form.addEventListener('input', event => {
        if (event.target === autoCash) {
            if (autoCash.checked) otherCash = cash.value;
            else {
                cash.value = otherCash;
                window.RialInput.enhance(cash);
            }
        }
        if (event.target !== note) refresh();
    });
    for (const button of all('[data-mode]')) button.addEventListener('click', () => setMode(button.dataset.mode));
    retry.addEventListener('click', refresh);
    addButton.addEventListener('click', () => {
        appendCheck();
        numberChecks();
        refresh();
        checks.lastElementChild.scrollIntoView({block:'nearest'});
    });
    checks.addEventListener('click', event => {
        const remove = event.target.closest('[data-delete]');
        if (!remove) return;
        remove.closest('.sw-cheque').remove();
        if (!checks.childElementCount && !open) setMode('cash');
        else {
            if (!checks.childElementCount) rate.value = '۰';
            numberChecks();
            refresh();
        }
        addButton.focus();
    });
    form.addEventListener('click', event => {
        const button = event.target.closest('[data-step]');
        if (!button) return;
        const field = one('[data-qty]', button.closest('[data-item]'));
        const quantity = Number(digits(field.value));
        field.value = fa(Number.isSafeInteger(quantity) ? Math.max(1, quantity + Number(button.dataset.step)) : 1);
        refresh();
    });
    initial.checks.forEach(appendCheck);
    if (initialMode !== 'cash') savedModes[initialMode].rows = Array.from(checks.children);
    setMode(initialMode);
})();
