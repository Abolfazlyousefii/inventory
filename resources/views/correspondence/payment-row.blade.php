<li class="co-mail-item" data-co-payment-kind="{{ $item->kind }}">
    <a class="co-mail-row" href="{{ route(\App\Models\PersonnelEntry::inboxRoutePrefix($item->kind).'.show', $item) }}">
        <div class="co-mail-main">
            <span class="co-mail-icon">@include('correspondence.icon',['icon'=>'file'])</span>
            <div class="co-mail-text">
                <strong class="co-letter-link">{{ $item->description }}</strong>
                <span class="co-mail-sub"><span class="ci-reply-label">{{ $paymentLabels[$item->kind] }}</span><bdi>شماره {{ $fa($item->id) }}</bdi><span>{{ $fa(str_replace(',', '٬', number_format((int) $item->payload['amount_rial']))) }} ریال</span></span>
                @if($item->status === 'rejected' && ($rejection = $item->events->first()))
                    <span class="co-mail-sub">علت رد: {{ $rejection->body }}</span>
                @endif
            </div>
        </div>
        <div class="co-mail-sender"><span class="co-mobile-label">فرستنده</span>{{ $item->user?->name }}</div>
        <div class="co-mail-status"><span @class(['co-status','co-status-completed'=>in_array($item->status, \App\Models\PersonnelEntry::PAYMENT_ARCHIVE, true)])>{{ $item->label() }}</span>@if($item->status === 'awaiting_payment' && ($item->payload['payout_review_required'] ?? false))<span class="co-pill">بررسی واریز قبلی</span>@endif @if($current = $item->steps->firstWhere('status','pending'))<span class="co-pill">نزد {{ $current->approver_name }}</span>@endif</div>
        <div class="co-mail-date"><span class="co-mobile-label">تاریخ ارسال</span>{{ \App\Support\JalaliDate::dateTime($item->submitted_at ?? $item->created_at) }}</div>
        <span class="co-mail-open"><span class="co-sr-only">مشاهده درخواست</span>@include('correspondence.icon',['icon'=>'arrow'])</span>
    </a>
</li>
