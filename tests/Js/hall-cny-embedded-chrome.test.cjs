const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');

const correspondence = fs.readFileSync('public/hall-management/correspondence.js', 'utf8');
const embeddedCss = fs.readFileSync('public/hall-management/cny-embedded.css', 'utf8');

test('same-origin CNY iframe loads its chrome-free stylesheet on every page load', () => {
    assert.match(correspondence, /function applyCnyFrameChrome\(\)/);
    assert.match(correspondence, /cnyFrame\.addEventListener\("load", applyCnyFrameChrome\)/);
    assert.match(correspondence, /hall-cny-embedded-style/);
    assert.match(correspondence, /new URL\(\s*"\/hall-management\/cny-embedded\.css",\s*location\.origin,?\s*\)/);
    assert.match(correspondence, /pathname\.startsWith\("\/admin\/cny-pricing"\)/);
    assert.match(correspondence, /frameWindow\.addEventListener\("beforeunload"/);
});

test('embedded stylesheet hides the ERP sidebar and topbar and expands the content', () => {
    assert.match(embeddedCss, /\.app-sidebar\s*,\s*\.app-topbar/);
    assert.match(embeddedCss, /display:\s*none\s*!important/);
    assert.match(embeddedCss, /\.app-layout\s*\{/);
    assert.match(embeddedCss, /\.app-main-shell\s*\{/);
    assert.match(embeddedCss, /\.app-content\s*\{/);
});
