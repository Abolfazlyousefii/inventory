const {chromium}=require(process.env.PLAYWRIGHT_MODULE||'playwright');
const fs=require('fs'),path=require('path'),assert=require('assert');
(async()=>{
 const browser=await chromium.launch({channel:'chrome',headless:true});
 const page=await browser.newPage({viewport:{width:1600,height:1000}}); const errors=[];const writes=[];
 page.on('pageerror',e=>errors.push(String(e)));
 const fixture=JSON.parse(fs.readFileSync('tmp/invoice-flow-fixture.json','utf8'));
 let fail=false;
 await page.route('**/*',async route=>{
   const req=route.request(),u=new URL(req.url()); if(req.method()!=='GET')writes.push(req.method());
   if(u.pathname.endsWith('/invoice-flow/detail')){
     if(fail)return route.fulfill({status:500,json:{}});
     return route.fulfill({json:fixture.rows.find(r=>r.id===Number(u.searchParams.get('invoice_id'))) });
   }
   if(u.pathname.endsWith('/invoice-flow'))return route.fulfill({contentType:'text/html',body:fs.readFileSync('tmp/invoice-flow-fixture.html','utf8')});
   const p=path.resolve('public','.'+decodeURIComponent(u.pathname));
   if(p.startsWith(path.resolve('public')+path.sep)&&fs.existsSync(p)&&fs.statSync(p).isFile())return route.fulfill({path:p});
   return route.fulfill({status:204,body:''});
 });
 await page.goto('http://localhost/finance/reports/invoice-flow?period=custom&date_from=1405/09/10&date_to=1405/09/20');
 await page.locator('#if-legend button').first().waitFor();
 assert.equal(await page.locator('#if-legend button').count(),5);
 await page.screenshot({path:'tmp/invoice-flow-desktop.png',fullPage:true});
 await page.getByRole('button',{name:'سابقهٔ تأیید مجدد مالی',exact:false}).first().click();
 assert.equal(await page.locator('#if-group').inputValue(),'referred');
 assert.match(await page.locator('#if-list-count').innerText(),/۱۱/);
 await page.locator('#if-invoices button').first().click();
 await page.locator('#if-detail-body').getByText('مغایرت موجودی هنگام جمع‌آوری',{exact:false}).first().waitFor();
 assert.equal(await page.locator('#if-detail img').count(),0);
 await page.screenshot({path:'tmp/invoice-flow-detail.png'});
 await page.locator('#if-detail-close').click();
 fail=true;await page.locator('#if-invoices button').first().click();await page.getByText('دریافت جزئیات انجام نشد. دوباره تلاش کنید.').waitFor();
 fail=false;await page.getByRole('button',{name:'تلاش مجدد',exact:true}).click();await page.locator('#if-detail-body h3').first().waitFor();await page.keyboard.press('Escape');
 await page.locator('[data-tab=products]').click();assert.equal(await page.locator('#if-products button').count(),8);await page.locator('#if-more-products').click();assert.equal(await page.locator('#if-products button').count(),11);
 await page.locator('#if-products button').first().click();assert.equal(await page.locator('#if-invoices tr').count(),1);assert.match(await page.locator('#if-list-export').getAttribute('href'),/product_key=/);
 await page.locator('#if-list-clear').click();assert.equal(await page.locator('#if-invoices tr').count(),15);
 await page.locator('#if-next').click();assert.match(await page.locator('#if-page').innerText(),/۲/);
 await page.locator('[data-tab=overview]').click();await page.locator('[data-trend=percent]').click();
 await page.locator('#if-reason-metric').selectOption('invoices');assert.match(await page.locator('#if-reason-basis').innerText(),/فاکتور/);
 await page.locator('#if-period').selectOption('day');assert.equal(await page.locator('[data-date]').isVisible(),true);assert.equal(await page.locator('[data-month]').first().isVisible(),false);
 await page.locator('#if-period').selectOption('custom');assert.equal(await page.locator('[data-end]').isVisible(),true);
 for(const width of [1280,768,390]){
  await page.setViewportSize({width,height:1000});
  assert.equal(await page.evaluate(()=>document.documentElement.scrollWidth>window.innerWidth),false,`overflow at ${width}`);
  await page.screenshot({path:`tmp/invoice-flow-${width}.png`,fullPage:true});
 }
 await page.setViewportSize({width:1600,height:1000});await page.emulateMedia({media:'print'});await page.pdf({path:'tmp/invoice-flow-print.pdf',format:'A4',landscape:true,printBackground:true});
 assert.deepEqual(errors,[]);assert.deepEqual(writes,[]);
 console.log('Invoice flow browser: charts, drilldowns, details, retry, XSS, export selection, pagination, periods, responsive and print passed.');
 await browser.close();
})().catch(e=>{console.error(e);process.exit(1)});
