// Offline regression: all requests are intercepted; no real leave is approved or rejected.
const fs=require('fs');
const {chromium}=require(process.env.PLAYWRIGHT_MODULE || 'playwright');
const root=require('path').resolve(__dirname,'../..');
const fixture=fs.readFileSync(root+'/resources/views/personnel/workflows/decision-actions.blade.php','utf8').replace(/@if\(isset\(\$notificationReadUrl\)\)[\s\S]*?@endif/,'').replace('@csrf','<input name="_token" value="fixture" type="hidden">').replace(/{{ \$decision\['url'\] }}/g,'https://fixture.test/decision').replace(/{{ \$decision\['version'\] }}/g,'1');
(async()=>{
 const browser=await chromium.launch({channel:'chrome',headless:true});
 const page=await browser.newPage();let calls=0,lastBody='',status=200; await page.route('https://fixture.test/',route=>route.fulfill({contentType:'text/html',body:'<html></html>'}));await page.goto('https://fixture.test/');
 await page.route('https://fixture.test/decision',async route=>{calls++;lastBody=route.request().postData();await route.fulfill({status,contentType:'application/json',body:JSON.stringify(status===200?{ok:true}:{message:'اطلاعات تغییر کرده است؛ فهرست را تازه کنید.'})});});
 async function reset(){await page.setContent('<html lang="fa" dir="rtl"><style>'+fs.readFileSync(root+'/public/css/personnel-leave-actions.css','utf8')+'</style><body>'+fixture+'</body></html>');await page.addScriptTag({content:fs.readFileSync(root+'/public/js/personnel-leave-actions.js','utf8')});}
 await reset();await page.getByRole('button',{name:'رد با توضیح'}).click();await page.getByRole('button',{name:'ثبت رد درخواست'}).click();if(calls!==0)throw Error('Blank rejection submitted');
 await page.locator('textarea').fill('امکان جایگزینی ندارم');await page.getByRole('button',{name:'ثبت رد درخواست'}).click();await page.getByText('رد درخواست با توضیح ثبت شد.').waitFor({timeout:3000});if(calls!==1||!lastBody.includes('reject')||!lastBody.includes('امکان جایگزینی ندارم'))throw Error('Reject body missing');
 await reset();await page.getByRole('button',{name:'✓ تأیید این مرحله'}).dblclick();await page.getByText('تأیید این مرحله ثبت شد.').waitFor();if(calls!==2)throw Error('Duplicate approval submitted');
 status=409;await reset();await page.getByRole('button',{name:'✓ تأیید این مرحله'}).click();await page.getByText('اطلاعات تغییر کرده است؛ فهرست را تازه کنید.').waitFor();if(!await page.getByRole('button',{name:'✓ تأیید این مرحله'}).isEnabled())throw Error('Failure not retryable');
 await browser.close();console.log('PASS: inline approve, rejection reason, duplicate click prevention, stale-version feedback');
})();
