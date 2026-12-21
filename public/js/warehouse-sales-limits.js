(()=>{'use strict';
const root=document.getElementById('sales-limits-app');if(!root)return;
const $=s=>root.querySelector(s),boot=JSON.parse($('#sales-limits-boot').textContent),base=boot.base.replace(/\/$/,''),nf=new Intl.NumberFormat('fa-IR',{maximumFractionDigits:2}),num=n=>nf.format(n),fa=s=>String(s??'').replace(/[0-9]/g,c=>'۰۱۲۳۴۵۶۷۸۹'[c]),esc=s=>String(s??'').replace(/[&<>"']/g,c=>({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
const norm=s=>String(s??'').replace(/[۰-۹]/g,c=>'۰۱۲۳۴۵۶۷۸۹'.indexOf(c)).replace(/[٠-٩]/g,c=>'٠١٢٣٤٥٦٧٨٩'.indexOf(c)).replace(/[٬,\s]/g,'').replace('٫','.').replace(/ي/g,'ی').replace(/ك/g,'ک');
const scopes={document:'هر پیش‌فاکتور',seller:'هر فروشنده',customer:'هر مشتری',company:'کل مجموعه'};
let wizardStep=1, mode='percent',snapshot=null,snapshotSettings=null,editing=null,requestKey=crypto.randomUUID(),previewController,previewTimer,toastTimer,shown=30,saved=[],rulePage=1,rulesSequence=0,saving=false;
async function api(path,method='GET',data,signal){const response=await fetch(base+path,{method,headers:{Accept:'application/json','Content-Type':'application/json','X-CSRF-TOKEN':boot.csrf,'X-Requested-With':'XMLHttpRequest'},body:data?JSON.stringify(data):undefined,signal});let result;try{result=await response.json();}catch{throw new Error('پاسخ سرور معتبر نیست؛ نشست و اتصال را بررسی کنید.');}if(!response.ok){const messages=[...new Set(Object.values(result.errors||{}).flat())],failure=new Error(response.status===419?'نشست شما پایان یافته است؛ صفحه را تازه‌سازی کنید.':messages.join(' ')||(response.status>=500?'دریافت اطلاعات انجام نشد؛ دوباره تلاش کنید.':result.message)||'عملیات انجام نشد.');failure.fields=result.errors||{};throw failure;}return result;}
function error(value){root.querySelectorAll('[aria-invalid=true]').forEach(el=>el.removeAttribute('aria-invalid'));const box=$('#form-error');box.hidden=!value;if(!value){box.replaceChildren();return;}const messages=value.fields?[...new Set(Object.values(value.fields).flat())]:[value.message||String(value)];box.innerHTML=messages.map(m=>`<p>${esc(fa(m))}</p>`).join('');const inputs={minimum:'minimum',percent:'percent',fixed:'fixed',date_from:'date-from',date_to:'date-to',period:'period',target_ids:'catalog-search',target_id:'catalog-search'};Object.keys(value.fields||{}).forEach(key=>{if(inputs[key])$('#'+inputs[key]).setAttribute('aria-invalid','true');});}
function showConflicts(r,s){error('');if(!r.conflicts)return;const minimum=Number(s.minimum),shared=s.allocation==='shared',rows=shared?[]:r.rows.filter(i=>i.stock>0&&minimum>i.limit),box=$('#form-error');box.hidden=false;$('#minimum').setAttribute('aria-invalid','true');let count=5;
 const render=()=>{const description=shared?`حداقل سفارش ${num(minimum)} عدد است، ولی سقف مشترک کل محدوده فقط ${num(r.limit)} عدد است.`:`حداقل سفارش ${num(minimum)} عدد است، اما سقف مجاز ${num(r.conflicts)} تنوع از این مقدار کمتر است.`;
 const detail=shared?`<p>موجودی محدوده: ${num(r.stock)} عدد · سقف مشترک: ${num(r.limit)} عدد</p>`:rows.slice(0,count).map(i=>{let hint;if(minimum>i.stock)hint='برای این حداقل سفارش، موجودی کافی نیست؛ حداقل را کاهش دهید یا موجودی تأمین شود.';else if(s.mode==='percent')hint=`برای سفارش حداقل ${num(minimum)} عدد، درصد این موجودی باید حداقل ${num(Math.ceil(minimum*10000/i.stock)/100)}٪ باشد.`;else if(s.mode==='count')hint=`حداکثر تعداد را حداقل ${num(minimum)} عدد قرار دهید، یا حداقل سفارش را کاهش دهید.`;else hint='درصد موجودی و حداکثر تعداد را بررسی کنید؛ هر دو باید حداقل سفارش را پوشش دهند.';return `<article class="conflict-item"><strong>${esc(fa(i.product+(i.variant_id?' · '+i.variant:'')))}</strong><p>موجودی: ${num(i.stock)} عدد · سقف مجاز: ${num(i.limit)} عدد · حداقل سفارش: ${num(minimum)} عدد</p><p>${esc(hint)}</p></article>`;}).join('');
 box.innerHTML=`<strong class="error-title">حداقل سفارش با سقف فروش سازگار نیست</strong><p>${description}</p>${detail}${!shared&&rows.length>count?`<button type="button" class="error-link" id="conflict-more">موارد بیشتر · ${num(Math.min(count,rows.length))} از ${num(rows.length)}</button>`:''}<p class="error-explanation">${s.mode==='count'?'موجودی آزاد هم هنگام ثبت سفارش بررسی می‌شود.':s.mode==='hybrid'?'کمترین سقف درصدی و تعداد ثابت ملاک است؛ سقف درصدی رو به پایین گرد می‌شود.':`با ${num(Number(s.percent))}٪ موجودی، سقف فروش به عدد صحیح پایین‌تر گرد می‌شود.`}</p><div class="error-actions"><button type="button" class="button" data-fix="minimum">اصلاح حداقل سفارش</button><button type="button" class="button" data-fix="${s.mode==='count'?'fixed':'percent'}">اصلاح سقف فروش</button></div>`;
 $('#conflict-more')?.addEventListener('click',()=>{count+=20;render();});box.querySelectorAll('[data-fix]').forEach(b=>b.onclick=()=>{$('#'+b.dataset.fix).focus();$('#'+b.dataset.fix).select();});};render();}

function toast(text){$('#toast').textContent=text;$('#toast').hidden=false;clearTimeout(toastTimer);toastTimer=setTimeout(()=>$('#toast').hidden=true,4000);}
const picker=window.SalesLimitPicker({root:$('#scope-picker'),api,categories:boot.categories,kind:'catalog',onChange:changed});
function changed(rows){
  $('#target').value=rows[0]?.id||'';
  schedule();
}
function settings(){
  const scope=$('#scope').value;
  return {level:$('#level').value,target_ids:picker.selected().map(v=>Number(v.id)),
    allocation:$('#allocation').value,mode,percent:mode==='count'?null:norm($('#percent').value),
    fixed:mode==='percent'?null:norm($('#fixed').value),minimum:norm($('#minimum').value),
    scope,period:scope==='document'?'day':$('#period').value,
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
function explainPeriod(){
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
function configure(){
  const single=$('#level').value==='variant'&&picker.selected().length===1;
  $('#allocation').disabled=single;
  if(single)$('#allocation').value='each';
  $('#percent-field').hidden=mode==='count';
  $('#count-field').hidden=mode==='percent';
  root.querySelectorAll('[data-mode]').forEach(b=>b.setAttribute('aria-pressed',String(b.dataset.mode===mode)));
  $('#allocation-help').textContent=$('#allocation').value==='each'?'هر تنوع سهمیهٔ مستقل دارد.':'تمام اقلام انتخابی از یک سهمیهٔ مشترک استفاده می‌کنند.';
  $('#cap-help').textContent=mode==='hybrid'?'هر بار، عدد کوچک‌تر بین درصد موجودی آزاد و تعداد ثابت ملاک است.':mode==='count'?'تعداد ثابت است. موجودی آزاد انبار هم هنگام ارسال بررسی می‌شود.':'درصد ثابت می‌ماند. سقف با موجودی آزادِ لحظهٔ ارسال محاسبه و به پایین گرد می‌شود.';
  $('#spent-field').hidden=$('#scope').value==='document';
  explainPeriod();
}
function clearPreview(message){snapshot=null;snapshotSettings=null;$('#save-rule').disabled=true;$('#test-order').disabled=true;$('#rule-sentence').textContent=message;['#stock-total','#limit-total','#remaining-total'].forEach(s=>$(s).textContent='—');$('#preview-items').innerHTML='';$('#affected-count').textContent='';$('#preview-more').hidden=true;$('#test-result').textContent=message;}
function schedule(){error('');clearTimeout(previewTimer);previewController?.abort();snapshotSettings=null;$('#save-rule').disabled=true;$('#test-order').disabled=true;configure();}
async function refresh(){clearTimeout(previewTimer);previewController?.abort();previewController=new AbortController();const controller=previewController,s=settings();configure();if(!s.target_ids.length){clearPreview('محدوده قانون را انتخاب کنید.');return;}
 $('#loading-status').hidden=false;$('#loading-status').textContent='در حال محاسبه با موجودی واقعی…';$('#preview-items').setAttribute('aria-busy','true');$('#save-rule').disabled=true;$('#test-order').disabled=true;
 try{const result=await api('/preview','POST',s,controller.signal);if(controller!==previewController||controller.signal.aborted)return;snapshot=result;snapshotSettings=JSON.stringify(s);shown=30;showConflicts(result,s);paint();}
 catch(e){if(e.name!=='AbortError'){error(e);clearPreview('برای ادامه، مقدارهای قانون و اتصال را بررسی کنید.');}}
 finally{if(controller===previewController){$('#loading-status').hidden=true;$('#preview-items').removeAttribute('aria-busy');}}
}
function capText(s){return s.mode==='count'?num(Number(s.fixed))+' عدد':s.mode==='hybrid'?num(Number(s.percent))+'٪ موجودی، حداکثر '+num(Number(s.fixed))+' عدد':num(Number(s.percent))+'٪ موجودی';}
function sentence(s,name){
  const who=scopes[s.scope]+(s.scope==='document'?'':s.period==='range'?' در کل بازه':' در هر روز');
  const dates=[s.date_from&&'از '+fa(s.date_from),s.date_to&&'تا '+fa(s.date_to)].filter(Boolean).join(' ');
  return [name,who,capText(s),s.allocation==='each'?'جدا برای هر تنوع':'سقف مشترک اقلام',dates].filter(Boolean).join(' · ');
}
function paint(){if(!snapshot)return;const s=settings(),r=snapshot;$('#rule-sentence').textContent=sentence(s,r.target_name);$('#affected-count').textContent=num(r.count)+' قلم';$('#stock-total').textContent=num(r.stock);$('#limit-total').textContent=num(r.limit);$('#remaining-total').textContent=num(r.remaining);$('#limit-caption').textContent=s.allocation==='shared'?'سقف مشترک محدوده':'مجموع سقف‌های مستقل';$('#usage-caption').textContent='ظرفیت پیش‌نمایش؛ بدون مصرف';$('#basis-date').textContent=r.warehouse+' · '+fa(r.captured_label)+' · این اعداد پیش‌نمایش‌اند. برای اجرا، قانون را پس از ذخیره فعال کنید.';$('#preview-note').textContent=s.allocation==='shared'?'سقف مشترک است؛ سقف‌های ردیف‌ها را با هم جمع نکنید. این تعداد ظرفیت قابل درخواست از یک سهمیه مشترک است.':'سقف هر تنوع مستقل است؛ سهمیه یک تنوع به تنوع دیگر منتقل نمی‌شود. ';
 const q=norm($('#preview-search').value).toLowerCase(),matches=r.rows.filter(i=>norm(i.product+' '+i.variant+' '+i.code).toLowerCase().includes(q));
 $('#preview-items').innerHTML=matches.slice(0,shown).map(i=>{let text='ظرفیت پیش‌نمایش',tone='';if(!i.stock){text='بدون موجودی';tone='warn';}else if(Number(s.minimum)>i.limit){text='حداقل بیشتر از سقف';tone='error';}else if(!i.limit){text='سقف گرد‌شده: صفر';tone='warn';}return `<article class="preview-row"><div class="row-top"><div><strong>${esc(fa(i.variant))}</strong><small>${esc(fa(i.product))} · ${esc(fa(i.code))}</small></div><div class="row-numbers"><span aria-label="موجودی مبنا">${num(i.stock)}</span><b class="limit" aria-label="سقف">${num(i.limit)}</b><b class="remaining" aria-label="ظرفیت">${num(i.remaining)}</b></div></div><div class="row-meter"><div class="meter"><i style="width:${i.stock?i.limit/i.stock*100:0}%"></i></div><span class="row-status ${tone}">${text}</span></div></article>`;}).join('')||'<p class="empty">قلمی در این محدوده پیدا نشد.</p>';
 $('#preview-more').hidden=shown>=matches.length;$('#preview-more').textContent='نمایش بیشتر · '+num(Math.min(shown,matches.length))+' از '+num(matches.length);
 if($('#test-item').snapshot!==r){$('#test-item').snapshot=r;const previous=$('#test-item').value;$('#test-item').innerHTML=r.rows.map(i=>`<option value="${esc(i.key)}">${esc(fa(i.product+' · '+i.variant))}</option>`).join('');if(r.rows.some(i=>i.key===previous))$('#test-item').value=previous;}
 $('#save-rule').disabled=saving||!!r.conflicts||!r.count||!same(s);$('#test-order').disabled=!r.count||!same(s);$('#test-result').className='test-result';$('#test-result').textContent='مصرف قبلی را به‌صورت فرضی وارد کنید. این بررسی اثری روی سفارش‌ها ندارد.';}
function showTab(tab){picker.close();root.querySelectorAll('[data-tab]').forEach(b=>b.setAttribute('aria-pressed',String(b.dataset.tab===tab)));root.querySelectorAll('[data-panel]').forEach(p=>p.hidden=p.id!==tab);if(tab==='rules')rules();}
async function rules(append=false){const sequence=++rulesSequence;$('#rules-more').disabled=true;if(!append){rulePage=1;saved=[];$('#saved-rules').textContent='در حال دریافت قوانین…';}try{const result=await api('/rules?'+new URLSearchParams({archive:$('#show-archive').checked?'1':'0',page:String(rulePage)}));if(sequence!==rulesSequence)return;saved=append?[...saved,...result.data]:result.data;$('#rules-count').textContent=num(result.total);$('#rules-more').hidden=!result.has_more;
 $('#saved-rules').innerHTML=saved.map(r=>{
   const s={...r.settings,percent:r.settings.percent_bps/100,date_from:toJalali(r.settings.date_from),date_to:toJalali(r.settings.date_to)};
   const ended=r.settings.date_to&&r.settings.date_to<boot.today;
   const state=r.archived?'بایگانی':r.enforced?'فعال':r.enabled?(ended?'پایان‌یافته':'زمان‌بندی شده'):'غیرفعال';
   const canSwitch=!r.archived&&(r.enabled||(r.settings.period&&!ended));
   const button=(action,label,cls='')=>'<button type="button" class="button '+cls+'" data-'+action+'="'+r.id+'">'+label+'</button>';
   const actions=[
     canSwitch?button('activate',r.enabled?'توقف قانون':'فعال‌سازی',r.enabled?'delete':'primary'):'',
     !r.archived&&!r.enabled?button('edit','ویرایش'):'',
     button('inspect','جزئیات'),button('history','سوابق'),
     !r.enabled?button('archive',r.archived?'بازگردانی':'بایگانی','delete'):''
   ].join('');
   const hint=!r.archived&&!r.enabled&&(!r.settings.period||ended)?'<p>برای فعال‌سازی، بازه و محدوده را بازبینی و دوباره ذخیره کنید.</p>':'';
   return '<article class="saved-card"><div><h3>'+esc(fa(r.target_name))+'</h3><span class="soft-badge '+(r.enforced?'sl-on':'')+'">'+state+'</span>'+
     '<p>'+esc(sentence(s,''))+'</p><p>'+num(r.summary.count)+' قلم · حداقل '+num(s.minimum)+' عدد · ذخیره در '+esc(fa(r.basis))+' · نسخهٔ '+num(r.version)+'</p>'+hint+
     '</div><div class="saved-actions">'+actions+'</div></article>';
 }).join('')||'<p class="empty">قانونی در این فهرست ثبت نشده است.</p>';
 root.querySelectorAll('[data-edit]').forEach(b=>b.onclick=()=>loadRule(b.dataset.edit));
 root.querySelectorAll('[data-history]').forEach(b=>b.onclick=()=>history(b.dataset.history));
 root.querySelectorAll('[data-archive]').forEach(b=>b.onclick=()=>archive(b.dataset.archive));
 root.querySelectorAll('[data-activate]').forEach(b=>b.onclick=()=>inspectRule(b.dataset.activate,true));
 root.querySelectorAll('[data-inspect]').forEach(b=>b.onclick=()=>inspectRule(b.dataset.inspect,false));
 }catch(e){if(sequence===rulesSequence)$('#saved-rules').textContent=e.message;}finally{if(sequence===rulesSequence)$('#rules-more').disabled=false;}}
const dialog=$('#rule-history');
let detailSequence=0;
function startDialog(text){
  $('#dialog-title').textContent=text;
  $('.sl-confirm').hidden=true;
  $('#history-content').textContent='در حال دریافت اطلاعات…';
  dialog.showModal();
  return ++detailSequence;
}
async function inspectRule(id,change){
  const seq=startDialog('جزئیات قانون');
  const box=$('#history-content');
  try{
    const stopping=change&&saved.some(row=>String(row.id)===String(id)&&row.enabled);
    const r=await api('/rules/'+id+(stopping?'':'?current=1'));
    if(seq!==detailSequence||!dialog.open)return;
    if(change&&(r.archived||r.enabled!==stopping||!saved.some(row=>row.id===r.id&&row.version===r.version))){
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
      if(s.mode!=='count')lines.push(['سقف با موجودی آزاد تغییر می‌کند.','ملاک، موجودی لحظهٔ ارسال پیش‌فاکتور است. درصد قانون ثابت می‌ماند.']);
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
    editing={id:r.id,version:r.version};requestKey=crypto.randomUUID();mode=s.mode;
    $('#level').value=s.level;$('#allocation').value=s.allocation;
    $('#percent').value=s.percent_bps===null?'۱۰':num(s.percent_bps/100);
    $('#fixed').value=s.fixed===null?'۲۰':num(s.fixed);$('#minimum').value=num(s.minimum);
    $('#scope').value=s.scope;$('#period').value=s.period||'day';
    $('#date-from').value=toJalali(s.date_from);$('#date-to').value=toJalali(s.date_to);
    $('#preview-search').value='';$('#test-spent').value='۰';
    showTab('builder');showStep(1);picker.setLevel(s.level,r.snapshot.targets);changed(r.snapshot.targets);
    toast('ویرایش نسخهٔ '+num(r.version)+' · با ذخیره، محدودهٔ اقلام به‌روز می‌شود.');
  }catch(e){toast(e.message);}
}
async function archive(id){const r=saved.find(r=>String(r.id)===String(id));try{await api('/rules/'+id+'/archive','POST',{version:r.version,archive:!r.archived});await rules();toast(r.archived?'قانون به پیش‌نویس‌ها بازگردانده شد.':'قانون بایگانی شد؛ سابقه آن حفظ شد.');}catch(e){toast(e.message);}}
async function history(id){const seq=startDialog('سوابق قانون');$('#history-content').textContent='در حال دریافت سوابق…';try{const r=await api('/rules/'+id),labels={enabled:'فعال‌سازی',disabled:'توقف',created:'ایجاد',updated:'ویرایش قانون',archived:'بایگانی',restored:'بازگردانی'};if(seq!==detailSequence)return;$('#history-content').innerHTML='<p class="section-description">'+esc(fa(r.target_name))+' · آخرین ۳۰ رویداد</p>'+r.history.map(h=>`<article class="history-row"><strong>${esc(labels[h.action]||h.action)} · نسخه ${num(h.version)}</strong><small>${esc(fa(h.actor))} · ${esc(fa(h.at))}</small></article>`).join('');}catch(e){if(seq===detailSequence)$('#history-content').textContent=e.message;}}
function reset(){
  editing=null;requestKey=crypto.randomUUID();mode='percent';
  $('#rule-form').reset();
  $('#date-from').value=$('#date-to').value=$('#preview-search').value='';
  $('#test-quantity').value='۱۰';$('#test-spent').value='۰';
  showTab('builder');showStep(1);
  picker.setLevel('main');changed([]);
  root.querySelectorAll('details').forEach(d=>d.open=false);
  clearPreview('محدوده را انتخاب کنید.');
}
$('#save-rule').onclick=async()=>{if(wizardStep!==3||saving||!snapshot||!same(settings()))return;saving=true;root.inert=true;root.setAttribute('aria-busy','true');$('#save-rule').disabled=true;const original=$('#save-rule').textContent;$('#save-rule').textContent='در حال ذخیره…';try{const submitted=settings(),data={...submitted,request_key:requestKey,...(editing?{version:editing.version}:{})},r=await api(editing?'/rules/'+editing.id:'/rules',editing?'PUT':'POST',data);snapshot=r.snapshot;snapshotSettings=JSON.stringify(submitted);editing={id:r.id,version:r.version};requestKey=crypto.randomUUID();error('');$('#show-archive').checked=false;showTab('rules');toast('پیش‌نویس ذخیره شد. برای اجرا، «فعال‌سازی» را بزنید.');}catch(e){error(e);toast(e.message);}finally{saving=false;root.inert=false;root.removeAttribute('aria-busy');$('#save-rule').textContent=original;if(snapshot)$('#save-rule').disabled=!!snapshot.conflicts||!same(settings());}};
$('#test-order').onclick=()=>{
  if(!snapshot||!same(settings()))return;
  const s=settings(),i=snapshot.rows.find(i=>i.key===$('#test-item').value);
  if(!i)return;
  const qty=Number(norm($('#test-quantity').value)), spent=s.scope==='document'?0:Number(norm($('#test-spent').value));
  const cap=s.mode==='count'?Number(s.fixed):(s.allocation==='shared'?snapshot.limit:i.limit);
  const available=Math.max(0,Math.min(i.stock,cap-spent));
  let message='';
  if(!Number.isSafeInteger(qty)||qty<1)message='تعداد درخواست باید عدد صحیح و حداقل یک باشد.';
  else if(!Number.isSafeInteger(spent)||spent<0)message='مصرف قبلی باید عدد صحیح و نامنفی باشد.';
  else if(qty<Number(s.minimum))message='حداقل سفارش '+num(Number(s.minimum))+' عدد است.';
  else if(qty>available)message='سفارش بیش از سهمیه است. امکان درخواست '+num(available)+' عدد وجود دارد.';
  $('#test-result').className='test-result '+(message?'bad':'ok');
  $('#test-result').textContent=message||'درخواست مجاز است. با فرض ثبات موجودی، ماندهٔ سهمیه '+num(Math.max(0,cap-spent-qty))+' عدد خواهد بود.';
};

$('#rule-form').onsubmit=e=>e.preventDefault();
$('#level').onchange=()=>{
  picker.setLevel($('#level').value);changed([]);
  if(['product','variant'].includes($('#level').value))picker.focus();
};
['allocation','scope','period'].forEach(id=>$('#'+id).onchange=schedule);
['percent','fixed','minimum','date-from','date-to'].forEach(id=>$('#'+id).oninput=schedule);
root.querySelectorAll('[data-mode]').forEach(b=>b.onclick=()=>{mode=b.dataset.mode;schedule();});root.querySelectorAll('[data-tab]').forEach(b=>b.onclick=()=>showTab(b.dataset.tab));$('#preview-search').oninput=()=>{shown=30;paint();};$('#preview-more').onclick=()=>{shown+=30;paint();};$('#rules-more').onclick=()=>{if(!$('#rules-more').disabled){rulePage++;rules(true);}};$('#show-archive').onchange=()=>rules();$('#new-rule').onclick=reset;$('#reset-demo').onclick=reset;$('#history-close').onclick=()=>$('#rule-history').close();
function showStep(step,focus=false){window.jalaliDatepicker?.hide();picker.close();wizardStep=step;root.querySelectorAll('[data-wizard-panel]').forEach(p=>p.hidden=Number(p.dataset.wizardPanel)!==step);root.querySelectorAll('[data-wizard-indicator]').forEach(p=>{if(Number(p.dataset.wizardIndicator)===step)p.setAttribute('aria-current','step');else p.removeAttribute('aria-current');p.classList.toggle('is-complete',Number(p.dataset.wizardIndicator)<step);});$('#builder').dataset.step=step;$('#wizard-selection').hidden=step!==2;$('#wizard-selection').textContent=fa(picker.selected().slice(0,3).map(row=>row.name).join('، '))+(picker.selected().length>3?' و '+num(picker.selected().length-3)+' مورد دیگر':'');$('#wizard-back').hidden=step===1;$('#wizard-next').hidden=step===3;$('#save-rule').hidden=step!==3;$('#wizard-position').textContent='مرحله '+num(step)+' از ۳';$('#wizard-next').textContent=step===1?'ادامه: تنظیم سهمیه':'ادامه: بررسی نتیجه';$('#wizard-title').textContent=step===1?'کدام کالاها را محدود کنیم؟':'سهمیه را چطور تنظیم کنیم؟';$('#wizard-help').textContent=step===1?'از هر سطح می‌توانید چند مورد انتخاب کنید. جستجوی مجدد انتخاب‌ها را حفظ می‌کند.':'محدودهٔ زمانی و سقف مجاز فروش را مشخص کنید.';$('.rule-form').hidden=step===3;if(focus){const heading=step===3?$('.preview-panel h2'):$('#wizard-title');heading.tabIndex=-1;heading.focus({preventScroll:true});$('#builder').scrollIntoView({block:'start',behavior:'instant'});}}
$('#wizard-back').onclick=()=>{error('');showStep(wizardStep-1,true);};
$('#wizard-next').onclick=async()=>{
  if(wizardStep===1){
    if(picker.busy()){error('انتخاب همهٔ نتایج هنوز کامل نشده است.');return;}
    if(!picker.selected().length){error('ابتدا محدوده کالاها را انتخاب کنید.');picker.focus();return;}
    error('');showStep(2,true);return;
  }
  const button=$('#wizard-next');
  button.disabled=true;button.textContent='در حال بررسی…';
  await refresh();
  button.disabled=false;button.textContent='ادامه به بررسی نتیجه';
  if(wizardStep!==2||!same(settings()))return;
  if(snapshot&&!snapshot.conflicts&&snapshot.count){showStep(3,true);}
  else if(snapshot&&!snapshot.count)error('در این محدوده کالای قابل فروش پیدا نشد. محدودهٔ دیگری انتخاب کنید.');
};
function initValidityCalendar(){window.jalaliDatepicker?.updateOptions({persianDigits:true,showCloseBtn:true,autoReadOnlyInput:false});['date-from','date-to'].forEach(id=>{const input=$('#'+id);input.addEventListener('focus',()=>{input.value=norm(input.value);},true);input.addEventListener('click',()=>{input.value=norm(input.value);},true);input.addEventListener('blur',()=>{input.value=fa(input.value);});input.addEventListener('jdp:change',()=>{input.value=fa(input.value);schedule();});});}
if(document.readyState==='loading')document.addEventListener('DOMContentLoaded',initValidityCalendar,{once:true});else initValidityCalendar();
reset();
rules();
})();
