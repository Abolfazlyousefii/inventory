// Isolated browser regression: no live requests or product creation.
const fs=require('fs'),path=require('path'),assert=require('node:assert/strict');
const {chromium}=require(process.env.PLAYWRIGHT_MODULE||'playwright');
(async()=>{
 const browser=await chromium.launch(process.env.CHROME_PATH ? {executablePath:process.env.CHROME_PATH} : {channel:'chrome'});
 try{
  const page=await browser.newPage({timezoneId:'America/New_York'});const errors=[],dialogs=[];let writes=0;
  page.on('pageerror',e=>errors.push(e.message));page.on('dialog',async d=>{dialogs.push(d.message());await d.accept();});
  const rows=Array.from({length:300},(_,n)=>({id:n+1,product_id:77,name:'Large guard',variant:`Model ${n+1}`,code:`CASE-${n+1}`,sell_price:1000,stock:10}));
  const roots=[path.resolve('public'),process.env.VOUCHER_PUBLIC_FALLBACK].filter(Boolean);
  await page.route('**/*',async route=>{
   const req=route.request(),u=new URL(req.url());
   if(req.method()!=='GET'){writes++;return route.abort();}
   if(u.pathname==='/fixture')return route.fulfill({contentType:'text/html',body:fs.readFileSync(process.argv[2],'utf8')});
   if(u.pathname.endsWith('/bundle/components/search')){assert.equal(u.searchParams.get('complete_products'),'1');return route.fulfill({json:{results:rows}});}
   for(const root of roots){const file=path.resolve(root,'.'+decodeURIComponent(u.pathname));if(file.startsWith(root+path.sep)&&fs.existsSync(file)&&fs.statSync(file).isFile())return route.fulfill({path:file});}
   return route.fulfill({json:{}});
  });
  await page.goto('http://localhost/fixture');
  await page.check('input[name=product_type][value=bundle]');
  await page.click('[data-kit-go="1"]');
  await page.fill('#bundleCreateSearch','Large');
  const all=page.locator('.kit-product-head input[type=checkbox]');await all.waitFor();
  await all.check();
  const shown=page.locator('.kit-selected');
  assert.equal(await shown.count(),25);
  assert.deepEqual(dialogs,[],'Selecting 300 variants must not show the old limit alert');
  const price=page.locator('#bundleSellPrice');
  assert.equal(await price.inputValue(),'300000');
  await page.locator('.kit-product .kit-select input').nth(1).uncheck();
  assert.equal(await price.inputValue(),'299000');
  await all.check();
  assert.equal(await price.inputValue(),'300000');
  await page.selectOption('#bundleBulkScope','all');
  await page.click('[data-bundle-qty="2"]');
  assert.equal(await price.inputValue(),'600000');
  const checks=shown.locator('input[type=checkbox]');
  for(let n=0;n<4;n++)await checks.nth(n).check();
  await page.click('#bundleSelectedNext');
  await checks.first().check();
  await page.fill('#bundleSelectedSearch','CASE-299');
  assert.equal(await shown.count(),1);
  await page.click('[data-bundle-qty="1"]');
  assert.equal(await price.inputValue(),'595000');
  await page.click('#bundleBulkRemove');
  assert.equal(await price.inputValue(),'590000');
  await page.click('#bundleBulkUndo');
  assert.equal(await price.inputValue(),'595000');
  await page.fill('#bundleSelectedSearch','CASE-300');
  await shown.locator('[data-quantity]').fill('۳');
  await shown.locator('[data-step="1"]').click();
  assert.equal(await price.inputValue(),'597000');
  await page.selectOption('#bundleBulkScope','all');
  await page.fill('#bundleBulkQuantity','٢');
  await page.click('#bundleBulkApply');
  assert.equal(await price.inputValue(),'600000');
  await page.click('[data-kit-go="3"]');
  await page.fill('#bundleSharedQuantity','۶');
  assert.equal(await page.locator('#bundleShortage > div').count(),300);
  await page.fill('#bundleSharedQuantity','۵');
  assert.equal(await page.locator('#bundleShortage > div').count(),0);
  const channel=page.locator('[name=bundle_channel]');
  if(await channel.count()){
   assert.equal(await channel.inputValue(),'erp');
   assert.equal(await page.locator('[name=bundle_publish_mode]').isDisabled(),true);
   await channel.selectOption('both');
   await page.selectOption('[name=bundle_publish_mode]','scheduled');
   await page.fill('[name=bundle_publish_date]','۱۴۰۵/۰۹/۲۹');
   await page.fill('[name=bundle_publish_time]','۲۱:۰۰');
   const start=await channel.evaluate(el=>{
    const f=new FormData(el.form);
    return [f.get('bundle_publish_date'),f.get('bundle_publish_time')];
   });
   assert.deepEqual(start,['۱۴۰۵/۰۹/۲۹','۲۱:۰۰']);
  }
  const data=await page.evaluate(()=>{
   const f=new FormData(document.getElementById('productCreateForm'));
   return {entries:[...f.keys()],payload:JSON.parse(f.get('bundle_form_payload'))};
  });
  assert.equal(data.payload.components.length,300);assert.ok(data.payload.components.every(row=>row.quantity==='2'));
  assert.equal(new Set(data.payload.components.map(row=>row.variant_id)).size,300);
  assert(!data.entries.some(n=>n.startsWith('components[')));assert(data.entries.length<100,'Large forms must not depend on max_input_vars');
  // Allocation snapshots use the same transport, and preserve every concurrency-check value.
  const policy=await page.evaluate(()=>{
   const f=document.createElement('form');
   for(let id=1;id<=300;id++)for(const key of ['allocations','expected_allocations']){const input=document.createElement('input');input.name=`${key}[${id}]`;input.value=key==='allocations'?'3':'2';f.append(input);}
   window.BundleFormPayload.attach(f,['allocations','expected_allocations']);const data=new FormData(f);return {keys:[...data.keys()],payload:JSON.parse(data.get('bundle_form_payload'))};
  });
  assert.deepEqual(policy.keys,['bundle_form_payload']);assert.equal(Object.keys(policy.payload.expected_allocations).length,300);assert.equal(policy.payload.allocations['300'],'3');
  assert.deepEqual(errors,[]);assert.equal(writes,0);
  console.log(JSON.stringify({passed:true,selected:300,postedComponents:data.payload.components.length,formFields:data.entries.length,browserErrors:0,liveWrites:writes}));
 }finally{await browser.close();}
})().catch(e=>{console.error(e);process.exit(1)});

