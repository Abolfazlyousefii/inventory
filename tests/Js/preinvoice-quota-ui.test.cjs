const {test} = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');

const blade = fs.readFileSync(path.join(__dirname, '../../resources/views/preinvoice/create.blade.php'), 'utf8');
const layout = fs.readFileSync(path.join(__dirname, '../../resources/views/layouts/app.blade.php'), 'utf8');
const guard = fs.readFileSync(path.join(__dirname, '../../app/Services/SalesLimitGuard.php'), 'utf8');

test('approval-required quota feedback is amber and machine codes are excluded from visible errors', () => {
    assert.match(blade, /\$showQuotaGuidance\s*=\s*\$quotaNeedsApproval\s*\|\|\s*\$quotaSetupUnavailable\s*\|\|\s*\$dailyOrRangeLimit/);
    assert.match(blade, /\$showQuotaGuidance\s*\?\s*'alert-warning sales-quota-validation-warning'/);
    assert.match(blade, /except\(\['sales_quota', 'sales_limit'\]\)/);
    assert.match(layout, /!request\(\)->routeIs\('preinvoice\.create', 'preinvoice\.draft\.edit'\)/);
    assert.match(guard, /تعداد انتخاب‌شده از سهمیه عادی هفتگی بیشتر است/);
});

test('stale draft version is shown inline and does not adopt the newer version automatically', () => {
    assert.match(blade, /function showLocalDraftBanner\(message = ''\)/);
    assert.match(blade, /نسخه جدیدتری از این پیش‌نویس در سرور ذخیره شده است/);
    assert.match(blade, /if \(autosaveConflict\) \{[\s\S]*?showLocalDraftBanner\(/);
    assert.match(blade, /target="_blank" rel="noopener"/);
});

const vm = require('node:vm');
const quotaScript = fs.readFileSync(path.join(__dirname, '../../public/js/preinvoice-sales-quota.js'), 'utf8');
const flush = () => new Promise(resolve => setImmediate(resolve));
const line = {id:1215, variety_id:24134, source_warehouse_id:null, quantity:98};
const item = {
    product_id:1215, variant_id:24134,
    product:'PVD MAGSAFE', variant:'PVD MAGSAFE A17', code:'03115329600',
    requested:98, used:0, base_quantity:196, normal_cap:58, normal_remaining:58,
    absolute_cap:98, available_stock:196, excess:40, projected_usage:98, result:'approval_required',
};
const preview = {status:'approval_required', draft_uuid:'03100', document_version:'a'.repeat(64), items:[item]};
const pending = {status:'pending', request_id:2, version:3, uuid:'request-two'};
const approved = {...pending, status:'approved', server_time:'2026-12-26T14:00:00+03:30', approval_expires_at:'2026-12-26T14:00:20+03:30'};

// A DOM boundary for executing the actual event handlers without external browser dependencies.
class Control {
    listeners = {};
    dataset = {};
    children = [];
    value = '';
    textContent = '';
    addEventListener(name, fn) { this.listeners[name] = fn; }
    emit(name) { return this.listeners[name]?.(); }
    focus() { this.focused = true; }
    scrollIntoView() {}
    setAttribute() {}
    showModal() { this.open = true; }
    close() { this.open = false; this.emit('close'); }
    replaceChildren() { this.children = []; }
    append(...children) { this.children.push(...children); }
    get childElementCount() { return this.children.length; }
}
async function seller(initial = {status:'none'}, review = 'finance', savedDraft = true) {
    const controls = {};
    const get = id => controls[id] ??= new Control();
    const el = key => get('salesQuotaRequest' + key);
    const panel = el('Panel');
    panel.hidden = true;
    panel.querySelector = get;
    panel.dataset = {review, previewUrl:'/preview', statusUrl:'/status/__UUID__', requestUrl:'/create', cancelUrlTemplate:'/cancel/__UUID__'};
    const state = {draft_uuid:'03100', customer_id:3159, products:[{...line}]};
    const window = new Control();
    const document = new Control();
    document.getElementById = get;
    document.createElement = () => new Control();
    window.crypto = require('node:crypto').webcrypto;
    window.confirm = () => true;
    window.PreinvoiceQuotaBridge = {
        snapshot:() => structuredClone(state), draftUuid:() => state.draft_uuid,
        canAutoSubmit:() => review === 'manager' && savedDraft,
        ensureSaved:async () => state.draft_uuid, csrf:() => 'csrf'
    };
    const calls = [], timers = new Map(), responses = [initial];
    let last = 0;
    async function fetch(url, options) {
        const payload = options.body && JSON.parse(options.body);
        calls.push({url, payload, options});
        const data = await responses.shift();
        if (!data || data instanceof Error) throw data || new Error('unexpected network request');
        const status = data.http ?? 200;
        return {ok:status === 200, status, json:async () => ({ok:true, ...data})};
    }
    const navigator = {onLine:true};
    vm.runInNewContext(quotaScript, {
        document, window, navigator, fetch, AbortController,
        setTimeout(fn, delay) { timers.set(++last, {fn, delay}); return last; },
        clearTimeout(id) { timers.delete(id); }
    });
    async function poll(delay, result) {
        assert.equal(timers.size, 1);
        const [{fn, delay:scheduled}] = timers.values();
        assert.equal(scheduled, delay);
        timers.clear();
        responses.push(result);
        await fn();
    }
    await flush();
    return {get, el, panel, state, window, document, navigator, calls, responses, timers, poll,
        submit: window.PreinvoiceQuota.beforeSubmit, changed: window.PreinvoiceQuota.changed};
}

test('weekly approval sends the seller to manager review when the workflow is enabled', async () => {
    const s = await seller(approved, 'manager');
    assert.match(s.get('[data-sales-quota-status]').textContent, /به مدیر فروش ارسال کنید/);
});

const special = {...preview, requires_executive:true, items:[{
    ...item, result:'absolute_limit', absolute_available:49, base_quantity:98, available_stock:98,
    normal_cap:29, normal_remaining:29, absolute_cap:49, excess:69,
}]};

test('above 50% the seller requests both reviews once and follows the manager and executive stages to submission', async () => {
    const s = await seller({...pending, status:'expired'}, 'manager');
    s.responses.push(special);
    await s.el('Open').emit('click');
    assert.equal(s.el('Submit').disabled, false);
    assert.equal(s.panel.dataset.tone, 'warning');
    assert.match(s.get('salesQuotaDialogTitle').textContent, /فروش ویژه/);
    assert.equal(s.get('salesQuotaLevels').dataset.stage, 'executive');
    assert.match(s.el('Feedback').textContent, /مدیر فروش.*مدیر داخلی/);
    assert.match(s.el('Help').textContent, /خودکار.*بررسی شرایط فروش/);
    const card = s.el('Items').children[0];
    assert.match(card.children[0].children[1].textContent, /بیش از ۵۰٪.*مدیر داخلی/);
    assert.deepEqual(card.children[1].children.map(m => m.children[1].textContent), ['۲۹','۹۸','۶۹']);
    const reason = 'درخواست مشتری برای سفارش عمده';
    const first = {...pending, requires_executive:true, stage:'manager', reason};
    s.el('Reason').value = reason;
    s.responses.push(first);
    await Promise.all([s.el('Submit').emit('click'), s.el('Submit').emit('click')]);
    assert.equal(s.calls[2].payload.auto_submit, 1);
    assert.equal(s.calls[2].payload.reason, reason);
    assert.match(s.get('[data-sales-quota-title]').textContent, /مدیر فروش/);
    assert.equal(s.window.PreinvoiceQuota.isPending(), true);
    assert.match(s.get('[data-sales-quota-status]').textContent, /مدیر داخلی/);
    assert.match(s.get('[data-sales-quota-reason]').textContent, /سفارش عمده/);
    await s.poll(5000, {...first, stage:'executive', version:4, can_cancel:false});
    assert.match(s.get('[data-sales-quota-title]').textContent, /در انتظار تأیید مدیر داخلی/);
    assert.match(s.get('[data-sales-quota-status]').textContent, /مدیر فروش.*تأیید/);
    assert.equal(s.el('Cancel').hidden, true);
    await s.poll(5000, {...first, stage:'executive', status:'consumed', submitted_to_manager:true});
    assert.equal(s.panel.dataset.tone, 'approved');
    assert.equal(s.window.PreinvoiceQuota.isPending(), false);
    assert.equal(s.window.PreinvoiceQuota.isSubmitted(), true);
    assert.equal(s.el('FollowUp').hidden, false);
    assert.match(s.get('[data-sales-quota-status]').textContent, /بررسی شرایط فروش/);
    assert.equal(s.el('Open').hidden, true);
    assert.equal(s.timers.size, 0);
    assert.equal(await s.submit(), false);
    assert.deepEqual(s.calls.map(c => c.url), ['/status/03100','/preview','/create','/status/03100','/status/03100']);
});

test('up to and including 50% the manager alone reviews the quota and the manual fallback remains available', async () => {
    const s = await seller({status:'none'}, 'manager');
    s.responses.push({...preview, requires_executive:false});
    assert.equal(await s.submit(), false);
    assert.match(blade, /تا ۳۰٪.*فروشنده[\s\S]*بیش از ۳۰٪ تا ۵۰٪.*مدیر فروش[\s\S]*بیش از ۵۰٪ تا ۱۰۰٪.*مدیر داخلی/);
    assert.equal(s.get('salesQuotaLevels').dataset.stage, 'manager');
    assert.match(s.el('Feedback').textContent, /مدیر فروش/);
    assert.doesNotMatch(s.el('Feedback').textContent, /مدیر داخلی/);
    s.el('Reason').value = 'مشتری درخواست ارسال یکجا دارد';
    s.responses.push({...pending, requires_executive:false, stage:'manager'});
    await s.el('Submit').emit('click');
    assert.equal(s.calls[2].payload.auto_submit, 1);
    assert.doesNotMatch(s.get('[data-sales-quota-status]').textContent, /مدیر داخلی/);
    await s.poll(5000, approved);
    assert.equal(s.window.PreinvoiceQuota.isPending(), false);
    assert.equal(s.window.PreinvoiceQuota.isSubmitted(), false);
    assert.equal(s.el('FollowUp').hidden, true);
    assert.match(s.get('[data-sales-quota-status]').textContent, /به مدیر فروش ارسال کنید/);
    s.responses.push({status:'normal', active_request_status:'approved', draft_uuid:'03100'}, approved);
    assert.equal(await s.submit(), true);
});

test('a returned order requests quota only and an executive rejection identifies the reviewer', async () => {
    const s = await seller({status:'none'}, 'manager', false);
    s.responses.push(special);
    assert.equal(await s.submit(), false);
    assert.doesNotMatch(s.el('Help').textContent, /خودکار/);
    s.el('Reason').value = 'مشتری سفارش را افزایش داده است';
    s.responses.push({...pending, requires_executive:true, stage:'manager'});
    await s.el('Submit').emit('click');
    assert.equal(Object.hasOwn(s.calls[2].payload, 'auto_submit'), false);
    await s.poll(5000, {...pending, stage:'executive', status:'rejected', decision_reason:'موجودی محدود است'});
    assert.match(s.get('[data-sales-quota-status]').textContent, /مدیر داخلی.*موجودی محدود است/);
    assert.equal(s.el('Open').hidden, false);
    assert.equal(s.el('Cancel').hidden, true);
});

test('pending executive review cannot be duplicated by a stale tab or a failed status refresh', async () => {
    const s = await seller({status:'none'}, 'manager');
    const executive = {...pending, requires_executive:true, stage:'executive'};
    s.responses.push({...special, active_request_status:'pending'}, executive);
    assert.equal(await s.submit(), false);
    assert.equal(s.window.PreinvoiceQuota.isPending(), true);
    assert.equal(s.el('Open').hidden, true);
    s.responses.push(special, new Error('offline'));
    assert.equal(await s.submit(), false);
    assert.equal(s.el('Submit').disabled, true);
    assert.deepEqual(s.calls.map(c => c.url), ['/status/03100','/preview','/status/03100','/preview','/status/03100']);
});

test('a known pending request still blocks submission if its details cannot be loaded on the first review', async () => {
    const s = await seller({status:'none'}, 'manager');
    s.responses.push({...special, active_request_status:'pending'}, new Error('offline'));
    assert.equal(await s.submit(), false);
    assert.equal(s.el('Submit').disabled, true);
    assert.equal(s.get('salesQuotaReviewRetry').hidden, false);
    assert.deepEqual(s.calls.map(c => c.url), ['/status/03100','/preview','/status/03100']);
});

test('stock insufficiency blocks the whole basket and reports available stock, not the manager threshold', async () => {
    const s = await seller();
    s.responses.push({...special, status:'blocked', items:[...special.items, {
        ...item, result:'stock', available_stock:60, absolute_available:49, requested:61,
    }]});
    assert.equal(await s.submit(), false);
    assert.equal(s.el('Submit').disabled, true);
    assert.equal(s.panel.dataset.tone, 'blocked');
    assert.equal(s.get('salesQuotaLevels').hidden, true);
    assert.match(s.el('Feedback').textContent, /کسری موجودی/);
    assert.deepEqual(s.el('Items').children[1].children[1].children.map(m => m.children[1].textContent), ['۶۰','۶۱','۱']);
    assert.equal(s.el('Fields').hidden, true);
});

test('sellable quantities 1 through 4 with a normal assessment skip the quota dialog', async () => {
    for (const quantity of [1,2,3,4]) {
        const s = await seller({status:'none'}, 'manager');
        s.state.products[0].quantity = quantity;
        s.responses.push({status:'normal', draft_uuid:'03100', items:[]});
        assert.equal(await s.submit(), true);
        assert.equal(s.el('Dialog').open, undefined);
        assert.equal(s.calls.length, 2);
    }
});

test('exempt items with insufficient stock show the actual maximum and no percentage quota', async () => {
    const s = await seller();
    s.responses.push({...preview, status:'blocked', items:[{
        ...item, result:'stock', low_stock_exempt:true, available_stock:4, absolute_available:4, requested:5,
    }]});
    assert.equal(await s.submit(), false);
    const card = s.el('Items').children[0];
    assert.match(card.children[0].children[2].textContent, /معاف/);
    assert.deepEqual(card.children[1].children.map(el => el.children[0].textContent), ['موجودی', 'درخواست', 'کسری']);
    assert.deepEqual(card.children[1].children.map(el => el.children[1].textContent), ['۴','۵','۱']);
    assert.equal(s.el('Submit').disabled, true);
});

test('one reviewed request for all exceptions carries exact customer, products, version and stable retry key', async () => {
    const s = await seller();
    s.state.products.push({...line, variety_id:25000, source_warehouse_id:8, quantity:35});
    s.responses.push({...preview, items:[item, {...item, variant:'<img onerror=alert()>', requested:35}, {result:'normal'}]});
    assert.equal(await s.submit(), false);
    assert.equal(s.el('Items').childElementCount, 3); // two exceptions and one collapsed explanation
    assert.equal(s.el('Items').children[0].children[0].children[0].textContent, 'PVD MAGSAFE A۱۷');
    assert.equal(s.el('Items').children[0].children[1].childElementCount, 3);
    assert.match(s.el('Items').children[1].children[0].children[0].textContent, /<img/);
    assert.equal(s.el('Items').children[2].children[0].textContent, 'مبنای محاسبه');
    assert.deepEqual(s.calls[1].payload, s.state);
    s.el('Reason').value = '    ';
    await s.el('Submit').emit('click');
    assert.equal(s.calls.length, 2);
    s.el('Reason').value = '  نیاز به تعداد بیشتر  ';
    s.responses.push(new Error('Network failed'), pending);
    await s.el('Submit').emit('click');
    assert.equal(s.el('Dialog').open, true);
    await s.el('Submit').emit('click');
    assert.equal(s.el('Dialog').open, false);
    assert.deepEqual(s.calls[2].payload, s.calls[3].payload);
    assert.deepEqual(s.calls[2].payload, {...s.state, document_version:preview.document_version, request_key:s.calls[2].payload.request_key, reason:'نیاز به تعداد بیشتر'});
    assert.match(s.calls[2].payload.request_key, /^[a-f0-9-]{36}$/);
    assert.equal(s.calls[2].options.headers['X-CSRF-TOKEN'], 'csrf');
    assert.equal(s.el('Cancel').hidden, false);
    await s.poll(5000, approved);
    assert.equal(s.panel.dataset.tone, 'approved');
    assert.match(s.get('[data-sales-quota-status]').textContent, /به مالی ارسال کنید/);
    await s.poll(20250, {...approved, status:'expired'});
    assert.equal(s.panel.dataset.tone, 'warning');
    assert.equal(s.timers.size, 0);
    assert.deepEqual(s.calls.map(c => c.url), ['/status/03100','/preview','/create','/create','/status/03100','/status/03100']);
});

test('a late poll cannot restore old approval after a warehouse change, while ordering alone is harmless', async () => {
    const s = await seller(pending);
    let resolve;
    s.responses.push(new Promise(done => { resolve = done; }));
    const refresh = s.window.emit('focus');
    await s.window.emit('focus');
    assert.equal(s.calls.length, 2);
    s.state.products = [{...line, quantity:48}, {...line, quantity:50}];
    s.changed();
    assert.equal(s.calls[1].options.signal.aborted, false);
    s.state.products[0].source_warehouse_id = 4;
    s.changed();
    assert.equal(s.calls[1].options.signal.aborted, true);
    resolve(approved);
    await refresh;
    assert.equal(s.panel.dataset.tone, 'warning');
    assert.equal(s.el('Cancel').hidden, true);
    assert.equal(s.timers.size, 0);
});

test('approval status uses bounded backoff, visibility/network pause and session recovery without clearing a draft', async () => {
    const s = await seller(pending);
    for (const delay of [5000,10000,20000,30000]) await s.poll(delay, new Error('offline'));
    assert.equal(s.el('Cancel').hidden, false);
    s.document.hidden = true;
    await s.document.emit('visibilitychange');
    assert.equal(s.timers.size, 0);
    s.document.hidden = false;
    s.responses.push(pending);
    await s.document.emit('visibilitychange');
    s.navigator.onLine = false;
    await s.window.emit('offline');
    assert.equal(s.timers.size, 0);
    s.navigator.onLine = true;
    s.responses.push({http:419});
    await s.window.emit('online');
    assert.equal(s.timers.size, 0);
    assert.match(s.get('[data-sales-quota-connection]').textContent, /نشست شما/);
    assert.deepEqual(s.state.products, [line]);
    s.responses.push({...pending, status:'rejected', decision_reason:'موجودی محدود است'});
    await s.el('Refresh').emit('click');
    assert.match(s.get('[data-sales-quota-status]').textContent, /موجودی محدود است/);
    assert.equal(s.el('Open').hidden, false);
});

test('manual review waits for autosave and prevents requests after a server conflict, preserving the typed reason', async () => {
    const s = await seller({...pending, status:'expired'});
    s.window.PreinvoiceQuotaBridge.ensureSaved = async () => { throw new Error('پیش‌نویس به‌روز نیست'); };
    await s.el('Open').emit('click');
    assert.equal(s.calls.length, 1);
    assert.equal(s.el('Submit').disabled, true);
    s.window.PreinvoiceQuotaBridge.ensureSaved = async () => '03100';
    s.responses.push(preview, {http:409, message:'نسخه قدیمی است'});
    await s.get('salesQuotaReviewRetry').emit('click');
    s.el('Reason').value = 'نیاز به تعداد بیشتر';
    await s.el('Submit').emit('click');
    assert.equal(s.el('Reason').value, 'نیاز به تعداد بیشتر');
    assert.equal(s.el('Submit').disabled, true);
    assert.equal(s.get('salesQuotaReviewRetry').hidden, false);
    await s.el('Submit').emit('click');
    assert.equal(s.calls.length, 3);
});

test('returned proposal mismatch never modifies the seller lines or presents an unrelated approval as valid', async () => {
    const s = await seller({...approved, proposed_only:true, proposed_lines:[{...line, quantity:49}]});
    assert.equal(s.panel.dataset.tone, 'warning');
    assert.equal(s.state.products[0].quantity, 98);
    assert.equal(s.el('Open').hidden, false);
    s.responses.push({...pending, status:'cancelled'});
    await s.el('Cancel').emit('click');
    assert.equal(s.calls[1].url, '/cancel/request-two');
    assert.deepEqual(s.calls[1].payload, {version:3});
    assert.equal(s.el('Cancel').hidden, true);
});

test('cached pending cannot block a fresh review after expiry, or duplicate an already pending request', async () => {
    const s = await seller(pending);
    s.responses.push(preview, pending, preview, {...pending, status:'expired'});
    assert.equal(await s.submit(), false);
    assert.equal(s.el('Dialog').open, undefined);
    assert.equal(await s.submit(), false);
    assert.equal(s.el('Dialog').open, true);
    assert.equal(s.el('Submit').disabled, false);
});

test('disabled approval setup uses amber guidance, without enabling a request', async () => {
    const s = await seller();
    s.responses.push({...preview, status:'blocked', message:'برای بررسی تنظیمات با مدیر فروش هماهنگ کنید.'});
    assert.equal(await s.submit(), false);
    assert.equal(s.panel.dataset.tone, 'warning');
    assert.match(s.el('Feedback').textContent, /مدیر فروش/);
    assert.equal(s.el('Submit').disabled, true);
    assert.equal(s.el('Open').hidden, true);
});

test('a change during preview cannot post a request for the previous customer', async () => {
    const s = await seller();
    let resolve;
    s.responses.push(new Promise(done => { resolve = done; }));
    const reviewing = s.submit();
    s.state.customer_id = 3160;
    s.changed();
    resolve(preview);
    assert.equal(await reviewing, false);
    assert.equal(s.el('Submit').disabled, true);
    assert.equal(s.get('salesQuotaReviewRetry').hidden, false);
    await s.el('Submit').emit('click');
    assert.equal(s.calls.length, 2);
});

test('only explicit submission can continue to the final guarded route for ordinary or approved sales', async () => {
    const s = await seller();
    s.responses.push({status:'normal', draft_uuid:'03100'}, {http:503}, {http:409});
    assert.equal(await s.submit(), true);
    assert.equal(await s.submit(), true);
    assert.equal(await s.submit(), false);
    const a = await seller(approved);
    a.responses.push(new Error('timeout'));
    assert.equal(await a.submit(), true);
    assert.equal(a.calls.length, 2);
    assert.doesNotMatch(quotaScript, /\.submit\(|requestSubmit\(|location\.|localStorage|submission_token/);
});

test('each closed request can start a new review on the same draft, with no automatic POST to create', async () => {
    for (const status of ['stale','expired','rejected','cancelled']) {
        const s = await seller({...pending, status, decision_reason:'دلیل مدیر'});
        assert.equal(s.el('Open').textContent, 'بررسی و درخواست مجدد');
        assert.equal(s.el('Open').hidden, false);
        assert.equal(s.el('Cancel').hidden, true);
        if (status === 'rejected') assert.match(s.get('[data-sales-quota-status]').textContent, /دلیل مدیر/);
        s.responses.push(preview);
        await s.el('Open').emit('click');
        assert.equal(s.el('Submit').textContent, 'ارسال درخواست مجدد');
        await s.el('Submit').emit('click'); // blank reason
        assert.deepEqual(s.calls.map(c => c.url), ['/status/03100','/preview']);
        s.el('Reason').value = 'درخواست مشتری برای خرید بیشتر';
        s.responses.push({...pending, request_id:3, uuid:'request-three', version:1});
        await s.el('Submit').emit('click');
        assert.equal(s.calls[2].url, '/create');
        assert.equal(s.calls[2].payload.draft_uuid, '03100');
        assert.equal(s.calls[2].payload.document_version, preview.document_version);
        assert.equal(s.el('Open').hidden, true);
        assert.match(s.get('[data-sales-quota-title]').textContent, /درخواست ۳/);
        assert.equal(s.timers.size, 1);
    }
});

test('a pending request hidden by team scope explains the fix, stays cancellable and reuses a restored pending request', async () => {
    const message = 'از مسئول فروش بخواهید مسیر گزارش‌دهی را در «مشخصات سازمانی» بررسی کند.';
    const s = await seller({...pending, status:'stale', can_cancel:true, review_blocker:'team', message});
    assert.match(s.get('[data-sales-quota-title]').textContent, /عضویت در تیم/);
    assert.equal(s.get('[data-sales-quota-status]').textContent, message);
    assert.equal(s.el('Cancel').hidden, false);
    assert.equal(s.el('Open').textContent, 'بررسی دوباره سهمیه');
    s.responses.push({...preview, status:'blocked', review_blocker:'team', message});
    await s.el('Open').emit('click');
    assert.equal(s.el('Submit').hidden, true);
    assert.equal(s.el('Open').hidden, false);
    assert.equal(s.get('salesQuotaReviewRetry').hidden, false);
    assert.equal(s.panel.dataset.tone, 'warning');
    s.responses.push({...preview, active_request_status:'pending'}, pending);
    await s.get('salesQuotaReviewRetry').emit('click');
    assert.equal(s.el('Dialog').open, false);
    assert.match(s.get('[data-sales-quota-title]').textContent, /درخواست ۲/);
    assert.equal(s.el('Open').hidden, true);
    assert.deepEqual(s.calls.map(c => c.url), ['/status/03100','/preview','/preview','/status/03100']);
});

test('reviewing a restored approval shows its expiry and never submits the document', async () => {
    const s = await seller({...pending, status:'stale'});
    s.responses.push({status:'normal', active_request_status:'approved', draft_uuid:'03100'}, approved);
    await s.el('Open').emit('click');
    assert.equal(s.el('Dialog').open, false);
    assert.match(s.get('[data-sales-quota-status]').textContent, /اعتبار تا/);
    assert.equal(s.panel.dataset.tone, 'approved');
    assert.deepEqual(s.calls.map(c => c.url), ['/status/03100','/preview','/status/03100']);
});

test('a dismissed first review can be opened again after focus without a request being created', async () => {
    const s = await seller();
    s.responses.push(preview, {status:'none'}, preview);
    await s.submit();
    await s.el('Close').emit('click');
    await s.window.emit('focus');
    assert.equal(s.panel.hidden, false);
    assert.equal(s.el('Open').hidden, false);
    await s.el('Open').emit('click');
    assert.equal(s.el('Submit').hidden, false);
    assert.deepEqual(s.calls.map(c => c.url), ['/status/03100','/preview','/status/03100','/preview']);
});

test('a consumed approval cannot be resubmitted even when the displayed proposal is different', async () => {
    const s = await seller({...approved, status:'consumed', proposed_only:true, proposed_lines:[{...line, quantity:7}]});
    assert.equal(s.el('Open').hidden, true);
    assert.equal(s.el('Cancel').hidden, true);
    assert.equal(s.timers.size, 0);
});

// Exercise the real cart bridge with a central line and an independent showroom line.
function attachCart(s) {
    const items = s.state.products.map(row => ({...row, variant_id:row.variety_id, price:9900}));
    const calls = [];
    const method = blade.match(/setQuotaQuantity: (\(productId,[\s\S]*?\n +\}),\s*\n +snapshot:/)[1];
    s.window.PreinvoiceQuotaBridge.setQuotaQuantity = vm.runInNewContext('(' + method + ')', {
        window:s.window, groupedSelections:{[line.id]:{items}}, isHydratingLocalDraft:false,
        isSubmittingProgrammatically:false, isSavingGroupSelection:false, autosaveConflict:false,
        renderGroupSummary:() => calls.push('render'),
        updateTotal() {
            calls.push('totals');
            items.forEach((row, i) => { s.state.products[i].quantity = row.quantity; });
            s.changed();
        },
        confirmAutosaveChanges:() => calls.push('confirm'),
    });
    s.window.PreinvoiceQuotaBridge.ensureSaved = async () => calls.push('save');
    return {items, calls};
}

test('reduce and undo affect only the central variant, save and preview again without submitting', async () => {
    const s = await seller();
    s.state.products.push({...line, source_warehouse_id:8, quantity:9});
    const cart = attachCart(s);
    s.responses.push(preview, {status:'normal', draft_uuid:'03100', items:[]}, special);
    await s.submit();
    const reduce = s.el('Items').children[0].children[2];
    assert.match(reduce.textContent, /کاهش به ۵۸ عدد/);
    s.el('Reason').value = 'دلیل سفارش مشتری';
    await reduce.emit('click');
    assert.deepEqual(cart.calls, ['render','totals','confirm','save']);
    assert.equal(s.el('Items').hidden, true);
    assert.equal(s.el('Submit').disabled, true);
    assert.equal(s.get('salesQuotaAdjustment').hidden, false);
    assert.deepEqual(s.calls[2].payload.products.map(r => r.quantity), [58,9]);
    assert.deepEqual(cart.items.map(row => row.price), [9900,9900]);
    await s.get('salesQuotaUndo').emit('click');
    assert.equal(s.get('salesQuotaAdjustment').hidden, true);
    assert.deepEqual(s.state.products.map(r => r.quantity), [98,9]);
    assert.equal(s.get('salesQuotaLevels').dataset.stage, 'executive');
    assert.equal(s.el('Reason').value, 'دلیل سفارش مشتری');
    assert.deepEqual(s.calls.map(c => c.url), ['/status/03100','/preview','/preview','/preview']);
});

test('a stale shortcut cannot change quantities for another customer or create an approval', async () => {
    const s = await seller();
    const cart = attachCart(s);
    s.responses.push(preview);
    await s.submit();
    const reduce = s.el('Items').children[0].children[2];
    s.state.customer_id++;
    await reduce.emit('click');
    assert.deepEqual(cart.calls, []);
    assert.equal(s.el('Submit').disabled, true);
    assert.equal(s.get('salesQuotaReviewRetry').hidden, false);
    assert.equal(s.calls.length, 2);
});

test('zero allowance or a split central line never offers an implicit removal', async () => {
    for (const split of [true, false]) {
        const s = await seller();
        if (split) s.state.products.push({...line, quantity:1});
        attachCart(s);
        s.responses.push({...preview, items:[{...item, normal_available:split ? 58 : 0}]});
        await s.submit();
        assert.equal(s.el('Items').children[0].childElementCount, 2);
        assert.equal(s.el('Submit').disabled, false);
    }
});
