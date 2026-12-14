<div id="hrEntryList" class="ci-request-results">
    @if($entries->isEmpty())
        <div class="co-empty">
            <span class="co-empty-icon">@include('correspondence.icon',['icon'=>'file'])</span>
            <h3>{{ $team ? 'درخواستی برای بررسی در این فهرست نیست' : 'درخواستی در این فهرست نیست' }}</h3>
            @if(!$team && $canUse)<a class="co-button" href="{{ route($workflowPrefix.'.create') }}">ثبت درخواست جدید</a>@endif
        </div>
    @else
        <div class="co-mail-list">
            <div class="co-mail-head" aria-hidden="true"><span>بابت درخواست</span><span>درخواست‌کننده</span><span>وضعیت</span><span>تاریخ ثبت</span><span></span></div>
            <ul class="co-mail-items">
                @foreach($entries as $item)
                    <li class="co-mail-item">
                        <a class="co-mail-row" href="{{ route($workflowPrefix.'.show',$item->id) }}">
                            <div class="co-mail-main">
                                <span class="co-mail-icon">@include('correspondence.icon',['icon'=>'file'])</span>
                                <div class="co-mail-text">
                                    <strong class="co-letter-link">{{ $item->description }}</strong>
                                    <span class="co-mail-sub"><bdi>شماره {{ $item->id }}</bdi><span>{{ number_format(intdiv((int) ($item->payload['amount_rial'] ?? 0), 10)) }} تومان</span></span>
                                    @if($item->status === 'rejected' && ($rejection = $item->events->firstWhere('action', 'reject')))
                                        <span class="co-mail-sub">علت رد: {{ $rejection->body }}</span>
                                    @endif
                                </div>
                            </div>
                            <div class="co-mail-sender"><span class="co-mobile-label">درخواست‌کننده</span>{{ $item->user?->name }}</div>
                            <div class="co-mail-status"><span @class(['co-status','co-status-completed'=>$item->status === 'approved'])>{{ $item->label() }}</span>@if($current = $item->steps->firstWhere('status','pending'))<span class="co-pill">نزد {{ $current->approver_name }}</span>@endif</div>
                            <div class="co-mail-date"><span class="co-mobile-label">تاریخ ثبت</span>{{ \App\Services\Personnel\PersonnelDates::display($item->created_at, 'Y/m/d H:i') }}<small>پرداخت پیشنهادی {{ \App\Services\Personnel\PersonnelDates::display($item->start_date) }}</small></div>
                            <span class="co-mail-open"><span class="co-sr-only">مشاهده درخواست</span>@include('correspondence.icon',['icon'=>'arrow'])</span>
                        </a>
                    </li>
                @endforeach
            </ul>
        </div>
        @if($entries->hasPages())<div class="co-pagination hr-pagination">{{ $entries->links() }}</div>@endif
    @endif
</div>
