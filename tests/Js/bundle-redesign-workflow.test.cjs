const {readFileSync} = require('node:fs');
const assert = require('node:assert/strict');
const {totals, finalPrice} = require('../../public/js/bundle-items.js');
const {raw} = require('../../public/js/rial-inputs.js');

const rows = Array.from({length:14}, (_, index) => ({
    id:index+1, product_id:index%2, name:'Part '+index, stock:0, sell_price:1000, quantity:10,
    discount_type:'percent', discount_value:10,
}));
const summary = totals(rows);
assert.deepEqual(summary, {regular:140000, base:126000, pieces:140, products:2});
assert.equal(finalPrice(summary.base,'percent',raw('۲۰')),100800);
assert.equal(finalPrice(summary.base,'final',raw('١٠٠٠٠١')),100001);
assert.ok(Number.isNaN(finalPrice(summary.base,'final',126001)), 'Manual price may not exceed component-discounted subtotal');
rows[0].discount_type='fixed';rows[0].discount_value=1000;
assert.ok(Number.isNaN(totals(rows).base), 'An entire unit price cannot be discounted');
const partial = name => readFileSync('resources/views/products/partials/bundle-'+name+'.blade.php','utf8');
const source = partial('create');
assert.match(source,/data-kit-step="0"/);
assert.match(source,/data-kit-step="3"/);
assert.doesNotMatch(source,/bundleBuyPrice/);
for (const form of [source, partial('management')]) assert.match(form, /@include\('products.partials.bundle-items'\)/);
assert.match(partial('items'),/id="bundleSelectedSearch"/);
assert.match(partial('items'),/id="bundleBulkUndo"/);
assert.match(partial('items'),/id="bundleCategoryFilter"/);
assert.match(partial('items'),/id="bundleStockFilter"/);
console.log('Bundle wizard pricing, Persian numbers, shared editor and invalid prices passed.');
