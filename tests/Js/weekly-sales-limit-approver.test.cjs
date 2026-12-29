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
    node.detail = {...rule};
    vm.runInNewContext(source, {
        document: {getElementById: node, readyState: 'loading', addEventListener() {}},
        window: {SalesLimitPicker: () => ({close() {}, setLevel() {}, selected: () => [], busy: () => false})},
        crypto: {randomUUID: () => 'key'}, URLSearchParams, clearTimeout, AbortController,
        setTimeout() {},
        fetch: async (url, options) => {
            if (options.method === 'POST' && !url.endsWith('/preview')) {
                node.posts.push({url, csrf: options.headers['X-CSRF-TOKEN'], body: JSON.parse(options.body)});
                if (node.failure) return {ok: false, status: 422, json: async () => ({message: node.failure})};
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
    assert.match(html, /۵۰٪.*ارجاع.*مهندس دست‌آموز/);
    assert.doesNotMatch(html, /OTP|مدیر <فروش>/);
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
            assert.match(node('#preview-note').textContent, /۵۰٪.*ارجاع.*مهندس دست‌آموز/);
            assert.match(node('#preview-items').innerHTML, /سقف تأیید مدیر فروش/);
            check('۴۰', 'preview-note', /درخواست استثنا ثبت کند/);
            assert.doesNotMatch(node('#test-result').textContent, /مهندس دست‌آموز/);
            check('۴۱', 'preview-note', /ارجاع.*تأیید نهایی مهندس دست‌آموز/);
            check('۹۸', 'preview-note', /ارجاع.*تأیید نهایی مهندس دست‌آموز/);
            check('۹۹', 'test-result bad', /موجودی کافی نیست/);
        } else {
            assert.doesNotMatch(node('#preview-note').textContent, /مهندس دست‌آموز/);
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
        assert.match(node('#history-content').innerHTML, /۵۰٪.*ارجاع.*مهندس دست‌آموز/);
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
