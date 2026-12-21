const {readFileSync} = require('node:fs');
const {join} = require('node:path');
const {compileFunction} = require('node:vm');

// Load the same classic scripts as the Blade forms, independent of package.json's module type.
const window = {};
for (const name of ['rial-inputs.js', 'bundle-items.js']) {
    const filename = join(__dirname, '../../public/js', name);
    compileFunction(readFileSync(filename, 'utf8'), ['window', 'module'], {filename})(window, undefined);
}
module.exports = { ...window.BundleItems, raw: window.RialInput.raw };
