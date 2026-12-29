@extends('sales-credit.base')
@section('title', 'مشتریان دایموند')

@push('styles')
<style>
.dc-list{container:diamonds / inline-size;max-width:1220px;margin:auto;--dc-good:#087064;--dc-alert:#b03b31;--dc-attention:#96580b}
[data-bs-theme="dark"] .dc-list{--dc-good:#64d2bf;--dc-alert:#ff9b91;--dc-attention:#f5c074}
.dc-list .dc-accounts .dc-good{color:var(--dc-good)}.dc-list .cc-caption.dc-alert,.dc-list .dc-alert{color:var(--dc-alert)}.dc-list .cc-caption.dc-attention,.dc-list .dc-attention{color:var(--dc-attention)}
.dc-list .dc-toolbar,.dc-list .dc-time,.dc-list .dc-open,.dc-list .dc-split{display:flex;align-items:center;gap:8px}
.dc-list .dc-refresh,.dc-list .dc-edit,.dc-list .dc-remove{padding:8px;line-height:1;border:1px solid var(--cc-line);color:var(--cc-muted)}
.dc-list :is(.dc-refresh,.dc-edit):hover{background:var(--cc-tint);color:var(--bs-link-color)}
.dc-list .dc-open{padding:7px 10px;color:var(--bs-link-color);background:var(--cc-tint);border:1px solid var(--cc-line)}
.dc-list .dc-open:hover{border-color:currentColor}
.dc-list .dc-money{display:inline-flex;padding:3px;border:1px solid var(--cc-line);background:var(--cc-surface);border-radius:10px}
.dc-list .dc-money button{padding:5px 12px;border:0;border-radius:7px;background:none;color:var(--cc-muted);font-size:.84rem;font-weight:600}
.dc-list .dc-money button[aria-pressed=true]{color:var(--bs-link-color);background:color-mix(in srgb,var(--bs-link-color) 9%,var(--cc-surface))}
.dc-totals{display:flex;flex-wrap:wrap;gap:8px 0;align-items:center;padding:17px 20px;font-size:.86rem;color:var(--cc-muted);background:color-mix(in srgb,var(--dc-good) 5%,var(--cc-surface))}
.dc-totals div{display:flex;align-items:center;gap:10px;flex-wrap:wrap}
.dc-totals div+div{padding-inline-start:24px;margin-inline-start:24px;border-inline-start:1px solid var(--cc-line)}
.dc-totals strong{font-size:1.04rem;color:var(--bs-body-color)}.dc-totals .dc-unit{margin-inline-start:auto}
.dc-list .dc-accounts td{font-variant-numeric:tabular-nums}
.dc-list .dc-accounts th{white-space:nowrap}
.dc-list .dc-dialog.dc-details{width:min(540px,calc(100% - 24px));text-align:right}
.dc-list .dc-details .cc-heading{position:sticky;top:0;z-index:1}
.dc-list .dc-details small{color:var(--cc-muted);font-size:.81rem}
.dc-details .dc-pair,.dc-details .dc-cheque{display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:3px 14px;padding:4px 0}
.dc-details .dc-cheque{padding:9px 0;border-top:1px solid var(--cc-line);font-size:.86rem}
.dc-details .dc-cheque:last-child{padding-bottom:0}
.dc-details .dc-cheque>div:last-child{text-align:left}
.dc-details .dc-split{padding:8px 0 12px;font-size:.84rem;justify-content:space-between;flex-wrap:wrap;color:var(--cc-muted)}
.dc-details .cc-note{margin:6px 0 9px}
.dc-list .dc-accounts :is(td,th){padding:13px clamp(9px,1vw,17px)}
.dc-list .dc-accounts td:last-child{width:1%}
.dc-list .dc-accounts td:first-child{min-width:170px}
.dc-list .dc-accounts td:last-child .dc-actions .btn,.dc-list .dc-accounts td:last-child .dc-details .dc-x{width:auto}
.dc-list .dc-accounts .dc-actions{flex-wrap:nowrap}
@media(min-width:851px) and (max-width:1260px){
    .dc-list .dc-accounts :is(th,td){padding:12px 8px}
    .dc-list .dc-actions{gap:4px}
    .dc-list .dc-open svg{display:none}
}
@container diamonds (max-width:850px){
    .dc-list .dc-accounts thead{display:none}
    .dc-list .dc-accounts tr{display:block;padding:14px 16px;border-top:1px solid var(--cc-line)}
    .dc-list .dc-accounts td{display:flex;align-items:center;justify-content:space-between;gap:3px 10px;flex-wrap:wrap;border:0}
    .dc-list .dc-accounts td[data-label]::before{content:attr(data-label);font-size:.82rem;color:var(--cc-muted)}
    .dc-list .dc-accounts td:last-child .btn{width:auto}
    .dc-list .dc-accounts,.dc-list .dc-accounts tbody{display:block}
    .dc-list .dc-accounts td{padding:5px 0}
    .dc-list .dc-accounts td:last-child{width:auto;margin-top:6px}
    .dc-list .dc-accounts [data-label]>div{text-align:left}
    .dc-list .dc-accounts .dc-actions{width:100%;justify-content:flex-start}
    .dc-list .dc-accounts .dc-actions .dc-open{margin-inline-end:auto;justify-content:center}
    .dc-list .dc-totals{display:grid;grid-template-columns:1fr auto;gap:8px;padding:12px 16px}
    .dc-list .dc-totals div+div{border:0;margin:0;padding:0;grid-column:1/-1;justify-content:space-between}
    .dc-list .dc-totals .dc-unit{grid-row:1;grid-column:2}
    .dc-list .dc-toolbar{width:100%;justify-content:space-between}
    .dc-list .dc-toolbar .dc-add{margin-inline-start:auto}
    .dc-list .dc-accounts td:last-child .dc-actions .btn,.dc-list .dc-accounts .dc-details .btn.dc-x{flex:0 0 auto;width:auto}
    .dc-list .dc-accounts .dc-details .cc-heading{flex-wrap:nowrap}
    .dc-list .dc-accounts .dc-details .cc-block{padding:15px}
}

.dc-list .dc-add{display:inline-flex;align-items:center;gap:8px}
.dc-list .dc-add svg{flex:none}
.dc-list .dc-empty{padding:clamp(44px,9vw,92px) 20px;text-align:center}
.dc-empty svg{display:block;margin:0 auto 20px;color:#17807c}
.dc-empty .cc-note{margin-top:8px}
.dc-list .dc-actions{display:flex;align-items:center;gap:8px;justify-content:flex-end}

.dc-list .dc-remove:hover{color:var(--bs-danger);border-color:currentColor}
.dc-list .cc-table .dc-actions .btn{width:auto}
.dc-list .cc-table th:last-child{text-align:left}
.dc-list .cc-table strong,.dc-list .cc-caption{overflow-wrap:anywhere}
.dc-list .dc-dialog{color:inherit;background:var(--cc-surface);border:1px solid var(--cc-line);border-radius:16px;box-shadow:0 18px 70px #102f4929;width:min(490px,calc(100% - 28px));max-height:85dvh;margin:auto;padding:0;overscroll-behavior:contain}
.dc-dialog::backdrop{background:rgb(10 35 58 / .34)}
.dc-dialog .cc-row{gap:10px}
.dc-dialog .dc-x{padding:6px;line-height:1;color:var(--cc-muted)}
.dc-dialog input[type=search]{width:100%;margin-top:10px}
.dc-dialog .dc-results{max-height:min(350px,43dvh);overflow-y:auto;margin-top:8px}
.dc-results a{display:flex;justify-content:space-between;align-items:center;gap:12px;padding:13px 10px;color:inherit;text-decoration:none;border-bottom:1px solid var(--cc-line);border-radius:8px}
.dc-results a:last-child{border-bottom:0}
.dc-results a:is(:hover,:focus-visible){background:var(--cc-tint);outline-offset:-2px}
.dc-results a strong{display:block;overflow-wrap:anywhere}
.dc-results a>span:last-child{color:var(--bs-link-color);font-size:.84rem;font-weight:650;flex:none}
.dc-dialog p{overflow-wrap:anywhere}
@media(max-width:600px){
    .dc-list .cc-head h1{font-size:1.16rem}
    .dc-list .dc-add{padding:10px 12px}
    .dc-list .cc-table td:last-child{justify-content:flex-end}
    .dc-list .dc-actions{width:100%}

}
</style>
@endpush

@section('credit-body')
<div class="dc-list">
    <header class="cc-head">
        <div>
            <h1>مشتریان دایموند</h1>
            <p class="cc-note dc-time"><span id="dc-time" role="status">به‌روزرسانی {{ \App\Support\SalesActivityFormat::fa($updatedAt->format('H:i')) }}</span></p>
        </div>
        <div class="dc-toolbar">
            <div class="dc-money" role="group" aria-label="واحد مبالغ">
                <button type="button" data-currency="toman" aria-pressed="true">تومان</button>
                <button type="button" data-currency="rial" aria-pressed="false">ریال</button>
            </div>
            <button type="button" class="btn dc-refresh" aria-label="به‌روزرسانی گزارش" title="به‌روزرسانی گزارش">
                <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M20 5v5h-5M4 19v-5h5M4 9a8.4 8.4 0 0 1 16-1l.1 2M20 15a8.4 8.4 0 0 1-16 1l-.1-2"/></svg>
            </button>
            <button type="button" class="btn cc-main dc-add" id="diamond-add" aria-haspopup="dialog" aria-controls="diamond-picker">
                <svg width="18" height="18" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" viewBox="0 0 24 24" aria-hidden="true"><path d="M12 5v14M5 12h14"/></svg>
                افزودن مشتری
            </button>
        </div>
    </header>
    @include('sales-credit.report')
    <dialog class="dc-dialog" id="diamond-picker" aria-labelledby="diamond-picker-title">
        <div class="cc-block cc-row cc-heading">
            <h2 id="diamond-picker-title">افزودن مشتری دایموند</h2>
            <button type="button" class="btn dc-x" aria-label="بستن" data-close>
                <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><path d="m6 6 12 12M6 18 18 6"/></svg>
            </button>
        </div>
        <div class="cc-block">
            <label for="diamond-query">شماره تماس یا نام مشتری</label>
            <input id="diamond-query" type="search" class="form-control" autocomplete="off" autofocus maxlength="120" placeholder="نام یا شماره تماس را بنویسید" aria-describedby="diamond-status">
            <p class="cc-note mt-2" id="diamond-status" role="status">حداقل ۴ رقم از شماره یا ۲ حرف از نام را وارد کنید.</p>
            <div id="diamond-results" class="dc-results"></div>
        </div>
    </dialog>
    <dialog class="dc-dialog" id="diamond-remove" aria-labelledby="diamond-remove-title">
        <form class="cc-block" method="POST">
            @csrf
            @method('PUT')
            <input type="hidden" name="allowed" value="0">
            <input type="hidden" name="version">
            <input type="hidden" name="revision">
            <h2 id="diamond-remove-title">لغو عضویت دایموند</h2>
            <p class="mt-3 mb-2">مجوز فروش حساب‌باز برای <strong id="diamond-remove-name"></strong> لغو شود؟</p>
            <p class="cc-note mb-4">فاکتورهای صادرشده و ماندهٔ حساب تغییر نمی‌کنند. سفارش‌های حساب‌باز در جریان به بررسی دوباره نیاز دارند.</p>
            <div class="cc-row">
                <button type="button" class="btn btn-outline-secondary" autofocus data-close>انصراف</button>
                <button type="submit" class="btn btn-danger">لغو عضویت</button>
            </div>
        </form>
    </dialog>
</div>
@endsection
@push('scripts')
<script>
(() => {
    const picker = document.getElementById('diamond-picker');
    const query = document.getElementById('diamond-query');
    const results = document.getElementById('diamond-results');
    const status = document.getElementById('diamond-status');
    const hint = status.textContent;
    const fa = value => String(value).replace(/\d/g, d => '۰۱۲۳۴۵۶۷۸۹'[d]);
    let timer, controller;
    const clear = () => {
        clearTimeout(timer);
        controller?.abort();
        results.replaceChildren();
        status.textContent = hint;
    };
    function openPicker() {
        query.value = '';
        picker.showModal();
        query.focus();
    }
    function resultLink(customer) {
        const link = document.createElement('a');
        link.href = customer.url;
        const description = document.createElement('span');
        const name = document.createElement('strong');
        name.textContent = fa(customer.name || 'بدون نام');
        const caption = document.createElement('span');
        caption.className = 'cc-caption';
        caption.textContent = 'کد ' + fa(customer.id);
        if (customer.mobile) {
            const mobile = document.createElement('bdi');
            mobile.dir = 'ltr';
            mobile.textContent = fa(customer.mobile);
            caption.append(' · ', mobile);
        }
        description.append(name, caption);
        const action = document.createElement('span');
        action.textContent = customer.member ? 'عضو است · ویرایش' : 'انتخاب';
        link.append(description, action);
        return link;
    }
    query.addEventListener('input', () => {
        clear();
        const q = query.value.trim();
        if ((q.match(/\p{L}/gu) || []).length < 2 && (q.match(/\p{Nd}/gu) || []).length < 4) return;
        status.textContent = 'در حال جست‌وجو…';
        controller = new AbortController();
        const {signal} = controller;
        timer = setTimeout(async () => {
            try {
                const url = new URL(@json(route('sales-credit.search')));
                url.searchParams.set('q', q);
                const response = await fetch(url, {headers: {'Accept': 'application/json'}, cache:'no-store', signal});
                if (!response.ok) throw new Error();
                const data = await response.json();
                if (signal.aborted) return;
                results.replaceChildren(...data.results.map(resultLink));
                status.textContent = data.results.length === 0 ? 'مشتری فعالی پیدا نشد.' :
                    data.results.length === 12 ? 'برای نتیجهٔ دقیق‌تر، نام یا شمارهٔ کامل را وارد کنید.' : 'مشتری را انتخاب کنید.';
                results.scrollTop = 0;
            } catch (error) {
                if (!signal.aborted) status.textContent = 'جست‌وجو انجام نشد. دوباره تلاش کنید.';
            }
        }, 250);
    });
    query.addEventListener('keydown', event => {
        if (event.key === 'Enter' && results.childElementCount === 1) results.firstElementChild.click();
    });
    document.getElementById('diamond-add').addEventListener('click', openPicker);
    picker.addEventListener('close', clear);
    const root = document.querySelector('.dc-list');
    const removeDialog = document.getElementById('diamond-remove');
    const stamp = document.getElementById('dc-time');
    const refresh = root.querySelector('.dc-refresh');
    let report = document.getElementById('diamond-report');
    let unit = 'toman';
    function currency(value) {
        unit = value;
        root.querySelectorAll('[data-currency]').forEach(button =>
            button.setAttribute('aria-pressed', String(button.dataset.currency === value)));
        report.querySelectorAll('[data-unit-label]').forEach(label =>
            label.textContent = value === 'rial' ? 'ریال' : 'تومان');
        report.querySelectorAll('[data-rial]').forEach(amount => amount.textContent = amount.dataset[value]);
    }
    root.addEventListener('click', event => {
        const button = event.target.closest('button');
        if (!button) return;
        if (button.hasAttribute('data-close')) return button.closest('dialog').close();
        if (button.dataset.currency) return currency(button.dataset.currency);
        if (button.classList.contains('dc-open')) return document.getElementById(button.getAttribute('aria-controls')).showModal();
        if (!button.classList.contains('dc-remove')) return;
        const {name, url, version, revision} = button.dataset;
        const form = removeDialog.querySelector('form');
        form.action = url;
        form.elements.version.value = version;
        form.elements.revision.value = revision;
        document.getElementById('diamond-remove-name').textContent = name;
        removeDialog.showModal();
    });

    const busy = () => document.hidden || root.querySelector('dialog[open]');
    let lastRead = Date.now();
    async function reload() {
        if (refresh.disabled || busy()) return;
        refresh.disabled = true;
        const abort = new AbortController();
        const timeout = setTimeout(() => abort.abort(), 15000);
        try {
            const response = await fetch(location.href, {
                cache: 'no-store', headers: {'X-Diamond-Report':'1', 'X-Requested-With':'XMLHttpRequest'}, signal:abort.signal,
            });
            if (response.redirected || [401,403,419].includes(response.status)) {
                report.replaceChildren();
                location.reload();
                return;
            }
            if (!response.ok) throw new Error();
            const fragment = new DOMParser().parseFromString(await response.text(), 'text/html');
            const next = fragment.getElementById('diamond-report');
            if (!next?.dataset.updated) throw new Error();
            if (busy()) return;
            const focused = document.activeElement;
            const member = focused.closest('[data-member]')?.dataset.member;
            const action = ['dc-open','dc-edit','dc-remove'].find(name => focused.classList.contains(name));
            report.replaceWith(next);
            report = next;
            currency(unit);
            if (member && action) {
                report.querySelector('[data-member="' + member + '"] .' + action)?.focus({preventScroll:true});
            }
            lastRead = Date.now();
            stamp.classList.remove('dc-alert');
            stamp.textContent = 'به‌روزرسانی ' + report.dataset.updated;
        } catch {
            stamp.classList.add('dc-alert');
            stamp.textContent = 'به‌روزرسانی ناموفق · آخرین دریافت ' + report.dataset.updated;
        } finally {
            clearTimeout(timeout);
            refresh.disabled = false;
        }
    }
    refresh.addEventListener('click', reload);
    setInterval(() => reload(), 60000);
    document.addEventListener('visibilitychange', () => {
        if (!document.hidden && Date.now() - lastRead >= 60000) reload();
    });
    window.addEventListener('pageshow', event => { if (event.persisted) reload(); });
    @if(request()->boolean('add')) openPicker(); @endif
})();
</script>
@endpush
