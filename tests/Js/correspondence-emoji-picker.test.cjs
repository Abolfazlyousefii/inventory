const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const source = fs.readFileSync(
    path.join(__dirname, '../../public/js/correspondence.js'),
    'utf8'
);

function createHarness({value = '', start = 0, end = 0, maxLength = 50000} = {}) {
    class Element {
        constructor() {
            this.listeners = {};
            this.attributes = {};
            this.dataset = {};
            this.hidden = true;
        }

        addEventListener(type, callback) {
            (this.listeners[type] ??= []).push(callback);
        }

        fire(type, properties = {}) {
            const event = {
                target: this,
                defaultPrevented: false,
                preventDefault() { this.defaultPrevented = true; },
                ...properties,
            };
            (this.listeners[type] ?? []).forEach(callback => callback(event));
            return event;
        }

        setAttribute(name, value) {
            this.attributes[name] = value;
        }

        focus() {
            this.focused = true;
        }
    }

    const textarea = new Element();
    textarea.value = value;
    textarea.selectionStart = start;
    textarea.selectionEnd = end;
    textarea.maxLength = maxLength;
    textarea.setCustomValidity = message => { textarea.validationMessage = message; };
    textarea.reportValidity = () => { textarea.reportedValidity = true; return false; };
    textarea.setRangeText = (text, from, to) => {
        textarea.value = textarea.value.slice(0, from) + text + textarea.value.slice(to);
        textarea.selectionStart = textarea.selectionEnd = from + text.length;
    };
    textarea.dispatchEvent = event => {
        textarea.lastEvent = event;
        return true;
    };

    const form = {
        querySelector(selector) {
            return selector === '[data-co-letter-body]' ? textarea : null;
        },
    };

    const toggle = new Element();
    const panel = new Element();
    const close = new Element();
    const emoji = new Element();
    emoji.dataset.coEmoji = '🙏';

    const picker = new Element();
    picker.closest = selector => selector === '[data-co-compose]' ? form : null;
    picker.querySelector = selector => ({
        '[data-co-emoji-toggle]': toggle,
        '[data-co-emoji-panel]': panel,
        '[data-co-emoji-close]': close,
    })[selector] ?? null;
    picker.querySelectorAll = selector => selector === '[data-co-emoji]' ? [emoji] : [];
    picker.contains = target => [picker, toggle, panel, close, emoji].includes(target);

    const documentListeners = {};
    const document = {
        querySelectorAll(selector) {
            return selector === '[data-co-emoji-picker]' ? [picker] : [];
        },
        addEventListener(type, callback) {
            (documentListeners[type] ??= []).push(callback);
        },
        getElementById() {
            return null;
        },
    };
    const window = {
        location: {hash: ''},
        addEventListener() {},
    };

    vm.runInNewContext(source, {document, window, Intl, Event});

    return {textarea, toggle, panel, close, emoji, picker, documentListeners};
}

test('inserts an emoji at the selected cursor range and restores textarea focus', () => {
    const h = createHarness({value: 'سلام دنیا', start: 5, end: 9});

    h.toggle.fire('click');
    assert.equal(h.panel.hidden, false);
    assert.equal(h.toggle.attributes['aria-expanded'], 'true');

    h.emoji.fire('click');

    assert.equal(h.textarea.value, 'سلام 🙏');
    assert.equal(h.textarea.selectionStart, 7);
    assert.equal(h.textarea.selectionEnd, 7);
    assert.equal(h.textarea.lastEvent.type, 'input');
    assert.equal(h.textarea.lastEvent.bubbles, true);
    assert.equal(h.textarea.focused, true);
    assert.equal(h.panel.hidden, true);
    assert.equal(h.toggle.attributes['aria-expanded'], 'false');
});

test('closes the emoji picker with Escape and an outside pointer press', () => {
    const h = createHarness();

    h.toggle.fire('click');
    const escape = h.picker.fire('keydown', {key: 'Escape'});
    assert.equal(escape.defaultPrevented, true);
    assert.equal(h.panel.hidden, true);
    assert.equal(h.toggle.focused, true);

    h.toggle.fire('click');
    h.documentListeners.pointerdown[0]({target: {}});
    assert.equal(h.panel.hidden, true);
    assert.equal(h.toggle.attributes['aria-expanded'], 'false');
});

test('does not insert an emoji when it would exceed the textarea maxlength', () => {
    const h = createHarness({value: 'abc', start: 3, end: 3, maxLength: 3});

    h.toggle.fire('click');
    h.emoji.fire('click');

    assert.equal(h.textarea.value, 'abc');
    assert.equal(h.textarea.validationMessage, 'ظرفیت متن نامه تکمیل شده است.');
    assert.equal(h.textarea.reportedValidity, true);
    assert.equal(h.panel.hidden, false);
});
