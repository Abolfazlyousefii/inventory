(() => {
    'use strict';
    if (window.ariyaPageLoadingInstalled) return;
    window.ariyaPageLoadingInstalled = true;
    // A fast first page also counts as an opening. Don't defer its splash
    // until the user happens to encounter a slower page in the same tab.
    const firstOpen = (() => {
        const key = 'ariya:workspace-open';
        try {
            if (document.currentScript?.hasAttribute('data-guest')) {
                sessionStorage.removeItem(key);
                return false;
            }
            if (sessionStorage.getItem(key)) return false;
            sessionStorage.setItem(key, '1');
            return true;
        } catch {
            // Restricted storage must never leave the workspace covered.
            return false;
        }
    })();
    // The central lettering of the company seal, drawn without an image request.
    const signature = `
        <svg class="app-page-loading__mark" viewBox="183 57 280 485" aria-hidden="true" focusable="false">
            <path d="M398 277l44-6 17 133c5 42-24 74-74 76 24-14 35-31 31-61Z"/>
            <path style="--stroke:1" d="M346 319l43-6 11 94c5 40-20 69-71 77 25-16 32-32 29-59Z"/>
            <path style="--stroke:2" d="M206 300l44-5 24 159c18-11 24-26 21-48l-6-58 44-5 5 54c4 35-13 57-58 67 7 11 17 18 32 22l-5 8c-43 2-77-19-83-60Z"/>
            <path style="--stroke:3" d="M232 500h39v39h-39Zm49 0h39v39h-39Z"/>
            <path style="--stroke:4" d="M323 196q24 35 58 30l55-7 5 43-49 6q-51 5-69-72Z"/>
            <path class="app-page-loading__crown" style="--stroke:5" d="M205 289l-18-132c-6-45 24-74 85-78-30 9-48 30-43 64l20 141Zm103-216c72-10 110 7 116 59l11 78-43 6-11-83c-5-41-29-58-73-60Z"/>
            <circle class="app-page-loading__crown" cx="292" cy="81" r="20"/>
        </svg>
        <span class="app-page-loading__name" lang="en" dir="ltr"><span><b>Aria</b> Gostar</span></span>`;

    customElements.define('ariya-page-loading', class extends HTMLElement {
        connectedCallback() {
            if (this.childElementCount) return;
            this.classList.add('app-page-loading');
            this.setAttribute('role', 'status');
            this.setAttribute('aria-label', 'در حال بارگذاری');
            const rail = document.createElement('span');
            rail.className = 'app-page-loading__rail';
            rail.setAttribute('aria-hidden', 'true');
            if (this.hasAttribute('navigation')) {
                this.classList.add('app-page-loading--navigation');
                this.append(rail);
                return;
            }
            const brand = document.createElement('div');
            brand.className = 'app-page-loading__signature';
            brand.innerHTML = signature;
            brand.querySelector('.app-page-loading__name').append(rail);
            this.append(brand);
        }
    });

    let indicator, fallback, pending;
    const finish = () => {
        window.clearTimeout(fallback);
        window.clearTimeout(pending);
        document.removeEventListener('keydown', finish, true);
        indicator?.remove();
        indicator = null;
        pending = null;
    };
    const show = navigation => {
        if (!indicator) {
            indicator = document.createElement('ariya-page-loading');
            indicator.toggleAttribute('navigation', navigation);
            if (!navigation) {
                // A partially rendered form might already have keyboard focus.
                indicator.addEventListener('click', finish, {once: true});
                document.addEventListener('keydown', finish, true);
            }
            document.documentElement.append(indicator);
        }
        window.clearTimeout(fallback);
        fallback = window.setTimeout(finish, 8000);
    };
    const schedule = (navigation = true) => {
        if (pending || indicator) return;
        pending = window.setTimeout(() => { pending = null; show(navigation); }, navigation ? 350 : 650);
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
        if (['csv','print','pdf','xlsx'].includes(format) || !isPageUrl(event.submitter?.getAttribute('formaction') || form.action)) return;
        window.setTimeout(() => { if (!event.defaultPrevented) schedule(); }, 0);
    });
    if (document.readyState === 'loading') schedule(!firstOpen);
    document.addEventListener('DOMContentLoaded', finish, {once:true});
    window.addEventListener('load', finish, {once:true});
    window.addEventListener('pageshow', finish);
    window.addEventListener('pagehide', finish);
})();
