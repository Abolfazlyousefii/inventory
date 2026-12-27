@php
    $company = $printData['company'];
    $legalText = $workflow['legalText'] ?? trim((string) config('sales_workflow.legal_text'));
    $bank = $printData['customerPayment'] ?? [];
    if (empty($printData['paymentWarning']) && !array_filter($bank, fn ($value) => filled($value))) {
        $bank = ['account' => $company['bank_account'] ?? '', 'iban' => $company['sheba'] ?? ''];
    }
@endphp
<footer class="sw-closing">
    @if(filled($legalText))
        <div class="sw-terms">{{ $fa($legalText) }}</div>
    @endif
    <table class="sw-signatures" aria-label="تأیید طرفین"><tbody>
        <tr><td>امضا و مهر فروشنده</td><td>امضای مشتری / تحویل‌گیرنده</td></tr>
    </tbody></table>
    <div class="sw-contact">
        <strong>{{ $fa($company['name']) }}</strong>
        @if(filled($company['address'] ?? null))<span>نشانی {{ $fa($company['address']) }}</span>@endif
        @if(filled($company['phone'] ?? null))<span>تلفن <bdi dir="ltr">{{ $fa($company['phone']) }}</bdi></span>@endif
    </div>
    @if(filled($printData['paymentWarning'] ?? null))
        <div class="sw-bank">{{ $printData['paymentWarning'] }}</div>
    @elseif(array_filter($bank, fn ($value) => filled($value)))
        <div class="sw-bank">
            <div>
                <strong>مشخصات واریز</strong>
                @if(filled($bank['name'] ?? null))<span>صاحب حساب <b>{{ $fa($bank['name']) }}</b></span>@endif
                @if(filled($bank['national_id'] ?? null))<span>شماره ملی <bdi dir="ltr">{{ $fa($bank['national_id']) }}</bdi></span>@endif
                @if(filled($bank['account'] ?? null))<span>شماره حساب <bdi dir="ltr">{{ $fa($bank['account']) }}</bdi></span>@endif
            </div>
            <div>
                @if(filled($bank['card'] ?? null))<span>شماره کارت <bdi dir="ltr">{{ $fa($bank['card']) }}</bdi></span>@endif
                @if(filled($bank['iban'] ?? null))<span>شماره شبا <bdi dir="ltr">{{ $fa($bank['iban']) }}</bdi></span>@endif
            </div>
        </div>
    @endif
</footer>
