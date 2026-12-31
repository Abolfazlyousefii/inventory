const test = require('node:test');
const assert = require('node:assert/strict');
const vm = require('node:vm');
const fs = require('node:fs');
const path = require('node:path');
const source = fs.readFileSync(path.join(__dirname, '../../public/js/learning.js'), 'utf8');

function setup(options = {}) {
    let handler, submitted = 0, requested = 0;
    const form = { dataset: {confirmTitle: 'Delete?', confirmText: 'Delete video?'},
        addEventListener(type, fn) { if (type === 'submit') handler = fn; },
        requestSubmit() { requested++; }, querySelectorAll() { return []; },
    };
    const document = {
        querySelectorAll(selector) { return selector === 'form[data-learning-confirm]' ? [form] : []; },
        querySelector() { return null; },
        addEventListener(type, fn) { if (type === 'DOMContentLoaded') fn(); },
        readyState: 'loading',
    };
    const window = { confirm: () => options.confirm !== false, ...options.window };
    const HTMLFormElement = function() {};
    HTMLFormElement.prototype.submit = function() { assert.equal(this, form); submitted++; };
    vm.runInNewContext(source, {document, window, HTMLFormElement, console});
    return { fire: () => handler({preventDefault() {}, stopImmediatePropagation() {}}), submitted: () => submitted, requested: () => requested };
}

test('confirmation submits directly without re-firing submit handlers', async () => {
    const context = setup(); await context.fire();
    assert.equal(context.submitted(), 1); assert.equal(context.requested(), 0);
});
test('cancelling does not submit and lets user try again', async () => {
    let confirm = false;
    const context = setup({window: {confirm: () => confirm}});
    await context.fire(); assert.equal(context.submitted(), 0);
    confirm = true; await context.fire(); assert.equal(context.submitted(), 1);
});
test('SweetAlert failure falls back to browser confirmation', async () => {
    const context = setup({window: {Swal: {fire: async () => { throw new Error('broken library'); }}}});
    await context.fire(); assert.equal(context.submitted(), 1);
});
