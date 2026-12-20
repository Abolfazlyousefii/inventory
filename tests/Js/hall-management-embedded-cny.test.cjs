const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');

const read = (file) => fs.readFileSync(file, 'utf8');
const blade = read('resources/views/tracking/hall-management.blade.php');
const correspondence = read('public/hall-management/correspondence.js');
const dashboard = read('public/hall-management/dashboard.js');
const correspondenceCss = read('public/hall-management/correspondence.css');

test('Hall keeps both existing tabs and adds CNY as a third in-page tab', () => {
    const nav = blade.match(/<nav class="hall-tabs"[\s\S]*?<\/nav>/)?.[0] ?? '';
    assert.match(nav, /id="hall-tab-orders"[^>]*data-hall-tab="orders"[^>]*>جریان فاکتورها/);
    assert.match(nav, /id="hall-tab-letters"[^>]*data-hall-tab="correspondence"[^>]*>جریان مکاتبات/);
    assert.match(nav, /id="hall-tab-cny"[^>]*data-hall-tab="cny"[^>]*>مدیریت قیمت یوان/);
    assert.match(blade, /id="hall-cny-panel"[^>]*hidden/);
    assert.match(blade, /id="hall-cny-frame"[^>]*data-src="\{\{ url\('\/admin\/cny-pricing'\) \}\}"/);
    assert.doesNotMatch(blade, /class="hall-pricing-link"/);
    assert.doesNotMatch(blade, /href="\{\{ url\('\/admin\/cny-pricing'\) \}\}"[^>]*target="_blank"/);
});

test('tab controller switches among orders, correspondence and embedded CNY content', () => {
    assert.match(correspondence, /isCny = name === "cny"/);
    assert.match(correspondence, /\$\("hall-cny-panel"\)\.hidden = !isCny/);
    assert.match(correspondence, /cnyFrame\.setAttribute\("src", cnyFrame\.dataset\.src\)/);
    assert.match(correspondence, /root\.dataset\.activeTab === name/);
    assert.match(correspondence, /const tabNames = \[\.\.\.root\.querySelectorAll\("\[data-hall-tab\]"\)\]/);
});

test('order dashboard polling and rotation pause on every non-orders tab', () => {
    assert.match(dashboard, /root\.dataset\.activeTab !== 'orders'/);
    assert.match(dashboard, /root\.dataset\.activeTab === 'orders'/);
    assert.match(dashboard, /root\.dataset\.activeTab!=='orders'\)\{/);
});

test('embedded CNY panel fills the Hall content area', () => {
    assert.match(correspondenceCss, /\.hall-cny-panel\s*\{/);
    assert.match(correspondenceCss, /\.hall-cny-frame\s*\{/);
    assert.match(correspondenceCss, /\.dashboard\s*>\s*\.hall-cny-panel/);
});
