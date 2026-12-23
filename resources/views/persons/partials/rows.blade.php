@forelse($people as $person)
    <tr data-person-key="{{ $person['key'] }}"
        data-person-status="{{ $person['is_customer'] ? ($person['is_active'] ? 'active' : 'inactive') : 'supplier' }}"
        data-person-owner="{{ $person['seller_id'] ?? '' }}"
        data-person-balance="{{ $person['balance'] ?? '' }}">
        <td>
            <div class="person-directory-name">{{ $person['name'] ?: '—' }}</div>
            <small class="text-muted">کد {{ $person['customer_id'] ?? $person['supplier_id'] ?? '—' }}</small>
            @if($person['company_name'])
                <div class="small text-muted mt-1">{{ $person['company_name'] }}</div>
            @endif
        </td>
        <td class="text-nowrap" dir="ltr">
            <div>{{ $person['mobile'] ?: '—' }}</div>
            @if(count($person['phones'] ?? []) > 1)
                <details class="person-phone-details">
                    <summary>{{ count($person['phones']) - 1 }} شماره دیگر</summary>
                    <div class="person-phone-list">
                        @foreach($person['phones'] as $phone)
                            <div dir="ltr">
                                {{ $phone['phone'] }}
                                @if($phone['is_primary'])
                                    <span class="person-phone-primary">اصلی</span>
                                @endif
                            </div>
                        @endforeach
                    </div>
                </details>
            @endif
        </td>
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
                @if($person['reservation_tier'])
                    <div class="small text-muted mt-1">{{ match($person['reservation_tier']) { 'vip' => 'رزرو VIP', 'new_or_low_purchase' => 'رزرو جدید / کم‌خرید', default => 'رزرو معمولی' } }}</div>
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
        <td class="text-nowrap">
            @if($person['is_customer'])
                <span class="person-balance-badge is-{{ $person['balance_status'] }}">
                    {{ $person['balance_status_label'] }}
                </span>
            @else
                <span class="text-muted">—</span>
            @endif
        </td>
        <td class="text-nowrap person-balance-amount" dir="ltr">
            @if($person['is_customer'])
                {{ number_format((int) $person['balance_amount']) }}
            @else
                <span class="text-muted">—</span>
            @endif
        </td>
        <td>
            @if($person['address'] || $person['postal_code'] || $person['description'] || $person['customer_city'] || $person['customer_notes'])
                <details class="person-details">
                    <summary>مشاهده جزئیات</summary>
                    <div class="person-details-content">
                        @if($person['customer_city'])
                            <div><strong>شهر:</strong> {{ $person['customer_city'] }}</div>
                        @endif
                        @if($person['address'])
                            <div><strong>آدرس:</strong> {{ $person['address'] }}</div>
                        @endif
                        @if($person['postal_code'])
                            <div><strong>کد پستی:</strong> {{ $person['postal_code'] }}</div>
                        @endif
                        @if($person['description'])
                            <div><strong>توضیحات:</strong> {{ $person['description'] }}</div>
                        @endif
                        @if($person['customer_notes'])
                            <div><strong>یادداشت داخلی:</strong> {{ $person['customer_notes'] }}</div>
                        @endif
                    </div>
                </details>
            @else
                <span class="text-muted">—</span>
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
    <tr><td colspan="9" class="text-center text-muted py-5">شخصی با این مشخصات پیدا نشد.</td></tr>
@endforelse
