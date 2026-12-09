<div id="erp-messenger" data-notify-user="{{ auth('web')->id() }}" data-sync="{{ route('messenger.sync', [], false) }}" data-people="{{ route('messenger.people', [], false) }}" data-send="{{ route('messenger.send', ['peer' => 0], false) }}" data-read="{{ route('messenger.read', ['peer' => 0], false) }}" data-groups="{{ route('messenger.groups.create', [], false) }}" data-delete-chat="{{ route('messenger.conversation.delete', ['peer' => 0], false) }}" data-edit="{{ route('messenger.edit', ['message' => 0], false) }}" data-delete="{{ route('messenger.delete', ['message' => 0], false) }}" data-forward="{{ route('messenger.forward', ['message' => 0], false) }}" data-pin="{{ route('messenger.pin', ['message' => 0], false) }}" dir="rtl">
    <button type="button" class="em-launch" data-em="launch" aria-label="پیام‌رسان" aria-expanded="false" aria-controls="em-panel">
        <svg width="25" height="25" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linejoin="round" aria-hidden="true"><path d="M21 11.5a8.5 8.5 0 0 1-8.5 8.5H4l2-4.5A8.5 8.5 0 1 1 21 11.5Z"/><path d="M8 10h9M8 14h6" stroke-linecap="round"/></svg>
        <span class="em-badge" data-em="badge" hidden></span>
    </button>
    <div class="em-backdrop" data-em="backdrop" hidden></div>
    <section id="em-panel" class="em-panel" data-em="panel" role="dialog" aria-labelledby="em-title" hidden>
        <header class="em-header">
            <button type="button" data-em="back" aria-label="بازگشت به گفتگوها" hidden><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M4 12h15m-6-6 6 6-6 6"/></svg></button>
            <span class="em-header-symbol" data-em="symbol" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"><path d="M20 11a8 8 0 0 1-8 8H4l2-4a8 8 0 1 1 14-4Z"/><path d="M9 10h6m-6 4h4"/></svg></span>
            <span class="em-avatar" data-em="avatar" hidden></span>
            <div class="em-heading"><strong id="em-title" data-em="title">پیام‌رسان</strong><small data-em="count" aria-live="polite"></small></div>
            <a href="{{ route('profile.edit', [], false) }}" data-em="profile-link" aria-label="پروفایل کاربری" title="پروفایل کاربری" class="em-header-profile"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" aria-hidden="true"><circle cx="12" cy="8" r="4"/><path d="M4 20v-1a8 8 0 0 1 16 0v1"/></svg></a>
            <button type="button" data-em="delete-chat" aria-label="حذف گفتگو برای من" title="حذف گفتگو برای من" hidden><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M3 6h18M9 6V3h6v3M6 6l1 15h10l1-15M10 10v7m4-7v7"/></svg></button>
            <button type="button" data-em="group-info" aria-label="مدیریت گروه" title="مدیریت گروه" hidden><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round"><circle cx="12" cy="12" r="9"/><path d="M12 11v5m0-8h.01"/></svg></button>
            <button type="button" data-em="close" aria-label="بستن پیام‌رسان" title="بستن"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" aria-hidden="true"><path d="m6 6 12 12M18 6 6 18"/></svg></button>
        </header>
        <div class="em-feedback" data-em="feedback" role="status" hidden><span data-em="error"></span><button type="button" data-em="retry">تلاش مجدد</button></div>
        <div class="em-list-view" data-em="list-view">
            <div class="em-list-tools">
                <div class="em-shortcuts" data-em="shortcuts">
                    <button type="button" data-em="create-group"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round"><circle cx="9" cy="8" r="3"/><path d="M3 19v-2a6 6 0 0 1 12 0v2M17 5a3 3 0 0 1 0 6m2 3v6m-3-3h6"/></svg>گروه جدید</button>
                    <button type="button" data-em="new"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M20 11a8 8 0 0 1-8 8H4l2-4a8 8 0 1 1 14-4ZM12 8v6m-3-3h6"/></svg>گفتگوی جدید</button>
                </div>
                <label class="em-search"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" aria-hidden="true"><circle cx="10.5" cy="10.5" r="6.5"/><path d="m16 16 4 4"/></svg><input type="search" data-em="search" aria-label="جستجوی اشخاص و گفتگوها" placeholder="جستجوی اشخاص و گفتگوها" maxlength="100" autocomplete="off"></label>
            </div>
            <div class="em-scroll em-list" data-em="list" aria-live="polite"></div>
        </div>
        <div class="em-chat-view" data-em="chat-view" hidden>
            <div class="em-pinned-bar" data-em="pinned-bar" hidden>
                <button type="button" class="em-pinned-jump" data-em="pinned-jump" aria-label="رفتن به پیام سنجاق‌شده"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m15 3 6 6-4 1-3 5v3l-8-8h3l5-3 1-4ZM3 21l6-6"/></svg><span><strong>پیام سنجاق‌شده</strong><small data-em="pinned-text"></small></span></button>
                <button type="button" class="em-pinned-remove" data-em="pinned-remove" aria-label="برداشتن سنجاق" title="برداشتن سنجاق">×</button>
            </div>
            <button type="button" data-em="unread-jump" class="em-unread-jump" hidden style="margin:6px 12px;min-height:36px;flex-shrink:0;background:var(--app-surface);color:var(--app-primary);border:1px solid var(--app-border);border-radius:10px;font-size:.8rem">نمایش پیام‌های خوانده‌نشده</button>
            <div class="em-scroll em-messages" data-em="messages" tabindex="0" aria-label="تاریخچه گفتگو">
                <button type="button" data-em="older" hidden>پیام‌های قدیمی‌تر</button>
                <div data-em="message-list"></div>
            </div>
            <div class="em-send-error" data-em="send-error" role="alert" hidden></div>
            <div class="em-reply-draft" data-em="reply-draft" hidden>
                <div><strong data-em="reply-name"></strong><span data-em="reply-text"></span></div>
                <button type="button" data-em="cancel-reply" aria-label="لغو پاسخ">×</button>
            </div>
            <div class="em-attachment-preview" data-em="attachment-preview" hidden>
                <img data-em="attachment-thumbnail" alt="پیش‌نمایش تصویر">
                <div><strong data-em="attachment-name"></strong><small>تصویر آماده ارسال</small></div>
                <button type="button" data-em="remove-image" aria-label="حذف تصویر" title="حذف تصویر">×</button>
            </div>
            <form class="em-compose" data-em="compose">
                <input type="file" data-em="image-input" accept="image/jpeg,image/png,image/webp,image/gif" hidden>
                <button type="button" class="em-attach" data-em="attach" aria-label="افزودن تصویر" title="افزودن تصویر (حداکثر ۸ مگابایت)"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="3" y="3" width="18" height="18" rx="3"/><circle cx="8.5" cy="8.5" r="1.5"/><path d="m3 17 5-5 4 4 4-6 5 5"/></svg></button>
                <textarea data-em="body" aria-label="متن پیام" placeholder="پیام خود را بنویسید…" rows="2" maxlength="4000"></textarea>
                <button type="submit" data-em="send"><span data-em="send-label">ارسال</span><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m3 11 18-8-8 18-3-7-7-3Zm7 3L21 3"/></svg></button>
            </form>
        </div>
        <section class="em-action-sheet" data-em="sheet" role="dialog" aria-modal="true" aria-labelledby="em-sheet-title" hidden>
            <header class="em-sheet-header"><div><small>پیام‌رسان داخلی</small><h3 id="em-sheet-title" data-em="sheet-title"></h3></div><button type="button" data-em="sheet-close" aria-label="بستن تنظیمات">×</button></header>
            <div class="em-sheet-error" data-em="sheet-error" role="alert" hidden></div>
            <div class="em-sheet-content" data-em="sheet-content"></div>
        </section>
    </section>
</div>

{{-- Keep markup and runtime in one Blade view so static-cache mismatches cannot break initialization. --}}
@verbatim
<style>
/* Group info only: keep this styling beside the widget so cached messenger.css cannot undo it. */
#erp-messenger .em-group-summary { display:grid; justify-items:center; gap:8px; padding:20px 12px 16px; text-align:center; border:1px solid var(--app-border); border-radius:16px; background:var(--app-accent-soft); color:var(--app-text); }
#erp-messenger .em-group-summary > .em-avatar { width:80px; height:80px; border-radius:50%; font-size:1.8rem; background:var(--app-surface); border:3px solid var(--app-surface); box-shadow:0 2px 8px #0001; }
#erp-messenger .em-group-name { font-size:1.12rem; font-weight:750; max-width:100%; overflow-wrap:anywhere; line-height:1.6; }
#erp-messenger .em-group-meta { display:flex; align-items:center; justify-content:center; flex-wrap:wrap; gap:7px; font-size:.76rem; color:var(--app-text-soft); }
#erp-messenger .em-group-role { display:inline-block; border-radius:99px; padding:3px 9px; background:var(--app-surface); color:var(--app-primary); font-weight:650; }
#erp-messenger .em-group-photo-actions { display:flex; flex-wrap:wrap; justify-content:center; gap:6px; width:100%; padding-top:5px; }
#erp-messenger .em-group-photo-actions button { min-height:40px; font-size:.76rem; padding:7px 10px; max-width:100%; }
#erp-messenger .em-group-photo-note { font-size:.74rem; color:var(--app-text-soft); line-height:1.6; }
#erp-messenger .em-group-info-card { display:grid; gap:10px; min-width:0; border:1px solid var(--app-border); border-radius:14px; padding:12px; background:var(--app-surface); }
#erp-messenger .em-group-info-card > h4 { margin:0; color:var(--app-text); font-size:.88rem; font-weight:750; line-height:1.6; }
#erp-messenger .em-group-info-card .em-field { font-size:.76rem; color:var(--app-text-soft); }
#erp-messenger .em-group-info-card > .em-secondary { justify-self:end; min-height:38px; }
#erp-messenger .em-group-info-card .em-group-rules { border:0; border-radius:0; }
#erp-messenger .em-group-info-card .em-group-rule { padding:10px 0; }
#erp-messenger .em-group-info-card .em-rule-toggle { margin:0; }
#erp-messenger .em-group-member-list { display:grid; min-width:0; }
#erp-messenger .em-group-member-list .em-member-row { border:0; border-radius:0; padding:10px 0; gap:9px; flex-wrap:wrap; min-height:54px; }
#erp-messenger .em-group-member-list .em-member-row + .em-member-row { border-top:1px solid var(--app-border); }
#erp-messenger .em-group-member-list .em-avatar { width:40px; height:40px; border-radius:50%; flex-shrink:0; }
#erp-messenger .em-group-member-list .em-member-info { flex:1 1 100px; }
#erp-messenger .em-group-member-list .em-member-actions { display:flex; gap:4px; flex-wrap:wrap; justify-content:flex-end; max-width:100%; }
#erp-messenger .em-group-member-list .em-member-actions button { min-height:36px; padding:5px 8px; font-size:.7rem; }
#erp-messenger .em-group-member-list .em-member-actions .em-danger-text { color:var(--app-danger); }
#erp-messenger .em-group-member-list .em-member-role { color:var(--app-primary); font-weight:650; }
#erp-messenger .em-group-info-card .em-sheet-note { padding:0; border:0; background:transparent; font-size:.74rem; }
#erp-messenger .em-group-photo-actions [hidden], #erp-messenger .em-group-summary [hidden] { display:none!important; }
#erp-messenger .em-group-info-card button:focus-visible, #erp-messenger .em-group-summary button:focus-visible { outline:2px solid var(--app-primary); outline-offset:2px; }
@media (pointer:coarse) { #erp-messenger .em-group-member-list .em-member-actions button, #erp-messenger .em-group-photo-actions button { min-height:44px; } }
</style>
@endverbatim
@verbatim
<script id="erp-messenger-runtime">
(() => {
    'use strict';
    const root = document.getElementById('erp-messenger');
    if (!root || root.dataset.emVersion === '24' || root.dataset.emVersion === '24-loading') return;
    const el = name => root.querySelector(`[data-em="${name}"]`);
    // The profile control is a normal link; no removed profile-button listener.
    root.dataset.emVersion = '24-loading';
    const missing = ['panel', 'launch', 'messages', 'message-list', 'pinned-jump', 'pinned-remove', 'sheet-close', 'create-group', 'group-info', 'close', 'backdrop', 'back', 'new', 'retry', 'search', 'older', 'compose', 'attach', 'image-input', 'cancel-reply', 'remove-image', 'send', 'body', 'unread-jump'].filter(name => !el(name));
    if (missing.length) {
        root.dataset.emVersion = '24-incomplete-widget';
        console.error('Messenger: missing widget controls:', missing.join(', '));
        const launcher = el('launch');
        if (launcher) launcher.addEventListener('click', () => window.alert('فایل‌های پیام‌رسان هماهنگ نیستند. لطفاً با پشتیبانی تماس بگیرید.'));
        return;
    }
    const panel = el('panel'), launch = el('launch'), scroll = el('messages'), messageList = el('message-list');
    const mobile = window.matchMedia('(max-width: 767px)');
    const reducedMotion = window.matchMedia('(prefers-reduced-motion: reduce)');
    const closeDuration = 220;
    const drafts = new Map(), attachments = new Map(), pending = new Map(), sendErrors = new Map(), messages = new Map();
    let messagePopup = null, imageViewer = null, oldest = null, pinned = null;
    const forwardRetries = new Map();
    const hiddenMessages = new Set(), replyDrafts = new Map(), seenUnread = new Map();
    let previewUrl = null, sheetEpoch = 0, sheetReturn = null, sheetBusy = false, knownOffset = 0;
    let avatarRuns = [], avatarFrame = 0;
    let opened = false, mode = 'list', peer = null, generation = 0, last = null, older = false;
    let count = 0, conversations = [], people = [], peopleLoading = false, peopleError = false, listLoaded = false;
    let peoplePage = 0, peopleMore = false, peopleRequest = 0;
    let timer, searchTimer, closeTimer, readTimer, syncBusy = false, syncAgain = false, readBusy = false, historyBusy = false, sendBusy = false, failures = 0;
    const canDelete = message => !message.deleted && (!message.delete_until || Date.now() < Date.parse(message.delete_until));
    const cap = n => n > 99 ? '99+' : String(n);
    const initial = name => Array.from(name || 'ک')[0];
    const normalize = value => String(value || '').toLocaleLowerCase('fa').replace(/ي/g, 'ی').replace(/ك/g, 'ک');
    const time = (value, day = false) => value ? new Date(value).toLocaleString('fa-IR', day ? {month:'short',day:'numeric',hour:'2-digit',minute:'2-digit'} : {hour:'2-digit',minute:'2-digit'}) : '';
    const endpoint = (name, id) => root.dataset[name].replace(/\/0\/(send|read|delete-chat)$/, `/${id}/$1`);
    const uuid = () => {
        if (window.crypto.randomUUID) return window.crypto.randomUUID();
        const bytes = window.crypto.getRandomValues(new Uint8Array(16)); bytes[6] = (bytes[6] & 15) | 64; bytes[8] = (bytes[8] & 63) | 128;
        const hex = Array.from(bytes, n => n.toString(16).padStart(2, '0')).join('');
        return `${hex.slice(0,8)}-${hex.slice(8,12)}-${hex.slice(12,16)}-${hex.slice(16,20)}-${hex.slice(20)}`;
    };
    async function request(url, data) {
        const controller = new AbortController();
        const multipart = data instanceof FormData;
        const timeout = setTimeout(() => controller.abort(), multipart || url.endsWith('/forward') ? 120000 : 15000);
        try {
            const response = await fetch(url, {credentials:'same-origin', cache:'no-store', signal:controller.signal, headers:{Accept:'application/json', 'X-Requested-With':'XMLHttpRequest', ...(data ? {...(!multipart ? {'Content-Type':'application/json'} : {}),'X-CSRF-TOKEN':document.querySelector('meta[name="csrf-token"]')?.content || ''} : {})}, ...(data ? {method:'POST',body:multipart ? data : JSON.stringify(data)} : {})});
            if (!response.ok || !response.headers.get('content-type')?.includes('application/json')) throw Object.assign(new Error('request failed'), {status:response.status});
            return await response.json();
        } finally { clearTimeout(timeout); }
    }
    const node = (tag, cls, text) => { const n = document.createElement(tag); if (cls) n.className = cls; if (text !== undefined) n.textContent = text; return n; };
    const actionUrl = (name,id) => root.dataset[name].replace(/\/0\//, `/${id}/`);
    function button(label, fn, cls = '') { const b = node('button',cls,label); b.type = 'button'; b.addEventListener('click',fn); return b; }
    function avatar(target, person) {
        const key = `${person?.avatar || ''}|${person?.name || ''}|${person?.group_id || ''}`;
        if (target.dataset.avatarKey === key) return;
        target.dataset.avatarKey = key; target.textContent = person?.group_id ? 'گ' : initial(person?.name);
        if (person?.avatar) { const img = node('img','em-avatar-photo'); img.alt = ''; img.src = person.avatar; img.addEventListener('error',() => img.remove()); target.append(img); }
    }
    function updateCount(value) {
        count = Number(value) || 0; el('badge').textContent = cap(count); el('badge').hidden = !count;
        const details = mode === 'chat' ? [peer?.official_name !== peer?.name ? peer?.official_name : null, peer?.position].filter(Boolean) : [];
        const relevant = mode === 'chat' ? Number(peer?.unread || 0) : count;
        el('count').textContent = [...details, relevant ? `${cap(relevant)} پیام خوانده‌نشده` : 'پیام‌رسان داخلی سازمان'].join(' · ');
        root.dataset.messengerUnread = String(count);
        launch.setAttribute('aria-label', `پیام‌رسان، ${cap(count)} پیام خوانده‌نشده`);
    }
    function feedback(text = '') {
        el('error').textContent = text; el('feedback').hidden = !text;
        launch.title = text || 'پیام‌رسان';
    }
    function saveDraft() { if (peer) drafts.set(peer.id, el('body').value); }
    function focusComposer() {
        const body = el('body');
        if (opened && mode === 'chat' && el('sheet').hidden && !messagePopup && !imageViewer && !body.disabled) body.focus({preventScroll:true});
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
    function quoteText(reply) { return reply.available === false ? 'پیام در دسترس نیست' : reply.body || (reply.image ? 'تصویر' : 'پیام'); }
    function updateReplyDraft() {
        const reply = peer && replyDrafts.get(peer.id); el('reply-draft').hidden = !reply;
        if (reply) { el('reply-name').textContent = `پاسخ به ${reply.name || 'پیام'}`; el('reply-text').textContent = quoteText(reply); }
    }
    function chooseReply(id) {
        const m = messages.get(id); if (!m || m.deleted || hiddenMessages.has(id) || !peer || peer.can_send === false) return;
        replyDrafts.set(peer.id,{id,name:m.mine ? 'شما' : m.sender?.name || peer.name,body:m.body,image:!!m.image});
        hideMessageMenu(false); updateReplyDraft(); focusComposer();
    }
    function updateQuote(row, m) {
        let quote = row.querySelector('.em-quote');
        if (!m.reply || m.deleted) { quote?.remove(); return; }
        const signature = JSON.stringify(m.reply); if (quote?.dataset.signature === signature) return;
        if (!quote) { quote = node('div','em-quote'); row.querySelector('.em-sender-header').after(quote); }
        quote.dataset.signature = signature;
        quote.replaceChildren(node('strong','',m.reply.available === false ? 'پاسخ به پیام' : m.reply.name || 'پاسخ به پیام'),node('span','',quoteText(m.reply)));
    }
    function setMode(next, person = null) {
        captureVisible();
        closeImageViewer(false); hideMessageMenu(false); hideSheet(false); saveDraft(); generation++; knownOffset = 0; mode = next; peer = person; last = null; oldest = null; older = false; messages.clear(); avatarRuns = []; messageList.replaceChildren(); pinned = null; renderPin();
        el('older').hidden = true; el('unread-jump').hidden = true; el('search').value = ''; resetPeople();
        el('shortcuts').hidden = next !== 'list';
        el('search').placeholder = next === 'people' ? 'جستجوی نام یا سمت کاربران' : 'جستجوی اشخاص و گفتگوها';
        el('chat-view').hidden = next !== 'chat'; el('list-view').hidden = next === 'chat'; el('back').hidden = next === 'list'; if (el('profile-link')) el('profile-link').hidden = next === 'chat'; updateChatDelete();
        el('title').textContent = next === 'chat' ? person.name : next === 'people' ? 'گفتگوی جدید' : 'پیام‌رسان';
        el('symbol').hidden = next === 'chat'; el('avatar').hidden = next !== 'chat'; avatar(el('avatar'),person); el('group-info').hidden = !person?.group_id;
        updateCount(count); updateAttachment(); updateReplyDraft();
        if (next === 'chat') { el('body').value = drafts.get(person.id) || ''; messageList.append(node('div','em-empty','در حال دریافت پیام‌ها…')); updateComposer(); focusComposer(); }
        else { renderList(); if (next === 'people') searchPeople(); }
        refresh();
    }
    function renderList() {
        if (!opened || mode === 'chat') return;
        const q = normalize(el('search').value.trim());
        const matches = p => normalize(`${p.name} ${p.official_name || ''} ${p.position || ''} ${p.last_message || ''}`).includes(q);
        const rows = mode === 'list' ? conversations.filter(p => !p.hidden_chat && matches(p)) : conversations.filter(p => p.hidden_chat && matches(p));
        const seen = new Set(rows.map(p => p.id));
        if (mode === 'people' || q) rows.push(...people.filter(p => !seen.has(p.id)));
        const fragment = document.createDocumentFragment();
        for (const p of rows) {
            const button = node('button',`em-row${p.unread ? ' is-unread' : ''}`); button.type = 'button';
            const info = node('span','em-row-main'); info.append(node('strong','',p.name));
            if (p.official_name && p.official_name !== p.name) info.append(node('span','em-position',p.official_name));
            if (p.position) info.append(node('span','em-position',p.position));
            if (p.last_message !== undefined) info.append(node('span','em-preview',p.last_message));
            const meta = node('span','em-row-meta'); if (p.last_at) meta.append(node('time','em-time',time(p.last_at,true)));
            if (p.unread) meta.append(node('span','em-unread',cap(p.unread)));
            if (!p.last_at) meta.append(node('span','em-chevron','‹'));
            const photo = node('span','em-avatar'); avatar(photo,p); button.append(photo,info,meta); button.addEventListener('click', () => setMode('chat',p)); fragment.append(button);
        }
        if (peopleLoading) fragment.append(node('div','em-empty','در حال جستجو…'));
        else if (peopleError) { const retry = node('button','em-more','جستجو ناموفق بود؛ تلاش مجدد'); retry.type = 'button'; retry.addEventListener('click',() => searchPeople(peoplePage > 0)); fragment.append(retry); }
        else if (peopleMore) { const more = node('button','em-more','نمایش کاربران بیشتر'); more.type = 'button'; more.addEventListener('click',() => searchPeople(true)); fragment.append(more); }
        else if (!rows.length) fragment.append(node('div','em-empty',!listLoaded && mode === 'list' ? 'در حال دریافت گفتگوها…' : mode === 'list' && !q ? 'هنوز گفتگویی ندارید. گفتگوی جدیدی شروع کنید.' : 'کاربری یافت نشد.'));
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
    function updateReceipt(receipt, message) {
        receipt.hidden = !message.mine || !!message.deleted;
        if (receipt.hidden) return;
        // Outgoing group read_at is supplied only when all eligible recipients have read.
        const read = !!message.read_at, state = read ? 'read' : 'sent';
        if (receipt.dataset.state === state) return;
        receipt.dataset.state = state; receipt.title = read ? 'خوانده شد' : 'ارسال شد'; receipt.setAttribute('aria-label',receipt.title);
        const svg = document.createElementNS('http://www.w3.org/2000/svg','svg');
        svg.setAttribute('viewBox','0 0 22 16'); svg.setAttribute('aria-hidden','true');
        for (const d of (read ? ['M2 8l4 4L15 3','M10 12l9-9'] : ['M6 8l4 4L19 3'])) {
            const path = document.createElementNS(svg.namespaceURI,'path'); path.setAttribute('d',d); svg.append(path);
        }
        receipt.replaceChildren(svg);
    }
    function canPin() { return !!peer && (!peer.group_id || (peer.can_pin ?? (peer.admin || peer.members_can_pin))); }
    function renderPin() {
        const bar = el('pinned-bar'); if (!bar) return;
        bar.hidden = !pinned || mode !== 'chat';
        el('pinned-text').textContent = pinned ? pinned.body || (pinned.image ? 'تصویر' : 'پیام') : '';
        el('pinned-remove').hidden = !canPin();
    }
    async function jumpToPin() {
        if (!pinned || !peer) return;
        const id = pinned.id, epoch = generation;
        for (let i = 0; i < 10 && older && !messages.has(id) && epoch === generation && !historyBusy; i++) {
            const previous = oldest; await loadOlder(); if (oldest === previous) break;
        }
        if (epoch !== generation || pinned?.id !== id) return;
        const row = messageList.querySelector(`[data-message-id="${id}"]`);
        if (!row) { feedback(older ? 'برای مشاهده پیام سنجاق‌شده دوباره تلاش کنید.' : 'پیام سنجاق‌شده در دسترس نیست.'); return; }
        row.scrollIntoView({block:'nearest',behavior:reducedMotion.matches ? 'auto' : 'smooth'});
        row.classList.remove('em-pin-highlight'); void row.offsetWidth; row.classList.add('em-pin-highlight');
        setTimeout(() => row.classList.remove('em-pin-highlight'),1400);
    }
    el('pinned-jump').addEventListener('click',jumpToPin);
    el('pinned-remove').addEventListener('click',async () => {
        if (!pinned || !canPin()) return;
        const epoch = generation, id = pinned.id, control = el('pinned-remove'); control.disabled = true;
        try { const data = await request(actionUrl('pin',id),{pinned:false}); if (epoch === generation) { pinned = data.pinned; renderPin(); } }
        catch (error) { if (epoch === generation) feedback(sheetFailure(error)); }
        finally { control.disabled = false; refresh(); }
    });
    // Keep one photo per consecutive sender run without replacing message nodes or changing scroll anchors.
    function rebuildAvatarRuns() {
        avatarRuns = []; let run = null;
        for (const row of messageList.querySelectorAll('[data-message-id]')) {
            const m = messages.get(Number(row.dataset.messageId));
            const photo = row.querySelector('.em-sender-avatar');
            if (!m?.group || m.mine || m.deleted || !photo) { run = null; continue; }
            const sender = m.sender?.id ?? `message-${m.id}`;
            if (run?.sender === sender) {
                run.photo.hidden = true; run.photo.replaceChildren(); delete run.photo.dataset.avatarKey;
                run.last = row; run.photo = photo; run.person = m.sender;
            }
            else { run = {sender,first:row,last:row,photo,person:m.sender}; avatarRuns.push(run); }
            photo.hidden = false; photo.style.transform = ''; photo.style.pointerEvents = 'none';
        }
        for (const run of avatarRuns) avatar(run.photo,run.person);
    }
    function positionSenderAvatars() {
        if (!opened || mode !== 'chat' || !avatarRuns.length) return;
        const bottom = scroll.getBoundingClientRect().bottom - 6;
        for (const {first,last,photo} of avatarRuns) {
            const end = last.getBoundingClientRect().bottom;
            // Stick to the viewport bottom, but never leave the sender's own run.
            const start = first.getBoundingClientRect().top;
            const offset = Math.min(0, Math.max(start + photo.offsetHeight - end, bottom - end));
            const transform = offset < 0 ? `translateY(${offset}px)` : '';
            if (photo.style.transform !== transform) photo.style.transform = transform;
        }
    }
    function scheduleSenderAvatars() {
        if (avatarFrame) return;
        avatarFrame = requestAnimationFrame(() => { avatarFrame = 0; positionSenderAvatars(); });
    }
    function renderMessages(items, prepend = false, forceBottom = false, initial = false) {
        captureVisible();
        const atBottom = nearBottom(), oldHeight = scroll.scrollHeight, oldTop = scroll.scrollTop;
        const existing = new Map([...messageList.querySelectorAll('[data-message-id]')].map(row => [Number(row.dataset.messageId), row]));
        const layoutTop = row => messageList.offsetTop + row.offsetTop;
        // Layout offsets exclude the entrance transform, so animation never moves the scroll anchor.
        for (const m of items) {
            if (m.hidden || m.deleted) hiddenMessages.add(m.id);
            if (hiddenMessages.has(m.id)) continue;
            const old = messages.get(m.id);
            if (!old || (m.revision || 0) >= (old.revision || 0)) messages.set(m.id,{...m,read_at:m.group && m.mine ? (m.read_at || null) : (m.read_at || old?.read_at || null)});
        }
        const anchor = [...existing.values()].find(row => !hiddenMessages.has(Number(row.dataset.messageId)) && layoutTop(row) + row.offsetHeight > oldTop);
        const anchorOffset = anchor ? layoutTop(anchor) : null;
        for (const id of hiddenMessages) {
            if (!messages.has(id) && !existing.has(id)) continue;
            if (messagePopup?.id === id) hideMessageMenu(false);
            if (imageViewer?.id === id) closeImageViewer(false);
            messages.delete(id); existing.get(id)?.remove(); existing.delete(id);
        }
        if (pinned && (hiddenMessages.has(pinned.id) || messages.get(pinned.id)?.deleted)) { pinned = null; renderPin(); }
        const draft = peer && replyDrafts.get(peer.id);
        if (draft && (hiddenMessages.has(draft.id) || messages.get(draft.id)?.deleted)) { replyDrafts.delete(peer.id); updateReplyDraft(); }
        // Remove stale quoted text immediately when the referenced message becomes unavailable locally.
        for (const m of messages.values()) if (m.reply) {
            const target = messages.get(m.reply.id);
            if (hiddenMessages.has(m.reply.id) || target?.deleted) m.reply = {id:m.reply.id,available:false};
            else if (target && m.reply.available !== false) m.reply = {...m.reply,body:target.body,image:!!target.image};
        }
        const arrivals = [];
        if (messages.size) messageList.querySelector('.em-empty')?.remove();
        let cursor = messageList.firstElementChild;
        for (const m of [...messages.values()].sort((a,b) => a.id-b.id)) {
            let row = existing.get(m.id);
            const stamp = time(m.created_at,true) + (m.edited && !m.deleted ? ' · ویرایش‌شده' : '');
            if (!row) {
                row = node('article', `em-message${m.mine ? ' is-mine' : ''}${m.group && !m.mine ? ' em-group-incoming' : ''}`); row.dataset.messageId = m.id;
                if (m.image && !m.deleted) {
                    const link = button('',() => openImageViewer(m.id),'em-image-link'); link.setAttribute('aria-label','نمایش تصویر در اندازه اصلی');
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
                const sender = node('div','em-sender-header'); sender.hidden = true;
                const photo = node('span','em-avatar em-sender-avatar'); photo.setAttribute('aria-hidden','true');
                sender.append(photo,node('span','em-sender')); row.prepend(sender);
                const forwarded = node('div','em-forward-label'); forwarded.append(menuIcon('forward'),node('span','em-forward-author')); row.insertBefore(forwarded,sender.nextSibling);
                const body = node('p','',m.body); body.hidden = !m.body;
                const footer = node('div','em-message-footer'), stampEl = node('small','',stamp);
                const receipt = node('span','em-receipt'); receipt.setAttribute('role','img');
                const actions = button('⋯',() => messageActions(m.id),'em-message-action'); actions.setAttribute('aria-label','عملیات پیام'); actions.setAttribute('aria-haspopup','dialog'); actions.setAttribute('aria-expanded','false'); actions.title = 'عملیات پیام';
                footer.append(stampEl,receipt,actions); row.append(body,footer);
                if (!prepend && !initial) arrivals.push(row);
            }
            const body = row.querySelector('p'), text = m.body;
            if (body.textContent !== text) body.textContent = text;
            body.hidden = !text;
            row.querySelector('.em-message-action').hidden = !!m.deleted || (!m.mine && !m.body && !m.image);
            const forwardLabel = row.querySelector('.em-forward-label');
            forwardLabel.hidden = !m.forwarded || !!m.deleted;
            forwardLabel.querySelector('.em-forward-author').textContent = m.forwarded_from_name ? `ارسال‌شده از ${m.forwarded_from_name}` : 'ارسال‌شده از گفتگوی دیگر';
            updateQuote(row,m);
            updateReceipt(row.querySelector('.em-receipt'),m);
            const senderHeader = row.querySelector('.em-sender-header'); senderHeader.hidden = !m.group || m.mine || !!m.deleted;
            if (!senderHeader.hidden) {
                const sender = senderHeader.querySelector('.em-sender');
                const senderName = m.sender?.official_name && m.sender.official_name !== m.sender.name ? `${m.sender.name} (${m.sender.official_name})` : m.sender?.name || 'کاربر';
                if (sender.textContent !== senderName) sender.textContent = senderName;
            }
            if (row.querySelector('.em-message-footer small').textContent !== stamp) row.querySelector('.em-message-footer small').textContent = stamp;
            // Keep existing nodes mounted; polls and receipts must not restart their motion.
            if (row !== cursor) messageList.insertBefore(row,cursor);
            cursor = row.nextElementSibling;
        }
        if (!messages.size) messageList.replaceChildren(node('div','em-empty','هنوز پیامی ارسال نشده است.'));
        rebuildAvatarRuns();
        el('older').hidden = !older;
        if (forceBottom || (!prepend && atBottom)) scroll.scrollTop = scroll.scrollHeight;
        else if (anchor) scroll.scrollTop = oldTop + layoutTop(anchor) - anchorOffset;
        else if (prepend) scroll.scrollTop = oldTop + scroll.scrollHeight - oldHeight;
        if (!reducedMotion.matches) arrivals.forEach((row,index) => {
            row.style.setProperty('--em-enter-delay', `${Math.min(index,4) * 24}ms`);
            const cleanup = () => { row.classList.remove('em-arriving'); row.style.removeProperty('--em-enter-delay'); scheduleSenderAvatars(); };
            row.addEventListener('animationend',cleanup,{once:true});
            row.addEventListener('animationcancel',cleanup,{once:true});
            row.classList.add('em-arriving');
        });
        positionSenderAvatars(); scheduleSenderAvatars(); positionMessageMenu(); queueRead();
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
    function updateUnreadJump() {
        const id = peer?.oldest_unread_id;
        const row = id ? messageList.querySelector(`[data-message-id="${id}"]`) : null;
        const bounds = scroll.getBoundingClientRect();
        const rect = row?.getBoundingClientRect();
        el('unread-jump').hidden = mode !== 'chat' || !peer?.unread || !id || Boolean(rect && rect.bottom > bounds.top && rect.top < bounds.bottom);
    }
    async function jumpToUnread() {
        if (!peer || historyBusy || syncBusy || readBusy) { queueRead(); return; }
        const id = peer.oldest_unread_id, epoch = generation;
        if (!id) return;
        let row = messageList.querySelector(`[data-message-id="${id}"]`);
        if (!row) {
            historyBusy = true; el('unread-jump').disabled = true;
            try {
                const data = await request(`${root.dataset.sync}?${new URLSearchParams({peer:peer.id,from_unread:'1'})}`);
                if (epoch !== generation) return;
                peer = {...peer,...data.peer}; updateCount(data.count);
                messages.clear(); messageList.replaceChildren(); knownOffset = 0;
                last = data.messages.at(-1)?.id ?? 0; oldest = data.messages[0]?.id ?? null;
                older = oldest !== null && oldest > 1;
                renderMessages(data.messages,false,false,true);
                row = messageList.querySelector(`[data-message-id="${peer.oldest_unread_id}"]`);
            } catch { if (epoch === generation) feedback('دریافت پیام‌های خوانده‌نشده ناموفق بود.'); }
            finally { historyBusy = false; el('unread-jump').disabled = false; }
        }
        if (epoch !== generation) return;
        row?.scrollIntoView({block:'start', behavior:'instant'});
        updateUnreadJump(); queueRead();
    }
    el('unread-jump').addEventListener('click',jumpToUnread);
    function schedule() { clearTimeout(timer); if (!document.hidden) timer = setTimeout(refresh, failures ? Math.min(60000, 5000 * 2 ** Math.min(failures,4)) : opened ? 5000 : 30000); }
    async function refresh() {
        clearTimeout(timer); if (document.hidden) return;
        if (syncBusy || readBusy || historyBusy) { syncAgain = true; schedule(); return; }
        syncBusy = true; const epoch = generation, isChat = opened && mode === 'chat' && peer; const params = new URLSearchParams();
        if (opened) params.set('list','1');
        if (isChat) { params.set('peer',peer.id); if (last !== null) {
            params.set('after',last);
            const ids = [...messages.keys()].sort((a,b) => a-b), recent = ids.slice(-50), history = ids.slice(0,-50);
            if (knownOffset >= history.length) knownOffset = 0;
            const batch = [...history.slice(knownOffset,knownOffset+100),...recent]; knownOffset += 100;
            if (batch.length) params.set('known',batch.map(id => `${id}:${messages.get(id).revision || 0}:${messages.get(id).read_at ? 1 : 0}`).join(','));
        } }
        try {
            const data = await request(`${root.dataset.sync}?${params}`);
            if (epoch !== generation) return;
            failures = 0; feedback();
            const changedCount = count !== Number(data.count);
            updateCount(data.count);
            if (changedCount) document.dispatchEvent(new CustomEvent('erp:notifications-refresh'));
            if (data.conversations) { const changedList = !listLoaded || JSON.stringify(conversations) !== JSON.stringify(data.conversations); conversations = data.conversations; listLoaded = true; if (changedList) renderList(); }
            if (isChat) {
                const first = last === null; for (const id of data.hidden_ids || []) hiddenMessages.add(Number(id)); peer = {...peer,...data.peer}; pinned = data.pinned || null; renderPin(); updateCount(count); el('title').textContent = peer.name; avatar(el('avatar'),peer); el('group-info').hidden = !peer.group_id; updateChatDelete();
                if (first) older = data.has_more;
                if (data.messages.length) { last = data.messages[data.messages.length-1].id; oldest = oldest === null ? data.messages[0].id : Math.min(oldest,data.messages[0].id); } else if (first) last = 0;
                const updates = (data.updates || []).filter(m => { const old = messages.get(m.id); return !old || (m.revision || 0) > (old.revision || 0) || (!!m.read_at !== !!old.read_at) || JSON.stringify(m.sender) !== JSON.stringify(old.sender); });
                let changed = first || data.messages.length > 0 || updates.length > 0 || (data.hidden_ids || []).length > 0;
                for (const m of messages.values()) {
                    const sender = data.sender_updates?.[m.sender?.id];
                    if (sender && JSON.stringify(m.sender) !== JSON.stringify(sender)) { m.sender = sender; changed = true; }
                }
                for (const [id, reply] of Object.entries(data.reply_updates || {})) { const m = messages.get(Number(id)); if (m && JSON.stringify(m.reply) !== JSON.stringify(reply)) { m.reply = reply; changed = true; } }
                for (const [id, value] of Object.entries(data.receipts || {})) { const m = messages.get(Number(id)); if (m && !m.read_at) { m.read_at = value; changed = true; } }
                if (changed) renderMessages([...updates,...data.messages],false,first,first); else queueRead();
                updateUnreadJump(); updateComposer(); if (!first && data.has_more) syncAgain = true;
            }
        } catch (error) { if (epoch === generation) { if (isChat && error.status === 403) { setMode('list'); feedback('دسترسی به این گفتگو پایان یافته است.'); } else { if (error.status === 401 || error.status === 403) { updateCount(0); } failures++; feedback('ارتباط با پیام‌رسان برقرار نیست.'); } } }
        finally { syncBusy = false; queueRead(); if (syncAgain) { syncAgain = false; if (!readBusy) refresh(); else schedule(); } else schedule(); }
    }
    async function loadOlder() {
        if (!peer || historyBusy || oldest === null) return;
        const epoch = generation; historyBusy = true; el('older').disabled = true;
        try { const data = await request(`${root.dataset.sync}?${new URLSearchParams({peer:peer.id,before:oldest})}`); if (epoch !== generation) return; older = data.has_more; if (data.messages.length) oldest = data.messages[0].id; renderMessages(data.messages,true); }
        catch { if (epoch === generation) feedback('دریافت پیام‌های قدیمی ناموفق بود. دوباره تلاش کنید.'); }
        finally { historyBusy = false; el('older').disabled = false; }
    }
    // Capture visibility at the moment it occurs, not when the delayed write runs.
    // A scroll, send, or conversation switch must not lose a read already observed.
    function captureVisible() {
        if (!opened || mode !== 'chat' || !peer || !el('sheet').hidden || messagePopup || imageViewer || document.hidden || document.querySelector('.modal.show, #notifPanel[aria-hidden="false"]')) return;
        const bounds = scroll.getBoundingClientRect();
        if (bounds.height <= 0 || bounds.width <= 0 || panel.hidden || panel.inert) return;
        for (const row of messageList.querySelectorAll('[data-message-id]')) {
            const id = Number(row.dataset.messageId), m = messages.get(id);
            if (!m || m.mine || m.deleted || m.read_at || hiddenMessages.has(id)) continue;
            const r = row.getBoundingClientRect();
            if (r.height <= 0 || r.bottom <= bounds.top || r.top >= bounds.bottom) continue;
            if (!seenUnread.has(peer.id)) seenUnread.set(peer.id,new Set());
            seenUnread.get(peer.id).add(id);
        }
    }
    function queueRead() {
        captureVisible();
        const wasHidden = el('unread-jump').hidden;
        updateUnreadJump();
        if (wasHidden !== el('unread-jump').hidden) captureVisible();
        if (!readTimer && seenUnread.size && !document.hidden) readTimer = setTimeout(markVisible,180);
    }
    async function markVisible() {
        readTimer = null;
        if (document.hidden) return;
        captureVisible();
        if (!seenUnread.size) return;
        if (readBusy || syncBusy || historyBusy) { queueRead(); return; }
        const id = peer && seenUnread.has(peer.id) ? peer.id : seenUnread.keys().next().value;
        const batch = seenUnread.get(id), ids = [...batch].slice(0,100);
        if (!ids.length) { seenUnread.delete(id); queueRead(); return; }
        const epoch = generation; readBusy = true; let succeeded = false;
        try {
            const data = await request(endpoint('read',id),{ids});
            succeeded = true;
            for (const mid of ids) batch.delete(mid);
            if (!batch.size) seenUnread.delete(id);
            const remaining = data.peer_unread;
            if (Number.isSafeInteger(remaining)) conversations = conversations.map(p => p.id === id ? {...p,unread:remaining} : p);
            if (peer?.id === id && mode === 'chat') {
                ids.forEach(mid => { if (messages.has(mid)) messages.get(mid).read_at = true; });
                if (Number.isSafeInteger(remaining)) peer.unread = remaining;
                else if (epoch === generation) peer.unread = Math.max(0,Number(peer.unread || 0)-ids.length);
                if ('oldest_unread_id' in data) peer.oldest_unread_id = data.oldest_unread_id;
                else if (!peer.unread) peer.oldest_unread_id = null;
                updateUnreadJump();
            }
            updateCount(data.count); renderList();
        } catch (error) {
            // Access may have been revoked; do not keep submitting a forbidden batch.
            if (error.status === 401 || error.status === 403) { seenUnread.delete(id); }
            if (peer?.id === id) feedback('ثبت خواندن پیام ناموفق بود.');
        } finally {
            readBusy = false; syncAgain = false;
            if (succeeded) { queueRead(); refresh(); }
            else schedule(); // Transient failures retry on the regular poll, not a tight loop.
        }
    }
    async function send(event) {
        event.preventDefault(); if (!peer || sendBusy || peer.can_send === false) return;
        const id = peer.id; let job = pending.get(id);
        // Focus synchronously, while the click/keyboard gesture is still active on mobile.
        focusComposer();
        if (!job) {
            const body = el('body').value.trim(), image = attachments.get(id); if (!body && !image) return;
            if (body.length > el('body').maxLength) { sendErrors.set(id,'متن پیام بیش از حد طولانی است.'); updateComposer(); return; }
            const reply = replyDrafts.get(id);
            job = {body,client_id:uuid(), ...(image ? {image} : {}), ...(reply ? {reply_to_id:reply.id} : {})}; pending.set(id,job);
            attachments.delete(id); replyDrafts.delete(id); updateAttachment(); updateReplyDraft();
            // The pending message owns its text and retry ID; the composer owns the next draft.
            el('body').value = ''; drafts.delete(id);
        }
        sendErrors.delete(id); sendBusy = true; updateComposer();
        try {
            let payload = job;
            if (job.image) { payload = new FormData(); payload.append('body',job.body); payload.append('client_id',job.client_id); payload.append('image',job.image); if (job.reply_to_id) payload.append('reply_to_id',job.reply_to_id); }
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
    function hideSheet(restore = true) {
        if (el('sheet').hidden) return;
        sheetEpoch++; sheetBusy = false; el('sheet').removeAttribute('aria-busy'); el('sheet').hidden = true; el('sheet').classList.remove('em-sheet-compact'); el('sheet-content').replaceChildren();
        for (const target of [panel.querySelector('.em-header'),el('list-view'),el('chat-view')]) target.inert = false;
        if (restore) { if (mode === 'chat') focusComposer(); else if (sheetReturn?.isConnected && sheetReturn.getClientRects().length) sheetReturn.focus({preventScroll:true}); else focusComposer(); }
        sheetReturn = null; queueRead();
    }
    function showSheet(title) {
        hideMessageMenu(false);
        if (el('sheet').hidden) sheetReturn = document.activeElement;
        sheetEpoch++; sheetBusy = false; el('sheet').removeAttribute('aria-busy'); el('sheet-title').textContent = title; el('sheet-content').replaceChildren(); sheetError();
        el('sheet').hidden = false;
        for (const target of [panel.querySelector('.em-header'),el('list-view'),el('chat-view')]) target.inert = true;
        el('sheet-close').focus({preventScroll:true}); return {content:el('sheet-content'),epoch:sheetEpoch};
    }
    function sheetError(text = '') { el('sheet-error').textContent = text; el('sheet-error').hidden = !text; }
    function field(label, input) { const wrapper = node('label','em-field'); wrapper.append(node('span','',label),input); return wrapper; }
    function textInput(value = '', max = 100) { const input = node('input'); input.type = 'text'; input.value = value; input.maxLength = max; return input; }
    function sheetFailure(error) { return error.status === 403 ? 'دسترسی به این عملیات مجاز نیست.' : error.status === 409 ? 'پیام تغییر کرده است؛ تنظیمات را ببندید و دوباره تلاش کنید.' : error.status === 422 ? 'اطلاعات معتبر نیست یا محدودیت عملیات رعایت نشده است.' : 'عملیات انجام نشد. دوباره تلاش کنید.'; }
    async function sheetWork(epoch, work, success) {
        if (sheetBusy || epoch !== sheetEpoch) return;
        sheetBusy = true; sheetError(); el('sheet').setAttribute('aria-busy','true');
        try { const data = await work(); if (epoch === sheetEpoch) success(data); }
        catch (error) { if (epoch === sheetEpoch) sheetError(sheetFailure(error)); }
        finally { if (epoch === sheetEpoch) { sheetBusy = false; el('sheet').removeAttribute('aria-busy'); } refresh(); }
    }
    function closeImageViewer(restore = true) {
        const state = imageViewer; if (!state) return;
        imageViewer = null;
        state.dialog.close(); state.dialog.remove();
        if (restore) focusComposer(); queueRead();
    }
    function openImageViewer(id) {
        const message = messages.get(id);
        if (!message?.image || message.deleted || hiddenMessages.has(id)) return;
        hideMessageMenu(false); closeImageViewer(false);
        const dialog = node('dialog','em-image-viewer'); dialog.setAttribute('aria-label','نمایش تصویر');
        const header = node('div','em-viewer-header'); header.append(node('strong','','نمایش تصویر'));
        const close = button('×',() => closeImageViewer(),'em-viewer-close'); close.setAttribute('aria-label','بستن تصویر'); header.append(close);
        const canvas = node('div','em-viewer-canvas'), img = node('img'); img.alt = 'تصویر پیام'; img.decoding = 'async';
        const status = node('div','em-viewer-status','در حال دریافت تصویر…');
        const retry = button('تلاش مجدد',() => { status.textContent = 'در حال دریافت تصویر…'; status.hidden = false; retry.hidden = true; img.src = message.image.url; },'em-secondary'); retry.hidden = true;
        img.addEventListener('load',() => { status.hidden = true; retry.hidden = true; });
        img.addEventListener('error',() => { status.textContent = 'دریافت تصویر ناموفق بود.'; status.hidden = false; retry.hidden = false; });
        canvas.append(img,status,retry); dialog.append(header,canvas); root.append(dialog); imageViewer = {id,dialog};
        dialog.addEventListener('cancel',event => { event.preventDefault(); closeImageViewer(); });
        dialog.addEventListener('click',event => { if (event.target === dialog) { const rect = dialog.getBoundingClientRect(); if (event.clientX < rect.left || event.clientX > rect.right || event.clientY < rect.top || event.clientY > rect.bottom) closeImageViewer(); } });
        img.src = message.image.url; dialog.showModal(); close.focus({preventScroll:true});
    }
    function hideMessageMenu(restore = true) {
        const state = messagePopup; if (!state) return;
        messagePopup = null; state.row.classList.remove('em-menu-active');
        state.trigger.setAttribute('aria-expanded','false'); state.menu.remove();
        if (restore) focusComposer(); queueRead();
    }
    function positionMessageMenu() {
        const state = messagePopup; if (!state) return;
        const {menu,row,trigger} = state;
        if (!row.isConnected || !opened || mode !== 'chat') { hideMessageMenu(false); return; }
        const frame = panel.getBoundingClientRect(), history = scroll.getBoundingClientRect(), bubble = row.getBoundingClientRect(), anchor = trigger.getBoundingClientRect();
        if (bubble.bottom <= history.top || bubble.top >= history.bottom) { hideMessageMenu(false); return; }
        const margin = 8, gap = 6;
        const maxWidth = Math.max(0,frame.width - margin*2);
        const topBound = margin, bottomBound = frame.height-margin;
        menu.style.maxWidth = `${maxWidth}px`; menu.style.maxHeight = `${Math.max(0,bottomBound-topBound)}px`;
        const x = state.offsetX === null ? anchor.left + anchor.width/2 : bubble.left + state.offsetX;
        const y = state.offsetY === null ? anchor.bottom : bubble.top + state.offsetY;
        const width = menu.offsetWidth, height = menu.offsetHeight;
        const left = Math.max(margin,Math.min(x-frame.left-width/2,frame.width-width-margin));
        const below = y-frame.top+gap, above = y-frame.top-height-gap;
        const top = Math.max(topBound,Math.min(below+height <= bottomBound ? below : above,bottomBound-height));
        menu.style.left = `${left}px`; menu.style.top = `${top}px`;
    }
    function menuError(state,text = '') { state.error.textContent = text; state.error.hidden = !text; positionMessageMenu(); }
    async function menuWork(state, work, success) {
        if (state.busy || messagePopup !== state) return;
        state.busy = true; menuError(state); state.menu.setAttribute('aria-busy','true');
        for (const control of state.menu.querySelectorAll('button,textarea')) control.disabled = true;
        try {
            const data = await work();
            const wasOpen = messagePopup === state;
            if (state.generation === generation) success(data);
            if (messagePopup === state) hideMessageMenu();
            else if (wasOpen && !messagePopup && state.generation === generation) focusComposer();
        } catch (error) { if (messagePopup === state) menuError(state,sheetFailure(error)); }
        finally {
            state.busy = false;
            if (messagePopup === state) { state.menu.removeAttribute('aria-busy'); for (const control of state.menu.querySelectorAll('button,textarea')) control.disabled = false; }
            refresh();
        }
    }
    function menuIcon(name) {
        const svg = document.createElementNS('http://www.w3.org/2000/svg','svg'); svg.setAttribute('viewBox','0 0 24 24'); svg.setAttribute('aria-hidden','true');
        const path = document.createElementNS(svg.namespaceURI,'path');
        path.setAttribute('d', {forward:'M15 4l6 6-6 6M21 10H9a6 6 0 0 0-6 6',pin:'M15 3l6 6-4 1-3 5v3l-8-8h3l5-3 1-4M3 21l6-6',unpin:'M3 3l18 18M15 3l6 6-4 1-2 3M9 9l-3 1 8 8v-3M3 21l6-6',reply:'M9 6 3 12l6 6M3 12h12a6 6 0 0 1 6 6',edit:'M12 20h9M16.5 3.5l4 4L8 20H4v-4z',delete:'M3 6h18M9 6V3h6v3M6 6l1 15h10l1-15M10 10v7m4-7v7',copy:'M8 8h12v12H8zM16 8V4H4v12h4',image:'M4 4h16v16H4zM4 16l5-5 4 4 3-3 4 4'}[name]); svg.append(path); return svg;
    }
    function menuChoice(label,icon,action,danger = false) {
        const choice = button(label,action,`em-menu-choice${danger ? ' em-danger-text' : ''}`); choice.prepend(menuIcon(icon)); return choice;
    }
    function messageActions(id, point = null) {
        const message = messages.get(id), row = messageList.querySelector(`[data-message-id="${id}"]`);
        if (!message || message.deleted || !row || hiddenMessages.has(id)) return;
        if (messagePopup?.id === id) { hideMessageMenu(); return; }
        hideMessageMenu(false);
        const trigger = row.querySelector('.em-message-action'), rect = row.getBoundingClientRect();
        const menu = node('section','em-message-menu'); menu.setAttribute('role','dialog'); menu.setAttribute('aria-label','عملیات پیام');
        const heading = node('div','em-menu-heading','عملیات پیام'), content = node('div','em-menu-content'), error = node('div','em-menu-error'); error.setAttribute('role','alert'); error.hidden = true;
        heading.append(button('×',() => hideMessageMenu(),'em-menu-close')); heading.lastChild.setAttribute('aria-label','بستن عملیات پیام');
        menu.append(heading,error,content); panel.append(menu);
        const state = messagePopup = {id,row,trigger,menu,content,error,generation,busy:false,offsetX:point ? point.x-rect.left : null,offsetY:point ? point.y-rect.top : null};
        trigger.setAttribute('aria-expanded','true'); row.classList.add('em-menu-active');
        function choices() {
            menu.classList.remove('em-menu-expanded'); content.replaceChildren(); menuError(state);
            if (peer?.can_send !== false) content.append(menuChoice('پاسخ به پیام','reply',() => chooseReply(id)));
            if (!peer?.group_id || peer.allow_forward !== false) content.append(menuChoice('ارسال مجدد پیام','forward',() => forwardPicker(state,message,choices)));
            if (canPin()) { const isPinned = pinned?.id === id; content.append(menuChoice(isPinned ? 'برداشتن سنجاق' : 'سنجاق کردن پیام',isPinned ? 'unpin' : 'pin',() => menuWork(state,() => request(actionUrl('pin',id),{pinned:!isPinned}),data => { pinned = data.pinned; renderPin(); }))); }
            if (message.mine && canDelete(message)) {
                content.append(menuChoice('ویرایش متن پیام','edit',() => {
                    menu.classList.add('em-menu-expanded'); content.replaceChildren(); menuError(state);
                    const text = node('textarea'); text.value = message.body; text.maxLength = 4000; text.rows = 3;
                    const save = () => {
                        if (!canDelete(message)) { choices(); return; }
                        if (!text.value.trim() && !message.image) { menuError(state,'متن پیام را وارد کنید.'); return; }
                        menuWork(state,() => request(actionUrl('edit',id),{body:text.value,revision:message.revision || 0}),data => renderMessages([data.message]));
                    };
                    text.addEventListener('keydown',event => { if (event.key === 'Enter' && !event.shiftKey && !event.isComposing && event.keyCode !== 229) { event.preventDefault(); save(); } });
                    const buttons = node('div','em-menu-buttons'); buttons.append(button('ذخیره تغییرات',save,'em-primary'),button('انصراف',choices,'em-secondary'));
                    content.append(field('متن پیام',text),buttons); positionMessageMenu(); text.focus({preventScroll:true});
                }));
            }
            if (message.image) content.append(menuChoice('نمایش تصویر','image',() => openImageViewer(id)));
            else if (message.body) content.append(menuChoice('کپی متن','copy',async () => {
                try { await navigator.clipboard.writeText(message.body); if (messagePopup === state) hideMessageMenu(); }
                catch { menuError(state,'کپی خودکار در دسترس نیست؛ متن پیام را انتخاب و کپی کنید.'); }
            }));
            function confirmDelete(scope) {
                if (!canDelete(message)) { choices(); return; }
                menu.classList.add('em-menu-expanded');
                content.replaceChildren(node('div','em-sheet-note',scope === 'me' ? 'این پیام فقط برای شما حذف می‌شود.' : 'متن و تصویر پیام برای همه حذف می‌شود.')); menuError(state);
                const buttons = node('div','em-menu-buttons');
                buttons.append(button('تأیید حذف پیام',() => menuWork(state,() => request(actionUrl('delete',id),{scope}),data => {
                    if (scope === 'me') { hiddenMessages.add(Number(data.hidden_id)); renderMessages([]); }
                    else renderMessages([data.message]);
                    updateCount(data.count);
                }),'em-danger-button'),button('انصراف',choices,'em-secondary'));
                content.append(buttons); positionMessageMenu(); buttons.firstChild.focus({preventScroll:true});
            }
            if (canDelete(message)) {
                content.append(menuChoice('حذف برای من','delete',() => confirmDelete('me'),true));
                if (message.mine) content.append(menuChoice('حذف برای همه','delete',() => confirmDelete('everyone'),true));
            } else content.append(node('small','em-sheet-note','مهلت ۷ روزه ویرایش و حذف پیام پایان یافته است.'));
            positionMessageMenu(); content.querySelector('button')?.focus({preventScroll:true});
        }
        choices();
    }
    function forwardPicker(state,message,back) {
        const {menu,content} = state; menu.classList.add('em-menu-expanded'); menuError(state);
        const search = textInput(); search.type = 'search'; search.placeholder = 'جستجوی کاربران و گروه‌ها'; search.setAttribute('aria-label','مقصد ارسال مجدد');
        const list = node('div','em-picker-list em-forward-list'), more = button('کاربران بیشتر',() => load(true),'em-secondary'); more.hidden = true;
        const footer = node('div','em-menu-buttons'); footer.append(button('بازگشت',back,'em-secondary'));
        content.replaceChildren(node('strong','em-forward-heading','ارسال مجدد به…'),node('small','em-sheet-note',message.body ? message.body.slice(0,140) : 'تصویر'),search,list,more,footer);
        let ticket = 0, page = 0, timer, loading = false;
        const active = () => messagePopup === state && search.isConnected;
        function select(person) {
            if (state.busy) return;
            const key = `${message.id}:${person.id}`;
            const client = forwardRetries.get(key) || uuid();
            content.replaceChildren(node('strong','em-forward-heading','تأیید ارسال مجدد'),node('div','em-sheet-note',`ارسال پیام به ${person.name}؟`));
            const buttons = node('div','em-menu-buttons');
            buttons.append(button('ارسال',() => menuWork(state,() => { forwardRetries.set(key,client); return request(actionUrl('forward',message.id),{peer:person.id,client_id:client}); },data => {
                forwardRetries.delete(key);
                if (peer?.id === person.id && data.message) renderMessages([data.message],false,true);
                feedback('پیام ارسال شد.');
            }),'em-primary'),button('انصراف',() => forwardPicker(state,message,back),'em-secondary')); content.append(buttons); positionMessageMenu(); buttons.firstChild.focus({preventScroll:true});
        }
        function add(person) {
            const row = button('',() => select(person),'em-picker-row'); const photo = node('span','em-avatar'); avatar(photo,person);
            const name = node('span','em-picker-name',person.name); if (person.group_id) name.append(node('small','','گروه'));
            row.append(photo,name,menuIcon('forward')); list.append(row);
        }
        async function load(append = false) {
            if (!active() || (append && loading)) return;
            const current = ++ticket, q = search.value.trim(), next = append ? page + 1 : 1; loading = true;
            if (!append) { list.replaceChildren(node('small','em-sheet-note','در حال جستجو…')); more.hidden = true; }
            try {
                const data = await request(`${root.dataset.people}?${new URLSearchParams({q,page:next})}`);
                if (!active() || ticket !== current) return;
                if (!append) { list.replaceChildren(); conversations.filter(p => p.group_id && p.allow_forward !== false && normalize(p.name).includes(normalize(q))).forEach(add); }
                data.people.forEach(add); page = next; more.hidden = !data.has_more;
                if (!list.childElementCount) list.append(node('small','em-sheet-note','مقصدی یافت نشد.'));
            } catch { if (active() && ticket === current) { list.replaceChildren(button('تلاش مجدد',() => load(),'em-secondary')); more.hidden = true; } }
            finally { if (ticket === current) loading = false; if (active()) positionMessageMenu(); }
        }
        search.addEventListener('input',() => { ticket++; list.replaceChildren(node('small','em-sheet-note','در حال جستجو…')); more.hidden = true; clearTimeout(timer); timer = setTimeout(() => load(),250); });
        positionMessageMenu(); search.focus({preventScroll:true}); load();
    }
    function backgroundMessage(event) {
        if (!opened || mode !== 'chat' || !el('sheet').hidden) return null;
        const direct = event.target.closest('[data-message-id]');
        if (direct) return direct;
        if (event.target !== messageList && event.target !== scroll) return null;
        return [...messageList.querySelectorAll('[data-message-id]')].find(row => { const r = row.getBoundingClientRect(); return event.clientY >= r.top-2 && event.clientY <= r.bottom+2; });
    }
    scroll.addEventListener('click',event => {
        // Handle history taps in one place: dismiss an open menu without opening another.
        if (event.target.closest('button,a,input,textarea,select')) return;
        if (messagePopup) { hideMessageMenu(false); return; }
        if (window.getSelection()?.toString()) return;
        const row = backgroundMessage(event); if (row) messageActions(Number(row.dataset.messageId),{x:event.clientX,y:event.clientY});
    });
    scroll.addEventListener('contextmenu',event => {
        if (event.target.closest('a,.em-image-link') || window.getSelection()?.toString()) return;
        const row = backgroundMessage(event); if (!row || row.querySelector('.em-message-action').hidden) return;
        event.preventDefault(); messageActions(Number(row.dataset.messageId),{x:event.clientX,y:event.clientY});
    });
    document.addEventListener('pointerdown',event => {
        if (!messagePopup || messagePopup.menu.contains(event.target) || messagePopup.trigger.contains(event.target)) return;
        // Let click/contextmenu handle non-interactive history targets while the menu is still open.
        if (scroll.contains(event.target) && !event.target.closest('button,a,input,textarea,select')) return;
        hideMessageMenu(false);
    });
    function directoryPicker(container, excluded, onPick, epoch, chosen = null) {
        const box = node('div','em-directory-picker'), search = textInput(); search.type = 'search'; search.placeholder = 'جستجوی کاربران INV'; search.setAttribute('aria-label','جستجوی اعضا');
        const list = node('div','em-picker-list'), more = button('کاربران بیشتر',() => load(true),'em-secondary'); more.hidden = true; box.append(search,list,more); container.append(box);
        let seq = 0, page = 0, timer, loading = false;
        async function load(append = false) {
            if (epoch !== sheetEpoch || (append && loading)) return;
            const ticket = ++seq, term = search.value.trim(), next = append ? page+1 : 1; loading = true;
            if (!append) list.replaceChildren(node('div','em-sheet-note','در حال جستجو…'));
            try {
                const data = await request(`${root.dataset.people}?${new URLSearchParams({q:term,page:next})}`);
                if (epoch !== sheetEpoch || ticket !== seq || term !== search.value.trim()) return;
                if (!append) list.replaceChildren();
                for (const person of data.people.filter(p => !excluded.has(p.id))) {
                    const row = button('',() => { onPick(person); if (chosen) { row.setAttribute('aria-pressed',String(chosen.has(person.id))); mark.textContent = chosen.has(person.id) ? '✓' : '+'; } },'em-picker-row');
                    const photo = node('span','em-avatar'); avatar(photo,person); const name = node('span','em-picker-name',person.name);
                    if (person.official_name && person.official_name !== person.name) name.append(node('small','',person.official_name));
                    const mark = node('span','em-picker-mark',chosen?.has(person.id) ? '✓' : '+'); row.append(photo,name,mark);
                    if (chosen) row.setAttribute('aria-pressed',String(chosen.has(person.id))); list.append(row);
                }
                page = next; more.hidden = !data.has_more;
                if (!list.childElementCount && !data.has_more) list.append(node('div','em-sheet-note','کاربر دیگری یافت نشد.'));
            } catch { if (epoch === sheetEpoch && ticket === seq) { list.replaceChildren(button('جستجو ناموفق بود؛ تلاش مجدد',() => load(),'em-secondary')); more.hidden = true; } }
            finally { if (ticket === seq) loading = false; }
        }
        search.addEventListener('input',() => { seq++; clearTimeout(timer); timer = setTimeout(() => load(),250); }); load();
    }
    function createGroup() {
        const {content,epoch} = showSheet('گروه جدید'), selected = new Map(), name = textInput(), summary = node('div','em-selected');
        name.placeholder = 'مثلاً تیم انبار'; content.append(field('نام گروه',name),node('div','em-section-label','انتخاب اعضا'),summary);
        function selectedSummary() { summary.replaceChildren(node('small','',`${selected.size} عضو انتخاب شده`)); for (const person of selected.values()) summary.append(node('span','em-chip',person.name)); }
        selectedSummary(); directoryPicker(content,new Set(),person => { if (selected.has(person.id)) selected.delete(person.id); else if (selected.size < 99) selected.set(person.id,person); else sheetError('حداکثر ۹۹ عضو دیگر مجاز است.'); selectedSummary(); },epoch,selected);
        content.append(button('ساخت گروه',() => {
            if (!name.value.trim() || !selected.size) { sheetError('نام گروه و حداقل یک عضو را انتخاب کنید.'); return; }
            sheetWork(epoch,() => request(root.dataset.groups,{name:name.value,members:[...selected.keys()]}),data => setMode('chat',data.group));
        },'em-primary')); name.focus();
    }
    function groupInfo() {
        if (!peer?.group_id) return;
        const group = peer.group_id, {content,epoch} = showSheet('اطلاعات گروه'), url = `${root.dataset.groups}/${group}`;
        content.append(node('div','em-sheet-note','در حال دریافت اعضا…'));
        sheetWork(epoch,() => request(url),data => {
            content.replaceChildren(); const isAdmin = data.group.admin;
            const heading = node('div','em-profile-head em-group-summary'), photo = node('span','em-avatar'); avatar(photo,data.group);
            const groupName = node('strong','em-group-name',data.group.name), meta = node('div','em-group-meta');
            const memberCount = new Intl.NumberFormat('fa-IR').format(data.members.length);
            meta.append(node('span','',`${memberCount} عضو`),node('span','em-group-role',isAdmin ? 'مدیر گروه' : 'عضو گروه'));
            heading.append(photo,groupName,meta); content.append(heading);
            function section(title) { const card = node('section','em-group-info-card'); card.append(node('h4','',title)); content.append(card); return card; }
            if (isAdmin) {
                const picker = node('input'); picker.type = 'file'; picker.accept = 'image/jpeg,image/png,image/webp,image/gif'; picker.hidden = true; picker.dataset.groupPhoto = '1';
                let selected = null, selection = 0;
                const photoActions = node('div','em-group-photo-actions'), photoNote = node('small','em-group-photo-note'); photoNote.hidden = true;
                const choose = button('تغییر تصویر گروه',() => picker.click(),'em-secondary');
                const save = button('ذخیره تصویر گروه',() => {
                    if (!selected) return;
                    const form = new FormData(); form.append('image',selected);
                    sheetWork(epoch,() => request(`${url}/image`,form),applyPhoto);
                },'em-primary'); save.hidden = true;
                const cancel = button('انصراف',resetPhoto,'em-secondary'); cancel.hidden = true;
                const remove = button('حذف تصویر گروه',() => { remove.hidden = true; confirm.hidden = false; cancel.hidden = false; photoNote.textContent = 'تصویر فعلی گروه حذف شود؟'; photoNote.hidden = false; },'em-danger-button'); remove.hidden = !data.group.avatar;
                const confirm = button('تأیید حذف تصویر',() => sheetWork(epoch,() => request(`${url}/image`,{remove_image:true}),applyPhoto),'em-danger-button'); confirm.hidden = true;
                function resetPhoto() { selection++; selected = null; picker.value = ''; avatar(photo,data.group); save.hidden = cancel.hidden = confirm.hidden = true; remove.hidden = !data.group.avatar; photoNote.hidden = true; sheetError(); }
                function applyPhoto(result) {
                    data.group = result.group;
                    if (peer?.group_id === group) { peer = {...peer,...data.group}; avatar(el('avatar'),peer); }
                    conversations = conversations.map(p => p.id === data.group.id ? {...p,...data.group} : p);
                    resetPhoto();
                }
                picker.addEventListener('change',() => {
                    const file = picker.files?.[0]; if (!file) return;
                    resetPhoto(); const token = selection;
                    if (!['image/jpeg','image/png','image/webp','image/gif'].includes(file.type) || file.size > 2*1024*1024) { sheetError('تصویر معتبر با حجم حداکثر ۲ مگابایت انتخاب کنید.'); return; }
                    const reader = new FileReader(); reader.onload = () => {
                        if (epoch !== sheetEpoch || token !== selection) return;
                        const preview = new Image(); preview.onload = () => {
                            if (epoch !== sheetEpoch || token !== selection) return;
                            if (preview.naturalWidth > 6000 || preview.naturalHeight > 6000) { sheetError('ابعاد تصویر معتبر نیست.'); return; }
                            selected = file; avatar(photo,{...data.group,avatar:reader.result}); save.hidden = cancel.hidden = false; remove.hidden = true; photoNote.textContent = 'پیش‌نمایش تصویر جدید · برای اعمال تغییر، ذخیره کنید.'; photoNote.hidden = false;
                        }; preview.onerror = () => { if (epoch === sheetEpoch && token === selection) sheetError('تصویر معتبر نیست.'); }; preview.src = reader.result;
                    }; reader.onerror = () => { if (epoch === sheetEpoch && token === selection) sheetError('خواندن تصویر ناموفق بود.'); }; reader.readAsDataURL(file);
                });
                photoActions.append(picker,choose,save,cancel,remove,confirm); heading.append(photoNote,photoActions);
            }
            if (isAdmin) { const card = section('مشخصات گروه'), name = textInput(data.group.name); card.append(field('نام گروه',name),button('ذخیره نام گروه',() => act('rename',null,name.value),'em-secondary')); }
            const memberCard = section(`اعضای گروه · ${memberCount}`), memberList = node('div','em-group-member-list'); memberCard.append(memberList);
            const permissionCard = section('مجوزهای گروه');
            const rules = node('div','em-group-rules');
            function rule(title,description,checked) {
                const label = node('label','em-group-rule'), info = node('span'); info.append(node('strong','',title),node('small','',description));
                const toggle = node('input','em-rule-toggle'); toggle.type = 'checkbox'; toggle.checked = checked; toggle.disabled = !isAdmin;
                label.append(info,toggle); rules.append(label); return toggle;
            }
            const ban = rule('ممنوعیت ارسال مجدد','جلوگیری از ارسال مجدد پیام به داخل و خارج گروه',data.group.allow_forward === false);
            const memberPins = rule('سنجاق کردن توسط اعضا','در حالت خاموش فقط مدیران می‌توانند سنجاق کنند یا بردارند',!!data.group.members_can_pin);
            permissionCard.append(rules);
            if (isAdmin) permissionCard.append(button('ذخیره مجوزهای گروه',() => {
                const settings = {allow_forward:!ban.checked,members_can_pin:memberPins.checked};
                sheetWork(epoch,() => request(url,{action:'settings',...settings}),() => { peer = {...peer,...settings,can_pin:true}; renderPin(); groupInfo(); });
            },'em-secondary'));
            for (const member of data.members) {
                const row = node('div','em-member-row'), image = node('span','em-avatar'); avatar(image,member);
                const info = node('div','em-member-info'); info.append(node('strong','',member.name + (member.self ? ' (شما)' : '')));
                if (member.official_name && member.official_name !== member.name) info.append(node('small','',member.official_name));
                info.append(node('small',member.admin ? 'em-member-role' : '',`${member.admin ? 'مدیر گروه' : 'عضو'}${member.active === false ? ' · غیرفعال' : ''}`)); row.append(image,info);
                if (isAdmin) {
                    const actions = node('div','em-member-actions');
                    if (member.admin || member.active !== false) actions.append(button(member.admin ? 'لغو مدیریت' : 'مدیر شود',() => act(member.admin ? 'demote' : 'promote',member.id),'em-secondary'));
                    const remove = button('حذف عضو',() => { if (remove.dataset.confirm !== 'yes') { remove.dataset.confirm = 'yes'; remove.textContent = 'تأیید حذف'; return; } act('remove',member.id); },'em-danger-text'); actions.append(remove); row.append(actions);
                } memberList.append(row);
            }
            if (!data.members.length) memberList.append(node('small','em-sheet-note','عضوی یافت نشد.'));
            if (isAdmin) { const card = section('افزودن عضو'); card.append(node('small','em-sheet-note','اعضای جدید فقط پیام‌های بعد از عضویت را می‌بینند.')); directoryPicker(card,new Set(data.members.map(m => m.id)),person => act('add',person.id),epoch); }
            function act(action,id,name) {
                if (action === 'rename' && !name.trim()) { sheetError('نام گروه را وارد کنید.'); return; }
                sheetWork(epoch,() => request(url,{action,...(id === null ? {name} : {user_id:id})}),() => { if (action === 'remove' && data.members.some(m => m.self && m.id === id)) setMode('list'); else groupInfo(); });
            }
        });
    }
    function updateChatDelete() {
        const control = el('delete-chat');
        if (!control) return;
        control.hidden = mode !== 'chat' || !peer?.chat_delete_until;
        control.disabled = !peer?.chat_delete_until || Date.now() >= Date.parse(peer.chat_delete_until);
        control.title = control.disabled ? 'مهلت هفت روزه حذف گفتگو پایان یافته است.' : 'حذف گفتگو برای من';
    }
    function deleteConversation() {
        updateChatDelete();
        if (!peer || el('delete-chat').disabled || sendBusy || pending.has(peer.id)) return;
        const id = peer.id, {content,epoch} = showSheet('حذف گفتگو برای من');
        el('sheet').classList.add('em-sheet-compact');
        content.append(node('p','em-sheet-note','تمام پیام‌های این گفتگو فقط از حساب شما حذف می‌شوند. پیام‌ها برای دیگران باقی می‌مانند. اگر حتی یک پیام بیش از هفت روز قدمت داشته باشد، حذف گفتگو ممکن نیست.'),
            button('حذف گفتگو', () => sheetWork(epoch, () => request(endpoint('deleteChat',id),{}), data => {
                drafts.delete(id); attachments.delete(id); replyDrafts.delete(id); sendErrors.delete(id); el('body').value = '';
                conversations = data.conversations; updateCount(data.count); setMode('list');
            }), 'em-danger-button'), button('انصراف', () => hideSheet(), 'em-secondary'));
    }
    el('sheet-close').addEventListener('click',() => hideSheet());
    el('create-group').addEventListener('click',createGroup); el('delete-chat')?.addEventListener('click',deleteConversation); el('group-info').addEventListener('click',groupInfo);

    function viewport() {
        const vv = window.visualViewport; if (!vv) return;
        const inset = Math.max(0, window.innerHeight - vv.height - vv.offsetTop);
        root.style.setProperty('--em-viewport',`${vv.height}px`); root.style.setProperty('--em-keyboard',`${inset}px`); panel.classList.toggle('is-keyboard',inset > 80 || vv.height < window.innerHeight - 80); positionMessageMenu(); scheduleSenderAvatars();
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
        captureVisible();
        closeImageViewer(false); hideMessageMenu(false); hideSheet(false); saveDraft(); opened = false; generation++; peer = null; updateAttachment(); panel.classList.remove('is-open'); panel.inert = true;
        const finish = () => { if (!opened) { panel.hidden = true; panel.inert = false; el('backdrop').hidden = true; } };
        launch.setAttribute('aria-expanded','false'); mobileState(); launch.focus({preventScroll:true});
        if (reducedMotion.matches) finish(); else closeTimer = setTimeout(finish,closeDuration);
        refresh();
    }
    launch.addEventListener('click', () => { if (opened) close(); else { panel.inert = false; open(); } });
    el('close').addEventListener('click',close); el('backdrop').addEventListener('click',close); el('back').addEventListener('click',() => setMode('list')); el('new').addEventListener('click',() => setMode('people'));
    el('retry').addEventListener('click',() => { if (mode === 'people' || (mode === 'list' && el('search').value.trim())) searchPeople(); refresh(); });
    el('search').addEventListener('input',() => { resetPeople(); renderList(); if (mode === 'people' || el('search').value.trim()) searchTimer = setTimeout(() => searchPeople(),300); });
    el('older').addEventListener('click',loadOlder); scroll.addEventListener('scroll',() => { scheduleSenderAvatars(); positionMessageMenu(); queueRead(); },{passive:true}); el('compose').addEventListener('submit',send);
    el('attach').addEventListener('click',() => el('image-input').click());
    el('image-input').addEventListener('change',() => {
        const input = el('image-input'), file = input.files[0]; input.value = '';
        if (!file || !peer || el('attach').disabled) return;
        if (!['image/jpeg','image/png','image/webp','image/gif'].includes(file.type) || file.size > 8*1024*1024 || !file.size) {
            sendErrors.set(peer.id,'فقط تصویر JPG، PNG، WebP یا GIF تا ۸ مگابایت مجاز است.'); updateComposer(); focusComposer(); return;
        }
        attachments.set(peer.id,file); sendErrors.delete(peer.id); updateAttachment(); updateComposer(); focusComposer();
    });
    el('cancel-reply').addEventListener('click',() => { if (peer) replyDrafts.delete(peer.id); updateReplyDraft(); focusComposer(); });
    el('remove-image').addEventListener('click',() => { if (!peer) return; attachments.delete(peer.id); updateAttachment(); focusComposer(); });
    el('send').addEventListener('mousedown',event => { if (event.button === 0) event.preventDefault(); });
    el('body').addEventListener('keydown',event => { if (event.key === 'Enter' && !event.shiftKey && !event.isComposing && event.keyCode !== 229) { event.preventDefault(); el('compose').requestSubmit(); } });
    document.addEventListener('visibilitychange',() => { if (document.hidden) { clearTimeout(timer); clearTimeout(readTimer); readTimer = null; } else { queueRead(); refresh(); } });
    window.addEventListener('online',refresh); window.addEventListener('offline',() => feedback('ارتباط قطع شده است.'));
    if (window.ResizeObserver) { const observer = new ResizeObserver(scheduleSenderAvatars); observer.observe(scroll); observer.observe(messageList); }
    window.addEventListener('resize',() => { scheduleSenderAvatars(); viewport(); position(); mobileState(); queueRead(); }); window.visualViewport?.addEventListener('resize',viewport); window.visualViewport?.addEventListener('scroll',viewport);
    document.addEventListener('show.bs.modal',close);
    const notification = document.getElementById('notifPanel');
    if (notification && window.MutationObserver) new MutationObserver(() => { if (notification.getAttribute('aria-hidden') === 'false') { if (opened) { close(); document.getElementById('notifCloseBtn')?.focus({preventScroll:true}); } else refresh(); } }).observe(notification,{attributes:true,attributeFilter:['aria-hidden']});
    document.addEventListener('keydown',event => { if (!opened) return; if (imageViewer) { if (event.key === 'Escape') { event.preventDefault(); closeImageViewer(); } return; } if (event.key === 'Escape') { if (messagePopup) { event.preventDefault(); hideMessageMenu(); return; } else if (!el('sheet').hidden) hideSheet(); else close(); } if (event.key === 'Tab' && (mobile.matches || !el('sheet').hidden)) { const focusable = [...panel.querySelectorAll('button,input,textarea,[tabindex="0"]')].filter(n => !n.disabled && !n.closest('[inert]') && n.getClientRects().length); if (event.shiftKey && document.activeElement === focusable[0]) { event.preventDefault(); focusable.at(-1)?.focus(); } else if (!event.shiftKey && document.activeElement === focusable.at(-1)) { event.preventDefault(); focusable[0]?.focus(); } } });
    // Page-level bulk action bars can appear after initial rendering.
    const bars = document.querySelectorAll('.sc-bulk-toolbar,.cd-toolbar,.mobile-nav,.fixed-bottom,.sticky-bottom');
    if (window.ResizeObserver) { const observer = new ResizeObserver(position); bars.forEach(bar => observer.observe(bar)); }
    viewport(); position();
    function openNotificationChat(target) {
        if (!Number.isSafeInteger(target?.id) || target.id === 0) return;
        if (!opened) open();
        if (mode !== 'chat' || peer?.id !== target.id) setMode('chat', {...target, name:target.name || 'گفتگو'});
        else { focusComposer(); refresh(); }
    }
    document.addEventListener('erp:messenger-open', event => openNotificationChat(event.detail));
    root.dataset.emVersion = '24';
    root.dataset.emReadFix = '1';
    // Normal link fallback, for when the user opens a notification in another tab.
    const url = new URL(window.location.href);
    const target = Number(url.searchParams.get('messenger_peer'));
    if (Number.isSafeInteger(target) && target !== 0) {
        url.searchParams.delete('messenger_peer');
        window.history.replaceState(null, '', url.href);
        openNotificationChat({id:target,group_id:target < 0 ? -target : undefined});
    } else refresh();
})();

</script>
@endverbatim
