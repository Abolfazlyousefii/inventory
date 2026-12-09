// Convert visible labels only. Payment values, document URLs and data stay unchanged.
(() => {
    const root = document.querySelector('.as-document');
    if (!root) return;
    const walker = document.createTreeWalker(root, NodeFilter.SHOW_TEXT);
    for (let node = walker.nextNode(); node; node = walker.nextNode()) {
        if (node.parentElement?.closest('script,style,textarea,input,[data-keep-digits]')) continue;
        node.nodeValue = node.nodeValue.replace(/[0-9]/g, digit => '۰۱۲۳۴۵۶۷۸۹'[Number(digit)]);
    }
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
