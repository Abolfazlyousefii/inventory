@extends('sales-credit.base')
@section('title', 'مشتریان دایموند')

@push('styles')
<style>
.dc-list{max-width:1080px;margin:auto}
.dc-list .dc-add{display:inline-flex;align-items:center;gap:8px}
.dc-list .dc-add svg{flex:none}
.dc-list .dc-empty{padding:clamp(44px,9vw,92px) 20px;text-align:center}
.dc-empty svg{display:block;margin:0 auto 20px;color:#17807c}
.dc-empty .cc-note{margin-top:8px}
.dc-list .dc-actions{display:flex;align-items:center;gap:8px;justify-content:flex-end}
.dc-list .dc-remove{padding:8px;color:var(--bs-secondary-color);line-height:1;border:1px solid var(--cc-line)}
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
    .dc-list .dc-actions a{flex:1}
}
</style>
@endpush

@section('credit-body')
@php
    use App\Support\SalesActivityFormat as Fmt;
@endphp
<div class="dc-list">
    <header class="cc-head">
        <div>
            <h1>مشتریان دایموند @if($customers->total())<span class="cc-pill cc-ok">{{ Fmt::number($customers->total()) }} نفر</span>@endif</h1>
            @if($customers->total())<p class="cc-note">فروش حساب‌باز برای اعضای فعال این فهرست مجاز است.</p>@endif
        </div>
        <button type="button" class="btn cc-main dc-add" id="diamond-add" aria-haspopup="dialog" aria-controls="diamond-picker">
            <svg width="18" height="18" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" viewBox="0 0 24 24" aria-hidden="true"><path d="M12 5v14M5 12h14"/></svg>
            افزودن مشتری
        </button>
    </header>
    <section class="cc-panel" aria-label="اعضای دایموند">
        @if($customers->isEmpty())
            <div class="dc-empty">
                <svg width="94" height="84" viewBox="0 0 94 84" fill="none" aria-hidden="true">
                    <circle cx="47" cy="42" r="41" fill="currentColor" opacity=".08"/>
                    <path d="M19 35 33 19h28l14 16-28 30z" fill="currentColor" opacity=".09"/>
                    <path d="M19 35 33 19h28l14 16-28 30zM19 35h56M47 65 36 35l11-16 11 16z" stroke="currentColor" stroke-width="2.3" stroke-linejoin="round"/>
                </svg>
                <h2>هنوز مشتری دایموند ندارید</h2>
                <p class="cc-note">از «افزودن مشتری» نام یا شماره تماس را جست‌وجو کنید و شرایط حساب‌باز را ثبت کنید.</p>
            </div>
        @else
            <table class="cc-table">
                <thead><tr><th>مشتری</th><th>سقف بدهی (ریال)</th><th>نرخ ماهانه</th><th>مدت</th><th>عضویت</th></tr></thead>
                <tbody>
                @foreach($customers as $customer)
                    @php $name = Fmt::fa($customer->display_name ?: $customer->company_name ?: 'بدون نام'); @endphp
                    <tr>
                        <td>
                            <div>
                                <strong>{{ $name }}</strong>
                                @unless($customer->is_active)<span class="cc-pill cc-warn">معلق</span>@endunless
                                <span class="cc-caption">کد {{ Fmt::fa($customer->id) }} @if($customer->mobile) · <bdi dir="ltr">{{ Fmt::fa($customer->mobile) }}</bdi>@endif</span>
                            </div>
                        </td>
                        <td data-label="سقف بدهی (ریال)">
                            <div><bdi>{{ $customer->limit_rial ? Fmt::number($customer->limit_rial) : 'تعیین نشده' }}</bdi>
                            @if($customer->group_name)<span class="cc-caption">مشترک · {{ Fmt::fa($customer->group_name) }}</span>@endif</div>
                        </td>
                        <td data-label="نرخ ماهانه">{{ $customer->rate ? Fmt::fa((float)$customer->rate).'٪' : 'بدون کارمزد' }}</td>
                        <td data-label="مدت">{{ $customer->months ? Fmt::number($customer->months).' ماه' : '—' }}</td>
                        <td>
                            <div class="dc-actions">
                                <a class="btn btn-outline-primary" href="{{ route('sales-credit.edit', $customer) }}">ویرایش</a>
                                <button type="button" class="btn dc-remove" aria-label="لغو عضویت {{ $name }}" title="لغو عضویت دایموند"
                                    data-name="{{ $name }}" data-version="{{ $customer->version }}" data-revision="{{ $customer->revision ?? 0 }}"
                                    data-url="{{ route('sales-credit.update', $customer) }}" aria-haspopup="dialog">
                                    <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" aria-hidden="true"><circle cx="12" cy="12" r="9"/><path d="M8 12h8"/></svg>
                                </button>
                            </div>
                        </td>
                    </tr>
                @endforeach
                </tbody>
            </table>
            @if($customers->hasPages())<div class="cc-block">{{ $customers->links() }}</div>@endif
        @endif
    </section>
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
    document.querySelectorAll('.dc-list [data-close]').forEach(button =>
        button.addEventListener('click', () => button.closest('dialog').close()));
    const dialog = document.getElementById('diamond-remove');
    const form = dialog.querySelector('form');
    document.querySelectorAll('.dc-remove').forEach(button => button.addEventListener('click', () => {
        const {name, url, version, revision} = button.dataset;
        form.action = url;
        form.elements.version.value = version;
        form.elements.revision.value = revision;
        document.getElementById('diamond-remove-name').textContent = name;
        dialog.showModal();
    }));
    @if(request()->boolean('add')) openPicker(); @endif
})();
</script>
@endpush
