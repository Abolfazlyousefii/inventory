(() => {
    'use strict';
    const root=document.getElementById('finance-report-directory');
    if(!root)return;
    const cards=[...root.querySelectorAll('[data-report-key]')];
    const $=id=>document.getElementById(id);
    const key=root.dataset.storageKey;
    let saved=new Set(),view='grid',onlySaved=false,opener=null;
    try{
        const stored=JSON.parse(localStorage.getItem(key)||'{}');
        saved=new Set((Array.isArray(stored.saved)?stored.saved:[]).filter(k=>cards.some(c=>c.dataset.reportKey===k)));
        view=stored.view==='list'?'list':'grid';
    }catch(_){/* Browser storage is optional. */}
    const normalize=s=>s.replace(/ي/g,'ی').replace(/ك/g,'ک').replace(/[\u200c\u200f]/g,' ').replace(/\s+/g,' ').trim().toLocaleLowerCase('fa');
    function persist(){try{localStorage.setItem(key,JSON.stringify({saved:[...saved],view}));}catch(_){/* Keep in-memory state when storage is disabled. */}}
    function render(){
        const query=normalize($('frd-search').value);let count=0;
        cards.forEach(card=>{
            const marked=saved.has(card.dataset.reportKey);const b=card.querySelector('[data-save]');b.setAttribute('aria-pressed',String(marked));b.title=marked?'حذف از نشان‌شده‌ها':'افزودن به نشان‌شده‌ها';
            card.hidden=(onlySaved&&!marked)||(query&&!normalize(card.textContent).includes(query));if(!card.hidden)count++;
        });
        $('frd-count').textContent=`${new Intl.NumberFormat('fa-IR').format(count)} گزارش`;
        $('frd-empty').hidden=count>0;$('frd-saved').setAttribute('aria-pressed',String(onlySaved));root.dataset.view=view;
        root.querySelectorAll('[data-frd-view]').forEach(b=>b.setAttribute('aria-pressed',String(b.dataset.frdView===view)));
    }
    root.querySelectorAll('[data-save]').forEach(b=>b.addEventListener('click',()=>{saved.has(b.dataset.save)?saved.delete(b.dataset.save):saved.add(b.dataset.save);persist();render();}));
    root.querySelectorAll('[data-frd-view]').forEach(b=>b.addEventListener('click',()=>{view=b.dataset.frdView;persist();render();}));
    $('frd-saved').addEventListener('click',()=>{onlySaved=!onlySaved;render();});$('frd-search').addEventListener('input',render);
    $('frd-reset').addEventListener('click',()=>{onlySaved=false;$('frd-search').value='';render();$('frd-search').focus();});
    document.addEventListener('keydown',e=>{if(e.key==='/'&&!e.ctrlKey&&!e.metaKey&&!e.altKey&&!e.target.closest('input,textarea,select,[contenteditable=true]')&&!$('frd-dialog').open){e.preventDefault();$('frd-search').focus();}});
    function open(title,paragraphs){opener=document.activeElement;$('frd-dialog-title').textContent=title;const body=$('frd-dialog-body');body.replaceChildren();paragraphs.forEach(t=>{const p=document.createElement('p');p.textContent=t;body.append(p);});$('frd-dialog').showModal();}
    $('frd-help-open').addEventListener('click',()=>open('کدام گزارش را انتخاب کنیم؟',cards.map(c=>`${c.querySelector('h2').textContent}: ${c.querySelector('[data-intro]').dataset.description}`)));
    root.querySelectorAll('[data-intro]').forEach(b=>b.addEventListener('click',()=>open(b.closest('article').querySelector('h2').textContent,[b.dataset.description,'تصویر روی کارت صرفاً شماتیک است؛ برای مشاهدهٔ اطلاعات واقعی، «بازکردن گزارش» را انتخاب کنید.'])));
    $('frd-dialog-close').addEventListener('click',()=>$('frd-dialog').close());$('frd-dialog').addEventListener('close',()=>opener?.focus());
    render();
})();
