(()=>{'use strict';
const root=document.getElementById('sales-limits-app');if(!root)return;
const $=s=>root.querySelector(s),boot=JSON.parse($('#sales-limits-boot').textContent),base=boot.base.replace(/\/$/,''),nf=new Intl.NumberFormat('fa-IR',{maximumFractionDigits:2}),num=n=>nf.format(n),fa=s=>String(s??'').replace(/[0-9]/g,c=>'۰۱۲۳۴۵۶۷۸۹'[c]),esc=s=>String(s??'').replace(/[&<>"']/g,c=>({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
const norm=s=>String(s??'').replace(/[۰-۹]/g,c=>'۰۱۲۳۴۵۶۷۸۹'.indexOf(c)).replace(/[٠-٩]/g,c=>'٠١٢٣٤٥٦٧٨٩'.indexOf(c)).replace(/[٬,\s]/g,'').replace('٫','.').replace(/ي/g,'ی').replace(/ك/g,'ک');
const scopes={document:'هر پیش‌فاکتور',seller:'هر فروشنده',customer:'هر مشتری',company:'کل مجموعه'};
let wizardStep=1, mode='percent',snapshot=null,snapshotSettings=null,editing=null,requestKey=crypto.randomUUID(),previewController,previewTimer,toastTimer,shown=30,saved=[],rulePage=1,rulesSequence=0,saving=false;
async function api(path,method='GET',data,signal){const response=await fetch(base+path,{method,headers:{Accept:'application/json','Content-Type':'application/json','X-CSRF-TOKEN':boot.csrf,'X-Requested-With':'XMLHttpRequest'},body:data?JSON.stringify(data):undefined,signal});if(response.status>=500&&method==='PUT')throw new Error('ذخیرهٔ تغییرات تأیید نشد. پیش از تلاش دوباره، فهرست قوانین را تازه کنید و وضعیت قانون را بررسی کنید.');let result;try{result=await response.json();}catch{throw new Error('پاسخ سرور معتبر نیست؛ نشست و اتصال را بررسی کنید.');}if(!response.ok){const messages=[...new Set(Object.values(result.errors||{}).flat())],failure=new Error(response.status===419?'نشست شما پایان یافته است؛ صفحه را تازه‌سازی کنید.':messages.join(' ')||(response.status>=500?'دریافت اطلاعات انجام نشد؛ دوباره تلاش کنید.':result.message)||'عملیات انجام نشد.');failure.fields=result.errors||{};throw failure;}return result;}
function error(value){root.querySelectorAll('[aria-invalid=true]').forEach(el=>el.removeAttribute('aria-invalid'));const box=$('#form-error');box.hidden=!value;if(!value){box.replaceChildren();return;}const messages=[...new Set(Object.values(value.fields||{}).flat().filter(Boolean))];if(!messages.length)messages.push(value.message||String(value));box.innerHTML=messages.map(m=>`<p>${esc(fa(m))}</p>`).join('');const inputs={minimum:'minimum',percent:'percent',fixed:'fixed',date_from:'date-from',date_to:'date-to',period:'period',target_ids:'catalog-search',target_id:'catalog-search'};Object.keys(value.fields||{}).forEach(key=>{if(inputs[key])$('#'+inputs[key]).setAttribute('aria-invalid','true');});}
function showConflicts(r,s){error('');if(!r.conflicts)return;const minimum=Number(s.minimum),shared=s.allocation==='shared',rows=shared?[]:r.rows.filter(i=>i.stock>0&&minimum>i.limit),box=$('#form-error');box.hidden=false;$('#minimum').setAttribute('aria-invalid','true');let count=5;
 const render=()=>{const description=shared?`حداقل سفارش ${num(minimum)} عدد است، ولی سقف مشترک کل محدوده فقط ${num(r.limit)} عدد است.`:`حداقل سفارش ${num(minimum)} عدد است، اما سقف مجاز ${num(r.conflicts)} تنوع از این مقدار کمتر است.`;
 const detail=shared?`<p>موجودی محدوده: ${num(r.stock)} عدد · سقف مشترک: ${num(r.limit)} عدد</p>`:rows.slice(0,count).map(i=>{let hint;if(minimum>i.stock)hint='برای این حداقل سفارش، موجودی کافی نیست؛ حداقل را کاهش دهید یا موجودی تأمین شود.';else if(s.mode==='percent')hint=`برای سفارش حداقل ${num(minimum)} عدد، درصد این موجودی باید حداقل ${num(Math.ceil(minimum*10000/i.stock)/100)}٪ باشد.`;else if(s.mode==='count')hint=`حداکثر تعداد را حداقل ${num(minimum)} عدد قرار دهید، یا حداقل سفارش را کاهش دهید.`;else hint='درصد موجودی و حداکثر تعداد را بررسی کنید؛ هر دو باید حداقل سفارش را پوشش دهند.';return `<article class="conflict-item"><strong>${esc(fa(i.product+(i.variant_id?' · '+i.variant:'')))}</strong><p>موجودی: ${num(i.stock)} عدد · سقف مجاز: ${num(i.limit)} عدد · حداقل سفارش: ${num(minimum)} عدد</p><p>${esc(hint)}</p></article>`;}).join('');
 box.innerHTML=`<strong class="error-title">حداقل سفارش با سقف فروش سازگار نیست</strong><p>${description}</p>${detail}${!shared&&rows.length>count?`<button type="button" class="error-link" id="conflict-more">موارد بیشتر · ${num(Math.min(count,rows.length))} از ${num(rows.length)}</button>`:''}<p class="error-explanation">${s.mode==='count'?'موجودی آزاد هم هنگام ثبت سفارش بررسی می‌شود.':s.mode==='hybrid'?'کمترین سقف درصدی و تعداد ثابت ملاک است؛ سقف درصدی رو به پایین گرد می‌شود.':`با ${num(Number(s.percent))}٪ موجودی، سقف فروش به عدد صحیح پایین‌تر گرد می‌شود.`}</p><div class="error-actions"><button type="button" class="button" data-fix="minimum">اصلاح حداقل سفارش</button><button type="button" class="button" data-fix="${s.mode==='count'?'fixed':'percent'}">اصلاح سقف فروش</button></div>`;
 $('#conflict-more')?.addEventListener('click',()=>{count+=20;render();});box.querySelectorAll('[data-fix]').forEach(b=>b.onclick=()=>{$('#'+b.dataset.fix).focus();$('#'+b.dataset.fix).select();});};render();}

function toast(text){$('#toast').textContent=text;$('#toast').hidden=false;clearTimeout(toastTimer);toastTimer=setTimeout(()=>$('#toast').hidden=true,4000);}
const picker=window.SalesLimitPicker({root:$('#scope-picker'),api,categories:boot.categories,kind:'catalog',onChange:changed});
function changed(rows){
  $('#target').value=rows[0]?.id||'';
  explainStep();
  schedule();
}
function allVariants(){return $('#level').value==='all_variants';}
function weekly(){return allVariants() && $('#period').value==='week';}
function separateDraft(){return editing && editing.weekly!==weekly();}
function explainStep(){
  const help=$('#wizard-help');
  if(!allVariants()){
    help.textContent=wizardStep===1?'از هر سطح می‌توانید چند مورد انتخاب کنید. جستجوی مجدد انتخاب‌ها را حفظ می‌کند.':'محدودهٔ زمانی و سقف مجاز فروش را مشخص کنید.';
  }else if(wizardStep===1){
    help.textContent='در مرحلهٔ بعد می‌توانید قانون هفتگی یا سقف دلخواه برای تنوع‌های فعلی را تنظیم کنید.';
  }else if(weekly()){
    help.textContent='برای سقف دلخواه، دورهٔ روزانه یا کل بازه را انتخاب کنید. تأیید مدیر فقط برای قانون هفتگی ۳۰٪ است.';
  }else{
    help.textContent='این قانون شامل تنوع‌های فعلی است. تنوع‌های جدید خودکار اضافه نمی‌شوند و امکان درخواست استثنا وجود ندارد.';
  }
}
function settings(){
  const scope=$('#scope').value;
  const cap={allocation:$('#allocation').value,mode,percent:mode==='count'?null:norm($('#percent').value),
    minimum:norm($('#minimum').value),scope,period:scope==='document'?'day':$('#period').value};
  if(weekly())return {level:'all_variants',...cap,start_mode:$('#weekly-start').value,
    override_enabled:$('#weekly-override-enabled').checked,
    override_approver_user_id:$('#weekly-override-enabled').checked?Number($('#weekly-approver').value||0):null};
  return {level:allVariants()?'variant':$('#level').value,target_ids:picker.selected().map(v=>Number(v.id)),
    ...cap,fixed:mode==='percent'?null:norm($('#fixed').value),
    date_from:$('#date-from').value||null,date_to:$('#date-to').value||null};
}
function same(s){return snapshotSettings===JSON.stringify(s);}
const calendar=new Intl.DateTimeFormat('fa-IR-u-ca-persian',{year:'numeric',month:'2-digit',day:'2-digit',timeZone:'Asia/Tehran'});
function toJalali(iso){return iso?calendar.format(new Date(iso+'T12:00:00Z')):'';}
const dayMs=86400000;
function readDate(input){
  const match=norm(input).match(/^(\d{4})[/-](\d{1,2})[/-](\d{1,2})$/);
  if(!match)return null;
  const [,y,m,d]=match.map(Number);
  // Locate the Jalali day through Intl. Avoid guessing the leap-year rule in the browser.
  let left=Date.UTC(y+621,2,18),right=Date.UTC(y+622,2,24);
  const target=y*10000+m*100+d;
  while(left<=right){
    const t=left+Math.floor((right-left)/(2*dayMs))*dayMs;
    const value=Number(norm(calendar.format(t)).replace(/\D/g,''));
    if(value===target)return t;
    if(value<target)left=t+dayMs;else right=t-dayMs;
  }
  return null;
}
const weeklyStockLabel='موجودی '+num(boot.weeklyThreshold)+' عدد و بیشتر';
const lowStockHelp='اگر پیش از این سفارش، موجودی قابل فروش یک تنوع ۱ تا '+num(boot.weeklyThreshold-1)+' عدد باشد، فروش کل آن از سهمیه هفتگی معاف است. سایر قوانین فروش همچنان اعمال می‌شوند.';
const weeklyApprovalHelp='تا ۳۰٪ با فروشنده است. بیش از ۳۰٪ تا ۵۰٪ با تأیید مدیر فروش است. بیش از ۵۰٪ تا حد موجودی قابل فروش، به ارجاع مدیر فروش و تأیید نهایی مدیر داخلی نیاز دارد.';
function weeklyExempt(s,row){return s.period==='week'&&row.low_stock_exempt===true;}
const weeklyHint='برای این تنظیمات، دورهٔ «روزانه» یا «کل بازهٔ انتخابی» را انتخاب کنید. قانون هفتگی برای هر مشتری و هر تنوع با سقف ۳۰٪ و حداقل صفر است.';
function weeklyCompatible(){
  return $('#scope').value==='customer'&&$('#allocation').value==='each'&&mode==='percent'&&
    /^0*30(?:\.0{1,2})?$/.test(norm($('#percent').value))&&/^0+$/.test(norm($('#minimum').value));
}
function explainPeriod(){
  if(weekly()){
    $('#period-group').hidden=false;
    $('#date-from').required=$('#date-to').required=false;
    $('#period-help').textContent=weeklyCompatible()?'هر مشتری، مستقل برای هر تنوع، از شنبه تا جمعه به وقت تهران.':weeklyHint;
    $('#period-summary').textContent='موجودی مبنا پس از ثبت مثبت در هفته ثابت می‌ماند.';
    return;
  }
  const scope=$('#scope').value, doc=scope==='document', range=!doc&&$('#period').value==='range';
  const start=$('#date-from'), end=$('#date-to'), a=readDate(start.value), b=readDate(end.value);
  const days=a!==null&&b!==null?(b-a)/dayMs+1:null;
  $('#period-group').hidden=doc;
  start.required=end.required=range;
  start.placeholder=range?'تاریخ شروع':'بدون محدودیت شروع';
  end.placeholder=range?'تاریخ پایان':'بدون محدودیت پایان';
  const who={seller:'فروش هر فروشنده',customer:'خرید هر مشتری از همهٔ فروشندگان',company:'فروش تمام مجموعه'}[scope];
  $('#period-help').textContent=doc?'سقف در هر پیش‌فاکتور جداست. تاریخ‌ها اختیاری‌اند.':
    who+(range?' در کل بازه جمع می‌شود. سهمیه هر روز از نو شروع نمی‌شود.':' در هر روز جدا محاسبه می‌شود. تاریخ‌ها اختیاری‌اند.');
  $('#period-summary').textContent=days>0?num(days)+' روز با احتساب روز شروع و پایان'+(range?' · یک سهمیه برای کل دوره':''):
    days!==null?'تاریخ پایان نباید پیش از شروع باشد.':range?'هر دو تاریخ را انتخاب کنید. اگر شروع خالی باشد، دکمه‌های بالا از امروز حساب می‌کنند.':'';
  root.querySelectorAll('[data-days]').forEach(b=>b.setAttribute('aria-pressed',String(Number(b.dataset.days)===days)));
}
root.querySelectorAll('[data-days]').forEach(b=>b.onclick=()=>{
  const start=$('#date-from'),end=$('#date-to'),a=readDate(start.value||toJalali(boot.today));
  if(a===null){error('تاریخ شروع معتبر نیست.');start.focus();return;}
  start.value=calendar.format(a);
  end.value=calendar.format(a+(Number(b.dataset.days)-1)*dayMs);
  schedule();
});
$('#clear-dates').onclick=()=>{$('#date-from').value=$('#date-to').value='';schedule();};
// The weekly defaults belong to the initial selection, never to an input event.
function weeklyDefaults(){
  $('#scope').value='customer';$('#period').value='week';$('#allocation').value='each';
  mode='percent';$('#percent').value='۳۰';$('#minimum').value='۰';
  $('#date-from').value=$('#date-to').value='';
}
function configure(){
  const single=$('#level').value==='variant'&&picker.selected().length===1;
  $('#scope-picker').hidden=allVariants();
  $('#period').querySelector('[value=week]').hidden=!allVariants();
  if($('#period').value==='week'&&(!allVariants()||$('#scope').value==='document'))$('#period').value='day';
  const isWeekly=weekly(), allowExceptions=isWeekly&&$('#weekly-override-enabled').checked;
  $('#weekly-settings').hidden=!isWeekly;
  $('.validity').hidden=isWeekly;$('.sl-durations').hidden=isWeekly;
  $('#allocation').disabled=single;
  $('#weekly-approver').disabled=!allowExceptions;
  $('#weekly-approver').required=allowExceptions;
  $('#weekly-approver-field').hidden=!allowExceptions;
  if(isWeekly)$('#weekly-override-help').textContent=allowExceptions
    ?'برای '+weeklyStockLabel+'، سهمیه عادی ۳۰٪ است. '+weeklyApprovalHelp
    :'درخواست استثنا غیرفعال است. سقف عادی ۳۰٪ برای '+weeklyStockLabel+' برقرار است.';
  if(single)$('#allocation').value='each';
  $('#basis-explanation').textContent=isWeekly?'درصدها بر اساس موجودی ثبت‌شده در ابتدای هفته محاسبه می‌شوند. برای بررسی معافیت، رزرو معتبر همین سفارش را به موجودی آزاد اضافه می‌کنیم.':'برای سقف درصدی، موجودی آزاد انبار مرکزی هنگام ارسال پیش‌فاکتور ملاک است. مثلاً اگر موجودی ۲٬۰۰۰ عدد، سهمیه ۱۰٪ و مصرف قبلی ۶۰ عدد باشد، ۱۴۰ عدد دیگر مجاز است. بسته‌های خودکار مشمول نیستند.';
  $('#percent-field').hidden=mode==='count';
  $('#count-field').hidden=mode==='percent';
  root.querySelectorAll('[data-mode]').forEach(b=>b.setAttribute('aria-pressed',String(b.dataset.mode===mode)));
  $('#allocation-help').textContent=single?'برای تعیین سقف مشترک، در مرحلهٔ قبل چند تنوع انتخاب کنید.':
    $('#allocation').value==='each'?'هر تنوع سهمیهٔ مستقل دارد.':'تمام اقلام انتخابی از یک سهمیهٔ مشترک استفاده می‌کنند.';
  $('#cap-help').textContent=isWeekly&&!weeklyCompatible()?weeklyHint:isWeekly?lowStockHelp:mode==='hybrid'?'هر بار، عدد کوچک‌تر بین درصد موجودی آزاد و تعداد ثابت ملاک است.':mode==='count'?'تعداد ثابت است. موجودی آزاد انبار هم هنگام ارسال بررسی می‌شود.':'درصد ثابت می‌ماند. سقف با موجودی آزادِ لحظهٔ ارسال محاسبه و به پایین گرد می‌شود.';
  $('#spent-field').hidden=$('#scope').value==='document';
  explainPeriod();
  if(wizardStep===2)explainStep();
}
function clearPreview(message){snapshot=null;snapshotSettings=null;$('#save-rule').disabled=true;$('#test-order').disabled=true;$('#rule-sentence').textContent=message;['#stock-total','#limit-total','#remaining-total'].forEach(s=>$(s).textContent='—');$('#preview-items').innerHTML='';$('#affected-count').textContent='';$('#preview-more').hidden=true;$('#test-result').textContent=message;}
function schedule(){error('');clearTimeout(previewTimer);previewController?.abort();snapshotSettings=null;$('#save-rule').disabled=true;$('#test-order').disabled=true;configure();}
// Resolve an ordinary all-catalogue selection once per preview. Save exactly those IDs.
async function refresh(){
  clearTimeout(previewTimer);previewController?.abort();
  const controller=previewController=new AbortController();
  snapshotSettings=null;
  configure();
  if(!allVariants()&&!picker.selected().length){clearPreview('محدوده قانون را انتخاب کنید.');return;}
  $('#loading-status').hidden=false;$('#loading-status').textContent='در حال محاسبه با موجودی واقعی…';
  $('#preview-items').setAttribute('aria-busy','true');$('#save-rule').disabled=true;$('#test-order').disabled=true;
  try{
    if(allVariants()&&!weekly()){
      const list=await api('/lookup?level=variant&all=1','GET',undefined,controller.signal);
      if(controller.signal.aborted)return;
      if(!Array.isArray(list?.data)||list.has_more!==false||list.total>10000||list.data.length!==list.total||
          list.data.some(v=>!Number.isSafeInteger(v?.id)||v.id<1)||new Set(list.data.map(v=>v.id)).size!==list.total)
        throw new Error('فهرست کامل تنوع‌ها دریافت نشد. دوباره تلاش کنید.');
      if(!list.total)throw new Error('تنوع قابل فروشی در انبار مرکزی وجود ندارد.');
      if(list.total===1&&$('#allocation').value==='shared')throw new Error('فقط یک تنوع قابل فروش است. «سقف جدا برای هر تنوع» را انتخاب کنید.');
      picker.setLevel('variant',list.data);
    }
    const s=settings();
    const result=await api('/preview','POST',s,controller.signal);
    if(controller.signal.aborted)return;
    snapshot=result;snapshotSettings=JSON.stringify(s);shown=30;showConflicts(result,s);paint();
  }catch(e){if(!controller.signal.aborted){error(e);clearPreview('برای ادامه، مقدارهای قانون و اتصال را بررسی کنید.');}}
  finally{if(controller===previewController){$('#loading-status').hidden=true;$('#preview-items').removeAttribute('aria-busy');}}
}
function capText(s){if(s.period==='week')return '۳۰٪ مبنای هفتگی برای '+weeklyStockLabel;return s.mode==='count'?num(Number(s.fixed))+' عدد':s.mode==='hybrid'?num(Number(s.percent))+'٪ موجودی، حداکثر '+num(Number(s.fixed))+' عدد':num(Number(s.percent))+'٪ موجودی';}
function sentence(s,name){
  const who=scopes[s.scope]+(s.scope==='document'?'':s.period==='range'?' در کل بازه':s.period==='week'?' در هر هفته':' در هر روز');
  const dates=[s.date_from&&'از '+fa(s.date_from),s.date_to&&'تا '+fa(s.date_to)].filter(Boolean).join(' ');
  return [name,who,capText(s),s.allocation==='each'?'جدا برای هر تنوع':'سقف مشترک اقلام',dates].filter(Boolean).join(' · ');
}
function weeklyApproverText(s){
  if(!s.override_enabled)return 'درخواست استثنا غیرفعال است.';
  const id=Number(s.override_approver_user_id??s.approver_user_id);
  if(!Number.isSafeInteger(id)||id<1)return 'مدیر تأییدکننده انتخاب نشده است.';
  const option=Array.from($('#weekly-approver').options).find(o=>o.value===String(id));
  if(!option)return 'حساب شماره '+fa(id)+' در فهرست مدیران مجاز نیست. دسترسی و شماره همراه مدیر را بررسی کنید.';
  return option.textContent.trim()+' (شناسه '+fa(id)+')';
}
function paint(){if(!snapshot)return;const s=settings(),r=snapshot;$('#rule-sentence').textContent=sentence(s,r.target_name);$('#affected-count').textContent=num(r.count)+' قلم'+(s.period==='week'?' · '+num(r.zero_count||0)+' بدون موجودی':'');$('#stock-total').textContent=num(r.stock);$('#limit-total').textContent=num(r.limit);$('#remaining-total').textContent=num(r.remaining);$('#limit-caption').textContent=s.allocation==='shared'?'سقف مشترک محدوده':'مجموع سقف‌های مستقل';$('#usage-caption').textContent='ظرفیت پیش‌نمایش؛ بدون مصرف';$('#basis-date').textContent=r.warehouse+' · '+fa(r.captured_label)+' · این اعداد پیش‌نمایش‌اند. برای اجرا، قانون را پس از ذخیره فعال کنید.';$('#preview-note').textContent=s.allocation==='shared'?'سقف مشترک است؛ سقف‌های ردیف‌ها را با هم جمع نکنید. این تعداد ظرفیت قابل درخواست از یک سهمیه مشترک است.':'سقف هر تنوع مستقل است؛ سهمیه یک تنوع به تنوع دیگر منتقل نمی‌شود. ';
 if(s.period==='week')$('#preview-note').textContent=lowStockHelp+' سقف عادی سایر تنوع‌ها ۳۰٪ مبنای هفتگی است. '+
   (s.override_enabled?weeklyApprovalHelp+' مدیر فروش منتخب «'+weeklyApproverText(s)+'»':weeklyApproverText(s))+
   ' · '+(s.start_mode==='now'?'شروع هنگام فعال‌سازی':'شروع شنبه هفته بعد')+'.';
 if(allVariants()&&!weekly())$('#preview-note').textContent+=' فقط تنوع‌های این پیش‌نمایش مشمول‌اند. این قانون مستقل است و استثنای هفتگی ندارد.';
 $('#save-rule').textContent=separateDraft()?'ذخیره به‌عنوان قانون جدید':'ذخیرهٔ پیش‌نویس';
 if(separateDraft())$('#preview-note').textContent+=' قانون قبلی تغییر نمی‌کند. این تنظیمات در یک پیش‌نویس جدید ذخیره می‌شوند.';
 const q=norm($('#preview-search').value).toLowerCase(),matches=r.rows.filter(i=>norm(i.product+' '+i.variant+' '+i.code).toLowerCase().includes(q));
 $('#preview-items').innerHTML=matches.slice(0,shown).map(i=>{
   const exempt=weeklyExempt(s,i),capacityLabel=exempt?'موجودی قابل فروش':s.period==='week'?'سقف تأیید مدیر فروش (۵۰٪)':'ظرفیت';
   let text='ظرفیت پیش‌نمایش',tone='';if(!i.stock){text='بدون موجودی';tone='warn';}else if(exempt){text='معاف از سهمیه هفتگی';}else if(Number(s.minimum)>i.limit){text='حداقل بیشتر از سقف';tone='error';}else if(!i.limit){text='سقف گرد‌شده: صفر';tone='warn';}return `<article class="preview-row"><div class="row-top"><div><strong>${esc(fa(i.variant))}</strong><small>${esc(fa(i.product))} · ${esc(fa(i.code))}</small></div><div class="row-numbers"><span aria-label="موجودی مبنا">${num(i.stock)}</span><b class="limit" aria-label="سقف">${num(i.limit)}</b><b class="remaining" aria-label="${capacityLabel}" title="${capacityLabel}">${num(s.period==='week'?i.absolute_limit:i.remaining)}</b></div></div><div class="row-meter"><div class="meter"><i style="width:${i.stock?i.limit/i.stock*100:0}%"></i></div><span class="row-status ${tone}">${text}</span></div></article>`;}).join('')||'<p class="empty">قلمی در این محدوده پیدا نشد.</p>';
 $('#preview-more').hidden=shown>=matches.length;$('#preview-more').textContent='نمایش بیشتر · '+num(Math.min(shown,matches.length))+' از '+num(matches.length);
 if($('#test-item').snapshot!==r){$('#test-item').snapshot=r;const previous=$('#test-item').value;$('#test-item').innerHTML=r.rows.map(i=>`<option value="${esc(i.key)}">${esc(fa(i.product+' · '+i.variant))}</option>`).join('');if(r.rows.some(i=>i.key===previous))$('#test-item').value=previous;}
 $('#save-rule').disabled=saving||!!r.conflicts||!r.count||!same(s);$('#test-order').disabled=!r.count||!same(s);$('#test-result').className='test-result';$('#test-result').textContent='مصرف قبلی را به‌صورت فرضی وارد کنید. این بررسی اثری روی سفارش‌ها ندارد.';}
function showTab(tab){picker.close();root.querySelectorAll('[data-tab]').forEach(b=>b.setAttribute('aria-pressed',String(b.dataset.tab===tab)));root.querySelectorAll('[data-panel]').forEach(p=>p.hidden=p.id!==tab);if(tab==='rules')rules();}
function weeklyRule(r){return !r.archived&&r.settings.level==='all_variants'&&r.settings.period==='week';}
async function rules(append=false){const sequence=++rulesSequence;$('#rules-more').disabled=true;if(!append){rulePage=1;saved=[];$('#saved-rules').textContent='در حال دریافت قوانین…';}try{const result=await api('/rules?'+new URLSearchParams({archive:$('#show-archive').checked?'1':'0',page:String(rulePage)}));if(sequence!==rulesSequence)return;saved=append?[...saved,...result.data]:result.data;$('#rules-count').textContent=num(result.total);$('#rules-more').hidden=!result.has_more;
 $('#saved-rules').innerHTML=saved.map(r=>{
   const s={...r.settings,percent:r.settings.percent_bps/100,date_from:toJalali(r.settings.date_from),date_to:toJalali(r.settings.date_to)};
   const ended=r.settings.date_to&&r.settings.date_to<boot.today;
   const recover=weeklyRule(r)&&r.weekly_recovery_week;
   const state=r.archived?'بایگانی':recover&&r.enabled?'نیاز به بازیابی مبنا':r.enforced?'فعال':r.enabled?(ended?'پایان‌یافته':'زمان‌بندی شده'):'غیرفعال';
   const canSwitch=!r.archived&&(r.enabled||(!recover&&r.settings.period&&!ended));
   const button=(action,label,cls='')=>'<button type="button" class="button '+cls+'" data-'+action+'="'+esc(r.id)+'">'+label+'</button>';
   const actions=[
     recover?button('recover',r.enabled?'بازیابی مبنای این هفته':'بازیابی و فعال‌سازی','primary'):'',
     weeklyRule(r)&&r.enabled?button('exceptions',s.override_enabled?'توقف درخواست‌های استثنا':'فعال‌سازی درخواست‌های استثنا'):'',
     canSwitch?button('activate',r.enabled?'توقف قانون':'فعال‌سازی',r.enabled?'delete':'primary'):'',
     !r.archived&&!r.enabled?button('edit','ویرایش'):'',
     button('inspect','جزئیات'),button('history','سوابق'),
     !r.enabled?button('archive',r.archived?'بازگردانی':'بایگانی','delete'):''
   ].join('');
   const hint=!r.archived&&!r.enabled&&(!r.settings.period||ended)?'<p>برای فعال‌سازی، بازه و محدوده را بازبینی و دوباره ذخیره کنید.</p>':'';
   return '<article class="saved-card"><div><h3>'+esc(fa(r.target_name))+'</h3><span class="soft-badge '+(r.enforced&&!recover?'sl-on':'')+'">'+state+'</span>'+
     '<p>'+esc(sentence(s,''))+'</p><p>'+num(r.summary.count)+' قلم · حداقل '+num(s.minimum)+' عدد · ذخیره در '+esc(fa(r.basis))+' · نسخهٔ '+num(r.version)+'</p>'+hint+
     '</div><div class="saved-actions">'+actions+'</div></article>';
 }).join('')||'<p class="empty">قانونی در این فهرست ثبت نشده است.</p>';
 root.querySelectorAll('[data-edit]').forEach(b=>b.onclick=()=>loadRule(b.dataset.edit));
 root.querySelectorAll('[data-history]').forEach(b=>b.onclick=()=>history(b.dataset.history));
 root.querySelectorAll('[data-archive]').forEach(b=>b.onclick=()=>archive(b.dataset.archive));
 root.querySelectorAll('[data-activate]').forEach(b=>b.onclick=()=>inspectRule(b.dataset.activate,true));
 root.querySelectorAll('[data-exceptions]').forEach(b=>b.onclick=()=>manageWeekly(b.dataset.exceptions,'exceptions'));
 root.querySelectorAll('[data-recover]').forEach(b=>b.onclick=()=>manageWeekly(b.dataset.recover,'recover'));
 root.querySelectorAll('[data-inspect]').forEach(b=>b.onclick=()=>inspectRule(b.dataset.inspect,false));
 }catch(e){if(sequence===rulesSequence)$('#saved-rules').textContent=e.message;}finally{if(sequence===rulesSequence)$('#rules-more').disabled=false;}}
const dialog=$('#rule-history');
let detailSequence=0;
function formatPeriodDate(value,seconds=false){if(!value)return '—';const match=String(value).match(/^(\d{4}-\d{2}-\d{2})[ T](\d{2}:\d{2})(:\d{2})?/);return match?toJalali(match[1])+' '+fa(match[2]+(seconds?match[3]||'':'')):fa(value);}
function startDialog(text){
  $('#dialog-title').textContent=text;
  $('.sl-confirm').hidden=true;
  $('#history-content').textContent='در حال دریافت اطلاعات…';
  dialog.showModal();
  return ++detailSequence;
}
async function manageWeekly(id,kind){
  const listed=saved.find(r=>String(r.id)===id);
  if(!listed||!weeklyRule(listed))return;
  const seq=startDialog('مدیریت سهمیه هفتگی'),box=$('#history-content'),confirm=$('#confirm-rule');
  const current=()=>seq===detailSequence&&dialog.open;
  try{
    const r=await api('/rules/'+id);
    if(!current())return;
    const recovery=kind==='recover',s=r.settings;
    if(!weeklyRule(r)||r.id!==listed.id||r.version!==listed.version||r.enabled!==listed.enabled||
       (recovery?(!r.weekly_recovery_week||r.weekly_recovery_week!==listed.weekly_recovery_week):
         (!r.enabled||s.override_enabled!==listed.settings.override_enabled))){
      box.textContent='وضعیت قانون یا هفته تغییر کرده است. فهرست به‌روز را دوباره بررسی کنید.';
      await rules();
      return;
    }
    const resume=!recovery&&!s.override_enabled;
    const label=recovery?(r.enabled?'بازیابی مبنای این هفته':'بازیابی و فعال‌سازی قانون'):
      (resume?'فعال‌سازی درخواست‌های استثنا':'توقف درخواست‌های استثنا');
    $('#dialog-title').textContent=label;
    let fields='';
    if(recovery){
      fields='<p>برای هفتهٔ شروع‌شده در شنبه '+esc(toJalali(r.weekly_recovery_week))+'، موجودی آزاد فعلی انبار مرکزی ثبت می‌شود. '+
        (r.enabled?'':'قانون نیز هم‌زمان فعال می‌شود. ')+
        'دوره از لحظهٔ بازیابی تا شروع شنبهٔ بعد است. پیش‌فاکتورهای ارسال‌شده پیش از بازیابی در مصرف این دوره محاسبه نمی‌شوند.</p>'+
        '<label class="field">دلیل بازیابی (۱۰ تا ۱۰۰۰ نویسه)<input id="recovery-reason" required minlength="10" maxlength="1000"></label>'+
        '<label class="checkbox"><input type="checkbox" id="recovery-confirm" required>تأیید می‌کنم که دوره از همین لحظه شروع شود.</label>';
    }else if(resume){
      const options=Array.from($('#weekly-approver').options,o=>'<option value="'+esc(o.value)+'">'+esc(o.textContent)+'</option>');
      fields='<p>برای '+weeklyStockLabel+'، سقف عادی ۳۰٪ حفظ می‌شود. '+weeklyApprovalHelp+' درخواست‌ها و تأییدهای قبلی دوباره معتبر نمی‌شوند.</p>'+
        '<label class="field">مدیر تأییدکننده استثنا<select required id="exception-approver">'+options.join('')+'</select></label>';
    }else{
      fields='<p>برای '+weeklyStockLabel+'، سقف عادی ۳۰٪ و مبنای هفتگی حفظ می‌شوند. درخواست‌های در انتظار و تأییدهای استفاده‌نشده اعتبار خود را از دست می‌دهند. تا فعال‌سازی مجدد، ثبت درخواست استثنا ممکن نیست.</p>';
    }
    box.innerHTML='<div class="history-row"><strong>'+esc(fa(r.target_name))+' · نسخهٔ '+num(r.version)+'</strong>'+fields+
      '<p id="weekly-action-error" role="alert" class="test-result bad" hidden></p></div>';
    const errorBox=$('#weekly-action-error');
    const invalid=(message,field)=>{errorBox.textContent=message;errorBox.hidden=false;field?.focus();};
    if(resume){
      const manager=String(s.override_approver_user_id??s.approver_user_id??'');
      $('#exception-approver').value=Array.from($('#weekly-approver').options).some(o=>o.value===manager)?manager:'';
    }
    $('.sl-confirm').hidden=false;
    confirm.textContent=label;
    confirm.disabled=false;
    confirm.onclick=async()=>{
      if(!current()||confirm.disabled)return;
      const data={version:r.version,action:kind};
      if(recovery){
        const reason=$('#recovery-reason'),consent=$('#recovery-confirm');
        data.reason=reason.value.trim();
        const length=Array.from(data.reason).length;
        if(length<10||length>1000)return invalid('دلیل بازیابی باید بین ۱۰ تا ۱۰۰۰ نویسه باشد.',reason);
        if(!consent.checked)return invalid('شروع دوره از همین لحظه را تأیید کنید.',consent);
        if(!r.enabled)data.action='recover_and_activate';
        data.week_start=r.weekly_recovery_week;
        data.confirm=true;
      }else{
        data.override_enabled=resume;
        if(resume){
          const field=$('#exception-approver');
          if(!Number(field.value))return invalid('مدیر تأییدکننده را انتخاب کنید.',field);
          data.override_approver_user_id=Number(field.value);
        }
      }
      errorBox.hidden=true;
      confirm.disabled=true;
      try{
        await api('/rules/'+id+'/activation','POST',data);
        if(current()){dialog.close();toast(label+' انجام شد.');}
        await rules();
      }catch(e){if(current())invalid(e.message);}
      finally{if(current())confirm.disabled=false;}
    };
  }catch(e){if(current())box.textContent=e.message;}
}
async function inspectRule(id,change){
  const seq=startDialog('جزئیات قانون');
  const box=$('#history-content');
  try{
    const stopping=change&&saved.some(row=>String(row.id)===String(id)&&row.enabled);
    const r=await api('/rules/'+id+(stopping?'':'?current=1'));
    if(seq!==detailSequence||!dialog.open)return;
    if(change&&(r.archived||r.enabled!==stopping||(!r.enabled&&r.weekly_recovery_week)||!saved.some(row=>row.id===r.id&&row.version===r.version))){
      box.textContent='وضعیت قانون تغییر کرده است. جزئیات به‌روز را دوباره بررسی کنید.';
      await rules();
      return;
    }
    const s={...r.settings,percent:r.settings.percent_bps/100,date_from:toJalali(r.settings.date_from),date_to:toJalali(r.settings.date_to)};
    const action=r.enabled?'توقف قانون':'فعال‌سازی';
    const shared=s.allocation==='shared';
    $('#dialog-title').textContent=change?action:'جزئیات قانون';
    const current=r.current||r.summary;
    const lines=[[r.target_name,sentence(s,'')]];
    if(!stopping){
      lines.push([num(r.summary.count)+' قلم · '+num(current.stock)+' عدد موجودی آزاد',
        (shared?'سقف مشترک ':'مجموع سقف‌های مستقل ')+num(current.limit)+' عدد · حداقل سفارش '+num(s.minimum)+' عدد']);
      if(s.period==='week'){
        const p=r.weekly_period;
        if(!p)lines.push(['زمان شروع',s.weekly_starts_at?formatPeriodDate(s.weekly_starts_at,true):s.start_mode==='now'?'همین حالا، هنگام تأیید فعال‌سازی':'شنبهٔ هفتهٔ بعد از فعال‌سازی']);
        lines.push(['مبنای هفتگی ثابت',p?'وضعیت: '+({ready:'آماده',failed:'ناموفق',building:'در حال تشکیل'}[p.status]||'نامشخص')+' · شروع '+formatPeriodDate(p.starts_at)+' · پایان '+formatPeriodDate(p.ends_at)+' · برداشت '+formatPeriodDate(p.captured_at,p.capture_reason==='manual_recovery'):'دوره هنوز تشکیل نشده است.']);
        if(p?.capture_reason==='manual_recovery')lines.push(['دورهٔ بازیابی‌شده','پیش‌فاکتورهای ارسال‌شده پیش از '+formatPeriodDate(p.starts_at,true)+' در مصرف این دوره محاسبه نمی‌شوند.']);
        lines.push(['مدیر تأییدکننده',weeklyApproverText(s)]);
        if(s.override_enabled)lines.push(['مراحل تأیید استثنا',weeklyApprovalHelp]);
        lines.push(['مبنای فهرست',lowStockHelp+' فهرست جاری فقط برای پیش‌نمایش است.']);
      }
      else if(s.mode!=='count')lines.push(['سقف با موجودی آزاد تغییر می‌کند.','ملاک، موجودی لحظهٔ ارسال پیش‌فاکتور است. درصد قانون ثابت می‌ماند.']);
    }
    if(change)lines.push(r.enabled?['این قانون دیگر روی پیش‌فاکتورهای جدید اعمال نمی‌شود.','سابقه و اطلاعات قانون حفظ می‌شود.']:
       ['سفارش بیش از سهمیه در زمان ارسال پیش‌فاکتور متوقف می‌شود.',s.scope==='document'?'هر پیش‌فاکتور جدا بررسی می‌شود.':'مصرف از ابتدای دوره، شامل پیش‌فاکتورهای دارای رزرو معتبر و فاکتورهای لغونشدهٔ همان دوره است.']);
    box.innerHTML=lines.map(([name,detail])=>'<div class="history-row"><strong>'+esc(fa(name))+'</strong><p>'+esc(detail)+'</p></div>').join('')+
      '<details class="sl-lines"><summary>'+(stopping?'اقلام و سقف‌ها هنگام ذخیره':'مشاهدهٔ اقلام و سقف‌ها')+'</summary><div></div><button type="button" class="lookup-more">نمایش بیشتر</button></details>';
    const more=box.querySelector('button'), rows=r.snapshot.rows;
    let offset=0;
    more.onclick=()=>{
      const block=rows.slice(offset,offset+30);
      more.previousElementSibling.insertAdjacentHTML('beforeend',block.map(row=>'<div class="sl-detail-row"><span>'+esc(fa([row.product,row.variant,row.code].filter(Boolean).join(' · ')))+'</span><strong>'+num(current.limits?.[row.key]??row.limit)+' عدد</strong></div>').join(''));
      offset+=block.length;
      more.hidden=offset>=rows.length;
    };
    more.onclick();
    if(!change)return;
    const confirm=$('#confirm-rule');
    $('.sl-confirm').hidden=false;
    confirm.textContent=action;
    confirm.disabled=false;
    confirm.onclick=async()=>{
      confirm.disabled=true;
      try{
        await api('/rules/'+id+'/activation','POST',{version:r.version,enabled:!r.enabled});
        dialog.close();
        toast(r.enabled?'اجرای قانون متوقف شد.':'قانون برای بازهٔ تعیین‌شده فعال شد.');
        await rules();
      }catch(e){if(seq===detailSequence){box.textContent=e.message;$('.sl-confirm').hidden=true;}}
      finally{confirm.disabled=false;}
    };
  }catch(e){if(seq===detailSequence)box.textContent=e.message;}
}
async function loadRule(id){
  try{
    const r=await api('/rules/'+id),s=r.settings;
    if(r.archived||r.enabled){toast('وضعیت قانون تغییر کرده است. فهرست را به‌روز کنید.');return;}
    editing={id:r.id,version:r.version,weekly:weeklyRule(r)};requestKey=crypto.randomUUID();mode=s.mode;
    $('#level').value=s.level;$('#allocation').value=s.allocation;
    $('#percent').value=s.percent_bps===null?'۱۰':num(s.percent_bps/100);
    $('#fixed').value=s.fixed===null?'۲۰':num(s.fixed);$('#minimum').value=num(s.minimum);
    $('#scope').value=s.scope;$('#period').value=s.period||'day';
    $('#date-from').value=toJalali(s.date_from);$('#date-to').value=toJalali(s.date_to);
    $('#preview-search').value='';$('#test-spent').value='۰';
    $('#weekly-start').value=s.start_mode||'next_week';$('#weekly-override-enabled').checked=s.override_enabled!==false;$('#weekly-approver').value=String(s.override_approver_user_id||s.approver_user_id||'');
    showTab('builder');showStep(1);picker.setLevel(weekly()?'variant':s.level,weekly()?[]:r.snapshot.targets);changed(weekly()?[]:r.snapshot.targets);
    toast('ویرایش نسخهٔ '+num(r.version)+' · با ذخیره، محدودهٔ اقلام به‌روز می‌شود.');
  }catch(e){toast(e.message);}
}
async function archive(id){const r=saved.find(r=>String(r.id)===String(id));try{await api('/rules/'+id+'/archive','POST',{version:r.version,archive:!r.archived});await rules();toast(r.archived?'قانون به پیش‌نویس‌ها بازگردانده شد.':'قانون بایگانی شد؛ سابقه آن حفظ شد.');}catch(e){toast(e.message);}}
async function history(id){const seq=startDialog('سوابق قانون');$('#history-content').textContent='در حال دریافت سوابق…';try{const r=await api('/rules/'+id),labels={enabled:'فعال‌سازی',disabled:'توقف',exceptions_enabled:'فعال‌سازی درخواست‌های استثنا',exceptions_disabled:'توقف درخواست‌های استثنا',created:'ایجاد',updated:'ویرایش قانون',archived:'بایگانی',restored:'بازگردانی'};if(seq!==detailSequence)return;$('#history-content').innerHTML='<p class="section-description">'+esc(fa(r.target_name))+' · آخرین ۳۰ رویداد</p>'+r.history.map(h=>`<article class="history-row"><strong>${esc(labels[h.action]||h.action)} · نسخه ${num(h.version)}</strong><small>${esc(fa(h.actor))} · ${esc(fa(h.at))}</small></article>`).join('');}catch(e){if(seq===detailSequence)$('#history-content').textContent=e.message;}}
function reset(){
  editing=null;requestKey=crypto.randomUUID();mode='percent';
  $('#rule-form').reset();
  $('#date-from').value=$('#date-to').value=$('#preview-search').value='';
  $('#weekly-override-enabled').checked=true;$('#weekly-approver').value='';$('#weekly-approver').disabled=false;$('#weekly-approver').required=true;$('#weekly-approver-field').hidden=false;
  $('#test-quantity').value='۱۰';$('#test-spent').value='۰';
  showTab('builder');showStep(1);
  picker.setLevel('main');changed([]);
  root.querySelectorAll('details').forEach(d=>d.open=false);
  clearPreview('محدوده را انتخاب کنید.');
}
$('#save-rule').onclick=async()=>{
  if(wizardStep!==3||saving||!snapshot||!same(settings()))return;
  saving=true;root.inert=true;root.setAttribute('aria-busy','true');
  $('#save-rule').disabled=true;$('#save-rule').textContent='در حال ذخیره…';
  try{
    // The API disallows converting a weekly rule in place.
    const submitted=settings(),copy=separateDraft(),update=editing&&!copy;
    const data={...submitted,request_key:requestKey,...(update?{version:editing.version}:{})};
    const r=await api(update?'/rules/'+editing.id:'/rules',update?'PUT':'POST',data);
    snapshot=r.snapshot;snapshotSettings=JSON.stringify(submitted);
    editing={id:r.id,version:r.version,weekly:submitted.period==='week'};
    if(copy)paint();
    requestKey=crypto.randomUUID();error('');$('#show-archive').checked=false;
    showTab('rules');toast('پیش‌نویس ذخیره شد. برای اجرا، «فعال‌سازی» را بزنید.');
  }catch(e){error(e);toast(e.message);}
  finally{
    saving=false;root.inert=false;root.removeAttribute('aria-busy');
    $('#save-rule').textContent=separateDraft()?'ذخیره به‌عنوان قانون جدید':'ذخیرهٔ پیش‌نویس';
    if(snapshot)$('#save-rule').disabled=!!snapshot.conflicts||!same(settings());
  }
};
$('#test-order').onclick=()=>{
  if(!snapshot||!same(settings()))return;
  const s=settings(),i=snapshot.rows.find(i=>i.key===$('#test-item').value);
  if(!i)return;
  const qty=Number(norm($('#test-quantity').value)), spent=s.scope==='document'?0:Number(norm($('#test-spent').value));
  const cap=s.mode==='count'?Number(s.fixed):(s.allocation==='shared'?snapshot.limit:i.limit);
  const exempt=weeklyExempt(s,i);
  const available=exempt?i.stock:Math.max(0,Math.min(i.stock,cap-spent));
  let message='',needsApproval=false;
  if(!Number.isSafeInteger(qty)||qty<1)message='تعداد درخواست باید عدد صحیح و حداقل یک باشد.';
  else if(!Number.isSafeInteger(spent)||spent<0)message='مصرف قبلی باید عدد صحیح و نامنفی باشد.';
  else if(qty<Number(s.minimum))message='حداقل سفارش '+num(Number(s.minimum))+' عدد است.';
  else if(s.period==='week'&&qty>i.stock)message='موجودی کافی نیست. فقط '+num(i.stock)+' عدد موجود است.';
  else if(s.period==='week'&&qty>available){
    const managerAvailable=Math.max(0,Math.min(i.stock,i.absolute_limit-spent));
    if(!s.override_enabled)message='درخواست استثنا غیرفعال است. حداکثر '+num(available)+' عدد قابل سفارش است.';
    else if(qty>managerAvailable){
      needsApproval=true;
      message='مصرف هفتگی مشتری از ۵۰٪ مبنا بیشتر می‌شود. فروشنده باید درخواست استثنا ثبت کند. این سفارش به ارجاع مدیر فروش و تأیید نهایی مدیر داخلی نیاز دارد.';
    }
    else{
      needsApproval=true;
      message='تعداد درخواستی از سهمیه عادی بیشتر است. فروشنده باید درخواست استثنا ثبت کند. تأیید مدیر فروش «'+weeklyApproverText(s)+'» کافی است.';
    }
  }
  else if(qty>available)message='سفارش بیش از سهمیه است. امکان درخواست '+num(available)+' عدد وجود دارد.';
  $('#test-result').className=needsApproval?'preview-note':'test-result '+(message?'bad':'ok');
  $('#test-result').textContent=message||(exempt
    ?'درخواست مجاز است. این تنوع از سهمیه هفتگی معاف است. موجودی پس از سفارش '+num(i.stock-qty)+' عدد خواهد بود.'
    :'درخواست مجاز است. با فرض ثبات موجودی، ماندهٔ سهمیه '+num(Math.max(0,cap-spent-qty))+' عدد خواهد بود.');
};

$('#rule-form').onsubmit=e=>e.preventDefault();
$('#level').onchange=()=>{
  if(allVariants()&&(!editing||editing.weekly))weeklyDefaults();
  picker.setLevel(allVariants()?'variant':$('#level').value);changed([]);
  if(['product','variant'].includes($('#level').value))picker.focus();
};
['allocation','scope','period','weekly-start','weekly-approver','weekly-override-enabled'].forEach(id=>$('#'+id).onchange=schedule);
['percent','fixed','minimum','date-from','date-to'].forEach(id=>$('#'+id).oninput=schedule);
root.querySelectorAll('[data-mode]').forEach(b=>b.onclick=()=>{mode=b.dataset.mode;schedule();});root.querySelectorAll('[data-tab]').forEach(b=>b.onclick=()=>showTab(b.dataset.tab));$('#preview-search').oninput=()=>{shown=30;paint();};$('#preview-more').onclick=()=>{shown+=30;paint();};$('#rules-more').onclick=()=>{if(!$('#rules-more').disabled){rulePage++;rules(true);}};$('#show-archive').onchange=()=>rules();$('#new-rule').onclick=reset;$('#reset-demo').onclick=reset;$('#history-close').onclick=()=>$('#rule-history').close();
function showStep(step,focus=false){window.jalaliDatepicker?.hide();picker.close();wizardStep=step;root.querySelectorAll('[data-wizard-panel]').forEach(p=>p.hidden=Number(p.dataset.wizardPanel)!==step);root.querySelectorAll('[data-wizard-indicator]').forEach(p=>{if(Number(p.dataset.wizardIndicator)===step)p.setAttribute('aria-current','step');else p.removeAttribute('aria-current');p.classList.toggle('is-complete',Number(p.dataset.wizardIndicator)<step);});$('#builder').dataset.step=step;$('#wizard-selection').hidden=step!==2;$('#wizard-selection').textContent=allVariants()?'تمام تنوع‌های قابل فروش انبار مرکزی':fa(picker.selected().slice(0,3).map(row=>row.name).join('، '))+(picker.selected().length>3?' و '+num(picker.selected().length-3)+' مورد دیگر':'');$('#wizard-back').hidden=step===1;$('#wizard-next').hidden=step===3;$('#save-rule').hidden=step!==3;$('#wizard-position').textContent='مرحله '+num(step)+' از ۳';$('#wizard-next').textContent=step===1?'ادامه: تنظیم سهمیه':'ادامه: بررسی نتیجه';$('#wizard-title').textContent=step===1?'کدام کالاها را محدود کنیم؟':'سهمیه را چطور تنظیم کنیم؟';explainStep();$('.rule-form').hidden=step===3;if(focus){const heading=step===3?$('.preview-panel h2'):$('#wizard-title');heading.tabIndex=-1;heading.focus({preventScroll:true});$('#builder').scrollIntoView({block:'start',behavior:'instant'});}}
$('#wizard-back').onclick=()=>{previewController?.abort();error('');showStep(wizardStep-1,true);};
$('#wizard-next').onclick=async()=>{
  if(wizardStep===1){
    if(picker.busy()){error('انتخاب همهٔ نتایج هنوز کامل نشده است.');return;}
    if(!allVariants()&&!picker.selected().length){error('ابتدا محدوده کالاها را انتخاب کنید.');picker.focus();return;}
    error('');showStep(2,true);return;
  }
  if(weekly()&&!weeklyCompatible()){
    error(weeklyHint);$('#period').setAttribute('aria-invalid','true');$('#period').focus();return;
  }
  const button=$('#wizard-next');
  button.disabled=true;button.textContent='در حال بررسی…';
  await refresh();
  button.disabled=false;
  if(wizardStep!==2)return;
  button.textContent='ادامه به بررسی نتیجه';
  if(!same(settings()))return;
  if(snapshot&&!snapshot.conflicts&&snapshot.count){showStep(3,true);}
  else if(snapshot&&!snapshot.count)error('در این محدوده کالای قابل فروش پیدا نشد. محدودهٔ دیگری انتخاب کنید.');
};
function initValidityCalendar(){window.jalaliDatepicker?.updateOptions({persianDigits:true,showCloseBtn:true,autoReadOnlyInput:false});['date-from','date-to'].forEach(id=>{const input=$('#'+id);input.addEventListener('focus',()=>{input.value=norm(input.value);},true);input.addEventListener('click',()=>{input.value=norm(input.value);},true);input.addEventListener('blur',()=>{input.value=fa(input.value);});input.addEventListener('jdp:change',()=>{input.value=fa(input.value);schedule();});});}
if(document.readyState==='loading')document.addEventListener('DOMContentLoaded',initValidityCalendar,{once:true});else initValidityCalendar();
reset();
rules();
})();
