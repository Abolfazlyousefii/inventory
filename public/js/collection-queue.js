(() => {
    const queue = document.getElementById('collection-queue');
    if (!queue) return;
    if (queue.dataset.finished) {
        try { sessionStorage.removeItem(queue.dataset.finished); } catch { /* Optional draft storage. */ }
    }

    const warning = queue.querySelector('#cq-refresh-message');
    const regions = ['#cq-stages', '#cq-heading', '#cq-records'].map(selector => queue.querySelector(selector));
    let loading = false;
    let submitting = false;
    const busy = () => document.hidden || submitting ||
        regions.some(region => region.contains(document.activeElement) ||
            region.querySelector('button:hover, a:hover, :active')) ||
        !window.getSelection()?.isCollapsed;

    queue.addEventListener('submit', event => {
        if (event.defaultPrevented) return;
        if (submitting) return event.preventDefault();
        submitting = true;
    });

    async function refresh() {
        if (loading || busy()) return;
        loading = true;
        const controller = new AbortController();
        const timeout = setTimeout(() => controller.abort(), 15000);
        try {
            // Use the same server-rendered rows, permissions, filters and page on refresh.
            const response = await fetch(window.location.href, {
                cache: 'no-store', signal: controller.signal, headers: { 'X-Requested-With': 'XMLHttpRequest' }
            });
            if (!response.ok || response.redirected) throw new Error();
            const fragment = document.createElement('template');
            fragment.innerHTML = await response.text();
            if (busy()) return;
            const next = regions.map(region => fragment.content.getElementById(region.id));
            if (!next.every(Boolean)) throw new Error();
            regions.forEach((region, index) => {
                if (!region.isEqualNode(next[index])) region.replaceChildren(...next[index].childNodes);
            });
            warning.hidden = true;
        } catch {
            warning.textContent = 'صف به‌روز نشد. برای دیدن آخرین تغییرات، صف را تازه کنید.';
            warning.hidden = false;
        } finally {
            clearTimeout(timeout);
            loading = false;
        }
    }

    window.addEventListener('pageshow', event => {
        submitting = false;
        if (event.persisted) refresh();
    });
    setInterval(refresh, 30000);
})();
