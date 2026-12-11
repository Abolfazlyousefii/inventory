const {chromium}=require(process.env.PLAYWRIGHT_MODULE||'playwright');
const fs=require('fs'),path=require('path'),assert=require('assert');
(async()=>{
 const browser=await chromium.launch({channel:'chrome',headless:true});const page=await browser.newPage({viewport:{width:1600,height:1000}});const errors=[],writes=[];let restricted=false;
 page.on('pageerror',e=>errors.push(String(e)));
 await page.route('**/*',async route=>{
  const u=new URL(route.request().url());if(route.request().method()!=='GET')writes.push(route.request().method());
  if(u.pathname==='/finance/operations')return route.fulfill({contentType:'text/html',body:fs.readFileSync(restricted?'tmp/finance-operations-restricted-fixture.html':'tmp/finance-operations-fixture.html','utf8')});
  const p=path.resolve('public','.'+decodeURIComponent(u.pathname));if(p.startsWith(path.resolve('public')+path.sep)&&fs.existsSync(p)&&fs.statSync(p).isFile())return route.fulfill({path:p});return route.fulfill({status:204,body:''});
 });
 await page.goto('http://localhost/finance/operations');await page.locator('#fop-grid').waitFor();
 assert.equal(await page.locator('[data-tool]').count(),2);
 const hrefs=await page.locator('.fop-card-footer a').evaluateAll(nodes=>nodes.map(n=>new URL(n.href).pathname));assert.deepEqual(hrefs,['/finance/saeidian-cheques','/finance/reports/payment-calculator']);
 await page.screenshot({path:'tmp/finance-operations-desktop.png',fullPage:true});
 await page.locator('[data-tool=calendar] [data-tool-intro]').click();await page.locator('#fop-dialog[open]').waitFor();assert.match(await page.locator('#fop-dialog-body').innerText(),/وصول/);await page.keyboard.press('Escape');
 assert.equal(await page.locator('[data-tool=calendar] [data-tool-intro]').evaluate(e=>e===document.activeElement),true);
 await page.locator('[data-tool=calculator] [data-tool-intro]').click();assert.match(await page.locator('#fop-dialog-body').innerText(),/به‌تنهایی/);await page.locator('#fop-dialog-close').click();
 await page.locator('#fop-help-open').click();assert.match(await page.locator('#fop-dialog-body').innerText(),/تقویم/);await page.keyboard.press('Escape');
 for(const width of [1280,768,390]){await page.setViewportSize({width,height:1000});assert.equal(await page.evaluate(()=>document.documentElement.scrollWidth>innerWidth),false,`overflow at ${width}`);await page.screenshot({path:`tmp/finance-operations-${width}.png`,fullPage:true});}
 await page.setViewportSize({width:1600,height:1000});await page.locator('#appThemeToggle').click();await page.screenshot({path:'tmp/finance-operations-dark.png',fullPage:true});
 restricted=true;await page.reload();await page.locator('[data-tool=calculator]').waitFor();assert.equal(await page.locator('[data-tool=calendar]').count(),0);await page.locator('#fop-help-open').click();assert.doesNotMatch(await page.locator('#fop-dialog-body').innerText(),/تقویم/);
 assert.deepEqual(errors,[]);assert.deepEqual(writes,[]);console.log('Finance operations: access-scoped cards, actual URLs, introductions, focus restore, keyboard, mobile/tablet and dark mode passed.');await browser.close();
})().catch(e=>{console.error(e);process.exit(1)});
