/* Course-to-video navigation. No upload or filter handlers are replaced. */
(() => {
    'use strict';
    const init = () => {
        const form = document.getElementById('learning-new-video');
        if (!form) return;
        let timer;
        const active = 'learning-video-guide--active';
        const guide = () => {
            window.clearTimeout(timer);
            form.classList.remove(active);
            form.classList.add(active);
            const reduced = window.matchMedia('(prefers-reduced-motion: reduce)').matches;
            form.scrollIntoView({ behavior: reduced ? 'auto' : 'smooth', block: 'start' });
            timer = window.setTimeout(() => form.classList.remove(active), 2200);
        };
        const syncHash = () => {
            if (window.location.hash === '#learning-new-video') guide();
            else { window.clearTimeout(timer); form.classList.remove(active); }
        };
        syncHash();
        window.addEventListener('hashchange', syncHash);
        // Repeat clicks on the exact current URL should also replay the cue.
        // Links to a different course navigate normally, preserving server-side selection.
        document.addEventListener('click', event => {
            if (event.defaultPrevented || event.button !== 0 || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) return;
            const link = event.target.closest?.('a[href]');
            if (!link || (link.target && link.target !== '_self')) return;
            if (window.location.hash === '#learning-new-video' && link.href === window.location.href) {
                event.preventDefault();
                guide();
            }
        });
    };
    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', init, { once: true });
    else init();
})();
