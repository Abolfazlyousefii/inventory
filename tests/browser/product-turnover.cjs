// Generate the HTML in an isolated database with ProductTurnoverFixtureTest first.
const {chromium}=require(process.env.PLAYWRIGHT_MODULE||'playwright');
const fs=require('node:fs'),path=require('node:path'),assert=require('node:assert/strict');
(async()=>{
 const browser=await chromium.launch({channel:'chrome',headless:true});
 try{
  const page=await browser.newPage({viewport:{width:1500,height:940}});
  const errors=[];
  page.on('pageerror',e=>errors.push(String(e)));
  page.setDefaultTimeout(4500);
  await page.route('**/*',async r=>{
   const url=new URL(r.request().url()),q=url.searchParams;
   if(url.pathname==='/finance/reports/top-products'){
    const fixture=q.get('scope')==='all'?'all':q.get('metric')==='velocity'?'speed':'active';
    return r.fulfill({contentType:'text/html',body:fs.readFileSync('tmp/turnover-'+fixture+'.html','utf8')});
   }
   if(url.pathname==='/finance/reports/top-products/detail'){
    return r.fulfill({json:{summary:{quantity:100,revenue:57000000,invoices:27,buyers:25},rows:[],trend:[],invoices:[]}});
   }
   const file=path.resolve('public','.'+decodeURIComponent(url.pathname));
   if(file.startsWith(path.resolve('public')+path.sep)&&fs.existsSync(file)&&fs.statSync(file).isFile())return r.fulfill({path:file});
   return r.fulfill({status:204});
  });
  await page.goto('http://localhost:8081/finance/reports/top-products');
  await page.locator('.tp-rline').first().waitFor();
  await page.evaluate(()=>document.fonts.ready);
  for(const width of [1500,390]){
   await page.setViewportSize({width,height:940});
   await page.waitForFunction(()=>document.querySelector('.tp-rline').clientWidth>=document.querySelector('#tp-bars').clientWidth-2);
   await page.evaluate(async()=>{await Promise.allSettled(document.getAnimations().filter(a=>a instanceof CSSTransition).map(a=>a.finished));});
   await page.screenshot({path:'tmp/turnover-'+width+'.png'});
   const over=await page.locator('.tp-turnover').evaluate(root=>[root,...root.querySelectorAll('.tp-rline,.tp-period,.tp-list,.tp-chart-tools')].find(x=>x.scrollWidth>x.clientWidth+2)?.className);
   assert.equal(over,undefined,'Overflow at '+width+': '+over);
  }
  assert.equal(await page.locator('.tp-rline').count(),20);
  await page.locator('#tp-load-more').click();
  assert.equal(await page.locator('.tp-rline').count(),25);
  await page.locator('#tp-chart-search').fill('C-۰۲۳');
  assert.equal(await page.locator('.tp-rline').count(),1);
  await page.locator('.tp-rline').first().click();
  await page.locator('#tp-detail-body .tp-facts').waitFor();
  await page.locator('#tp-close').click();
  await page.locator('select[name=scope]').selectOption('all');
  await page.locator('.tp-period button').click();
  await page.locator('.tp-row-meta').filter({hasText:'غیرفعال'}).first().waitFor();
  assert.match(await page.locator('#tp-print').getAttribute('href'),/scope=all/);
  await page.goto('http://localhost:8081/finance/reports/top-products');
  await page.locator('.tp-tabbar a').filter({hasText:'سرعت فروش'}).click();
  await page.locator('.tp-metric a').filter({hasText:'سریع‌گردش'}).waitFor();
  await page.locator('#tp-filter-open').click();
  await page.locator('#tp-filter-dialog[open]').waitFor();
  await page.keyboard.press('Escape');
  await page.locator('.tp-overview summary').click();
  await page.locator('.tp-trend-svg').waitFor();
  assert.deepEqual(errors,[]);
  console.log('Report passed at 1500 and 390px, filter, search, details, navigation, trend and print scope.');
 } finally {await browser.close();}
})().catch(err=>{console.error(err);process.exitCode=1;});
