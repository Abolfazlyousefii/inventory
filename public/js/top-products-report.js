(()=>{'use strict';
let listeners,navigation,pending;
const palette=['#4b6aeb','#9163d7','#1b9a87','#e4a344','#d46983','#7085ab'];
async function navigate(url,push=true){
 navigation?.abort();navigation=new AbortController();const request=navigation,root=document.querySelector('.tp-report');
 const status=root.querySelector('#tp-live-status');status.hidden=false;status.textContent='در حال دریافت گزارش…';root.setAttribute('aria-busy','true');
 try{const response=await fetch(url,{headers:{'X-Requested-With':'XMLHttpRequest'},signal:request.signal});if(!response.ok)throw new Error('گزارش دریافت نشد؛ فیلترها و اتصال را بررسی و دوباره تلاش کنید.');
 const doc=new DOMParser().parseFromString(await response.text(),'text/html'),next=doc.querySelector('.tp-report');if(!next||!next.querySelector('#tp-chart-data'))throw new Error('نشست شما پایان یافته یا دسترسی گزارش تغییر کرده است؛ صفحه را تازه‌سازی کنید.');
 pending?.abort();listeners?.abort();root.querySelectorAll('dialog[open]').forEach(x=>x.close());root.replaceWith(next);if(push)history.pushState({},'',url);initialize();
 }catch(error){if(error.name!=='AbortError'){status.hidden=false;status.textContent=error.message;}}finally{if(navigation===request)document.querySelector('.tp-report')?.removeAttribute('aria-busy');}
}
window.addEventListener('popstate',()=>navigate(location.href,false));
function initialize(){listeners=new AbortController();const signal=listeners.signal;

const root=document.querySelector('.tp-report');if(!root)return;
const period=document.getElementById('tp-period');if(period)period.addEventListener('change',()=>{root.querySelectorAll('[data-period-field]').forEach(label=>{const type=label.dataset.periodField;label.hidden=type==='calendar'?period.value==='custom':type!==period.value;});});
const formatter=new Intl.NumberFormat('fa-IR',{maximumFractionDigits:2}),number=n=>formatter.format(n||0);
const percent=n=>n>0&&n<0.01?'کمتر از ۰٫۰۱٪':number(n)+'٪';
const esc=s=>String(s??'').replace(/[&<>"']/g,c=>({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
const fa=s=>String(s??'').replace(/[0-9]/g,c=>'۰۱۲۳۴۵۶۷۸۹'[c]);
const d=JSON.parse(document.getElementById('tp-chart-data').textContent),label=r=>fa(r.name+(r.variant_name?' · '+r.variant_name:''));
const tooltip=document.getElementById('tp-tooltip'),modal=document.getElementById('tp-detail-dialog'),body=document.getElementById('tp-detail-body');let activeTip,hideTimer,touchGroup;
const share=(amount,total)=>total>0?amount/total*100:0;
const tipCell=(title,value)=>`<div class="tp-tip-cell"><span>${esc(title)}</span><b>${value}</b></div>`;
function hideTooltip(){clearTimeout(hideTimer);tooltip.hidden=true;activeTip=null;touchGroup=null;}
function deferHide(event){if(tooltip.contains(event?.relatedTarget))return;clearTimeout(hideTimer);hideTimer=setTimeout(hideTooltip,140);}
function positionTooltip(event,target){
 const box=target.getBoundingClientRect(),x=event?.clientX??box.left+box.width/2,y=event?.clientY??box.bottom;
 const width=tooltip.offsetWidth,height=tooltip.offsetHeight;tooltip.style.left=`${Math.max(8,Math.min(x-width/2,innerWidth-width-8))}px`;
 tooltip.style.top=`${Math.max(8,Math.min(y+18+height<innerHeight?y+18:y-height-14,innerHeight-height-8))}px`;
}
function showCard(card,event,target){
 event=event??(activeTip?.target===target?activeTip.event:null);
 clearTimeout(hideTimer);
 if(activeTip?.target!==target||activeTip?.card!==card){tooltip.innerHTML=card;activeTip={card,event,target};}
 else activeTip.event=event;
 tooltip.hidden=false;positionTooltip(event,target);
}
function card({title,kicker,amount,unit='ریال',cells,foot,hint,color=palette[0],percentage}){
 return `<div class="tp-tip-header"><i style="background:${color}" aria-hidden="true"></i><span>${esc(kicker)}</span></div><strong class="tp-tip-title">${esc(fa(title))}</strong><div class="tp-tip-hero">${number(amount)} <small>${unit}</small></div><div class="tp-tip-grid">${cells.join('')}</div>${percentage!==undefined?`<div class="tp-tip-share"><span>سهم از مبلغ فروش این گزارش</span><b>${percent(percentage)}</b></div><div class="tp-tip-meter" aria-hidden="true"><i style="width:${Math.max(0,Math.min(100,percentage))}%;background:${color}"></i></div>`:''}${foot?`<p class="tp-tip-foot">${esc(foot)}</p>`:''}${hint?`<div class="tp-tip-hint">${esc(hint)}</div>`:''}`;
}
function showTooltip(r,event,target){
 const group=d.dashboard?.groups?.find(g=>g.id===(d.dashboard?.category_roots?.[r.category_id]??r.category_id));
 const color=d.metric==='stock'||root.dataset.chartMode==='least'?'#d59341':palette[Math.max(0,(d.dashboard?.groups||[]).indexOf(group))];
 const stock=r.stock===null||r.stock===undefined?'نامشخص':number(r.stock)+' عدد',revenueShare=share(r.revenue,d.summary.revenue);
 const cells=[tipCell('تعداد فروش',number(r.quantity)+' عدد'),tipCell('موجودی آزاد مرکزی',stock),tipCell('سهم از تعداد',percent(share(r.quantity,d.summary.quantity))),tipCell('میانگین فروش هر عدد',r.quantity?number(Math.round(r.revenue/r.quantity))+' ریال':'—')];
 const stockNote=r.stock===null||r.stock===undefined?'موجودی قابل تشخیص نیست.':r.stock<=0?'موجودی آزاد مرکزی ندارد.':r.quantity>0&&r.stock<r.quantity/4?'موجودی کمتر از یک‌چهارم فروش دوره؛ تأمین بررسی شود.':r.quantity===0?'موجودی دارد؛ فروش ارسال‌شده در این بازه ثبت نشده.':'موجودی، مقدار آزاد فعلی است.';
 showCard(card({title:label(r),kicker:(d.metric==='stock'?'بدون فروش':root.dataset.chartMode==='least'?'کم‌فروش':'پرفروش')+(r.rank?' · رتبهٔ '+number(r.rank):''),amount:r.revenue,cells,percentage:revenueShare,color,foot:(group?fa(group.name)+' · ':'')+stockNote,hint:'کلیک یا لمس برای مشاهده جزئیات'}),event,target);
}
function wire(target,r,details=true){target.setAttribute('aria-describedby','tp-tooltip');
 target.addEventListener('pointerenter',e=>{if(e.pointerType!=='touch')showTooltip(r,e,target);});target.addEventListener('pointermove',e=>{if(e.pointerType!=='touch')showTooltip(r,e,target);});target.addEventListener('pointerleave',deferHide);
 target.addEventListener('focus',()=>showTooltip(r,null,target));target.addEventListener('blur',deferHide);
 const activate=()=>{if(details&&r.product_id)openDetail(r.product_id,r.name);else showTooltip(r,null,target);};target.addEventListener('click',activate);
}
tooltip.addEventListener('pointerenter',()=>clearTimeout(hideTimer));tooltip.addEventListener('pointerleave',deferHide);
listeners.signal.addEventListener('abort',hideTooltip,{once:true});
document.addEventListener('pointerdown',e=>{if(activeTip&&!tooltip.contains(e.target)&&!activeTip.target.contains(e.target))hideTooltip();},{signal});
renderManagement();
root.addEventListener('click',e=>{const a=e.target.closest('a');if(!a||e.defaultPrevented||e.button!==0||e.ctrlKey||e.metaKey||e.shiftKey||e.altKey||a.target||a.hasAttribute('download'))return;const url=new URL(a.href,location.href);if(url.origin===location.origin&&url.pathname===new URL(root.dataset.indexUrl,location.href).pathname){e.preventDefault();navigate(url.href);}});
root.querySelectorAll('form[method=get]').forEach(form=>form.addEventListener('submit',e=>{e.preventDefault();const url=new URL(root.dataset.indexUrl,location.href);url.search=new URLSearchParams(new FormData(form)).toString();navigate(url.href);}));
root.querySelectorAll('[data-product]').forEach(b=>b.addEventListener('click',()=>openDetail(b.dataset.product,b.dataset.name)));
document.getElementById('tp-print').addEventListener('click',()=>{hideTooltip();window.print();});
function renderManagement(){
 const dash=d.dashboard;if(!dash)return;const total=d.summary[d.metric==='stock'?'quantity':d.metric],metric=d.metric==='stock'?'quantity':d.metric;
 const groups=dash.groups||[],circumference=2*Math.PI*78;let offset=0;
 function choose(group){if(group.id===null||group.id===0)return;const url=new URL(location.href);url.pathname=new URL(root.dataset.indexUrl,location.href).pathname;url.searchParams.set('category_id',group.id);url.searchParams.delete('page');navigate(url.href);}
 document.getElementById('tp-donut').innerHTML=total>0?`<div class="tp-donut-wrap"><svg viewBox="0 0 200 200" role="group" aria-label="سهم دسته‌ها از فروش">${groups.map((g,i)=>{const len=g[metric]/total*circumference;const html=`<circle class="tp-category-arc" role="button" tabindex="0" data-group="${i}" aria-label="${esc(fa(g.name))}، ${number(g[metric]/total*100)} درصد" aria-disabled="${!g.id}" cx="100" cy="100" r="78" stroke="${palette[i]}" stroke-width="25" fill="none" stroke-dasharray="${len} ${circumference-len}" stroke-dashoffset="${-offset}"><title>${esc(fa(g.name))}: ${number(g[metric])}</title></circle>`;offset+=len;return html}).join('')}</svg><div class="tp-donut-center"><strong>${number(groups.length?groups[0][metric]/total*100:0)}٪</strong><span>${esc(fa(groups[0]?.name||''))}</span></div></div>`:'<p class="tp-empty">فروشی در این بازه ثبت نشده است.</p>';
 document.getElementById('tp-category-legend').innerHTML=`<div class="tp-category-legend">${groups.map((g,i)=>`<button type="button" data-group="${i}" aria-disabled="${!g.id}"><i style="background:${palette[i]}" aria-hidden="true"></i><span>${esc(fa(g.name))}</span><strong>${number(total?g[metric]/total*100:0)}٪</strong></button>`).join('')}</div>`;
 root.querySelectorAll('[data-group]').forEach(el=>{
 const index=Number(el.dataset.group),g=groups[index];el.setAttribute('aria-describedby','tp-tooltip');
 // Native titles are removed to prevent competing tooltips.
 el.querySelector('title')?.remove();
 const show=e=>showCard(card({title:g.name,kicker:'دسته‌بندی · کل فیلتر انتخابی',amount:g.revenue,color:palette[index],percentage:share(g.revenue,d.summary.revenue),cells:[tipCell('تعداد فروش',number(g.quantity)+' عدد'),tipCell('سهم از تعداد',percent(share(g.quantity,d.summary.quantity))),tipCell('میانگین فروش هر عدد',g.quantity?number(Math.round(g.revenue/g.quantity))+' ریال':'—')],hint:g.id?'کلیک برای نمایش این دسته · در موبایل، لمس دوباره':'این بخش قابل فیلتر نیست'}),e,el);
 el.addEventListener('pointerenter',e=>{if(e.pointerType!=='touch')show(e)});el.addEventListener('pointermove',e=>{if(e.pointerType!=='touch')show(e)});el.addEventListener('pointerleave',deferHide);el.addEventListener('focus',()=>show(null));el.addEventListener('blur',deferHide);
 el.addEventListener('click',e=>{if(e.pointerType==='touch'&&touchGroup!==index){touchGroup=index;show(e);return;}hideTooltip();choose(g);});
 if(el.tagName.toLowerCase()==='circle')el.addEventListener('keydown',e=>{if(e.key==='Enter'||e.key===' '){e.preventDefault();hideTooltip();choose(g);}});
});
 const points=dash.trend||[],max=Math.max(1,...points.map(p=>p.revenue))*1.12,unit=max>=1e9?1e9:max>=1e6?1e6:1,unitLabel=unit===1e9?'میلیارد ریال':unit===1e6?'میلیون ریال':'ریال';
 const x=i=>610-i*540/Math.max(1,points.length-1),y=v=>190-v/max*160,path=points.map((p,i)=>(i?'L':'M')+x(i)+','+y(p.revenue)).join(' '),ticks=Math.max(1,Math.ceil(points.length/5));
 document.getElementById('tp-trend').innerHTML=`<svg class="tp-trend-svg" viewBox="0 0 660 244" role="group" aria-label="روند واقعی مبلغ فروش ارسال‌شده"><defs><linearGradient id="tp-area" x1="0" y1="0" x2="0" y2="1"><stop offset="0%" stop-color="#6c83ee" stop-opacity=".26"/><stop offset="100%" stop-color="#6c83ee" stop-opacity=".01"/></linearGradient></defs><text x="70" y="12">${unitLabel}</text>${[0,1,2,3].map(i=>`<line x1="70" x2="618" y1="${30+i*160/3}" y2="${30+i*160/3}" stroke="#e9edf6" stroke-dasharray="4 5"/><text x="56" y="${34+i*160/3}" text-anchor="end" direction="ltr">${number(max*(1-i/3)/unit)}</text>`).join('')}${points.length?`<path d="${path} L${x(points.length-1)},190 L610,190 Z" fill="url(#tp-area)"/><path d="${path}" fill="none" stroke="#506ded" stroke-width="3" stroke-linejoin="round"/>`:''}${points.map((p,i)=>`<circle data-point="${i}" tabindex="0" cx="${x(i)}" cy="${y(p.revenue)}" r="${points.length>40?2:4}" aria-label="${esc(fa(p.day))}، ${number(p.revenue)} ریال"><title>${esc(fa(p.day))}: ${number(p.revenue)} ریال</title></circle>${i%ticks===0?`<text x="${x(i)}" y="220" text-anchor="middle">${esc(fa(dash.monthly?p.day:p.day.slice(5)))}</text>`:''}`).join('')}</svg><p class="tp-trend-value" id="tp-trend-value">برای مبلغ دقیق، نقطهٔ نمودار را انتخاب کنید.</p>`;
 const trendSvg=root.querySelector('.tp-trend-svg'),trendPoints=[...root.querySelectorAll('[data-point]')];let selectedPoint;
 const showPoint=(el,e)=>{const p=points[Number(el.dataset.point)];
 document.getElementById('tp-trend-value').textContent=fa(p.day)+' · '+number(p.revenue)+' ریال · '+number(p.quantity)+' عدد';
 if(selectedPoint!==el){selectedPoint?.classList.remove('tp-point-active');el.classList.add('tp-point-active');selectedPoint=el;}
 showCard(card({title:fa(p.day),kicker:dash.monthly?'فروش ماهانه':'فروش روزانه',amount:p.revenue,cells:[tipCell('تعداد فروش',number(p.quantity)+' عدد'),tipCell('سهم از تعداد دوره',percent(share(p.quantity,d.summary.quantity))),tipCell('میانگین فروش هر عدد',p.quantity?number(Math.round(p.revenue/p.quantity))+' ریال':'—')],percentage:share(p.revenue,d.summary.revenue),foot:'مبلغ پس از تخفیف؛ بدون هزینه ارسال و کسر مرجوعی.'}),e,el);
 };
 root.querySelectorAll('[data-point]').forEach(el=>{el.setAttribute('aria-describedby','tp-tooltip');el.querySelector('title')?.remove();el.addEventListener('focus',()=>showPoint(el,null));el.addEventListener('blur',deferHide);el.addEventListener('click',e=>showPoint(el,e));});
 // The entire plotting area selects the nearest point, including on touch screens.
 const nearest=e=>{const box=trendSvg.getBoundingClientRect(),svgX=(e.clientX-box.left)/box.width*660,index=Math.max(0,Math.min(points.length-1,Math.round((610-svgX)/540*Math.max(1,points.length-1))));const el=trendPoints[index];if(el)showPoint(el,e);};
 trendSvg.addEventListener('pointermove',e=>{if(e.pointerType!=='touch')nearest(e)});trendSvg.addEventListener('click',nearest);trendSvg.addEventListener('pointerleave',deferHide);

}
const bars=document.getElementById('tp-bars');if(bars){
 const search=document.getElementById('tp-chart-search'),size=document.getElementById('tp-chart-size'),more=document.getElementById('tp-load-more'),count=document.getElementById('tp-chart-count');
 const normalize=s=>String(s??'').toLowerCase().replace(/ي/g,'ی').replace(/ك/g,'ک').replace(/[۰-۹]/g,c=>String('۰۱۲۳۴۵۶۷۸۹'.indexOf(c))).replace(/[٠-٩]/g,c=>String('٠١٢٣٤٥٦٧٨٩'.indexOf(c))).replace(/[\u200c\s]+/g,' ').trim();
 const ranked=d.bars.map((r,i)=>({...r,rank:i+1}));let shown=Number(size.value);let matches=ranked;
 function render(){hideTooltip();const query=normalize(search.value);matches=ranked.filter(r=>normalize(label(r)).includes(query));const visible=matches.slice(0,shown),max=Math.max(0,...visible.map(r=>r[d.metric]));
 bars.innerHTML=visible.map(r=>`<button type="button" class="tp-chart-bar" aria-label="${esc(label(r))}، ${number(r[d.metric])}"><span class="tp-bar-rank">${number(r.rank)}</span><span class="tp-bar-content"><span class="tp-bar-top"><span class="tp-bar-name">${esc(label(r))}</span><strong class="tp-bar-value">${number(r[d.metric])}</strong></span><span class="tp-bar-track"><span class="tp-bar-fill" style="width:${max?r[d.metric]/max*100:0}%;background:${palette[(d.dashboard?.groups||[]).findIndex(g=>g.id===(d.dashboard?.category_roots?.[r.category_id]??r.category_id))]||palette[0]}"></span></span></span></button>`).join('')||'<p class="tp-empty">کالایی پیدا نشد.</p>';
 bars.querySelectorAll('.tp-chart-bar').forEach((el,i)=>wire(el,visible[i]));count.textContent=`${number(visible.length)} از ${number(matches.length)} کالا`;more.hidden=visible.length>=matches.length;
 }
 more.addEventListener('click',()=>{shown+=Number(size.value);render();});size.addEventListener('change',()=>{shown=Number(size.value);render();});search.addEventListener('input',()=>{shown=Number(size.value);render();});render();
}

function outsideClose(dialog){dialog.addEventListener('click',e=>{if(e.target!==dialog)return;const b=dialog.getBoundingClientRect();if(e.clientX<b.left||e.clientX>b.right||e.clientY<b.top||e.clientY>b.bottom)dialog.close();});}
const filter=document.getElementById('tp-filter-dialog');document.getElementById('tp-filter-open').addEventListener('click',()=>{hideTooltip();filter.showModal();});root.querySelector('[data-close-filters]').addEventListener('click',()=>filter.close());outsideClose(filter);outsideClose(modal);
document.getElementById('tp-close').addEventListener('click',()=>modal.close());modal.addEventListener('close',()=>pending?.abort());
window.addEventListener('scroll',event=>{if(tooltip.contains(event.target))return;requestAnimationFrame(()=>{if(!activeTip)return;const {target,event}=activeTip;if(target===document.activeElement||target.matches(':hover')||target.closest('.tp-trend-svg')?.matches(':hover'))positionTooltip(event,target);else hideTooltip();});},{capture:true,signal});window.addEventListener('resize',hideTooltip,{signal});document.addEventListener('keydown',e=>{if(e.key==='Escape')hideTooltip();},{signal});
async function openDetail(product,name){hideTooltip();pending?.abort();const controller=new AbortController();pending=controller;document.getElementById('tp-detail-title').textContent=fa(name);body.textContent='در حال دریافت جزئیات…';modal.showModal();try{const url=new URL(root.dataset.detailUrl,location.href);url.searchParams.set('product_id',product);const response=await fetch(url,{headers:{Accept:'application/json'},signal:controller.signal});if(!response.ok)throw new Error('دریافت جزئیات انجام نشد؛ دوباره تلاش کنید.');const report=await response.json();
 body.innerHTML=`<p class="tp-caption">${number(report.summary.quantity)} عدد · ${number(report.summary.revenue)} ریال · ${number(report.summary.invoices)} فاکتور</p><h3>مدل‌ها و رنگ‌های فروخته‌شده</h3><div class="tp-detail-list">${report.rows.map(r=>`<div class="tp-detail-row"><span>${esc(fa(r.variant_name||'بدون تنوع'))}</span><span>${number(r.quantity)} عدد · ${number(r.revenue)} ریال</span><span>موجودی فعلی: ${r.stock===null?'—':number(r.stock)}</span></div>`).join('')||'این کالا در بازه انتخابی فروش ارسال‌شده ندارد.'}</div><h3>روند روزانهٔ ارسال</h3><div class="tp-detail-list">${report.trend.map(r=>`<div class="tp-detail-row"><span>${esc(fa(r.day))}</span><span>${number(r.quantity)} عدد</span><span>${number(r.revenue)} ریال</span></div>`).join('')}</div><h3>فاکتورهای مرتبط</h3><div class="tp-detail-list">${report.invoices.map(r=>`<div class="tp-detail-row"><span>${r.url?`<a href="${esc(r.url)}" target="_blank" rel="noopener">فاکتور ${esc(fa(r.uuid))}</a>`:`فاکتور ${esc(fa(r.uuid))}`}</span><span>${esc(fa(r.shipped_at))}</span><span>${number(r.quantity)} عدد · ${number(r.revenue)} ریال</span></div>`).join('')}</div>`;
 }catch(e){if(e.name!=='AbortError')body.textContent=e.message;}
}
}
initialize();
})();
