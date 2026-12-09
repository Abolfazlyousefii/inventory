(() => {
    'use strict';
    if (window.ariyaPageLoadingInstalled) return;
    window.ariyaPageLoadingInstalled = true;
    const scriptUrl = document.currentScript?.src;
    const logoUrl = new URL('../logo.png', scriptUrl || document.baseURI).href;
    let indicator, fallback, pending;
    const finish = () => {
        window.clearTimeout(fallback);
        window.clearTimeout(pending);
        indicator?.remove();
        indicator = null;
        pending = null;
    };
    const show = () => {
        if (!indicator) {
            indicator = document.createElement('div');
            indicator.className = 'app-page-loading';
            indicator.setAttribute('role', 'status');
            indicator.setAttribute('aria-live', 'polite');
            indicator.innerHTML = '<div class="app-page-loading__card"><span class="app-page-loading__brand"><span class="app-page-loading__ring" aria-hidden="true"></span><img class="app-page-loading__logo" alt="آریا"></span><span>در حال آماده‌سازی…</span></div>';
            indicator.querySelector('img').src = logoUrl;
            document.documentElement.append(indicator);
        }
        window.clearTimeout(fallback);
        fallback = window.setTimeout(finish, 8000);
    };
    const schedule = () => {
        if (pending || indicator) return;
        pending = window.setTimeout(() => { pending = null; show(); }, 650);
    };
    const isPageUrl = value => {
        const url = new URL(value, document.baseURI);
        return url.origin === location.origin && /^https?:$/.test(url.protocol)
            && !(url.pathname === location.pathname && url.search === location.search && url.hash)
            && !/\.(?:pdf|csv|xlsx?|zip|png|jpe?g|webp)$/i.test(url.pathname)
            && !/\/(?:export|download)(?:\/|$)/i.test(url.pathname);
    };
    document.addEventListener('click', event => {
        const link = event.target.closest('a[href]');
        if (!link || event.button !== 0 || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey
            || link.getAttribute('href').startsWith('#') || link.hasAttribute('download') || (link.target && link.target !== '_self')
            || !isPageUrl(link.href)) return;
        // Let delegated AJAX handlers cancel the normal navigation first.
        window.setTimeout(() => { if (!event.defaultPrevented) schedule(); }, 0);
    });
    document.addEventListener('submit', event => {
        const form = event.target;
        if (!form.hasAttribute('data-page-loading')) return;
        const target = event.submitter?.formTarget || form.target;
        if (target && target !== '_self') return;
        const format = event.submitter?.name === 'format' ? event.submitter.value : new FormData(form).get('format');
        if (['csv','print','pdf','xlsx'].includes(format) || !isPageUrl(form.action)) return;
        window.setTimeout(() => { if (!event.defaultPrevented) schedule(); }, 0);
    });
    if (document.readyState === 'loading') schedule();
    document.addEventListener('DOMContentLoaded', finish, {once:true});
    window.addEventListener('load', finish, {once:true});
    window.addEventListener('pageshow', finish);
    window.addEventListener('pagehide', finish);
})();
