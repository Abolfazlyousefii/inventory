(() => {
    'use strict';

    const root = document.querySelector('.survey-desk');
    if (!root) return;

    const $ = id => document.getElementById(id);
    const form = $('surveyForm');
    const fields = form.elements;
    const tabs = root.querySelectorAll('[data-tab]');
    const labels = {
        interested: 'علاقه‌مند به خرید',
        retry: 'تماس مجدد',
        no_answer: 'بی‌پاسخ',
        not_now: 'فعلاً نیاز ندارد',
        wrong: 'شماره اشتباه',
        do_not_call: 'درخواست عدم تماس',
        answered: 'نظرسنجی کامل',
    };
    const segments = {callback: 'پیگیری', repeat: 'خرید تکراری', first: 'یک خرید', prospect: 'بدون خرید'};
    const numberFormat = new Intl.NumberFormat('fa-IR');
    const fa = value => numberFormat.format(value);
    const latin = value => String(value ?? '').replace(/[۰-۹٠-٩]/g, c => String(c.charCodeAt(0) & 15));
    const persian = value => latin(value).replace(/[0-9]/g, c => '۰۱۲۳۴۵۶۷۸۹'[c]);
    const searchKey = value => latin(value).replace(/ي/g, 'ی').replace(/ك/g, 'ک').replace(/[\s\u200c-]+/g, '').toLowerCase();
    const text = (id, value) => { $(id).textContent = persian(value); };
    const create = (tag, content = '', className = '') => {
        const element = document.createElement(tag);
        element.textContent = persian(content);
        if (className) element.className = className;
        return element;
    };

    let mode = 'desk', customers = [], selected = null, saving = false;
    let queuePage = 1, recordPage = 1, queueRevision = 0, contextRevision = 0, recordsRevision = 0, reportRevision = 0;
    let searchTimer, toastTimer;
    const drafts = new Map();
    const requestKeys = new Map();

    const api = (path, body) => request('/commercial/satisfaction/desk' + path, body);
    async function request(url, body) {
        const response = await fetch(url, {
            method: body ? 'POST' : 'GET',
            credentials: 'same-origin',
            headers: {
                Accept: 'application/json',
                'Content-Type': 'application/json',
                'X-CSRF-TOKEN': document.querySelector('meta[name=csrf-token]').content,
            },
            body: body ? JSON.stringify(body) : undefined,
        });
        let data;
        try {
            data = await response.json();
        } catch {
            throw new Error('پاسخ سرور معتبر نیست. لطفاً وضعیت ورود به سامانه را بررسی کنید.');
        }
        if (!response.ok) {
            const message = data.errors ? Object.values(data.errors).flat().join(' · ') : data.message;
            throw new Error(message || 'عملیات انجام نشد. دوباره تلاش کنید.');
        }
        return data;
    }

    function showError(error, id = 'deskError') {
        text(id, error.message || 'خطا در برقراری ارتباط');
        $(id).hidden = false;
    }

    function toast(message) {
        clearTimeout(toastTimer);
        text('toast', message);
        $('toast').hidden = false;
        toastTimer = setTimeout(() => { $('toast').hidden = true; }, 3500);
    }

    function pageButtons(prefix, data) {
        text(prefix + 'Page', `صفحهٔ ${fa(data.page)} از ${fa(data.last_page)} · ${fa(data.total)} مورد`);
        $(prefix + 'Prev').disabled = data.page <= 1;
        $(prefix + 'Next').disabled = data.page >= data.last_page;
    }

    function updateStats(stats) {
        text('planDone', `${fa(stats.done)} از ${fa(stats.planned)} نفر`);
        text('remaining', `${fa(stats.remaining)} نفر مانده · هدف روزانه ${fa(stats.target)} نفر`);
        $('progress').max = Math.max(1, stats.planned);
        $('progress').value = stats.done;
        text('calls', fa(stats.calls));
        text('completed', `${fa(stats.completed)} نظرسنجی کامل`);
        text('interested', fa(stats.interested));
        text('due', fa(stats.due));
        text('retry', `${fa(stats.retry)} تماس مجدد یا بی‌پاسخ امروز`);
    }

    function remember() {
        if (selected === null || $('customerDetails').hidden) return;
        // Keep even the currently collapsed survey answers until this call has been saved.
        const values = {};
        for (const field of fields) {
            if (!field.name || (field.type === 'radio' && !field.checked)) continue;
            values[field.name] = field.value;
        }
        drafts.set(selected, {
            values, schedule: $('schedule').checked,
            lead: $('salesLead')?.checked, referral: $('referToColleague')?.checked,
        });
    }

    function setPanelMessage(message) {
        ++contextRevision;
        selected = null;
        $('customerDetails').hidden = true;
        $('panelMessage').hidden = false;
        text('panelMessage', message);
    }

    function offerRefresh(message, createPlan = false) {
        setPanelMessage(message);
        const reload = create('button', 'تازه‌سازی فهرست');
        reload.onclick = () => loadQueue(createPlan);
        $('panelMessage').append(reload);
    }

    async function loadQueue(createPlan = false) {
        clearTimeout(searchTimer);
        const revision = ++queueRevision;
        const manual = mode === 'search';
        const term = $('search').value.trim();
        $('deskError').hidden = true;
        $('queuePages').hidden = true;
        remember();
        customers = [];
        $('customerList').replaceChildren();
        text('queueCount', '');
        if (manual && !term) {
            setPanelMessage('برای ثبت تماس خارج از برنامه، نام، کد یا شمارهٔ مشتری را جست‌وجو کنید.');
            return;
        }
        setPanelMessage(manual ? 'در حال جست‌وجو…' : 'در حال دریافت برنامهٔ امروز…');
        try {
            const data = manual
                ? await api('/queue?' + new URLSearchParams({q: latin(term), page: queuePage}))
                : createPlan ? await api('/plan', {}) : await api('/queue');
            if (revision !== queueRevision) return;
            customers = data.customers;
            if (manual) {
                queuePage = data.page;
                pageButtons('queue', data);
                $('queuePages').hidden = data.last_page <= 1;
            } else {
                updateStats(data.stats);
                if (!createPlan && isSentLink() && !data.stats.planned && !customers.length) {
                    offerRefresh('برای دریافت برنامهٔ تماس، «برنامهٔ امروز» را انتخاب کنید.', true);
                    return;
                }
            }
            renderList(data.total);
        } catch (error) {
            if (revision !== queueRevision) return;
            showError(error);
            offerRefresh('فهرست دریافت نشد.', createPlan);
        }
    }

    function renderList(total) {
        const manual = mode === 'search';
        const term = searchKey($('search').value);
        const filter = $('queueFilter').value;
        const visible = manual ? customers : customers.filter(c => {
            const segment = !filter || (filter === 'carried' ? c.carried : filter === 'callback' ? !!c.due_at || c.segment === 'callback' : filter === c.segment);
            return segment && [c.name, c.phone, c.id].some(value => searchKey(value).includes(term));
        });
        text('queueCount', fa(manual ? total : visible.length) + ' مشتری');
        const list = $('customerList');
        list.replaceChildren();
        for (const c of visible) {
            const row = create('button', '', 'sd-customer');
            row.type = 'button';
            row.dataset.id = c.id;
            row.setAttribute('aria-pressed', String(c.id === selected));
            const info = create('span', '', 'sd-list-info');
            const phone = create('bdi', c.phone || 'بدون شماره');
            phone.dir = 'ltr';
            const subline = create('small');
            subline.append(phone);
            if (c.seller) subline.append(create('span', c.seller));
            info.append(create('strong', c.name), subline);
            const tag = c.upcoming ? 'ساعت ' + c.due_at.slice(-5)
                : c.due_at ? 'موعددار' : c.carried ? 'از قبل مانده' : segments[c.segment];
            if (c.rank) row.append(create('span', fa(c.rank), 'sd-rank'));
            row.append(info);
            if (tag) row.append(create('span', tag, c.due_at ? 'sd-tag sd-warning' : 'sd-tag'));
            row.onclick = () => choose(c);
            list.append(row);
        }
        if (!visible.length) {
            remember();
            const emptyPlan = !manual && !customers.length;
            setPanelMessage(emptyPlan ? 'در برنامهٔ امروز تماسی باقی نمانده است.' : 'مشتری‌ای با این مشخصات پیدا نشد.');
        } else if (!visible.some(c => c.id === selected)) {
            const next = visible.find(c => !c.upcoming);
            if (next) choose(next);
            else offerRefresh('هنوز زمان تماس‌های بعدی نرسیده است. برای دیدن جزئیات، مشتری را انتخاب کنید.');
        }
    }

    async function choose(row) {
        if (saving || (selected === row.id && !$('customerDetails').hidden)) return;
        remember();
        setPanelMessage('در حال دریافت سابقهٔ مشتری…');
        const revision = contextRevision;
        selected = row.id;
        $('deskError').hidden = true;
        for (const button of $('customerList').children) {
            button.setAttribute('aria-pressed', String(button.dataset.id === String(selected)));
        }
        try {
            const context = await api('/context/' + row.id);
            if (revision !== contextRevision) return;
            if (context.id !== row.id || latin(context.phone) !== latin(row.phone)) {
                offerRefresh('مشخصات مشتری تغییر کرده است. پیش از تماس، فهرست را تازه کنید.');
                return;
            }
            showCustomer({...context, ...row});
        } catch (error) {
            if (revision !== contextRevision) return;
            showError(error);
            setPanelMessage('برای تلاش دوباره، مشتری را انتخاب کنید.');
        }
    }

    function showCustomer(c) {
        text('customerName', c.name);
        text('customerSeller', 'فروشنده · ' + c.seller + (c.active === false ? ' · مشتری غیرفعال' : ''));
        const phone = latin(c.phone).replace(/[^0-9+]/g, '');
        $('customerPhone').removeAttribute('href');
        if (/^\+?\d{7,15}$/.test(phone)) $('customerPhone').href = 'tel:' + phone;
        text('phoneLabel', c.phone || 'شماره ثبت نشده');
        text('priority', c.due_at ? 'موعد تماس · ' + c.due_at : c.rank ? 'اولویت ' + fa(c.rank) : '');
        text('reason', c.upcoming ? 'هنوز زمان این تماس نرسیده است.' : c.reason);
        text('product', c.product ? 'کالای پیشنهادی برای گفت‌وگو · ' + c.product : '');
        $('callReason').hidden = !c.rank && !c.due_at && !c.reason && !c.product;
        $('callReason').classList.toggle('sd-warning', Boolean(c.due_at));
        text('lastPurchase', c.last_date || c.last || '—');
        text('invoiceCount', fa(c.count));
        text('purchaseTotal', c.total);
        $('history').open = false;
        text('invoiceHistory', c.history);
        text('contactNotes', c.note);
        text('returns', fa(c.returns || 0) + ' سند برگشت از فروش نهایی');
        $('panelMessage').hidden = true;
        $('customerDetails').hidden = false;
        $('formError').hidden = true;
        form.reset();
        fields.purchase_status.value = c.bought ? 'purchased' : 'not_purchased';
        const draft = drafts.get(selected);
        if (draft) {
            for (const [name, value] of Object.entries(draft.values)) fields.namedItem(name).value = value;
            $('schedule').checked = draft.schedule;
            if ($('salesLead')) $('salesLead').checked = draft.lead;
            if ($('referToColleague')) $('referToColleague').checked = draft.referral;
        }
        updateForm();
    }

    function enableGroup(id, enabled) {
        $(id).hidden = !enabled;
        $(id).disabled = !enabled;
    }

    function updateForm(changed = '') {
        const result = fields.result.value;
        const survey = result === 'answered';
        const buyer = fields.purchase_status.value === 'purchased';
        const timed = ['interested', 'retry', 'no_answer', 'answered'].includes(result);
        enableGroup('surveyArea', survey);
        enableGroup('buyerFields', survey && buyer);
        enableGroup('nonBuyerFields', survey && !buyer);
        if ($('salesLead')) {
            const canOffer = survey || result === 'interested';
            const suggestLead = result === 'interested' || (survey && !buyer && fields.purchase_timing.value === 'seller_call');
            if (['result', 'purchase_timing', 'purchase_status'].includes(changed)) {
                $('salesLead').checked = suggestLead;
            }
            $('leadChoice').hidden = !canOffer;
            $('leadHint').hidden = !canOffer || !$('salesLead').checked;
            $('referralOptions').hidden = !result || (!canOffer && !$('referToColleague'));
            if ($('referToColleague')) {
                const refer = Boolean(result && $('referToColleague').checked);
                enableGroup('referralFields', refer);
                if (refer && !fields.referral_due.value) fields.referral_due.value = persian(tehranNow().slice(0, 10));
            }
        }
        $('followOptions').hidden = !timed;
        $('schedule').parentElement.hidden = result === 'retry';
        enableGroup('followFields', timed && (result === 'retry' || $('schedule').checked));
        const callback = customers.find(c => c.id === selected)?.segment === 'callback';
        text('followHint', result === 'retry' ? 'زمان تماس بعدی را مشخص کنید.'
            : result === 'no_answer' && !$('schedule').checked
                ? (callback ? 'برای پیگیری دوباره، زمان تماس را انتخاب کنید.' : 'تماس بعدی خودکار برای فردا ساعت ۱۰ ثبت می‌شود.')
                : '');
        text('saveHint', !result ? 'نتیجهٔ تماس را انتخاب کنید.'
            : result === 'do_not_call' ? 'این شماره از برنامه‌های بعدی کنار گذاشته می‌شود.'
            : result === 'wrong' ? 'این شماره دیگر پیشنهاد نمی‌شود.' : '');
        $('submit').disabled = !result || saving;
        text('submit', survey ? 'ثبت نظرسنجی و نفر بعدی' : 'ثبت و نفر بعدی');
    }

    // Sortable local strings avoid treating the user's computer timezone as the call desk timezone.
    function tehranNow() {
        const options = {timeZone: 'Asia/Tehran', year: 'numeric', month: '2-digit', day: '2-digit',
            hour: '2-digit', minute: '2-digit', hourCycle: 'h23'};
        const parts = new Intl.DateTimeFormat('en-u-ca-persian', options).formatToParts(new Date());
        const part = name => parts.find(p => p.type === name).value;
        return `${part('year')}/${part('month')}/${part('day')} ${part('hour')}:${part('minute')}`;
    }

    function payloadForCall() {
        const data = Object.fromEntries(new FormData(form));
        const row = customers.find(c => c.id === selected);
        if (!row) throw new Error('مشتری را دوباره انتخاب کنید.');
        data.customer_id = row.id;
        data.plan_id = row.plan_id ?? null;
        data.description = data.description.trim();
        if ($('salesLead')?.checked && !$('leadChoice').hidden) {
            if (!data.description && !data.purchase_needs?.trim()) {
                throw new Error('برای ارسال فرصت فروش، درخواست مشتری را در یادداشت تماس بنویسید.');
            }
            data.sales_lead = true;
        }
        if (!data.referral_category) delete data.referral_category;
        if (data.referral_to) {
            data.referral_to = Number(data.referral_to);
            data.referral_note = data.referral_note.trim();
            if (!data.referral_note) throw new Error('متن ارجاع به همکار را بنویسید.');
            data.referral_due = latin(data.referral_due);
            if (!/^1[34]\d\d\/\d\d\/\d\d$/.test(data.referral_due) || data.referral_due < tehranNow().slice(0, 10)) {
                throw new Error('مهلت انجام باید امروز یا یک تاریخ شمسی در آینده باشد.');
            }
        }
        if (data.due_date) {
            data.due_date = latin(data.due_date);
            data.due_time = latin(data.due_time);
            if (!/^1[34]\d\d\/\d\d\/\d\d$/.test(data.due_date) || !/^([01]\d|2[0-3]):[0-5]\d$/.test(data.due_time)) {
                throw new Error('تاریخ شمسی و ساعت را کامل وارد کنید. نمونه ۱۴۰۵/۱۰/۰۸ و ۱۰:۳۰');
            }
            if (data.due_date + ' ' + data.due_time <= tehranNow()) throw new Error('زمان پیگیری باید در آینده باشد.');
        }
        if (!requestKeys.has(selected)) requestKeys.set(selected, crypto.randomUUID());
        data.request_key = requestKeys.get(selected);
        return data;
    }

    async function submit(event) {
        event.preventDefault();
        if (saving || !form.reportValidity()) return;
        $('formError').hidden = true;
        try {
            const payload = payloadForCall();
            saving = true;
            $('desk').inert = true;
            $('submit').disabled = true;
            text('submit', 'در حال ثبت…');
            await api('/calls', payload);
            requestKeys.delete(selected);
            drafts.delete(selected);
            setPanelMessage('در حال دریافت برنامه…');
            if (payload.sales_lead || payload.referral_to) {
                toast('تماس ثبت شد و ارجاع انجام شد.');
                if ($('sentReferrals').open) loadSent();
            } else toast('نتیجهٔ تماس ثبت شد.');
            saving = false;
            if (mode === 'search') {
                openTab('desk', false);
            } else {
                await loadQueue();
            }
        } catch (error) {
            showError(error, 'formError');
        } finally {
            $('desk').inert = false;
            saving = false;
            updateForm();
        }
    }

    let sentRevision = 0;
    async function loadSent(page = 1) {
        const revision = ++sentRevision;
        const list = $('sentList');
        $('sentPages').hidden = true;
        list.replaceChildren(create('small', 'در حال دریافت ارجاع‌ها…'));
        try {
            const response = await request($('sentReferrals').dataset.url + '?page=' + page);
            if (revision !== sentRevision) return;
            list.replaceChildren();
            if (!response.data.length) list.append(create('small', 'هنوز ارجاعی ثبت نکرده‌اید.'));
            for (const item of response.data) {
                const row = create('article', '', 'sd-sent-row');
                const title = create('div', '', 'sd-between');
                const kind = item.kind === 'lead' ? 'فرصت فروش' : item.category_label || 'ارجاع';
                const status = item.status === 'done' ? (item.closed_by_manager ? 'بسته‌شده توسط مدیر فروش' : 'انجام‌شده')
                    : item.overdue ? 'عقب‌افتاده' : item.status === 'new' ? 'در انتظار مدیر فروش'
                    : item.rescheduled ? 'پیگیری مجدد' : 'در انتظار نتیجه';
                const tone = item.status === 'done' ? 'sd-success' : item.overdue ? 'sd-overdue' : '';
                const name = create('strong', item.name);
                if (item.demo) name.append(' ', create('span', 'دمو', 'sd-tag sd-warning'));
                title.append(name, create('span', status, 'sd-tag ' + tone));
                const deadline = item.rescheduled && item.status !== 'done' ? 'پیگیری بعدی ' : 'مهلت ';
                const meta = [kind, item.recipient, item.created, item.due && !item.closed_by_manager ? deadline + item.due : ''].filter(Boolean).join(' · ');
                row.append(title, create('small', meta), create('p', item.summary));
                if (item.result) row.append(create('p', 'نتیجهٔ پیگیری — ' + item.result, 'sd-sent-result'));
                if (item.history?.length) {
                    const history = create('details', '', 'sd-sent-history');
                    history.append(create('summary', 'سوابق پیگیری (' + fa(item.history.length) + ')'));
                    for (const step of item.history) {
                        const info = [step.date, step.note, step.due ? 'پیگیری بعدی ' + step.due : ''];
                        history.append(create('p', info.filter(Boolean).join(' · ')));
                    }
                    row.append(history);
                }
                list.append(row);
            }
            const current = response.current_page;
            $('sentPages').hidden = response.last_page <= 1;
            text('sentPage', `صفحهٔ ${fa(current)} از ${fa(response.last_page)}`);
            $('sentPrev').disabled = current <= 1;
            $('sentNext').disabled = current >= response.last_page;
            $('sentPrev').onclick = () => loadSent(current - 1);
            $('sentNext').onclick = () => loadSent(current + 1);
        } catch (error) {
            if (revision !== sentRevision) return;
            const retry = create('button', 'تلاش دوباره');
            retry.onclick = () => loadSent(page);
            list.replaceChildren(create('small', error.message), retry);
        }
    }

    if ($('newLead')) {
        const dialog = $('leadDialog');
        const leadForm = $('leadForm');
        const phone = leadForm.elements.phone;
        let leadKey;
        $('sentReferrals').ontoggle = () => {
            if ($('sentReferrals').open) loadSent();
            else clearSentAnchor();
        };
        $('newLead').onclick = () => {
            if (!saving) dialog.showModal();
        };
        $('cancelLead').onclick = () => dialog.close();
        dialog.oncancel = event => { if (leadForm.inert) event.preventDefault(); };
        phone.oninput = () => { phone.value = persian(phone.value); };
        leadForm.onsubmit = async event => {
            event.preventDefault();
            if (leadForm.inert || !leadForm.reportValidity()) return;
            $('leadError').hidden = true;
            try {
                const payload = Object.fromEntries(new FormData(leadForm));
                payload.name = payload.name.trim();
                payload.note = payload.note.trim();
                payload.phone = latin(payload.phone).replace(/[\s()-]/g, '');
                if (!payload.name || !payload.note) throw new Error('نام و درخواست مشتری را وارد کنید.');
                if (!/^(?:0|(?:\+|00)?98)?9\d{9}$/.test(payload.phone)) throw new Error('شمارهٔ همراه مشتری معتبر نیست.');
                leadKey ??= crypto.randomUUID();
                payload.request_key = leadKey;
                leadForm.inert = true;
                text('leadSubmit', 'در حال ثبت…');
                await request(leadForm.action, payload);
                leadKey = null;
                leadForm.reset();
                dialog.close();
                toast('فرصت فروش به مدیر فروش ارجاع شد.');
                if ($('sentReferrals').open) loadSent();
            } catch (error) {
                showError(error, 'leadError');
            } finally {
                leadForm.inert = false;
                text('leadSubmit', 'ارسال به مدیر فروش');
            }
        };
    }

    async function loadRecords() {
        const revision = ++recordsRevision;
        $('deskError').hidden = true;
        try {
            const query = new URLSearchParams({page: recordPage, q: latin($('recordSearch').value.trim())});
            const data = await api('/records?' + query);
            if (revision !== recordsRevision) return;
            recordPage = data.page;
            pageButtons('record', data);
            const rows = [...data.surveys, ...(recordPage === 1 ? data.other_calls || [] : [])];
            $('recordEmpty').hidden = rows.length > 0;
            $('recordsBody').replaceChildren();
            for (const row of rows) renderRecord(row);
        } catch (error) {
            if (revision === recordsRevision) showError(error);
        }
    }

    function renderRecord(row) {
        const scores = Object.entries(row.answers || {})
            .filter(([name, value]) => name.endsWith('_score') && value >= 1 && value <= 5)
            .map(([, value]) => Number(value));
        const score = scores.length ? fa((scores.reduce((a, b) => a + b) / scores.length).toFixed(1)) + ' از ۵' : '—';
        const purchase = {purchased: 'خریدار', not_purchased: 'خرید نکرده'}[row.purchase] || (row.url ? 'فرم قدیمی' : '—');
        const tr = create('tr');
        for (const content of [row.name, row.date, labels[row.result] || 'تماس', purchase, score]) {
            tr.append(create('td', content));
        }
        const actions = create('td');
        tr.append(actions);
        $('recordsBody').append(tr);
        const open = row.followup?.status === 'open';
        if (row.url) {
            const link = create('a', open ? 'جزئیات و پیگیری' : 'مشاهدهٔ پاسخ‌ها');
            link.href = row.url;
            link.target = '_blank';
            link.rel = 'noopener';
            actions.append(link);
            return;
        }

        const details = create('tr');
        const cell = create('td', '', 'sd-record-detail');
        cell.colSpan = 6;
        cell.append(create('strong', row.creator), create('p', row.note || 'بدون یادداشت'));
        if (row.followup) {
            const status = open ? 'در انتظار پیگیری' : row.followup.result || 'انجام‌شده';
            cell.append(create('p', row.followup.date + ' · ' + status));
        }
        if (open) {
            const closeForm = create('form', '', 'sd-filters');
            const note = create('input');
            note.type = 'text';
            note.maxLength = 1500;
            note.required = true;
            note.placeholder = 'نتیجهٔ پیگیری';
            note.setAttribute('aria-label', note.placeholder);
            const button = create('button', 'ثبت نتیجهٔ پیگیری');
            closeForm.append(note, button);
            closeForm.onsubmit = async event => {
                event.preventDefault();
                if (button.disabled || !note.value.trim()) return;
                button.disabled = true;
                try {
                    await api('/calls/' + row.call_id + '/close', {result: note.value.trim(), version: row.followup.version});
                    toast('پیگیری بسته شد.');
                    await loadRecords();
                } catch (error) {
                    showError(error);
                    button.disabled = false;
                }
            };
            cell.append(closeForm);
        }
        details.hidden = true;
        details.append(cell);
        $('recordsBody').append(details);
        const toggle = create('button', open ? 'مشاهده و پیگیری' : 'توضیحات');
        toggle.setAttribute('aria-expanded', 'false');
        toggle.onclick = () => {
            details.hidden = !details.hidden;
            toggle.setAttribute('aria-expanded', String(!details.hidden));
        };
        actions.append(toggle);
    }

    function bars(id, items) {
        const max = Math.max(1, ...items.map(([, value]) => value));
        $(id).replaceChildren();
        for (const [label, value] of items) {
            const row = create('div', '', 'sd-bar');
            const bar = create('progress');
            bar.max = max;
            bar.value = value;
            bar.setAttribute('aria-label', label);
            row.append(create('span', label), bar, create('strong', fa(value)));
            $(id).append(row);
        }
    }

    async function charts() {
        const revision = ++reportRevision;
        $('deskError').hidden = true;
        const query = new URLSearchParams({range: $('range').value});
        if ($('reportFrom').value) query.set('from', latin($('reportFrom').value));
        if ($('reportTo').value) query.set('to', latin($('reportTo').value));
        try {
            const data = await api('/reports?' + query);
            if (revision !== reportRevision) return;
            text('reportHint', 'از ' + data.from + ' تا ' + data.to);
            bars('callChart', Object.entries(labels).map(([key, label]) => [label, Number(data.calls[key] || 0)]));
            const reasons = Array.from($('noPurchaseReason').options).filter(option => option.value);
            bars('reasonChart', reasons.map(option => [option.text, Number(data.reasons[option.value] || 0)]));
            text('avg', data.average ? fa(data.average) : '—');
            $('donut').style.setProperty('--score', (data.average || 0) * 20 + '%');
            text('scoreCaption', fa(data.scored) + ' نظرسنجی دارای امتیاز');
            bars('funnel', [
                ['کل تماس‌ها', Object.values(data.calls).reduce((a, b) => a + Number(b), 0)],
                ['نظرسنجی‌ها', data.surveys], ['خریدار', data.buyers], ['بدون خرید', data.non_buyers],
            ]);
        } catch (error) {
            if (revision === reportRevision) showError(error);
        }
    }

    function isSentLink() {
        return location.hash === '#sentReferrals' && Boolean($('sentReferrals'));
    }

    function clearSentAnchor() {
        if (location.hash === '#sentReferrals') history.replaceState(history.state, '', location.pathname + location.search);
    }

    function revealSent() {
        const sent = $('sentReferrals');
        if (!isSentLink()) return;
        if (mode !== 'desk') openTab('desk', false);
        if (sent.open) loadSent();
        else sent.open = true;
        requestAnimationFrame(() => sent.scrollIntoView({block: 'start'}));
    }

    function openTab(name, createPlan = true) {
        if (saving) return;
        if (isSentLink() && (name !== 'desk' || createPlan)) {
            $('sentReferrals').open = false;
            clearSentAnchor();
        }
        remember();
        clearTimeout(searchTimer);
        ++queueRevision;
        ++recordsRevision;
        ++reportRevision;
        setPanelMessage('');
        mode = name;
        $('deskError').hidden = true;
        for (const button of tabs) button.setAttribute('aria-pressed', String(button.dataset.tab === name));
        $('records').hidden = name !== 'records';
        $('reports').hidden = name !== 'reports';
        $('desk').hidden = name !== 'desk' && name !== 'search';
        if (name === 'records') return loadRecords();
        if (name === 'reports') return charts();

        const manual = name === 'search';
        $('queueFilter').hidden = $('planStats').hidden = manual;
        $('queueFilter').value = $('search').value = '';
        $('search').placeholder = manual ? 'نام، شماره یا کد مشتری' : 'نام یا شماره در برنامه';
        $('search').setAttribute('aria-label', $('search').placeholder);
        text('queueTitle', manual ? 'همهٔ مشتریان' : 'نوبت تماس');
        queuePage = 1;
        if (manual) $('search').focus();
        return loadQueue(createPlan);
    }

    for (const [value, label] of Object.entries(labels)) {
        const choice = create('label');
        const input = create('input');
        input.type = 'radio';
        input.name = 'result';
        input.required = true;
        input.value = value;
        choice.dataset.result = value;
        choice.append(input, create('span', label));
        $('resultOptions').append(choice);
    }
    form.onchange = event => {
        if (event.target.name === 'referral_category') {
            fields.referral_to.value = event.target.selectedOptions[0]?.dataset.recipient || '';
            $('formError').hidden = true;
        }
        if (['result', 'purchase_status', 'purchase_timing'].includes(event.target.name)
            || ['schedule', 'salesLead', 'referToColleague'].includes(event.target.id)) {
            $('formError').hidden = true;
            updateForm(event.target.name);
        }
    };
    form.onsubmit = submit;
    for (const button of tabs) button.onclick = () => openTab(button.dataset.tab);
    $('queueFilter').onchange = () => renderList();
    $('search').oninput = () => {
        clearTimeout(searchTimer);
        if (mode === 'desk') return renderList();
        // Clear the previous customer immediately so an old profile cannot receive the next call.
        ++queueRevision;
        remember();
        setPanelMessage('در حال جست‌وجو…');
        $('customerList').replaceChildren();
        $('queuePages').hidden = true;
        queuePage = 1;
        searchTimer = setTimeout(() => loadQueue(), 300);
    };
    $('queuePrev').onclick = () => { queuePage--; loadQueue(); };
    $('queueNext').onclick = () => { queuePage++; loadQueue(); };
    $('newSurvey').onclick = () => openTab('search');
    $('recordFilters').onsubmit = event => { event.preventDefault(); recordPage = 1; loadRecords(); };
    $('recordPrev').onclick = () => { recordPage--; loadRecords(); };
    $('recordNext').onclick = () => { recordPage++; loadRecords(); };
    $('reportFilters').onsubmit = event => { event.preventDefault(); charts(); };
    $('range').onchange = () => { $('reportFrom').value = $('reportTo').value = ''; charts(); };

    for (const input of [fields.due_date, fields.due_time, fields.referral_due, $('reportFrom'), $('reportTo')].filter(Boolean)) {
        const time = input === fields.due_time;
        // The shared picker reads ASCII digits synchronously on the body's focusin event.
        if (!time) input.addEventListener('focusin', () => {
            input.value = latin(input.value);
            window.jalaliDatepicker?.updateOptions({persianDigits: true});
            requestAnimationFrame(() => { input.value = persian(input.value); });
        });
        input.oninput = () => {
            const raw = latin(input.value).replace(/\D/g, '');
            const match = raw.match(time ? /^(\d{0,2})(\d{0,2})/ : /^(\d{0,4})(\d{0,2})(\d{0,2})/);
            input.value = persian(match.slice(1).filter(Boolean).join(time ? ':' : '/'));
        };
        input.addEventListener('change', () => { input.value = persian(input.value); });
    }
    text('todayLabel', new Intl.DateTimeFormat('fa-IR-u-ca-persian', {dateStyle: 'full', timeZone: 'Asia/Tehran'}).format(new Date()));
    // Reviewing the sent list should not generate or update an operator's daily plan.
    openTab('desk', !isSentLink());
    window.addEventListener('hashchange', revealSent);
    revealSent();
})();
