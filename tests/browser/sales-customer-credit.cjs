// Run with the in-memory sales fixture. Never open or post to the live ERP.
const {chromium} = require(process.env.PLAYWRIGHT_MODULE);
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');

(async () => {
    const html = fs.readFileSync(0, 'utf8');
    const browser = await chromium.launch({channel:'chrome', headless:true});
    try {
        const page = await browser.newPage({viewport:{width:1366, height:900}});
        const errors = [];
        page.setDefaultTimeout(7500);
        page.on('pageerror', error => errors.push(error.message));
        const assets = path.resolve('public') + path.sep;
        await page.route('**/*', route => {
            const {pathname} = new URL(route.request().url());
            if (pathname === '/review') return route.fulfill({contentType:'text/html', body:html});
            const file = path.resolve('public', '.' + decodeURIComponent(pathname));
            if (file.startsWith(assets) && fs.existsSync(file) && fs.statSync(file).isFile()) return route.fulfill({path:file});
            return route.fulfill({status:204, body:''});
        });
        await page.goto('http://localhost/review');
        const use = page.locator('#sf-use-credit');
        const credit = page.locator('[name=customer_credit]');
        const cash = page.locator('#sf-cash');
        const accept = page.locator('#sw-accept');
        const data = () => page.locator('#sw-review').evaluate(form => Object.fromEntries(new FormData(form)));
        assert.ok(!await use.isChecked());
        assert.ok(!('customer_credit_version' in await data()));
        assert.ok(!('customer_credit' in await data()));
        await use.check();
        assert.equal(await cash.inputValue(), '');
        assert.ok(await accept.isDisabled());
        const prior = page.locator('[name=cash_receipt]');
        if (await prior.count()) {
            // Same form with one eligible prior cash receipt and an agreed cheque.
            assert.ok(await prior.isDisabled());
            assert.ok(await cash.isHidden());
            assert.equal((await data()).cash_received, '0');
            assert.equal((await data()).customer_credit, '3000');
            await use.uncheck();
            await prior.selectOption({index:1});
            assert.ok(await use.isDisabled());
            assert.ok(!('customer_credit' in await data()));
            await prior.selectOption({index:0});
            assert.equal(await cash.inputValue(), '');
            await use.check();
            await page.selectOption('[data-prior-receipt=cheque]', {index:1});
            const reserved = Number(await page.locator('[data-prior-receipt=cheque] option:checked').getAttribute('data-credit-reserved'));
            if (reserved && await page.locator('#sf-credit-error').isVisible()) {
                assert.equal((await data()).customer_credit, '3000');
                assert.ok(await accept.isDisabled());
            }
            await page.selectOption('[data-prior-receipt=cheque]', {index:0});
            assert.ok(await page.locator('#sf-credit-error').isHidden());
            await credit.fill('۱۲۰۰');
        }
        assert.equal((await data()).customer_credit, '1200');
        assert.equal(await page.textContent('#sf-credit-due'), '۱٬۸۰۰ ریال');
        assert.equal(await cash.inputValue(), '');
        await credit.fill('۰');
        assert.ok(await page.locator('#sf-credit-error').isVisible());
        await credit.fill('۳۰۰۱');
        assert.ok(await page.locator('#sw-received').isDisabled());
        await credit.fill('۸۰۰');
        await page.click('#sw-received');
        assert.equal((await data()).cash_received, '2200');
        await credit.fill('۱۲۰۰');
        assert.equal((await data()).cash_received, '2200');
        assert.ok(await page.locator('#sf-cash-hint').isVisible());
        await cash.fill('');
        await use.uncheck();
        assert.ok(!('customer_credit' in await data()));
        assert.ok(await page.locator('#sf-credit-summary').isHidden());
        await use.check();
        await page.check('[name=inquiry]');
        await page.check('#sf-defer');
        await page.click('[data-defer-cheque]');
        await page.fill('#sf-follow-up', await page.getAttribute('#sf-follow-up', 'data-today'));
        await page.fill('#sw-note', 'بررسی دریافت');
        await page.check('[name=allow_early_dispatch]');
        assert.equal(await page.textContent('#sw-to-match'), '۷٬۸۰۰ ریال');
        assert.ok(await accept.isEnabled());
        await page.uncheck('#sf-defer');
        assert.ok(!('allow_early_dispatch' in await data()));
        await page.locator('jdp-container:visible').waitFor({state:'hidden'});
        await page.fill('[data-bank]', 'ملی');
        await page.fill('[data-number]', '۰۰۴۷۲۵');
        await page.check('[data-cheque-row] input[type=checkbox]');
        assert.ok(await accept.isDisabled());
        await page.click('#sw-received');
        assert.equal((await data()).cash_received, '1800');
        assert.equal(await page.textContent('#sf-cash-new'), '۱٬۸۰۰');
        assert.equal(await page.textContent('#sf-credit-applied'), '۱٬۲۰۰');
        assert.ok(await accept.isEnabled());
        if (process.env.FINANCE_CREDIT_PREVIEW) {
            await page.locator('#sw-note').focus();
            await page.locator('.sw-receipt[data-cash-row]').screenshot({path:process.env.FINANCE_CREDIT_PREVIEW});
        }
        for (const width of [1366,390]) {
            await page.setViewportSize({width,height:900});
            assert.ok(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth), 'overflow at ' + width);
        }
        assert.deepEqual(errors, []);
        assert.deepEqual(await page.locator('#sw-review input:invalid').evaluateAll(fields =>
            fields.map(field => [field.name, field.validationMessage])), []);
        const [posted] = await Promise.all([
            page.waitForRequest(r => r.method() === 'POST' && r.url().endsWith('/finalize')),
            accept.click({timeout:4000}),
        ]);
        process.stdout.write(posted.postData());
    } finally {
        await browser.close();
    }
})().catch(error => { console.error(error); process.exitCode = 1; });
