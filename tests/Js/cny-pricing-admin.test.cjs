const { test } = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');
const root = path.resolve(__dirname, '../..');
const view = fs.readFileSync(path.join(root, 'resources/views/admin/cny-pricing/index.blade.php'), 'utf8');
// Execute the actual browser asset in an isolated CommonJS-compatible context.
// Do not use require(.js): an enclosing package with type: module can return
// an empty ES-module namespace instead of the asset's CommonJS exports.
const asset = path.join(root, 'public/js/cny-pricing-admin.js');
const context = { module: { exports: {} } };
vm.runInNewContext(fs.readFileSync(asset, 'utf8'), context, { filename: asset });
const ui = context.module.exports;

test('draft fingerprint ignores tokens but detects editable settings, including exception dates', () => {
    const entries = [['version','4'],['buffer_percent','2'],['exceptions[0][date]','1405/09/28']];
    const original = ui.draftFingerprint(entries);
    assert.equal(ui.draftFingerprint([...entries, ['_token','csrf'], ['preview_token','approval']]), original);
    assert.notEqual(ui.draftFingerprint([['version','4'],['buffer_percent','4'],entries[2]]), original);
    assert.notEqual(ui.draftFingerprint([entries[0],entries[1],['exceptions[0][date]','1405/09/29']]), original);
});
test('activation is allowed only with an unexpired matching server preview', () => {
    const approval = {token:'opaque', snapshot:'draft-A', expiresAt:1000};
    assert.equal(ui.canActivate(approval, 'draft-A', 999), true);
    assert.equal(ui.canActivate(approval, 'draft-B', 999), false);
    assert.equal(ui.canActivate(approval, 'draft-A', 1000), false);
    assert.equal(ui.canActivate(null, 'draft-A', 0), false);
    assert.equal(ui.canActivate({...approval, token:''}, 'draft-A', 999), false);
});
test('schedule helpers identify only duplicate nonempty times and map errors to exact fields', () => {
    assert.deepEqual(Array.from(ui.duplicateTimes(['09:00','12:00','09:00','',''])), ['09:00']);
    assert.deepEqual(Array.from(ui.duplicateTimes(['09:00','12:00'])), []);
    assert.equal(ui.inputName('exceptions.7.date'), 'exceptions[7][date]');
    assert.equal(ui.inputName('default_margin'), 'default_margin');
});
test('the page retains one form, server preview token, and distinct navigation panels', () => {
    assert.equal((view.match(/id="cny-settings-form"/g) || []).length, 1);
    assert.match(view, /data-preview-url="\{\{ route\('admin\.cny-pricing\.preview'\) \}\}"/);
    assert.match(view, /name="preview_token"/);
    for (const id of ['cny-formula','cny-schedule','cny-preview','cny-run-history','cny-settings-history']) {
        assert.ok(view.includes(`href="#${id}"`));
        assert.ok(view.includes(`id="${id}"`));
    }
    assert.match(view, /id="cny-activation-dialog"/);
    assert.match(view, /id="cny-draft-state"/);
    assert.match(view, /id="cny-reset-button"/);
    assert.match(view, /id="cny-preview-errors"/);
    assert.match(view, /data-jdp/);
});
