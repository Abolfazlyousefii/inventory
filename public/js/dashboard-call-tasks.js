(() => {
    'use strict';
    const root = document.getElementById('wp-call-tasks');
    if (!root) return;

    const find = (selector, node = root) => node.querySelector(selector);
    const digits = value => String(value ?? '').replace(/[۰-۹٠-٩]/g, digit => String(digit.charCodeAt(0) & 15));
    const fa = value => digits(value).replace(/[0-9]/g, digit => '۰۱۲۳۴۵۶۷۸۹'[digit]);
    const rows = find('[data-rows]');
    const message = find('[data-message]');
    const filters = find('.wp-tasks-filters');
    const views = {
        open: { button: find('[data-open]'), count: 'open_count', empty: 'کار بازی ندارید.' },
        upcoming: { button: find('[data-upcoming]'), count: 'upcoming_count', empty: 'برای روزهای بعد پیگیری‌ای تعیین نشده است.' },
        done: { button: find('[data-closed]'), count: 'done_count', empty: 'هنوز کاری به پایان نرسیده است.' },
    };
    const previous = find('[data-previous]');
    const next = find('[data-next]');
    const drafts = new Map();
    let active = 'open', page = 1, busy = false, displayed;

    function notify(text = '', error = false) {
        message.textContent = text;
        message.hidden = !text;
        message.classList.toggle('is-error', error);
    }

    function showHistory(node, history) {
        if (!history?.length) return;
        const details = find('[data-history]', node);
        details.hidden = false;
        find('summary span', details).textContent = '(' + fa(history.length) + ')';
        for (const entry of history) {
            const item = document.createElement('li');
            const date = document.createElement('small');
            date.textContent = fa(entry.date) + ' · پیگیری بعدی ' + fa(entry.due);
            const note = document.createElement('p');
            note.textContent = fa(entry.note);
            item.append(date, note);
            find('ol', details).append(item);
        }
    }

    function prepareForm(node, task, form) {
        const field = form.elements.result;
        const date = form.elements.due_date;
        const schedule = find('[data-reschedule]', form);
        const draft = drafts.get(task.id);
        field.value = draft?.text ?? '';
        date.value = draft?.date ?? date.defaultValue;
        const remember = () => drafts.set(task.id, {text: field.value, date: date.value, scheduled: !date.disabled});
        function setMode(scheduled) {
            find('.wp-task-schedule', form).hidden = !scheduled;
            date.disabled = !scheduled;
            date.required = scheduled;
            schedule.setAttribute('aria-expanded', String(scheduled));
            schedule.textContent = scheduled ? 'لغو زمان‌بندی' : 'تعیین پیگیری بعدی';
            find('[data-note-title]', form).textContent = scheduled ? 'گزارش پیشرفت' : 'نتیجهٔ پیگیری';
            find('[type=submit]', form).textContent = scheduled ? 'ثبت پیگیری بعدی' : 'ثبت نتیجه و پایان کار';
            field.placeholder = scheduled ? 'چه کاری انجام شد و چه چیزی مانده؟' : 'چه اقدامی انجام شد؟';
            field.setCustomValidity('');
            date.setCustomValidity('');
        }
        setMode(Boolean(draft?.scheduled));
        schedule.onclick = () => {
            setMode(date.disabled);
            remember();
        };
        field.oninput = () => {
            field.setCustomValidity('');
            remember();
        };
        date.oninput = () => {
            date.setCustomValidity('');
            remember();
        };
        const formatDate = () => {
            date.value = fa(date.value);
            date.setCustomValidity('');
            remember();
        };
        // The shared picker reads Latin digits when opening an existing Jalali date.
        const prepareDate = () => {
            if (!window.jalaliDatepicker) return;
            const value = digits(date.value);
            if (value === date.value) return;
            const {selectionStart, selectionEnd} = date;
            date.value = value;
            date.setSelectionRange(selectionStart, selectionEnd);
        };
        date.addEventListener('focus', prepareDate, true);
        date.addEventListener('click', prepareDate, true);
        date.addEventListener('blur', formatDate);
        date.addEventListener('jdp:change', formatDate);
        date.addEventListener('change', formatDate);
        form.onsubmit = event => {
            event.preventDefault();
            const body = { result: field.value.trim() };
            if (!body.result) {
                field.setCustomValidity(date.disabled ? 'نتیجهٔ پیگیری را بنویسید.' : 'گزارش پیشرفت را بنویسید.');
                field.reportValidity();
                return;
            }
            if (!date.disabled) {
                const day = digits(date.value).trim();
                if (!/^1[34]\d{2}\/\d{2}\/\d{2}$/.test(day) || day < date.dataset.jdpMinDate) {
                    date.setCustomValidity('تاریخ شمسی فردا یا روزهای بعد را وارد کنید.');
                    date.reportValidity();
                    return;
                }
                body.due_date = day;
                body.history_count = task.history?.length ?? 0;
            }
            refresh(active, page, { id: task.id, body, node });
        };
    }

    const months = ['فروردین', 'اردیبهشت', 'خرداد', 'تیر', 'مرداد', 'شهریور',
        'مهر', 'آبان', 'آذر', 'دی', 'بهمن', 'اسفند'];

    function shortDate(value) {
        const [year, month, day] = digits(value).split('/');
        if (!months[month - 1] || !day || year !== root.dataset.today.slice(0, 4)) return fa(value);
        return fa(Number(day)) + ' ' + months[month - 1];
    }

    function row(task) {
        const node = find('template').content.firstElementChild.cloneNode(true);
        const link = find('[data-review]', node);
        const toggle = find('[data-task-toggle]', node);
        const detail = find('.wp-task-detail', node);
        const due = find('[data-due]', node);
        const completed = task.status === 'done';
        const name = fa(task.name);
        find('[data-demo]', node).hidden = !task.demo;
        find('[data-summary]', node).textContent = fa(task.summary);
        const category = task.kind === 'lead' ? 'فرصت فروش' : task.category_label;
        const contact = find('[data-contact]', node);
        contact.textContent = name || category || 'پیگیری';
        const context = [category, task.originator && 'از ' + fa(task.originator)].filter(Boolean).join(' · ');
        const today = digits(task.due) === root.dataset.today;
        const deadline = 'موعد ' + fa(task.due);
        due.textContent = completed ? (task.closed_by_manager ? 'بسته شد' : 'انجام شد')
            : today ? 'امروز' : (task.overdue ? 'معوق، ' : '') + shortDate(task.due);
        due.classList.toggle('is-overdue', !completed && task.overdue);
        due.classList.toggle('is-today', !completed && today);
        due.classList.toggle('is-done', completed);
        if (task.kind === 'lead' && task.status === 'new') {
            link.title = [context, deadline].filter(Boolean).join(' · ');
            link.href = root.dataset.reviewUrl.replaceAll('__id__', task.id);
            link.setAttribute('aria-label', 'واگذاری فرصت فروش ' + name + '، ' + deadline);
            link.hidden = false;
            toggle.remove();
            detail.remove();
            return node;
        }

        link.remove();
        const action = completed ? 'نتیجه' : task.rescheduled ? 'پیگیری' : 'بررسی';
        toggle.textContent = action;
        detail.id = 'wp-task-detail-' + task.id;
        toggle.setAttribute('aria-controls', detail.id);
        toggle.setAttribute('aria-label', action + ' کار ' + name);
        toggle.onclick = () => {
            detail.hidden = !detail.hidden;
            node.classList.toggle('is-expanded', !detail.hidden);
            toggle.setAttribute('aria-expanded', String(!detail.hidden));
            toggle.textContent = detail.hidden ? action : 'بستن';
            toggle.setAttribute('aria-label', toggle.textContent + ' کار ' + name);
        };
        find('[data-context]', node).textContent = context;
        find('[data-date]', node).textContent = 'ثبت ' + fa(task.created) + ' · ' + deadline;
        if (task.phone) {
            const phone = find('[data-phone]', node);
            phone.href = 'tel:' + digits(task.phone).replace(/[^+0-9]/g, '');
            phone.textContent = fa(task.phone);
            phone.hidden = false;
        }
        showHistory(node, task.history);
        const form = find('form', node);
        if (completed) {
            form.remove();
            find('[data-finished]', node).hidden = false;
            if (task.closed_by_manager) find('[data-finished] strong', node).textContent = 'دلیل بستن فرصت';
            find('[data-finished] p', node).textContent = fa(task.result);
        } else {
            prepareForm(node, task, form);
        }
        return node;
    }

    function render(data, view) {
        displayed = data;
        active = view;
        page = data.current_page;
        for (const [key, {button, count}] of Object.entries(views)) {
            button.setAttribute('aria-pressed', String(active === key));
            find('b', button).textContent = fa(data[count] ?? 0);
        }
        const empty = !(data.open_count || data.upcoming_count || data.done_count);
        find('[data-empty]').hidden = !empty;
        filters.hidden = empty;
        const counts = find('.wp-task-counts');
        // A total is useful when overdue items can fall outside this page.
        counts.hidden = view !== 'open' || data.last_page < 2 || !data.overdue_count;
        counts.textContent = fa(data.overdue_count) + ' معوق';
        views.open.button.title = fa(data.today_count ?? 0) + ' امروز، ' + fa(data.overdue_count ?? 0) + ' معوق';
        rows.replaceChildren(...data.data.map(row));
        if (!empty && !data.data.length) {
            const hint = document.createElement('p');
            hint.textContent = views[view].empty;
            rows.append(hint);
        }
        find('nav').hidden = data.last_page < 2;
        previous.disabled = page <= 1;
        next.disabled = page >= data.last_page;
        find('nav span').textContent = 'صفحهٔ ' + fa(page) + ' از ' + fa(data.last_page);
    }

    async function request(url, body) {
        const response = await fetch(url, {
            method: body ? 'POST' : 'GET',
            credentials: 'same-origin',
            cache: 'no-store',
            headers: {
                'Accept': 'application/json',
                'Content-Type': 'application/json',
                'X-CSRF-TOKEN': document.querySelector('meta[name=csrf-token]')?.content || '',
            },
            body: body ? JSON.stringify(body) : undefined,
            signal: AbortSignal.timeout(20000),
        });
        if (response.redirected || [401, 419].includes(response.status)) throw new Error('نشست شما پایان یافته است. دوباره وارد شوید.');
        if ([403, 404, 409].includes(response.status)) throw new Error('این کار دیگر در دسترس شما نیست. فهرست را دوباره بررسی کنید.');
        if (response.status === 422) {
            const data = await response.json();
            throw new Error(data.errors?.due_date?.[0] || data.errors?.result?.[0] || 'تاریخ و توضیح پیگیری را بررسی کنید.');
        }
        if (!response.ok) throw new Error('ارتباط با سامانه برقرار نشد. دوباره تلاش کنید.');
        return response.json();
    }

    async function refresh(view, target, update) {
        if (busy) return;
        busy = true;
        root.setAttribute('aria-busy', 'true');
        const controls = [...root.querySelectorAll('button:enabled,textarea:enabled,input:enabled')];
        controls.forEach(control => control.disabled = true);
        notify();
        let saved = '';
        try {
            if (update) {
                const url = update.body.due_date ? root.dataset.rescheduleUrl : root.dataset.finishUrl;
                const result = await request(url.replace('__id__', update.id), update.body);
                if (!result.ok) throw new Error('ثبت نتیجه تأیید نشد. فهرست را بررسی کنید.');
                saved = update.body.due_date
                    ? 'پیگیری بعدی برای ' + fa(update.body.due_date) + ' در زمان‌بندی‌شده‌ها ثبت شد.'
                    : 'نتیجه ثبت شد و کار به پایان رسید.';
                drafts.delete(update.id);
                update.node.remove();
            }
            const scope = view === 'upcoming' ? {upcoming: 1} : view === 'done' ? {closed: 1} : {};
            const load = number => request(root.dataset.listUrl + '?' + new URLSearchParams({...scope, page: number}));
            let data = await load(target);
            if (target > data.last_page && data.last_page > 0) data = await load(data.last_page);
            controls.forEach(control => control.disabled = false);
            render(data, view);
            if (saved) notify(saved);
            const {open_count, upcoming_count, overdue_count, today_count, done_count} = data;
            document.dispatchEvent(new CustomEvent('call-tasks:updated', {
                detail: {open_count, upcoming_count, overdue_count, today_count, done_count},
            }));
        } catch (error) {
            controls.forEach(control => control.disabled = false);
            const text = error.name === 'Error' ? error.message : 'ارتباط قطع شد. برای بررسی، فهرست را تازه کنید.';
            notify(saved ? saved + ' فهرست را تازه کنید.' : text, true);
        } finally {
            busy = false;
            root.removeAttribute('aria-busy');
        }
    }

    for (const [view, {button}] of Object.entries(views)) button.onclick = () => refresh(view, 1);
    find('[data-refresh]').onclick = () => refresh(active, page);
    previous.onclick = () => refresh(active, page - 1);
    next.onclick = () => refresh(active, page + 1);
    render(JSON.parse(find('script[type="application/json"]').textContent), 'open');
    // Reuse the bell refresh. Never collapse an open form or lose an unsaved note.
    document.addEventListener('call-tasks:counts', ({detail}) => {
        if (busy || document.hidden || root.querySelector('.is-expanded') || drafts.size) return;
        if (['open_count', 'today_count', 'overdue_count'].some(key => detail[key] !== displayed[key])) {
            refresh(active, page);
        }
    });
    const initial = new URLSearchParams(location.search).get('call_tasks');
    if (initial === 'done' || initial === 'upcoming') refresh(initial, 1);
})();
