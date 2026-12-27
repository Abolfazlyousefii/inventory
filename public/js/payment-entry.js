(() => {
    const format = new Intl.NumberFormat('fa-IR');
    const rial = value => format.format(value) + ' ریال';
    const raw = value => window.RialInput.raw(value);
    const parse = value => {
        const digits = raw(value);
        return digits === '' ? 0n : /^\d+$/.test(digits) ? BigInt(digits) : null;
    };

    // Both the statement and the credit redistribution form use the same preview.
    // Each invoice is ordered by its document date and ID by the view.
    function setupDistribution(form) {
        const panel = form.querySelector('[data-distribution]');
        if (!panel) return () => true;
        const toggle = form.querySelector('[data-payment-split]');
        const invoice = form.querySelector('[data-payment-invoice]');
        const amount = form.elements.amount;
        const search = panel.querySelector('[data-share-search]');
        const error = panel.querySelector('[data-share-error]');
        const confirm = panel.querySelector('[name="confirm_credit"]');
        const rows = [...panel.querySelectorAll('[data-share-row]')].map(element => {
            const input = element.querySelector('[data-share]');
            return {
                element, input, id: element.dataset.invoiceId,
                number: raw(element.dataset.number).toLowerCase(),
                remaining: BigInt(element.dataset.remaining),
                after: element.querySelector('[data-after]'),
                manual: input.value,
            };
        });

        function filterRows() {
            if (!search) return;
            const term = raw(search.value).toLowerCase();
            let visible = 0, hiddenShares = 0;
            for (const row of rows) {
                row.element.hidden = !row.number.includes(term);
                if (!row.element.hidden) visible++;
                else if (row.input.name) hiddenShares++;
            }
            panel.querySelector('[data-no-matches]').hidden = visible !== 0;
            const notice = panel.querySelector('[data-hidden-shares]');
            notice.hidden = hiddenShares === 0;
            notice.textContent = hiddenShares ? format.format(hiddenShares) + ' فاکتور خارج از نتیجهٔ جست‌وجو هم سهم دارند.' : '';
        }

        function preview() {
            if (panel.disabled) return true;
            const automatic = form.elements.allocation_mode.value === 'oldest';
            const total = parse(amount.value);
            let available = total ?? 0n, assigned = 0n, count = 0, issue = '';
            for (const row of rows) {
                const {input, remaining, element} = row;
                if (automatic) {
                    const share = remaining < available ? remaining : available;
                    input.value = share ? format.format(share) : '';
                    available -= share;
                }
                const share = parse(input.value);
                const invalid = share === null || share > remaining;
                if (invalid && !issue) issue = 'سهم فاکتور ' + element.querySelector('bdi').textContent + ' باید عددی بین صفر و ' + rial(remaining) + ' باشد.';
                input.classList.toggle('is-invalid', invalid);
                input.setAttribute('aria-invalid', String(invalid));
                if (share && !invalid) {
                    input.name = 'allocations[' + row.id + ']';
                    assigned += share;
                    count++;
                } else {
                    input.removeAttribute('name');
                }
                row.after.textContent = invalid ? '—' : format.format(remaining - share);
                element.classList.toggle('has-share', !!input.name);
            }
            const difference = (total ?? 0n) - assigned;
            if (total === null) issue = 'مبلغ دریافت را به ریال و بدون اعشار وارد کنید.';
            else if (!issue && difference < 0n) issue = 'جمع سهم‌ها از مبلغ دریافت بیشتر است.';
            error.textContent = issue;
            error.hidden = !issue;
            panel.querySelector('[data-share-count]').textContent = 'جمع سهم ' + format.format(count) + ' فاکتور';
            panel.querySelector('[data-share-total]').textContent = rial(assigned);
            panel.querySelector('[data-remainder-label]').textContent = difference < 0n ? 'بیشتر از مبلغ دریافت' : 'مبلغ تخصیص‌نیافته';
            const remainder = panel.querySelector('[data-remainder]');
            remainder.textContent = rial(difference < 0n ? -difference : difference);
            remainder.classList.toggle('text-danger', difference < 0n);
            const mustConfirm = !issue && difference > 0n;
            panel.querySelector('[data-credit-prompt]').hidden = !mustConfirm;
            panel.querySelector('[data-credit-amount]').textContent = mustConfirm ? rial(difference) : '';
            confirm.disabled = !mustConfirm;
            confirm.required = mustConfirm;
            filterRows();
            return !issue && (!mustConfirm || confirm.checked);
        }

        function selectMode() {
            const split = !toggle || toggle.checked;
            form.querySelectorAll('[data-payment-single]').forEach(block => { block.hidden = split; });
            form.querySelectorAll('[data-payment-multiple]').forEach(block => { block.hidden = !split; });
            if (invoice) invoice.disabled = split;
            panel.hidden = panel.disabled = !split;
            confirm.checked = false;
            if (!split) return;
            const automatic = form.elements.allocation_mode.value === 'oldest';
            for (const row of rows) {
                row.input.readOnly = automatic;
                if (!automatic) row.input.value = row.manual;
                else row.input.setCustomValidity('');
            }
            if (search) search.value = '';
            preview();
        }

        search?.addEventListener('input', filterRows);
        search?.addEventListener('keydown', event => {
            if (event.key === 'Enter') event.preventDefault();
        });
        // A filtered-out field can still fail native validation. Reveal it before focus.
        panel.addEventListener('invalid', event => {
            if (search?.value && event.target.matches('[data-share]')) {
                search.value = '';
                filterRows();
            }
        }, true);
        toggle?.addEventListener('change', selectMode);
        panel.querySelectorAll('[name="allocation_mode"]').forEach(radio => radio.addEventListener('change', selectMode));
        form.addEventListener('input', event => {
            if (event.target !== amount && !event.target.matches('[data-share]')) return;
            if (event.target !== amount) rows.find(row => row.input === event.target).manual = event.target.value;
            confirm.checked = false;
            preview();
        });
        selectMode();
        return () => {
            if (preview()) return true;
            if (search) { search.value = ''; filterRows(); }
            const bad = panel.querySelector('[aria-invalid="true"]');
            (bad || (error.hidden ? confirm : error)).scrollIntoView({block: 'center'});
            bad?.focus();
            return false;
        };
    }

    function setupChequeCredit(form) {
        const prompt = form.querySelector('[data-cheque-credit]');
        if (!prompt) return () => true;
        const {method, amount, confirmed_cheque_credit: confirm} = form.elements;
        const invoice = form.querySelector('[data-payment-invoice]');
        const split = form.querySelector('[data-payment-split]');
        const reviewNote = form.querySelector('[data-review-note]');
        const preview = () => {
            const remaining = invoice ? invoice.selectedOptions[0]?.dataset.remaining : prompt.dataset.remaining;
            const review = !split?.checked && invoice?.selectedOptions[0]?.hasAttribute('data-review-target');
            if (reviewNote) {
                reviewNote.hidden = !review;
                form.querySelector('[data-excess-note]').hidden = !!review;
                amount.setCustomValidity(review && parse(amount.value) > BigInt(remaining) ? 'مبلغ از مابه‌التفاوت بیشتر است.' : '');
            }
            const singleCheque = !review && method.value === 'cheque' && !split?.checked && remaining != null;
            const extra = singleCheque ? (parse(amount.value) ?? 0n) - BigInt(remaining) : 0n;
            const needsApproval = extra > 0n;
            if (!needsApproval || confirm.value !== String(extra)) confirm.checked = false;
            confirm.value = needsApproval ? String(extra) : '';
            confirm.required = needsApproval;
            prompt.hidden = confirm.disabled = !needsApproval;
            prompt.querySelector('[data-cheque-excess]').textContent = needsApproval ? rial(extra) : '';
            return !needsApproval || confirm.checked;
        };
        for (const field of [invoice, method, split]) {
            field?.addEventListener('change', () => {
                confirm.checked = false;
                if (form.elements.confirm_credit) form.elements.confirm_credit.checked = false;
                preview();
            });
        }
        amount.addEventListener('input', preview);
        preview();
        return () => preview() || confirm.reportValidity();
    }

    const init = () => document.querySelectorAll('[data-payment-modal]').forEach(modal => {
        if (modal.dataset.paymentReady) return;
        modal.dataset.paymentReady = 'true';
        const form = modal.querySelector('[data-payment-entry]');
        const method = form.querySelector('[data-payment-method]');
        const date = form.elements.payment_date;
        if (date) date.value = date.value.replace(/\d/g, digit => '۰۱۲۳۴۵۶۷۸۹'[digit]);
        const toggle = () => {
            const cheque = method.value === 'cheque';
            for (const [selector, show] of [['[data-payment-cheque]', cheque], ['[data-payment-cash]', !cheque]]) {
                form.querySelectorAll(selector).forEach(block => {
                    block.classList.toggle('d-none', !show);
                    block.querySelectorAll('input,select').forEach(input => { input.disabled = !show; });
                });
            }
            form.querySelector('[name="payment_date"]').required = !cheque;
            ['due_date', 'received_date', 'cheque_number'].forEach(name => { form.elements[name].required = cheque; });
        };
        if (method) {
            method.addEventListener('change', toggle); toggle();
        }
        const invoice = form.querySelector('[data-payment-invoice]');
        if (invoice) {
            const update = () => {
                const remaining = invoice.selectedOptions[0]?.dataset.remaining;
                form.querySelector('[data-payment-remaining]').textContent = remaining == null ? 'ابتدا فاکتور را انتخاب کنید' : rial(BigInt(remaining));
            };
            invoice.addEventListener('change', update); update();
        }
        const canSubmit = setupDistribution(form);
        const creditConfirmed = setupChequeCredit(form);
        form.addEventListener('submit', event => {
            if (!canSubmit() || !creditConfirmed()) {
                event.preventDefault();
                return;
            }
            const button = event.submitter || form.querySelector('[type="submit"]');
            if (button) { button.disabled = true; button.textContent = 'در حال ثبت…'; }
        });
        if (modal.hasAttribute('data-payment-reopen') && window.bootstrap) bootstrap.Modal.getOrCreateInstance(modal).show();
    });
    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', init); else init();
})();
