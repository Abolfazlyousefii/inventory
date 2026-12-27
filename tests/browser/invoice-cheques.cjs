const {chromium} = require(process.env.PLAYWRIGHT_MODULE);
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const replies = require('node:readline').createInterface({input: process.stdin});
const ascii = text => text.replace(/[۰-۹]/g, c => '۰۱۲۳۴۵۶۷۸۹'.indexOf(c)).replace(/[,٬]/g, '');

(async () => {
    const browser = await chromium.launch({channel: 'chrome', headless: true});
    try {
        const desktop = {width: 1490, height: 1030};
        const page = await browser.newPage({viewport: desktop, serviceWorkers: 'block'});
        const errors = [];
        page.setDefaultTimeout(7500);
        page.on('pageerror', error => errors.push(error.message));
        await page.route('**/*', async route => {
            const request = route.request(), url = new URL(request.url());
            if (request.isNavigationRequest() && url.pathname.startsWith('/invoices/')) {
                const answer = new Promise(resolve => replies.once('line', resolve));
                process.stdout.write(JSON.stringify([url.pathname, request.postData()]) + '\n');
                return route.fulfill({contentType: 'text/html; charset=utf-8', body: Buffer.from(await answer, 'base64')});
            }
            const asset = path.resolve('public', '.' + decodeURIComponent(url.pathname));
            if (asset.startsWith(path.resolve('public') + path.sep) && fs.existsSync(asset) && fs.statSync(asset).isFile()) {
                return route.fulfill({path: asset});
            }
            return route.fulfill({status: 204, body: ''});
        });
        const shot = async name => {
            if (!process.env.RECEIPT_SCREENSHOT_DIR) return;
            await page.evaluate(() => document.fonts.ready);
            await page.screenshot({path: path.join(process.env.RECEIPT_SCREENSHOT_DIR, name + '.png'), animations: 'disabled'});
        };
        await page.goto('http://localhost' + process.argv[2]);
        const panel = page.locator('details[data-invoice-cheques]');
        const summary = panel.locator(':scope > summary');
        const rows = panel.locator('[data-cheque-row]');
        const uncovered = page.locator('.money-row').filter({hasText: 'مانده بدون پوشش'});
        await summary.waitFor();
        assert.match(ascii(await uncovered.innerText()), /15000000/);
        assert.equal(await panel.evaluate(el => el.open), false);
        assert.equal(await rows.first().isVisible(), false);
        const initial = ascii(await summary.innerText());
        assert.match(initial, /مانده تا وصول/);
        assert.match(initial, /50000000/);
        assert.match(initial, /35000000/);
        assert.match(initial, /30000000/);
        await shot('invoice-cheques-summary');
        await summary.click();
        assert.equal(await rows.count(), 2);
        const pending = rows.filter({hasText: /۰۰۴۲۵۲|004252/});
        const collected = rows.filter({hasText: /۰۰۴۲۵۱|004251/});
        assert.match(await pending.innerText(), /نزد شرکت/);
        assert.match(await collected.innerText(), /وصول‌شده/);
        await panel.scrollIntoViewIfNeeded();
        await shot('invoice-cheques-expanded');
        const control = pending.locator('[data-collection-control]');
        await control.locator(':scope > summary').click();
        const form = control.locator('form');
        await form.locator('[name=collection_state]').selectOption('cleared');
        const date = form.locator('[name=collection_date]');
        assert.match(ascii(await date.inputValue()), /^14\d\d\/\d{1,2}\/\d{1,2}$/);
        await page.setViewportSize({width: 375, height: 840});
        await form.scrollIntoViewIfNeeded();
        for (const section of [panel, form]) {
            assert.ok(await section.evaluate(el => el.scrollWidth <= el.clientWidth + 1 && el.getBoundingClientRect().width <= innerWidth),
                'Cheque details or controls overflow the mobile viewport');
        }
        await shot('invoice-cheques-mobile');
        await page.setViewportSize(desktop);
        await form.scrollIntoViewIfNeeded();
        await shot('invoice-cheques-clear');
        await Promise.all([page.waitForEvent('domcontentloaded'), form.locator('button[type=submit]').click()]);
        await summary.waitFor();
        const updated = ascii(await summary.innerText());
        assert.match(ascii(await uncovered.innerText()), /15000000/);
        assert.match(updated, /15000000/);
        assert.match(updated, /65000000/);
        assert.doesNotMatch(updated, /50000000/);
        if (!await panel.evaluate(el => el.open)) await summary.click();
        assert.match(await pending.innerText(), /وصول‌شده/);
        assert.match(await collected.innerText(), /وصول‌شده/);
        await panel.scrollIntoViewIfNeeded();
        await shot('invoice-cheques-cleared');
        assert.deepEqual(errors, []);
    } finally {
        await browser.close();
    }
})().catch(error => { console.error(error); process.exitCode = 1; })
    .finally(() => { replies.close(); process.stdin.unref(); });
