const assert = require('node:assert/strict');
const { test } = require('node:test');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');
const root = path.resolve(__dirname, '../..');
const read = f => fs.readFileSync(path.join(root, f), 'utf8');
const index = () => read('resources/views/learning/admin/index.blade.php');
const course = () => read('resources/views/learning/admin/course-form.blade.php');
const setup = (hash, reduced = false) => {
    const classes = new Set(), scrolls = [], timers = new Map(), handlers = {}, docHandlers = {};
    let next = 0;
    const target = { classList: { add: c => classes.add(c), remove: c => classes.delete(c) }, scrollIntoView: o => scrolls.push(o), offsetWidth: 100 };
    const location = { hash, href: 'https://inventory.local/learning/admin?course=3' + hash };
    const document = { readyState: 'complete', getElementById: id => id === 'learning-new-video' ? target : null, addEventListener: (type, fn) => { docHandlers[type] = fn; } };
    const window = { location, matchMedia: () => ({matches: reduced}), setTimeout: fn => { timers.set(++next, fn); return next; }, clearTimeout: n => timers.delete(n), addEventListener: (type, fn) => { handlers[type] = fn; } };
    vm.runInNewContext(read('public/js/learning-admin-guide.js'), {document, window, URL});
    return {classes, scrolls, timers, handlers, docHandlers, location};
};
test('course video action opens the course editor video section', () => {
    assert.match(index(), /route\('learning\.admin\.courses\.edit', \$course\) \}\}#learning-course-videos[^\n]*<span>ویدئوها<\/span>/);
    assert.match(course(), /id="learning-course-videos"/);
});
test('guide only highlights the new video form and clears after a timeout', () => {
    const ctx = setup('#learning-new-video');
    assert.ok(ctx.classes.has('learning-video-guide--active'));
    assert.equal(ctx.scrolls.length, 1);
    assert.equal(ctx.scrolls[0].behavior, 'smooth');
    assert.equal(ctx.timers.size, 1);
    [...ctx.timers.values()][0]();
    assert.equal(ctx.classes.size, 0);
});
test('no highlight when visiting video list and reduced motion uses instant scroll', () => {
    assert.equal(setup('#learning-video-list').scrolls.length, 0);
    assert.equal(setup('#learning-new-video', true).scrolls[0].behavior, 'auto');
});
test('repeat click restarts guide; different course retains normal navigation', () => {
    const ctx = setup('#learning-new-video');
    let prevented = false;
    const click = href => ctx.docHandlers.click({target:{closest: () => ({href})}, button:0, preventDefault:() => {prevented = true;}});
    click(ctx.location.href);
    assert.equal(prevented, true);
    assert.equal(ctx.scrolls.length, 2);
    assert.equal(ctx.timers.size, 1);
    prevented = false;
    click('https://inventory.local/learning/admin?course=7#learning-new-video');
    assert.equal(prevented, false);
    assert.equal(ctx.scrolls.length, 2);
});
test('status is explicit and user link remains limited to published ready videos', () => {
    assert.match(index(), /\$videoLesson->video_media_exists && \$videoLesson->is_published && \$videoLesson->course->is_published && \$videoLesson->course->category->isAvailableForLearning\(\)/);
    assert.match(index(), /learning-video-status/);
    assert.match(course(), /learning-video-status/);
});
