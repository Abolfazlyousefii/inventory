const test = require('node:test');
const assert = require('node:assert/strict');
const vm = require('node:vm');
const fs = require('node:fs');
const path = require('node:path');
const source = fs.readFileSync(path.join(__dirname, '../../public/js/learning-admin.js'), 'utf8');
function setup(value) {
    let init, submit, change, destination;
    const select = { value, addEventListener(type, fn) { if (type === 'change') change = fn; } };
    const form = { action: 'https://inventory.local/learning/admin#learning-video-list', querySelector: () => select, addEventListener(type, fn) { if(type === 'submit') submit = fn; } };
    const document = {addEventListener(type, fn) { if (type === 'DOMContentLoaded') init = fn; }, querySelector: selector => selector === '[data-learning-video-filter]' ? form : null, querySelectorAll: () => []};
    const window = {location: {href: 'https://inventory.local/learning/admin?course=3&videos_page=2', assign: url => { destination = url; }}};
    vm.runInNewContext(source, {document, window, URL}); init();
    return { change: () => change(), submit: () => submit({preventDefault() {}}), destination: () => destination };
}
test('selecting a course navigates to the actual filtered list and resets pagination', () => {
    const ctx = setup('7'); ctx.change(); assert.equal(ctx.destination(), 'https://inventory.local/learning/admin?course=7#learning-video-list');
});
test('apply filter navigates to all videos when the selection is empty', () => {
    const ctx = setup(''); ctx.submit(); assert.equal(ctx.destination(), 'https://inventory.local/learning/admin#learning-video-list');
});
