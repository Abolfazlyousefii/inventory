@php
    $quotaLabels = [
        'pending' => 'در انتظار اقدام', 'approved' => 'تأیید شده', 'rejected' => 'رد شده',
        'expired' => 'منقضی', 'cancelled' => 'لغو شده', 'stale' => 'نیازمند درخواست جدید', 'consumed' => 'مصرف شده',
    ];
    $linkedQuota = request()->query('quota_request');
    $quotaStatusFilter = request('quota_status', request()->filled('quota_request') ? 'all' : 'pending');
    $quotaDate = static fn ($value) => \App\Support\SalesActivityFormat::fa(\App\Support\JalaliDate::dateTime($value));
@endphp
<div class="sf-quota-requests" data-sq-pending-count="{{ (int) ($quotaPendingCount ?? 0) }}"
    data-sq-pending-url="{{ route('commercial.sales-activity.index', ['tab' => 'quota_requests', 'quota_status' => 'pending']) }}"
    @if(is_string($linkedQuota) && \Illuminate\Support\Str::isUuid($linkedQuota))
        data-sq-direct-url="{{ route('commercial.sales-activity.quota-requests.show', $linkedQuota) }}"
    @endif
>
    <form method="GET" action="{{ route('commercial.sales-activity.index') }}" class="sf-filters sf-quota-filters" data-sf-filter>
        <input type="hidden" name="tab" value="quota_requests">
        <label>وضعیت
            <select name="quota_status">
                @foreach($quotaLabels + ['all' => 'همه'] as $value => $label)
                    <option value="{{ $value }}" @selected($quotaStatusFilter === $value)>{{ $label }}</option>
                @endforeach
            </select>
        </label>
        <label class="sf-search">جستجو
            <input type="search" name="quota_q" maxlength="100" value="{{ request('quota_q') }}" placeholder="شماره درخواست، پیش‌فاکتور، مشتری یا فروشنده">
        </label>
        <label>از تاریخ
            <input type="text" name="quota_from" value="{{ request('quota_from') }}" placeholder="۱۴۰۵/۱۰/۰۱" dir="ltr" maxlength="10" data-jdp data-jdp-only-date autocomplete="off">
        </label>
        <label>تا تاریخ
            <input type="text" name="quota_to" value="{{ request('quota_to') }}" placeholder="۱۴۰۵/۱۰/۳۰" dir="ltr" maxlength="10" data-jdp data-jdp-only-date autocomplete="off">
        </label>
        @if(isset($members) && $members->isNotEmpty())
            <label>فروشنده
                <select name="quota_seller">
                    <option value="">همه فروشندگان مجاز</option>
                    @foreach($members as $member)
                        <option value="{{ $member->id }}" @selected((string) request('quota_seller') === (string) $member->id)>{{ $member->name }}</option>
                    @endforeach
                </select>
            </label>
        @endif
        <button type="submit" class="sf-button sf-primary">اعمال فیلتر</button>
    </form>

    <div class="sf-table-wrap">
        <table class="sf-table">
            <thead>
                <tr><th>درخواست و زمان ثبت</th><th>پیش‌فاکتور</th><th>مشتری</th><th>فروشنده / درخواست‌کننده</th><th>تنوع‌های مازاد</th><th>وضعیت</th><th>مهلت</th><th>بررسی</th></tr>
            </thead>
            <tbody>
            @forelse($quotaRequests as $approval)
                @php
                    $status = $approval->display_status ?? $approval->status;
                    $customerName = trim(($approval->customer?->first_name ?? '').' '.($approval->customer?->last_name ?? '')) ?: ($approval->customer?->company_name ?: '—');
                    $excessCount = collect($approval->items_snapshot ?? [])->where('result', 'approval_required')->count();
                    $deadline = $approval->approval_expires_at ?? $approval->expires_at;
                @endphp
                <tr>
                    <td><strong>{{ \App\Support\SalesActivityFormat::fa($approval->id) }}</strong><small><bdi dir="ltr">{{ $quotaDate($approval->requested_at) }}</bdi></small></td>
                    <td><a data-sf-open href="{{ route('commercial.sales-activity.quota-requests.show', $approval->uuid) }}"><bdi dir="ltr">{{ $approval->preinvoice_uuid ?: $approval->order?->uuid ?: '—' }}</bdi></a></td>
                    <td>{{ $customerName }}<small>کد مشتری {{ \App\Support\SalesActivityFormat::fa($approval->customer_id) }}</small></td>
                    <td>{{ $approval->seller?->name ?: $approval->requester?->name ?: '—' }}
                        @if($approval->requester_id != $approval->seller_id)<small>{{ $approval->requester?->name }}</small>@endif
                    </td>
                    <td>{{ \App\Support\SalesActivityFormat::number($excessCount) }}</td>
                    <td><span class="sf-quota-status is-{{ $status }}">{{ $quotaLabels[$status] ?? 'نامشخص' }}</span></td>
                    <td><bdi dir="ltr">{{ $quotaDate($deadline) }}</bdi></td>
                    <td><a class="sf-button" data-sf-open href="{{ route('commercial.sales-activity.quota-requests.show', $approval->uuid) }}">مشاهده جزئیات</a></td>
                </tr>
            @empty
                <tr><td colspan="8" class="sf-empty">@if($quotaStatusFilter === 'pending')درخواست فعالی در انتظار اقدام نیست. درخواست‌های پایان‌یافته را از فیلتر «منقضی» مشاهده کنید.@else درخواستی با این فیلترها پیدا نشد.@endif</td></tr>
            @endforelse
            </tbody>
        </table>
    </div>
    @if($quotaRequests instanceof \Illuminate\Contracts\Pagination\Paginator)
        {{ $quotaRequests->links() }}
    @endif
</div>
