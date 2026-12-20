const {test} = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const view = fs.readFileSync(path.resolve(__dirname, '../../resources/views/admin/cny-pricing/index.blade.php'), 'utf8');

test('CNY settings page exposes a clear, responsive four-part management workflow', () => {
    for (const token of [
        'class="cny-admin"',
        'class="cny-metrics"',
        'id="cny-settings-form"',
        'id="cny-slots"',
        'id="cny-exceptions"',
        'id="cny-preview-button"',
        'id="cny-save-button"',
        'id="cny-run-history"',
        'id="cny-settings-history"',
    ]) assert.ok(view.includes(token), `Missing UI contract: ${token}`);
    assert.match(view, /data-jdp(?:\s|>)/, 'Jalali exception date input must use the existing datepicker');
});

test('CNY Blade view does not shadow reserved shared-layout variables', () => {
    assert.doesNotMatch(view, /\bas\s+\$slot\b/);
    assert.doesNotMatch(view, /\bas\s+\$title\b/);
    assert.doesNotMatch(view, /\bas\s+\$value\b/);
});


test('purchase edit UI preserves mixed historical CNY bases instead of selecting one variant', () => {
    const purchaseView = fs.readFileSync(path.resolve(__dirname, '../../resources/views/purchases/create.blade.php'), 'utf8');
    assert.ok(purchaseView.includes('cnyHistoricalStates'));
    assert.ok(purchaseView.includes("card.dataset.cnyMixed === '1'"));
    assert.ok(purchaseView.includes("card.dataset.cnyMixed !== '1' ? {buy_cny:"));
    assert.ok(purchaseView.includes('مبنای یوآنی یا درصد سود تاریخی متفاوتی دارند'));
});
