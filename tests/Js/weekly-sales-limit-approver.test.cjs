const {test} = require('node:test');
const assert = require('node:assert/strict');
const {readFileSync} = require('node:fs');
const {join} = require('node:path');
const vm = require('node:vm');

const source = readFileSync(join(__dirname, '../../public/js/warehouse-sales-limits.js'), 'utf8');

async function app(settings = {}, state = {}, row = {}) {
    const nodes = new Map();
    function node(selector) {
        if (!nodes.has(selector)) nodes.set(selector, {
            value: '', dataset: {}, textContent: '', querySelector: node,
            querySelectorAll(s) {
                if (s === '[data-mode]') return ['percent', 'count', 'hybrid'].map(mode => {
                    const button = node('mode-' + mode);
                    button.dataset.mode = mode;
                    return button;
                });
                const action = s.match(/^\[data-(\w+)\]$/)?.[1];
                if (!action || !node('#saved-rules').innerHTML?.includes('data-' + action + '="10"')) return [];
                node(action).dataset[action] = '10';
                return [node(action)];
            },
            setAttribute() {}, removeAttribute() {}, replaceChildren() {}, reset() {},
            focus() {}, scrollIntoView() {}, showModal() { this.open = true; }, close() { this.open = false; },
            previousElementSibling: {insertAdjacentHTML() {}},
        });
        return nodes.get(selector);
    }
    node('#sales-limits-boot').textContent = JSON.stringify({base: '/limits', categories: [], csrf: 'csrf-token', weeklyThreshold: 5});
    node('#weekly-approver').options = [{value: '', textContent: 'انتخاب'}, {value: '160', textContent: 'مدیر <فروش>'}];
    const rows = [{key: '1:2', product: 'کالا', variant: 'مدل', stock: 98, limit: 29, absolute_limit: 49, ...row}];
    const summary = {count: 1, limit: rows[0].limit, stock: rows[0].stock, remaining: rows[0].limit, rows};
    const rule = {
        id: 10, version: 1, target_name: 'هفتگی', summary, snapshot: summary, ...state,
        settings: {
            level: 'all_variants', scope: 'customer', period: 'week', mode: 'percent', percent_bps: 3000, allocation: 'each',
            minimum: 0, override_enabled: true, ...settings,
        },
    };
    node.posts = [];
    node.previews = [];
    node.lookups = [];
    node.variants = {data: [{id: 7}, {id: 11}], total: 2, has_more: false};
    let selected = [];
    node.detail = {...rule};
    vm.runInNewContext(source, {
        document: {getElementById: node, readyState: 'loading', addEventListener() {}},
        window: {SalesLimitPicker: () => ({close() {}, setLevel(level, rows = []) { selected = rows; }, selected: () => selected, busy: () => false})},
        crypto: {randomUUID: () => 'key'}, URLSearchParams, clearTimeout, AbortController,
        setTimeout() {},
        fetch: async (url, options) => {
            if (url.includes('/lookup?')) {
                node.lookups.push(url);
                return {ok: true, json: async () => node.variants};
            }
            if (url.endsWith('/preview')) node.previews.push(JSON.parse(options.body));
            if (options.method === 'POST' && !url.endsWith('/preview')) {
                node.posts.push({url, csrf: options.headers['X-CSRF-TOKEN'], body: JSON.parse(options.body)});
                if (node.failure) return {ok: false, status: 422, json: async () => ({message: node.failure})};
                if (url.endsWith('/rules')) return {ok: true, json: async () => ({id: 11, version: 1, snapshot: summary})};
            }
            return {ok: true, json: async () => url.endsWith('/preview') ? summary :
                url.includes('/rules/10') ? node.detail : {data: [rule], total: 1}};
        },
    });
    await new Promise(resolve => setImmediate(resolve));
    return node;
}

test('saved weekly rule shows the assigned manager and escapes names in the detail dialog', async () => {
    const node = await app({override_approver_user_id: 160, approver_user_id: 3});
    await node('inspect').onclick();
    const html = node('#history-content').innerHTML;
    assert.match(html, /مدیر &lt;فروش&gt; \(شناسه ۱۶۰\)/);
    assert.match(html, /۵۰٪.*ارجاع مدیر فروش و تأیید نهایی مدیر داخلی/);
    assert.doesNotMatch(html, /OTP|پیامک|مهندس دست‌آموز|مدیر <فروش>/);
});

test('disabled, legacy, missing and ineligible approvers are distinct and never display account zero', async () => {
    for (const [settings, expected] of [
        [{override_enabled: false, override_approver_user_id: 160}, /درخواست استثنا غیرفعال است/],
        [{approver_user_id: 160}, /شناسه ۱۶۰/],
        [{}, /انتخاب نشده/],
        [{override_approver_user_id: 12}, /۱۲ در فهرست مدیران مجاز نیست/],
    ]) {
        const node = await app(settings);
        await node('inspect').onclick();
        const html = node('#history-content').innerHTML;
        assert.match(html, expected);
        assert.doesNotMatch(html, /شناسه(?: حساب:)? ۰/);
    }
});

test('weekly preview identifies the manager and simulation respects prior spending and disabled exceptions', async () => {
    for (const enabled of [true, false]) {
        const node = await app();
        node('#level').value = 'all_variants';
        node('#level').onchange();
        node('#weekly-override-enabled').checked = enabled;
        node('#weekly-approver').value = '160';
        await node('#wizard-next').onclick();
        await node('#wizard-next').onclick();
        assert.equal(node.lookups.length, 0);
        assert.equal(node.previews[0].level, 'all_variants');
        assert.equal(node.previews[0].percent, '30');
        assert.equal(node.previews[0].override_enabled, enabled);
        assert.equal(node.previews[0].override_approver_user_id, enabled ? 160 : null);
        assert.match(node('#preview-note').textContent, enabled ? /مدیر <فروش> \(شناسه ۱۶۰\)/ : /استثنا غیرفعال/);
        node('#test-item').value = '1:2';
        node('#test-spent').value = '۹';
        const check = (quantity, status, message) => {
            node('#test-quantity').value = quantity;
            node('#test-order').onclick();
            assert.equal(node('#test-result').className, status);
            assert.match(node('#test-result').textContent, message);
        };
        check('۲۰', 'test-result ok', /مجاز است/);
        if (enabled) {
            assert.match(node('#preview-note').textContent, /۵۰٪.*ارجاع مدیر فروش و تأیید نهایی مدیر داخلی/);
            assert.match(node('#preview-items').innerHTML, /سقف تأیید مدیر فروش/);
            check('۴۰', 'preview-note', /درخواست استثنا ثبت کند.*تأیید مدیر فروش.*کافی است/);
            assert.doesNotMatch(node('#test-result').textContent, /مدیر داخلی|OTP|پیامک/);
            check('۴۱', 'preview-note', /ارجاع مدیر فروش و تأیید نهایی مدیر داخلی/);
            check('۹۸', 'preview-note', /ارجاع مدیر فروش و تأیید نهایی مدیر داخلی/);
            check('۹۹', 'test-result bad', /موجودی کافی نیست/);
        } else {
            assert.doesNotMatch(node('#preview-note').textContent, /مدیر داخلی|ارجاع/);
            check('۴۰', 'test-result bad', /غیرفعال است. حداکثر ۲۰/);
            check('۴۱', 'test-result bad', /غیرفعال است. حداکثر ۲۰/);
        }
    }
});

test('weekly low-stock exemption respects available stock regardless of prior spending or exception settings', async () => {
    for (const enabled of [true, false]) {
        const node = await app({}, {}, {stock: 4, limit: 4, absolute_limit: 4, low_stock_exempt: true});
        node('#level').value = 'all_variants';
        node('#level').onchange();
        node('#weekly-override-enabled').checked = enabled;
        node('#weekly-approver').value = '160';
        await node('#wizard-next').onclick();
        await node('#wizard-next').onclick();
        assert.match(node('#preview-note').textContent, /۱ تا ۴/);
        assert.match(node('#weekly-override-help').textContent, /موجودی ۵ عدد و بیشتر/);
        assert.match(node('#rule-sentence').textContent, /موجودی ۵ عدد و بیشتر/);
        assert.match(node('#preview-items').innerHTML, /معاف از سهمیه هفتگی/);
        assert.doesNotMatch(node('#preview-items').innerHTML, /۵۰٪/);
        node('#test-item').value = '1:2';
        node('#test-spent').value = '۱۰۰';
        node('#test-quantity').value = '۴';
        node('#test-order').onclick();
        assert.equal(node('#test-result').className, 'test-result ok');
        assert.match(node('#test-result').textContent, /معاف است.*۰ عدد/);
        node('#test-quantity').value = '۵';
        node('#test-order').onclick();
        assert.equal(node('#test-result').className, 'test-result bad');
        assert.match(node('#test-result').textContent, /موجودی کافی نیست.*۴ عدد/);
    }
});

test('a weekly preview needs an explicit exemption flag, including historical data and stock of five', async () => {
    for (const row of [{stock: 4, limit: 1, absolute_limit: 2}, {stock: 5, limit: 1, absolute_limit: 2, low_stock_exempt: false}]) {
        const node = await app({}, {}, row);
        node('#level').value = 'all_variants';
        node('#level').onchange();
        node('#weekly-override-enabled').checked = true;
        node('#weekly-approver').value = '160';
        await node('#wizard-next').onclick();
        await node('#wizard-next').onclick();
        assert.doesNotMatch(node('#preview-items').innerHTML, /معاف/);
        node('#test-item').value = '1:2';
        node('#test-spent').value = '۱';
        node('#test-quantity').value = String(row.limit);
        node('#test-order').onclick();
        assert.equal(node('#test-result').className, 'preview-note');
        assert.match(node('#test-result').textContent, /درخواست استثنا ثبت کند/);
    }
});

test('only enabled weekly rules expose exception controls, separate from stopping the rule', async () => {
    for (const [settings, state] of [
        [{}, {enabled: false}], [{}, {enabled: true, archived: true}],
        [{level: 'variant', period: 'day'}, {enabled: true}],
    ]) {
        const node = await app(settings, state);
        assert.doesNotMatch(node('#saved-rules').innerHTML, /data-exceptions|data-recover/);
    }
    const node = await app({override_approver_user_id: 160}, {enabled: true, version: 7});
    assert.match(node('#saved-rules').innerHTML, /data-activate="10">توقف قانون/);
    await node('exceptions').onclick();
    assert.match(node('#history-content').innerHTML, /۳۰٪/);
    assert.match(node('#history-content').innerHTML, /اعتبار/);
    assert.equal(node.posts.length, 0);
    await node('#confirm-rule').onclick();
    assert.deepEqual(node.posts, [{url: '/limits/rules/10/activation', csrf: 'csrf-token',
        body: {version: 7, action: 'exceptions', override_enabled: false}}]);
    assert.equal(node('#rule-history').open, false);
});

test('resume preselects only an eligible approver, requires selection, and leaves the builder alone', async () => {
    for (const [id, expected] of [[160, '160'], [12, ''], [null, '']]) {
        const node = await app({override_enabled: false, override_approver_user_id: id}, {enabled: true});
        await node('exceptions').onclick();
        const field = node('#exception-approver');
        assert.match(node('#history-content').innerHTML, /۵۰٪.*ارجاع مدیر فروش و تأیید نهایی مدیر داخلی/);
        assert.equal(field.value, expected);
        assert.match(node('#history-content').innerHTML, /مدیر &lt;فروش&gt;/);
        field.value = '';
        await node('#confirm-rule').onclick();
        assert.equal(node.posts.length, 0);
        field.value = '160';
        await node('#confirm-rule').onclick();
        assert.deepEqual(node.posts[0].body, {version: 1, action: 'exceptions', override_enabled: true, override_approver_user_id: 160});
        assert.equal(node('#weekly-approver').value, '');
    }
});

test('recovery requires the server week, a reason and explicit consent; stopped rules recover and activate together', async () => {
    for (const enabled of [false, true]) {
        const node = await app({}, {enabled, weekly_recovery_week: '2027-01-02', version: 6});
        const list = node('#saved-rules').innerHTML;
        assert.equal(list.includes('data-activate='), enabled);
        assert.equal(list.includes('نیاز به بازیابی مبنا'), enabled);
        assert.match(list, enabled ? /بازیابی مبنا/ : /بازیابی و فعال‌سازی/);
        await node('recover').onclick();
        assert.match(node('#history-content').innerHTML, /موجودی/);
        const reason = node('#recovery-reason');
        reason.value = 'Scheduled capture missed';
        await node('#confirm-rule').onclick();
        node('#recovery-confirm').checked = true;
        for (const invalid of ['          ', 'too short', 'x'.repeat(1001)]) {
            reason.value = invalid;
            await node('#confirm-rule').onclick();
        }
        assert.equal(node.posts.length, 0);
        reason.value = '  Scheduled capture missed  ';
        await node('#confirm-rule').onclick();
        assert.deepEqual(node.posts, [{url: '/limits/rules/10/activation', csrf: 'csrf-token', body: {
            version: 6, action: enabled ? 'recover' : 'recover_and_activate',
            week_start: '2027-01-02', confirm: true, reason: 'Scheduled capture missed',
        }}]);
    }
});

test('changed week or rule version cancels review and a failed recovery stays visible', async () => {
    for (const change of [{weekly_recovery_week: '2027-01-09'}, {version: 2}, {enabled: false}]) {
        const node = await app({}, {enabled: true, weekly_recovery_week: '2027-01-02'});
        Object.assign(node.detail, change);
        await node('recover').onclick();
        assert.equal(node('.sl-confirm').hidden, true);
        assert.equal(node.posts.length, 0);
    }
    const node = await app({}, {enabled: true, weekly_recovery_week: '2027-01-02'});
    await node('recover').onclick();
    node.failure = 'خطا <انبار>';
    node('#recovery-confirm').checked = true;
    node('#recovery-reason').value = 'Test recovery reason';
    await Promise.all([node('#confirm-rule').onclick(), node('#confirm-rule').onclick()]);
    assert.equal(node.posts.length, 1);
    assert.equal(node('#rule-history').open, true);
    assert.equal(node('#weekly-action-error').textContent, node.failure);
    assert.equal(node('#confirm-rule').disabled, false);
});

test('recovered detail shows exact capture time and describes exclusion of earlier submissions', async () => {
    const node = await app({}, {enabled: true, weekly_period: {
        status: 'ready', capture_reason: 'manual_recovery', captured_at: '2027-01-02 09:14:27',
    }});
    await node('inspect').onclick();
    const html = node('#history-content').innerHTML;
    assert.match(html, /۰۹:۱۴:۲۷/);
    assert.match(html, /محاسبه نمی‌شوند/);
});

async function allVariantsForm() {
    const node = await app();
    node('#level').value = 'all_variants';
    node('#level').onchange();
    await node('#wizard-next').onclick();
    return node;
}

test('all variants accepts all six edits and saves exactly the ordinary rule previewed', async () => {
    const node = await allVariantsForm();
    for (const id of ['#scope', '#period', '#allocation', '#percent', '#minimum', 'mode-percent', 'mode-count', 'mode-hybrid']) {
        assert.ok(!node(id).disabled, id);
    }
    node('#percent').value = '۲۲';
    node('#percent').oninput();
    node('#minimum').value = '۱';
    node('#minimum').oninput();
    node('mode-count').onclick();
    assert.equal(node('#percent-field').hidden, true);
    node('mode-hybrid').onclick();
    node('#fixed').value = '۱۰';
    node('#fixed').oninput();
    node('#scope').value = 'seller';
    node('#scope').onchange();
    node('#allocation').value = 'shared';
    node('#allocation').onchange();
    await node('#wizard-next').onclick();
    assert.equal(node('#builder').dataset.step, 2);
    assert.equal(node.previews.length, 0);
    assert.match(node('#form-error').innerHTML, /روزانه/);
    node('#period').value = 'day';
    node('#period').onchange();
    assert.equal(node('#weekly-settings').hidden, true);
    node('#wizard-back').onclick();
    await node('#wizard-next').onclick();
    await node('#wizard-next').onclick();
    const expected = {level: 'variant', target_ids: [7, 11], allocation: 'shared', mode: 'hybrid', percent: '22',
        fixed: '10', minimum: '1', scope: 'seller', period: 'day', date_from: null, date_to: null};
    assert.deepEqual(node.previews, [expected]);
    node.variants.data = [{id: 20}];
    await node('#save-rule').onclick();
    assert.deepEqual(node.lookups, ['/limits/lookup?level=variant&all=1']);
    assert.deepEqual(node.posts, [{url: '/limits/rules', csrf: 'csrf-token', body: {...expected, request_key: 'key'}}]);
});

test('changing a weekly draft to a custom range creates a separate draft without overwriting the weekly rule', async () => {
    const node = await app();
    await node('edit').onclick();
    await node('#wizard-next').onclick();
    node('#period').value = 'range';
    node('#period').onchange();
    node('#date-from').value = '۱۴۰۵/۱۰/۰۵';
    node('#date-to').value = '۱۴۰۵/۱۰/۰۷';
    node('mode-count').onclick();
    node('#fixed').value = '۵';
    await node('#wizard-next').onclick();
    assert.match(node('#save-rule').textContent, /قانون جدید/);
    await node('#save-rule').onclick();
    assert.equal(node.posts.length, 1);
    assert.equal(node.posts[0].url, '/limits/rules');
    assert.deepEqual(node.posts[0].body, {level: 'variant', target_ids: [7, 11], scope: 'customer', period: 'range',
        allocation: 'each', mode: 'count', fixed: '5', percent: null, minimum: '0',
        date_from: '۱۴۰۵/۱۰/۰۵', date_to: '۱۴۰۵/۱۰/۰۷', request_key: 'key'});
});

test('incomplete or duplicate variant lists and an interrupted lookup never enable saving', async () => {
    const node = await allVariantsForm();
    node('#period').value = 'day';
    node('#period').onchange();
    for (const variants of [{data: [], total: 0}, {data: [{id: 7}], total: 2},
        {data: [{id: 7}, {id: 7}], total: 2}, {data: [{id: 7}], total: 1, has_more: true}]) {
        node.variants = {has_more: false, ...variants};
        await node('#wizard-next').onclick();
        assert.equal(node('#save-rule').disabled, true);
        assert.equal(node('#form-error').hidden, false);
    }
    let complete;
    node.variants = new Promise(resolve => { complete = resolve; });
    const waiting = node('#wizard-next').onclick();
    node('#wizard-back').onclick();
    complete({data: [{id: 7}, {id: 11}], total: 2, has_more: false});
    await waiting;
    assert.equal(node('#builder').dataset.step, 1);
    assert.equal(node('#save-rule').disabled, true);
    assert.equal(node.previews.length, 0);
    assert.equal(node.posts.length, 0);
});
