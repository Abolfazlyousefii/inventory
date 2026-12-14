(() => {
    'use strict';

    const find = id => document.getElementById(id);
    const viewNames = ['card', 'customer', 'inbox'];
    const storageKey = 'ariya.seller-card.demo.v1';
    const number = new Intl.NumberFormat('fa-IR', { useGrouping: false });
    const dateTime = new Intl.DateTimeFormat('fa-IR-u-ca-persian', {
        month: 'short', day: 'numeric', hour: '2-digit', minute: '2-digit', timeZone: 'Asia/Tehran',
    });
    const statusLabels = {
        new: 'در انتظار تماس',
        followed: 'پیگیری شده',
        customer: 'تبدیل به مشتری',
    };
    const now = Date.now();
    const sampleLeads = [
        { id: 'sample-1', name: 'مینا احمدی', mobile: '09120000001', shop: 'موبایل باران', city: 'گرگان', topic: 'خرید عمده', created: now - 3600000, status: 'new', note: '', due: '' },
        { id: 'sample-2', name: 'امیر شریفی', mobile: '09120000002', shop: 'موبایل پارس', city: 'ساری', topic: 'استعلام کالا', created: now - 86400000, status: 'followed', note: 'لیست لوازم جانبی ارسال شد.', due: '' },
        { id: 'sample-3', name: 'لیلا نوری', mobile: '09120000003', shop: 'دیجیتال آفتاب', city: 'تهران', topic: 'همکاری فروش', created: now - 172800000, status: 'customer', note: 'اولین سفارش مشتری ثبت شد.', due: '' },
    ];

    let leads = readLeads();
    let activeFilter = 'all';
    let editingLeadId;
    let lastSubmittedId;
    let toastTimer;

    function readLeads() {
        try {
            const existing = JSON.parse(localStorage.getItem(storageKey));
            if (Array.isArray(existing)) return existing;
        } catch {
            // Browsers that disable storage can still try the demo in one tab.
        }
        return structuredClone(sampleLeads);
    }

    function saveLeads() {
        try {
            localStorage.setItem(storageKey, JSON.stringify(leads));
        } catch {
            // Keep the current tab usable when persistence is unavailable.
        }
        renderInbox();
    }

    function digits(value) {
        return value.replace(/[۰-۹]/g, digit => String(digit.charCodeAt(0) - 1776))
            .replace(/[٠-٩]/g, digit => String(digit.charCodeAt(0) - 1632));
    }

    function mobileNumber(value) {
        return digits(value).replace(/[\s()\-]/g, '').replace(/^(?:\+98|0098|98)(?=9)/, '0');
    }

    function viewUrl(view, preview = false) {
        const url = new URL(location.pathname, location.origin);
        url.searchParams.set('view', view);
        if (preview) url.searchParams.set('preview', '1');
        return url;
    }

    function displayView(focus = false) {
        const params = new URLSearchParams(location.search);
        const requested = params.get('view');
        const current = viewNames.includes(requested) ? requested : 'card';
        const publicView = current === 'customer' && params.get('preview') !== '1';

        viewNames.forEach(view => { find(`${view}View`).hidden = view !== current; });
        find('demoNavigation').hidden = publicView;
        document.body.classList.toggle('public-page', publicView);
        find('brandContext').textContent = current === 'customer' ? 'ارتباط با فروش' : 'پنل فروشنده';
        document.querySelectorAll('#demoNavigation a').forEach(link => {
            if (link.dataset.view === current) link.setAttribute('aria-current', 'page');
            else link.removeAttribute('aria-current');
        });

        if (current === 'inbox') renderInbox();
        if (focus) {
            window.scrollTo(0, 0);
            const title = current === 'customer' && !find('requestSuccess').hidden ? 'successTitle' : `${current}Title`;
            find(title).focus({ preventScroll: true });
        }
    }

    function showToast(message) {
        const toast = find('toast');
        toast.textContent = message;
        toast.hidden = false;
        clearTimeout(toastTimer);
        toastTimer = setTimeout(() => { toast.hidden = true; }, 2800);
    }

    function download(href, filename) {
        const link = document.createElement('a');
        link.href = href;
        link.download = filename;
        document.body.append(link);
        link.click();
        link.remove();
    }

    const customerUrl = viewUrl('customer').href;
    const drawQr = window.sellerCardQr(customerUrl);

    function node(tag, label, className) {
        const element = document.createElement(tag);
        if (label) element.textContent = label;
        if (className) element.className = className;
        return element;
    }

    function leadRow(lead) {
        const row = node('tr');
        const person = node('div', '', 'lead-person');
        const initials = lead.name.trim().split(/\s+/).slice(0, 2).map(part => part[0]).join('');
        const initialsIcon = node('span', initials, 'bubble');
        initialsIcon.setAttribute('aria-hidden', 'true');
        const identity = node('div');
        const phone = node('bdi', digits(lead.mobile).replace(/\d/g, digit => number.format(Number(digit))));
        phone.dir = 'ltr';
        const contact = node('small', lead.shop ? `${lead.shop} · ` : '');
        contact.append(phone);
        identity.append(node('strong', lead.name), contact);
        person.append(initialsIcon, identity);

        const open = node('button', 'ثبت پیگیری', 'lead-open button button-line');
        open.type = 'button';
        open.dataset.leadId = lead.id;
        open.setAttribute('aria-label', `ثبت پیگیری ${lead.name}`);

        const status = node('div', '', 'lead-status');
        status.append(node('span', statusLabels[lead.status], `status status-${lead.status}`));
        if (lead.due) {
            const due = new Date(`${lead.due}+03:30`);
            if (!Number.isNaN(due.getTime())) {
                status.append(node('small', `پیگیری ${dateTime.format(due)}`));
            }
        }

        const cells = [person, lead.topic, dateTime.format(lead.created), status, open];
        cells.forEach(value => {
            const cell = node('td');
            cell.append(value);
            row.append(cell);
        });
        return row;
    }

    function renderInbox() {
        const counts = { new: 0, followed: 0, customer: 0 };
        leads.forEach(lead => { counts[lead.status] += 1; });
        find('statNew').textContent = find('newNavCount').textContent = number.format(counts.new);
        find('statFollowed').textContent = number.format(counts.followed);
        find('statCustomer').textContent = number.format(counts.customer);

        const search = digits(find('leadSearch').value.trim().toLocaleLowerCase('fa'));
        const matched = leads.filter(lead => {
            const fields = [lead.name, lead.shop, lead.city, lead.mobile].join(' ').toLocaleLowerCase('fa');
            return (activeFilter === 'all' || lead.status === activeFilter) && digits(fields).includes(search);
        });
        find('leadRows').replaceChildren(...matched.sort((first, second) => second.created - first.created).map(leadRow));
        find('emptyLeads').hidden = matched.length > 0;
    }

    function openLead(leadId) {
        const lead = leads.find(item => item.id === leadId);
        if (!lead) return;

        editingLeadId = lead.id;
        find('leadTitle').textContent = lead.name;
        find('leadMeta').textContent = dateTime.format(lead.created);
        const phone = node('bdi', lead.mobile.replace(/\d/g, digit => number.format(Number(digit))));
        phone.dir = 'ltr';
        const meta = [lead.topic, lead.shop, lead.city].filter(Boolean).map(value => node('span', value));
        find('leadSummary').replaceChildren(phone, ...meta);
        find('followupStatus').value = lead.status;
        find('followupNote').value = lead.note;
        find('followupDate').value = lead.due;
        find('leadDialog').showModal();
    }

    function fieldError(field, errorElement, message) {
        find(errorElement).textContent = message;
        if (message) field.setAttribute('aria-invalid', 'true');
        else field.removeAttribute('aria-invalid');
    }

    find('requestForm').addEventListener('submit', event => {
        event.preventDefault();
        const formData = new FormData(event.currentTarget);
        const name = formData.get('name').trim();
        const mobile = mobileNumber(formData.get('mobile'));
        const nameProblem = name.length < 2;
        const mobileProblem = !/^09[0-9]{9}$/.test(mobile);

        fieldError(find('customerName'), 'nameError', nameProblem ? 'نام و نام خانوادگی را وارد کنید.' : '');
        fieldError(find('customerMobile'), 'mobileError', mobileProblem ? 'شماره همراه ۱۱ رقمی وارد کنید. نمونه ۰۹۱۲۰۰۰۰۰۰۰' : '');
        if (nameProblem || mobileProblem) {
            find(nameProblem ? 'customerName' : 'customerMobile').focus();
            return;
        }

        const existing = leads.find(lead => lead.mobile === mobile);
        const details = {
            name,
            mobile,
            shop: formData.get('shop').trim(),
            city: formData.get('city').trim(),
            topic: formData.get('topic'),
        };

        if (existing) {
            Object.assign(existing, details);
            lastSubmittedId = existing.id;
        } else {
            lastSubmittedId = globalThis.crypto?.randomUUID?.() ?? `lead-${Date.now()}-${Math.random().toString(36).slice(2)}`;
            leads.push({ id: lastSubmittedId, ...details, created: Date.now(), status: 'new', note: '', due: '' });
        }
        saveLeads();
        find('contactContent').hidden = true;
        find('requestSuccess').hidden = false;
        find('successTitle').textContent = existing ? 'درخواست شما به‌روز شد' : 'درخواست شما ثبت شد';
        find('successSummary').textContent = `${name}، درخواست «${details.topic}» در صف پیگیری ثبت شد.`;
        find('successTitle').focus();
    });

    find('newRequest').addEventListener('click', () => {
        find('requestForm').reset();
        find('contactContent').hidden = false;
        find('requestSuccess').hidden = true;
        find('customerName').focus();
    });

    ['Name', 'Mobile'].forEach(field => {
        find(`customer${field}`).addEventListener('input', event => fieldError(event.target, `${field.toLowerCase()}Error`, ''));
    });

    find('markForm').addEventListener('click', event => {
        event.preventDefault();
        find('customerName').focus();
    });

    find('statusFilters').addEventListener('click', event => {
        const selected = event.target.closest('button[data-filter]');
        if (!selected) return;
        activeFilter = selected.dataset.filter;
        find('statusFilters').querySelectorAll('button').forEach(button => button.setAttribute('aria-pressed', String(button === selected)));
        renderInbox();
    });

    find('leadSearch').addEventListener('input', renderInbox);
    find('leadRows').addEventListener('click', event => {
        const button = event.target.closest('[data-lead-id]');
        if (button) openLead(button.dataset.leadId);
    });

    find('followupForm').addEventListener('submit', event => {
        event.preventDefault();
        const lead = leads.find(item => item.id === editingLeadId);
        if (!lead) return;

        const followup = new FormData(event.currentTarget);
        lead.status = followup.get('status');
        lead.note = followup.get('note').trim();
        lead.due = followup.get('due');
        find('leadDialog').close();
        saveLeads();
        const updatedButton = [...find('leadRows').querySelectorAll('[data-lead-id]')].find(button => button.dataset.leadId === lead.id);
        (updatedButton || find('leadSearch')).focus();
        showToast('پیگیری ذخیره شد.');
    });

    document.addEventListener('click', event => {
        const close = event.target.closest('[data-close]');
        if (close) find(close.dataset.close).close();

        const link = event.target.closest('a[data-view]');
        if (!link || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey || event.button !== 0) return;
        event.preventDefault();
        history.pushState(null, '', link.href);
        displayView(true);
        if (link.id === 'inspectLead') openLead(lastSubmittedId);
    });

    window.addEventListener('popstate', () => displayView(true));
    window.addEventListener('storage', event => {
        if (event.key === storageKey || event.key === null) {
            leads = readLeads();
            renderInbox();
        }
    });

    document.querySelectorAll('.portrait img').forEach(image => {
        if (image.complete && image.naturalWidth) image.classList.add('loaded');
        else image.addEventListener('load', () => image.classList.add('loaded'), { once: true });
    });

    document.querySelectorAll('a[data-view]').forEach(link => { link.href = viewUrl(link.dataset.view, link.dataset.view === 'customer'); });
    find('cardLink').href = find('qrFallback').href = customerUrl;
    find('cardLink').textContent = new URL(customerUrl).host;

    drawQr(find('cardQr'), 192);
    drawQr(find('largeQr'), 560);
    find('expandQr').addEventListener('click', () => find('qrDialog').showModal());

    find('copyLink').addEventListener('click', async () => {
        try {
            await navigator.clipboard.writeText(customerUrl);
            showToast('لینک کارت کپی شد.');
        } catch {
            const input = node('textarea');
            input.value = customerUrl;
            input.readOnly = true;
            input.dir = 'ltr';
            input.style.cssText = 'position:fixed;inset:0 auto auto 0;opacity:0;';
            document.body.append(input);
            input.select();
            const copied = document.execCommand('copy');
            input.remove();
            find('copyLink').focus();
            showToast(copied ? 'لینک کارت کپی شد.' : 'لینک کارت را از منوی لینک اختصاصی کپی کنید.');
        }
    });

    find('downloadQr').addEventListener('click', () => {
        const canvas = node('canvas');
        drawQr(canvas, 1000);
        download(canvas.toDataURL('image/png'), 'arya-seller-qr.png');
    });

    find('downloadContact').addEventListener('click', () => {
        const vCard = [
            'BEGIN:VCARD', 'VERSION:3.0', 'N:رضایی;آرمان;;;', 'FN:آرمان رضایی', 'ORG:آریا گستر (نمونه)',
            'TITLE:کارشناس فروش عمده', 'TEL;TYPE=WORK,VOICE:+982100000000', `URL:${customerUrl}`, 'END:VCARD', '',
        ].join('\r\n');
        const href = URL.createObjectURL(new Blob([vCard], { type: 'text/vcard;charset=utf-8' }));
        download(href, 'arya-sales-contact.vcf');
        setTimeout(() => URL.revokeObjectURL(href), 1000);
    });

    displayView();
    renderInbox();
})();
