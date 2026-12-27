@php
    $statementParams = ['customer' => $customer] + request()->only(['from', 'to', 'page']);
    $withoutLimit = !\Illuminate\Support\Facades\Schema::hasTable('sales_credit_policies')
        || !\Illuminate\Support\Facades\DB::table('sales_credit_policies')
        ->where('customer_id', $customer->id)->exists();
@endphp
<div class="modal fade d-print-none" id="openAccountPermissionModal" tabindex="-1"
     aria-labelledby="openAccountPermissionTitle" aria-hidden="true" dir="rtl">
    <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable">
        <form class="modal-content" method="POST" action="{{ route('account-statements.open-account.update', $statementParams) }}">
            @csrf
            @method('PUT')
            <input type="hidden" name="version" value="{{ $openAccountHistory->first()?->id ?? 0 }}">
            <input type="hidden" name="allowed" value="{{ $hasOpenAccount ? 0 : 1 }}">
            <div class="modal-header justify-content-between gap-3">
                <h2 class="modal-title fs-5" id="openAccountPermissionTitle">مجوز فروش حساب‌باز</h2>
                <button type="button" class="btn-close m-0" data-bs-dismiss="modal" aria-label="بستن"></button>
            </div>
            <div class="modal-body">
                <strong>{{ $customer->display_name }}</strong>
                <span class="small text-body-secondary"> · کد {{ \App\Support\SalesActivityFormat::fa($customer->crm_customer_id ?: $customer->id) }}</span>
                <p class="mt-2 mb-0">
                    @if($hasOpenAccount)
                        پس از لغو، مالی نمی‌تواند فروش حساب‌باز این مشتری را تأیید کند. فاکتورهای صادرشده تغییری نمی‌کنند.
                    @else
                        مدیر فروش می‌تواند تمام یا بخشی از مبلغ فاکتور را به حساب مشتری بگذارد. صدور فاکتور همچنان به تأیید مالی نیاز دارد.
                    @endif
                </p>
                @if(!$hasOpenAccount && $withoutLimit)
                    <p class="small text-warning-emphasis mt-2 mb-0">برای این مشتری سقفی تعیین نشده است. فعال‌سازی مستقیم، فروش حساب‌باز را بدون سقف مجاز می‌کند.</p>
                @endif
                @if($openAccountHistory->isNotEmpty())
                    <details class="mt-3 border-top pt-2 small">
                        <summary class="text-body-secondary">آخرین تغییرات مجوز</summary>
                        @foreach($openAccountHistory as $change)
                            <div class="d-flex flex-wrap gap-2 mt-2">
                                <b>{{ $change->allowed ? 'فعال‌سازی' : 'لغو مجوز' }}</b>
                                <span>{{ $change->actor }}</span>
                                <bdi dir="ltr" class="me-auto text-body-secondary">{{ \App\Support\SalesActivityFormat::dateTime($change->created_at) }}</bdi>
                            </div>
                        @endforeach
                    </details>
                @endif
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">انصراف</button>
                <button type="submit" class="btn {{ $hasOpenAccount ? 'btn-outline-danger' : ($withoutLimit ? 'btn-outline-secondary' : 'btn-primary') }}">
                    {{ $hasOpenAccount ? 'لغو مجوز حساب‌باز' : 'فعال‌سازی حساب‌باز'.($withoutLimit ? ' بدون سقف' : '') }}
                </button>
            </div>
        </form>
    </div>
</div>
