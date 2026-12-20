@foreach($customers as $customer)
    @php
        $accountUrl = $customer->account_role === 'supplier' ? route('persons.account', ['supplier-only-'.$customer->id] + $dates) : route('account-statements.show', [$customer->id] + $dates);
        $balance = (int) $customer->balance;
        $statusLabel = $balance > 0 ? 'بدهکار' : ($balance < 0 ? 'بستانکار' : 'تسویه');
        $statusClass = $balance > 0 ? 'text-danger' : ($balance < 0 ? 'text-success' : 'text-muted');
    @endphp
    <tr data-account-key="{{ $customer->account_role }}-{{ $customer->id }}" class="as-person-row {{ $balance > 0 ? 'as-person-debt' : ($balance < 0 ? 'as-person-credit' : 'as-person-settled') }}">
        <td class="as-person">
            <div class="as-person-title">
                <a href="{{ $accountUrl }}">{{ $customer->display_name ?: '-' }}</a>
                @if($customer->account_role === 'customer')
                    <span @class(['as-seller-badge', 'is-unassigned' => blank($customer->seller_name)])>
                        @if(filled($customer->seller_name))
                            <small>فروشنده</small>
                            <span>{{ $customer->seller_name }}</span>
                        @else
                            بدون فروشنده
                        @endif
                    </span>
                @endif
            </div>
            <div class="small text-muted mt-1">{{ $customer->account_role === 'supplier' ? 'تأمین‌کننده' : 'مشتری' }} · {{ $customer->id }}</div>
        </td>
        <td class="as-mobile" data-label="موبایل"><span dir="ltr">{{ $customer->mobile ?: '-' }}</span></td>
        <td class="as-amount" data-label="بدهکاری">{{ \App\Support\Currency::formatRial($customer->debt) }}</td>
        <td class="as-amount" data-label="بستانکاری">{{ \App\Support\Currency::formatRial($customer->credit) }}</td>
        <td class="as-balance {{ $statusClass }}" data-label="ماندهٔ حساب"><span class="as-status {{ $balance > 0 ? 'is-debt' : ($balance < 0 ? 'is-credit' : 'is-settled') }}">{{ $statusLabel }}</span><strong>{{ $balance === 0 ? '—' : \App\Support\Currency::formatRial(abs($balance)) }}</strong></td>
        <td class="as-action text-end">
            <a href="{{ $accountUrl }}" class="as-open" aria-label="مشاهده گردش حساب {{ $customer->display_name }}">گردش حساب <svg aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7"><path d="M19 12H5m7-7-7 7 7 7"/></svg></a>
        </td>
    </tr>
@endforeach
