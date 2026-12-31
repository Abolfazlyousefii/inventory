/* Production dashboard interactions. The server renders all counts and authorized record links. */
(() => {
    'use strict';
    const positive = rows => (Array.isArray(rows)?rows:[]).filter(row=>Number.isFinite(Number(row.count))&&Number(row.count)>0);
    const percentage = (part,total) => total>0?Math.round(part/total*1000)/10:null;
    window.SalesActivityClient = Object.freeze({positive,percentage});
    const root=document.querySelector('[data-sf-root]');if(!root)return;
    // The lead panel is replaced on navigation. Let the body-level picker read ASCII, then restore Persian digits.
    const leadDate = '.sf-lead-assign input[name="due_date"]';
    const displayDate = input => { input.value = input.value.replace(/[0-9٠-٩]/g, c => '۰۱۲۳۴۵۶۷۸۹'[c.charCodeAt(0) & 15]); };
    root.addEventListener('focusin', ({target}) => {
        if (!target.matches(leadDate)) return;
        target.value = target.value.replace(/[۰-۹٠-٩]/g, c => String(c.charCodeAt(0) & 15));
        window.jalaliDatepicker?.updateOptions({persianDigits: true});
        requestAnimationFrame(() => displayDate(target));
    });
    root.addEventListener('change', ({target}) => { if (target.matches(leadDate)) displayDate(target); });
    const $=id=>document.getElementById(id);
    const n=value=>new Intl.NumberFormat('fa-IR').format(value);
    const drawer=$('sf-drawer'),body=$('sf-drawer-body'),tip=$('sf-tooltip');
    let panelController,drawerController,panelSeq=0,drawerSeq=0,opener=null,tooltipTarget=null,drag=null,dirtyFilter=false,refreshPending=false;
    const safeURL=url=>{const target=new URL(url,location.href);if(target.origin!==location.origin)throw Error('نشانی نامعتبر است.');return target;};
    const message=(element,value)=>{if(element){element.textContent=value;element.hidden=!value;}};
    const quotaUnavailable = () => Object.assign(Error(
        'این درخواست در کارتابل شما در دسترس نیست. فهرست «منتظر اقدام» را تازه کنید. اگر درخواست را نمی‌بینید، از مسئول فروش بخواهید مدیر تأییدکننده و عضویت فروشنده در تیم را بررسی کند.'
    ), {quotaUnavailable: true});

    // Older Laravel responses may wrap a failed lookup in validation JSON or return plain text.
    const lookupFailed = data => {
        const messages = typeof data === 'string' ? [data]
            : [data?.exception, data?.message, data?.error, ...Object.values(data?.errors || {}).flat()];
        return messages.some(value => typeof value === 'string'
            && /no query results for model|ModelNotFoundException|App\\+Models\\+SalesQuotaApproval/i.test(value));
    };
    const pendingUrl = () => root.querySelector('[data-sq-pending-url]')?.dataset.sqPendingUrl;
    function appendPendingLink(container, url) {
        if (!url) return;
        const link = document.createElement('a');
        link.className = 'sf-button sf-primary';
        link.href = safeURL(url).href;
        link.textContent = 'بازگشت به درخواست‌های منتظر اقدام';
        container.append(link);
    }
    async function fragment(url,selector,signal,quotaDetail=false){
        let response;
        try {
            response=await fetch(safeURL(url),{credentials:'same-origin',headers:{'X-Requested-With':'XMLHttpRequest','Accept':'application/json, text/html;q=0.9'},cache:'no-store',signal});
        } catch (error) {
            if (error.name === 'AbortError') throw error;
            throw Error('دریافت اطلاعات انجام نشد. اتصال را بررسی کنید و دوباره تلاش کنید.');
        }
        if (response.redirected || [401, 419].includes(response.status)) throw Error('نشست شما پایان یافته است. دوباره وارد شوید.');
        if (quotaDetail && [403, 404].includes(response.status)) throw quotaUnavailable();
        if ([403, 404].includes(response.status)) throw Error('این مورد در دسترس شما نیست. از مسئول فروش بخواهید دسترسی شما را بررسی کند.');
        if (!response.ok) {
            const text = await response.text().catch(() => '');
            if (quotaDetail && lookupFailed(text)) throw quotaUnavailable();
            let data;
            try { data = JSON.parse(text); } catch { data = null; }
            const validation = Object.values(data?.errors || {}).flat().find(value => typeof value === 'string' && /[آ-ی]/.test(value));
            if ([409, 422].includes(response.status) && validation) throw Error(validation);
            throw Error('دریافت اطلاعات انجام نشد. صفحه را تازه کنید یا دوباره تلاش کنید.');
        }
        const text = await response.text();
        const content=new DOMParser().parseFromString(text,'text/html').querySelector(selector);
        if (!content && quotaDetail && lookupFailed(text)) throw quotaUnavailable();
        if(!content)throw Error('پاسخ معتبر دریافت نشد؛ صفحه را تازه کنید.');
        return content;
    }
    function markOffline(text){const fresh=$('sf-freshness'),panel=$('sf-panel');if(fresh&&panel){fresh.dataset.offline='';fresh.textContent='آخرین دریافت موفق: '+(panel.dataset.sfFetched||'—')+(text?' · '+text:'');}}
    // Keep open filters, reports and assignment drafts intact while the dashboard polls.
    const pausePolling = panel => document.hidden || drawer?.open || dirtyFilter
        || (panel.contains(document.activeElement) && document.activeElement.closest('form'))
        || panel.querySelector('.sf-leads details[open], .sf-leads form[data-busy="true"], .sf-quota-requests details[open]');
    async function navigate(url,{push=false,automatic=false}={}){
        const panel=$('sf-panel');if(!panel)return;
        if(automatic&&(pausePolling(panel)||refreshPending))return;
        if(navigator.onLine===false){markOffline('قطع ارتباط');return;}
        panelController?.abort();panelController=new AbortController();const seq=++panelSeq;refreshPending=true;
        if(!automatic)panel.setAttribute('aria-busy','true');
        try{
            const next=await fragment(url,'#sf-panel',panelController.signal);
            if(seq!==panelSeq||!panel.isConnected)return;
            if(automatic&&pausePolling(panel))return;
            const opened=panel.querySelector('.sf-guide[open]'),scroll=panel.querySelector('.sf-plot-scroll')?.scrollLeft;
            const active=document.activeElement,focusHref=active instanceof Element&&panel.contains(active)&&active.matches('a[href]')?active.getAttribute('href'):null;
            hideTooltip();panel.replaceWith(next);dirtyFilter=false;
            const count = next.querySelector('[data-sq-pending-count]')?.dataset.sqPendingCount;
            if (count !== undefined) {
                const total = Number(count);
                document.querySelectorAll('[data-sales-quota-pending-count]').forEach(node => {
                    node.textContent = total > 99 ? n(99) + '+' : n(total);
                    node.hidden = total === 0;
                    node.title = n(total) + ' درخواست سهمیه در انتظار اقدام';
                    node.setAttribute('aria-label', node.title);
                });
            }
            if(opened&&next.querySelector('.sf-guide'))next.querySelector('.sf-guide').open=true;
            if(automatic&&scroll!==undefined&&next.querySelector('.sf-plot-scroll'))next.querySelector('.sf-plot-scroll').scrollLeft=scroll;
            if(automatic&&focusHref)Array.from(next.querySelectorAll('a[href]')).find(el=>el.getAttribute('href')===focusHref)?.focus({preventScroll:true});
            if(push)history.pushState({},'',safeURL(url));
        }catch(error){if(error.name!=='AbortError'&&seq===panelSeq){markOffline('دریافت ناموفق');if(!automatic)message($('sf-request-error'),error.message);}}
        finally{if(seq===panelSeq){refreshPending=false;$('sf-panel')?.removeAttribute('aria-busy');}}
    }
    function refresh(automatic=true){const panel=$('sf-panel');if(panel)navigate(panel.dataset.sfRefreshUrl||location.href,{automatic});}
    async function open(url,target=null){
        if(!drawer||!body)return;hideTooltip();drawerController?.abort();drawerController=new AbortController();const seq=++drawerSeq;
        if(!drawer.open){opener=target instanceof Element?target:document.activeElement;drawer.showModal();window.jalaliDatepicker?.hide();window.jalaliDatepicker?.updateOptions({container:'#sf-drawer'});document.querySelectorAll('jdp-container,jdp-overlay').forEach(el=>{if(!drawer.contains(el))drawer.append(el);});drawer.querySelector('[data-sf-close]').focus();}
        body.replaceChildren();const loading=document.createElement('p');loading.className='sf-empty';loading.textContent='در حال دریافت جزئیات…';body.append(loading);
        try{
            const content=await fragment(url,'[data-sf-fragment]',drawerController.signal,!!pendingUrl());
            if(seq!==drawerSeq||!drawer.open)return;
            body.replaceChildren(content);body.scrollTop=0;drawer.scrollTop=0;initPickers(body);
            if (content.matches('[data-sq-request]')) loadOtpState(content, content);
        } catch (error) {
            if (error.name === 'AbortError' || seq !== drawerSeq || !drawer.open) return;
            loading.textContent = error.message;
            if (error.quotaUnavailable) {
                loading.className = 'sf-quota-note';
                loading.setAttribute('role','status');
                appendPendingLink(body, pendingUrl());
                refresh(false);
            }
        }
    }
    function close(){if(drawer?.open)drawer.close();}
    drawer?.addEventListener('close',()=>{window.jalaliDatepicker?.hide();window.jalaliDatepicker?.updateOptions({container:'body'});drawer.querySelectorAll('jdp-container,jdp-overlay').forEach(el=>document.body.append(el));drawerController?.abort();drawerSeq++;body.replaceChildren();if(opener?.isConnected)opener.focus({preventScroll:true});opener=null;});
    drawer?.addEventListener('cancel',e=>{if(body.querySelector('[data-busy="true"]'))e.preventDefault();});
    // Existing customer-followups.js owns all writes, validation messages and duplicate-submit protection.
    document.addEventListener('customer-followup-saved',()=>{
        if(drawer?.open){close();refresh(false);}
        else if(root.querySelector('[data-sf-standalone]'))location.reload();
        else refresh(false);
    });
    const modified=e=>e.ctrlKey||e.metaKey||e.shiftKey||e.altKey||e.button!==0;
    root.addEventListener('click',e=>{
        if(!(e.target instanceof Element))return;
        if(e.target.closest('[data-sf-close]')){if(!body.querySelector('[data-busy="true"]'))close();return;}
        if(e.target.closest('[data-sf-refresh]')){refresh(false);return;}
        const link=e.target.closest('[data-sf-open],[data-sf-nav]');if(!link||modified(e))return;
        const href=link.dataset.sqDetail||link.getAttribute('href');if(!href)return;e.preventDefault();
        if(link.hasAttribute('data-sf-open'))open(href,link);else navigate(href,{push:true});
    });
    root.addEventListener('submit',e=>{
        const form=e.target.closest('[data-sf-filter]');if(!form)return;e.preventDefault();
        const url=safeURL(form.action);url.search=new URLSearchParams(new FormData(form)).toString();navigate(url,{push:true});
    });
    root.addEventListener('input',e=>{if(e.target.closest('[data-sf-filter]'))dirtyFilter=true;});
    root.addEventListener('change',e=>{
        if(e.target.closest('[data-sf-filter]'))dirtyFilter=true;
        if(e.target.matches('[data-sf-period]')){const custom=e.target.form.querySelector('[data-sf-custom]');custom.hidden=e.target.value!=='custom';custom.querySelectorAll('input').forEach(input=>input.required=!custom.hidden);}
    });
    window.addEventListener('popstate',()=>{if($('sf-panel'))navigate(location.href);});
    window.addEventListener('offline',()=>markOffline('قطع ارتباط'));
    window.addEventListener('online',()=>refresh(true));
    document.addEventListener('visibilitychange',()=>{if(!document.hidden)refresh(true);});
    if($('sf-panel'))window.setInterval(()=>refresh(true),45000);
    // Search only the server-authorized customers; never render returned text as HTML.
    function initPickers(scope){
        scope.querySelectorAll('[data-sf-customer-picker]').forEach(picker=>{
            if(picker.dataset.ready)return;picker.dataset.ready='true';
            const search=picker.querySelector('[data-sf-customer-search]'),select=picker.querySelector('[data-sf-customer-select]'),status=picker.querySelector('[data-sf-customer-status]');let controller,serial=0,timer;
            async function load(){controller?.abort();controller=new AbortController();const current=++serial;const url=safeURL(picker.dataset.url);url.searchParams.set('q',search.value.trim());status.textContent='در حال جستجو…';
                try{const response=await fetch(url,{headers:{Accept:'application/json'},credentials:'same-origin',signal:controller.signal,cache:'no-store'});if(!response.ok||response.redirected)throw Error('دریافت مشتریان انجام نشد.');const result=await response.json();if(current!==serial||!picker.isConnected)return;
                    const selected=select.value,old=select.selectedOptions[0];select.replaceChildren(new Option('انتخاب مشتری',''));for(const customer of result.customers||[])select.add(new Option(customer.name,String(customer.id)));
                    if(selected){if(!Array.from(select.options).some(o=>o.value===selected)&&old)select.add(new Option(old.text,selected));select.value=selected;}
                    status.textContent=result.customers?.length?'حداکثر ۵۰ نتیجه؛ برای یافتن مشتری دیگر جستجو کنید.':'مشتری مجازی با این جستجو یافت نشد.';
                }catch(error){if(error.name!=='AbortError'&&current===serial)status.textContent='ارتباط برقرار نیست؛ دوباره جستجو کنید.';}
            }
            search.addEventListener('input',()=>{clearTimeout(timer);timer=setTimeout(load,300);});load();
        });
    }
    const normalizeOtpDigits = value => String(value || '').replace(/[۰-۹٠-٩]/g, digit => {
        const persian = '۰۱۲۳۴۵۶۷۸۹';
        const arabic = '٠١٢٣٤٥٦٧٨٩';
        const index = persian.indexOf(digit);
        return String(index >= 0 ? index : arabic.indexOf(digit));
    });

    // The SMS cooldown and the manager's usable code have independent deadlines.
    const otpTimers = new WeakMap();
    const codeGuidance = 'آخرین کد پیامک‌شده را وارد کنید. با تکمیل شش رقم، دکمهٔ تأیید فعال می‌شود.';
    const pasteWarning = 'فقط شش رقم کد را کپی کنید یا آن را دستی وارد کنید.';
    function otpActive(request) {
        const d = request.dataset;
        return d.sqOtpSent === '1' && d.sqLocked !== '1' && d.sqOtpBlocked !== '1'
            && (!d.sqOtpEnd || Number(d.sqOtpEnd) > Date.now());
    }
    function syncCode(input) {
        const request = input.closest('[data-sq-request]');
        if (!request) return;
        const usable = !input.disabled && otpActive(request);
        const value = usable ? normalizeOtpDigits(input.value).replace(/\D/g, '').slice(0, 6) : '';
        if (input.value !== value) input.value = value;
        const approve = request.querySelector('[data-sq-approve]');
        if (approve) approve.disabled = !usable || value.length !== 6 || request.dataset.sqBusy === '1';
        const status = request.querySelector('[data-sq-otp-status]');
        if (value && status?.textContent === pasteWarning) status.textContent = codeGuidance;
    }
    for (const type of ['input', 'change']) root.addEventListener(type, e => {
        if (e.target instanceof Element && e.target.matches('[data-sq-code]')) syncCode(e.target);
    });
    root.addEventListener('paste', e => {
        const input = e.target;
        if (!(input instanceof Element) || !input.matches('[data-sq-code]') || input.disabled || !e.clipboardData) return;
        // Normalize before maxlength can truncate a formatted six-digit code.
        const digits = normalizeOtpDigits(e.clipboardData.getData('text')).replace(/[\s\u200b-\u200f\u202a-\u202e\u2066-\u2069-]/g, '');
        e.preventDefault();
        if (!/^\d{6}$/.test(digits)) {
            input.value = '';
            const status = input.closest('[data-sq-request]')?.querySelector('[data-sq-otp-status]');
            if (status) status.textContent = pasteWarning;
        } else input.value = digits;
        syncCode(input);
    });

    function renderOtp(request) {
        const d = request.dataset;
        const send = request.querySelector('[data-sq-send-otp]');
        const input = request.querySelector('[data-sq-code]');
        if (!send || !input || !request.isConnected || d.sqLocked === '1') return;
        const status = request.querySelector('[data-sq-otp-status]');
        const hint = request.querySelector('[data-sq-resend-hint]');
        const active = otpActive(request);
        const ended = Number(d.sqRequestEnd) <= Date.now();
        const blocked = ended || d.sqOtpBlocked === '1';
        const remaining = Math.max(0, Math.ceil((Number(d.sqResendEnd || 0) - Date.now()) / 1000));
        if (ended || (!active && d.sqOtpSent === '1')) {
            d.sqOtpSent = '0';
            if (status) status.textContent = ended ? 'مهلت درخواست تمام شد. از فروشنده بخواهید درخواست جدید ثبت کند.'
                : 'مهلت کد تمام شد. برای ادامه کد جدید بگیرید.';
            const feedback = request.querySelector('[data-sq-feedback]');
            if (feedback?.dataset.state === 'success') feedback.hidden = true;
        }
        if (d.sqBusy !== '1') {
            send.disabled = blocked || remaining > 0;
            send.textContent = blocked ? 'ارسال کد غیرفعال است' : remaining ? `ارسال مجدد (${n(remaining)} ثانیه)`
                : active ? 'ارسال مجدد کد' : 'ارسال کد یک‌بارمصرف';
        }
        input.disabled = !active;
        input.placeholder = active ? '' : 'ورود کد غیرفعال است';
        if (hint) {
            hint.hidden = !active;
            hint.textContent = active ? (remaining ? 'همین حالا کد را وارد کنید. شمارش فقط برای ارسال دوباره است.'
                : 'با ارسال مجدد، کد قبلی نامعتبر می‌شود.') : '';
        }
        syncCode(input);
        return !blocked && (remaining > 0 || active);
    }
    function startOtpClock(request, seconds, wait) {
        const d = request.dataset;
        const now = Date.now();
        d.sqOtpEnd = String(Math.min(Number(d.sqRequestEnd || Infinity), now + seconds * 1000));
        d.sqResendEnd = String(now + wait * 1000);
        const tick = () => {
            if (otpTimers.get(request) !== tick) return;
            if (renderOtp(request)) window.setTimeout(tick, 1000);
        };
        otpTimers.set(request, tick);
        tick();
    }
    function loadOtpState(request, detail) {
        const d = request.dataset, next = detail.dataset;
        if (!request.querySelector('[data-sq-code]')) return;
        d.sqOtpBlocked = next.sqOtpBlocked || '0';
        d.sqOtpSent = next.sqOtpSent;
        d.sqSendCount = next.sqSendCount;
        d.sqBurstEnd = String(Date.now() + Number(next.sqBurstLeft || 0) * 1000);
        d.sqRequestEnd = String(Date.now() + Number(next.sqRequestLeft ?? Infinity) * 1000);
        const status = request.querySelector('[data-sq-otp-status]');
        if (detail !== request) {
            if (status) status.textContent = detail.querySelector('[data-sq-otp-status]').textContent;
            const history = detail.querySelector('[data-sq-history]');
            if (history) request.querySelector('[data-sq-history]')?.replaceWith(history);
        }
        startOtpClock(request, Number(next.sqOtpLeft ?? 300), Number(next.sqResendIn || 0));
    }
    async function checkOtpState(request) {
        const url = request.querySelector('[data-sq-check-code]')?.dataset.url;
        if (!url) return;
        const detail = await fragment(url, '[data-sq-request]', drawerController?.signal, true);
        if (!request.isConnected) return;
        if (!detail.dataset.sqUuid || detail.dataset.sqUuid !== request.dataset.sqUuid
            || detail.dataset.sqVersion !== request.dataset.sqVersion || !detail.querySelector('[data-sq-code]')) {
            throw Object.assign(Error('وضعیت درخواست تغییر کرده است. جزئیات را دوباره بررسی کنید.'), {reviewRequired:true});
        }
        loadOtpState(request, detail);
    }

    async function postQuota(url, body) {
        if (!url) throw Error('نشانی عملیات معتبر نیست. جزئیات را دوباره باز کنید.');
        const csrf = document.querySelector('meta[name="csrf-token"]')?.content || document.body.dataset.csrfToken;
        if (!csrf) throw Error('نشست شما معتبر نیست. صفحه را تازه کنید.');
        let response;
        try {
            response = await fetch(safeURL(url), {
                method: 'POST', credentials: 'same-origin', cache: 'no-store', redirect: 'error',
                headers: {
                    'Accept': 'application/json', 'Content-Type': 'application/json',
                    'X-Requested-With': 'XMLHttpRequest', 'X-CSRF-TOKEN': csrf,
                },
                body,
            });
        } catch {
            throw Error('ارتباط برقرار نشد. پیش از تلاش مجدد، وضعیت درخواست را دوباره بررسی کنید.');
        }
        if (response.redirected || [401, 419].includes(response.status)) throw Error('نشست شما پایان یافته است. دوباره وارد شوید.');
        if ([403, 404].includes(response.status)) throw quotaUnavailable();
        if (response.status === 429) throw Error('تعداد تلاش‌ها بیش از حد مجاز است. کمی صبر کنید و دوباره تلاش کنید.');
        const text = await response.text().catch(() => '');
        let data;
        try { data = JSON.parse(text); } catch { data = text; }
        if (lookupFailed(data)) throw quotaUnavailable();
        if (!response.ok || data?.ok !== true) {
            const validation = Object.values(data?.errors || {}).flat().find(value => typeof value === 'string' && /[آ-ی]/.test(value));
            if ([409, 422, 503].includes(response.status)) {
                const explanation = validation || (typeof data?.message === 'string' && /[آ-ی]/.test(data.message) ? data.message : null);
                if (response.status === 409 || data?.errors?.request) {
                    const error = Error(explanation || 'وضعیت درخواست تغییر کرده است. آخرین وضعیت را بررسی کنید.');
                    error.reviewRequired = true;
                    throw error;
                }
                if (explanation) throw Error(explanation);
            }
            throw Error('نتیجه عملیات مشخص نیست. جزئیات را دوباره باز کنید و وضعیت درخواست را بررسی کنید.');
        }
        return data;
    }

    root.addEventListener('click', async e => {
        if (!(e.target instanceof Element)) return;
        const button = e.target.closest('[data-sq-send-otp],[data-sq-check-code],[data-sq-approve],[data-sq-system-approve],[data-sq-forward],[data-sq-reject],[data-sq-retry-sms]');
        if (!button || button.disabled) return;
        const request = button.closest('[data-sq-request]');
        if (!request || request.dataset.sqBusy === '1' || request.dataset.sqLocked === '1') return;
        e.preventDefault();

        const feedback = request.querySelector('[data-sq-feedback]');
        const version = Number(request.dataset.sqVersion);
        const input = request.querySelector('[data-sq-code]');
        const status = request.querySelector('[data-sq-otp-status]');
        const send = async (url, payload) => {
            if (!Number.isInteger(version) || version < 1) throw Error('نسخه درخواست نامعتبر است. جزئیات را دوباره باز کنید.');
            return postQuota(url, JSON.stringify({...payload, version}));
        };
        const notice = (text, success) => {
            if (!feedback) return;
            feedback.textContent = text;
            feedback.hidden = false;
            feedback.dataset.state = success ? 'success' : 'error';
            if (!success || !button.matches('[data-sq-send-otp]')) feedback.scrollIntoView?.({block:'nearest'});
        };
        const originalText = button.textContent;
        let keepDisabled = false;
        request.dataset.sqBusy = '1';
        request.dataset.busy = 'true';
        request.setAttribute('aria-busy', 'true');
        if (feedback) feedback.hidden = true;
        button.disabled = true;
        button.textContent = 'در حال انجام…';
        try {
            if (button.matches('[data-sq-retry-sms]')) {
                const result = await postQuota(button.dataset.url, '{}');
                button.textContent = 'در صف ارسال مجدد';
                keepDisabled = true;
                notice(result.message || 'پیامک در صف ارسال مجدد قرار گرفت.', true);
                return;
            }
            if (button.matches('[data-sq-check-code]')) {
                await checkOtpState(request);
                if (otpActive(request)) input?.focus();
                return;
            }
            if (button.matches('[data-sq-send-otp]')) {
                const started = Date.now();
                request.dataset.sqOtpSent = '0';
                renderOtp(request);
                if (status) status.textContent = 'در انتظار پاسخ سرویس پیامک…';
                const result = await send(request.dataset.sqSendUrl, {});
                if (Number(result.version) !== version) {
                    throw Object.assign(Error('وضعیت درخواست تغییر کرده است. آخرین وضعیت را دوباره بررسی کنید.'), {reviewRequired:true});
                }
                request.dataset.sqOtpSent = '1';
                if (status) status.textContent = codeGuidance;
                const count = Number(request.dataset.sqBurstEnd || 0) > Date.now() ? Number(request.dataset.sqSendCount || 0) + 1 : 1;
                request.dataset.sqSendCount = String(count);
                request.dataset.sqBurstEnd = String(Date.now() + 900000);
                const delay = count >= Number(request.dataset.sqSendLimit || 3) ? 900 : Number(request.dataset.sqResendDelay || 60);
                const ttl = Number(request.dataset.sqOtpTtl || 300) - (Date.now() - started) / 1000;
                startOtpClock(request, ttl, delay);
                if (otpActive(request)) input?.focus();
                return;
            }

            let result;
            const forwarding = button.matches('[data-sq-forward]');
            const systemApproval = button.matches('[data-sq-system-approve]');
            const approving = systemApproval || button.matches('[data-sq-approve]');
            if (forwarding) {
                const reason = request.querySelector('[data-sq-forward-reason]')?.value?.trim() || '';
                result = await send(button.dataset.url, {action:'forward', reason});
            } else if (systemApproval) {
                result = await send(request.dataset.sqApproveUrl, {system_approve: 1});
            } else if (approving) {
                const code = normalizeOtpDigits(input?.value?.trim() || '');
                if (!otpActive(request) || !/^\d{6}$/.test(code)) {
                    throw Error('ابتدا کد پیامکی را ارسال کنید و کد شش‌رقمی را وارد کنید.');
                }
                result = await send(request.dataset.sqApproveUrl, {code});
            } else {
                const field = request.querySelector('[data-sq-reject-reason]');
                const reason = field?.value?.trim() || '';
                if (reason.length < 5) {
                    field?.focus();
                    throw Error('برای رد درخواست، دلیل را با حداقل ۵ نویسه وارد کنید.');
                }
                result = await send(request.dataset.sqRejectUrl, {reason});
            }
            const confirmed = forwarding
                ? result.status === 'pending' && result.stage === 'executive'
                    && result.uuid === request.dataset.sqUuid && result.version === version + 1
                : approving ? ['approved', 'consumed'].includes(result.status) : result.status === 'rejected';
            if (!confirmed) {
                if (result.status === 'stale') {
                    const error = Error('اطلاعات پیش‌فاکتور تغییر کرده است. تصمیمی ثبت نشد. از فروشنده بخواهید دوباره درخواست بدهد.');
                    error.reviewRequired = true;
                    throw error;
                }
                throw Object.assign(Error('وضعیت درخواست تغییر کرده است. جزئیات را دوباره باز کنید.'), {reviewRequired:true});
            }
            request.dataset.sqLocked = '1';
            if (input) input.value = '';
            close();
            const panel = $('sf-panel');
            if (panel) {
                $('sf-quota-decision')?.remove();
                const summary = document.createElement('p');
                summary.id = 'sf-quota-decision';
                summary.className = 'sf-quota-feedback';
                summary.dataset.state = 'success';
                summary.setAttribute('role', 'status');
                summary.textContent = result.message || (forwarding ? 'درخواست به مدیر اجرایی ارجاع شد.'
                    : approving ? 'درخواست سهمیه تأیید شد.' : 'درخواست سهمیه رد شد.');
                panel.before(summary);
                summary.scrollIntoView?.({block:'nearest'});
                window.setTimeout(() => summary.remove(), 10000);
            }
            refresh(false);
        } catch (error) {
            // A refused resend can leave an older challenge intact. Only the authenticated
            // detail response can confirm this session's code and the real retry budget.
            if (button.matches('[data-sq-send-otp],[data-sq-approve]') && !error.quotaUnavailable && !error.reviewRequired) {
                if (button.matches('[data-sq-send-otp]') && status) status.textContent = 'ارسال تأیید نشد. وضعیت کد را بررسی کنید.';
                try { await checkOtpState(request); }
                catch (checkError) {
                    if (checkError.quotaUnavailable || checkError.reviewRequired) error = checkError;
                }
            }
            if (error.quotaUnavailable || (error.reviewRequired && !button.matches('[data-sq-retry-sms]'))) {
                request.dataset.sqLocked = '1';
                request.dataset.sqOtpSent = '0';
                if (input) input.value = '';
                request.querySelectorAll('button, input, textarea').forEach(control => { control.disabled = true; });
                request.querySelector('[data-sq-actions]')?.remove();
                if (error.quotaUnavailable) {
                    // Discard previously authorized details when the manager can no longer read them.
                    request.replaceChildren(feedback);
                } else {
                    const reload = request.querySelector('[data-sq-reload]');
                    if (reload) reload.hidden = false;
                    const badge = request.querySelector('[data-sq-status]');
                    if (badge) {
                        badge.className = 'sf-quota-status is-stale';
                        badge.textContent = 'نیازمند بازبینی';
                    }
                }
                if (feedback) feedback.className = 'sf-quota-note';
                appendPendingLink(request, pendingUrl());
                refresh(false);
            }
            if (button.matches('[data-sq-approve]') && input) input.value = '';
            notice(error.message || 'عملیات انجام نشد. دوباره تلاش کنید.', false);
        } finally {
            if (!keepDisabled) {
                button.textContent = originalText;
                button.disabled = request.dataset.sqLocked === '1';
            }
            request.removeAttribute('aria-busy');
            delete request.dataset.sqBusy;
            delete request.dataset.busy;
            renderOtp(request);
        }
    });
    // The authenticated detail endpoint resolves the UUID independently of inbox pagination.
    const directUrl = root.querySelector('[data-sq-direct-url]')?.dataset.sqDirectUrl;
    if (directUrl) open(directUrl);
    initPickers(root);
    // Tooltips contain only nonzero data. The clicked link is the exact server query for the segment.
    function element(tag,className,text){const el=document.createElement(tag);if(className)el.className=className;if(text!==undefined)el.textContent=text;return el;}
    function hideTooltip(){if(tip)tip.hidden=true;if(tooltipTarget)tooltipTarget.removeAttribute('aria-describedby');tooltipTarget=null;}
    function positionTooltip(target){if(!tip||tip.hidden)return;const rect=target.getBoundingClientRect(),width=tip.offsetWidth,height=tip.offsetHeight;const left=Math.max(8,Math.min(innerWidth-width-8,rect.left+(rect.width-width)/2));let top=rect.top-height-8;if(top<8)top=rect.bottom+8;if(top+height>innerHeight-8)top=Math.max(8,innerHeight-height-8);tip.style.left=left+'px';tip.style.top=top+'px';}
    function showTooltip(target){if(!tip||drawer?.open)return;let data;try{data=JSON.parse(target.dataset.sfTip);}catch{return;}hideTooltip();tooltipTarget=target;target.setAttribute('aria-describedby','sf-tooltip');tip.replaceChildren();
        const header=element('div','sf-tip-heading'),dot=element('i','sf-tip-dot'),titles=element('div');dot.style.setProperty('--sf-color',data.color||'#4278df');titles.append(element('strong','',data.heading||''),element('small','',data.context||''));header.append(dot,titles);tip.append(header);
        const metrics=positive(data.metrics),breakdown=positive(data.breakdown);
        if(metrics.length){const line=element('div','sf-tip-metrics');for(const metric of metrics){const span=element('span');span.append(element('strong','',n(metric.count)),document.createTextNode(' '+metric.label));line.append(span);}tip.append(line);}else tip.append(element('p','sf-tip-share','موردی برای نمایش نیست'));
        if(data.share&&data.share.part>0&&data.share.total>0)tip.append(element('p','sf-tip-share',`${n(percentage(data.share.part,data.share.total))}٪ از ${n(data.share.total)} ${data.share.unit}`));
        if(breakdown.length){const list=element('div','sf-tip-breakdown');for(const row of breakdown){const item=element('div',row.tone||'');item.append(element('span','',row.label),element('strong','',n(row.count)));list.append(item);}tip.append(list);}
        tip.append(element('div','sf-tip-hint','مشاهدهٔ جزئیات با کلیک ←'));tip.hidden=false;positionTooltip(target);
    }
    const chartTarget=el=>el instanceof Element?el.closest('[data-sf-tip]'):null;
    root.addEventListener('pointerover',e=>{const target=chartTarget(e.target);if(target&&target!==chartTarget(e.relatedTarget))showTooltip(target);});
    root.addEventListener('pointerout',e=>{if(chartTarget(e.target)&&chartTarget(e.target)!==chartTarget(e.relatedTarget))hideTooltip();});
    root.addEventListener('focusin',e=>{const target=chartTarget(e.target);if(target)showTooltip(target);});
    root.addEventListener('focusout',e=>{if(chartTarget(e.target))hideTooltip();});
    window.addEventListener('scroll',()=>{if(tooltipTarget?.isConnected&&(tooltipTarget.matches(':hover')||tooltipTarget.matches(':focus-visible')))positionTooltip(tooltipTarget);else hideTooltip();},{capture:true,passive:true});
    window.addEventListener('resize',hideTooltip);document.addEventListener('keydown',e=>{if(e.key==='Escape')hideTooltip();});
    // Dragging proposes a new date only; the existing server-validated reschedule form commits it.
    root.addEventListener('dragstart',e=>{const source=e.target.closest('[data-sf-drag]');if(!source)return;drag={url:source.getAttribute('href'),time:source.dataset.time};e.dataTransfer.effectAllowed='move';e.dataTransfer.setData('text/plain','sales-followup');hideTooltip();});
    root.addEventListener('dragover',e=>{const target=e.target.closest('[data-sf-drop-date]');if(drag&&target){e.preventDefault();e.dataTransfer.dropEffect='move';target.classList.add('sf-drop-target');}});
    root.addEventListener('dragleave',e=>{const target=e.target.closest('[data-sf-drop-date]');if(target&&!target.contains(e.relatedTarget))target.classList.remove('sf-drop-target');});
    function clearDrag(){drag=null;root.querySelectorAll('.sf-drop-target').forEach(x=>x.classList.remove('sf-drop-target'));}
    root.addEventListener('drop',e=>{const target=e.target.closest('[data-sf-drop-date]');if(!target||!drag)return;e.preventDefault();const url=safeURL(drag.url);url.searchParams.set('new_date',target.dataset.sfDropDate);url.searchParams.set('new_time',target.dataset.sfDropTime||drag.time);clearDrag();open(url.href);});
    root.addEventListener('dragend',clearDrag);
})();
