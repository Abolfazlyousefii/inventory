@php
    $fee = $workflow['fee'] ?? ($totals['total'] - $totals['subtotalAfterDiscount'] - $totals['shipping']);
    $balance = $printData['accountBalance'] ?? null;
@endphp
<section class="sw-settlement">
    <table class="sw-totals" aria-label="مبالغ فاکتور">
        <tbody>
            <tr><td class="sw-label">مبلغ کل قبل از تخفیف</td><td>{{ $money($totals['subtotal']) }}</td></tr>
            <tr><td class="sw-label">تخفیف کل فاکتور</td><td>{{ $money($totals['discount']) }}</td></tr>
            <tr><td class="sw-label">هزینه ارسال و بسته‌بندی</td><td>{{ $money($totals['shipping']) }}</td></tr>
            @unless($workflow['spreadFee'] ?? false)
                <tr><td class="sw-label">{{ $fee < 0 ? 'تعدیل گرد کردن اقساط' : 'کارمزد فروش شرایطی' }}</td><td>{{ $money($fee) }}</td></tr>
            @endunless
            <tr class="sw-final">
                <td class="sw-label">{{ $isCancelled ? 'مبلغ سند پیش از لغو یا انقضا' : 'مبلغ نهایی فاکتور' }}</td>
                <td>{{ $money($totals['total']) }}</td>
            </tr>
        </tbody>
    </table>
    @if(!$isCancelled && ($balance['amount'] ?? 0) > 0 && $balance['status'] === 'بدهکار')
        <table class="sw-debt"><tbody><tr>
            <td>مانده بدهکاری مشتری<br><small>تا زمان چاپ <bdi dir="ltr">{{ \App\Support\SalesActivityFormat::date($balance['asOf']) }}</bdi></small></td>
            <td>{{ $money($balance['amount']) }}</td>
        </tr></tbody></table>
    @endif
</section>
