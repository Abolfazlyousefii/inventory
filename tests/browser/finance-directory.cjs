const {chromium}=require(process.env.PLAYWRIGHT_MODULE||'playwright');
const fs=require('fs'),path=require('path'),assert=require('assert');
(async()=>{
 const browser=await chromium.launch({channel:'chrome',headless:true});const page=await browser.newPage({viewport:{width:1600,height:1000}});const errors=[],writes=[];
 page.on('pageerror',e=>errors.push(String(e)));
 await page.route('**/*',async route=>{
  const u=new URL(route.request().url());if(route.request().method()!=='GET')writes.push(route.request().method());
  if(u.pathname==='/finance/reports')return route.fulfill({contentType:'text/html',body:fs.readFileSync('tmp/finance-directory-fixture.html','utf8')});
  const p=path.resolve('public','.'+decodeURIComponent(u.pathname));
  if(p.startsWith(path.resolve('public')+path.sep)&&fs.existsSync(p)&&fs.statSync(p).isFile())return route.fulfill({path:p});
  return route.fulfill({status:204,body:''});
 });
 await page.goto('http://localhost/finance/reports');await page.locator('#finance-report-directory[data-view=grid]').waitFor();
 assert.equal(await page.locator('.frd-card:visible').count(),4);
 const hrefs=await page.locator('.frd-card-footer a').evaluateAll(nodes=>nodes.map(n=>new URL(n.href).pathname));assert.deepEqual(hrefs,['/finance/reports/receipts','/finance/reports/top-products','/finance/reports/invoice-flow','/finance/reports/seller-returns']);
 await page.locator('#frd-search').fill('برگشت');assert.equal(await page.locator('.frd-card:visible').count(),1);await page.locator('#frd-search').clear();
 await page.screenshot({path:'tmp/finance-directory-desktop.png',fullPage:true});
 await page.keyboard.press('/');assert.equal(await page.locator('#frd-search').evaluate(e=>e===document.activeElement),true);
 await page.locator('#frd-search').fill('گردش موجودي');assert.equal(await page.locator('.frd-card:visible').count(),1);
 await page.locator('#frd-search').fill('ناموجود');await page.locator('#frd-empty:visible').waitFor();await page.locator('#frd-reset').click();
 await page.locator('[data-save=receipts]').click();await page.locator('#frd-saved').click();assert.equal(await page.locator('.frd-card:visible').count(),1);
 await page.locator('[data-frd-view=list]').click();await page.reload();await page.locator('#finance-report-directory[data-view=list]').waitFor();
 assert.equal(await page.locator('[data-save=receipts]').getAttribute('aria-pressed'),'true');
 await page.locator('#frd-saved').click();await page.locator('[data-save=receipts]').click();await page.locator('#frd-empty:visible').waitFor();await page.locator('#frd-reset').click();
 await page.locator('[data-frd-view=grid]').click();await page.locator('[data-intro=receipts]').click();await page.locator('#frd-dialog[open]').waitFor();assert.match(await page.locator('#frd-dialog-body').innerText(),/شماتیک/);await page.keyboard.press('Escape');
 assert.equal(await page.locator('[data-intro=receipts]').evaluate(e=>e===document.activeElement),true);
 await page.locator('#frd-help-open').click();assert.match(await page.locator('#frd-dialog-body').innerText(),/جمع‌آوری/);await page.locator('#frd-dialog-close').click();
 for(const width of [1280,768,390]){await page.setViewportSize({width,height:1000});assert.equal(await page.evaluate(()=>document.documentElement.scrollWidth>innerWidth),false,`overflow at ${width}`);await page.screenshot({path:`tmp/finance-directory-${width}.png`,fullPage:true});}
 await page.setViewportSize({width:1600,height:1000});await page.locator('#appThemeToggle').click();await page.screenshot({path:'tmp/finance-directory-dark.png',fullPage:true});
 assert.deepEqual(errors,[]);assert.deepEqual(writes,[]);console.log('Finance directory: real links, Persian search, favorites, storage persistence, empty state, list/grid, dialogs, keyboard, responsive and dark mode passed.');await browser.close();
})().catch(e=>{console.error(e);process.exit(1)});
