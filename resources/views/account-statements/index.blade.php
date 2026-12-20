@extends('layouts.app')
@section('title', 'گردش حساب اشخاص')
@push('styles')
<link rel="stylesheet" href="{{ asset('css/account-statements-list.css') }}?v={{ filemtime(public_path('css/account-statements-list.css')) }}">
@endpush

@section('content')
@php
    $sortUrl = function (string $column) use ($applied, $sort, $direction) {
        $nextDirection = $sort === $column ? ($direction === 'desc' ? 'asc' : null) : 'desc';
        return route('account-statements.index', array_filter($applied + [
            'sort' => $nextDirection ? $column : null,
            'direction' => $nextDirection,
        ], fn ($value) => $value !== null && $value !== ''));
    };
    $sortLabel = fn (string $column, string $label) => $label . ($sort === $column ? ($direction === 'desc' ? ' ↓' : ' ↑') : ' ⇅');
    $dates = array_intersect_key($applied, array_flip(['from','to']));
@endphp
<div class="as-list">
<header class="as-heading">
    <span class="as-heading-icon" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5"><path d="M6 3h12a2 2 0 0 1 2 2v14a2 2 0 0 1-2 2H6a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2Z"/><path d="M8 8h8M8 12h8M8 16h4"/></svg></span>
    <div><h1>گردش حساب اشخاص</h1><p>حساب مشتریان و تأمین‌کنندگان · ماندهٔ هر پرونده به‌صورت مستقل</p></div>
    <span class="as-unit">مبالغ به ریال</span>
</header>

<div class="card as-search-card mb-3">
    <div class="card-body">
        <form id="accountStatementSearch" method="GET" action="{{ route('account-statements.index') }}">
            @if($sort)<input type="hidden" name="sort" value="{{ $sort }}"><input type="hidden" name="direction" value="{{ $direction }}">@endif
            <label class="as-query">جستجوی اشخاص
                <input class="form-control" type="search" name="q" value="{{ $q }}" maxlength="200" autocomplete="off" placeholder="نام شخص، موبایل، کد یا شهر…">
            </label>
            <label>نوع حساب
                <select class="form-select" name="role" aria-label="نقش شخص">
                    @foreach(['' => 'همه اشخاص', 'customer' => 'مشتری', 'supplier' => 'تأمین‌کننده'] as $value => $label)
                        <option value="{{ $value }}" @selected($role === $value)>{{ $label }}</option>
                    @endforeach
                </select>
            </label>
            <label>وضعیت مانده
                <select class="form-select" name="status">
                    <option value="">همه وضعیت‌ها</option>
                    @foreach(\App\Services\PersonAccountDirectory::STATUSES as $value => $label)
                        <option value="{{ $value }}" @selected($status === $value)>{{ $label }}</option>
                    @endforeach
                </select>
            </label>
            <div class="as-seller-filter">
                <label for="directorySeller">فروشنده فعلی</label>
                <select class="form-select" name="seller_id" id="directorySeller">
                    <option value="">همه فروشندگان</option>
                    @foreach($sellers as $id => $name)
                        <option value="{{ $id }}" @selected((string)$sellerId === (string)$id)>{{ $name }}</option>
                    @endforeach
                </select>
            </div>
            @foreach(['from' => 'از تاریخ سند', 'to' => 'تا تاریخ سند'] as $key => $label)
                <label>{{ $label }}
                    <input class="form-control" name="{{ $key }}" value="{{ $dates[$key] ?? '' }}" dir="ltr" data-jdp data-jdp-only-date autocomplete="off" maxlength="10" placeholder="{{ $key === 'from' ? 'از ابتدا' : 'تا آخرین سند' }}">
                </label>
            @endforeach
            <div class="as-filter-actions">
                <button class="btn as-search-button" type="submit">اعمال فیلتر</button>
                <a class="btn as-reset" href="{{ route('account-statements.index') }}">پاک کردن</a>
                <button class="btn as-export" name="export" value="xlsx" type="submit" title="خلاصه اشخاص و ریز اسناد مؤثر در همه نتایج">
                    <svg aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"><path d="M12 3v12m-5-5 5 5 5-5M4 16v4h16v-4"/></svg>
                    خروجی اکسل
                </button>
            </div>
        </form>
        @if($errors->any())<div class="text-danger small mt-2" role="alert">{{ $errors->first() }}</div>@endif
        <div id="accountStatementSearchStatus" class="small text-muted mt-2" role="status" aria-live="polite"></div>
    </div>
</div>

<div id="accountStatementResults" class="card as-results">
    <div class="card-body">
        <div class="as-list-toolbar">
            <div><strong>اشخاص</strong><span class="as-result-count">{{ number_format($customers->total()) }} نفر{{ $applied ? ' در نتایج' : '' }}</span>
                @if($dates)<div class="as-period-note">فقط اشخاص دارای سند مؤثر از {{ $dates['from'] ?? 'ابتدا' }} تا {{ $dates['to'] ?? 'آخرین سند' }} · مانده پایان بازه با احتساب مانده قبلی</div>@endif
            </div>
            <nav class="as-sort" aria-label="مرتب‌سازی اشخاص">
                <span>مرتب‌سازی:</span>
                @foreach(['name' => 'نام', 'debt' => 'بدهکاری', 'credit' => 'بستانکاری'] as $column => $label)
                    <a href="{{ $sortUrl($column) }}" class="{{ $sort === $column ? 'is-active' : '' }}" @if($sort === $column) aria-current="true" @endif>{{ $label }}@if($sort === $column) {{ $direction === 'desc' ? '↓' : '↑' }}@endif</a>
                @endforeach
            </nav>
        </div>
        <div class="table-responsive">
            <table class="table align-middle mb-0">
                <thead>
                    <tr>
                        <th><a class="link-body-emphasis text-decoration-none" href="{{ $sortUrl('name') }}" aria-label="مرتب‌سازی نام شخص">{{ $sortLabel('name', 'نام شخص') }}</a></th>
                        <th><a class="link-body-emphasis text-decoration-none" href="{{ $sortUrl('mobile') }}" aria-label="مرتب‌سازی موبایل">{{ $sortLabel('mobile', 'موبایل') }}</a></th>
                        <th><a class="link-body-emphasis text-decoration-none" href="{{ $sortUrl('debt') }}" aria-label="مرتب‌سازی بدهکاری">{{ $sortLabel('debt', 'بدهکاری') }}</a></th>
                        <th><a class="link-body-emphasis text-decoration-none" href="{{ $sortUrl('credit') }}" aria-label="مرتب‌سازی بستانکاری">{{ $sortLabel('credit', 'بستانکاری') }}</a></th>
                        <th><a class="link-body-emphasis text-decoration-none" href="{{ $sortUrl('status') }}" aria-label="مرتب‌سازی وضعیت نهایی">{{ $sortLabel('status', 'وضعیت نهایی') }}</a></th>
                        <th class="text-end">عملیات</th>
                    </tr>
                </thead>
                <tbody>
                    @include('account-statements.partials.directory-rows')
                    @if($customers->isEmpty())
                        <tr><td colspan="6" class="text-center py-4 text-muted">موردی با این مشخصات پیدا نشد.</td></tr>
                    @endif
                </tbody>
            </table>
        </div>

        @if($customers->hasMorePages())
            <div class="as-scroll" data-next="{{ $customers->nextPageUrl() }}">
                <span role="status" aria-live="polite"></span>
                <button type="button" class="btn btn-sm as-reset" hidden>نمایش بیشتر</button>
                <noscript><a href="{{ $customers->nextPageUrl() }}">ادامه فهرست</a></noscript>
            </div>
        @endif
    </div>
</div>
</div>
@endsection

@push('scripts')
<script>
(() => {
    const form = document.getElementById('accountStatementSearch');
    const input = form?.querySelector('[name="q"]');
    const results = document.getElementById('accountStatementResults');
    const status = document.getElementById('accountStatementSearchStatus');
    if (!form || !input || !results || !status) return;

    let timer;
    let controller;
    let sequence = 0;

    let stopScrolling = () => {};

    const watchRows = () => {
        const footer = results.querySelector('.as-scroll');
        if (!footer) return;
        const body = results.querySelector('tbody');
        const message = footer.querySelector('[role="status"]');
        const button = footer.querySelector('button');
        const keys = new Set(Array.from(body.rows, row => row.dataset.accountKey));
        const session = new AbortController();
        const {signal} = session;
        let pending = false;
        let observer;

        const appendRows = async () => {
            if (pending || signal.aborted || !footer.dataset.next) return;
            pending = true;
            observer?.disconnect();
            button.hidden = true;
            message.textContent = 'در حال دریافت ادامه فهرست…';
            try {
                const response = await fetch(footer.dataset.next, {
                    signal, headers: {'X-Account-Rows': '1', 'Accept': 'application/json'}
                });
                if (!response.ok) throw new Error('Rows unavailable');
                const {html, next} = await response.json();
                if (signal.aborted) return;

                const batch = document.createElement('tbody');
                batch.innerHTML = html;
                for (const row of Array.from(batch.rows)) {
                    const key = row.dataset.accountKey;
                    if (!key || keys.has(key)) continue;
                    keys.add(key);
                    body.append(row);
                }
                if (!next) {
                    stopScrolling();
                    footer.remove();
                    return;
                }
                footer.dataset.next = next;
                message.textContent = '';
                button.hidden = !!observer;
                observer?.observe(footer);
            } catch (error) {
                if (signal.aborted) return;
                message.textContent = 'دریافت ادامه فهرست ناموفق بود.';
                button.textContent = 'تلاش دوباره';
                button.hidden = false;
            } finally {
                pending = false;
            }
        };

        stopScrolling = () => {
            observer?.disconnect();
            session.abort();
        };
        button.addEventListener('click', appendRows, {signal});
        if ('IntersectionObserver' in window) {
            observer = new IntersectionObserver(entries => {
                if (entries.some(entry => entry.isIntersecting)) appendRows();
            }, {rootMargin: '0px 0px 420px 0px'});
            observer.observe(footer);
        } else {
            button.hidden = false;
        }
    };
    watchRows();

    const load = async (url, push = false) => {
        stopScrolling();
        controller?.abort();
        controller = new AbortController();
        const current = ++sequence;
        status.textContent = 'در حال جستجو...';
        results.setAttribute('aria-busy', 'true');
        try {
            const response = await fetch(url, {signal: controller.signal, headers: {'X-Requested-With': 'XMLHttpRequest', 'Accept': 'application/json'}});
            if (response.status === 422) {
                const errors = (await response.json()).errors;
                if (current === sequence) status.textContent = Object.values(errors).flat()[0];
                return;
            }
            if (!response.ok) throw new Error('Request failed');
            const documentResult = new DOMParser().parseFromString(await response.text(), 'text/html');
            const nextResults = documentResult.getElementById('accountStatementResults');
            if (!nextResults || current !== sequence) throw new Error('Invalid result');
            results.innerHTML = nextResults.innerHTML;
            const nextUrl = new URL(url, window.location.href);
            window.history[push ? 'pushState' : 'replaceState']({}, '', nextUrl);
            status.textContent = '';
        } catch (error) {
            if (error.name !== 'AbortError' && current === sequence) status.textContent = 'دریافت نتایج ناموفق بود؛ دوباره جستجو کنید.';
        } finally {
            if (current === sequence) {
                results.removeAttribute('aria-busy');
                watchRows();
            }
        }
    };

    const searchUrl = () => {
        const url = new URL(form.action, window.location.href);
        for (const [name, value] of new FormData(form)) {
            if (value.trim()) url.searchParams.set(name, value.trim());
        }
        return url;
    };

    const seller = form.elements.seller_id;
    const role = form.elements.role;
    const enhanced = !!window.jQuery?.fn?.select2;
    const changeFilters = () => { clearTimeout(timer); load(searchUrl(), true); };
    const syncSeller = () => {
        seller.disabled = role.value === 'supplier';
        if (seller.disabled) seller.value = '';
        if (enhanced) window.jQuery(seller).trigger('change.select2');
    };
    if (enhanced) {
        window.jQuery(seller).select2({width:'100%', dir:'rtl', placeholder:'همه فروشندگان', allowClear:true,
            language:{noResults:()=> 'کاربری پیدا نشد'}}).on('change', changeFilters);
    } else seller.addEventListener('change', changeFilters);
    syncSeller();
    role.addEventListener('change', () => { syncSeller(); changeFilters(); });
    form.elements.status.addEventListener('change', changeFilters);
    const restoreFilters = url => {
        for (const key of ['q','role','seller_id','status','from','to']) {
            form.elements[key].value = url.searchParams.get(key) || '';
        }
        syncSeller();
        form.querySelectorAll('input[type="hidden"]').forEach(field => field.remove());
        for (const key of ['sort','direction']) {
            if (!url.searchParams.has(key)) continue;
            const field = document.createElement('input');
            field.type = 'hidden'; field.name = key; field.value = url.searchParams.get(key);
            form.append(field);
        }
    };

    input.addEventListener('input', () => {
        clearTimeout(timer);
        stopScrolling();
        controller?.abort();
        sequence++;
        timer = setTimeout(() => load(searchUrl()), 350);
    });
    form.addEventListener('submit', event => {
        if (event.submitter?.name === 'export') return;
        event.preventDefault();
        clearTimeout(timer);
        load(searchUrl(), true);
    });
    results.addEventListener('click', event => {
        const link = event.target.closest('a[href]');
        if (!link || !link.closest('thead, .as-sort') || event.ctrlKey || event.metaKey || event.shiftKey) return;
        event.preventDefault();
        clearTimeout(timer);
        const url = new URL(link.href);
        restoreFilters(url);
        load(url, true);
    });
    window.addEventListener('popstate', () => {
        const url = new URL(window.location.href);
        clearTimeout(timer);
        restoreFilters(url);
        load(url);
    });
})();
</script>
@endpush
