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
    showFilters(!!document.querySelector('.sr-error,.sr-empty'));
    more.addEventListener('click', () => showFilters(form.hidden));
    form.addEventListener('invalid', () => showFilters(true), true);
    const invoices = document.getElementById('sr-invoices');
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
    window.jalaliDatepicker?.startWatch({selector: '#sr-filters .sr-date', persianDigits: true, time: false, hideAfterChange: true, zIndex: 3000});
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
    form.querySelectorAll('[data-from]').forEach(a => a.addEventListener('click', e => {
        if(e.ctrlKey || e.metaKey || e.shiftKey || e.altKey) return;
        e.preventDefault();
        form.elements.date_from.value = a.dataset.from;
        form.elements.date_to.value = a.dataset.to;
        form.requestSubmit();
    }));
    document.getElementById('sr-sort')?.addEventListener('change', () => {
        form.action = form.action.split('#')[0]+'#sr-invoices';
        form.requestSubmit();
    });
})();
