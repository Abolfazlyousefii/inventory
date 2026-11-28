(() => {
    'use strict';
    const root = document.getElementById('erp-messenger');
    if (!root) return;
    const el = name => root.querySelector(`[data-em="${name}"]`);
    const panel = el('panel'), launch = el('launch'), scroll = el('messages'), messageList = el('message-list');
    const mobile = window.matchMedia('(max-width: 767px)');
    const reducedMotion = window.matchMedia('(prefers-reduced-motion: reduce)');
    const closeDuration = 220;
    const drafts = new Map(), attachments = new Map(), pending = new Map(), sendErrors = new Map(), messages = new Map();
    let previewUrl = null;
    let opened = false, mode = 'list', peer = null, generation = 0, last = null, older = false;
    let count = 0, conversations = [], people = [], peopleLoading = false, peopleError = false, listLoaded = false;
    let peoplePage = 0, peopleMore = false, peopleRequest = 0;
    let timer, searchTimer, closeTimer, readTimer, syncBusy = false, syncAgain = false, readBusy = false, historyBusy = false, sendBusy = false, failures = 0;
    const cap = n => n > 99 ? '99+' : String(n);
    const initial = name => Array.from(name || 'ک')[0];
    const normalize = value => String(value || '').toLocaleLowerCase('fa').replace(/ي/g, 'ی').replace(/ك/g, 'ک');
    const time = (value, day = false) => value ? new Date(value).toLocaleString('fa-IR', day ? {month:'short',day:'numeric',hour:'2-digit',minute:'2-digit'} : {hour:'2-digit',minute:'2-digit'}) : '';
    const endpoint = (name, id) => root.dataset[name].replace(/\/0\/(send|read)$/, `/${id}/$1`);
    const uuid = () => {
        if (window.crypto.randomUUID) return window.crypto.randomUUID();
        const bytes = window.crypto.getRandomValues(new Uint8Array(16)); bytes[6] = (bytes[6] & 15) | 64; bytes[8] = (bytes[8] & 63) | 128;
        const hex = Array.from(bytes, n => n.toString(16).padStart(2, '0')).join('');
        return `${hex.slice(0,8)}-${hex.slice(8,12)}-${hex.slice(12,16)}-${hex.slice(16,20)}-${hex.slice(20)}`;
    };
    async function request(url, data) {
        const controller = new AbortController();
        const multipart = data instanceof FormData;
        const timeout = setTimeout(() => controller.abort(), multipart ? 120000 : 15000);
        try {
            const response = await fetch(url, {credentials:'same-origin', cache:'no-store', signal:controller.signal, headers:{Accept:'application/json', 'X-Requested-With':'XMLHttpRequest', ...(data ? {...(!multipart ? {'Content-Type':'application/json'} : {}),'X-CSRF-TOKEN':document.querySelector('meta[name="csrf-token"]')?.content || ''} : {})}, ...(data ? {method:'POST',body:multipart ? data : JSON.stringify(data)} : {})});
            if (!response.ok || !response.headers.get('content-type')?.includes('application/json')) throw Object.assign(new Error('request failed'), {status:response.status});
            return await response.json();
        } finally { clearTimeout(timeout); }
    }
    const node = (tag, cls, text) => { const n = document.createElement(tag); if (cls) n.className = cls; if (text !== undefined) n.textContent = text; return n; };
    function updateCount(value) {
        count = Number(value) || 0; el('badge').textContent = cap(count); el('badge').hidden = !count;
        el('count').textContent = mode === 'chat' && peer?.position ? `${peer.position} · ${cap(count)} خوانده‌نشده` : count ? `${cap(count)} پیام خوانده‌نشده` : 'پیام‌رسان داخلی سازمان';
        launch.setAttribute('aria-label', `پیام‌رسان، ${cap(count)} پیام خوانده‌نشده`);
    }
    function feedback(text = '') {
        el('error').textContent = text; el('feedback').hidden = !text;
        launch.title = text || 'پیام‌رسان';
    }
    function saveDraft() { if (peer) drafts.set(peer.id, el('body').value); }
    function focusComposer() {
        const body = el('body');
        if (opened && mode === 'chat' && !body.disabled) body.focus({preventScroll:true});
    }
    function updateAttachment() {
        if (previewUrl) URL.revokeObjectURL(previewUrl);
        previewUrl = null;
        const file = peer && attachments.get(peer.id);
        const preview = el('attachment-preview'), thumbnail = el('attachment-thumbnail');
        thumbnail.removeAttribute('src'); preview.hidden = !file;
        if (file) {
            previewUrl = URL.createObjectURL(file); thumbnail.src = previewUrl;
            el('attachment-name').textContent = file.name;
        }
    }
    function setMode(next, person = null) {
        saveDraft(); generation++; mode = next; peer = person; last = null; older = false; messages.clear(); messageList.replaceChildren();
        el('older').hidden = true; el('search').value = ''; resetPeople();
        el('tab-list').setAttribute('aria-pressed', String(next === 'list')); el('tab-people').setAttribute('aria-pressed', String(next === 'people'));
        el('search').placeholder = next === 'people' ? 'جستجوی نام یا سمت کاربران' : 'جستجوی اشخاص و گفتگوها';
        el('chat-view').hidden = next !== 'chat'; el('list-view').hidden = next === 'chat'; el('back').hidden = next === 'list'; el('new').hidden = next !== 'list';
        el('title').textContent = next === 'chat' ? person.name : next === 'people' ? 'گفتگوی جدید' : 'پیام‌رسان';
        el('symbol').hidden = next === 'chat'; el('avatar').hidden = next !== 'chat'; el('avatar').textContent = person ? initial(person.name) : '';
        updateCount(count); updateAttachment();
        if (next === 'chat') { el('body').value = drafts.get(person.id) || ''; messageList.append(node('div','em-empty','در حال دریافت پیام‌ها…')); updateComposer(); focusComposer(); }
        else { renderList(); if (next === 'people') searchPeople(); }
        refresh();
    }
    function renderList() {
        if (!opened || mode === 'chat') return;
        const q = normalize(el('search').value.trim());
        const matches = p => normalize(`${p.name} ${p.position || ''} ${p.last_message || ''}`).includes(q);
        const rows = mode === 'list' ? conversations.filter(matches) : [];
        const seen = new Set(rows.map(p => p.id));
        if (mode === 'people' || q) rows.push(...people.filter(p => !seen.has(p.id)));
        const fragment = document.createDocumentFragment();
        for (const p of rows) {
            const button = node('button',`em-row${p.unread ? ' is-unread' : ''}`); button.type = 'button';
            const info = node('span','em-row-main'); info.append(node('strong','',p.name));
            if (p.position) info.append(node('span','em-position',p.position));
            if (p.last_message !== undefined) info.append(node('span','em-preview',p.last_message));
            const meta = node('span','em-row-meta'); if (p.last_at) meta.append(node('time','em-time',time(p.last_at,true)));
            if (p.unread) meta.append(node('span','em-unread',cap(p.unread)));
            if (!p.last_at) meta.append(node('span','em-chevron','‹'));
            button.append(node('span','em-avatar',initial(p.name)),info,meta); button.addEventListener('click', () => setMode('chat',p)); fragment.append(button);
        }
        if (peopleLoading) fragment.append(node('div','em-empty','در حال جستجو…'));
        else if (peopleError) { const retry = node('button','em-more','جستجو ناموفق بود؛ تلاش مجدد'); retry.type = 'button'; retry.addEventListener('click',() => searchPeople(peoplePage > 0)); fragment.append(retry); }
        else if (peopleMore) { const more = node('button','em-more','نمایش کاربران بیشتر'); more.type = 'button'; more.addEventListener('click',() => searchPeople(true)); fragment.append(more); }
        else if (!rows.length) fragment.append(node('div','em-empty',!listLoaded && mode === 'list' ? 'در حال دریافت گفتگوها…' : mode === 'list' && !q ? 'هنوز گفتگویی ندارید. از بخش کاربران INV گفتگوی جدیدی شروع کنید.' : 'کاربری یافت نشد.'));
        el('list').replaceChildren(fragment);
    }
    function resetPeople() {
        clearTimeout(searchTimer); peopleRequest++; people = []; peoplePage = 0; peopleMore = false; peopleError = false; peopleLoading = false;
    }
    async function searchPeople(append = false) {
        if (!opened || mode === 'chat' || (append && peopleLoading)) return;
        const epoch = generation, query = el('search').value.trim(), sequence = ++peopleRequest, page = append ? peoplePage + 1 : 1;
        const current = () => epoch === generation && sequence === peopleRequest && query === el('search').value.trim();
        peopleLoading = true; peopleError = false; renderList();
        try {
            const data = await request(`${root.dataset.people}?${new URLSearchParams({q:query,page})}`);
            if (current()) {
                people = append ? [...new Map([...people, ...data.people].map(person => [person.id, person])).values()] : data.people;
                peoplePage = page; peopleMore = !!data.has_more;
            }
        }
        catch { if (current()) peopleError = true; }
        finally { if (current()) { peopleLoading = false; renderList(); } }
    }
    function nearBottom() { return scroll.scrollHeight - scroll.scrollTop - scroll.clientHeight < 65; }
    function renderMessages(items, prepend = false, forceBottom = false, initial = false) {
        const atBottom = nearBottom(), oldHeight = scroll.scrollHeight, oldTop = scroll.scrollTop;
        const existing = new Map([...messageList.querySelectorAll('[data-message-id]')].map(row => [Number(row.dataset.messageId), row]));
        const layoutTop = row => messageList.offsetTop + row.offsetTop;
        // Layout offsets exclude the entrance transform, so animation never moves the scroll anchor.
        const anchor = [...existing.values()].find(row => layoutTop(row) + row.offsetHeight > oldTop);
        const anchorOffset = anchor ? layoutTop(anchor) : null;
        for (const m of items) messages.set(m.id,m);
        const arrivals = [];
        if (messages.size) messageList.querySelector('.em-empty')?.remove();
        let cursor = messageList.firstElementChild;
        for (const m of [...messages.values()].sort((a,b) => a.id-b.id)) {
            let row = existing.get(m.id);
            const stamp = time(m.created_at,true) + (m.mine ? (m.read_at ? ' · خوانده شد' : ' · ارسال شد') : '');
            if (!row) {
                row = node('article', `em-message${m.mine ? ' is-mine' : ''}`); row.dataset.messageId = m.id;
                if (m.image) {
                    const link = node('a','em-image-link'); link.href = m.image.url; link.target = '_blank'; link.rel = 'noopener noreferrer'; link.setAttribute('aria-label','نمایش تصویر در اندازه اصلی');
                    const image = node('img','em-chat-image'); image.alt = 'تصویر پیام'; image.decoding = 'async'; image.loading = 'lazy';
                    // Reserve the final space before download so polls and history do not jump.
                    const width = Math.max(1,Number(m.image.width) || 1), height = Math.max(1,Number(m.image.height) || 1);
                    const scale = Math.min(1,240/width,220/height); image.width = Math.max(1,Math.round(width*scale)); image.height = Math.max(1,Math.round(height*scale));
                    image.style.aspectRatio = `${width} / ${height}`; image.src = m.image.url;
                    const retry = node('button','em-image-retry','بارگذاری مجدد تصویر'); retry.type = 'button'; retry.hidden = true;
                    image.addEventListener('error',() => { retry.hidden = false; }); image.addEventListener('load',() => { retry.hidden = true; });
                    retry.addEventListener('click',() => { retry.hidden = true; image.src = m.image.url; });
                    link.append(image); row.append(link,retry);
                }
                const body = node('p','',m.body); body.hidden = !m.body; row.append(body,node('small','',stamp));
                if (!prepend && !initial) arrivals.push(row);
            } else {
                const body = row.querySelector('p'); if (body.textContent !== m.body) body.textContent = m.body; body.hidden = !m.body;
                if (row.lastElementChild.textContent !== stamp) row.lastElementChild.textContent = stamp;
            }
            // Keep existing nodes mounted; polls and receipts must not restart their motion.
            if (row !== cursor) messageList.insertBefore(row,cursor);
            cursor = row.nextElementSibling;
        }
        if (!messages.size) messageList.replaceChildren(node('div','em-empty','هنوز پیامی ارسال نشده است.'));
        el('older').hidden = !older;
        if (forceBottom || (!prepend && atBottom)) scroll.scrollTop = scroll.scrollHeight;
        else if (anchor) scroll.scrollTop = oldTop + layoutTop(anchor) - anchorOffset;
        else if (prepend) scroll.scrollTop = oldTop + scroll.scrollHeight - oldHeight;
        if (!reducedMotion.matches) arrivals.forEach((row,index) => {
            row.style.setProperty('--em-enter-delay', `${Math.min(index,4) * 24}ms`);
            const cleanup = () => { row.classList.remove('em-arriving'); row.style.removeProperty('--em-enter-delay'); };
            row.addEventListener('animationend',cleanup,{once:true});
            row.addEventListener('animationcancel',cleanup,{once:true});
            row.classList.add('em-arriving');
        });
        queueRead();
    }
    function updateComposer() {
        if (!peer) return;
        const job = pending.get(peer.id); el('body').disabled = peer.can_send === false;
        el('send').disabled = sendBusy || peer.can_send === false;
        el('attach').disabled = !!job || sendBusy || peer.can_send === false;
        el('remove-image').disabled = !!job || sendBusy || peer.can_send === false;
        el('send-label').textContent = sendBusy ? (job?.image ? 'در حال ارسال تصویر…' : 'در حال ارسال…') : job ? 'تلاش مجدد' : 'ارسال';
        const error = peer.can_send === false ? 'ارسال پیام به این کاربر در حال حاضر مجاز نیست.' : job && !sendBusy ? 'ارسال تأیید نشد؛ برای جلوگیری از تکرار، دوباره تلاش کنید.' : sendErrors.get(peer.id) || '';
        el('send-error').textContent = error; el('send-error').hidden = !error;
    }
    function schedule() { clearTimeout(timer); if (!document.hidden) timer = setTimeout(refresh, failures ? Math.min(60000, 5000 * 2 ** Math.min(failures,4)) : opened ? 5000 : 30000); }
    async function refresh() {
        clearTimeout(timer); if (document.hidden) return;
        if (syncBusy || readBusy) { syncAgain = true; return; }
        syncBusy = true; const epoch = generation, isChat = opened && mode === 'chat' && peer; const params = new URLSearchParams();
        if (opened) params.set('list','1');
        if (isChat) { params.set('peer',peer.id); if (last !== null) params.set('after',last); }
        try {
            const data = await request(`${root.dataset.sync}?${params}`);
            if (epoch !== generation) return;
            failures = 0; feedback(); updateCount(data.count);
            if (data.conversations) { conversations = data.conversations; listLoaded = true; renderList(); }
            if (isChat) {
                const first = last === null; peer = {...peer,...data.peer}; updateCount(count);
                if (first) older = data.has_more;
                if (data.messages.length) last = data.messages[data.messages.length-1].id; else if (first) last = 0;
                let changed = first || data.messages.length > 0;
                for (const [id, value] of Object.entries(data.receipts || {})) { const m = messages.get(Number(id)); if (m && !m.read_at) { m.read_at = value; changed = true; } }
                if (changed) renderMessages(data.messages,false,first,first); else queueRead();
                updateComposer(); if (!first && data.has_more) syncAgain = true;
            }
        } catch { if (epoch === generation) { failures++; feedback('ارتباط با پیام‌رسان برقرار نیست.'); } }
        finally { syncBusy = false; if (syncAgain) { syncAgain = false; if (!readBusy) refresh(); else schedule(); } else schedule(); }
    }
    async function loadOlder() {
        if (!peer || historyBusy || !messages.size) return;
        const epoch = generation; historyBusy = true; el('older').disabled = true;
        try { const data = await request(`${root.dataset.sync}?${new URLSearchParams({peer:peer.id,before:Math.min(...messages.keys())})}`); if (epoch !== generation) return; older = data.has_more; renderMessages(data.messages,true); }
        catch { if (epoch === generation) feedback('دریافت پیام‌های قدیمی ناموفق بود. دوباره تلاش کنید.'); }
        finally { historyBusy = false; el('older').disabled = false; }
    }
    function queueRead() { clearTimeout(readTimer); if (opened && mode === 'chat' && !document.hidden) readTimer = setTimeout(markVisible,180); }
    async function markVisible() {
        if (!opened || mode !== 'chat' || !peer || document.hidden || readBusy || syncBusy || document.querySelector('.modal.show, #notifPanel[aria-hidden="false"]')) return;
        const bounds = scroll.getBoundingClientRect();
        const ids = [...messageList.querySelectorAll('[data-message-id]')].filter(n => { const m = messages.get(Number(n.dataset.messageId)), r = n.getBoundingClientRect(); return m && !m.mine && !m.read_at && r.bottom > bounds.top && r.top < bounds.bottom; }).map(n => Number(n.dataset.messageId)).slice(0,100);
        if (!ids.length) return;
        const epoch = generation, id = peer.id; readBusy = true;
        try { const data = await request(endpoint('read',id),{ids}); if (epoch === generation) { ids.forEach(id => { if (messages.has(id)) messages.get(id).read_at = true; }); updateCount(data.count); } }
        catch { if (epoch === generation) feedback('ثبت خواندن پیام ناموفق بود.'); }
        finally { readBusy = false; if (epoch === generation || syncAgain) { syncAgain = false; refresh(); } }
    }
    async function send(event) {
        event.preventDefault(); if (!peer || sendBusy || peer.can_send === false) return;
        const id = peer.id; let job = pending.get(id);
        // Focus synchronously, while the click/keyboard gesture is still active on mobile.
        focusComposer();
        if (!job) {
            const body = el('body').value.trim(), image = attachments.get(id); if (!body && !image) return;
            if (body.length > el('body').maxLength) { sendErrors.set(id,'متن پیام بیش از حد طولانی است.'); updateComposer(); return; }
            job = {body,client_id:uuid(), ...(image ? {image} : {})}; pending.set(id,job);
            attachments.delete(id); updateAttachment();
            // The pending message owns its text and retry ID; the composer owns the next draft.
            el('body').value = ''; drafts.delete(id);
        }
        sendErrors.delete(id); sendBusy = true; updateComposer();
        try {
            let payload = job;
            if (job.image) { payload = new FormData(); payload.append('body',job.body); payload.append('client_id',job.client_id); payload.append('image',job.image); }
            const data = await request(endpoint('send',id),payload); pending.delete(id);
            if (opened && peer?.id === id) renderMessages([data.message],false,true);
        } catch (error) {
            if ([403,409,413,422].includes(error.status)) {
                pending.delete(id); sendErrors.set(id,error.status === 413 ? 'حجم تصویر بیش از حد مجاز سرور است.' : 'ارسال پیام مجاز نیست یا متن یا تصویر معتبر نیست.');
                if (job.image) attachments.set(id,job.image);
                // Recover a rejected message without discarding text typed while it was sending.
                const current = opened && peer?.id === id;
                const nextDraft = current ? el('body').value : drafts.get(id) || '';
                const recovered = [job.body,nextDraft].filter(Boolean).join('\n');
                drafts.set(id,recovered); if (current) { el('body').value = recovered; updateAttachment(); }
            }
        } finally { sendBusy = false; updateComposer(); refresh(); }
    }
    function viewport() {
        const vv = window.visualViewport; if (!vv) return;
        const inset = Math.max(0, window.innerHeight - vv.height - vv.offsetTop);
        root.style.setProperty('--em-viewport',`${vv.height}px`); root.style.setProperty('--em-keyboard',`${inset}px`); panel.classList.toggle('is-keyboard',inset > 80 || vv.height < window.innerHeight - 80);
    }
    function position() {
        const base = 18; let bottom = base;
        for (const bar of document.querySelectorAll('.sc-bulk-toolbar,.cd-toolbar,.mobile-nav,.fixed-bottom,.sticky-bottom')) {
            const r = bar.getBoundingClientRect(); if (r.width && r.height && r.left < 100 && r.bottom >= window.innerHeight - 100 && getComputedStyle(bar).visibility !== 'hidden') bottom = Math.max(bottom, window.innerHeight - r.top + 12);
        }
        root.style.setProperty('--em-bottom',`max(${bottom}px, calc(env(safe-area-inset-bottom) + 12px))`);
    }
    function mobileState() {
        document.body.classList.toggle('em-mobile-open',opened && mobile.matches);
        const backdrop = el('backdrop');
        if (opened && mobile.matches) {
            if (backdrop.hidden) { backdrop.hidden = false; backdrop.getBoundingClientRect(); }
            backdrop.classList.add('is-open'); panel.setAttribute('aria-modal','true');
        } else {
            backdrop.classList.remove('is-open'); panel.removeAttribute('aria-modal');
            if (!mobile.matches || panel.hidden) backdrop.hidden = true;
        }
    }
    function open() {
        if (opened) return;
        clearTimeout(closeTimer); opened = true; panel.hidden = false; panel.inert = false;
        launch.setAttribute('aria-expanded','true');
        // Commit the closed geometry before transitioning, including the first opening.
        panel.getBoundingClientRect(); panel.classList.add('is-open');
        mobileState(); setMode('list'); el('close').focus({preventScroll:true});
    }
    function close() {
        if (!opened) return;
        saveDraft(); opened = false; generation++; peer = null; updateAttachment(); panel.classList.remove('is-open'); panel.inert = true;
        const finish = () => { if (!opened) { panel.hidden = true; panel.inert = false; el('backdrop').hidden = true; } };
        launch.setAttribute('aria-expanded','false'); mobileState(); launch.focus({preventScroll:true});
        if (reducedMotion.matches) finish(); else closeTimer = setTimeout(finish,closeDuration);
        refresh();
    }
    launch.addEventListener('click', () => { if (opened) close(); else { panel.inert = false; open(); } });
    el('close').addEventListener('click',close); el('backdrop').addEventListener('click',close); el('back').addEventListener('click',() => setMode('list')); el('new').addEventListener('click',() => setMode('people'));
    el('tab-list').addEventListener('click',() => { if (mode !== 'list') setMode('list'); }); el('tab-people').addEventListener('click',() => { if (mode !== 'people') setMode('people'); });
    el('retry').addEventListener('click',() => { if (mode === 'people' || (mode === 'list' && el('search').value.trim())) searchPeople(); refresh(); });
    el('search').addEventListener('input',() => { resetPeople(); renderList(); if (mode === 'people' || el('search').value.trim()) searchTimer = setTimeout(() => searchPeople(),300); });
    el('older').addEventListener('click',loadOlder); scroll.addEventListener('scroll',queueRead,{passive:true}); el('compose').addEventListener('submit',send);
    el('attach').addEventListener('click',() => el('image-input').click());
    el('image-input').addEventListener('change',() => {
        const input = el('image-input'), file = input.files[0]; input.value = '';
        if (!file || !peer || el('attach').disabled) return;
        if (!['image/jpeg','image/png','image/webp','image/gif'].includes(file.type) || file.size > 8*1024*1024 || !file.size) {
            sendErrors.set(peer.id,'فقط تصویر JPG، PNG، WebP یا GIF تا ۸ مگابایت مجاز است.'); updateComposer(); focusComposer(); return;
        }
        attachments.set(peer.id,file); sendErrors.delete(peer.id); updateAttachment(); updateComposer(); focusComposer();
    });
    el('remove-image').addEventListener('click',() => { if (!peer) return; attachments.delete(peer.id); updateAttachment(); focusComposer(); });
    el('send').addEventListener('mousedown',event => { if (event.button === 0) event.preventDefault(); });
    el('body').addEventListener('keydown',event => { if (event.key === 'Enter' && !event.shiftKey && !event.isComposing && event.keyCode !== 229) { event.preventDefault(); el('compose').requestSubmit(); } });
    document.addEventListener('visibilitychange',() => { if (document.hidden) { clearTimeout(timer); clearTimeout(readTimer); } else refresh(); });
    window.addEventListener('online',refresh); window.addEventListener('offline',() => feedback('ارتباط قطع شده است.'));
    window.addEventListener('resize',() => { viewport(); position(); mobileState(); }); window.visualViewport?.addEventListener('resize',viewport); window.visualViewport?.addEventListener('scroll',viewport);
    document.addEventListener('show.bs.modal',close);
    const notification = document.getElementById('notifPanel');
    if (notification && window.MutationObserver) new MutationObserver(() => { if (notification.getAttribute('aria-hidden') === 'false') close(); }).observe(notification,{attributes:true,attributeFilter:['aria-hidden']});
    document.addEventListener('keydown',event => { if (!opened) return; if (event.key === 'Escape') close(); if (event.key === 'Tab' && mobile.matches) { const focusable = [...panel.querySelectorAll('button,input,textarea,[tabindex="0"]')].filter(n => !n.disabled && n.getClientRects().length); if (event.shiftKey && document.activeElement === focusable[0]) { event.preventDefault(); focusable.at(-1)?.focus(); } else if (!event.shiftKey && document.activeElement === focusable.at(-1)) { event.preventDefault(); focusable[0]?.focus(); } } });
    // Page-level bulk action bars can appear after initial rendering.
    const bars = document.querySelectorAll('.sc-bulk-toolbar,.cd-toolbar,.mobile-nav,.fixed-bottom,.sticky-bottom');
    if (window.ResizeObserver) { const observer = new ResizeObserver(position); bars.forEach(bar => observer.observe(bar)); }
    viewport(); position(); refresh();
})();
