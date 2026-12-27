const {chromium} = require(process.env.PLAYWRIGHT_MODULE);
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const index = process.argv[2];
const replies = [];
const channel = require('node:readline').createInterface({input: process.stdin});
channel.on('line', line => replies.shift()(JSON.parse(line)));
const digits = s => s.replace(/[۰-۹]/g, c => '۰۱۲۳۴۵۶۷۸۹'.indexOf(c)).replace(/[,٬]/g, '');

(async () => {
    const browser = await chromium.launch({channel: 'chrome', headless: true});
    try {
        const desktop = {width: 1560, height: 980};
        const mobile = {width: 390, height: 844};
        const page = await browser.newPage({viewport: desktop, serviceWorkers: 'block'});
        const errors = [];
        page.setDefaultTimeout(12000);
        page.on('pageerror', e => errors.push(e.message));
        page.on('dialog', dialog => dialog.accept());
        await page.route('**/*', async route => {
            const request = route.request(), url = new URL(request.url());
            if (url.pathname === index || url.pathname.startsWith(index + '/')) {
                const headers = request.headers();
                let body = null;
                if (request.postDataBuffer()) {
                    const data = new Response(request.postDataBuffer(), {headers: {'content-type': headers['content-type']}});
                    body = headers['content-type'].includes('application/json')
                        ? await data.json() : Object.fromEntries(await data.formData());
                }
                const reply = new Promise(resolve => replies.push(resolve));
                process.stdout.write(JSON.stringify([request.method(), url.pathname + url.search, body, headers.accept]) + '\n');
                const [status, location, contentType, html] = await reply;
                return route.fulfill({status, contentType, headers: location ? {location} : {}, body: Buffer.from(html, 'base64')});
            }
            const asset = path.resolve('public', '.' + decodeURIComponent(url.pathname));
            if (asset.startsWith(path.resolve('public') + path.sep) && fs.existsSync(asset) && fs.statSync(asset).isFile()) {
                return route.fulfill({path: asset});
            }
            return route.fulfill({status: 204, body: ''});
        });
        const layout = async name => {
            await page.evaluate(() => document.fonts.ready);
            const overflow = await page.evaluate(() => document.documentElement.scrollWidth - innerWidth);
            assert.ok(overflow <= 1, name + ' overflow: ' + overflow);
            const dialog = name.includes('detail') || name.includes('resolution');
            if (dialog) {
                assert.ok(await detail.evaluate(el => el.scrollWidth <= el.clientWidth + 1
                    && el.getBoundingClientRect().width <= innerWidth), name + ' dialog overflows');
            }
            await page.screenshot({path: 'tmp/rc-' + name + '.png', animations: 'disabled', fullPage: !dialog});
        };
        const rows = page.locator('[data-rc-detail]:visible');
        const detail = page.locator('#rc-detail');
        const navigate = action => Promise.all([page.waitForNavigation(), action()]);
        await page.goto('http://localhost' + index);
        await rows.first().waitFor();
        assert.equal(await rows.count(), 7);
        for (const [state, amount] of Object.entries({
            in_hand: 451000000, deposited: 92500000, cleared: 268500000, bounced: 74000000, unknown: 63000000,
        })) {
            assert.equal(digits(await page.locator('[data-rc-state="' + state + '"] strong bdi').innerText()), String(amount));
        }
        await layout('desktop');
        await page.setViewportSize(mobile);
        await layout('mobile');
        await navigate(() => page.locator('.rc-period a').last().click());
        assert.equal(await rows.count(), 1);
        assert.match(await page.locator('.rc-list').innerText(), /وصول نامشخص/);
        await layout('mobile-archive');
        await rows.click();
        await detail.locator('[data-rc-record]').waitFor();
        assert.equal(await detail.locator('form').count(), 0);
        await page.keyboard.press('Escape');
        await page.setViewportSize(desktop);
        await layout('archive');
        await navigate(() => page.locator('.rc-period a').first().click());
        await navigate(() => page.locator('.rc-assign').click());
        assert.equal(await rows.count(), 1);
        assert.match(await page.locator('.rc-list').innerText(), /ارتباط گستر/);
        const today = 'http://localhost' + index + '?due=today&link=shared&bank=ملت';
        await page.goto(today);
        assert.equal(await rows.count(), 1);
        assert.match(await page.locator('body').innerText(), /آفتاب/);
        await page.goto('http://localhost' + index);
        await navigate(() => page.locator('[data-rc-state="in_hand"]:visible').first().click());
        assert.equal(new URL(page.url()).searchParams.get('state'), 'in_hand');
        assert.equal(await rows.count(), 3);
        assert.doesNotMatch(await page.locator('body').innerText(), /تجارت پارس/);
        await page.fill('#rc-q', 'آفتاب');
        await navigate(() => page.locator('#rc-q').press('Enter'));
        assert.equal(new URL(page.url()).searchParams.get('q'), 'آفتاب');
        assert.equal(await rows.count(), 1);
        await rows.click();
        await detail.locator('#rc-state-form').waitFor({state: 'attached'});
        const text = digits(await detail.innerText());
        for (const value of ['004252', '03152', '03153', '110000000', '75000000', '185000000']) {
            assert.ok(text.includes(value), 'Missing cheque or allocation value: ' + value);
        }
        await layout('detail');
        await page.setViewportSize(mobile);
        await layout('mobile-detail');
        await page.setViewportSize(desktop);
        await detail.locator('details[data-rc-update] > summary').click();
        const form = detail.locator('#rc-state-form');
        await form.locator('[name=collection_state]').selectOption('cleared');
        assert.match(digits(await form.locator('[name=collection_date]').inputValue()), /^14\d\d\/\d{1,2}\/\d{1,2}$/);
        await form.locator('[name=reason]').fill('تأیید وصول طبق صورت‌حساب بانک ملت');
        await form.locator('[name=confirmed]').check();
        await layout('detail-update');
        await navigate(() => form.locator('button[type=submit]').click());
        assert.equal(await rows.count(), 0, 'A collected cheque must leave the in-hand results');
        await page.goto('http://localhost' + index + '?state=cleared');
        assert.equal(await rows.count(), 2);
        assert.match(await page.locator('body').innerText(), /آفتاب/);
        await page.goto('http://localhost' + index + '?link=unallocated');
        assert.equal(await rows.count(), 1);
        assert.match(await page.locator('body').innerText(), /ارتباط گستر/);
        await page.goto(today);
        assert.equal(await rows.count(), 0, 'Today’s follow-up must exclude the cleared cheque');
        await page.goto('http://localhost' + index);
        await page.locator('#rc-toggle').click();
        await page.locator('#rc-search [name=seller_id]').selectOption({label: 'علی کریمی'});
        await page.fill('#rc-q', 'آفتاب');
        await navigate(() => page.locator('#rc-q').press('Enter'));
        assert.ok(new URL(page.url()).searchParams.get('seller_id'));
        assert.equal(await rows.count(), 1);
        assert.match(await page.locator('tbody').innerText(), /آفتاب/);

        const bouncedUrl = 'http://localhost' + index + '?state=bounced';
        const resolution = detail.locator('#rc-resolution-form');
        const kind = resolution.locator('select[name=kind]');
        const field = name => resolution.locator('[name=' + name + ']');
        const openResolution = async () => {
            assert.equal(await rows.count(), 1);
            await rows.click();
            await resolution.waitFor({state: 'attached'});
            if (!await kind.isVisible()) await resolution.locator('xpath=ancestor::details[1]/summary').click();
            await kind.waitFor();
        };
        const submitResolution = async (note, screenshot) => {
            await field('note').fill(note);
            await field('confirmed').check();
            assert.ok(await resolution.evaluate(f => f.checkValidity()));
            if (screenshot) await layout(screenshot);
            await navigate(() => resolution.locator('button[type=submit]').click());
            assert.equal(await page.locator('#rc-saved').isVisible(), true);
        };
        await page.goto(bouncedUrl);
        await openResolution();
        for (const option of ['waiting', 'replace', 'cash', 'recover', 'split']) {
            assert.equal(await kind.locator('option[value=' + option + ']').count(), 1);
        }
        await kind.selectOption('replace');
        assert.equal(await field('cash_reference').isVisible(), false);
        for (const name of ['bank', 'number', 'due_date']) {
            assert.ok(await field(name).isVisible());
            assert.ok(await field(name).evaluate(el => el.required));
        }
        await field('confirmed').check();
        assert.equal(await resolution.evaluate(f => f.reportValidity()), false, 'An empty replacement cannot be submitted');
        await kind.selectOption('cash');
        assert.equal(await field('confirmed').isChecked(), false);
        assert.equal(await field('number').isVisible(), false);
        assert.ok(await field('cash_reference').isVisible());
        assert.ok(await field('cash_reference').evaluate(el => el.validity.valueMissing));
        await kind.selectOption('recover');
        assert.equal(await field('number').isVisible(), false);
        assert.equal(await field('cash_reference').isVisible(), false);
        await kind.selectOption('waiting');
        await submitResolution('پیگیری و دریافت چک جایگزین از مشتری');
        await openResolution();
        await kind.selectOption('replace');
        await field('number').fill('۰۰۸۴۵۲');
        await field('bank').fill('ملی');
        await field('due_date').fill(await field('date').inputValue());
        await page.setViewportSize(mobile);
        await resolution.scrollIntoViewIfNeeded();
        await layout('mobile-resolution');
        await page.setViewportSize(desktop);
        await submitResolution('تحویل چک جایگزین به واحد مالی', 'resolution');
        assert.equal(await rows.count(), 0, 'Replaced cheque must leave the open bounced list');

        await page.goto('http://localhost' + index + '?q=512486');
        assert.equal(await rows.count(), 1, 'The old cheque number should find its replacement exactly once');
        assert.match(digits(await page.locator('tbody').innerText()), /008452/);
        await rows.click();
        await form.waitFor({state: 'attached'});
        const replacement = digits(await detail.innerText());
        for (const value of ['008452', '03160', '74000000']) assert.ok(replacement.includes(value), value);
        await detail.locator('details[data-rc-update] > summary').click();
        await form.locator('[name=collection_state]').selectOption('bounced');
        await form.locator('[name=reason]').fill('کسری موجودی طبق اعلام بانک');
        await form.locator('[name=confirmed]').check();
        await navigate(() => form.locator('button[type=submit]').click());
        await page.goto(bouncedUrl);
        await openResolution();
        await kind.selectOption('cash');
        await field('cash_reference').fill('۸۲۹۴۰۶');
        await submitResolution('تسویه نقدی طبق رسید مالی', 'resolution-cash');
        assert.equal(await rows.count(), 0, 'Settled cheque must leave the open bounced list');
        await page.goto('http://localhost' + index + '?state=cash_settled');
        assert.equal(await rows.count(), 1);
        await rows.click();
        await detail.locator('[data-rc-record]').waitFor();
        assert.match(digits(await detail.textContent()), /829406/);
        assert.equal(await resolution.count(), 0);
        assert.equal(await form.count(), 0);
        await layout('detail-settled');
        await detail.locator('summary').filter({hasText: 'پیگیری‌های قبلی'}).click();
        const oldCheque = detail.locator('[data-rc-detail]:visible').first();
        assert.match(digits(await oldCheque.innerText()), /512486/);
        await oldCheque.click();
        await detail.locator('.rc-facts').waitFor();
        assert.match(digits(await detail.locator('.rc-facts').innerText()), /512486/);
        assert.match(await detail.locator('.rc-focus').innerText(), /جایگزین/);
        assert.equal(await detail.locator('form').count(), 0, 'Replaced cheque is read-only');
        await layout('detail-original');
        await page.goto('http://localhost' + index);
        assert.equal(await rows.count(), 7, 'Replacement must not double-count the receipt');

        const byNumber = async number => {
            await page.goto('http://localhost' + index + '?q=' + number);
            assert.equal(await rows.count(), 1);
        };
        const markBounced = async number => {
            await byNumber(number);
            await rows.click();
            await detail.locator('details[data-rc-update] > summary').click();
            await form.locator('[name=collection_state]').selectOption('bounced');
            await form.locator('[name=reason]').fill('کسر موجودی');
            await form.locator('[name=confirmed]').check();
            await navigate(() => form.locator('button[type=submit]').click());
            await page.goto(bouncedUrl);
            await openResolution();
            await kind.selectOption('split');
        };
        const shot = async (name, focus) => {
            await page.evaluate(() => document.fonts.ready);
            await focus.evaluate(el => el.scrollIntoView({block:'start'}));
            await page.waitForFunction(() => {
                const panel = document.querySelector('#rc-content');
                return panel && panel.scrollWidth <= panel.clientWidth + 1
                    && document.documentElement.scrollWidth <= innerWidth + 1;
            });
            await page.screenshot({path: 'tmp/rc3-' + name + '.png', animations:'disabled'});
        };
        const parts = resolution.locator('.rc-split-row');
        const input = (row, key) => parts.nth(row).locator('[data-field=' + key + ']');
        const fillCheque = async (row, number, bank) => {
            await input(row, 'number').fill(number);
            await input(row, 'bank').fill(bank);
            await input(row, 'due_date').fill(await field('date').inputValue());
        };
        const remainder = resolution.locator('[data-rc-remainder]');
        await markBounced('781005');
        assert.equal(await parts.count(), 1);
        assert.equal(await field('cash_reference').isVisible(), false);
        await fillCheque(0, '۰۰۸۸۳۱', 'ملی');
        await input(0, 'sayad_status').selectOption('registered');
        await input(0, 'amount').fill('۱۲۴٬۰۰۰٬۰۰۰');
        await field('confirmed').check();
        assert.equal(await resolution.evaluate(f => f.checkValidity()), false, 'A single cheque without cash belongs in the single path');
        await input(0, 'amount').fill('۵۰٬۰۰۰٬۰۰۰');
        assert.match(digits(await remainder.innerText()), /74000000/);
        const add = resolution.locator('[data-rc-add]');
        await add.click();
        await fillCheque(1, '۰۰۸۸۳۲', 'ملت');
        await input(1, 'amount').fill('75,000,000');
        await field('confirmed').check();
        assert.match(digits(await remainder.innerText()), /اضافه 1000000/);
        assert.equal(await resolution.evaluate(f => f.checkValidity()), false, 'Parts cannot exceed the face amount');
        await input(1, 'amount').fill('۷۲,۰۰۰,۰۰۰');
        await field('confirmed').check();
        assert.equal(await resolution.evaluate(f => f.checkValidity()), false, 'Every rial must be accounted for');
        await parts.nth(1).locator('[data-rc-fill]').click();
        assert.equal(await field('confirmed').isChecked(), false);
        assert.equal(digits(await input(1, 'amount').inputValue()), '74000000');
        await add.click();
        assert.equal(await parts.count(), 3);
        await parts.last().locator('[data-rc-remove]').click();
        assert.equal(await parts.count(), 2);
        await kind.selectOption('recover');
        assert.equal(await parts.first().isVisible(), false);
        assert.equal(await resolution.evaluate(f => new FormData(f).has('replacements[0][amount]')), false);
        await kind.selectOption('split');
        await page.setViewportSize({...desktop, height:1130});
        await shot('split', detail.locator('details[data-rc-resolution]'));
        await page.setViewportSize(desktop);
        await submitResolution('جایگزینی چک قبلی با دو فقره چک');
        assert.equal(await rows.count(), 0);
        for (const [number, amount] of [['008831', '50000000'], ['008832', '74000000']]) {
            await byNumber(number);
            assert.equal(digits(await page.locator('.rc-amount bdi').innerText()), amount);
        }
        await byNumber('008831');
        await rows.click();
        const division = detail.locator('[data-rc-part]');
        await division.first().waitFor();
        assert.equal(await division.count(), 2);
        assert.equal(digits(await detail.locator('.rc-share strong').innerText()), '50000000');
        assert.match(digits(await division.nth(1).innerText()), /008832/);
        await division.nth(1).locator('button').click();
        await detail.locator('.rc-facts').getByText('۰۰۸۸۳۲').waitFor();
        assert.equal(digits(await detail.locator('.rc-share strong').innerText()), '74000000');
        assert.match(digits(await division.first().innerText()), /008831/);
        await shot('detail', detail.locator('.rc-focus'));
        await detail.locator('.rc-split-source button').first().click();
        await detail.locator('.rc-facts').getByText('۷۸۱۰۰۵').waitFor();
        assert.equal(await division.count(), 2);
        assert.equal(await detail.locator('form').count(), 0, 'Replaced original remains read-only');
        await markBounced('320671');
        await field('cash_amount').fill('٣٢٬٥٠٠٬٠٠٠');
        assert.equal(await field('cash_reference').isVisible(), true);
        assert.match(digits(await remainder.innerText()), /60000000/);
        await fillCheque(0, '۰۰۸۸۳۳', 'سامان');
        await parts.first().locator('[data-rc-fill]').click();
        await field('confirmed').check();
        assert.equal(await resolution.evaluate(f => f.checkValidity()), false, 'Cash portion requires its receipt reference');
        await field('cash_reference').fill('۰۰۸۳۰۵');
        assert.equal(await field('confirmed').isChecked(), false);
        await page.setViewportSize(mobile);
        await shot('mobile', detail.locator('details[data-rc-resolution]'));
        await page.setViewportSize(desktop);
        await shot('mixed', detail.locator('details[data-rc-resolution]'));
        await submitResolution('بخشی نقدی طبق رسید و مابقی یک فقره چک');
        assert.equal(await rows.count(), 0);
        await byNumber('008833');
        assert.equal(digits(await page.locator('.rc-amount bdi').innerText()), '60000000');
        await rows.click();
        await division.first().waitFor();
        assert.equal(await division.count(), 2);
        assert.match(digits(await division.first().innerText()), /نقدی.*32500000/s);
        assert.match(digits(await detail.locator('.rc-outcome').innerText()), /008305/);
        assert.equal(digits(await detail.locator('.rc-share strong').innerText()), '60000000');
        await page.setViewportSize(mobile);
        await shot('detail-mobile', detail.locator('.rc-shares'));
        await page.setViewportSize(desktop);
        await page.goto('http://localhost' + index);
        assert.equal(await rows.count(), 8, 'One-to-two replacement adds exactly one instrument');
        assert.deepEqual(errors, []);
    } finally {
        await browser.close();
    }
})().catch(error => { console.error(error); process.exitCode = 1; })
    .finally(() => { channel.close(); process.stdin.unref(); });
