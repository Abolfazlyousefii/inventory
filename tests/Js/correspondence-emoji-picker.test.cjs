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

    const target = arguments[0]?.target ?? 'letter';
    const form = {
        querySelector(selector) {
            if (selector === '[data-co-letter-body], [data-co-discussion-body]') return textarea;
            if (selector === '[data-co-letter-body]' && target === 'letter') return textarea;
            if (selector === '[data-co-discussion-body]' && target === 'discussion') return textarea;
            return null;
        },
    };

    const toggle = new Element();
    const panel = new Element();
    const close = new Element();
    const emoji = new Element();
    emoji.hidden = false;
    emoji.dataset.coEmoji = '🙏';
    emoji.dataset.coEmojiKeywords = 'تشکر سپاس قدردانی';

    const agreementEmoji = new Element();
    agreementEmoji.hidden = false;
    agreementEmoji.dataset.coEmoji = '👍';
    agreementEmoji.dataset.coEmojiKeywords = 'تایید موافق قبول';

    const search = new Element();
    search.value = '';
    const emptyState = new Element();
    emptyState.hidden = true;

    const picker = new Element();
    picker.closest = selector => selector === 'form'
        ? form
        : (selector === '[data-co-compose]' && target === 'letter' ? form : null);
    picker.querySelector = selector => ({
        '[data-co-emoji-toggle]': toggle,
        '[data-co-emoji-panel]': panel,
        '[data-co-emoji-close]': close,
        '[data-co-emoji-search]': search,
        '[data-co-emoji-empty]': emptyState,
    })[selector] ?? null;
    picker.querySelectorAll = selector => selector === '[data-co-emoji]' ? [emoji, agreementEmoji] : [];
    picker.contains = target => [picker, toggle, panel, close, emoji, agreementEmoji, search, emptyState].includes(target);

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

    return {textarea, toggle, panel, close, emoji, agreementEmoji, search, emptyState, picker, documentListeners};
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


test('filters emoji by Persian search terms and shows an empty state when nothing matches', () => {
    const h = createHarness();

    h.toggle.fire('click');
    h.search.value = 'تشکر';
    h.search.fire('input');

    assert.equal(h.emoji.hidden, false);
    assert.equal(h.agreementEmoji.hidden, true);
    assert.equal(h.emptyState.hidden, true);

    h.search.value = 'مورد ناموجود';
    h.search.fire('input');

    assert.equal(h.emoji.hidden, true);
    assert.equal(h.agreementEmoji.hidden, true);
    assert.equal(h.emptyState.hidden, false);
});

test('uses the discussion reply textarea as the emoji insertion target', () => {
    const h = createHarness({target: 'discussion', value: 'پاسخ سازمانی', start: 5, end: 13});

    h.toggle.fire('click');
    h.search.value = 'تشکر';
    h.search.fire('input');
    h.emoji.fire('click');

    assert.equal(h.textarea.value, 'پاسخ 🙏');
    assert.equal(h.search.value, '');
    assert.equal(h.emoji.hidden, false);
    assert.equal(h.textarea.focused, true);
    assert.equal(h.textarea.lastEvent.type, 'input');
});

