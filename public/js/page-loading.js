(() => {
    'use strict';
    if (document.readyState !== 'loading') return;
    let indicator;
    let finished = false;
    const show = window.setTimeout(() => {
        if (finished) return;
        indicator = document.createElement('div');
        indicator.className = 'app-page-loading';
        indicator.setAttribute('role', 'status');
        indicator.setAttribute('aria-live', 'polite');
        indicator.innerHTML = '<div class="app-page-loading__card"><span class="app-page-loading__ring" aria-hidden="true"></span><strong>آریا</strong><span>در حال آماده‌سازی…</span></div>';
        document.documentElement.append(indicator);
    }, 250);
    const finish = () => {
        finished = true;
        window.clearTimeout(show);
        window.clearTimeout(fallback);
        indicator?.remove();
    };
    // Never leave an overlay behind if a resource or browser event stalls.
    const fallback = window.setTimeout(finish, 8000);
    document.addEventListener('DOMContentLoaded', finish, {once: true});
    window.addEventListener('pageshow', finish);
    window.addEventListener('pagehide', finish);
})();
