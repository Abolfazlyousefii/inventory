(()=>{
    const drawer=document.getElementById('wiqDrawer');
    if(!drawer)return;
    const content=document.getElementById('wiqDrawerContent');
    let controller=null;
    const close=()=>{drawer.classList.remove('open','wiq-drawer-content-ready');drawer.setAttribute('aria-hidden','true');content.innerHTML='';controller?.abort();};
    const bind=()=>{
        content.querySelectorAll('[data-wiq-close]').forEach(btn=>btn.addEventListener('click',close));
        const all=drawer.querySelector('[data-wiq-fill-all]');
        all?.addEventListener('click',()=>{drawer.querySelectorAll('.wiq-qty:not([data-wiq-count])').forEach(input=>{input.value=input.dataset.expected;updateQty(input);});syncReviewNoteRequirement();});
        drawer.querySelectorAll('.wiq-qty').forEach(input=>{updateQty(input);input.addEventListener('input',()=>{updateQty(input);syncReviewNoteRequirement();});});
        drawer.querySelectorAll('select[name*="received_warehouse_id"]').forEach(select=>select.addEventListener('change',syncReviewNoteRequirement));
        drawer.querySelectorAll('input[name*="[note]"]').forEach(input=>input.addEventListener('input',syncReviewNoteRequirement));
        syncReviewNoteRequirement();
        const form=drawer.querySelector('[data-wiq-form]');
        form?.addEventListener('submit',event=>{
            if(form.classList.contains('is-submitting')){event.preventDefault();return;}
            try{
                const rows=[...form.querySelectorAll('[data-wiq-item]')];
                const items=rows.map(row=>{
                    const id=row.querySelector('input[name$="[id]"]');
                    const qty=row.querySelector('.wiq-qty');
                    const warehouse=row.querySelector('select[name*="received_warehouse_id"]');
                    const note=row.querySelector('input[name$="[note]"]');
                    if(!id||!qty||!warehouse)throw new Error('incomplete');
                    return {id:id.value,accepted_quantity:qty.value,received_warehouse_id:warehouse.value,note:note?.value||''};
                });
                if(!items.length||items.length>5000)throw new Error('count');
                const setHidden=(name,value)=>{
                    let input=form.querySelector(`input[name="${name}"]`);
                    if(!input){input=document.createElement('input');input.type='hidden';input.name=name;form.append(input);}
                    input.value=value;
                };
                setHidden('items_payload',JSON.stringify(items));
                setHidden('items_payload_count',String(items.length));
                // Do not send thousands of nested fields alongside the JSON package.
                form.querySelectorAll('[name^="items["]').forEach(input=>{input.disabled=true;});
                form.classList.add('is-submitting');
                const btn=form.querySelector('[data-wiq-submit]');
                if(btn){btn.disabled=true;btn.textContent='در حال ثبت...';}
            }catch(error){event.preventDefault();window.alert('اطلاعات اقلام رسید کامل نیست؛ صفحه را تازه کنید و دوباره بررسی کنید.');}
        });
    };
    const uncounted=input=>input.hasAttribute('data-wiq-count')&&input.value==='';
    const countDiffers=input=>!uncounted(input)&&Number(input.value||0)!==Number(input.dataset.expected||0);
    const syncReviewNoteRequirement=()=>{
        const note=content.querySelector('[data-wiq-review-note]');
        if(!note)return;
        const qtyMismatch=[...content.querySelectorAll('.wiq-qty')].some(countDiffers);
        const warehouseMismatch=[...content.querySelectorAll('[data-wiq-item] select[name*="received_warehouse_id"]')].some(select=>{
            const row=select.closest('[data-wiq-item]');
            const suggested=row?.dataset.suggestedWarehouseId;
            return suggested && String(select.value)!==String(suggested);
        });
        const unexplained=[...content.querySelectorAll('[data-wiq-item]')].some(row=>{
            const qty=row.querySelector('.wiq-qty');
            const destination=row.querySelector('select[name*="received_warehouse_id"]');
            const itemNote=row.querySelector('input[name*="[note]"]');
            const mismatch=(qty&&countDiffers(qty))||(destination&&row.dataset.suggestedWarehouseId&&String(destination.value)!==String(row.dataset.suggestedWarehouseId));
            return mismatch&&!String(itemNote?.value||'').trim();
        });
        note.required=unexplained;
        content.querySelector('[data-wiq-warning]')?.classList.toggle('d-none',!qtyMismatch);
    };
    const updateQty=input=>{
        const expected=Number(input.dataset.expected||0);let value=Number(input.value||0);
        if(value<0&&!input.hasAttribute('data-wiq-count')){value=0;input.value='0'}
        const diff=input.parentElement.querySelector('.wiq-qty-diff');
        const badge=input.closest('[data-wiq-item]')?.querySelector('[data-wiq-difference]');
        if(uncounted(input)){
            input.classList.remove('is-diff');
            if(diff)diff.textContent='';
            if(badge){
                badge.textContent='شمارش نشده';
                badge.classList.remove('wiq-badge-discrepancy','wiq-badge-received');
                badge.classList.add('wiq-badge-pending');
            }
            return;
        }
        const difference=value-expected;
        input.classList.toggle('is-diff',difference!==0);
        if(diff)diff.textContent=difference===0?'بدون مغایرت':difference<0?`${Math.abs(difference).toLocaleString('fa-IR')} عدد کسری`:`${difference.toLocaleString('fa-IR')} عدد اضافه`;
        if(badge){
            badge.textContent=difference===0?'بدون مغایرت':difference<0?`کسری ${Math.abs(difference).toLocaleString('fa-IR')}`:`اضافه ${difference.toLocaleString('fa-IR')}`;
            badge.classList.remove('wiq-badge-discrepancy','wiq-badge-pending','wiq-badge-received');
            badge.classList.add(difference<0?'wiq-badge-discrepancy':difference>0?'wiq-badge-pending':'wiq-badge-received');
        }
    };
    document.addEventListener('click',async e=>{
        const opener=e.target.closest('[data-wiq-open]');
        if(!opener)return;
        e.preventDefault();controller?.abort();controller=new AbortController();
        drawer.classList.add('open');drawer.classList.remove('wiq-drawer-content-ready');drawer.setAttribute('aria-hidden','false');content.innerHTML='';
        try{
            const response=await fetch(opener.dataset.wiqOpen,{headers:{'Accept':'application/json','X-Requested-With':'XMLHttpRequest'},signal:controller.signal});
            if(!response.ok)throw new Error('load');
            const data=await response.json();content.innerHTML=data.html||'';drawer.classList.add('wiq-drawer-content-ready');bind();
        }catch(error){if(error.name==='AbortError')return;content.innerHTML='<div class="p-4 text-danger">دریافت اطلاعات رسید با خطا مواجه شد. صفحه را بروزرسانی و دوباره تلاش کنید.</div>';drawer.classList.add('wiq-drawer-content-ready');}
    });
    drawer.querySelector('.wiq-backdrop')?.addEventListener('click',close);
    document.addEventListener('keydown',e=>{if(e.key==='Escape'&&drawer.classList.contains('open'))close();});
})();
