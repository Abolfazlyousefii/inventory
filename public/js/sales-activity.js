/* Production dashboard interactions. The server renders all counts and authorized record links. */
(() => {
    'use strict';
    const positive = rows => (Array.isArray(rows)?rows:[]).filter(row=>Number.isFinite(Number(row.count))&&Number(row.count)>0);
    const percentage = (part,total) => total>0?Math.round(part/total*1000)/10:null;
    window.SalesActivityClient = Object.freeze({positive,percentage});
    const root=document.querySelector('[data-sf-root]');if(!root)return;
    // The lead panel is replaced on navigation. Let the body-level picker read ASCII, then restore Persian digits.
    const leadDate = '.sf-lead-assign input[name="due_date"]';
    const displayDate = input => { input.value = input.value.replace(/[0-9٠-٩]/g, c => '۰۱۲۳۴۵۶۷۸۹'[c.charCodeAt(0) & 15]); };
    root.addEventListener('focusin', ({target}) => {
        if (!target.matches(leadDate)) return;
        target.value = target.value.replace(/[۰-۹٠-٩]/g, c => String(c.charCodeAt(0) & 15));
        window.jalaliDatepicker?.updateOptions({persianDigits: true});
        requestAnimationFrame(() => displayDate(target));
    });
    root.addEventListener('change', ({target}) => { if (target.matches(leadDate)) displayDate(target); });
    const $=id=>document.getElementById(id);
    const n=value=>new Intl.NumberFormat('fa-IR').format(value);
    const drawer=$('sf-drawer'),body=$('sf-drawer-body'),tip=$('sf-tooltip');
    let panelController,drawerController,panelSeq=0,drawerSeq=0,opener=null,tooltipTarget=null,drag=null,dirtyFilter=false,refreshPending=false;
    const safeURL=url=>{const target=new URL(url,location.href);if(target.origin!==location.origin)throw Error('نشانی نامعتبر است.');return target;};
    const message=(element,value)=>{if(element){element.textContent=value;element.hidden=!value;}};
    async function fragment(url,selector,signal){
        let response;
        try {
            response=await fetch(safeURL(url),{credentials:'same-origin',headers:{'X-Requested-With':'XMLHttpRequest','Accept':'application/json, text/html;q=0.9'},cache:'no-store',signal});
        } catch (error) {
            if (error.name === 'AbortError') throw error;
            throw Error('دریافت اطلاعات انجام نشد. اتصال را بررسی کنید و دوباره تلاش کنید.');
        }
        if (response.redirected || [401, 419].includes(response.status)) throw Error('نشست شما پایان یافته است. دوباره وارد شوید.');
        if ([403, 404].includes(response.status)) throw Error('این مورد در دسترس شما نیست. از مسئول فروش بخواهید دسترسی شما را بررسی کند.');
        if (!response.ok) {
            const text = await response.text().catch(() => '');
            let data;
            try { data = JSON.parse(text); } catch { data = null; }
            const validation = Object.values(data?.errors || {}).flat().find(value => typeof value === 'string' && /[آ-ی]/.test(value));
            if ([409, 422].includes(response.status) && validation) throw Error(validation);
            throw Error('دریافت اطلاعات انجام نشد. صفحه را تازه کنید یا دوباره تلاش کنید.');
        }
        const text = await response.text();
        const content=new DOMParser().parseFromString(text,'text/html').querySelector(selector);
        if(!content)throw Error('پاسخ معتبر دریافت نشد؛ صفحه را تازه کنید.');
        return content;
    }
    function markOffline(text){const fresh=$('sf-freshness'),panel=$('sf-panel');if(fresh&&panel){fresh.dataset.offline='';fresh.textContent='آخرین دریافت موفق: '+(panel.dataset.sfFetched||'—')+(text?' · '+text:'');}}
    // Keep open filters, reports and assignment drafts intact while the dashboard polls.
    const pausePolling = panel => document.hidden || drawer?.open || dirtyFilter
        || (panel.contains(document.activeElement) && document.activeElement.closest('form'))
        || panel.querySelector('.sf-leads details[open], .sf-leads form[data-busy="true"]');
    async function navigate(url,{push=false,automatic=false}={}){
        const panel=$('sf-panel');if(!panel)return;
        if(automatic&&(pausePolling(panel)||refreshPending))return;
        if(navigator.onLine===false){markOffline('قطع ارتباط');return;}
        panelController?.abort();panelController=new AbortController();const seq=++panelSeq;refreshPending=true;
        if(!automatic)panel.setAttribute('aria-busy','true');
        try{
            const next=await fragment(url,'#sf-panel',panelController.signal);
            if(seq!==panelSeq||!panel.isConnected)return;
            if(automatic&&pausePolling(panel))return;
            const opened=panel.querySelector('.sf-guide[open]'),scroll=panel.querySelector('.sf-plot-scroll')?.scrollLeft;
            const active=document.activeElement,focusHref=active instanceof Element&&panel.contains(active)&&active.matches('a[href]')?active.getAttribute('href'):null;
            hideTooltip();panel.replaceWith(next);dirtyFilter=false;
            if(opened&&next.querySelector('.sf-guide'))next.querySelector('.sf-guide').open=true;
            if(automatic&&scroll!==undefined&&next.querySelector('.sf-plot-scroll'))next.querySelector('.sf-plot-scroll').scrollLeft=scroll;
            if(automatic&&focusHref)Array.from(next.querySelectorAll('a[href]')).find(el=>el.getAttribute('href')===focusHref)?.focus({preventScroll:true});
            if(push)history.pushState({},'',safeURL(url));
        }catch(error){if(error.name!=='AbortError'&&seq===panelSeq){markOffline('دریافت ناموفق');if(!automatic)message($('sf-request-error'),error.message);}}
        finally{if(seq===panelSeq){refreshPending=false;$('sf-panel')?.removeAttribute('aria-busy');}}
    }
    function refresh(automatic=true){const panel=$('sf-panel');if(panel)navigate(panel.dataset.sfRefreshUrl||location.href,{automatic});}
    async function open(url,target=null){
        if(!drawer||!body)return;hideTooltip();drawerController?.abort();drawerController=new AbortController();const seq=++drawerSeq;
        if(!drawer.open){opener=target instanceof Element?target:document.activeElement;drawer.showModal();window.jalaliDatepicker?.hide();window.jalaliDatepicker?.updateOptions({container:'#sf-drawer'});document.querySelectorAll('jdp-container,jdp-overlay').forEach(el=>{if(!drawer.contains(el))drawer.append(el);});drawer.querySelector('[data-sf-close]').focus();}
        body.replaceChildren();const loading=document.createElement('p');loading.className='sf-empty';loading.textContent='در حال دریافت جزئیات…';body.append(loading);
        try{
            const content=await fragment(url,'[data-sf-fragment]',drawerController.signal);
            if(seq!==drawerSeq||!drawer.open)return;
            body.replaceChildren(content);body.scrollTop=0;drawer.scrollTop=0;initPickers(body);
        } catch (error) {
            if (error.name === 'AbortError' || seq !== drawerSeq || !drawer.open) return;
            loading.textContent = error.message;
        }
    }
    function close(){if(drawer?.open)drawer.close();}
    drawer?.addEventListener('close',()=>{window.jalaliDatepicker?.hide();window.jalaliDatepicker?.updateOptions({container:'body'});drawer.querySelectorAll('jdp-container,jdp-overlay').forEach(el=>document.body.append(el));drawerController?.abort();drawerSeq++;body.replaceChildren();if(opener?.isConnected)opener.focus({preventScroll:true});opener=null;});
    drawer?.addEventListener('cancel',e=>{if(body.querySelector('[data-busy="true"]'))e.preventDefault();});
    // Existing customer-followups.js owns all writes, validation messages and duplicate-submit protection.
    document.addEventListener('customer-followup-saved',()=>{
        if(drawer?.open){close();refresh(false);}
        else if(root.querySelector('[data-sf-standalone]'))location.reload();
        else refresh(false);
    });
    const modified=e=>e.ctrlKey||e.metaKey||e.shiftKey||e.altKey||e.button!==0;
    root.addEventListener('click',e=>{
        if(!(e.target instanceof Element))return;
        if(e.target.closest('[data-sf-close]')){if(!body.querySelector('[data-busy="true"]'))close();return;}
        if(e.target.closest('[data-sf-refresh]')){refresh(false);return;}
        const link=e.target.closest('[data-sf-open],[data-sf-nav]');if(!link||modified(e))return;
        const href=link.getAttribute('href');if(!href)return;e.preventDefault();
        if(link.hasAttribute('data-sf-open'))open(href,link);else navigate(href,{push:true});
    });
    root.addEventListener('submit',e=>{
        const form=e.target.closest('[data-sf-filter]');if(!form)return;e.preventDefault();
        const url=safeURL(form.action);url.search=new URLSearchParams(new FormData(form)).toString();navigate(url,{push:true});
    });
    root.addEventListener('input',e=>{if(e.target.closest('[data-sf-filter]'))dirtyFilter=true;});
    root.addEventListener('change',e=>{
        if(e.target.closest('[data-sf-filter]'))dirtyFilter=true;
        if(e.target.matches('[data-sf-period]')){const custom=e.target.form.querySelector('[data-sf-custom]');custom.hidden=e.target.value!=='custom';custom.querySelectorAll('input').forEach(input=>input.required=!custom.hidden);}
    });
    window.addEventListener('popstate',()=>{if($('sf-panel'))navigate(location.href);});
    window.addEventListener('offline',()=>markOffline('قطع ارتباط'));
    window.addEventListener('online',()=>refresh(true));
    document.addEventListener('visibilitychange',()=>{if(!document.hidden)refresh(true);});
    if($('sf-panel'))window.setInterval(()=>refresh(true),45000);
    // Search only the server-authorized customers; never render returned text as HTML.
    function initPickers(scope){
        scope.querySelectorAll('[data-sf-customer-picker]').forEach(picker=>{
            if(picker.dataset.ready)return;picker.dataset.ready='true';
            const search=picker.querySelector('[data-sf-customer-search]'),select=picker.querySelector('[data-sf-customer-select]'),status=picker.querySelector('[data-sf-customer-status]');let controller,serial=0,timer;
            async function load(){controller?.abort();controller=new AbortController();const current=++serial;const url=safeURL(picker.dataset.url);url.searchParams.set('q',search.value.trim());status.textContent='در حال جستجو…';
                try{const response=await fetch(url,{headers:{Accept:'application/json'},credentials:'same-origin',signal:controller.signal,cache:'no-store'});if(!response.ok||response.redirected)throw Error('دریافت مشتریان انجام نشد.');const result=await response.json();if(current!==serial||!picker.isConnected)return;
                    const selected=select.value,old=select.selectedOptions[0];select.replaceChildren(new Option('انتخاب مشتری',''));for(const customer of result.customers||[])select.add(new Option(customer.name,String(customer.id)));
                    if(selected){if(!Array.from(select.options).some(o=>o.value===selected)&&old)select.add(new Option(old.text,selected));select.value=selected;}
                    status.textContent=result.customers?.length?'حداکثر ۵۰ نتیجه؛ برای یافتن مشتری دیگر جستجو کنید.':'مشتری مجازی با این جستجو یافت نشد.';
                }catch(error){if(error.name!=='AbortError'&&current===serial)status.textContent='ارتباط برقرار نیست؛ دوباره جستجو کنید.';}
            }
            search.addEventListener('input',()=>{clearTimeout(timer);timer=setTimeout(load,300);});load();
        });
    }
    initPickers(root);
    // Tooltips contain only nonzero data. The clicked link is the exact server query for the segment.
    function element(tag,className,text){const el=document.createElement(tag);if(className)el.className=className;if(text!==undefined)el.textContent=text;return el;}
    function hideTooltip(){if(tip)tip.hidden=true;if(tooltipTarget)tooltipTarget.removeAttribute('aria-describedby');tooltipTarget=null;}
    function positionTooltip(target){if(!tip||tip.hidden)return;const rect=target.getBoundingClientRect(),width=tip.offsetWidth,height=tip.offsetHeight;const left=Math.max(8,Math.min(innerWidth-width-8,rect.left+(rect.width-width)/2));let top=rect.top-height-8;if(top<8)top=rect.bottom+8;if(top+height>innerHeight-8)top=Math.max(8,innerHeight-height-8);tip.style.left=left+'px';tip.style.top=top+'px';}
    function showTooltip(target){if(!tip||drawer?.open)return;let data;try{data=JSON.parse(target.dataset.sfTip);}catch{return;}hideTooltip();tooltipTarget=target;target.setAttribute('aria-describedby','sf-tooltip');tip.replaceChildren();
        const header=element('div','sf-tip-heading'),dot=element('i','sf-tip-dot'),titles=element('div');dot.style.setProperty('--sf-color',data.color||'#4278df');titles.append(element('strong','',data.heading||''),element('small','',data.context||''));header.append(dot,titles);tip.append(header);
        const metrics=positive(data.metrics),breakdown=positive(data.breakdown);
        if(metrics.length){const line=element('div','sf-tip-metrics');for(const metric of metrics){const span=element('span');span.append(element('strong','',n(metric.count)),document.createTextNode(' '+metric.label));line.append(span);}tip.append(line);}else tip.append(element('p','sf-tip-share','موردی برای نمایش نیست'));
        if(data.share&&data.share.part>0&&data.share.total>0)tip.append(element('p','sf-tip-share',`${n(percentage(data.share.part,data.share.total))}٪ از ${n(data.share.total)} ${data.share.unit}`));
        if(breakdown.length){const list=element('div','sf-tip-breakdown');for(const row of breakdown){const item=element('div',row.tone||'');item.append(element('span','',row.label),element('strong','',n(row.count)));list.append(item);}tip.append(list);}
        tip.append(element('div','sf-tip-hint','مشاهدهٔ جزئیات با کلیک ←'));tip.hidden=false;positionTooltip(target);
    }
    const chartTarget=el=>el instanceof Element?el.closest('[data-sf-tip]'):null;
    root.addEventListener('pointerover',e=>{const target=chartTarget(e.target);if(target&&target!==chartTarget(e.relatedTarget))showTooltip(target);});
    root.addEventListener('pointerout',e=>{if(chartTarget(e.target)&&chartTarget(e.target)!==chartTarget(e.relatedTarget))hideTooltip();});
    root.addEventListener('focusin',e=>{const target=chartTarget(e.target);if(target)showTooltip(target);});
    root.addEventListener('focusout',e=>{if(chartTarget(e.target))hideTooltip();});
    window.addEventListener('scroll',()=>{if(tooltipTarget?.isConnected&&(tooltipTarget.matches(':hover')||tooltipTarget.matches(':focus-visible')))positionTooltip(tooltipTarget);else hideTooltip();},{capture:true,passive:true});
    window.addEventListener('resize',hideTooltip);document.addEventListener('keydown',e=>{if(e.key==='Escape')hideTooltip();});
    // Dragging proposes a new date only; the existing server-validated reschedule form commits it.
    root.addEventListener('dragstart',e=>{const source=e.target.closest('[data-sf-drag]');if(!source)return;drag={url:source.getAttribute('href'),time:source.dataset.time};e.dataTransfer.effectAllowed='move';e.dataTransfer.setData('text/plain','sales-followup');hideTooltip();});
    root.addEventListener('dragover',e=>{const target=e.target.closest('[data-sf-drop-date]');if(drag&&target){e.preventDefault();e.dataTransfer.dropEffect='move';target.classList.add('sf-drop-target');}});
    root.addEventListener('dragleave',e=>{const target=e.target.closest('[data-sf-drop-date]');if(target&&!target.contains(e.relatedTarget))target.classList.remove('sf-drop-target');});
    function clearDrag(){drag=null;root.querySelectorAll('.sf-drop-target').forEach(x=>x.classList.remove('sf-drop-target'));}
    root.addEventListener('drop',e=>{const target=e.target.closest('[data-sf-drop-date]');if(!target||!drag)return;e.preventDefault();const url=safeURL(drag.url);url.searchParams.set('new_date',target.dataset.sfDropDate);url.searchParams.set('new_time',target.dataset.sfDropTime||drag.time);clearDrag();open(url.href);});
    root.addEventListener('dragend',clearDrag);
})();
