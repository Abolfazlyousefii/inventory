const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const { chromium } = require(process.env.PLAYWRIGHT_MODULE || 'playwright');

// Render the actual Blade fixture with PURCHASE_RETURN_PREVIEW=1 in CustomerPurchaseReturnTest.
const html = fs.readFileSync('tmp/customer-purchase-return-live.html', 'utf8');
const base = '/vouchers/section/return-from-sale';
const fixtureCustomer = {id:1, name:'مشتری آزمایشی'};
const source = (id, invoice, available = 5, price = 100) => ({
    invoice_item_id:id, invoice_id:invoice, invoice_number:'CPR-'+invoice, date:'1405/09/21',
    sold:available, returned:0, available, unit_price:price, historical_unit_price:price,
    net_refund_total:available*price, previously_returned_amount:0, line_discount:0, allocated_invoice_discount:0,
});
const product = (id, sources) => ({
    key:id+':'+id, product_id:id, variant_id:id, name:'کالا '+id, variant:'مدل', sku:'SKU'+id,
    available:sources.reduce((sum, item)=>sum+item.available,0), sources,
});
const first = product(1,[source(1,10)]);
const second = product(2,[source(2,20),source(3,30,3,200)]);
const unavailable = product(4,[source(4,40,0)]);
const contentTypes = {'.js':'text/javascript','.css':'text/css','.woff2':'font/woff2'};

async function run(browser, width) {
    const page = await browser.newPage({viewport:{width,height:width===320?568:900}});
    const posts = [];
    const errors = [];
    page.on('pageerror', error => errors.push(error.message));
    page.on('dialog', dialog => dialog.accept());
    await page.route('http://localhost:8081/**', async route => {
        const request = route.request();
        const url = new URL(request.url());
        if (request.method() !== 'GET') {
            posts.push({path:url.pathname, body:request.postDataJSON()});
            return route.fulfill({json:{ok:true,message:'سند آزمایشی ثبت شد.'}});
        }
        if (url.pathname === base+'/create') return route.fulfill({body:html, contentType:'text/html'});
        if (url.pathname.endsWith('/customers/search')) return route.fulfill({json:{data:[fixtureCustomer]}});
        if (url.pathname.endsWith('/customers/1/invoices')) {
            return route.fulfill({json:{invoices:[{id:10,uuid:'CPR-10',items_count:1,total:500}]}});
        }
        if (url.pathname.endsWith('/invoices/10/items')) {
            return route.fulfill({json:{items:[{
                ...source(1,10), product_id:1, variant_id:1, product_name:'کالا ۱', variant_name:'مدل',
                quantity:5, previously_returned:0, returnable:5, net_refund_unit_price:100,
            }]}});
        }
        if (url.pathname.endsWith('/categories')) return route.fulfill({json:{data:[]}});
        if (url.pathname === '/sales-return-purchases/1') {
            const query = url.searchParams.get('q');
            if (query === 'slow') await new Promise(resolve=>setTimeout(resolve,450));
            if (query === 'error') return route.fulfill({status:503,json:{}});
            const current = Number(url.searchParams.get('page') || 1);
            const data = query === 'multi' ? [second] : current === 2 ? [second] : [first, unavailable];
            return route.fulfill({json:{data,page:current,last_page:query==='multi'?1:2,total:data.length}});
        }
        const file = path.resolve('public','.'+url.pathname);
        if (file.startsWith(path.resolve('public')+path.sep) && fs.existsSync(file) && fs.statSync(file).isFile()) {
            return route.fulfill({path:file,contentType:contentTypes[path.extname(file)]});
        }
        return route.fulfill({json:{}});
    });

    await page.goto('http://localhost:8081'+base+'/create');
    await page.locator('#customerSearch').fill('آزمایشی');
    await page.getByRole('option',{name:/مشتری آزمایشی/}).click();
    await page.locator('#openAddItem').click();
    const modal = page.locator('#customerPurchasesDialog');
    const filters = modal.locator('.cpr-filter-menu');
    const add = modal.locator('#cprAddItems');
    await modal.locator('[data-key="1"]').waitFor();
    assert.equal(await filters.evaluate(element=>element.open),false);
    assert(await add.isDisabled());
    assert(await modal.locator('[data-key="4"] [data-pick]').isDisabled());
    assert.equal(await modal.getByRole('button',{name:/ثبت نهایی|ذخیره پیش/}).count(),0);
    assert.equal(await modal.getByRole('textbox',{name:'تعداد برگشت'}).count(),0);

    await filters.locator('summary').click();
    await modal.locator('#cprSelectPage').check();
    await filters.locator('summary').click();
    await modal.getByRole('button',{name:'بعدی'}).click();
    await modal.getByText('انتخاب فاکتور',{exact:true}).click();
    await modal.locator('[data-key="2"] [data-pick]').check();
    await modal.locator('[data-key="3"] [data-pick]').check();
    assert.match(await modal.locator('#cprCount').textContent(),/۳ قلم/);
    await add.click();
    assert.equal(posts.length,0);
    assert.equal(await modal.isVisible(),false);
    assert.equal(await page.locator('#itemsTable tbody tr').count(),3);
    assert.equal(await page.locator('#invoiceId').inputValue(),'');
    assert.equal(await page.locator('#purchaseSelection').inputValue(),'1');
    assert.match(await page.locator('#itemsTable tbody').textContent(),/CPR-۳۰/);

    await page.locator('#openCustomerPurchases').click();
    await modal.getByText('در فرم است',{exact:true}).waitFor();
    const search=modal.locator('#cprSearch');
    await search.fill('slow');
    await page.waitForTimeout(280);
    await search.fill('multi');
    await modal.locator('[data-product-key="2:2"]').waitFor();
    await modal.getByText('انتخاب فاکتور',{exact:true}).click();
    assert.equal(await modal.getByText('در فرم است',{exact:true}).count(),2);
    assert(await add.isDisabled());
    await search.fill('error');
    await modal.locator('#cprRetry').waitFor();
    assert.equal(await modal.evaluate(element=>element.scrollWidth>element.clientWidth),false);
    await modal.locator('#cprClose').click();

    const quantity = width < 600 ? page.locator('#mobileItems [data-i="0"].qty') : page.locator('#itemsTable [data-i="0"].qty');
    await quantity.fill('2');
    assert.match(await page.locator('[data-sum=qty]').textContent(),/۴/);
    await Promise.all([
        page.waitForResponse(response=>response.request().method()==='POST' && response.url().endsWith(base)),
        page.locator('#applyButton').click(),
    ]);
    assert.equal(posts.length,1);
    assert.equal(posts[0].path,base);
    assert.equal(posts[0].body.action,'apply');
    assert.equal(posts[0].body.purchase_selection,'1');
    const saved=JSON.parse(posts[0].body.items_payload).items;
    assert.deepEqual(saved.map(item=>item.invoice_item_id),[1,2,3]);
    assert.deepEqual(saved.map(item=>item.return_quantity),[2,1,1]);

    if (width === 1366) {
        await page.goto('http://localhost:8081'+base+'/create');
        await page.locator('#customerSearch').fill('آزمایشی');
        await page.getByRole('option',{name:/مشتری آزمایشی/}).click();
        await page.locator('#invoiceSelect').selectOption('10');
        await page.locator('#openAddItem').click();
        await page.locator('#internalItemsModal .invoice-pick').check();
        await page.locator('#addSelectedInvoiceItems').click();
        assert.equal(await page.locator('#itemsTable tbody tr').count(),1);
        assert.equal(await page.locator('#purchaseSelection').inputValue(),'0');
        assert.equal(await page.locator('#invoiceId').inputValue(),'10');
        await page.locator('#openCustomerPurchases').click();
        await page.locator('#customerPurchasesDialog').getByText('در فرم است',{exact:true}).waitFor();
        assert.equal(posts.length,1);
    }

    assert.deepEqual(errors,[]);
    await page.close();
}

(async () => {
    const browser = await chromium.launch({channel:'chrome',headless:true});
    try {
        for (const width of [1366,390,320]) await run(browser,width);
        console.log('PASS selection-only popup and real main form in three viewport sizes');
    } finally {
        await browser.close();
    }
})().catch(error=>{console.error(error);process.exitCode=1;});
