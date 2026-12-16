const {test} = require('node:test');
const assert = require('node:assert/strict');
const {readFileSync} = require('node:fs');
const {join} = require('node:path');
const {runInNewContext} = require('node:vm');

const source = readFileSync(join(__dirname, '../../public/js/erp-auth.js'), 'utf8');
const context = {module: {exports: {}}};
runInNewContext(source, context);
const {digits, fa, secondsText, passwordLevel, normalizeOtp, isCompleteOtp} = context.module.exports;

function classList() {
    const values = new Set();
    return {
        add: (...names) => names.forEach(name => values.add(name)),
        remove: (...names) => names.forEach(name => values.delete(name)),
        contains: name => values.has(name),
        toggle: (name, force) => {
            const enabled = force === undefined ? !values.has(name) : Boolean(force);
            if (enabled) values.add(name); else values.delete(name);
            return enabled;
        },
    };
}

function makeOtpBrowser(response) {
    const timers = [];
    const redirects = [];
    const listeners = new Map();
    const listen = (target, name, callback) => {
        const key = `${target.id || target.tagName || 'node'}:${name}`;
        const group = listeners.get(key) || [];
        group.push(callback);
        listeners.set(key, group);
    };
    const dispatch = (target, name, event = {}) => {
        const key = `${target.id || target.tagName || 'node'}:${name}`;
        (listeners.get(key) || []).forEach(callback => callback(event));
    };

    const input = {
        id: 'code', value: '', disabled: false, selectionStart: 0, form: null,
        classList: classList(), attributes: new Map(),
        addEventListener(name, callback) { listen(this, name, callback); },
        setAttribute(name, value) { this.attributes.set(name, value); },
        removeAttribute(name) { this.attributes.delete(name); },
        hasAttribute(name) { return this.attributes.has(name); },
        focus() {},
    };
    const spans = Array.from({length: 6}, () => ({textContent: '', classList: classList()}));
    const cells = {hidden: true, children: spans};
    const codeWrap = {
        classList: classList(),
        querySelector(selector) {
            if (selector === 'input') return input;
            if (selector === '.erp-auth-code-cells') return cells;
            return null;
        },
    };
    const feedback = {hidden: true, textContent: '', classList: classList()};
    const submit = {
        disabled: false,
        hasAttribute: name => name === 'data-erp-auth-submit',
    };
    const form = {
        id: 'erp-otp-verify-form', action: '/login/otp/verify', method: 'POST',
        dataset: {}, elements: [input, submit],
        attributes: new Map([['data-erp-auth-auto-verify', '']]),
        hasAttribute(name) { return this.attributes.has(name); },
        setAttribute(name, value) { this.attributes.set(name, value); },
        removeAttribute(name) { this.attributes.delete(name); },
        addEventListener(name, callback) { listen(this, name, callback); },
        querySelector(selector) { return selector === '[data-erp-auth-otp-feedback]' ? feedback : null; },
    };
    input.form = form;

    const document = {
        activeElement: input,
        querySelector(selector) {
            if (selector === '[data-erp-auth-code]') return codeWrap;
            if (selector === '[data-erp-auth-countdown]' || selector === '[data-erp-auth-resend]' || selector === '[data-erp-auth-dialog]') return null;
            return null;
        },
        querySelectorAll(selector) {
            if (selector === '[data-erp-auth-toggle]') return [];
            if (selector === '[data-erp-auth-form]') return [form];
            return [];
        },
        addEventListener() {},
    };
    const window = {
        setTimeout(callback) { timers.push(callback); return timers.length; },
        clearTimeout() {},
        addEventListener() {},
        location: {assign(url) { redirects.push(url); }},
    };
    class FakeFormData { constructor(owner) { this.form = owner; } }

    runInNewContext(source, {
        document, window, FormData: FakeFormData,
        fetch: async (url, options) => {
            assert.equal(url, '/login/otp/verify');
            assert.equal(options.headers.Accept, 'application/json');
            return response;
        },
        setTimeout: window.setTimeout,
        clearTimeout: window.clearTimeout,
    });

    return {input, codeWrap, feedback, submit, timers, redirects, dispatch};
}

test('normalizes Persian, Arabic and Latin digits in a pasted code', () => {
    assert.equal(digits('۱۲٣٤5۶'), '123456');
    assert.equal(digits(' ۱۲٣٤5۶ '), ' 123456 ');
    assert.equal(fa('0123456789'), '۰۱۲۳۴۵۶۷۸۹');
    assert.equal(normalizeOtp(' ۱۲٣٤5۶ '), '123456');
});

test('auto verification starts only when exactly six normalized digits are present', () => {
    assert.equal(isCompleteOtp('۱۲۳'), false);
    assert.equal(isCompleteOtp('۱۲۳۴۵۶'), true);
    assert.equal(isCompleteOtp('٠٩١٢٣٤'), true);
    assert.equal(isCompleteOtp('12345x'), false);
    assert.equal(isCompleteOtp('1234567'), false);
});

test('formats resend countdown using Persian digits and minutes/seconds', () => {
    assert.equal(secondsText(0), '۰۰:۰۰');
    assert.equal(secondsText(61), '۰۱:۰۱');
    assert.equal(secondsText(9), '۰۰:۰۹');
});

test('advisory strength does not classify short or repetitive input as strong', () => {
    assert.equal(passwordLevel(''), 0);
    assert.equal(passwordLevel('abc'), 1);
    assert.equal(passwordLevel('aaaaaaaaaaaaaaaa'), 2);
    assert.equal(passwordLevel('Synthetic-phrase-73!'), 4);
});

test('six-digit OTP is submitted automatically and turns green only after server acceptance', async () => {
    const browser = makeOtpBrowser({ok: true, status: 200, json: async () => ({ok: true, message: 'verified', redirect: '/dashboard'})});
    browser.input.value = '۱۲۳۴۵۶';
    browser.dispatch(browser.input, 'input');
    assert.equal(browser.timers.length, 1);
    await browser.timers.shift()();
    assert.equal(browser.codeWrap.classList.contains('is-verified'), true);
    assert.equal(browser.feedback.classList.contains('is-success'), true);
    assert.equal(browser.input.disabled, true);
    assert.equal(browser.submit.disabled, true);
    browser.timers.shift()();
    assert.deepEqual(browser.redirects, ['/dashboard']);
});

test('invalid OTP stays red, clears the code and remains retryable', async () => {
    const browser = makeOtpBrowser({ok: false, status: 422, json: async () => ({ok: false, message: 'invalid code'})});
    browser.input.value = '123456';
    browser.dispatch(browser.input, 'input');
    await browser.timers.shift()();
    assert.equal(browser.codeWrap.classList.contains('is-verified'), false);
    assert.equal(browser.input.hasAttribute('aria-invalid'), true);
    assert.equal(browser.input.value, '');
    assert.equal(browser.feedback.textContent, 'invalid code');
    assert.equal(browser.input.disabled, false);
    assert.equal(browser.submit.disabled, false);
});


test('Escape submits the optional password setup skip form', () => {
    const listeners = new Map();
    let submissions = 0;
    const skipForm = {requestSubmit() { submissions++; }};
    const dialog = {
        hasAttribute: () => false,
        querySelector: selector => selector === 'form[data-erp-auth-dismiss]' ? skipForm : null,
        removeAttribute() {},
        showModal() {},
        addEventListener(name, callback) { listeners.set(name, callback); },
    };
    const document = {
        activeElement: null,
        querySelector: selector => selector === '[data-erp-auth-dialog]' ? dialog : null,
        querySelectorAll: () => [],
    };
    runInNewContext(source, {document, window: {addEventListener() {}}});
    let prevented = false;
    listeners.get('cancel')?.({preventDefault() { prevented = true; }});
    assert.equal(prevented, true);
    assert.equal(submissions, 1);
});
