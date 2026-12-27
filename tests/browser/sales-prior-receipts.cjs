const {chromium} = require(process.env.PLAYWRIGHT_MODULE);
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');

(async () => {
    const html = fs.readFileSync(0, 'utf8');
    const browser = await chromium.launch({channel: 'chrome', headless: true});
    try {
        const page = await browser.newPage({viewport: {width: 1366, height: 900}});
        const errors = [];
        page.setDefaultTimeout(7500);
        page.on('pageerror', e => errors.push(e.message));
        await page.route('**/*', route => {
            const url = new URL(route.request().url());
            if (url.pathname === '/review') return route.fulfill({contentType:'text/html', body:html});
            const file = path.resolve('public', '.' + decodeURIComponent(url.pathname));
            if (file.startsWith(path.resolve('public') + path.sep) && fs.existsSync(file) && fs.statSync(file).isFile()) {
                return route.fulfill({path:file});
            }
            return route.fulfill({status:204, body:''});
        });
        await page.goto('http://localhost/review');
        const cash = page.locator('[name=cash_receipt]');
        const cheque = page.locator('[data-prior-receipt=cheque]');
        const hasLimit = await page.locator('#sw-credit-summary').count();
        const verifyCredit = async (after, over) => {
            if (!hasLimit) return;
            assert.equal(await page.textContent('#sw-open-balance'), after);
            assert.equal(await page.locator('.sw-limit-status').isVisible(), over);
            if (over) assert.equal(await page.textContent('[data-credit="excess"]'), '۱٬۰۰۰');
        };
        await cash.selectOption({index:1});
        await verifyCredit('تسویه', false);
        assert.ok(await page.locator('#sf-cash').evaluate(el => el.readOnly));
        assert.ok(await page.locator('[name=cash_reference]').isHidden());
        await cash.selectOption({index:0});
        await verifyCredit('۳٬۰۰۰ بستانکار', false);
        assert.equal(await page.inputValue('#sf-cash'), '');
        await cash.selectOption({index:1});
        await cheque.selectOption({index:1});
        await verifyCredit('۶٬۰۰۰ بدهکار', true);
        assert.equal(await page.inputValue('[data-number]'), '۰۰۳۲۲۷');
        assert.ok(await page.locator('[data-prior-label]').isVisible());
        assert.ok(await page.locator('[data-number]').isDisabled());
        await page.check('[name=inquiry]');
        await page.check('[data-cheque-row] input[type=checkbox]');
        assert.ok(await page.locator('#sw-accept').isEnabled());
        await cheque.selectOption({index:0});
        await verifyCredit('تسویه', false);
        assert.ok(await page.locator('#sw-accept').isDisabled());
        assert.equal(await page.inputValue('[data-number]'), '');
        await cheque.selectOption({index:1});
        await page.check('[data-cheque-row] input[type=checkbox]');
        await page.fill('#sw-note', 'تطبیق با دریافت‌های قبلی');
        for (const width of [1366,390]) {
            await page.setViewportSize({width,height:920});
            assert.ok(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth + 1));
            await page.screenshot({path:'tmp/prior-receipts-'+width+'.png', fullPage:true, animations:'disabled'});
        }
        assert.deepEqual(errors, []);
        const request = page.waitForRequest(r => r.method() === 'POST' && r.url().endsWith('/finalize'));
        await page.click('#sw-accept');
        process.stdout.write((await request).postData());
    } finally {
        await browser.close();
    }
})().catch(error => { console.error(error); process.exitCode = 1; });
