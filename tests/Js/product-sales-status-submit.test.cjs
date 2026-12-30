const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');
const test = require('node:test');

const view = fs.readFileSync(path.join(__dirname, '../../resources/views/product-deactivation-documents/create.blade.php'), 'utf8');
const script = view.slice(view.indexOf('const $=id=>'), view.indexOf('</script>'))
    .replace("@json(old('reason_type'))", 'null')
    .replace('@json($previousVariants)', '[11]');

function openPage(scope = 'product') {
    const form = Object.assign(new EventTarget(), {setAttribute(name, value) { this[name] = value; }});
    const button = {form, textContent: 'ثبت تغییر وضعیت'};
    const retry = {};
    const elements = {
        submitButton: button, productSearch: new EventTarget(), variantsList: {querySelector: () => retry},
        productId: {get value() { return this.id || '1'; }, set value(id) { this.id = String(id); }},
    };
    const requests = [];
    const context = {
        window: new EventTarget(), current: {id: 1}, routes: {variants: '/variants'},
        reasons: {deactivate: {}}, setTimeout, AbortController,
        fetch: (url, options) => new Promise(resolve => requests.push({url, resolve, signal: options.signal})),
        document: {
            getElementById: id => elements[id] ??= {classList: {toggle() {}, remove() {}}},
            querySelector: selector => selector.includes('scope_type') ? {value: scope} : {value: 'deactivate'},
            querySelectorAll: () => [],
        },
    };
    vm.runInNewContext(script, context);
    const submit = () => form.dispatchEvent(new Event('submit', {cancelable: true}));
    return {context, requests, form, button, elements, retry, submit};
}

test('one submission per navigation, including Enter, cancellation and back navigation', async () => {
    const {context, requests, form, button, submit} = openPage();
    assert.equal(requests.length, 0, 'whole product does not fetch or render thousands of checkboxes');
    form.addEventListener('submit', event => event.preventDefault(), {once: true});
    assert.equal(submit(), false);
    await new Promise(resolve => setTimeout(resolve, 5));
    assert.equal(button.disabled, false);
    assert.equal(submit(), true);
    assert.equal(button.disabled, true);
    assert.equal(form['aria-busy'], 'true');
    for (let i = 0; i < 11; i++) assert.equal(submit(), false);
    context.window.dispatchEvent(Object.assign(new Event('pageshow'), {persisted: true}));
    assert.equal(button.disabled, false);
    assert.equal(button.textContent, 'ثبت تغییر وضعیت');
    assert.equal(submit(), true);
});

test('variant requests cannot submit stale rows and can be retried after failure', async () => {
    const {context, requests, elements, retry, submit} = openPage('variants');
    const settle = () => new Promise(resolve => setImmediate(resolve));
    const success = id => ({ok: true, json: async () => ({variants: [{id}]})});
    assert.equal(submit(), false);
    requests[0].resolve({ok: false});
    await settle();
    assert.equal(submit(), false);
    retry.onclick();
    requests[1].resolve(success(11));
    await settle();
    assert.match(elements.variantsList.innerHTML, /value="11" checked/);
    context.selectProduct({id: 2});
    context.selectProduct({id: 3});
    assert.equal(requests[2].signal.aborted, true);
    requests[2].resolve(success(22));
    await settle();
    assert.equal(submit(), false);
    requests[3].resolve(success(33));
    await settle();
    assert.match(elements.variantsList.innerHTML, /value="33"/);
    assert.doesNotMatch(elements.variantsList.innerHTML, /value="22"|checked/);
    assert.equal(submit(), true);
});
