(function () {
    'use strict';

    const equal = (a, b) => a.length === b.length && a.every((id, i) => id === b[i]);

    function move(order, source, target) {
        const next = order.slice();
        const from = next.indexOf(source), to = next.indexOf(target);
        if (from < 0 || to < 0 || from === to) return next;
        next.splice(to, 0, next.splice(from, 1)[0]);
        return next;
    }

    function makeOrder(initial, save, render) {
        let saved = initial.slice(), pending = false;
        return {
            order: () => saved.slice(),
            busy: () => pending,
            async move(source, target) {
                if (pending) return false;
                const next = move(saved, source, target);
                if (equal(next, saved)) return false;
                pending = true;
                try {
                    render(next);
                    const result = await save({original_ids: saved.slice(), lesson_ids: next.slice()});
                    if (!Array.isArray(result.lesson_ids) || !equal(result.lesson_ids.map(String), next)) {
                        throw new Error('ترتیب ذخیره‌شده تأیید نشد؛ صفحه را تازه‌سازی کنید.');
                    }
                    saved = next;
                    return true;
                } catch (error) {
                    render(saved);
                    throw error;
                } finally {
                    pending = false;
                }
            }
        };
    }

    function init(list) {
        const rows = Array.from(list.querySelectorAll('[data-learning-order-row]'));
        if (rows.length < 2) return;
        const status = document.getElementById('learning-lesson-order-status');
        if (!status) return;
        const rowById = new Map(rows.map(row => [row.dataset.learningOrderRow, row]));
        const initial = Array.from(rowById.keys());
        let dragged = null, over = null;

        function setStatus(message, state) {
            status.textContent = message;
            status.dataset.state = state;
        }

        function updateControls(order, busy) {
            list.setAttribute('aria-busy', String(busy));
            order.forEach((id, i) => {
                const row = rowById.get(id);
                const up = row.querySelector('[data-learning-order-up]');
                const down = row.querySelector('[data-learning-order-down]');
                const handle = row.querySelector('[data-learning-order-handle]');
                row.querySelector('[data-learning-order-position]').textContent = (i + 1).toLocaleString('fa-IR');
                up.disabled = busy || i === 0;
                down.disabled = busy || i === order.length - 1;
                handle.draggable = !busy;
            });
        }

        function render(order) {
            const focused = document.activeElement;
            // Reappend the same elements: no replacement of forms, links or event handlers.
            order.forEach(id => list.appendChild(rowById.get(id)));
            updateControls(order, true);
            if (focused && list.contains(focused) && !focused.disabled) focused.focus({preventScroll: true});
        }

        const controller = makeOrder(initial, async data => {
            setStatus('در حال ذخیره…', 'saving');
            const response = await fetch(list.dataset.reorderUrl, {
                method: 'POST', credentials: 'same-origin',
                headers: {'Accept': 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': list.dataset.csrfToken},
                body: JSON.stringify({original_ids: data.original_ids.map(Number), lesson_ids: data.lesson_ids.map(Number)})
            });
            const result = await response.json().catch(() => ({}));
            if (!response.ok) {
                if (response.status === 409) throw new Error('فهرست تغییر کرده است؛ صفحه را تازه‌سازی کنید.');
                if (response.status === 419) throw new Error('نشست منقضی شده است؛ صفحه را تازه‌سازی کنید.');
                throw new Error('ترتیب ذخیره نشد؛ دوباره تلاش کنید.');
            }
            return result;
        }, render);

        async function applyMove(from, to, focusDirection) {
            if (controller.busy()) return;
            try {
                if (await controller.move(from, to)) setStatus('ترتیب ذخیره شد.', 'success');
            } catch (error) {
                setStatus(error instanceof Error ? error.message : 'ترتیب ذخیره نشد.', 'error');
            } finally {
                updateControls(controller.order(), false);
                if (focusDirection) {
                    const row = rowById.get(from);
                    const preferred = row.querySelector('[data-learning-order-' + focusDirection + ']');
                    const alternative = row.querySelector('[data-learning-order-' + (focusDirection === 'up' ? 'down' : 'up') + ']');
                    const target = preferred.disabled ? alternative : preferred;
                    if (!target.disabled) target.focus({preventScroll: true});
                }
            }
        }

        function clearDrag() {
            if (dragged) rowById.get(dragged).classList.remove('learning-order-dragging');
            if (over) rowById.get(over).classList.remove('learning-order-target');
            dragged = over = null;
        }

        list.addEventListener('click', event => {
            const button = event.target.closest('[data-learning-order-up], [data-learning-order-down]');
            if (!button || button.disabled || controller.busy()) return;
            const id = button.closest('[data-learning-order-row]').dataset.learningOrderRow;
            const order = controller.order();
            const direction = button.hasAttribute('data-learning-order-up') ? 'up' : 'down';
            const other = order[order.indexOf(id) + (direction === 'up' ? -1 : 1)];
            if (other) void applyMove(id, other, direction);
        });
        list.addEventListener('dragstart', event => {
            const handle = event.target.closest('[data-learning-order-handle]');
            if (!handle || controller.busy()) return;
            dragged = handle.closest('[data-learning-order-row]').dataset.learningOrderRow;
            rowById.get(dragged).classList.add('learning-order-dragging');
            if (event.dataTransfer) {
                event.dataTransfer.effectAllowed = 'move';
                event.dataTransfer.setData('text/plain', dragged);
            }
        });
        list.addEventListener('dragover', event => {
            if (!dragged || controller.busy()) return;
            const row = event.target.closest('[data-learning-order-row]');
            if (!row) return;
            event.preventDefault();
            if (event.dataTransfer) event.dataTransfer.dropEffect = 'move';
            if (over) rowById.get(over).classList.remove('learning-order-target');
            over = row.dataset.learningOrderRow;
            if (over !== dragged) row.classList.add('learning-order-target');
        });
        list.addEventListener('drop', event => {
            if (!dragged || controller.busy()) return;
            const row = event.target.closest('[data-learning-order-row]');
            if (!row) { clearDrag(); return; }
            event.preventDefault();
            const source = dragged, target = row.dataset.learningOrderRow;
            clearDrag();
            void applyMove(source, target);
        });
        list.addEventListener('dragend', clearDrag);
        updateControls(initial, false);
        list.dataset.orderReady = 'true';
        setStatus('', 'ready');
    }

    if (typeof module !== 'undefined' && module.exports) module.exports = {move, makeOrder};
    if (typeof document !== 'undefined') {
        const start = () => document.querySelectorAll('[data-learning-lesson-order]').forEach(init);
        if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', start, {once:true});
        else start();
    }
})();
