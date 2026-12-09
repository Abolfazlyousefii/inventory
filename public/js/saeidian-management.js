(() => {
    const root = document.querySelector('.scq');
    const dialog = document.getElementById('entryManageDialog');
    if (!root || !dialog) return;
    const edit = document.getElementById('entryEditForm');
    const status = document.getElementById('entryStatusForm');
    const history = document.getElementById('entryHistory');
    let historyRequest;
    const fieldLabels = {party:'طرف حساب', amount:'مبلغ', effective_date:'موعد', cheque_number:'شماره چک', category:'دسته تعهد', notes:'توضیحات'};
    const describe = value => {
        if (value == null) return '—';
        const labels = {active:'باز', bounced:'برگشتی', settled:'انجام‌شده', cancelled:'لغوشده', salary:'حقوق', insurance:'بیمه', supplier:'تأمین‌کننده', customer:'مشتری', investor:'سرمایه‌گذار', construction:'ساخت و ساز', other:'سایر'};
        if (typeof value !== 'object') return labels[value] || String(value);
        return Object.entries(value).map(([key, val]) => (fieldLabels[key] || key) + ': ' + (val ?? '—')).join(' • ');
    };
    root.addEventListener('click', async event => {
        const button = event.target.closest('[data-entry-action]');
        if (!button) return;
        historyRequest?.abort();
        const entry = JSON.parse(button.closest('[data-manage-entry]').dataset.manageEntry);
        const mode = button.dataset.entryAction;
        edit.hidden = mode !== 'edit'; status.hidden = mode !== 'status'; history.hidden = mode !== 'history';
        document.getElementById('entryManageTitle').textContent = {edit:'ویرایش',status:'تعیین وضعیت',history:'سابقه تغییرات'}[mode];
        document.getElementById('entryManageCaption').textContent = 'ثبت ' + entry.id + ' • ' + entry.party + ' • ' + entry.date;
        document.getElementById('dayDetails').close(); dialog.showModal();
        const base = dialog.dataset.manageBase + '/' + entry.id;
        if (mode === 'edit') {
            edit.reset(); edit.action = base;
            edit.elements.expected_version.value = entry.version;
            for (const [key,value] of Object.entries({party:entry.party,amount:entry.amount,effective_date:entry.date,cheque_number:entry.cheque_number,category:entry.category||'supplier',notes:entry.notes})) {
                edit.elements[key].value = value ?? '';
            }
            for (const [selector,visible] of [['[data-edit-core]',entry.kind!=='deposit'],['[data-edit-number]',entry.kind==='issued'],['[data-edit-category]',entry.kind==='promise']]) {
                edit.querySelectorAll(selector).forEach(label=>{label.hidden=!visible;label.querySelectorAll('input,select').forEach(input=>input.disabled=!visible);});
            }
            edit.querySelector('[name="amount"]').dispatchEvent(new Event('input'));
        } else if (mode === 'status') {
            status.reset(); status.action = base + '/status';
            status.elements.expected_version.value = entry.version; status.elements.expected_status.value = entry.status;
            const options = [];
            if (!entry.source_bounced) options.push(['settled',entry.settlement_label]);
            if (entry.kind !== 'promise') {
                if(entry.status === 'bounced') { if(!entry.source_bounced) options.push(['active','بازگشت به باز']); }
                else options.push(['bounced','برگشتی']);
            }
            options.push(['cancelled','لغو ثبت اشتباه']);
            status.elements.status.replaceChildren(...options.map(([value,label])=>new Option(label,value)));
            status.elements.status.dispatchEvent(new Event('change'));
        } else {
            history.textContent = 'در حال دریافت سابقه…';
            const controller = new AbortController(); historyRequest = controller;
            try {
                const response = await fetch(base+'/history',{signal:controller.signal,credentials:'same-origin',headers:{Accept:'application/json'}});
                if(!response.ok) throw new Error('history');
                const data = await response.json();
                if(controller.signal.aborted) return;
                history.replaceChildren();
                if(!data.items.length)history.textContent='سابقه‌ای برای این مورد ثبت نشده است.';
                for(const item of data.items) {
                    const row=document.createElement('article');row.className='scq-history-row';
                    const heading=document.createElement('strong');heading.textContent=item.description;row.append(heading);
                    const author=document.createElement('p');author.textContent=item.actor+' • '+item.date;row.append(author);
                    if(item.reason){const reason=document.createElement('p');reason.textContent='دلیل: '+item.reason;row.append(reason);}
                    if(item.before!==null){const change=document.createElement('p');change.textContent='قبل: '+describe(item.before)+' | بعد: '+describe(item.after);row.append(change);}
                    history.append(row);
                }
            } catch(error){if(error.name!=='AbortError')history.textContent='دریافت سابقه انجام نشد؛ دوباره تلاش کنید.';}
        }
    });
    status.elements.status.addEventListener('change',()=>{
        const submit=document.getElementById('entryStatusSubmit');
        const cancel=status.elements.status.value==='cancelled';
        submit.className='btn '+(cancel?'btn-danger':'btn-success');submit.textContent=cancel?'لغو با حفظ سابقه':'ثبت وضعیت';
    });
    for(const form of [edit,status]) {
        let submitting=false;
        form.addEventListener('submit',event=>{if(submitting){event.preventDefault();return;}submitting=true;form.querySelector('button[type="submit"],button:not([type])').disabled=true;});
        dialog.addEventListener('close',()=>{submitting=false;form.querySelector('button[type="submit"],button:not([type])').disabled=false;});
    }
    dialog.addEventListener('close',()=>historyRequest?.abort());
})();
