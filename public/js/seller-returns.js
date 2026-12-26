(() => {
    'use strict';
    const form = document.getElementById('sr-filters');
    if (!form) return;
    const more = document.getElementById('sr-more');
    const showFilters = show => {
        form.hidden = !show;
        more.setAttribute('aria-expanded', String(show));
    };
    more.hidden = false;
    showFilters(!!document.querySelector('.sr-error:not([hidden]),.sr-empty'));
    more.addEventListener('click', () => showFilters(form.hidden));
    form.addEventListener('invalid', () => showFilters(true), true);
    const invoices = document.getElementById('sr-invoices');
    // Leave the return lines visible if JavaScript is unavailable.
    for (const button of invoices?.querySelectorAll('.sr-expand') ?? []) {
        const lines = document.getElementById(button.getAttribute('aria-controls'));
        lines.hidden = true;
        button.hidden = false;
        button.addEventListener('click', () => {
            lines.hidden = !lines.hidden;
            button.setAttribute('aria-expanded', String(!lines.hidden));
        });
    }
    const revealInvoices = () => {
        if (invoices && location.hash === '#sr-invoices') {
            invoices.open = true;
            invoices.scrollIntoView({block:'start'});
        }
    };
    // Wait until the comparison has its final height before positioning the invoice header.
    if (document.readyState === 'complete') revealInvoices();
    else document.addEventListener('DOMContentLoaded', revealInvoices, {once:true});
    window.addEventListener('hashchange', revealInvoices);
    invoices?.addEventListener('toggle', () => {
        if (!invoices.open && location.hash === '#sr-invoices') {
            history.replaceState(history.state, '', location.pathname + location.search);
        }
    });
    // The app shell already watches data-jdp fields. The picker parses ASCII dates only.
    const from = form.elements.date_from;
    const to = form.elements.date_to;
    const dateError = document.getElementById('sr-date-error');
    const presets = [...form.querySelectorAll('[data-from]')];
    const canonical = value => value.trim()
        .replace(/[۰-۹٠-٩]/g, digit => String(digit.charCodeAt(0) & 15))
        .replace(/-/g, '/')
        .replace(/^(\d{4})\/(\d{1,2})\/(\d{1,2})$/, (_, year, month, day) =>
            [year, month.padStart(2, '0'), day.padStart(2, '0')].join('/'));
    const syncRange = () => {
        dateError.hidden = true;
        from.removeAttribute('aria-invalid');
        to.removeAttribute('aria-invalid');
        for (const link of presets) {
            if (link.dataset.from === canonical(from.value) && link.dataset.to === canonical(to.value)) {
                link.setAttribute('aria-current', 'true');
            } else link.removeAttribute('aria-current');
        }
    };
    for (const field of [from, to]) {
        field.addEventListener('focus', () => { field.value = canonical(field.value); });
        field.addEventListener('input', syncRange);
        field.addEventListener('jdp:change', syncRange);
    }
    document.addEventListener('DOMContentLoaded', () => {
        window.jalaliDatepicker?.updateOptions({persianDigits:true, zIndex:3000});
    }, {once:true});
    form.addEventListener('submit', event => {
        window.jalaliDatepicker?.hide();
        syncRange();
        const reject = (field, message) => {
            event.preventDefault();
            showFilters(true);
            dateError.textContent = message;
            dateError.hidden = false;
            field.setAttribute('aria-invalid', 'true');
            field.focus();
        };
        for (const field of [from, to]) {
            field.value = canonical(field.value);
            if (!/^\d{4}\/(0[1-9]|1[0-2])\/(0[1-9]|[12]\d|3[01])$/.test(field.value)
                || (field.value.slice(5, 7) > '06' && field.value.endsWith('/31'))) {
                return reject(field, 'تاریخ شمسی را مانند ۱۴۰۵/۰۹/۰۱ وارد کنید.');
            }
        }
        if (from.value > to.value) reject(to, 'تاریخ پایان نمی‌تواند قبل از تاریخ شروع باشد.');
    });
    const sellers = document.getElementById('sr-sellers');
    const label = document.getElementById('sr-selection');
    const search = document.getElementById('sr-find');
    const options = [...sellers.querySelectorAll('input[type="checkbox"]')];
    const normalize = s => s.replace(/[يى]/g,'ی').replace(/ك/g,'ک').replace(/[\s\u200c]/g,'').toLowerCase();
    const update = () => {
        const picked = options.filter(o => o.checked);
        label.textContent = picked.length > 1 ? picked.length.toLocaleString('fa-IR')+' فروشنده' :
            picked[0]?.parentElement.textContent.trim() || 'همهٔ فروشندگان';
    };
    sellers.addEventListener('change', update);
    search.addEventListener('input', () => {
        for (const o of options) o.parentElement.hidden = !normalize(o.parentElement.textContent).includes(normalize(search.value));
    });
    search.addEventListener('keydown', e => { if (e.key === 'Enter') e.preventDefault(); });
    document.getElementById('sr-clear').addEventListener('click', () => {
        options.forEach(o => o.checked = false);
        update();
    });
    const close = () => {
        sellers.open = false;
        sellers.querySelector('summary').focus();
    };
    document.getElementById('sr-done').addEventListener('click', close);
    sellers.addEventListener('keydown', e => { if(e.key === 'Escape') close(); });
    document.addEventListener('click', e => { if (!sellers.contains(e.target)) sellers.open = false; });
    presets.forEach(a => a.addEventListener('click', e => {
        if(e.ctrlKey || e.metaKey || e.shiftKey || e.altKey) return;
        e.preventDefault();
        from.value = a.dataset.from;
        to.value = a.dataset.to;
        form.requestSubmit();
    }));
    document.getElementById('sr-sort')?.addEventListener('change', () => {
        form.action = form.action.split('#')[0]+'#sr-invoices';
        form.requestSubmit();
    });
})();
