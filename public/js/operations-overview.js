(() => {
    'use strict';
    const root = document.querySelector('.ops');
    if (!root) return;
    const toggle = root.querySelector('.op-toggle');
    if (toggle && CSS.supports('selector(:has(*))')) {
        toggle.hidden = false;
        toggle.addEventListener('click', () => {
            toggle.setAttribute('aria-expanded', String(toggle.getAttribute('aria-expanded') !== 'true'));
        });
    }
    document.addEventListener('DOMContentLoaded', () => {
        window.jalaliDatepicker?.updateOptions({ persianDigits: true });
    });
    root.querySelectorAll('input[data-jdp]').forEach(input => {
        input.addEventListener('change', () => {
            input.value = input.value.replace(/[0-9]/g, digit => '۰۱۲۳۴۵۶۷۸۹'[digit]);
        });
    });
    const dialog = root.querySelector('.op-modal');
    if (!dialog?.showModal || !window.fetch || !window.AbortController) return;

    const body = dialog.querySelector('.op-dialog-content');
    const stack = [];
    let request;

    function reset() {
        request?.abort();
        stack.length = 0;
        body.replaceChildren();
    }

    function message(text) {
        const state = document.createElement('p');
        state.className = 'op-empty';
        state.id = 'op-doc-title';
        state.setAttribute('role', 'status');
        state.textContent = text;
        body.replaceChildren(state);
    }

    async function open(url) {
        request?.abort();
        const current = request = new AbortController();
        if (!dialog.open) {
            message('در حال دریافت جزئیات…');
            dialog.showModal();
        }
        body.setAttribute('aria-busy', 'true');
        try {
            const response = await fetch(url, {
                credentials: 'same-origin', cache: 'no-store',
                headers: { 'X-Overview-Detail': '1' }, signal: current.signal,
            });
            if (response.redirected) {
                window.location.assign(url);
                return;
            }
            if (!response.ok) throw new Error('Unavailable');
            const result = new DOMParser().parseFromString(await response.text(), 'text/html');
            const article = result.querySelector('article.op-doc');
            if (!article) throw new Error('Invalid response');
            if (current.signal.aborted) return;
            article.querySelector('[data-op-back]').hidden = stack.length < 2;
            body.replaceChildren(article);
            dialog.scrollTop = 0;
            article.querySelector('[data-op-close]').focus({ preventScroll: true });
        } catch (error) {
            if (current.signal.aborted) return;
            message('جزئیات در دسترس نیست. صفحه را تازه کنید و دوباره تلاش کنید.');
            const close = document.createElement('button');
            close.type = 'button';
            close.textContent = 'بستن';
            close.className = 'op-go';
            close.dataset.opClose = '';
            body.append(close);
            close.focus();
        } finally {
            if (request === current) body.removeAttribute('aria-busy');
        }
    }

    root.addEventListener('click', event => {
        if (event.defaultPrevented || event.button !== 0 || event.ctrlKey || event.shiftKey || event.metaKey || event.altKey) return;
        if (event.target === dialog || event.target.closest('[data-op-close]')) {
            dialog.close();
            return;
        }
        if (event.target.closest('[data-op-back]') && stack.length > 1) {
            stack.pop();
            open(stack[stack.length - 1]);
            return;
        }
        const link = event.target.closest('a[data-op-open], a[data-op-page]');
        if (!link || link.origin !== location.origin || link.target) return;
        event.preventDefault();
        if (link.hasAttribute('data-op-page')) stack.pop();
        stack.push(link.href);
        open(link.href);
    });
    dialog.addEventListener('close', reset);
})();
