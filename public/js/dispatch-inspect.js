(() => {
    'use strict';
    const page = document.getElementById('dispatch-inspect');
    if (!page) return;

    const get = id => document.getElementById('dispatch-' + id);
    const digits = text => String(text).replace(/[۰-۹]/g, d => '۰۱۲۳۴۵۶۷۸۹'.indexOf(d))
        .replace(/[٠-٩]/g, d => '٠١٢٣٤٥٦٧٨٩'.indexOf(d));
    const fa = text => digits(text).replace(/[0-9]/g, d => '۰۱۲۳۴۵۶۷۸۹'[d]);
    const money = n => BigInt(n).toLocaleString('fa-IR') + ' ریال';
    const forms = [...page.querySelectorAll('form')];
    const reason = get('reason');
    const form = get('form');
    const requiredMessages = {
        shipping_method_id: 'روش ارسال را انتخاب کنید.',
        shipping_cost: 'مبلغ کرایه را وارد یا «بدون کرایه» را انتخاب کنید.',
        packages: 'تعداد بسته را وارد کنید.',
        address: 'نشانی تحویل را وارد کنید.',
        address_confirmed: 'پس از بررسی گیرنده و نشانی، تیک تأیید را بزنید.',
        reason: 'علت ارجاع را بنویسید.',
    };
    let submitting = false;
    for (const target of forms) {
        target.addEventListener('invalid', event => {
            const input = event.target;
            if (input.validity.valueMissing && requiredMessages[input.name]) {
                input.setCustomValidity(requiredMessages[input.name]);
            } else if (input === reason && input.validity.tooShort) {
                input.setCustomValidity('دلیل ارجاع را در دست‌کم ۳ نویسه بنویسید.');
            }
        }, true);
        target.addEventListener('keydown', event => {
            if (event.key === 'Enter' && event.target instanceof HTMLInputElement) event.preventDefault();
        });
        target.addEventListener('submit', event => {
            if (submitting || !event.submitter || event.submitter.form !== target) {
                event.preventDefault();
                return;
            }
            if (target === form && !get('destination').hidden && !get('address').value.trim()) {
                event.preventDefault();
                get('address').setCustomValidity('نشانی تحویل را وارد کنید.');
                get('address').reportValidity();
                return;
            }
            if (target !== form && reason.value.trim().length < 3) {
                event.preventDefault();
                reason.setCustomValidity('دلیل ارجاع را در دست‌کم ۳ نویسه بنویسید.');
                reason.reportValidity();
                return;
            }
            submitting = true;
            target.setAttribute('aria-busy', 'true');
        });
    }
    reason?.addEventListener('input', () => reason.setCustomValidity(''));
    window.addEventListener('pageshow', () => {
        submitting = false;
        forms.forEach(target => target.removeAttribute('aria-busy'));
    });
    if (!form) return;

    const method = get('method');
    const cost = get('cost');
    const address = get('address');
    const confirmed = get('confirm');
    const packages = get('packages');
    const tracking = get('tracking');
    const zero = get('zero');
    const suggestion = get('method-price');
    const effect = get('effect');
    const total = get('total');
    const base = total ? BigInt(total.dataset.base) : 0n;
    const type = () => method.selectedOptions[0]?.dataset.type;
    const raw = () => window.RialInput.raw(cost.value);
    const suggested = () => {
        if (!type()) return '';
        if (type() === 'pickup') return '0';
        const price = method.selectedOptions[0].dataset.price;
        return /^[1-9]\d*$/.test(price) ? price : '';
    };
    let manual = cost.value !== '' && raw() !== suggested();

    function summary(methodChanged = false) {
        const mode = type();
        const value = raw();
        const valid = mode && /^\d{1,15}$/.test(value);
        get('recorded').textContent = valid ? money(value) : '—';
        const charge = mode === 'collect' && valid ? BigInt(value) : 0n;
        const blocked = charge > 0n && effect.dataset.collectWarning;
        get('submit').disabled = method.options.length < 2 || Boolean(blocked);
        if (total) total.textContent = money(blocked ? base : base + charge);
        effect.dataset.mode = charge > 0n ? 'charge' : mode ? 'record' : '';
        if (!mode) effect.textContent = 'ابتدا روش ارسال را انتخاب کنید.';
        else if (blocked) effect.textContent = blocked;
        else if (charge > 0n) effect.textContent = money(charge) + ' پس‌کرایه به مبلغ فاکتور و بدهی مشتری اضافه می‌شود.';
        else if (mode === 'collect') effect.textContent = valid
            ? 'بدون کرایه. بدهی مشتری تغییر نمی‌کند.'
            : 'مبلغ پس‌کرایه را وارد کنید. این مبلغ به بدهی مشتری اضافه می‌شود.';
        else effect.textContent = 'کرایه با شرکت است و فقط در سوابق ارسال ثبت می‌شود. بدهی مشتری تغییر نمی‌کند.';
        const price = suggested();
        get('change').hidden = !(methodChanged && manual && mode && price !== value);
        suggestion.textContent = price ? 'اعمال نرخ روش، ' + money(price) : 'ورود کرایه جدید';
    }

    function setPrice(value) {
        cost.value = value;
        cost.setCustomValidity('');
        window.RialInput.enhance(cost);
        summary();
    }
    function onMethod() {
        const pickup = type() === 'pickup';
        method.setCustomValidity('');
        get('destination').hidden = pickup;
        address.disabled = confirmed.disabled = pickup;
        address.required = confirmed.required = !pickup;
        if (pickup) confirmed.checked = false;
        cost.disabled = zero.disabled = !type();
        if (!manual) setPrice(suggested());
        else summary(true);
    }
    method.addEventListener('change', onMethod);
    cost.addEventListener('input', () => {
        if (cost.validationMessage === requiredMessages.shipping_cost) cost.setCustomValidity('');
        manual = raw() !== '';
        summary();
    });
    zero.addEventListener('click', () => {
        manual = true;
        setPrice('0');
    });
    suggestion.addEventListener('click', () => {
        manual = false;
        setPrice(suggested());
        cost.focus();
    });
    address.addEventListener('input', () => {
        address.setCustomValidity('');
        confirmed.checked = false;
        for (const hint of [get('source'), get('location')]) {
            if (hint) hint.hidden = address.value !== address.defaultValue;
        }
    });
    confirmed.addEventListener('change', () => confirmed.setCustomValidity(''));
    function updateNumber(input) {
        const value = fa(input.value);
        if (input.value !== value) {
            const start = input.selectionStart, end = input.selectionEnd;
            input.value = value;
            input.setSelectionRange(start, end);
        }
    }
    function checkPackages() {
        updateNumber(packages);
        packages.setCustomValidity(!packages.value || /^[1-9]\d{0,3}$/.test(digits(packages.value))
            ? '' : 'تعداد بسته باید عددی بین ۱ و ۹٬۹۹۹ باشد.');
    }
    packages.addEventListener('input', checkPackages);
    tracking.addEventListener('input', () => updateNumber(tracking));
    form.addEventListener('formdata', event => {
        event.formData.set('packages', digits(packages.value));
        event.formData.set('tracking_code', digits(tracking.value));
    });
    checkPackages();
    onMethod();
    window.addEventListener('pageshow', event => { if (event.persisted) summary(); });
})();
