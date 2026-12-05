const fs=require('fs'),assert=require('node:assert/strict');
const {chromium}=require(process.env.PLAYWRIGHT_MODULE || 'playwright');
(async()=>{const browser=await chromium.launch({channel:'chrome',headless:true});try{
 const html=fs.readFileSync('tmp/saeidian-day-preview.html','utf8');const css=[...html.matchAll(/<style[^>]*>([\s\S]*?)<\/style>/g)].map(m=>m[1]).join('\n');
 const a=html.indexOf('<div class="scq"');const fragment=html.slice(a,html.indexOf('<script>',a));
 for(const width of [390,1366]){
  const page=await browser.newPage({viewport:{width,height:1000}});await page.setContent(`<html dir="rtl"><style>*{box-sizing:border-box}body{margin:12px;font:14px Arial}${css}</style><body>${fragment}</body></html>`);
  const layout=await page.locator('#chequeCalendar').boundingBox(),cal=await page.locator('.scq-calendar-panel').boundingBox(),summary=await page.locator('.scq-summary').boundingBox();assert(Math.abs(layout.width-cal.width)<2);assert(summary.y>=cal.y+cal.height);
  assert(await page.locator('.scq-grid').evaluate(e=>e.scrollWidth>=840));
  const amounts=await page.locator('.scq-day .scq-pill,.scq-day .scq-coverage').allTextContents();assert(amounts.every(s=>/^[۰-۹,\s]+$/.test(s)),JSON.stringify(amounts));
  for(const [selector,label] of [['.scq-day-balance .scq-funded','ت'],['.scq-day-balance .scq-unfunded','ک']]){const rows=await page.locator(selector).allTextContents();assert(rows.length>0);assert(rows.every(s=>s.trim().startsWith(label+' ')));}
  assert(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth));await page.screenshot({path:`tmp/ariya-calendar-wide-${width}.png`,fullPage:true});await page.emulateMedia({media:'print'});assert(await page.locator('#chequeCalendar').isVisible());assert.equal(await page.locator('.scq-export').isVisible(),false);assert(await page.locator('.scq-summary').isVisible());await page.pdf({path:`tmp/ariya-calendar-print-${width}.pdf`,preferCSSPageSize:true,printBackground:true});await page.close();
 }
 const page=await browser.newPage();await page.setContent('<base href="http://localhost/"><style>'+fs.readFileSync('public/css/page-loading.css','utf8')+'</style><button>test</button>');
 await page.evaluate(()=>Object.defineProperty(document,'readyState',{configurable:true,get:()=> 'loading'}));
 await page.addScriptTag({path:'public/js/page-loading.js'});assert.equal(await page.locator('.app-page-loading').count(),0);await page.waitForTimeout(300);assert(await page.locator('.app-page-loading').isVisible());assert.equal(await page.locator('.app-page-loading').getAttribute('role'),'status');assert.equal(await page.locator('.app-page-loading__logo').getAttribute('src'),'http://localhost/logo.png');assert(await page.locator('.app-page-loading__brand .app-page-loading__ring').count());
 await page.emulateMedia({reducedMotion:'reduce'});assert.equal(await page.locator('.app-page-loading__ring').evaluate(e=>getComputedStyle(e).animationName),'none');
 await page.evaluate(()=>document.dispatchEvent(new Event('DOMContentLoaded')));assert.equal(await page.locator('.app-page-loading').count(),0);
 await page.addScriptTag({path:'public/js/page-loading.js'});await page.evaluate(()=>window.dispatchEvent(new Event('pageshow')));await page.waitForTimeout(300);assert.equal(await page.locator('.app-page-loading').count(),0);
 await page.addScriptTag({path:'public/js/page-loading.js'});await page.waitForTimeout(8300);assert.equal(await page.locator('.app-page-loading').count(),0);await page.close();console.log('PASS desktop/mobile calendar, numeric amounts, loader readiness, back navigation, reduced motion and timeout');
}finally{await browser.close()}})().catch(e=>{console.error(e);process.exit(1)});
