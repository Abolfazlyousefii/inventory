const {test} = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

// Load the real browser asset just like the other CNY preview tests.
// This also works when the project's package.json sets "type": "module".
const context = {window: {}};
vm.runInNewContext(fs.readFileSync(path.resolve(__dirname, '../../public/js/cny-pricing.js'), 'utf8'), context);
const {quote} = context.window.AriyaCny;

test('the active formula buffer and selected margin determine the final sale price', () => {
    assert.equal(quote('5', 400000, '30', {buffer_bp:400, rounding_step_rial:10000, rounding_mode:'ceil'}).sale, 2980000);
    assert.equal(quote('5', 400000, '20', {buffer_bp:200, rounding_step_rial:10000, rounding_mode:'ceil'}).sale, 2550000);
});

test('dynamic rounding modes and steps match the server including half-up ties', () => {
    assert.equal(quote('5', 400000, '30', {buffer_bp:200, rounding_step_rial:10000, rounding_mode:'ceil'}).sale, 2920000);
    assert.equal(quote('5', 400000, '30', {buffer_bp:200, rounding_step_rial:10000, rounding_mode:'floor'}).sale, 2910000);
    assert.equal(quote('5', 400000, '30', {buffer_bp:200, rounding_step_rial:10000, rounding_mode:'nearest'}).sale, 2910000);
    assert.equal(quote('1', 10500, '50', {buffer_bp:0, rounding_step_rial:2000, rounding_mode:'nearest'}).sale, 22000);
});
