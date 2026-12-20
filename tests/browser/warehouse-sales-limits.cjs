// Generate the isolated fixtures first: php tests/run.php --configuration phpunit.xml tests/browser/WarehouseSalesLimitFixtureTest.php
const {chromium} = require(process.env.PLAYWRIGHT_MODULE || 'playwright');
const fs = require('node:fs'), path = require('node:path'), assert = require('node:assert/strict');
const html = fs.readFileSync('tmp/warehouse-limits.html', 'utf8');
const fixtures = JSON.parse(fs.readFileSync('tmp/warehouse-limits.json', 'utf8'));
const boot = JSON.parse(html.match(/id="sales-limits-boot">([^<]+)</)[1]);
const base = new URL(boot.base);
const digits = s => s.replace(/[۰-۹]/g, c => '۰۱۲۳۴۵۶۷۸۹'.indexOf(c));

async function check(browser, device, width, height) {
    const mobile = device === 'mobile';
    const page = await browser.newPage({viewport:{width,height}, isMobile:mobile, hasTouch:mobile, serviceWorkers:'block'});
    const errors = [], writes = [], lookups = [];
    let rules = fixtures.empty;
    page.setDefaultTimeout(5000);
    page.on('pageerror', e => errors.push(String(e)));
    // Nothing goes to the network. All responses come from the SQLite fixture and local assets.
    await page.route('**/*', route => {
        const request = route.request(), url = new URL(request.url()), method = request.method();
        const endpoint = url.pathname.substring(base.pathname.length);
        const reply = (json, status=200) => route.fulfill({json, status});
        if (url.pathname.startsWith(base.pathname)) {
            if (method !== 'GET') writes.push({endpoint, method, body:request.postDataJSON()});
            if (method === 'GET' && endpoint === '') return route.fulfill({contentType:'text/html; charset=utf-8', body:html});
            if (method === 'GET' && endpoint === '/lookup') {
                const params = Object.fromEntries(url.searchParams);
                lookups.push(params);
                if (params.level === 'product') return reply(fixtures.products);
                if (params.q === 'CASE-28') return reply(fixtures.single);
                return reply(params.all === '1' ? fixtures.all : params.page === '2' ? fixtures.next : fixtures.first);
            }
            if (method === 'POST' && endpoint === '/preview') return reply(fixtures.preview);
            if (method === 'GET' && endpoint === '/rules') return reply(rules);
            if (method === 'POST' && endpoint === '/rules') {
                rules = fixtures.drafts;
                return reply(fixtures.created, 201);
            }
            const detail = '/rules/'+fixtures.created.id;
            if (method === 'GET' && endpoint === detail) return reply(fixtures.detail);
            if (method === 'POST' && endpoint === detail+'/activation') {
                rules = fixtures.enabled;
                return reply(fixtures.activated);
            }
            errors.push('Unexpected request: '+method+' '+endpoint);
            return reply({}, 400);
        }
        const file = path.resolve('public', '.'+decodeURIComponent(url.pathname));
        if (file.startsWith(path.resolve('public')+path.sep) && fs.existsSync(file) && fs.statSync(file).isFile()) {
            return route.fulfill({path:file});
        }
        return route.fulfill({status:204, body:''});
    });

    const loc = selector => page.locator(selector);
    const click = selector => mobile ? loc(selector).tap() : loc(selector).click();
    const option = id => '#catalog-results [role=option][data-id="'+id+'"]';
    const selectedIds = () => loc('#catalog-chips [data-remove]').evaluateAll(nodes => nodes.map(n => Number(n.dataset.remove)));
    const screenshot = async stage => {
        // Keep the fixed mobile header at the top of a full-page screenshot.
        await page.evaluate(() => window.scrollTo({top:0, behavior:'instant'}));
        await page.screenshot({path:'tmp/limits-'+device+'-'+stage+'.png',fullPage:true});
        assert(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth+1), device+' overflow at '+stage);
    };
    try {
        await page.goto(base.href);
        await loc('#catalog-search:enabled').waitFor();
        const search = loc('#catalog-search'), ids = fixtures.created.settings.target_ids;
        const main = boot.categories.find(c => !c.parent_id), sub = boot.categories.find(c => c.parent_id);
        await click('#catalog-search');
        await click(option(main.id));
        assert.deepEqual(await selectedIds(), [main.id]);
        await loc('#level').selectOption('sub');
        await search.fill('گوشي');
        await click(option(sub.id));
        assert.deepEqual(await selectedIds(), [sub.id]);
        assert.equal(lookups.length, 0, 'local category selections should not require catalog queries');
        await loc('#level').selectOption('product');
        await click('#catalog-search');
        await click('#catalog-select-all');
        await loc('#catalog-chips [data-remove]').nth(1).waitFor();
        assert.equal((await selectedIds()).length, 2);
        await loc('#level').selectOption('variant');
        assert.deepEqual(await selectedIds(), []);
        await loc('#catalog-main').selectOption(String(main.id));
        await loc('#catalog-category').selectOption(String(sub.id));
        await loc('#catalog-stock').check();
        await click('#catalog-select-all');
        await loc('#catalog-review').filter({hasText:'۲۸'}).waitFor();
        assert(lookups.some(p => p.level === 'variant' && p.category_id === String(sub.id) && p.stock_only === '1' && p.all === '1'));
        await screenshot('catalog');
        await click('#catalog-review');
        assert.equal(await loc('#catalog-results [aria-selected=true]').count(), 28);
        await click('#catalog-clear');
        await loc(option(ids[0])).waitFor();
        if (mobile) await click(option(ids[0]));
        else {
            await search.focus();
            await search.press('ArrowDown');
            await search.press('Enter');
        }
        await click('#lookup-more');
        await click(option(ids[1]));
        await search.fill('CASE-28');
        await click(option(ids[2])+':only-child');
        assert.deepEqual(await selectedIds(), ids);
        await click('#catalog-review');
        assert.equal(await loc('#catalog-results [aria-selected=true]').count(), 3);
        await screenshot('pick');

        await click('#wizard-next');
        assert.equal(await loc('#scope').inputValue(), 'seller');
        await loc('#period').selectOption('day');
        assert.match(await loc('#period-help').textContent(), /در هر روز/);
        await loc('#scope').selectOption('document');
        assert(await loc('#period-group').isHidden());
        await loc('#scope').selectOption('customer');
        await loc('#period').selectOption('range');
        await loc('#allocation').selectOption('shared');
        // Type across the Jalali widget's 300 ms opening transition before dismissing it.
        await loc('#date-from').pressSequentially('1405/09/27', {delay:40});
        if (mobile) await loc('jdp-container').getByText('بستن', {exact:true}).tap();
        else await click('#wizard-title');
        await click('[data-days="4"]');
        assert.equal(digits(await loc('#date-to').inputValue()), '1405/09/30');
        await click('[data-days="15"]');
        assert.equal(digits(await loc('#date-to').inputValue()), '1405/10/11');
        await screenshot('period');
        await click('#wizard-next');
        await loc('#save-rule:enabled').waitFor();
        assert.deepEqual(writes.map(r => r.endpoint), ['/preview']);
        const preview = writes[0].body;
        assert.deepEqual(preview.target_ids, ids);
        for (const key of ['level', 'allocation', 'scope', 'period', 'mode']) {
            assert.equal(preview[key], fixtures.created.settings[key], key);
        }
        assert.equal(Number(preview.percent), 10);
        assert.equal(digits(preview.date_from), '1405/09/27');
        assert.equal(digits(preview.date_to), '1405/10/11');
        assert.equal(digits(await loc('#limit-total').textContent()), '30');
        assert.equal(await loc('#preview-items article').count(), 3);
        await screenshot('preview');
        await click('.simulator summary');
        await loc('#test-spent').fill('۲۵');
        await click('#test-order');
        assert(await loc('#test-result.bad').isVisible());
        await loc('#test-spent').fill('۲۰');
        await click('#test-order');
        assert(await loc('#test-result.ok').isVisible());
        await click('#save-rule');
        await loc('#saved-rules [data-edit]').waitFor();
        assert.deepEqual(writes.map(r => r.endpoint), ['/preview','/rules']);
        const {request_key, ...submitted} = writes[1].body;
        assert.ok(request_key);
        assert.deepEqual(submitted, preview);
        assert.equal(await loc('#saved-rules .soft-badge').textContent(), 'غیرفعال');
        await click('#saved-rules [data-edit]');
        await loc('#catalog-chips [data-remove]').nth(2).waitFor();
        assert.deepEqual(await selectedIds(), ids);
        await click('#wizard-next');
        for (const key of ['scope','period','allocation']) assert.equal(await loc('#'+key).inputValue(), preview[key]);
        for (const key of ['from','to']) assert.equal(digits(await loc('#date-'+key).inputValue()), digits(preview['date_'+key]));
        await click('[data-tab="rules"]');
        await click('#saved-rules [data-activate]');
        await loc('#confirm-rule:visible').waitFor();
        assert.equal(writes.length, 2, 'opening activation must not activate');
        await screenshot('confirm');
        await click('#confirm-rule');
        await loc('#saved-rules .sl-on').waitFor();
        assert.equal(writes.length, 3);
        assert.deepEqual(writes[2], {endpoint:'/rules/'+fixtures.created.id+'/activation',method:'POST',body:{version:1,enabled:true}});
        assert.equal(await loc('#saved-rules [data-edit]').count(), 0);
        await screenshot('active');
        assert.deepEqual(errors, []);
        console.log(device+' OK: bulk, filters, pagination, search, dates, preview, simulation, inactive save, edit, activation');
    } catch (error) {
        await page.screenshot({path:'tmp/limits-'+device+'-failure.png',fullPage:true});
        console.error(device, errors, await loc('#form-error').textContent().catch(() => null));
        throw error;
    } finally {
        await page.close();
    }
}

(async () => {
    const browser = await chromium.launch({channel:'chrome',headless:true});
    try {
        await check(browser, 'desktop', 1440, 1000);
        await check(browser, 'mobile', 390, 844);
    } finally {
        await browser.close();
    }
})().catch(error => { console.error(error); process.exitCode = 1; });
