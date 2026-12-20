const {chromium} = require(process.env.PLAYWRIGHT_MODULE || 'playwright');
const fs = require('node:fs'), path = require('node:path'), assert = require('node:assert/strict');

(async () => {
    const browser = await chromium.launch({channel: 'chrome', headless: true});
    try {
        const page = await browser.newPage({viewport: {width: 1600, height: 980}});
        const errors = [], writes = [];
        page.setDefaultTimeout(5000);
        page.on('pageerror', e => errors.push(String(e)));
        await page.route('**/*', route => {
            const u = new URL(route.request().url());
            if (route.request().method() !== 'GET') writes.push(route.request().method());
            if (u.pathname === '/finance/reports/seller-returns/export' && u.searchParams.get('format') === 'print') {
                return route.fulfill({contentType:'text/html', body:fs.readFileSync('tmp/sr-print.html', 'utf8')});
            }
            if (u.pathname === '/finance/reports/seller-returns') {
                const state = u.searchParams.get('condition') === 'healthy' ? 'healthy' : u.searchParams.get('page') === '2' ? 'page2' : 'main';
                return route.fulfill({contentType:'text/html', body: fs.readFileSync('tmp/sr-'+state+'.html', 'utf8')});
            }
            const file = path.resolve('public', '.'+decodeURIComponent(u.pathname));
            if (file.startsWith(path.resolve('public') + path.sep) && fs.existsSync(file) && fs.statSync(file).isFile()) {
                return route.fulfill({path:file});
            }
            return route.fulfill({status:204, body:''});
        });
        const base = 'http://localhost/finance/reports/seller-returns';
        await page.goto(base);
        assert.equal(await page.locator('.sr-comparison tbody tr').count(), 5);
        assert.equal(await page.locator('[name=date_from]').inputValue(), '۱۴۰۵/۰۸/۰۱');
        await page.screenshot({path:'tmp/sr-desktop.png'});
        await page.locator('#sr-sellers summary').click();
        const find = page.locator('#sr-find');
        await find.fill('اول');
        const options = page.locator('#sr-sellers input[type=checkbox]:visible');
        assert.equal(await options.count(), 1);
        await options.first().check();
        await find.fill('دوم');
        await options.first().check();
        await page.locator('#sr-done').click();
        assert.match(await page.locator('#sr-selection').innerText(),/۲ فروشنده/);
        await page.locator('select[name=condition]').selectOption('healthy');
        await page.locator('#sr-filters button[type=submit]').click();
        await page.waitForURL(/condition=healthy/);
        assert.equal(new URL(page.url()).searchParams.getAll('seller_ids[]').length, 2);
        for (const format of ['print','xlsx']) {
            const href = await page.locator('.sr-head a[href*="format='+format+'"]').getAttribute('href');
            assert.equal(new URL(href).searchParams.get('condition'), 'healthy');
        }
        assert.equal(await page.locator('.sr-kind-damaged').count(), 0);
        await page.goto(base);
        await page.locator('.sr-months summary').click();
        assert.equal(await page.locator('.sr-months tbody tr:visible').count(), 2);
        const first = page.locator('.sr-invoice').first();
        await first.locator('.sr-lines summary').click();
        assert.match(await first.locator('.sr-lines a:visible').getAttribute('href'), /\/vouchers\/section\/return-from-sale\//);
        assert.match(await first.locator('.sr-main a').getAttribute('href'), /\/invoices\//);
        await page.locator('#sr-invoices').evaluate(el => el.scrollIntoView({behavior: 'instant'}));
        await page.screenshot({path:'tmp/sr-invoices.png'});
        for (const width of [1280, 900, 768, 390, 350]) {
            await page.setViewportSize({width,height:930});
            assert.equal(await page.evaluate(() => document.documentElement.scrollWidth > innerWidth),false,'overflow at '+width);
            if(width === 390) {
                await page.evaluate(() => Promise.all(document.getAnimations().filter(a => a.playState === 'running' && a.effect.getTiming().iterations === 1).map(a => a.finished.catch(()=>{}))));
                await first.evaluate(el=>el.scrollIntoView({behavior: 'instant', block:'center'}));
                await page.screenshot({path:'tmp/sr-mobile-lines.png'});
                await page.evaluate(()=>window.scrollTo({top:0,behavior:'instant'}));
                await page.screenshot({path:'tmp/sr-mobile.png'});
            }
        }
        await page.locator('.sr-paging a').first().click();
        await page.waitForURL(/page=2/);
        assert.equal(await page.locator('.sr-invoice').count(), 11);
        await page.setViewportSize({width:1400, height:920});
        await page.goto(base+'/export?format=print');
        assert.equal(await page.locator('table:visible').count(), 2);
        await page.pdf({path:'tmp/sr-summary.pdf', preferCSSPageSize:true});
        await page.locator('[data-section=invoices]').check();
        assert.equal(await page.locator('#invoices tbody tr:visible').count(), 41);
        await page.locator('[data-section=returns]').check();
        assert.equal(await page.locator('#returns tbody tr:visible').count(), 27);
        await page.locator('[data-section=invoices]').uncheck();
        assert.equal(await page.locator('#invoices').isVisible(), false);
        assert.deepEqual(writes, []);
        assert.deepEqual(errors, []);
        console.log('Seller returns: filters, dates, exports, invoices, return links, paging, monthly detail and responsive layouts passed.');
    } finally { await browser.close(); }
})().catch(error => { console.error(error); process.exitCode = 1; });
