const {chromium} = require(process.env.PLAYWRIGHT_MODULE || 'playwright');
const fs = require('node:fs'), path = require('node:path'), assert = require('node:assert/strict');

(async () => {
    const browser = await chromium.launch({channel: 'chrome', headless: true});
    try {
        const page = await browser.newPage({viewport: {width: 1600, height: 980}});
        const errors = [], writes = [];
        let firstSellerId;
        page.setDefaultTimeout(5000);
        page.on('pageerror', e => errors.push(String(e)));
        await page.route('**/*', route => {
            const u = new URL(route.request().url());
            if (route.request().method() !== 'GET') writes.push(route.request().method());
            if (u.pathname === '/finance/reports/seller-returns/export' && u.searchParams.get('format') === 'print') {
                return route.fulfill({contentType:'text/html', body:fs.readFileSync('tmp/sr-print.html', 'utf8')});
            }
            if (u.pathname === '/finance/reports/seller-returns') {
                const sellers = [...u.searchParams].filter(([key]) => /^seller_ids?(?:\[\d*\])?$/.test(key)).map(([,id])=>id);
                const state = u.searchParams.get('condition') === 'healthy' ? 'healthy' :
                    u.searchParams.get('page') === '2' ? 'page2' : u.searchParams.has('many') ? 'many' :
                    sellers.length === 1 && sellers[0] === firstSellerId ? 'single' :
                    u.searchParams.get('invoice_filter') === 'without' ? 'no-returns' : u.searchParams.has('empty') ? 'empty' : 'main';
                return route.fulfill({contentType:'text/html', body: fs.readFileSync('tmp/sr-'+state+'.html', 'utf8')});
            }
            const file = path.resolve('public', '.'+decodeURIComponent(u.pathname));
            if (file.startsWith(path.resolve('public') + path.sep) && fs.existsSync(file) && fs.statSync(file).isFile()) {
                return route.fulfill({path:file});
            }
            return route.fulfill({status:204, body:''});
        });
        const base = 'http://localhost/finance/reports/seller-returns';
        const table = page.locator('.sr-comparison .sr-sellers');
        const chart = page.locator('#sr-chart');
        const detail = page.locator('#sr-detail');
        const columns = chart.locator('.sr-column');
        const invoices = page.locator('.sr-invoice');
        const filters = page.locator('#sr-filters');
        const view = page.locator('#sr-view');
        const back = page.locator('#sr-show-all');
        const drill = page.locator('#sr-drill');
        const checkLayout = async stage => {
            const overflow = await page.evaluate(() => document.documentElement.scrollWidth > innerWidth);
            assert.equal(overflow, false, 'overflow on '+stage+' at '+page.viewportSize().width);
        };
        const expectStage = async active => {
            await active.waitFor({state:'visible'});
            for (const stage of [table, chart, detail]) assert.equal(await stage.isVisible(), active === stage, 'Only one comparison stage should be visible');
            await checkLayout('comparison');
        };
        const openChart = async () => {
            await view.click();
            await expectStage(chart);
            await columns.first().waitFor({state:'visible'});
        };
        await page.goto(base);
        await expectStage(table);
        assert.equal(await page.locator('.sr-highlights > div:visible').count(), 3);
        assert.equal(await table.locator('tbody tr:visible').count(), 5);
        assert.equal(await table.locator('thead th').count(), 5);
        assert.equal(await filters.isVisible(), false);
        assert.equal(await invoices.first().isVisible(), false);
        assert.equal(await page.locator('.sr-months table').isVisible(), false);
        assert.equal(await page.locator('[name=date_from]').inputValue(), '۱۴۰۵/۰۸/۰۱');
        await page.screenshot({path:'tmp/sr-desktop.png'});
        const series = await page.locator('#sr-chart-data').evaluate(el => JSON.parse(el.textContent));
        assert.equal(series.summary.count, 41);
        const seller = series.sellers.find(row => row.seller === 'فروشنده نمونه اول');
        firstSellerId = String(seller.seller_id);
        const sellerLink = table.locator('[data-seller="'+firstSellerId+'"]');
        await sellerLink.click();
        await expectStage(detail);
        assert.equal(await page.locator('#sr-highlights').isVisible(), false);
        assert.equal(await page.locator('#sr-folds').isVisible(), false);
        for (const format of ['print','xlsx']) {
            const href = await page.locator('[data-export='+format+']').getAttribute('href');
            assert.equal(new URL(href).searchParams.get('seller_ids[0]'),firstSellerId);
        }
        assert.equal(await page.locator('#sr-focus-title').innerText(), seller.seller);
        assert.equal(await drill.getAttribute('href'), seller.url);
        await back.click();
        await expectStage(table);
        assert.equal(await sellerLink.evaluate(el => el === document.activeElement),true);
        for (const format of ['print','xlsx']) {
            const href = await page.locator('[data-export='+format+']').getAttribute('href');
            assert.equal(new URL(href).searchParams.has('seller_ids[0]'),false);
        }
        await page.locator('#sr-overview').click();
        await expectStage(detail);
        assert.equal(await detail.locator('.sr-ring-surface path').count(), 2);
        await drill.click();
        await invoices.first().waitFor({state:'visible'});
        await page.goto(base);
        await expectStage(table);
        await openChart();
        assert.equal(await columns.count(), 5);
        assert.equal(await chart.locator('.sr-cap').count(), 5);
        await chart.screenshot({path:'tmp/sr-chart-desktop.png'});
        for (const key of ['rate','sales','quantity_rate','return_quantity','return_amount']) {
            const metric = chart.locator('[data-metric='+key+']');
            await metric.click();
            const ids = await columns.evaluateAll(nodes => nodes.map(n=>Number(n.dataset.seller)));
            const sorted = [...series.sellers].sort((a,b)=>b[key]-a[key] || b.sales-a.sales);
            assert.deepEqual(ids, sorted.map(s=>s.seller_id));
            await columns.first().press('Enter');
            await expectStage(detail);
            assert.equal(await page.locator('#sr-focus-title').innerText(), sorted[0].seller);
            assert.equal(await drill.getAttribute('href'), sorted[0].url);
            if (key === 'rate') {
                await detail.screenshot({path:'tmp/sr-detail-desktop.png'});
                await page.goBack();
            } else {
                await back.click();
            }
            await expectStage(chart);
            assert.equal(await metric.getAttribute('aria-pressed'), 'true');
        }
        await chart.locator('#sr-depth').click();
        assert.equal(await chart.locator('.sr-cap,.sr-side,.sr-ring-edge').count(), 0);
        await columns.first().click();
        await expectStage(detail);
        assert.equal(await detail.locator('.sr-ring-edge').count(), 0);
        await back.click();
        await expectStage(chart);
        await chart.locator('#sr-depth').click();
        assert.equal(await chart.locator('.sr-side').count(), 10);
        await view.click();
        await expectStage(table);
        await sellerLink.click();
        await expectStage(detail);
        await drill.click();
        await page.waitForURL(/#sr-invoices$/);
        await invoices.first().waitFor({state:'visible'});
        assert.equal(await invoices.count(), seller.count);
        for (const content of await invoices.allInnerTexts()) assert.ok(content.includes(seller.seller));
        await page.goBack();
        await expectStage(detail);
        await back.click();
        await expectStage(table);
        await page.goto(base);
        await page.locator('#sr-more').click();
        assert.ok(await page.locator('input[name=q]').isVisible());
        await page.locator('#sr-more').click();
        assert.equal(await filters.isVisible(), false);
        await page.locator('#sr-more').click();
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
        await openChart();
        assert.equal(await chart.locator('.sr-color-damaged').count(), 0);
        await columns.first().click();
        await expectStage(detail);
        assert.equal(await detail.locator('.sr-ring-surface path').count(), 1);
        assert.equal(new URL(await drill.getAttribute('href')).searchParams.get('condition'), 'healthy');
        await page.goto(base+'?invoice_filter=without');
        assert.equal(await filters.isVisible(), false);
        await openChart();
        assert.equal(await chart.locator('.sr-cap,.sr-face,.sr-side').count(), 0);
        await columns.first().click();
        await expectStage(detail);
        assert.equal(await detail.locator('.sr-ring-surface .sr-color-empty').count(), 1);
        await page.goto(base+'?empty');
        assert.equal(await chart.count(), 0);
        await page.setViewportSize({width:1180, height:950});
        await page.goto(base+'?many');
        await openChart();
        const firstPageCount = await columns.count();
        assert.ok(firstPageCount > 0 && firstPageCount < 15);
        const pageCount = Math.ceil(15 / firstPageCount);
        const seen = new Set();
        for (let i=0; i<pageCount; i++) {
            if (i) await chart.locator('#sr-next').click();
            for (const id of await columns.evaluateAll(nodes => nodes.map(n=>n.dataset.seller))) seen.add(id);
        }
        assert.equal(seen.size, 15);
        await chart.locator('[data-metric=rate]').click();
        for (let i=1; i<pageCount; i++) await chart.locator('#sr-next').click();
        assert.equal(await columns.last().locator('.sr-value').innerText(), '—');
        await chart.locator('#sr-prev').click();
        await page.locator('#appThemeToggle').click();
        await chart.screenshot({path:'tmp/sr-chart-dark.png'});
        await columns.first().click();
        await expectStage(detail);
        await detail.screenshot({path:'tmp/sr-detail-dark.png'});
        await page.locator('#appThemeToggle').click();
        await page.goto(base);
        await openChart();
        await page.locator('.sr-comparison a[href*="condition=healthy"]').first().click();
        await page.waitForURL(/condition=healthy.*#sr-chart$/);
        await expectStage(chart);
        await page.goto(base);
        await page.locator('.sr-months > summary').click();
        assert.equal(await page.locator('.sr-months tbody tr:visible').count(), 2);
        await page.locator('#sr-invoices > summary').click();
        const first = invoices.first();
        await first.locator('.sr-lines summary').click();
        assert.match(await first.locator('.sr-lines a:visible').getAttribute('href'), /\/vouchers\/section\/return-from-sale\//);
        assert.match(await first.locator('.sr-main a').getAttribute('href'), /\/invoices\//);
        await page.locator('#sr-invoices').evaluate(el => el.scrollIntoView({behavior: 'instant'}));
        await page.screenshot({path:'tmp/sr-invoices.png'});
        for (const width of [1280, 900, 768, 390, 350]) {
            await page.setViewportSize({width,height:930});
            await checkLayout('invoices');
            await page.goto(base+'?viewport='+width);
            await expectStage(table);
            if(width === 390) {
                await page.evaluate(() => Promise.all(document.getAnimations().filter(a => a.playState === 'running' && a.effect.getTiming().iterations === 1).map(a => a.finished.catch(()=>{}))));
                await page.screenshot({path:'tmp/sr-mobile.png'});
            }
            await openChart();
            if(width === 390) await chart.screenshot({path:'tmp/sr-chart-mobile.png'});
            await columns.first().click();
            await expectStage(detail);
            if(width === 390) await detail.screenshot({path:'tmp/sr-detail-mobile.png'});
            await back.click();
            await expectStage(chart);
            await view.click();
            await expectStage(table);
            await page.locator('#sr-invoices > summary').click();
            await first.locator('.sr-lines summary').click();
            await checkLayout('invoice lines');
            if(width === 390) {
                await first.evaluate(el=>el.scrollIntoView({behavior: 'instant', block:'center'}));
                await page.screenshot({path:'tmp/sr-mobile-lines.png'});
            }
        }
        await page.locator('.sr-paging a').first().click();
        await page.waitForURL(/page=2/);
        await first.waitFor({state:'visible'});
        assert.equal(await page.locator('.sr-invoice:visible').count(), 11);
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
        console.log('Seller returns: summary, staged charts, seller detail, navigation, filters, dates, exports, invoices, return links, paging, monthly detail and responsive layouts passed.');
    } finally { await browser.close(); }
})().catch(error => { console.error(error); process.exitCode = 1; });
