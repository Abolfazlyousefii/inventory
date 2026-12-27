const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const source = fs.readFileSync(
    path.join(__dirname, '../../public/js/correspondence.js'),
    'utf8'
);

class Element {
    constructor(dataset = {}) {
        this.dataset = dataset;
        this.listeners = {};
        this.attributes = {};
        this.hidden = false;
        this.textContent = '';
        this.href = '';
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
        this.attributes[name] = String(value);
        if (name === 'href') this.href = String(value);
    }

    removeAttribute(name) {
        delete this.attributes[name];
    }

    getAttribute(name) {
        return name === 'href' ? this.href : this.attributes[name] ?? null;
    }

    querySelector() {
        return null;
    }
}

function createHarness({nextUrl = '/correspondence?page=2', pages = [], supportsObserver = true, initialKeys = ['letter:1']} = {}) {
    const rows = initialKeys.map(key => ({dataset: {coRowKey: key}}));
    const list = new Element();
    list.children = rows;
    list.querySelectorAll = () => list.children;
    list.append = fragment => list.children.push(...fragment.children);

    const sentinel = new Element();
    const loading = new Element();
    loading.hidden = true;
    const end = new Element();
    end.hidden = true;
    const loadMore = new Element();
    loadMore.hidden = true;
    loadMore.href = nextUrl;
    loadMore.textContent = 'بارگذاری بیشتر';

    const container = new Element({nextPageUrl: nextUrl});
    container.querySelector = selector => ({
        '[data-co-mail-items]': list,
        '[data-co-infinite-sentinel]': sentinel,
        '[data-co-infinite-loading]': loading,
        '[data-co-infinite-end]': end,
        '[data-co-load-more]': loadMore,
    })[selector] ?? null;

    const parsedPages = new Map(pages.map(page => [page.html, page.rows]));
    let parsedRows = [];
    const document = {
        querySelectorAll(selector) {
            return selector === '[data-co-infinite-scroll]' ? [container] : [];
        },
        addEventListener() {},
        getElementById() { return null; },
        createElement(name) {
            assert.equal(name, 'template');
            return {
                content: {querySelectorAll: () => parsedRows},
                set innerHTML(value) { parsedRows = parsedPages.get(value) ?? []; },
            };
        },
        createDocumentFragment() {
            return {
                children: [],
                append(row) { this.children.push(row); },
            };
        },
    };

    let observer = null;
    class IntersectionObserver {
        constructor(callback, options) {
            this.callback = callback;
            this.options = options;
            this.disconnected = false;
            observer = this;
        }
        observe(target) { this.target = target; }
        disconnect() { this.disconnected = true; }
        trigger(isIntersecting = true) {
            this.callback([{isIntersecting, target: this.target}]);
        }
    }

    const fetchCalls = [];
    const fetch = async (url, options) => {
        fetchCalls.push({url, options});
        const page = pages.shift();
        if (page instanceof Error) throw page;
        if (!page) throw new Error('Unexpected fetch');
        return {
            ok: page.ok !== false,
            status: page.ok === false ? 500 : 200,
            json: async () => ({html: page.html, next_page_url: page.next, has_more: Boolean(page.next)}),
        };
    };

    const window = {
        location: {href: 'https://erp.test/correspondence', origin: 'https://erp.test', hash: ''},
        fetch,
        IntersectionObserver: supportsObserver ? IntersectionObserver : undefined,
        addEventListener() {},
    };

    vm.runInNewContext(source, {document, window, Intl, Event, URL});

    return {container, list, sentinel, loading, end, loadMore, fetchCalls, get observer() { return observer; }};
}

const tick = () => new Promise(resolve => setImmediate(resolve));
const row = key => ({dataset: {coRowKey: key}});

test('loads the next batch when the sentinel enters view and stops at the final page', async () => {
    const h = createHarness({
        pages: [
            {html: 'page-2', rows: [row('letter:2')], next: '/correspondence?page=3'},
            {html: 'page-3', rows: [row('letter:3')], next: null},
        ],
    });

    assert.ok(h.observer);
    assert.equal(h.observer.target, h.sentinel);
    assert.equal(h.loadMore.hidden, true);

    h.observer.trigger();
    await tick();

    assert.deepEqual(h.list.children.map(item => item.dataset.coRowKey), ['letter:1', 'letter:2']);
    assert.equal(h.fetchCalls[0].url, 'https://erp.test/correspondence?page=2');
    assert.equal(h.fetchCalls[0].options.credentials, 'same-origin');
    assert.equal(h.fetchCalls[0].options.headers.Accept, 'application/json');
    assert.equal(h.loadMore.href, '/correspondence?page=3');

    h.observer.trigger();
    await tick();

    assert.deepEqual(h.list.children.map(item => item.dataset.coRowKey), ['letter:1', 'letter:2', 'letter:3']);
    assert.equal(h.end.hidden, false);
    assert.equal(h.observer.disconnected, true);
    assert.equal(h.loading.hidden, true);
});

test('does not append duplicate rows returned by a later batch', async () => {
    const h = createHarness({
        pages: [{html: 'page-2', rows: [row('letter:1'), row('letter:2')], next: null}],
    });

    h.observer.trigger();
    await tick();

    assert.deepEqual(h.list.children.map(item => item.dataset.coRowKey), ['letter:1', 'letter:2']);
});

test('shows a retry action after a network error and retries the same page', async () => {
    const h = createHarness({
        pages: [new Error('Network unavailable'), {html: 'page-2', rows: [row('letter:2')], next: null}],
    });

    h.observer.trigger();
    await tick();

    assert.equal(h.loadMore.hidden, false);
    assert.equal(h.loadMore.textContent, 'تلاش دوباره');
    assert.equal(h.loading.hidden, true);

    const event = h.loadMore.fire('click');
    assert.equal(event.defaultPrevented, true);
    await tick();

    assert.deepEqual(h.list.children.map(item => item.dataset.coRowKey), ['letter:1', 'letter:2']);
    assert.equal(h.end.hidden, false);
    assert.equal(h.loadMore.hidden, true);
});

test('keeps a manual load-more link when IntersectionObserver is unavailable', async () => {
    const h = createHarness({
        supportsObserver: false,
        pages: [{html: 'page-2', rows: [row('letter:2')], next: null}],
    });

    assert.equal(h.loadMore.hidden, false);
    const event = h.loadMore.fire('click');
    assert.equal(event.defaultPrevented, true);
    await tick();

    assert.deepEqual(h.list.children.map(item => item.dataset.coRowKey), ['letter:1', 'letter:2']);
    assert.equal(h.end.hidden, false);
});
