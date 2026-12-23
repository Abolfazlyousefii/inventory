@extends('layouts.app')

@push('styles')
<link rel="stylesheet" href="{{ asset('css/person-directory.css') }}?v={{ filemtime(public_path('css/person-directory.css')) }}">
@endpush

@section('content')
<div class="container-fluid person-directory-page py-3">
    <header class="person-directory-heading">
        <div>
            <h1>اشخاص و طرف‌حساب‌ها</h1>
            <p>مدیریت یکپارچه مشتریان، تأمین‌کنندگان و وضعیت حساب</p>
        </div>
        <button type="button"
                class="btn btn-primary"
                data-person-open-create
                data-bs-toggle="modal"
                data-bs-target="#personModal"
                aria-haspopup="dialog"
                aria-controls="personModal">
            <span aria-hidden="true">＋</span> ثبت شخص جدید
        </button>
    </header>

    @if(session('success'))
        <div class="alert alert-success" role="status">{{ session('success') }}</div>
    @endif
    @if($errors->any())
        <div class="alert alert-danger" role="alert">
            <ul class="mb-0">@foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul>
        </div>
    @endif

    <section class="person-directory-stats" aria-label="خلاصه اشخاص">
        <div class="person-directory-stat">
            <div class="person-directory-stat-icon" aria-hidden="true">
                <svg viewBox="0 0 24 24"><path d="M16 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2"/><circle cx="10" cy="7" r="4"/><path d="M20 21v-2a4 4 0 0 0-3-3.87"/><path d="M16 3.13a4 4 0 0 1 0 7.75"/></svg>
            </div>
            <div><strong>{{ number_format($stats['customers']) }}</strong><span>کل مشتریان</span></div>
        </div>
        <div class="person-directory-stat is-green">
            <div class="person-directory-stat-icon" aria-hidden="true">
                <svg viewBox="0 0 24 24"><path d="M16 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2"/><circle cx="10" cy="7" r="4"/><path d="m16 11 2 2 4-4"/></svg>
            </div>
            <div><strong>{{ number_format($stats['active_customers']) }}</strong><span>مشتریان فعال</span></div>
        </div>
        <div class="person-directory-stat is-red">
            <div class="person-directory-stat-icon" aria-hidden="true">
                <svg viewBox="0 0 24 24"><path d="M16 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2"/><circle cx="10" cy="7" r="4"/><path d="m17 8 4 4m0-4-4 4"/></svg>
            </div>
            <div><strong>{{ number_format($stats['inactive_customers']) }}</strong><span>مشتریان غیرفعال</span></div>
        </div>
        <div class="person-directory-stat is-violet">
            <div class="person-directory-stat-icon" aria-hidden="true">
                <svg viewBox="0 0 24 24"><path d="M3 21h18"/><path d="M5 21V7l8-4v18"/><path d="M19 21V11l-6-4"/><path d="M8 9v.01M8 12v.01M8 15v.01M16 14v.01M16 17v.01"/></svg>
            </div>
            <div><strong>{{ number_format($stats['suppliers']) }}</strong><span>تأمین‌کنندگان</span></div>
        </div>
    </section>

    <form class="person-directory-filters" method="GET" action="{{ route('persons.index') }}" id="personDirectoryFilters">
        <div class="person-directory-filters-grid">
            <div class="person-directory-field person-directory-search">
                <label for="personDirectorySearch">جستجوی اشخاص</label>
                <input class="form-control" id="personDirectorySearch" name="q" value="{{ $q }}" placeholder="نام، شماره تماس یا بخشی از شماره...">
            </div>
            <div class="person-directory-field">
                <label for="personDirectoryRole">نوع شخص</label>
                <select class="form-select" id="personDirectoryRole" name="role">
                    @foreach(['' => 'همه اشخاص', 'customer' => 'مشتری', 'supplier' => 'تأمین‌کننده', 'both' => 'مشتری و تأمین‌کننده'] as $value => $label)
                        <option value="{{ $value }}" @selected($role === $value)>{{ $label }}</option>
                    @endforeach
                </select>
            </div>
            <div class="person-directory-field">
                <label for="personDirectoryStatus">وضعیت مشتری</label>
                <select class="form-select" id="personDirectoryStatus" name="status">
                    <option value="" @selected($status === '')>همه وضعیت‌ها</option>
                    <option value="active" @selected($status === 'active')>فعال</option>
                    <option value="inactive" @selected($status === 'inactive')>غیرفعال</option>
                </select>
            </div>
            <div class="person-directory-field">
                <label for="personDirectorySeller">مسئول مشتری</label>
                <select class="form-select" id="personDirectorySeller" name="seller_id">
                    <option value="" @selected($sellerId === '')>همه مسئولان</option>
                    <option value="unassigned" @selected($sellerId === 'unassigned')>بدون مسئول</option>
                    @foreach($sellers as $seller)
                        <option value="{{ $seller->id }}" @selected($sellerId === (string) $seller->id)>{{ $seller->name }}</option>
                    @endforeach
                </select>
            </div>
            <div class="person-directory-field">
                <label for="personDirectoryBalance">ماهیت مانده</label>
                <select class="form-select" id="personDirectoryBalance" name="balance_status">
                    <option value="" @selected($balanceStatus === '')>همه مانده‌ها</option>
                    <option value="debt" @selected($balanceStatus === 'debt')>بدهکار</option>
                    <option value="credit" @selected($balanceStatus === 'credit')>بستانکار</option>
                    <option value="settled" @selected($balanceStatus === 'settled')>تسویه / صفر</option>
                </select>
            </div>
            <div class="person-directory-field">
                <label for="personDirectorySort">مرتب‌سازی</label>
                <select class="form-select" id="personDirectorySort" name="sort">
                    <option value="updated" @selected($sort === 'updated')>آخرین تغییرات</option>
                    <option value="created" @selected($sort === 'created')>جدیدترین ثبت</option>
                    <option value="oldest" @selected($sort === 'oldest')>قدیمی‌ترین تغییر</option>
                    <option value="name" @selected($sort === 'name')>نام الفبایی</option>
                </select>
            </div>
            <div class="person-directory-actions">
                <button class="btn btn-primary" type="submit">اعمال فیلتر</button>
                <a class="btn btn-outline-secondary" href="{{ route('persons.index') }}">پاک‌کردن</a>
            </div>
        </div>
    </form>

    <section class="person-directory-list" data-person-infinite-scroll aria-labelledby="personDirectoryListTitle">
        <div class="person-directory-list-head">
            <div>
                <h2 id="personDirectoryListTitle">فهرست اشخاص</h2>
                <span>وضعیت حساب و اطلاعات طرف‌حساب‌ها در همین فهرست قابل مشاهده است.</span>
            </div>
            <span class="person-directory-mobile-hint">برای مشاهده ستون‌های بیشتر، جدول را افقی جابه‌جا کنید.</span>
        </div>
        <div class="table-responsive">
            <table class="table align-middle person-directory-table">
                <thead>
                    <tr>
                        <th>نام شخص / کد</th>
                        <th>شماره تماس</th>
                        <th>نوع شخص</th>
                        <th>وضعیت</th>
                        <th>ماهیت مانده</th>
                        <th>مانده حساب (ریال)</th>
                        <th>آدرس و اطلاعات</th>
                        <th>عملیات</th>
                    </tr>
                </thead>
                <tbody id="personDirectoryRows">
                    @include('persons.partials.rows', ['people' => $people])
                </tbody>
            </table>
        </div>
        <div class="person-directory-scroll-state" id="personLoadSentinel" data-person-load-sentinel data-next-url="{{ $people->nextPageUrl() ?: '' }}" role="status" aria-live="polite" @if(!$people->hasMorePages()) hidden @endif>
            <span class="spinner-border" aria-hidden="true"></span>
            <span id="personLoadMessage">برای مشاهده اشخاص بعدی، کمی پایین‌تر بروید.</span>
        </div>
        <div class="p-3 text-center" id="personLoadFallback" hidden>
            <button type="button" class="btn btn-outline-primary btn-sm">بارگذاری اشخاص بعدی</button>
        </div>
    </section>
</div>

<div class="modal fade" id="editPersonModal" tabindex="-1" aria-labelledby="editPersonModalTitle" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-centered modal-dialog-scrollable">
        <form class="modal-content" method="POST" action="#" id="editPersonForm">
            @csrf
            @method('PUT')
            <div class="modal-header">
                <h5 class="modal-title" id="editPersonModalTitle">ویرایش شخص</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="بستن"></button>
            </div>
            <div class="modal-body">
                <div class="row g-3">
                    <div class="col-md-6">
                        <label class="form-label" for="edit_person_name">نام شخص *</label>
                        <input id="edit_person_name" name="name" class="form-control" required maxlength="255">
                    </div>
                    <div class="col-md-6">
                        <label class="form-label" for="edit_person_mobile">شماره تماس اصلی *</label>
                        <input id="edit_person_mobile" name="mobile" class="form-control" required maxlength="20" inputmode="tel" dir="ltr">
                    </div>
                    <div class="col-12">
                        <label class="form-label d-block mb-2">نوع شخص *</label>
                        <input type="hidden" name="types[]" value="customer" id="edit_person_customer_hidden" disabled>
                        <div class="d-flex gap-4">
                            <div class="form-check">
                                <input class="form-check-input" type="checkbox" name="types[]" value="customer" id="edit_person_customer">
                                <label class="form-check-label" for="edit_person_customer">مشتری</label>
                            </div>
                            <div class="form-check">
                                <input class="form-check-input" type="checkbox" name="types[]" value="supplier" id="edit_person_supplier">
                                <label class="form-check-label" for="edit_person_supplier">تأمین‌کننده</label>
                            </div>
                        </div>
                        <small class="text-muted d-block mt-1" id="edit_person_customer_role_hint"></small>
                    </div>
                    <div class="col-md-4">
                        <label class="form-label" for="edit_person_province">استان</label>
                        <select name="province_id" id="edit_person_province" class="form-select"><option value=""></option></select>
                    </div>
                    <div class="col-md-4">
                        <label class="form-label" for="edit_person_city">شهر</label>
                        <select name="city_id" id="edit_person_city" class="form-select"><option value=""></option></select>
                    </div>
                    <div class="col-md-4">
                        <label class="form-label" for="edit_person_postal_code">کد پستی</label>
                        <input name="postal_code" id="edit_person_postal_code" class="form-control" maxlength="20">
                    </div>
                    <div class="col-12">
                        <label class="form-label" for="edit_person_address">آدرس</label>
                        <input name="address" id="edit_person_address" class="form-control" maxlength="1000">
                    </div>
                    @include('persons.partials.customer-profile-fields', [
                        'prefix' => 'edit_person',
                        'editing' => true,
                        'visible' => false,
                    ])
                    <div class="col-12">
                        <label class="form-label" for="edit_person_description">توضیحات تکمیلی</label>
                        <textarea name="description" id="edit_person_description" rows="3" class="form-control" maxlength="2000"></textarea>
                    </div>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">بستن</button>
                <button class="btn btn-primary" type="submit">ذخیره تغییرات</button>
            </div>
        </form>
    </div>
</div>

<div class="modal fade" id="personModal" tabindex="-1" aria-labelledby="personModalLabel" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-centered modal-dialog-scrollable">
        <form class="modal-content" method="POST" action="{{ route('persons.store') }}">
            @csrf
            <div class="modal-header">
                <h5 class="modal-title" id="personModalLabel" data-person-role-title>{{ $createType === 'customer' ? 'ثبت مشتری جدید' : 'ثبت شخص جدید' }}</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="بستن"></button>
            </div>
            <div class="modal-body">
                <div class="row g-3">
                    <div class="col-md-6">
                        <label class="form-label" for="person_name" id="person_name_label" data-person-role-name-label>{{ $createType === 'customer' ? 'نام مشتری *' : 'نام شخص *' }}</label>
                        <input id="person_name" name="name" class="form-control @error('name') is-invalid @enderror" value="{{ old('name') }}" required maxlength="255">
                        @error('name') <div class="invalid-feedback">{{ $message }}</div> @enderror
                    </div>
                    <div class="col-md-6">
                        <label class="form-label" for="person_mobile">شماره تماس اصلی *</label>
                        <input id="person_mobile" name="mobile" class="form-control @error('mobile') is-invalid @enderror" value="{{ old('mobile') }}" required maxlength="20" inputmode="tel" dir="ltr">
                        @error('mobile') <div class="invalid-feedback">{{ $message }}</div> @enderror
                    </div>
                    @if($createType === 'customer')
                        <input type="hidden" name="types[]" value="customer" id="person_customer_fixed_role">
                    @else
                        <div class="col-12">
                            <label class="form-label d-block mb-2">نوع شخص *</label>
                            <div class="d-flex flex-wrap gap-4">
                                <div class="form-check">
                                    <input class="form-check-input" type="checkbox" name="types[]" value="customer" id="type_customer" @checked(collect(old('types', []))->contains('customer'))>
                                    <label class="form-check-label" for="type_customer">مشتری</label>
                                </div>
                                <div class="form-check">
                                    <input class="form-check-input" type="checkbox" name="types[]" value="supplier" id="type_supplier" @checked(collect(old('types', []))->contains('supplier'))>
                                    <label class="form-check-label" for="type_supplier">تأمین‌کننده</label>
                                </div>
                            </div>
                            @error('types') <div class="text-danger small mt-1">{{ $message }}</div> @enderror
                        </div>
                    @endif
                    <div class="col-md-4">
                        <label class="form-label">استان</label>
                        <select name="province_id" id="person_province_id" class="form-select @error('province_id') is-invalid @enderror"><option value=""></option></select>
                    </div>
                    <div class="col-md-4">
                        <label class="form-label">شهر</label>
                        <select name="city_id" id="person_city_id" class="form-select @error('city_id') is-invalid @enderror"><option value=""></option></select>
                    </div>
                    <div class="col-md-4">
                        <label class="form-label">کد پستی</label>
                        <input name="postal_code" class="form-control @error('postal_code') is-invalid @enderror" value="{{ old('postal_code') }}">
                    </div>
                    <div class="col-12">
                        <label class="form-label">آدرس</label>
                        <input name="address" class="form-control @error('address') is-invalid @enderror" value="{{ old('address') }}">
                    </div>
                    @include('persons.partials.customer-profile-fields', [
                        'prefix' => 'person',
                        'editing' => false,
                        'visible' => in_array($createType, ['customer', 'both'], true) || collect(old('types', []))->contains('customer'),
                    ])
                    <div class="col-12">
                        <label class="form-label" for="person_description">توضیحات تکمیلی</label>
                        <textarea name="description" id="person_description" rows="3" class="form-control @error('description') is-invalid @enderror" maxlength="2000">{{ old('description') }}</textarea>
                    </div>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">بستن</button>
                <button class="btn btn-primary"
                        id="person_create_submit"
                        data-person-role-submit
                        type="submit"
                        @disabled($createType !== 'customer' && !collect(old('types', []))->contains('customer') && !collect(old('types', []))->contains('supplier'))>
                    {{ $createType === 'customer' ? 'ثبت مشتری' : 'ابتدا نوع شخص را انتخاب کنید' }}
                </button>
            </div>
        </form>
    </div>
</div>

@if($canManageCustomerStatus)
<div class="modal fade" id="personStatusModal" tabindex="-1" aria-labelledby="personStatusModalTitle" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <form class="modal-content" method="POST" action="#" id="personStatusForm">
            @csrf
            @method('PATCH')
            <input type="hidden" name="person_key" id="personStatusPersonKey">
            <input type="hidden" name="status" id="personStatusValue">
            <div class="modal-header">
                <h5 class="modal-title" id="personStatusModalTitle">تغییر وضعیت حساب مشتری</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="بستن"></button>
            </div>
            <div class="modal-body">
                <div class="rounded-3 bg-light p-3 mb-3">
                    <strong id="personStatusCustomerName">مشتری</strong>
                    <p class="small text-muted mb-0 mt-1" id="personStatusDescription">وضعیت حساب مشتری تغییر خواهد کرد.</p>
                </div>
                <label class="form-label" for="personStatusReason">دلیل تغییر وضعیت *</label>
                <textarea class="form-control" name="reason" id="personStatusReason" rows="3" minlength="3" maxlength="1000" required placeholder="دلیل تصمیم واحد مالی را بنویسید...">{{ old('reason') }}</textarea>
                <small class="text-muted d-block mt-2">سوابق مالی، فاکتورها، پیش‌نویس‌ها و مسئول فروش مشتری حفظ می‌شوند.</small>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">انصراف</button>
                <button type="submit" class="btn btn-danger" id="personStatusSubmit">تأیید تغییر وضعیت</button>
            </div>
        </form>
    </div>
</div>
@endif

@if ($errors->hasAny(['name', 'mobile', 'additional_phones', 'types', 'province_id', 'city_id', 'address', 'postal_code', 'description', 'company_name', 'customer_city', 'notes', 'reservation_tier']))
<script>
document.addEventListener('DOMContentLoaded', function () {
    bootstrap.Modal.getOrCreateInstance(document.getElementById('personModal')).show();
});
</script>
@endif

@if(in_array($createType, ['customer', 'supplier', 'both'], true) && !$errors->any())
<script>
document.addEventListener('DOMContentLoaded', function () {
    bootstrap.Modal.getOrCreateInstance(document.getElementById('personModal')).show();
});
</script>
@endif

@if ($errors->hasAny(['status', 'reason']))
<script>
document.addEventListener('DOMContentLoaded', function () {
    const personKey = @json(old('person_key'));
    const form = document.getElementById('personStatusForm');
    if (!personKey || !form) return;

    const urlTemplate = @json(route('persons.status.update', '__PERSON_KEY__'));
    form.action = urlTemplate.replace('__PERSON_KEY__', encodeURIComponent(personKey));
    document.getElementById('personStatusPersonKey').value = personKey;
    document.getElementById('personStatusValue').value = @json(old('status'));
    document.getElementById('personStatusReason').value = @json(old('reason'));
    bootstrap.Modal.getOrCreateInstance(document.getElementById('personStatusModal')).show();
});
</script>
@endif

@push('scripts')
<script>
const PERSON_AREA_API = "{{ url('/preinvoice/api/area') }}";

function personInitSelect2(selectEl, placeholder) {
    if (!selectEl || !window.jQuery || !window.jQuery.fn?.select2) return;
    const $el = $(selectEl);
    if ($el.hasClass('select2-hidden-accessible')) {
        $el.off('select2:select select2:clear');
        $el.select2('destroy');
    }
    $el.select2({ width:'100%', dir:'rtl', placeholder, allowClear:true, dropdownParent:$el.closest('.modal') });
    $el.on('select2:select select2:clear', function () {
        this.dispatchEvent(new Event('change', { bubbles:true }));
    });
}

document.addEventListener('DOMContentLoaded', async function () {
    const statusForm = document.getElementById('personStatusForm');
    if (statusForm) {
        const statusModal = document.getElementById('personStatusModal');
        const statusUrlTemplate = @json(route('persons.status.update', '__PERSON_KEY__'));

        document.addEventListener('click', function (event) {
            const button = event.target.closest('[data-person-status-toggle]');
            if (!button) return;

            const personKey = button.dataset.personKey;
            const nextStatus = button.dataset.nextStatus;
            if (!personKey || !['active', 'inactive'].includes(nextStatus)) return;

            statusForm.action = statusUrlTemplate.replace('__PERSON_KEY__', encodeURIComponent(personKey));
            document.getElementById('personStatusPersonKey').value = personKey;
            document.getElementById('personStatusValue').value = nextStatus;
            document.getElementById('personStatusCustomerName').textContent = button.dataset.personName || 'مشتری';
            document.getElementById('personStatusDescription').textContent = nextStatus === 'inactive'
                ? 'وضعیت حساب به حالت غیرفعال تغییر می‌کند؛ اتصال آن به ثبت پیش‌فاکتور در فاز بعدی اجرا خواهد شد.'
                : 'حساب دوباره به وضعیت فعال بازمی‌گردد؛ کنترل‌های ثبت پیش‌فاکتور در فاز بعدی تکمیل خواهند شد.';
            document.getElementById('personStatusModalTitle').textContent = nextStatus === 'inactive'
                ? 'غیرفعال‌سازی حساب مشتری'
                : 'فعال‌سازی مجدد حساب مشتری';
            document.getElementById('personStatusSubmit').textContent = nextStatus === 'inactive'
                ? 'تأیید غیرفعال‌سازی'
                : 'تأیید فعال‌سازی';
            document.getElementById('personStatusSubmit').classList.toggle('btn-danger', nextStatus === 'inactive');
            document.getElementById('personStatusSubmit').classList.toggle('btn-success', nextStatus === 'active');
            document.getElementById('personStatusReason').value = '';

            bootstrap.Modal.getOrCreateInstance(statusModal).show();
        });
    }

    let provinces = [];
    try {
        const response = await fetch(PERSON_AREA_API, { headers:{ 'Accept':'application/json' } });
        const json = await response.json();
        provinces = json?.data?.provinces ?? [];
    } catch (error) {
        provinces = [];
    }

    const fillProvinceOptions = (select, selectedId = null) => {
        if (!select) return;
        select.innerHTML = '<option value=""></option>';
        provinces.forEach(province => {
            const option = document.createElement('option');
            option.value = province.id;
            option.textContent = province.name;
            if (selectedId && Number(selectedId) === Number(province.id)) option.selected = true;
            select.appendChild(option);
        });
    };

    const setCityOptions = (select, provinceId, selectedId = null) => {
        if (!select) return;
        const province = provinces.find(item => Number(item.id) === Number(provinceId));
        const cities = province?.cities ?? [];
        select.innerHTML = '<option value=""></option>';
        cities.forEach(city => {
            const option = document.createElement('option');
            option.value = city.id;
            option.textContent = city.name;
            if (selectedId && Number(selectedId) === Number(city.id)) option.selected = true;
            select.appendChild(option);
        });
        select.disabled = cities.length === 0;
        if (window.jQuery) $(select).trigger('change.select2');
    };

    const initLocationPair = (provinceSelect, citySelect, selectedProvinceId = null, selectedCityId = null) => {
        if (!provinceSelect || !citySelect) return;
        fillProvinceOptions(provinceSelect, selectedProvinceId);
        setCityOptions(citySelect, provinceSelect.value, selectedCityId);
        provinceSelect.addEventListener('change', function () {
            setCityOptions(citySelect, this.value, null);
        });
        personInitSelect2(provinceSelect, 'انتخاب استان...');
        personInitSelect2(citySelect, 'انتخاب شهر...');
    };

    initLocationPair(
        document.getElementById('person_province_id'),
        document.getElementById('person_city_id'),
        {{ old('province_id') ? (int) old('province_id') : 'null' }},
        {{ old('city_id') ? (int) old('city_id') : 'null' }}
    );

    const createCustomerCheckbox = document.getElementById('type_customer');
    const createSupplierCheckbox = document.getElementById('type_supplier');
    const createCustomerFields = document.getElementById('person_customer_fields');
    const createRoleTitle = document.querySelector('[data-person-role-title]');
    const createRoleNameLabel = document.querySelector('[data-person-role-name-label]');
    const createRoleSubmit = document.querySelector('[data-person-role-submit]');

    const updateCreateRoleUI = () => {
        if (!createCustomerCheckbox && !createSupplierCheckbox) return;

        const hasCustomer = Boolean(createCustomerCheckbox?.checked);
        const hasSupplier = Boolean(createSupplierCheckbox?.checked);

        if (createCustomerFields) createCustomerFields.hidden = !hasCustomer;

        const role = hasCustomer && hasSupplier
            ? 'both'
            : hasCustomer
                ? 'customer'
                : hasSupplier
                    ? 'supplier'
                    : '';

        const labels = {
            '': {
                title: 'ثبت شخص جدید',
                name: 'نام شخص *',
                submit: 'ابتدا نوع شخص را انتخاب کنید',
            },
            customer: {
                title: 'ثبت مشتری جدید',
                name: 'نام مشتری *',
                submit: 'ثبت مشتری',
            },
            supplier: {
                title: 'ثبت تأمین‌کننده جدید',
                name: 'نام تأمین‌کننده *',
                submit: 'ثبت تأمین‌کننده',
            },
            both: {
                title: 'ثبت مشتری و تأمین‌کننده',
                name: 'نام شخص / فروشگاه *',
                submit: 'ثبت مشتری و تأمین‌کننده',
            },
        };

        const selectedLabels = labels[role];
        if (createRoleTitle) createRoleTitle.textContent = selectedLabels.title;
        if (createRoleNameLabel) createRoleNameLabel.textContent = selectedLabels.name;
        if (createRoleSubmit) {
            createRoleSubmit.textContent = selectedLabels.submit;
            createRoleSubmit.disabled = !role;
        }
    };

    [createCustomerCheckbox, createSupplierCheckbox].forEach(checkbox => {
        checkbox?.addEventListener('change', updateCreateRoleUI);
    });
    updateCreateRoleUI();

    document.getElementById('edit_person_customer')?.addEventListener('change', function () {
        document.getElementById('edit_person_customer_fields').hidden = !this.checked;
    });

    const buildAdditionalPhoneRow = (phone = '') => {
        const row = document.createElement('div');
        row.className = 'person-extra-phone-row';

        const input = document.createElement('input');
        input.type = 'tel';
        input.name = 'additional_phones[]';
        input.className = 'form-control';
        input.maxLength = 20;
        input.inputMode = 'tel';
        input.dir = 'ltr';
        input.placeholder = 'شماره تماس دیگر';
        input.value = phone || '';

        const remove = document.createElement('button');
        remove.type = 'button';
        remove.className = 'btn btn-outline-danger btn-sm';
        remove.dataset.removePhone = '1';
        remove.setAttribute('aria-label', 'حذف شماره تماس');
        remove.textContent = 'حذف';

        row.append(input, remove);
        return row;
    };

    const replaceAdditionalPhoneRows = (list, phones = []) => {
        if (!list) return;
        list.replaceChildren();
        phones.forEach(phone => list.appendChild(buildAdditionalPhoneRow(phone)));
    };

    document.addEventListener('click', function (event) {
        const removeButton = event.target.closest('[data-remove-phone]');
        if (removeButton) {
            const fieldset = removeButton.closest('[data-phone-fields]');
            removeButton.closest('.person-extra-phone-row')?.remove();
            const addButton = fieldset?.querySelector('[data-add-phone]');
            if (addButton) {
                addButton.disabled = false;
                addButton.innerHTML = '<span aria-hidden="true">＋</span> افزودن شماره تماس';
            }
            return;
        }

        const addButton = event.target.closest('[data-add-phone]');
        if (!addButton) return;

        const fieldset = addButton.closest('[data-phone-fields]');
        const list = fieldset?.querySelector('[data-phone-list]');
        if (!list) return;

        const count = list.querySelectorAll('input[name="additional_phones[]"]').length;
        if (count >= 9) {
            addButton.disabled = true;
            addButton.textContent = 'حداکثر ۹ شماره دیگر';
            return;
        }

        const row = buildAdditionalPhoneRow();
        list.appendChild(row);
        row.querySelector('input')?.focus();
        if (count + 1 >= 9) {
            addButton.disabled = true;
            addButton.textContent = 'حداکثر ۹ شماره دیگر';
        }
    });

    const editAdditionalPhoneList = document.getElementById('edit_person_additional_phones');

    const editModal = document.getElementById('editPersonModal');
    const editForm = document.getElementById('editPersonForm');
    const editProvince = document.getElementById('edit_person_province');
    const editCity = document.getElementById('edit_person_city');
    initLocationPair(editProvince, editCity);

    const editLegacyCity = document.getElementById('edit_person_legacy_city');
    editProvince?.addEventListener('change', function () {
        if (editLegacyCity) editLegacyCity.value = '';
    });
    editCity?.addEventListener('change', function () {
        if (!editLegacyCity) return;
        editLegacyCity.value = this.value
            ? (this.options[this.selectedIndex]?.textContent || '').trim()
            : '';
    });

    document.addEventListener('click', function (event) {
        const button = event.target.closest('[data-person-edit]');
        if (!button) return;
        let person;
        try {
            person = JSON.parse(button.getAttribute('data-person') || '{}');
        } catch (error) {
            return;
        }

        editForm.action = button.dataset.updateUrl || '#';
        document.getElementById('editPersonModalTitle').textContent = 'ویرایش شخص · ' + (person.name || '');
        document.getElementById('edit_person_name').value = person.name || '';
        document.getElementById('edit_person_mobile').value = person.mobile || '';
        const extraPhones = (Array.isArray(person.phones) ? person.phones : [])
            .filter(phone => phone && phone.phone && !phone.is_primary && phone.phone !== person.mobile)
            .map(phone => phone.phone);
        replaceAdditionalPhoneRows(editAdditionalPhoneList, extraPhones);
        document.getElementById('edit_person_address').value = person.address || '';
        document.getElementById('edit_person_postal_code').value = person.postal_code || '';
        document.getElementById('edit_person_description').value = person.description || '';
        document.getElementById('edit_person_company_name').value = person.company_name || '';
        document.getElementById('edit_person_notes').value = person.customer_notes || '';
        
        const hasCustomerRole = person.is_customer === true;
        document.getElementById('edit_person_customer_fields').hidden = !hasCustomerRole;
        const customerHidden = document.getElementById('edit_person_customer_hidden');
        const customerCheckbox = document.getElementById('edit_person_customer');
        const supplierCheckbox = document.getElementById('edit_person_supplier');
        customerHidden.disabled = !hasCustomerRole;
        customerCheckbox.checked = hasCustomerRole;
        customerCheckbox.disabled = hasCustomerRole;
        supplierCheckbox.checked = person.is_supplier === true;
        document.getElementById('edit_person_customer_role_hint').textContent = hasCustomerRole
            ? 'نقش مشتری و سوابق مالی آن قابل حذف نیست.'
            : 'در صورت نیاز می‌توانید نقش مشتری را نیز به این شخص اضافه کنید.';

        fillProvinceOptions(editProvince, person.province_id || null);
        setCityOptions(editCity, person.province_id || null, person.city_id || null);
        if (editLegacyCity) editLegacyCity.value = person.customer_city || '';
        if (window.jQuery) {
            $(editProvince).trigger('change.select2');
            $(editCity).trigger('change.select2');
        }
        bootstrap.Modal.getOrCreateInstance(editModal).show();
    });

    const rows = document.getElementById('personDirectoryRows');
    const sentinel = document.getElementById('personLoadSentinel');
    const message = document.getElementById('personLoadMessage');
    const fallback = document.getElementById('personLoadFallback');
    let nextUrl = sentinel?.dataset.nextUrl || '';
    let loading = false;
    let observer = null;

    async function loadNextPeople() {
        if (loading || !nextUrl) return;
        loading = true;
        if (message) message.textContent = 'در حال دریافت اشخاص بعدی...';
        try {
            const url = new URL(nextUrl, window.location.origin);
            url.searchParams.set('fragment', '1');
            const response = await fetch(url.toString(), {
                headers: { 'Accept':'application/json', 'X-Requested-With':'XMLHttpRequest' }
            });
            if (!response.ok) throw new Error('دریافت فهرست اشخاص ناموفق بود.');
            const result = await response.json();
            if (result.html) rows.insertAdjacentHTML('beforeend', result.html);
            nextUrl = result.next_url || '';
            if (sentinel) sentinel.dataset.nextUrl = nextUrl;
            if (!nextUrl) {
                if (message) message.textContent = 'همه اشخاص بارگذاری شدند.';
                if (sentinel) sentinel.querySelector('.spinner-border')?.remove();
                observer?.disconnect();
                if (fallback) fallback.hidden = true;
            } else if (message) {
                message.textContent = 'برای مشاهده اشخاص بعدی، پایین‌تر بروید.';
            }
        } catch (error) {
            if (message) message.textContent = 'بارگذاری انجام نشد؛ دوباره تلاش کنید.';
            if (fallback) fallback.hidden = false;
        } finally {
            loading = false;
        }
    }

    if (fallback) fallback.querySelector('button')?.addEventListener('click', loadNextPeople);
    if (sentinel && nextUrl && 'IntersectionObserver' in window) {
        observer = new IntersectionObserver(entries => {
            if (entries.some(entry => entry.isIntersecting)) loadNextPeople();
        }, { rootMargin:'450px 0px' });
        observer.observe(sentinel);
    } else if (sentinel && nextUrl && fallback) {
        fallback.hidden = false;
    }
});
</script>
@endpush
@endsection
