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
                if (params.q === 'TEST-RETRY' && !lookups.slice(0,-1).some(p => p.q === params.q)) {
                    return reply({message:'دریافت نتایج انجام نشد.'}, 503);
                }
                if (params.level === 'product') {
                    if (params.with_variants !== '1') return reply(fixtures.products);
                    return reply(params.q === 'دوتکه' ? fixtures.parentSearch : fixtures.parents);
                }
                if (params.product_id && fixtures.groups[params.product_id]) return reply(fixtures.groups[params.product_id]);
                if (params.q === 'CASE-28') return reply(fixtures.single);
                if (params.stock_only !== '1') return reply(fixtures.unfiltered);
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
    const product = id => '#catalog-products [data-product-id="'+id+'"]';
    const modal = loc('#catalog-dialog');
    const closePicker = async control => {
        if (control === 'escape') await page.keyboard.press('Escape');
        else await click('#catalog-'+control);
        await modal.waitFor({state:'hidden'});
    };
    const selectedIds = () => loc('#catalog-chips [data-remove]').evaluateAll(nodes => nodes.map(n => Number(n.dataset.remove)));
    const resultIds = () => loc('#catalog-results [aria-selected=true]').evaluateAll(nodes => nodes.map(n => Number(n.dataset.id)));
    const screenshot = async stage => {
        const dialog = loc('dialog[open]');
        const fullPage = !await dialog.isVisible();
        if (fullPage) await page.evaluate(() => window.scrollTo({top:0, behavior:'instant'}));
        else assert(await dialog.evaluate(el => {
            const rect = el.getBoundingClientRect();
            return rect.width <= innerWidth+1 && rect.height <= innerHeight+1 && el.scrollWidth <= el.clientWidth+1;
        }), device+' dialog overflow at '+stage);
        await page.screenshot({path:'tmp/limits-'+device+'-'+stage+'.png',fullPage});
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
        const [one, two] = fixtures.parents.data;
        const firstGroup = fixtures.groups[one.id].data, secondGroup = fixtures.groups[two.id].data;
        await loc('#level').selectOption('product');
        await modal.waitFor();
        await loc(option(one.id)).waitFor();
        assert(lookups.some(p => p.level === 'product' && p.chooser === '1' && p.with_variants !== '1'));
        assert(await modal.evaluate(el => el.contains(document.activeElement)), 'keyboard focus enters the picker');
        assert.deepEqual(await resultIds(), []);
        await search.fill('TEST-RETRY');
        await loc('#catalog-retry').waitFor();
        assert(await loc('#catalog-select-all').isHidden(), 'failed search must not reuse prior results');
        await click('#catalog-retry');
        await loc(option(one.id)).waitFor();
        await click('#catalog-reset');
        await loc(option(one.id)).waitFor();
        await click('#catalog-select-all');
        assert.equal((await resultIds()).length, fixtures.products.total);
        await click('#catalog-clear');
        await click(option(one.id));
        await click(option(two.id));
        await screenshot('products');
        await closePicker('apply');
        assert.deepEqual(await selectedIds(), [one.id,two.id]);
        await click('#catalog-open');
        await click('#catalog-clear');
        await closePicker('cancel');
        assert.deepEqual(await selectedIds(), [one.id,two.id], 'cancel must discard the draft');

        await loc('#level').selectOption('variant');
        await modal.waitFor();
        assert.deepEqual(await selectedIds(), []);
        assert.equal(await loc('#catalog-by-product').getAttribute('aria-pressed'), 'true');
        await loc(product(one.id)).waitFor();
        assert(lookups.some(p => p.level === 'product' && p.with_variants === '1' && p.chooser === '1'));
        if (mobile) await screenshot('parents');
        await click(product(one.id));
        await loc(option(firstGroup[0].id)).waitFor();
        assert(lookups.some(p => p.level === 'variant' && p.product_id === String(one.id) && p.chooser === '1'));
        assert.equal(await loc('#catalog-results [role=option]').count(), firstGroup.length);
        const firstChoice = digits(await loc(option(firstGroup[0].id)).textContent());
        assert(firstChoice.includes(firstGroup[0].code) && firstChoice.includes(String(firstGroup[0].stock)));
        await click('#catalog-select-all');
        assert.deepEqual(await resultIds(), firstGroup.map(row => row.id), 'select all stays within one product');
        await click('#catalog-clear');
        await click(option(firstGroup[0].id));
        await click(option(firstGroup[2].id));
        await screenshot('variants');
        if (mobile) await click('#catalog-products-back');
        await loc('#catalog-product-search').fill('دوتکه');
        await loc(product(one.id)).waitFor({state:'detached'});
        await click(product(two.id));
        await click(option(secondGroup[0].id));
        assert.deepEqual(await resultIds(), [secondGroup[0].id]);
        const mixed = [firstGroup[0].id, firstGroup[2].id, secondGroup[0].id];
        await click('#catalog-review');
        assert.deepEqual(await resultIds(), mixed);
        await closePicker('apply');
        assert.deepEqual(await selectedIds(), mixed);
        await click('#catalog-open');
        await click('#catalog-clear');
        await loc('#catalog-product-search').fill('دوتکه');
        await closePicker('escape');
        assert.deepEqual(await selectedIds(), mixed, 'Escape must restore the committed variants');
        await click('#catalog-open');
        await click('#catalog-flat');
        await loc(option(firstGroup[0].id)).waitFor();
        assert.deepEqual(await resultIds(), mixed, 'changing the search mode must not lose choices');
        await click('#catalog-by-product');
        await click(product(one.id));
        await loc(option(firstGroup[0].id)).waitFor();
        assert.deepEqual(await resultIds(), mixed.slice(0, 2));
        await click('#catalog-flat');
        await loc(option(secondGroup[0].id)).waitFor();
        await click('#catalog-clear');
        assert(await loc('#catalog-filters').isHidden());
        await click('#catalog-filters-toggle');
        await loc('#catalog-main').selectOption(String(main.id));
        await loc('#catalog-category').selectOption(String(sub.id));
        await loc('#catalog-stock').check();
        await loc('#catalog-select-all').filter({hasText:'۳۶'}).waitFor();
        await screenshot('filters');
        await click('#catalog-filters-toggle');
        await click('#catalog-select-all');
        await loc('#catalog-review').filter({hasText:'۳۶'}).waitFor();
        assert(lookups.some(p => p.level === 'variant' && p.category_id === String(sub.id) && p.stock_only === '1' && p.all === '1'));
        await screenshot('catalog');
        await click('#catalog-review');
        assert.deepEqual(await resultIds(), fixtures.all.data.map(row => row.id));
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
        await click('#catalog-review');
        assert.deepEqual(await resultIds(), ids);
        await screenshot('pick');
        await closePicker('apply');
        assert.deepEqual(await selectedIds(), ids);
        assert(lookups.some(p => p.level === 'product' && p.with_variants === '1' && p.q === 'دوتکه'));
        assert(lookups.some(p => p.level === 'variant' && !p.product_id && p.page === '2'));
        assert(lookups.some(p => p.level === 'variant' && !p.product_id && p.q === 'CASE-28'));
        assert.deepEqual(writes, [], 'selecting the catalog must not save or preview a rule');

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
        console.log(device+' OK: picker apply/cancel/Escape, product variants, bulk, filters, pagination, search, dates, preview, simulation, inactive save, edit, activation');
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
