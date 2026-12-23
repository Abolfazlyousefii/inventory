@forelse($people as $person)
    <tr data-person-key="{{ $person['key'] }}"
        data-person-status="{{ $person['is_customer'] ? ($person['is_active'] ? 'active' : 'inactive') : 'supplier' }}"
        data-person-owner="{{ $person['seller_id'] ?? '' }}">
        <td>
            <div class="person-directory-name">{{ $person['name'] ?: '—' }}</div>
            <small class="text-muted">کد {{ $person['customer_id'] ?? $person['supplier_id'] ?? '—' }}</small>
        </td>
        <td class="text-nowrap" dir="ltr">{{ $person['mobile'] ?: '—' }}</td>
        <td class="text-nowrap">
            @if($person['is_customer'])
                <span class="badge text-bg-primary">مشتری</span>
            @endif
            @if($person['is_supplier'])
                <span class="badge text-bg-success">تأمین‌کننده</span>
            @endif
        </td>
        <td>
            @if($person['is_customer'])
                @if($person['is_active'])
                    <span class="person-status-badge is-active"><span></span> فعال</span>
                @else
                    <span class="person-status-badge is-inactive"><span></span> غیرفعال</span>
                @endif
            @else
                <span class="text-muted">—</span>
            @endif
        </td>
        <td>
            @if($person['is_customer'])
                <span class="{{ $person['owner_name'] ? '' : 'text-muted' }}">{{ $person['owner_name'] ?: 'بدون مسئول' }}</span>
            @else
                <span class="text-muted">—</span>
            @endif
        </td>
        <td>
            <div>{{ $person['address'] ?: '—' }}</div>
            @if($person['postal_code'])
                <small class="text-muted">کد پستی: {{ $person['postal_code'] }}</small>
            @endif
        </td>
        <td class="text-nowrap">
            @if(\App\Support\PageAccessCatalog::userCanRoute(auth()->user(), 'persons.account'))
                <a href="{{ route('persons.account', $person['key']) }}" class="btn btn-sm btn-outline-success">گردش حساب</a>
            @endif
            @if($person['is_customer'] && $canManageCustomerStatus)
                <button type="button"
                        class="btn btn-sm {{ $person['is_active'] ? 'btn-outline-danger' : 'btn-outline-success' }}"
                        data-person-status-toggle
                        data-person-key="{{ $person['key'] }}"
                        data-person-name="{{ $person['name'] }}"
                        data-next-status="{{ $person['is_active'] ? 'inactive' : 'active' }}">
                    {{ $person['is_active'] ? 'غیرفعال‌سازی' : 'فعال‌سازی' }}
                </button>
            @endif
            <button type="button"
                    class="btn btn-sm btn-outline-primary"
                    data-person-edit
                    data-update-url="{{ route('persons.update', $person['key']) }}"
                    data-person='@json($person, JSON_HEX_APOS | JSON_HEX_QUOT)'>
                ویرایش
            </button>
        </td>
    </tr>
@empty
    <tr><td colspan="7" class="text-center text-muted py-5">شخصی با این مشخصات پیدا نشد.</td></tr>
@endforelse
