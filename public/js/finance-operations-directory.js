(() => {
    'use strict';
    const root=document.getElementById('finance-operations-directory');
    if(!root)return;
    const dialog=document.getElementById('fop-dialog');let opener=null;
    const intros=[...root.querySelectorAll('[data-tool-intro]')];
    function open(title,paragraphs){
        opener=document.activeElement;document.getElementById('fop-dialog-title').textContent=title;
        const body=document.getElementById('fop-dialog-body');body.replaceChildren();
        paragraphs.forEach(text=>{const p=document.createElement('p');p.textContent=text;body.append(p);});
        dialog.showModal();
    }
    intros.forEach(button=>button.addEventListener('click',()=>open(button.dataset.toolIntro,[button.dataset.introText])));
    document.getElementById('fop-help-open').addEventListener('click',()=>open('کدام ابزار را باز کنیم؟',intros.map(b=>`${b.dataset.toolIntro}: ${b.dataset.introText}`)));
    document.getElementById('fop-dialog-close').addEventListener('click',()=>dialog.close());
    dialog.addEventListener('close',()=>opener?.focus());
})();
