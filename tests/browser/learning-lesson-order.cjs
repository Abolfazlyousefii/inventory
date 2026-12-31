const {test} = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const base = path.resolve(__dirname,'../..');
const api = () => require('../../public/js/learning-lesson-order.js');
test('moving a video upward or downward preserves every other video', () => {
    assert.deepEqual(api().move(['1','2','3'], '3', '1'), ['3','1','2']);
    assert.deepEqual(api().move(['1','2','3'], '1', '3'), ['2','3','1']);
});
test('invalid and no-op moves leave order untouched', () => {
    const order = ['1','2','3'];
    assert.deepEqual(api().move(order, '1', '1'), order);
    assert.deepEqual(api().move(order, 'missing', '1'), order);
    assert.deepEqual(api().move(order, '1', 'missing'), order);
    assert.deepEqual(order, ['1','2','3']);
});
test('save waits for response, updates the persisted order and sends the original order', async () => {
    let release, payload, displayed;
    const controller = api().makeOrder(['1','2','3'], data => {payload = data; return new Promise(resolve => {release = resolve;});}, next => {displayed = next;});
    const pending = controller.move('1','3');
    assert.equal(controller.busy(), true);
    assert.deepEqual(displayed, ['2','3','1']);
    assert.deepEqual(payload, {original_ids:['1','2','3'],lesson_ids:['2','3','1']});
    assert.equal(await controller.move('1','2'), false);
    release({lesson_ids:[2,3,1]});
    assert.equal(await pending, true);
    assert.deepEqual(controller.order(), ['2','3','1']);
    assert.equal(controller.busy(), false);
});
test('failed save restores previous order and allows another attempt', async () => {
    let displayed, fail = true;
    const controller = api().makeOrder(['1','2','3'], async data => {if (fail) throw Error('server error'); return data;}, next => {displayed=next;});
    await assert.rejects(controller.move('3','1'), /server error/);
    assert.deepEqual(displayed, ['1','2','3']);
    assert.equal(controller.busy(), false);
    fail=false;
    assert.equal(await controller.move('3','1'),true);
    assert.deepEqual(controller.order(), ['3','1','2']);
});
test('an unexpected saved order is treated as an error and rolled back', async () => {
    let displayed;
    const controller=api().makeOrder(['1','2'], async () => ({lesson_ids:[1,2]}), next => {displayed=next;});
    await assert.rejects(controller.move('2','1'));
    assert.deepEqual(displayed,['1','2']);
});
test('course page supplies the admin endpoint, accessible arrows and a drag handle', () => {
    const page=fs.readFileSync(path.join(base,'resources/views/learning/admin/course-form.blade.php'),'utf8');
    assert.match(page, /data-learning-lesson-order/);
    assert.match(page, /learning\.admin\.courses\.lessons\.reorder/);
    assert.match(page, /data-learning-order-up/);
    assert.match(page, /data-learning-order-down/);
    assert.match(page, /data-learning-order-handle/);
    assert.match(page, /learning-lesson-order\.js/);
    const routes=fs.readFileSync(path.join(base,'routes/learning.php'),'utf8');
    assert.match(routes,/courses\/\{course\}\/lessons\/reorder/);
});
test('new videos created in the admin form default to the end of a sorted course', () => {
    const page=fs.readFileSync(path.join(base,'resources/views/learning/admin/index.blade.php'),'utf8');
    const form=page.split('data-learning-create-lesson>')[1].split('</form>')[0];
    assert.match(form,/name="sort_order" value="9999"/);
});

test('rebase preserves the customized educational category heading', () => {
    const page = fs.readFileSync(path.join(base, 'resources/views/learning/admin/index.blade.php'), 'utf8');
    assert.match(page, /<h2>دسته‌ آموزشی جدید<\/h2>/);
});
test('ordering controls remain visible but disabled until JavaScript initializes', () => {
    const page = fs.readFileSync(path.join(base, 'resources/views/learning/admin/course-form.blade.php'), 'utf8');
    const css = fs.readFileSync(path.join(base, 'public/css/learning-lesson-order.css'), 'utf8');
    for (const direction of ['up','down']) {
        const button = page.split('\n').find(line => line.includes('<button ') && line.includes('data-learning-order-' + direction))?.split('<svg')[0];
        assert.ok(button, 'Missing ordering button');
        assert.match(button, /\sdisabled(?:\s|>)/);
    }
    assert.doesNotMatch(css, /\.learning-order-controls\s*\{\s*display:\s*none/);
    assert.match(page, /برای فعال شدن مرتب‌سازی، بارگذاری کامل صفحه لازم است\./);
});
