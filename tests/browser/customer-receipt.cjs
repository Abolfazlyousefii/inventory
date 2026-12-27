const {chromium} = require(process.env.PLAYWRIGHT_MODULE);
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const replies = require('node:readline').createInterface({input: process.stdin});

(async () => {
    const browser = await chromium.launch({channel: 'chrome', headless: true});
    try {
        const page = await browser.newPage({viewport: {width: 1490, height: 1030}});
        const errors = [];
        page.setDefaultTimeout(6000);
        page.on('pageerror', error => errors.push(error.message));
        await page.route('**/*', async route => {
            const request = route.request(), url = new URL(request.url());
            if (request.isNavigationRequest() && url.pathname.startsWith('/account-statements/')) {
                const answer = new Promise(resolve => replies.once('line', resolve));
                process.stdout.write(JSON.stringify([url.pathname + url.search, request.postData()]) + '\n');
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
        const statement = 'http://localhost' + process.argv[2];
        await page.goto(statement);
        await page.locator('#openPaymentModalBtn').click();
        const form = page.locator('#paymentModal [data-payment-entry]');
        await form.locator('[data-payment-invoice]').waitFor();
        assert.ok(await form.locator('[data-distribution]').isHidden());
        const invoice = form.locator('[data-payment-invoice]');
        const method = form.locator('[data-payment-method]');
        const amount = form.locator('[name=amount]');
        const confirm = form.locator('[name=confirmed_cheque_credit]');
        const confirmedAmount = () => form.evaluate(f => new FormData(f).get('confirmed_cheque_credit'));
        const first = await invoice.locator('option[data-remaining="200000000"]').getAttribute('value');
        await invoice.selectOption(first);
        await amount.fill('۲۱۰٬۰۰۰٬۰۰۰');
        assert.ok(await confirm.isHidden());
        await method.selectOption('cheque');
        assert.ok(await confirm.isVisible());
        assert.equal(await confirm.evaluate(el => el.validity.valueMissing), true);
        assert.match(await form.locator('[data-cheque-excess]').innerText(), /۱۰٬۰۰۰٬۰۰۰ ریال/);
        await confirm.check();
        assert.equal(await confirmedAmount(), '10000000');
        await amount.fill('۲۲۰٬۰۰۰٬۰۰۰');
        assert.equal(await confirmedAmount(), null);
        await confirm.check();
        assert.equal(await confirmedAmount(), '20000000');
        await invoice.selectOption(await invoice.locator('option[data-remaining="150000000"]').getAttribute('value'));
        assert.equal(await confirmedAmount(), null);
        await confirm.check();
        assert.equal(await confirmedAmount(), '70000000');
        await form.locator('[data-payment-split]').check();
        assert.ok(await confirm.isHidden());
        assert.equal(await confirmedAmount(), null);
        await form.locator('[data-payment-split]').uncheck();
        assert.equal(await confirmedAmount(), null);
        await amount.fill('۱۵۰۰۰۰۰۰۰');
        assert.ok(await confirm.isHidden());
        await method.selectOption('cash');
        await form.locator('[data-payment-split]').check();
        await form.locator('[name=amount]').fill('۴۰۰٬۰۰۰٬۰۰۰');
        const shares = page.locator('[data-share]');
        const snapshot = () => shares.evaluateAll(inputs => inputs.map(input => window.RialInput.raw(input.value)));
        assert.deepEqual(await snapshot(), ['200000000', '200000000', '']);
        await form.locator('label[for="paymentModal-manual"]').click();
        await shares.nth(0).fill('۲۰۰۰۰۰۰۰۱');
        assert.ok(await form.locator('[data-share-error]').isVisible());
        await shares.nth(0).fill('۲۰۰۰۰۰۰۰۰');
        await shares.nth(1).fill('150000000');
        await form.locator('[data-share-search]').fill('۰۳۰۰۲');
        assert.equal(await form.locator('[data-share-row]:visible').count(), 1);
        assert.ok(await form.locator('[data-hidden-shares]').isVisible());
        await form.locator('[data-share-search]').fill('');
        await form.locator('[name=confirm_credit]').check();
        await shot('customer-receipt-split');
        await page.setViewportSize({width: 375, height: 840});
        assert.ok(await form.evaluate(element => element.scrollWidth <= element.clientWidth + 1));
        await page.setViewportSize({width: 1490, height: 1030});
        await form.locator('button[type=submit]').click();
        const receipt = page.locator('a[href*="/account-statements/documents/payments/"]');
        await receipt.waitFor();
        await receipt.click();
        const invoices = page.locator('a[href*="/account-statements/documents/invoices/"]');
        await invoices.nth(1).waitFor();
        assert.equal(await invoices.count(), 2);
        assert.match(await page.locator('body').innerText(), /تخصیص‌نیافته/);
        await page.locator('a[href*="/payments/"][href*="/edit"]').click();
        const edit = page.locator('form[data-payment-entry]');
        await edit.locator('[data-share]').last().waitFor();
        assert.deepEqual(await snapshot(), ['200000000', '150000000', '']);
        await shares.nth(2).fill('۵۰٬۰۰۰٬۰۰۰');
        assert.ok(await edit.locator('[data-credit-prompt]').isHidden());
        await edit.locator('[name=reason]').fill('تخصیص اعتبار باقی‌مانده به فاکتور سوم');
        await shot('customer-receipt-reallocate');
        await edit.locator('button[type=submit]').click();
        await receipt.waitFor();
        await receipt.click();
        await invoices.nth(2).waitFor();
        assert.equal(await invoices.count(), 3);
        assert.doesNotMatch(await page.locator('body').innerText(), /تخصیص‌نیافته/);
        assert.deepEqual(errors, []);
    } finally {
        await browser.close();
    }
})().catch(error => { console.error(error); process.exitCode = 1; })
    .finally(() => { replies.close(); process.stdin.unref(); });
