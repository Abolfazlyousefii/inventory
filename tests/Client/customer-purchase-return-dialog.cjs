// Run with a Playwright-enabled Node runtime. Regression: native dialog nested in a hidden Bootstrap modal.
const assert = require('node:assert/strict');
const fs = require('node:fs');
const { chromium } = require(process.env.PLAYWRIGHT_MODULE || 'playwright');
(async () => {
 const browser = await chromium.launch({channel:'chrome',headless:true});
 try {
  for (const width of [390,1366]) {
   const page = await browser.newPage({viewport:{width,height:900}});
   const errors=[];page.on('pageerror',e=>errors.push(e.message));
   await page.route('https://return-test.local/**',r=>r.fulfill({json:r.request().url().includes('categories')?{data:[]}:{data:[{key:'1:1',product_id:1,variant_id:1,name:'کالا',variant:'مدل',sku:'TEST',sold:4,returned:0,available:4,sources:[{invoice_item_id:1,invoice_number:'CPR-1',date:'1405/09/21',sold:4,returned:0,available:4,unit_price:100}]}],page:1,last_page:1,total:1}}));
   const blade=fs.readFileSync('resources/views/vouchers/return-from-sale/partials/customer-purchases-dialog.blade.php','utf8');
   let dialog=blade.slice(blade.indexOf('<dialog'),blade.indexOf('</dialog>')+9)
    .replace(/data-url="[^"]*"/,'data-url="https://return-test.local/purchases"')
    .replace(/data-categories="[^"]*"/,'data-categories="https://return-test.local/categories"')
    .replace(/data-warehouses="[^"]*"/,`data-warehouses='[{"id":2,"name":"مرجوعی","type":"return"}]'`);
   await page.setContent('<html dir="rtl"><style>'+fs.readFileSync('public/css/customer-purchase-return.css','utf8')+'</style><form id="salesReturnForm"><input id="customerId" value="1"><div id="selectedCustomerLabel">مشتری</div><button type="button" id="openCustomerPurchases">انتخاب</button></form><div class="modal" style="display:none">'+dialog+'</div></html>');
   await page.addScriptTag({path:'public/js/customer-purchase-return.js'});
   await page.locator('#openCustomerPurchases').click();
   await page.locator('.cpr-row').waitFor({state:'visible'});
   assert(await page.locator('#customerPurchasesDialog').isVisible());
   assert.equal(await page.locator('#customerPurchasesDialog').evaluate(e=>e.parentElement.tagName),'BODY');
   await page.locator('#cprClose').click();
   assert.equal(await page.locator('#customerPurchasesDialog').evaluate(e=>e.open),false);
   assert.equal(errors.length,0);
   await page.close();
  }
  console.log('PASS visible AJAX purchase dialog inside full-page hidden-modal boundary: mobile and desktop');
 } finally {await browser.close();}
})();
