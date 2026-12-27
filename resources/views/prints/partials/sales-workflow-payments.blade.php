<table class="sw-totals sw-payments" aria-label="برنامه پرداخت">
    <thead><tr><th colspan="3">برنامه پرداخت@if($workflow['proposal']) پیشنهادی@endif</th></tr></thead>
    <tbody>
        <tr><td class="sw-label" colspan="2">جمع نقدی</td><td>{{ $money($plan['cash']) }}</td></tr>
        @foreach($plan['cheques'] as $cheque)
            <tr>
                <td class="sw-label">چک {{ $num($loop->iteration) }}</td>
                <td><span class="sw-due">سررسید</span> <bdi dir="ltr">{{ $fa($cheque['due_date']) }}</bdi></td>
                <td>{{ $money($cheque['amount']) }}</td>
            </tr>
        @endforeach
        @if($plan['cheques'])
            <tr class="sw-plan-total sw-cheque-total">
                <td class="sw-label" colspan="2">جمع چک‌ها ({{ $num(count($plan['cheques'])) }} فقره)</td>
                <td>{{ $money(array_sum(array_column($plan['cheques'], 'amount'))) }}</td>
            </tr>
        @endif
        @if($workflow['dispatchFreight'] > 0)
            <tr class="sw-plan-total"><td class="sw-label" colspan="2">جمع توافق فروش، بدون کرایه</td><td>{{ $money($plan['total']) }}</td></tr>
        @endif
    </tbody>
</table>
