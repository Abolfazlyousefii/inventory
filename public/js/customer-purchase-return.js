(()=>{'use strict';const dialog=document.querySelector('#customerPurchasesDialog'),open=document.querySelector('#openCustomerPurchases');if(!dialog||!open)return;document.body.appendChild(dialog);const $=s=>dialog.querySelector(s),fa=n=>new Intl.NumberFormat('fa-IR').format(n),money=n=>fa(n)+' ریال',esc=s=>String(s??'').replace(/[&<>"']/g,c=>({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
const warehouses=JSON.parse(dialog.dataset.warehouses).filter(w=>['central','return'].includes(w.type)),defaultWarehouse=warehouses.find(w=>w.type==='return')?.id,csrf=document.querySelector('meta[name=csrf-token]')?.content||document.querySelector('#salesReturnForm input[name=_token]')?.value;
let customer='',basket={},catalog={},page=1,lastPage=1,request=0,abort=null,timer=null,preview=null,busy=false,stage='pick',generation=0,previewSeq=0,visible=[],loading=false,categorySeq=0;
const rawQuantities=new Map(),invalid=new Set(),expanded=new Set(), customerInput=document.querySelector('#customerId');
const digits=v=>String(v).replace(/[۰-۹]/g,c=>String('۰۱۲۳۴۵۶۷۸۹'.indexOf(c))).replace(/[٠-٩]/g,c=>String('٠١٢٣٤٥٦٧٨٩'.indexOf(c)));
const valid=x=>Number.isSafeInteger(x.quantity)&&x.quantity>=1&&x.quantity<=Number(x.available)&&['healthy','damaged'].includes(x.condition)&&warehouses.some(w=>Number(w.id)===Number(x.warehouse_id)&&(x.condition!=='damaged'||w.type==='return'));
function sameCustomer(){return customer===String(customerInput?.value||'')}
function invalidate(){request++;abort?.abort();clearTimeout(timer);loading=true;visible=[];syncPage();}
const pageSources=()=>visible.flatMap(product=>product.sources.map(source=>({
    ...source, key:String(source.invoice_item_id), name:product.name, variant:product.variant,
})));
const bulkSources=()=>visible.flatMap(product=>{
    const available=product.sources.filter(source=>source.available>0);
    return available.length===1 ? [String(available[0].invoice_item_id)] : [];
});
function syncPage(){
    const eligible=bulkSources(), count=eligible.filter(key=>basket[key]).length, all=$('#cprSelectPage');
    all.disabled=busy||loading||!eligible.length;
    all.checked=!!eligible.length&&count===eligible.length;
    all.indeterminate=count>0&&count<eligible.length;
}

const message=(text,error=false)=>{$('#cprMessage').textContent=text;$('#cprMessage').classList.toggle('cpr-error',error)};
const selected=()=>Object.values(basket).filter(valid).map(x=>({invoice_item_id:Number(x.invoice_item_id),quantity:Number(x.quantity),condition:x.condition,warehouse_id:Number(x.warehouse_id)}));
async function json(url,options={}){const r=await fetch(url,{...options,headers:{Accept:'application/json','Content-Type':'application/json','X-CSRF-TOKEN':csrf,...options.headers}});let body={};try{body=await r.json()}catch{}if(!r.ok)throw Error(Object.values(body.errors||{}).flat().join(' ')||body.message||'ارتباط با سرور برقرار نشد؛ دوباره تلاش کنید.');return body}
function switchStage(s){stage=s;$('#cprSelectionBar').hidden=s!=='pick';$('#cprClearSelections').hidden=s!=='pick';$('#cprFilters').hidden=s!=='pick';$('#cprPreview').hidden=s!=='pick';$('#cprBack').hidden=s!=='review';$('#cprSave').hidden=s!=='review';$('#cprDraft').hidden=s!=='review';$('#cprClose').disabled=busy}
function updateCount(){const all=selected();$('#cprCount').textContent=fa(Object.keys(basket).length)+' قلم · '+fa(all.reduce((s,x)=>s+x.quantity,0))+' عدد';$('#cprPreview').disabled=!all.length||invalid.size>0||all.length!==Object.keys(basket).length||busy;$('#cprClearSelections').disabled=!Object.keys(basket).length||busy;syncPage()}
function busyState(value){busy=value;dialog.querySelectorAll('#cprResults input,#cprResults select,#cprResults button,#cprFilters input,#cprFilters select').forEach(el=>{if(value){el.dataset.wasDisabled=String(el.disabled);el.disabled=true}else if('wasDisabled' in el.dataset){el.disabled=el.dataset.wasDisabled==='true';delete el.dataset.wasDisabled}});['#cprClose','#cprBack','#cprSave','#cprDraft'].forEach(s=>$(s).disabled=value);updateCount()}
function pick(key,on){if(on&&!basket[key]&&catalog[key]?.available>0)basket[key]={...catalog[key],quantity:1,condition:'healthy',warehouse_id:defaultWarehouse};if(!on){delete basket[key];invalid.delete(key);rawQuantities.delete(key)}preview=null;updateCount()}
function remember(key,changes){if(!basket[key])return;basket[key]={...basket[key],...changes};preview=null;updateCount()}
function renderInvoice(source,product){
    const key=String(source.invoice_item_id), pick=basket[key], warehouse=pick?.warehouse_id||defaultWarehouse;
    const label=esc(product.name)+' از فاکتور '+esc(source.invoice_number);
    return '<div class="cpr-source'+(pick?' is-selected':'')+'" data-key="'+key+'">'
      +'<div class="cpr-row-summary"><label class="cpr-pick"><input type="checkbox" data-pick aria-label="انتخاب '+label+'" '
      +(pick?'checked ':'')+(!source.available&&!pick?'disabled':'')+'></label>'
      +'<div class="cpr-product"><strong>فاکتور <bdi>'+esc(source.invoice_number)+'</bdi></strong>'
      +'<small><bdi>'+esc(source.date?.replace(/[0-9]/g, digit=>fa(Number(digit)))||'—')+'</bdi></small>'
      +'<div class="cpr-facts"><span>خرید '+fa(source.sold)+'</span><span>برگشتی قبلی '+fa(source.returned)+'</span>'
      +'<span>مبلغ واحد '+money(source.unit_price)+'</span><span>قابل برگشت '+fa(source.available)+'</span></div></div></div>'
      +'<div class="cpr-settings" '+(!pick?'hidden':'')+'><label>تعداد برگشت<div class="cpr-stepper">'
      +'<button type="button" data-step="-1" aria-label="کاهش تعداد '+label+'">−</button>'
      +'<input class="cpr-qty" type="text" inputmode="numeric" autocomplete="off" data-field="quantity" value="'
      +esc(rawQuantities.get(key)??pick?.quantity??1)+'" aria-label="تعداد برگشت '+label+'">'
      +'<button type="button" data-step="1" aria-label="افزایش تعداد '+label+'">+</button></div>'
      +'<small data-quantity-error role="status">'+(invalid.has(key)?'تعداد باید عدد صحیح از ۱ تا '+fa(source.available)+' باشد.':'')+'</small></label>'
      +'<label>وضعیت<select data-field="condition"><option value="healthy" '+(pick?.condition!=='damaged'?'selected':'')
      +'>سالم</option><option value="damaged" '+(pick?.condition==='damaged'?'selected':'')+'>معیوب</option></select></label>'
      +'<label>مقصد<select data-field="warehouse_id">'+warehouses.map(w=>'<option value="'+w.id+'" '
      +(Number(warehouse)===Number(w.id)?'selected ':'')+(pick?.condition==='damaged'&&w.type!=='return'?'disabled':'')
      +'>'+esc(w.name)+'</option>').join('')+'</select></label></div></div>';
}
function renderRows(){
    const result=$('#cprResults');
    if (!visible.length) {
        result.innerHTML='<div class="cpr-empty">کالایی پیدا نشد؛ جستجو یا فیلترها را تغییر دهید.<br><button type="button" id="cprClear">پاک کردن فیلترها</button></div>';
        updateCount();
        return;
    }
    const products=visible.map(product=>{
        const productLabel='<div class="cpr-product"><strong>'+esc(product.name)+'</strong><small>'
          +esc(product.variant)+' · کد '+esc(product.sku||'—')+'</small></div>';
        const sources=product.sources.map(source=>renderInvoice(source,product)).join('');
        if (product.sources.length===1) return '<article class="cpr-row">'+productLabel+sources+'</article>';
        const active=expanded.has(product.key)||product.sources.some(source=>basket[source.invoice_item_id]);
        const invoiceCount=new Set(product.sources.map(source=>source.invoice_number)).size;
        return '<details class="cpr-row cpr-product-group" data-product-key="'+esc(product.key)+'" '+(active?'open':'')
          +'><summary>'+productLabel+'<span>'+fa(invoiceCount)+' فاکتور · '+fa(product.available)+' عدد قابل برگشت</span></summary>'
          +sources+'</details>';
    });
    result.innerHTML=products.join('')+'<nav class="cpr-page" aria-label="صفحه‌بندی خریدها"><button type="button" data-page="'
      +(page-1)+'" '+(page<=1?'disabled':'')+'>قبلی</button><span>'+fa(page)+' / '+fa(lastPage)
      +'</span><button type="button" data-page="'+(page+1)+'" '+(page>=lastPage?'disabled':'')+'>بعدی</button></nav>';
    updateCount();
}
async function load(p=1){if(!sameCustomer())return;page=p;const n=++request,g=generation,id=customer;abort?.abort();abort=new AbortController();loading=true;visible=[];syncPage();message('در حال دریافت خریدهای مشتری…');$('#cprResults').innerHTML='';const params=new URLSearchParams({q:$('#cprSearch').value,category_id:$('#cprSubcategory').value||$('#cprCategory').value,page:p});try{const data=await json(dialog.dataset.url+'/'+id+'?'+params,{signal:abort.signal});if(n!==request||g!==generation||!sameCustomer()||!dialog.open||stage!=='pick')return;lastPage=data.last_page;visible=data.data;pageSources().forEach(row=>{catalog[row.key]=row;if(basket[row.key]){basket[row.key].available=row.available;if(!valid(basket[row.key]))invalid.add(row.key);else if(!rawQuantities.has(row.key))invalid.delete(row.key)}});loading=false;message(fa(data.total)+' کالای خریداری‌شده · صفحه '+fa(data.page)+' از '+fa(lastPage));renderRows()}catch(e){if(e.name!=='AbortError'&&n===request&&g===generation&&sameCustomer()&&stage==='pick'){loading=false;message(e.message,true);$('#cprResults').innerHTML='<div class="cpr-empty"><button type="button" id="cprRetry">تلاش مجدد</button></div>';updateCount()}}}
async function categories(parent,select){const n=++categorySeq,g=generation;const data=await json(dialog.dataset.categories+(parent?'?parent_id='+parent:''));if(n!==categorySeq||g!==generation||!sameCustomer()||(parent&&$('#cprCategory').value!==String(parent)))return;select.innerHTML='<option value="">همهٔ '+(parent?'زیر‌دسته‌ها':'دسته‌ها')+'</option>'+data.data.map(x=>'<option value="'+x.id+'">'+esc(x.name)+'</option>').join('')}
async function review(){if(busy||!sameCustomer()||$('#cprPreview').disabled||!selected().length)return;invalidate();const n=++previewSeq,g=generation;busyState(true);message('در حال محاسبهٔ فاکتورها و مبلغ خالص…');try{const data=await json(dialog.dataset.url+'/'+customer+'/preview',{method:'POST',body:JSON.stringify({items:selected()})});if(g!==generation||n!==previewSeq||!sameCustomer())return;preview=data;switchStage('review');$('#cprAmount').textContent='جمع برگشت: '+money(data.amount);message('پیش از ثبت، فاکتورهای انتخاب‌شده و مبلغ برگشت را بررسی کنید.');$('#cprResults').innerHTML='<div class="cpr-review"><div class="cpr-note">این برگشت از '+fa(data.groups.length)+' فاکتور با یک شماره سند ثبت می‌شود. اگر مقصد قلمی انبار مرکزی باشد، ثبت قطعی پس از بررسی دریافت انجام می‌شود.</div>'+data.groups.map(g=>'<article><h3>فاکتور <span dir="ltr">'+esc(g.number)+'</span></h3>'+g.lines.map(l=>'<div class="cpr-review-line"><span>'+esc(l.name)+' · '+esc(l.variant)+' · '+fa(l.quantity)+' عدد</span><strong>'+money(l.amount)+'</strong></div>').join('')+'</article>').join('')+'</div>'}catch(e){if(g===generation&&sameCustomer()){message(e.message,true);load(page)}}finally{busyState(false)}}
async function save(action){if(busy||!preview)return;if(String(document.querySelector('#customerId').value)!==customer){message('مشتری تغییر کرده است؛ پنجره را ببندید و دوباره باز کنید.',true);return}const payload={items:selected(),action,version:preview.version},fingerprint=JSON.stringify([customer,payload]);let saved;try{saved=JSON.parse(sessionStorage.getItem('purchaseReturnAttempt')||'null')}catch{}const request_key=saved?.fingerprint===fingerprint?saved.key:crypto.randomUUID();try{sessionStorage.setItem('purchaseReturnAttempt',JSON.stringify({fingerprint,key:request_key}))}catch{}busyState(true);message('در حال ذخیره؛ لطفاً منتظر بمانید…');try{const result=await json(dialog.dataset.url+'/'+customer,{method:'POST',body:JSON.stringify({...payload,request_key})});basket={};preview=null;switchStage('done');updateCount();$('#cprAmount').textContent='';message(action==='draft'?'پیش‌نویس ذخیره شد؛ موجودی و حساب مشتری تغییر نکرد.':'سند برگشت با موفقیت ثبت شد.');$('#cprResults').innerHTML='<div class="cpr-review"><h3>نتیجه ثبت برگشت</h3>'+result.documents.map(d=>'<a href="'+esc(d.url)+'">مشاهدهٔ برگشت '+esc(d.number)+(d.invoice?' · فاکتور '+esc(d.invoice):'')+' · '+esc(({draft:'پیش‌نویس',applied:'ثبت نهایی',pending_warehouse:'در انتظار دریافت انبار'})[d.status]||d.status)+'</a>').join('')+'</div>';try{sessionStorage.removeItem('purchaseReturnAttempt')}catch{}}catch(e){message(e.message+' در صورت تغییر سوابق، به انتخاب برگردید و دوباره بررسی کنید.',true)}finally{busyState(false)}}
open.addEventListener('click',()=>{const id=document.querySelector('#customerId')?.value;if(!id){alert('ابتدا مشتری را انتخاب کنید.');document.querySelector('#customerSearch')?.focus();return}if(busy)return;generation++;if(customer!==String(id)){basket={};catalog={};invalid.clear();expanded.clear();rawQuantities.clear()}customer=String(id);$('#cprCustomer').textContent=document.querySelector('#selectedCustomerLabel')?.textContent||'مشتری انتخاب‌شده';$('#cprSearch').value='';$('#cprCategory').value='';$('#cprSubcategory').innerHTML='<option value="">همهٔ زیر‌دسته‌ها</option>';preview=null;$('#cprAmount').textContent='';switchStage('pick');dialog.showModal();$('#cprSearch').focus();load();categories(null,$('#cprCategory')).catch(()=>message('دریافت دسته‌بندی‌ها ناموفق بود؛ جستجوی کالا همچنان در دسترس است.',true))});
$('#cprClose').onclick=()=>dialog.close();dialog.addEventListener('cancel',e=>{if(busy)e.preventDefault()});dialog.addEventListener('close',()=>{generation++;categorySeq++;invalidate();open.focus()});dialog.addEventListener('click',e=>{const r=dialog.getBoundingClientRect();if(e.target===dialog&&!busy&&(e.clientX<r.left||e.clientX>r.right||e.clientY<r.top||e.clientY>r.bottom))dialog.close()});$('#cprSearch').addEventListener('input',()=>{invalidate();timer=setTimeout(()=>load(),250)});$('#cprCategory').onchange=async()=>{const v=$('#cprCategory').value;$('#cprSubcategory').innerHTML='<option value="">همهٔ زیر‌دسته‌ها</option>';load();if(v)try{await categories(v,$('#cprSubcategory'))}catch(e){message(e.message,true)}};$('#cprSubcategory').onchange=()=>load();$('#cprResults').addEventListener('click',e=>{const b=e.target.closest('[data-page]');if(b)load(Number(b.dataset.page));if(e.target.id==='cprRetry')load(page);if(e.target.id==='cprClear'){$('#cprSearch').value='';$('#cprCategory').value='';$('#cprSubcategory').value='';load()}});
function setQuantity(input){const row=input.closest('[data-key]'),key=row.dataset.key;if(!basket[key])return;const raw=digits(input.value),n=/^\d+$/.test(raw)?Number(raw):NaN,p=catalog[key],ok=Number.isSafeInteger(n)&&n>=1&&n<=p.available;input.setAttribute('aria-invalid',String(!ok));input.setCustomValidity(ok?'':'تعداد باید عدد صحیح از ۱ تا '+fa(p.available)+' باشد.');row.querySelector('[data-quantity-error]').textContent=ok?'':'تعداد باید عدد صحیح از ۱ تا '+fa(p.available)+' باشد.';if(ok){rawQuantities.delete(key);invalid.delete(key);remember(key,{quantity:n})}else{rawQuantities.set(key,input.value);invalid.add(key);preview=null;updateCount()}}
$('#cprResults').addEventListener('input',e=>{if(e.target.dataset.field==='quantity')setQuantity(e.target)});
$('#cprResults').addEventListener('change',e=>{const row=e.target.closest('[data-key]');if(!row)return;const key=row.dataset.key;if(e.target.matches('[data-pick]')){pick(key,e.target.checked);row.classList.toggle('is-selected',e.target.checked);row.querySelector('.cpr-settings').hidden=!e.target.checked;return}const f=e.target.dataset.field;if(!f||f==='quantity'||!basket[key])return;if(f==='condition'){const condition=e.target.value,warehouse=warehouses.find(w=>Number(w.id)===Number(basket[key].warehouse_id));remember(key,{condition,...(condition==='damaged'&&warehouse?.type!=='return'?{warehouse_id:defaultWarehouse}:{})});const select=row.querySelector('[data-field=warehouse_id]');for(const opt of select.options)opt.disabled=condition==='damaged'&&warehouses.find(w=>Number(w.id)===Number(opt.value))?.type!=='return';select.value=String(basket[key].warehouse_id)}else remember(key,{warehouse_id:Number(e.target.value)})});
$('#cprResults').addEventListener('click',e=>{const step=e.target.closest('[data-step]');if(!step)return;const row=step.closest('[data-key]'),input=row.querySelector('[data-field=quantity]'),max=catalog[row.dataset.key].available;input.value=String(Math.min(max,Math.max(1,(Number(digits(input.value))||1)+Number(step.dataset.step))));setQuantity(input)});
$('#cprSelectPage').onchange=e=>{const checked=e.target.checked;bulkSources().forEach(key=>pick(key,checked));renderRows()};
$('#cprClearSelections').onclick=()=>{basket={};invalid.clear();rawQuantities.clear();preview=null;renderRows()};
customerInput?.addEventListener('change',()=>{if(sameCustomer())return;generation++;categorySeq++;invalidate();basket={};catalog={};invalid.clear();rawQuantities.clear();preview=null;if(dialog.open)dialog.close();updateCount()});
$('#cprResults').addEventListener('toggle', e=>{
    const group=e.target;
    if (!group.matches('[data-product-key]')) return;
    if (group.open) expanded.add(group.dataset.productKey);
    else expanded.delete(group.dataset.productKey);
}, true);
$('#cprPreview').onclick=review;$('#cprBack').onclick=()=>{preview=null;$('#cprAmount').textContent='';switchStage('pick');load(page)};$('#cprDraft').onclick=()=>save('draft');$('#cprSave').onclick=()=>save('apply');
})();
