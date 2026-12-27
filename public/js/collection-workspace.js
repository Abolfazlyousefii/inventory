(() => {
    'use strict';
    const page = document.getElementById('cw');
    if (!page) return;

    const form = page.querySelector('#cw-form');
    const search = page.querySelector('#cw-search');
    const source = page.querySelector('#cw-source');
    const remaining = page.querySelector('#cw-remaining');
    const bulk = page.querySelector('#cw-bulk');
    const finish = page.querySelector('#cw-finish');
    const report = page.querySelector('#cw-report');
    const empty = page.querySelector('#cw-empty');
    const digits = '۰۱۲۳۴۵۶۷۸۹';
    const latin = value => String(value)
        .replace(/[۰-۹]/g, digit => digits.indexOf(digit))
        .replace(/[٠-٩]/g, digit => digit.charCodeAt(0) - 1632);
    const fa = value => String(value).replace(/[0-9]/g, digit => digits[digit]);
    const normalize = value => latin(value).toLowerCase().replace(/ي/g, 'ی').replace(/ك/g, 'ک').replace(/[\s‌\-]/g, '');
    const rows = [...page.querySelectorAll('tr[data-item-id]')].map(tr => ({
        tr,
        id: tr.dataset.itemId,
        expected: Number(tr.dataset.expected),
        text: normalize(tr.querySelector('.cw-item').textContent),
        input: tr.querySelector('[data-actual]'),
        button: tr.querySelector('[data-confirm]'),
        hint: tr.querySelector('[data-hint]'),
        state: 'pending'
    }));

    function filterRows() {
        const query = normalize(search.value);
        let visible = 0;
        let eligible = 0;
        for (const row of rows) {
            const hidden = (source?.value && row.tr.dataset.source !== source.value)
                || (remaining?.checked && row.state === 'confirmed')
                || !row.text.includes(query);
            if (row.tr.hidden !== hidden) row.tr.hidden = hidden;
            if (hidden) continue;
            visible++;
            if (row.state === 'pending') eligible++;
        }
        empty.hidden = visible > 0;
        empty.textContent = remaining?.checked && rows.length && rows.every(row => row.state === 'confirmed')
            ? 'همهٔ ردیف‌ها تأیید شد.' : 'ردیفی برای نمایش وجود ندارد.';
        if (bulk) {
            bulk.disabled = !eligible;
            bulk.querySelector('span').textContent = eligible
                ? 'تأیید ' + fa(eligible) + ' ردیف بدون تغییر' : 'تأیید ردیف‌های بدون تغییر';
        }
    }

    search.disabled = false;
    search.addEventListener('input', filterRows);
    if (source) {
        source.disabled = false;
        source.addEventListener('change', filterRows);
    }
    if (!form) return;

    const meter = page.querySelector('#cw-meter');
    const progress = page.querySelector('#cw-progress');
    const warning = page.querySelector('#cw-warning');
    const draftKey = form.dataset.draft;
    const version = form.elements.version.value;
    const readQuantity = row => {
        const value = latin(row.input.value).trim();
        if (!/^[0-9]+$/.test(value)) return null;
        const quantity = Number(value);
        return Number.isSafeInteger(quantity) && quantity <= row.expected ? quantity : null;
    };

    // Only resume this tab's counts for the exact document revision. Never store names or notes.
    let saved = {};
    try {
        const record = JSON.parse(sessionStorage.getItem(draftKey));
        if (record?.version === version && record.rows) saved = record.rows;
        else sessionStorage.removeItem(draftKey);
    } catch { /* Counting still works if browser storage is unavailable. */ }

    function saveDraft() {
        const changed = {};
        for (const row of rows) {
            if (row.state !== 'pending') changed[row.id] = [row.input.value, row.state === 'confirmed'];
        }
        try {
            sessionStorage.setItem(draftKey, JSON.stringify({version, rows: changed}));
        } catch { /* Storage is optional. */ }
    }

    function setRow(row, confirmed) {
        const qty = readQuantity(row);
        const exact = qty === row.expected;
        row.state = qty === null ? 'invalid' : !exact ? 'short' : confirmed ? 'confirmed' : 'pending';
        row.tr.dataset.state = row.state;
        row.input.setAttribute('aria-invalid', String(qty === null));
        row.button.hidden = !exact;
        row.button.disabled = !exact;
        row.button.setAttribute('aria-pressed', String(row.state === 'confirmed'));
        row.button.querySelector('span').textContent = row.state === 'confirmed' ? 'تأیید شد' : 'تأیید';
        row.hint.hidden = exact;
        row.hint.textContent = qty === null ? 'بین ۰ و ' + fa(row.expected) + ' وارد کنید'
            : exact ? '' : fa(row.expected - qty) + ' عدد کسری';
    }

    function refresh() {
        const confirmed = rows.filter(row => row.state === 'confirmed').length;
        const short = rows.filter(row => row.state === 'short').length;
        const invalid = rows.some(row => row.state === 'invalid');
        progress.textContent = fa(confirmed) + ' از ' + fa(rows.length) + ' ردیف تأیید شد';
        meter.value = confirmed;
        warning.hidden = !invalid && !short;
        warning.textContent = invalid ? 'تعداد واقعی را اصلاح کنید' : short ? fa(short) + ' ردیف کسری' : '';
        finish.disabled = !rows.length || confirmed !== rows.length;
        if (report) report.disabled = !rows.length || invalid;
        page.querySelector('.cw-dock').classList.toggle('cw-short', short > 0 && !invalid);
        filterRows();
        saveDraft();
    }

    for (const row of rows) {
        const previous = saved[row.id];
        row.input.disabled = false;
        row.input.value = fa(Array.isArray(previous) ? previous[0] : row.expected);
        setRow(row, previous?.[1] === true);
        row.input.addEventListener('focus', () => row.input.select());
        row.input.addEventListener('input', () => {
            const value = fa(latin(row.input.value));
            if (row.input.value !== value) {
                const cursor = row.input.selectionStart;
                row.input.value = value;
                row.input.setSelectionRange(cursor, cursor);
            }
            setRow(row, false);
            refresh();
        });
        row.button.addEventListener('click', () => {
            setRow(row, row.state !== 'confirmed');
            refresh();
        });
    }
    remaining.disabled = false;
    remaining.addEventListener('change', filterRows);
    function reveal(row) {
        search.value = '';
        if (source) source.value = '';
        remaining.checked = false;
        filterRows();
        row.input.focus({preventScroll: true});
        row.tr.scrollIntoView({block: 'center'});
    }
    warning.addEventListener('click', () => {
        const row = rows.find(row => row.state === 'invalid') || rows.find(row => row.state === 'short');
        if (row) reveal(row);
    });
    bulk.addEventListener('click', () => {
        for (const row of rows) {
            if (!row.tr.hidden && row.state === 'pending') setRow(row, true);
        }
        refresh();
    });
    // Return from a scanner or a numeric keyboard must never send an invoice.
    form.addEventListener('keydown', event => {
        if (event.key === 'Enter' && event.target instanceof HTMLInputElement) event.preventDefault();
    });
    form.addEventListener('submit', event => {
        const finalizing = event.submitter === finish;
        if (!finalizing && (!report || event.submitter !== report)) {
            event.preventDefault();
            return;
        }
        const quantities = {};
        for (const row of rows) {
            const qty = readQuantity(row);
            if (qty === null || (finalizing && (qty !== row.expected || row.state !== 'confirmed'))) {
                event.preventDefault();
                setRow(row, false);
                refresh();
                reveal(row);
                return;
            }
            quantities[row.id] = qty;
        }
        form.elements.quantities_json.value = JSON.stringify(quantities);
        // The queue clears this draft only after the server confirms completion.
    });
    window.addEventListener('pageshow', event => {
        if (event.persisted) window.location.reload();
    });
    refresh();
})();
