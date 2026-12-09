(() => {
 'use strict';
 const busy=new WeakSet();
 document.addEventListener('click', event=>{
  const button=event.target.closest('[data-leave-reject], [data-leave-cancel]'); if(!button)return;
  const form=button.closest('[data-personnel-decision]'); if(!form||busy.has(form))return;
  const area=form.querySelector('[data-leave-reason]'), toggle=form.querySelector('[data-leave-reject]');
  const cancel=button.hasAttribute('data-leave-cancel');
  area.hidden=cancel||!area.hidden;
  toggle.setAttribute('aria-expanded',String(!area.hidden));
  if(form.classList.contains('notif-decision-actions')){
   form.querySelector('.leave-quick-buttons').hidden=!area.hidden;
   form.querySelector('[data-leave-feedback]').textContent='';
  }
  if(!area.hidden)area.querySelector('textarea').focus();
  else if(cancel){area.querySelector('textarea').value='';toggle.focus();}
 });
 document.addEventListener('submit',async event=>{
  const form=event.target;if(!form.matches('[data-personnel-decision]'))return;
  event.preventDefault();if(busy.has(form))return;
  const action=event.submitter?.value;if(!['approve','reject'].includes(action))return;
  const feedback=form.querySelector('[data-leave-feedback]'), reason=form.querySelector('textarea');
  if(action==='reject'&&!reason.value.trim()){feedback.textContent='علت رد درخواست را بنویسید.';reason.focus();return;}
  const body=new FormData(form);body.set('action',action);
  if(action==='approve')body.delete('body');
  const buttons=[...form.querySelectorAll('button')];busy.add(form);form.setAttribute('aria-busy','true');buttons.forEach(b=>b.disabled=true);feedback.textContent='در حال ثبت تصمیم…';
  try{
   const response=await fetch(form.getAttribute('action'),{method:'POST',credentials:'same-origin',headers:{Accept:'application/json','X-Requested-With':'XMLHttpRequest'},body});
   let data;try{data=await response.json();}catch{throw Error('پاسخ معتبر دریافت نشد؛ پیش از تلاش مجدد فهرست را تازه کنید.');}
   if(!response.ok||!data.ok)throw Error(Object.values(data.errors||{}).flat().join(' ')||data.message||'ثبت تصمیم انجام نشد.');
   form.querySelector('.leave-quick-buttons').hidden=true;form.querySelector('[data-leave-reason]').hidden=true;
   feedback.textContent=action==='approve'?'تأیید این مرحله ثبت شد.':'رد درخواست با توضیح ثبت شد.';
   const readUrl=form.dataset.notificationReadUrl;
   if(readUrl){try{await fetch(readUrl,{method:'POST',credentials:'same-origin',headers:{Accept:'application/json','X-CSRF-TOKEN':body.get('_token'),'X-Requested-With':'XMLHttpRequest'}});}catch{ /* Decision is already committed; notification refresh is independent. */ }}
   document.dispatchEvent(new CustomEvent('personnel-decision-recorded'));
  }catch(error){feedback.textContent=error.message;buttons.forEach(b=>b.disabled=false);}
  finally{busy.delete(form);form.removeAttribute('aria-busy');}
 });
})();
