(() => {
    'use strict';
    const root = document.getElementById('invoice-flow-report');
    if (!root) return;
    const data = JSON.parse(document.getElementById('if-data').textContent);
    const $ = id => document.getElementById(id);
    const fmt = new Intl.NumberFormat('fa-IR', {maximumFractionDigits: 1});
    const n = value => fmt.format(value);
    const pct = (value, total) => total ? `${n(value * 100 / total)}٪` : '—';
    const colors = {direct:'#119b80', reapproval:'#e6a13d', open:'#4b86df', cancelled:'#8996a9', unknown:'#9374cd'};
    const state = {group:'', selection:null, page:1, productLimit:8, trend:'count'};
    const node = (tag, text, cls) => {const e=document.createElement(tag); if(text!==undefined)e.textContent=text; if(cls)e.className=cls; return e;};
    const button = (text, fn, cls) => {const b=node('button',text,cls);b.type='button';b.addEventListener('click',fn);return b;};
    const empty = box => box.append(node('p','دادهٔ مستند برای این بخش وجود ندارد.','if-empty'));
    const jalali = value => {if(!value)return '—';const date=new Date(value.replace(' ','T'));return Number.isNaN(date.getTime())?'—':new Intl.DateTimeFormat('fa-IR',{dateStyle:'short',timeStyle:'short'}).format(date);};
    function tab(name) {
        root.querySelectorAll('[data-tab]').forEach(b=>b.setAttribute('aria-pressed',String(b.dataset.tab===name)));
        root.querySelectorAll('[data-panel]').forEach(p=>p.hidden=p.dataset.panel!==name);
    }
    root.querySelectorAll('[data-tab]').forEach(b=>b.addEventListener('click',()=>tab(b.dataset.tab)));
    function choose(group='', selection=null) {state.group=group;state.selection=selection;state.page=1;$('if-group').value=group;$('if-search').value='';renderTable();tab('invoices');}
    root.querySelectorAll('[data-group]').forEach(b=>b.addEventListener('click',()=>choose(b.dataset.group)));
    function distribution() {
        let cumulative=0; const segments=[];const legend=$('if-legend'); legend.replaceChildren();
        Object.entries(data.labels).forEach(([key,label])=>{
            const count=data.groups[key]; const start=cumulative;cumulative+=data.total?count/data.total*100:0;
            segments.push(`${colors[key]} ${start}% ${cumulative}%`);
            const b=button('',()=>choose(key),'if-legend-row');const dot=node('i');dot.style.background=colors[key];dot.setAttribute('aria-hidden','true');
            b.append(dot,node('span',label),node('strong',n(count)),node('small',pct(count,data.total)));
            legend.append(b);
        });
        $('if-donut').style.background=data.total?`conic-gradient(${segments.join(',')})`:'#e8edf5';
        $('if-donut').setAttribute('aria-label',Object.entries(data.labels).map(([k,l])=>`${l}: ${n(data.groups[k])}، ${pct(data.groups[k],data.total)}`).join('؛ '));
    }
    function trend() {
        const box=$('if-trend');box.replaceChildren();if(!data.days.length){empty(box);return;}
        const max=Math.max(1,...data.days.map(d=>Object.values(d.groups).reduce((a,b)=>a+b,0)));
        data.days.forEach(d=>{
            const total=Object.values(d.groups).reduce((a,b)=>a+b,0);const wrap=node('div',undefined,'if-trend-column');
            const b=button('',()=>choose('',{kind:'entry_day',value:d.day,label:`ورودی‌های ${d.label}` }),'if-stack');
            b.style.height=`${state.trend==='count'?Math.max(3,170*total/max):170}px`;
            b.title=`${d.label}؛ ${n(total)} ورودی\n`+Object.entries(data.labels).map(([k,l])=>`${l}: ${n(d.groups[k])} (${pct(d.groups[k],total)})`).join('\n');
            b.setAttribute('aria-label',b.title);
            Object.keys(data.labels).forEach(k=>{if(!d.groups[k])return;const segment=node('span');segment.style.height=`${100*d.groups[k]/total}%`;segment.style.background=colors[k];b.append(segment);});
            wrap.append(node('small',state.trend==='count'?n(total):'۱۰۰٪'),b,node('small',d.label.slice(5)));box.append(wrap);
        });
    }
    function bar(box, label, value, max, caption, fn, color='#e6a13d') {
        const b=button('',fn,'if-bar');const header=node('span',undefined,'if-bar-label');header.append(node('span',label),node('strong',caption));
        const track=node('span',undefined,'if-bar-track');const fill=node('i');fill.style.width=`${max?100*value/max:0}%`;fill.style.background=color;track.append(fill);b.append(header,track);box.append(b);
    }
    function reasons() {
        const box=$('if-reasons');box.replaceChildren();const metric=$('if-reason-metric').value;
        const denominator=metric==='rounds'?data.rounds:data.referred;
        const rows=[...data.reasons].sort((a,b)=>b[metric]-a[metric]);const max=Math.max(1,...rows.map(r=>r[metric]));
        rows.forEach(r=>bar(box,r.name,r[metric],max,`${n(r[metric])} · ${pct(r[metric],denominator)}`,()=>choose('referred',{kind:'reason_key',value:r.key,label:r.name})));
        if(!rows.length)empty(box);
        $('if-reason-basis').textContent=`مبنای درصد: ${n(denominator)} ${metric==='rounds'?'نوبت ارجاع':'فاکتور دارای ارجاع؛ یک فاکتور می‌تواند چند دلیل داشته باشد'}`;
    }
    function products() {
        const box=$('if-products');box.replaceChildren();const net=$('if-item-mode').value==='net';
        const rows=(net?data.net_products:data.products).filter(p=>p.type===$('if-item-type').value);const max=Math.max(1,...rows.map(r=>r.invoices));
        rows.slice(0,state.productLimit).forEach(r=>bar(box,r.name,r.invoices,max,`${n(r.invoices)} فاکتور · ${n(r.events)} تغییر`,()=>choose('',{kind:'product_key',value:r.key,ids:r.invoice_ids,label:r.name}),'#7486dc'));
        $('if-more-products').hidden=rows.length<=state.productLimit;if(!rows.length)empty(box);
        $('if-item-basis').textContent=net?'خالص افزایش و کاهش‌های مستند؛ برگشت تعداد به مقدار قبلی خنثی می‌شود. افزایش ناشی از قلم جدید هم در «افزایش تعداد» است. این نما جایگزین مقایسهٔ نسخهٔ کامل ورود و خروج نیست.':'تاریخچهٔ تمام تغییرات مستند؛ کاهش و افزایش مجدد خنثی نمی‌شوند. مبالغ و تعداد قبل و بعد در جزئیات هر ویرایش دیده می‌شود.';
    }
    function sellers() {
        const box=$('if-sellers');box.replaceChildren();const rows=[...data.sellers];if($('if-seller-sort').value==='rate')rows.sort((a,b)=>b.referred/b.total-a.referred/a.total);
        rows.forEach(r=>bar(box,`${r.name} · ${n(r.total)} ورودی`,r.referred/r.total,1,`${pct(r.referred,r.total)} · ${n(r.referred)} فاکتور`,()=>choose('',{kind:'selected_seller',value:r.id,label:r.name})));
        if(!rows.length)empty(box);
    }
    function filtered() {
        const q=$('if-search').value.trim().toLocaleLowerCase('fa');
        return data.rows.filter(r=>{
            if(state.group && (state.group==='referred' ? !r.referral_count : r.group!==state.group))return false;
            if(q&&!`${r.uuid} ${r.customer_name} ${r.seller_name}`.toLocaleLowerCase('fa').includes(q))return false;
            const s=state.selection;if(!s)return true;
            return s.kind==='entry_day'?r.entered_at.slice(0,10)===s.value:s.kind==='selected_seller'?String(r.seller_group ?? r.seller_id ?? 0)===String(s.value):s.kind==='reason_key'?r.reason_keys.includes(s.value):s.ids.includes(r.id);
        });
    }
    function exportLink() {
        const url=new URL(root.dataset.exportUrl,location.href);if(state.group)url.searchParams.set('group',state.group);else url.searchParams.delete('group');
        if($('if-search').value.trim())url.searchParams.set('q',$('if-search').value.trim());else url.searchParams.delete('q');
        if(state.selection)url.searchParams.set(state.selection.kind,state.selection.value);
        $('if-list-export').href=url.href;
    }
    function renderTable() {
        const rows=filtered(),pages=Math.max(1,Math.ceil(rows.length/15));state.page=Math.min(state.page,pages);const body=$('if-invoices');body.replaceChildren();
        rows.slice((state.page-1)*15,state.page*15).forEach(r=>{
            const tr=node('tr');tr.append(node('td',r.uuid));const person=node('td');person.append(node('strong',r.customer_name||'نام ثبت نشده'),node('small',r.seller_name||'فروشنده ثبت نشده'));tr.append(person,node('td',jalali(r.entered_at)));
            const path=node('td');const badge=node('span',data.labels[r.group],'if-badge');badge.dataset.kind=r.group;path.append(badge);tr.append(path,node('td',data.statuses[r.status]||'وضعیت ثبت‌شده'));
            const action=node('td');action.append(button(`مشاهده · ${n(r.referral_count)} ارجاع`,()=>detail(r.id),'if-detail-button'));tr.append(action);body.append(tr);
        });
        if(!rows.length){const tr=node('tr'),td=node('td','فاکتوری با این انتخاب پیدا نشد.','if-empty');td.colSpan=6;tr.append(td);body.append(tr);}
        $('if-list-count').textContent=`${n(rows.length)} فاکتور`;$('if-page').textContent=`صفحهٔ ${n(state.page)} از ${n(pages)}`;$('if-prev').disabled=state.page===1;$('if-next').disabled=state.page===pages;
        $('if-selection').textContent=state.selection?`انتخاب نمودار: ${state.selection.label}`:'تمام فاکتورهای منطبق با فیلترهای بالای صفحه';exportLink();
    }
    let activeRequest=null, opener=null;
    async function detail(id) {
        activeRequest?.abort();activeRequest=new AbortController();const current=activeRequest;
        opener=document.activeElement;const dialog=$('if-detail'),body=$('if-detail-body');body.replaceChildren(node('p','در حال دریافت جزئیات…'));if(!dialog.open)dialog.showModal();
        const url=new URL(root.dataset.detailUrl,location.href);url.searchParams.set('invoice_id',id);
        try {
            const response=await fetch(url,{headers:{Accept:'application/json'},signal:current.signal});if(!response.ok)throw new Error('request');const row=await response.json();if(current!==activeRequest||!dialog.open)return;
            body.replaceChildren();$('if-detail-title').textContent=`فاکتور ${row.uuid}`;
            body.append(node('p',`${row.customer_name||'نام ثبت نشده'} · ${row.seller_name||'فروشنده ثبت نشده'}`),node('p',`ورود انبار: ${jalali(row.entered_at)} · ${data.labels[row.group]}`));
            body.append(node('h3','گردش وضعیت‌ها'));
            const timeline=node('ol',undefined,'if-timeline');row.events.forEach(e=>{const li=node('li');li.append(node('strong',data.statuses[e.to]||e.to),node('p',`${jalali(e.at)} · ${e.actor}`));if(e.note)li.append(node('p',e.note));timeline.append(li);});body.append(timeline);
            body.append(node('h3',`${n(row.referrals.length)} نوبت تأیید مجدد مالی`));
            row.referrals.forEach(e=>{const p=node('div',undefined,'if-revision');p.append(node('strong',data.reason_labels[e.reason]),node('p',`${jalali(e.at)} · ${e.actor}`),node('p',e.reason_note||'توضیح ثبت نشده'));body.append(p);});
            body.append(node('h3','تغییرات مستند جمع‌آوری'));
            if(!row.revisions.length)body.append(node('p','جزئیات قابل تطبیق برای تغییر اقلام موجود نیست؛ از وضعیت فعلی حدس زده نمی‌شود.'));
            row.revisions.forEach(r=>{
                const panel=node('section',undefined,'if-revision');panel.append(node('strong',`${jalali(r.at)} · ${r.actor}`),node('p',`مبلغ قبل: ${n(r.old_total)} ریال ← مبلغ بعد: ${n(r.new_total)} ریال`),node('p',`دلیل این نوبت: ${data.reason_labels[r.reason]}؛ ${r.note||'توضیح ثبت نشده'}`));
                r.items.forEach(item=>{const old=Number(item.old_quantity||0),next=Number(item.new_quantity||0);const label=next===0?'حذف کامل':old===0?'اضافه‌شدن قلم':next<old?'کاهش تعداد':next>old?'افزایش تعداد':'تغییر مبلغ';
                    const line=node('div',undefined,'if-item-change');line.append(node('strong',`${item.product_name_snapshot||'کالای ثبت نشده'} / ${item.variant_name_snapshot||''}`),node('p',`${label} · تعداد ${n(old)} ← ${n(next)}`),node('small',`قیمت واحد: ${item.old_price===null?'—':n(item.old_price)} ← ${item.new_price===null?'—':n(item.new_price)} ریال`));panel.append(line);});body.append(panel);
            });
        } catch(e) {if(e.name!=='AbortError' && current===activeRequest)body.replaceChildren(node('p','دریافت جزئیات انجام نشد. دوباره تلاش کنید.'),button('تلاش مجدد',()=>detail(id)));}
    }
    $('if-detail-close').addEventListener('click',()=>$('if-detail').close());
    $('if-detail').addEventListener('close',()=>{activeRequest?.abort();opener?.focus();});
    $('if-search').addEventListener('input',()=>{state.page=1;renderTable();});$('if-group').addEventListener('change',()=>{state.group=$('if-group').value;state.page=1;renderTable();});
    $('if-list-clear').addEventListener('click',()=>{state.selection=null;state.group='';$('if-group').value='';$('if-search').value='';state.page=1;renderTable();});
    $('if-prev').addEventListener('click',()=>{state.page--;renderTable();});$('if-next').addEventListener('click',()=>{state.page++;renderTable();});
    $('if-item-type').addEventListener('change',()=>{state.productLimit=8;products();});$('if-item-mode').addEventListener('change',()=>{state.productLimit=8;products();});$('if-more-products').addEventListener('click',()=>{state.productLimit+=8;products();});$('if-seller-sort').addEventListener('change',sellers);$('if-reason-metric').addEventListener('change',reasons);
    root.querySelectorAll('[data-trend]').forEach(b=>b.addEventListener('click',()=>{state.trend=b.dataset.trend;root.querySelectorAll('[data-trend]').forEach(x=>x.setAttribute('aria-pressed',String(x===b)));trend();}));
    function period() {const p=$('if-period').value;root.querySelectorAll('[data-month]').forEach(e=>e.hidden=p!=='month');root.querySelectorAll('[data-date]').forEach(e=>e.hidden=p==='month');root.querySelectorAll('[data-end]').forEach(e=>e.hidden=p!=='custom');}
    $('if-period').addEventListener('change',period);period();
    $('if-print').addEventListener('click',()=>window.print());
    distribution();trend();reasons();products();sellers();renderTable();
})();
