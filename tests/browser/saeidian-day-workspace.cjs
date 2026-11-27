const fs=require('fs'),path=require('path'),assert=require('node:assert/strict');
const {chromium}=require(process.env.PLAYWRIGHT_MODULE||'playwright');const root=path.resolve(__dirname,'../..');
(async()=>{const browser=await chromium.launch({channel:'chrome',headless:true});try{
 const html=fs.readFileSync(root+'/tmp/saeidian-day-preview.html','utf8');
 const scripts=[...html.matchAll(/<script\b[^>]*>([\s\S]*?)<\/script>/g)].map(m=>m[1]);
 const script=scripts.find(s=>s.includes('selectedChequeDay'));assert(script,'Rendered workspace script missing');
 for(const width of [390,1366]){
  const page=await browser.newPage({viewport:{width,height:900}});const errors=[];page.on('pageerror',e=>errors.push(e.message));
  await page.route('**/*',route=>route.abort());
  const fragment=html.slice(html.indexOf('<div class="scq"'),html.indexOf('<script>',html.indexOf('<div class="scq"')));
  const css=[...html.matchAll(/<style[^>]*>([\s\S]*?)<\/style>/g)].map(m=>m[1]).join('\n');
  await page.setContent(`<html dir="rtl"><style>*{box-sizing:border-box}body{font:14px Arial;margin:12px}.btn{padding:9px;cursor:pointer;border:1px solid #cbd9e8;background:#eef5ff}.scq{width:100%}${css}${fs.readFileSync(root+'/public/lib/jalalidatepicker.min.css','utf8')}</style><body><input id="earlierDate" data-jdp>${fragment}</body></html>`);
  await page.addScriptTag({path:root+'/public/lib/jalalidatepicker.min.js'});
  await page.evaluate(()=>{jalaliDatepicker.startWatch();jalaliDatepicker.show(document.querySelector('#earlierDate'));jalaliDatepicker.hide();});
  await page.addScriptTag({content:script});await page.addScriptTag({path:root+'/public/js/saeidian-management.js'});
  const day=page.locator('[data-day-jalali="1405/09/05"]');await day.click();
  assert.equal(await page.locator('#dayDetails').evaluate(e=>e.open),true);
  assert.equal(await page.locator('[data-entry-day]:visible').count(),3);
  await page.locator('.scq-entry-issued [data-entry-action="edit"]').click();
  assert.equal(await page.locator('#entryManageDialog').evaluate(e=>e.open),true);
  assert.equal(await page.locator('#entryEditForm [name="amount"]').inputValue(),'200');
  assert.equal(await page.locator('#entryEditForm [name="expected_version"]').inputValue(),'1');
  await page.locator('#entryEditForm [data-cheque-date]').click();await page.mouse.click(3,3);
  assert.equal(await page.locator('#chequeDateDialog').evaluate(e=>e.open),false);
  assert.equal(await page.locator('#entryManageDialog').evaluate(e=>e.open),true);
  await page.locator('[data-close="entryManageDialog"]').click();await day.click();
  await page.locator('.scq-entry-deposit [data-entry-action="edit"]').click();
  assert.equal(await page.locator('#entryEditForm [name="amount"]').isEnabled(),false);
  await page.locator('[data-close="entryManageDialog"]').click();await day.click();
  await page.locator('.scq-entry-promise [data-entry-action="status"]').click();
  assert.equal(await page.locator('#entryStatusForm [name="status"]').locator('option').count(),2);
  await page.locator('#entryStatusForm [name="status"]').selectOption('cancelled');
  assert((await page.locator('#entryStatusSubmit').getAttribute('class')).includes('btn-danger'));
  await page.waitForTimeout(250);await page.screenshot({path:root+`/tmp/saeidian-management-${width}.png`});
  await page.locator('[data-close="entryManageDialog"]').click();await day.click();

  assert((await page.locator('#dayCoverage').textContent()).includes('کسری: ۱۸۰ ریال'));
  for(const id of ['issuedDialog','promiseDialog','depositDialog']){
   if(!await page.locator('#dayDetails').evaluate(e=>e.open))await day.click();
   await page.locator(`[data-day-create="${id}"]`).click();
   assert.equal(await page.locator('#dayDetails').evaluate(e=>e.open),false);
   assert.equal(await page.locator('#'+id).evaluate(e=>e.open),true);
   if(id==='depositDialog'){
    await page.locator('[name="selected_cheque"]').first().check();
    await page.locator('#depositNext').click();
    assert.equal(await page.locator('#depositConfirm [name="effective_date"]').inputValue(),'1405/09/10','The cheque due date must win over the clicked day');
    assert.equal(await page.locator('#depositConfirm [data-cheque-date]').count(),0);
   }else assert.equal(await page.locator('#'+id+' [name="effective_date"]').inputValue(),'1405/09/05');
   if(id==='issuedDialog'){
    const dateInput=page.locator('#issuedDialog [data-cheque-date]');
    await dateInput.click();
    await page.locator('#chequeDateTitle').click();
    assert.equal(await page.locator('#chequeDateDialog').evaluate(e=>e.open),true,'Clicking inside must keep the dialog open');
    assert(await page.locator('#chequeDateDialog jdp-container').isVisible(),'Calendar must not disappear inside its dialog');
    await page.mouse.click(3,3);
    assert.equal(await page.locator('#chequeDateDialog').evaluate(e=>e.open),false,'Backdrop must close the whole calendar dialog');
    assert.equal(await page.locator('#issuedDialog').evaluate(e=>e.open),true);
    await dateInput.click();await page.keyboard.press('Escape');
    assert.equal(await page.locator('#chequeDateDialog').evaluate(e=>e.open),false);
    await dateInput.click();await page.locator('[data-close="chequeDateDialog"]').click();
    assert.equal(await page.locator('#chequeDateDialog').evaluate(e=>e.open),false);
    await dateInput.click();
    assert.equal(await page.locator('#chequeDateDialog jdp-container').count(),1);
    await page.waitForTimeout(300);const box=await page.locator('#chequeDateDialog jdp-container').boundingBox();assert(box.x>=0&&box.x+box.width<=width+1,JSON.stringify({width,box,styles:await page.locator('#chequeDateDialog').evaluate(e=>({rect:e.getBoundingClientRect().toJSON(),css:e.style.cssText,computed:[getComputedStyle(e).position,getComputedStyle(e).left,getComputedStyle(e).right,getComputedStyle(e).margin]})),picker:await page.locator('jdp-container').evaluate(e=>({css:e.style.cssText,computed:[getComputedStyle(e).position,getComputedStyle(e).transform,getComputedStyle(e).marginLeft,getComputedStyle(e).marginRight]}))}));
    await page.locator('jdp-container .jdp-day:not(.not-in-month):not(.disabled-day)').filter({hasText:/^6$/}).first().click();
    assert.equal(await page.locator('#chequeDateDialog').evaluate(e=>e.open),false);
   }
   await page.locator('#'+id).evaluate(e=>e.close());
  }
  await page.locator('[data-day-jalali="1405/09/06"]').click();assert.equal(await page.locator('[data-entry-day]:visible').count(),0);assert(await page.locator('#emptyDay').isVisible());
  assert.equal(errors.length,0,errors.join('\n'));
  await page.waitForTimeout(300);await page.screenshot({path:root+`/tmp/saeidian-day-${width}.png`,fullPage:true});await page.close();
 }
 console.log('PASS: occupied and empty dates, all day actions, correct dates, isolated deficit, nested calendar at mobile/desktop widths');
}finally{await browser.close();}})().catch(e=>{console.error(e);process.exitCode=1});
