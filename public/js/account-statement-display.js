// Convert visible labels only. Payment values, document URLs and data stay unchanged.
(() => {
    const formatDigits = root => {
        const walker = document.createTreeWalker(root, NodeFilter.SHOW_TEXT);
        for (let node = walker.nextNode(); node; node = walker.nextNode()) {
            if (node.parentElement?.closest('script,style,textarea,input,[data-keep-digits]')) continue;
            node.nodeValue = node.nodeValue.replace(/[0-9]/g, digit => '۰۱۲۳۴۵۶۷۸۹'[Number(digit)]);
        }
    };
    const root = document.querySelector('.as-document');
    if (!root) return;
    formatDigits(root);

    const details = root.querySelector('#statement-adjustments');
    const placeholder = details?.querySelector('[data-adjustments-placeholder]');
    if (!placeholder) return;
    const link = placeholder.querySelector('a');
    const status = placeholder.querySelector('[role="status"]');
    let loading = false;
    const loadHistory = async () => {
        if (!details.open || loading) return;
        loading = true;
        status.textContent = 'در حال دریافت سوابق…';
        link.hidden = true;
        try {
            const response = await fetch(link.href, {
                headers: {Accept: 'application/json', 'X-Statement-Section': 'adjustments'},
                cache: 'no-store', redirect: 'error',
            });
            if (!response.ok) throw new Error();
            const data = await response.json();
            if (!Number.isSafeInteger(data.count) || typeof data.html !== 'string') throw new Error();
            details.querySelector('[data-adjustments-count]').textContent = data.count + ' مورد';
            placeholder.innerHTML = data.html;
            formatDigits(details);
            details.removeEventListener('toggle', loadHistory);
        } catch {
            loading = false;
            status.textContent = 'دریافت سوابق انجام نشد. ';
            link.hidden = false;
        }
    };
    details.addEventListener('toggle', loadHistory);
    loadHistory();
})();

// The report links always represent the server-applied range, not draft inputs.
(() => {
    const toolbar = document.querySelector('[data-statement-toolbar]');
    if (!toolbar) return;
    const toggle = toolbar.querySelector('#statement-range-toggle');
    const panel = toolbar.querySelector('#statement-range-panel');
    const setOpen = (open, restoreFocus = false) => {
        panel.hidden = !open;
        toggle.setAttribute('aria-expanded', String(open));
        if (!open) {
            window.jalaliDatepicker?.hide();
            if (restoreFocus) toggle.focus();
        }
    };
    toggle.addEventListener('click', () => setOpen(panel.hidden, !panel.hidden));
    document.addEventListener('pointerdown', event => {
        if (panel.hidden || panel.contains(event.target) || toggle.contains(event.target) || event.target.closest('jdp-container')) return;
        setOpen(false, panel.contains(document.activeElement));
    });
    document.addEventListener('keydown', event => {
        if (event.key !== 'Escape' || panel.hidden) return;
        event.preventDefault();
        setOpen(false, true);
    });
    if (!panel.hidden) {
        (panel.querySelector('[aria-invalid="true"]') || panel.querySelector('input'))?.focus();
    }
})();
