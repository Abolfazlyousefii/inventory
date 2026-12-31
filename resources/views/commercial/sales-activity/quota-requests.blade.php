@php
    $fa = [\App\Support\SalesActivityFormat::class, 'fa'];
    $num = [\App\Support\SalesActivityFormat::class, 'number'];
    $time = [\App\Support\SalesActivityFormat::class, 'dateTime'];
    $quotaLabels = [
        'pending' => 'در انتظار من', 'all' => 'همه و سوابق', 'approved' => 'تأیید شده',
        'consumed' => 'ارسال شده', 'rejected' => 'رد شده', 'expired' => 'منقضی',
        'cancelled' => 'لغو شده', 'stale' => 'نیاز به درخواست جدید',
    ];
    $linkedQuota = request()->query('quota_request');
    $statusFilter = request('quota_status') ?: ($linkedQuota ? 'all' : 'pending');
    $advanced = !in_array($statusFilter, ['pending','all'], true) || request()->anyFilled(['quota_seller','quota_from','quota_to']);
    $quotaRoute = 'sales-workflow.index';
    $scope = ['filter'=>'quota'];
    $pendingUrl = route($quotaRoute, $scope);
    $historyUrl = route($quotaRoute, $scope + ['quota_status'=>'all']);
@endphp
<div class="sf-quota-requests" data-sq-pending-count="{{ (int) $quotaPendingCount }}" data-sq-pending-url="{{ $pendingUrl }}"
    @if(is_string($linkedQuota) && \Illuminate\Support\Str::isUuid($linkedQuota))
        data-sq-direct-url="{{ route('commercial.sales-activity.quota-requests.show', $linkedQuota) }}"
    @endif
>
    <div class="q-inbox-bar">
        <nav class="q-switch" aria-label="درخواست‌های سهمیه فروش">
            <a data-sf-nav href="{{ $pendingUrl }}" @if($statusFilter === 'pending') aria-current="page" @endif>در انتظار من</a>
            <a data-sf-nav href="{{ $historyUrl }}" @if($statusFilter !== 'pending') aria-current="page" @endif>همه و سوابق</a>
        </nav>
        <form class="q-query" role="search" method="get" action="{{ route($quotaRoute) }}" data-sf-filter>
            @foreach($scope as $name => $value)<input type="hidden" name="{{ $name }}" value="{{ $value }}">@endforeach
            <div class="q-search">
                <input type="search" aria-label="جست‌وجوی درخواست سهمیه" name="quota_q" maxlength="100" value="{{ request('quota_q') }}" placeholder="پیش‌فاکتور، مشتری یا فروشنده">
                <button type="submit" aria-label="جست‌وجو"><svg width="19" height="19" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><circle cx="10.5" cy="10.5" r="7"/><path d="m16 16 5 5"/></svg></button>
            </div>
            <details class="q-filters" @if($advanced) open @endif>
                <summary>
                    <svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-linecap="round" stroke-width="1.8" aria-hidden="true"><path d="M3 7h3m5 0h10M3 17h10m5 0h3"/><circle cx="8.5" cy="7" r="2.5"/><circle cx="15.5" cy="17" r="2.5"/></svg>
                    فیلترها
                </summary>
                <div class="sf-filters">
                    <label>وضعیت
                        <select name="quota_status">
                            @foreach($quotaLabels as $value => $label)
                                <option value="{{ $value }}" @selected($statusFilter === $value)>{{ $label }}</option>
                            @endforeach
                        </select>
                    </label>
                    @if($members->isNotEmpty())
                        <label>فروشنده
                            <select name="quota_seller">
                                <option value="">همه فروشندگان</option>
                                @foreach($members as $member)
                                    <option value="{{ $member->id }}" @selected((string) request('quota_seller') === (string) $member->id)>{{ $member->name }}</option>
                                @endforeach
                            </select>
                        </label>
                    @endif
                    @foreach(['quota_from'=>'از تاریخ','quota_to'=>'تا تاریخ'] as $name => $label)
                        <label>{{ $label }}<input type="text" name="{{ $name }}" value="{{ request($name) }}" dir="ltr" maxlength="10" data-jdp data-jdp-only-date autocomplete="off"></label>
                    @endforeach
                    <button class="sf-button sf-primary" type="submit">اعمال فیلتر</button>
                </div>
            </details>
        </form>
    </div>
    @if($advanced || request()->filled('quota_q'))
        <div class="q-results"><span>{{ $num($quotaRequests->total()) }} نتیجه</span>
            <a data-sf-nav href="{{ $statusFilter === 'pending' ? $pendingUrl : $historyUrl }}">پاک کردن فیلترها</a>
        </div>
    @endif
    <div class="q-inbox-list">
        @forelse($quotaRequests as $approval)
            @php
                $status = $approval->display_status ?? $approval->status;
                $pending = $status === 'pending';
                $mine = $pending && !$approval->executive_id;
                $escalate = $mine && $approval->requiresExecutive();
                $customer = $approval->customer?->display_name ?: ($approval->customer?->company_name ?: 'مشتری '.$approval->customer_id);
                $exceptions = collect($approval->items_snapshot ?? [])->whereIn('result', ['approval_required','absolute_limit']);
                $label = !$pending ? ($quotaLabels[$status] ?? 'بسته شده')
                    : (!$mine ? 'نزد مدیر اجرایی' : ($escalate ? 'نیاز به ارجاع' : 'بررسی مدیر فروش'));
                $deadline = $status === 'approved' ? $approval->approval_expires_at : ($pending ? $approval->expires_at : null);
                $mins = $deadline ? max(0, (int) ceil(($deadline->timestamp - now()->timestamp) / 60)) : 0;
            @endphp
            <a class="q-row" data-sf-open data-sq-detail="{{ route('commercial.sales-activity.quota-requests.show', $approval->uuid) }}"
               href="{{ route('commercial.special-sales.index', ['request'=>$approval->uuid]) }}" data-order="{{ $approval->preinvoice_uuid }}">
                <span class="q-person"><strong>{{ $fa($customer) }}</strong>
                    <small>پیش‌فاکتور <bdi>{{ $fa($approval->preinvoice_uuid ?: '—') }}</bdi> · {{ $approval->seller?->name ?: $approval->requester?->name ?: '—' }}</small>
                </span>
                <span class="q-excess"><strong>{{ $num($exceptions->count()) }} تنوع مازاد</strong>
                    <small>{{ $fa($exceptions->first()['product'] ?? '—') }}</small>
                </span>
                <span class="q-stage">
                    <span class="sf-quota-status {{ $pending ? ($escalate ? 'is-pending' : ($mine ? 'is-direct' : '')) : 'is-'.$status }}">{{ $label }}</span>
                    @if($mine)<small>{{ $escalate ? 'بیش از ۵۰٪' : 'تا ۵۰٪' }}</small>@endif
                </span>
                <span @class(['q-deadline','is-urgent'=>$deadline && $mins <= 120])>
                    @if($deadline)
                        <strong>{{ $mins >= 60 ? $num(intdiv($mins,60)).' ساعت و ' : '' }}{{ $num($mins%60) }} دقیقه</strong>
                        <small>{{ $status === 'approved' ? 'تا ثبت نهایی' : 'تا پایان مهلت' }}</small>
                    @else
                        <small>زمان درخواست</small><bdi dir="ltr">{{ $time($approval->requested_at) }}</bdi>
                    @endif
                </span>
                <span class="q-open">{{ $mine ? 'بررسی' : 'مشاهده' }}
                    <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="m15 6-6 6 6 6"/></svg>
                </span>
            </a>
        @empty
            <div class="q-empty">
                @if($advanced || request()->filled('quota_q'))
                    درخواستی با این مشخصات پیدا نشد.
                @elseif($statusFilter === 'pending')
                    <strong>درخواست فعالی در انتظار اقدام نیست.</strong>
                    <a data-sf-nav href="{{ $historyUrl }}">مشاهدهٔ سوابق</a>
                @else
                    هنوز درخواستی ثبت نشده است.
                @endif
            </div>
        @endforelse
    </div>
    @if($quotaRequests->hasPages())
        <nav class="sf-pagination" aria-label="صفحات درخواست‌های سهمیه">
            @if($quotaRequests->previousPageUrl())<a data-sf-nav href="{{ $quotaRequests->previousPageUrl() }}">قبلی</a>@endif
            <span>صفحهٔ {{ $num($quotaRequests->currentPage()) }} از {{ $num($quotaRequests->lastPage()) }}</span>
            @if($quotaRequests->nextPageUrl())<a data-sf-nav href="{{ $quotaRequests->nextPageUrl() }}">بعدی</a>@endif
        </nav>
    @endif
</div>
