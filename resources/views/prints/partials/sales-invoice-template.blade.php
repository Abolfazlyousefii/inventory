@if($printData['mode'] === 'warehouse' && !($printData['isCancelled'] ?? false))
    @include('prints.warehouse-sheet')
@else
@php
    $fmtDate = function ($value, string $format = 'Y/m/d H:i') {
        if (!$value) return '—';
        try { return \Morilog\Jalali\Jalalian::fromDateTime($value)->format($format); } catch (\Throwable $e) { return (string) $value; }
    };
    $digitMap = array_combine(preg_split('//u', '0123456789٠١٢٣٤٥٦٧٨٩', -1, PREG_SPLIT_NO_EMPTY), preg_split('//u', '۰۱۲۳۴۵۶۷۸۹۰۱۲۳۴۵۶۷۸۹', -1, PREG_SPLIT_NO_EMPTY));
    $fa = static fn ($value) => strtr((string) $value, $digitMap);
    $dash = fn ($value) => filled($value) ? $value : '—';
    $isWarehouseMode = $printData['mode'] !== 'customer';
    $isCancelled = $printData['isCancelled'] ?? false;
    $workflow = $printData['workflow'] ?? [];
    $num = static fn ($value) => $fa(preg_replace('/\B(?=(\d{3})+(?!\d))/', '٬', (string) (int) $value));
    $money = static fn ($value) => new \Illuminate\Support\HtmlString('<span class="print-money" dir="rtl"><bdi>'.$num($value).'</bdi>&nbsp;<span class="money-unit">ریال</span></span>');
    $totalQuantity = $printData['items']->sum('quantity');
@endphp
@if($printData['workflow']['proposal'] ?? false)
<div class="no-print">
    <button class="btn" type="button" onclick="window.close()">بازگشت به بررسی</button>
    <button class="btn btn-primary" type="button" onclick="window.print()">چاپ پیش‌نویس</button>
</div>
@else
<div class="no-print">
    <a class="btn" href="{{ $printData['backUrl'] }}">بازگشت</a>
    <div>
        @unless(($printData['customerWorkspace'] ?? false) || ($printData['dispatchCustomerCopy'] ?? false))
            <a class="btn" href="?mode=customer">نسخه مشتری</a>
            <a class="btn" href="?mode=warehouse">نسخه انبار</a>
        @endunless
        <button class="btn btn-primary" onclick="window.print()">{{ ($printData['dispatchCustomerCopy'] ?? false) ? 'چاپ نسخه مشتری' : 'چاپ' }}</button>
    </div>
</div>
@endif
<main class="invoice-page workflow-copy">
    @include('prints.partials.sales-workflow-customer')
    @unless($isWarehouseMode)
        @include('prints.partials.sales-workflow-summary', ['totals' => $printData['totals']])
        @unless($isCancelled)
            @include('prints.partials.sales-workflow-footer')
        @endunless
    @endunless
</main>
@endif
