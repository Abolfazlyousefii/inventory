<details class="statement-cheques d-print-none" data-customer-cheque-summary>
    <summary>
        <strong>چک‌های مشتری</strong>
        <span>{{ \App\Support\SalesActivityFormat::number($chequeSummary['in_hand']['count']) }} نزد شرکت</span>
        <span>{{ \App\Support\SalesActivityFormat::number($chequeSummary['deposited']['count']) }} در جریان وصول</span>
        @if($chequeSummary['bounced']['count'])
            <span class="is-bounced">{{ \App\Support\SalesActivityFormat::number($chequeSummary['bounced']['count']) }} برگشتی</span>
        @endif
        @if($chequeSummary['unallocated']['count'])
            <span>{{ \App\Support\SalesActivityFormat::number($chequeSummary['unallocated']['count']) }} بدون ارجاع کامل</span>
        @endif
        <span class="statement-cheques-toggle">جزئیات</span>
    </summary>
    <div class="statement-cheques-grid">
        @foreach($chequeSummary as $group => $bucket)
            @php
                $isRemainder = $group === 'unallocated';
                $target = ['customer_id' => $customer->id] + ($isRemainder ? ['link' => $group] : ['state' => $group]);
                $caption = $isRemainder ? 'ماندهٔ بدون ارجاع' : \App\Services\ReceivedChequeRegister::STATES[$group];
            @endphp
            <a @if($bucket['count']) href="{{ route('finance.cheques.index', $target) }}" @else aria-disabled="true" @endif data-group="{{ $group }}">
                <span>{{ $caption }} <b>{{ \App\Support\SalesActivityFormat::number($bucket['count']) }} چک</b></span>
                <strong>{{ \App\Support\SalesActivityFormat::number($bucket['amount']) }} <small>ریال</small></strong>
            </a>
        @endforeach
    </div>
    <p>وضعیت فعلی چک‌های جدید، مستقل از بازهٔ گردش حساب. ماندهٔ بدون ارجاع بخشی از مبلغ چک‌هاست و به جمع آن‌ها اضافه نمی‌شود.</p>
</details>
