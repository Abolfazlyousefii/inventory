const test = require('node:test');
const assert = require('node:assert/strict');
const {readFileSync} = require('node:fs');
const {join} = require('node:path');
const vm = require('node:vm');

const filename = join(__dirname, '../../resources/views/commercial/special-sales.blade.php');
const inbox = readFileSync(filename, 'utf8');
const forms = [...inbox.matchAll(/<form\b[^>]*\bmethod="post"[^>]*>[\s\S]*?<\/form>/gi)].map(match => match[0]);
const actions = forms.flatMap(form => [...form.matchAll(/<button\b[^>]*name="action"\s+value="([^"]+)"/g)]
    .map(match => match[1]));

test('every decision posts its request version and CSRF token without an OTP or a second AJAX path', () => {
    assert.match(inbox, /route\('commercial\.special-sales\.decide', \['uuid' => \$r->uuid\] \+ \$params\)/);
    assert.deepEqual([...actions].sort(), ['emergency_approve', 'forward', 'reject', 'system_approve']);
    for (const form of forms) {
        assert.match(form, /action="\{\{ \$post \}\}"/);
        assert.match(form, /@csrf/);
        assert.match(form, /type="hidden" name="version" value="\{\{ \$r->version \}\}"/);
    }
    assert.doesNotMatch(inbox, /name="code"|one-time-code|data-sq-|quota-requests\.otp|fetch\(|پیامک|کد یک.?بارمصرف/);
});

test('rejection and emergency approval require their own reason, forwarding permits an optional note', () => {
    for (const action of ['reject', 'emergency_approve']) {
        const form = forms.find(item => item.includes('value="' + action + '"'));
        const reason = form.match(/<textarea\b[^>]*name="reason"[^>]*>/)?.[0];
        assert.ok(reason, action);
        assert.match(reason, /\brequired\b/);
        assert.match(reason, /minlength="5"/);
        assert.match(reason, /maxlength="1500"/);
        assert.equal((form.match(/name="action"/g) || []).length, 1);
    }
    const note = inbox.match(/<textarea\b[^>]*form="sp-decision"[^>]*>/)?.[0];
    assert.ok(note);
    assert.match(note, /name="reason"/);
    assert.match(note, /maxlength="1500"/);
    assert.doesNotMatch(note, /\brequired\b/);
    assert.match(forms.find(form => form.includes('id="sp-decision"')), /value="forward"/);
});

test('the calculation distinguishes ordinary capacity, requested quantity and prior consumption', () => {
    assert.match(inbox, /\$line\['requested'\]\s*-\s*\$line\['normal_available'\]/);
    assert.match(inbox, /\$line\['used'\]\s*\+\s*\$line\['requested'\]/);
    assert.match(inbox, /\$line\['available_stock'\]\s*-\s*\$line\['requested'\]/);
    assert.match(inbox, /بیش از ۳۰٪ تا ۵۰٪.*مدیر فروش/);
    assert.match(inbox, /بیش از ۵۰٪ تا ۱۰۰٪.*ارجاع.*مدیر داخلی/);
});

// Run the same inline listener as the rendered inbox, with no network or service mocks.
function mount({current = null, readOnly = false} = {}) {
    const script = inbox.match(/<script>([\s\S]*?)<\/script>/)?.[1];
    assert.ok(script);
    const window = new EventTarget();
    const attributes = new Map();
    const controls = Object.assign(new EventTarget(), {
        getAttribute: key => attributes.get(key),
        setAttribute: (key, value) => attributes.set(key, value),
        removeAttribute: key => attributes.delete(key),
    });
    const list = {
        clientHeight: 300, scrollTop: 0,
        querySelector: selector => selector === '[aria-current]' ? current : null,
    };
    const document = {
        querySelector(selector) {
            if (selector === '.special .sp-list') return list;
            if (selector === '.special .sp-controls' && !readOnly) return controls;
            return null;
        },
    };
    vm.runInNewContext(script, {window, document}, {filename});

    return {
        list,
        busy: () => controls.getAttribute('aria-busy') === 'true',
        restore: () => window.dispatchEvent(new Event('pageshow')),
        submit(action, cancelled = false) {
            const event = new Event('submit', {cancelable: true});
            event.submitter = {name: 'action', value: action};
            if (cancelled) event.preventDefault();
            return controls.dispatchEvent(event);
        },
    };
}

test('a decision blocks repeated and competing submissions until the page is restored', () => {
    for (const action of actions) {
        const ui = mount();
        assert.equal(ui.submit(action), true, action);
        assert.equal(ui.busy(), true);
        for (const second of actions) assert.equal(ui.submit(second), false, action + ' then ' + second);
        ui.restore();
        assert.equal(ui.busy(), false);
        assert.equal(ui.submit(action), true);
    }
});

test('an already-cancelled submit leaves the decision form usable', () => {
    const ui = mount();
    assert.equal(ui.submit('reject', true), false);
    assert.equal(ui.busy(), false);
    assert.equal(ui.submit('reject'), true);
});

test('history selection scrolls into view without decision controls or a matching row on every page', () => {
    const current = {offsetTop: 820, offsetHeight: 80};
    const {list} = mount({current, readOnly: true});
    assert.ok(list.scrollTop <= current.offsetTop);
    assert.ok(list.scrollTop + list.clientHeight >= current.offsetTop + current.offsetHeight);
    assert.equal(mount({current: {offsetTop: 110, offsetHeight: 90}}).list.scrollTop, 0);
    assert.equal(mount({readOnly: true}).list.scrollTop, 0);
});
