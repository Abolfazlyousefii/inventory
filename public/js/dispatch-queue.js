(() => {
    const queue = document.getElementById('dispatch-queue');
    if (!queue) return;

    const regions = ['dq-stages', 'dq-heading', 'dq-records'].map(id => document.getElementById(id));
    const message = queue.querySelector('#cq-refresh-message');
    const search = queue.querySelector('input[type="search"]');
    let loading = false;
    const busy = () => document.hidden || queue.contains(document.activeElement)
        || queue.querySelector('a:hover, button:hover, :active') || search.value !== search.defaultValue
        || !window.getSelection()?.isCollapsed;

    // Never move a row underneath someone reading or selecting it.
    async function refresh() {
        if (loading || busy()) return;
        loading = true;
        const controller = new AbortController();
        const timeout = setTimeout(() => controller.abort(), 15000);
        try {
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
            message.hidden = true;
        } catch {
            message.textContent = 'صف به‌روز نشد. برای دیدن آخرین تغییرات، صف را تازه کنید.';
            message.hidden = false;
        } finally {
            clearTimeout(timeout);
            loading = false;
        }
    }

    window.addEventListener('pageshow', event => { if (event.persisted) refresh(); });
    if (queue.dataset.stage !== 'archive') setInterval(refresh, 30000);
})();
