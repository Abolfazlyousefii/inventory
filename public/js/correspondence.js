(() => {
    'use strict';
    const normalize = value => value.toLowerCase().replace(/ي/g, 'ی').replace(/ك/g, 'ک').trim();
    const number = new Intl.NumberFormat('fa-IR');
    document.querySelectorAll('[data-co-picker]').forEach(picker => {
        const search = picker.querySelector('[data-co-person-search]');
        const people = [...picker.querySelectorAll('[data-co-person]')];
        const inputs = people.map(person => person.querySelector('input'));
        const updateCount = () => {
            picker.querySelector('[data-co-count]').textContent = `${number.format(inputs.filter(input => input.checked).length)} نفر انتخاب شده`;
        };
        search.addEventListener('input', () => {
            const query = normalize(search.value);
            people.forEach(person => { person.hidden = !normalize(person.textContent).includes(query); });
        });
        picker.querySelector('[data-co-select-all]').addEventListener('click', () => {
            people.filter(person => !person.hidden).forEach(person => { person.querySelector('input').checked = true; });
            updateCount();
        });
        picker.querySelector('[data-co-clear]').addEventListener('click', () => {
            inputs.forEach(input => { input.checked = false; });
            updateCount();
        });
        picker.addEventListener('change', updateCount);
        updateCount();
    });
    document.querySelectorAll('[data-co-files]').forEach(input => {
        input.addEventListener('change', () => {
            const list = input.closest('.co-attachment-editor').querySelector('[data-co-file-list]');
            list.replaceChildren();
            const files = [...input.files];
            const invalid = files.length > 10 || files.some(file => file.size > 20 * 1024 * 1024);
            input.setCustomValidity(invalid ? 'حداکثر ۱۰ فایل و هر فایل تا ۲۰ مگابایت مجاز است.' : '');
            files.forEach(file => {
                const entry = document.createElement('div');
                entry.className = 'co-file';
                entry.textContent = `${file.name} · ${number.format(Math.ceil(file.size / 1024))} KB`;
                list.append(entry);
            });
        });
    });
    document.querySelectorAll('[data-co-compose]').forEach(form => {
        form.addEventListener('submit', event => {
            if (!event.submitter?.matches('[data-co-send]')) return;
            const fields = [...form.querySelectorAll('[data-co-required]')];
            const blank = fields.find(field => !field.value.trim());
            if (blank) {
                event.preventDefault();
                blank.setCustomValidity('این فیلد برای ارسال رسمی الزامی است.');
                blank.reportValidity();
                blank.addEventListener('input', () => blank.setCustomValidity(''), {once:true});
                return;
            }
            const recipients = [...form.querySelectorAll('input[name="to[]"]')];
            const cc = [...form.querySelectorAll('input[name="cc[]"]:checked')];
            const selected = recipients.filter(input => input.checked || (input.type === 'hidden' && input.hasAttribute('data-co-fixed-recipient')));
            if (event.submitter.value === 'send' && (!selected.length || cc.some(input => selected.some(to => to.value === input.value)))) {
                event.preventDefault();
                window.alert(!selected.length ? 'حداقل یک گیرنده اصلی انتخاب کنید.' : 'یک شخص نمی‌تواند هم گیرنده اصلی و هم رونوشت باشد.');
                const target = !selected.length ? recipients[0] : cc.find(input => selected.some(to => to.value === input.value));
                const picker = target?.closest('details');
                if (picker) picker.open = true;
                target?.focus();
            }
        });
    });
    document.querySelectorAll('[data-co-confirm]').forEach(form => {
        form.addEventListener('submit', event => {
            if (!window.confirm(form.dataset.coConfirm)) event.preventDefault();
        });
    });
    const revealHash = () => {
        const id = window.location.hash.slice(1);
        if (!id.startsWith('referral-')) return;
        const target = document.getElementById(id);
        if (!target || !target.closest('.co-detail')) return;
        for (let parent = target.parentElement; parent; parent = parent.parentElement) {
            if (parent.tagName === 'DETAILS') parent.open = true;
        }
        target.scrollIntoView({block: 'start'});
    };
    window.addEventListener('hashchange', revealHash);
    revealHash();
    document.querySelectorAll('[data-co-print]').forEach(button => button.addEventListener('click', () => window.print()));
})();
