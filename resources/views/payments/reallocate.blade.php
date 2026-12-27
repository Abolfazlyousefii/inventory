@php
    $existingShares = $payment->shares();
    $paymentModalId = 'receipt-'.$payment->id;
    $restorePayment = old('_payment_form') === $paymentModalId && old('version') === $version;
    $paymentOld = function ($key, $default = '') use ($restorePayment) {
        $value = $restorePayment ? old($key, $default) : $default;
        return is_scalar($value) || $key === 'allocations' ? $value : $default;
    };
@endphp
<link rel="stylesheet" href="{{ asset('css/payment-entry.css') }}?v={{ filemtime(public_path('css/payment-entry.css')) }}">
<details class="pm-card unified-payment-modal" data-payment-modal @if($restorePayment || request()->boolean('allocate') || !$payment->invoice_id) open @endif>
    <summary class="fw-bold">تقسیم بین فاکتورها</summary>
    <form method="POST" action="{{ route('account-statements.payments.update', [$customer, $payment]) }}" class="row g-3 mt-1 payment-fields" data-payment-entry>
        @csrf @method('PUT')
        <input type="hidden" name="operation" value="allocate">
        <input type="hidden" name="version" value="{{ $version }}">
        <input type="hidden" name="_payment_form" value="{{ $paymentModalId }}">
        <input type="hidden" name="amount" value="{{ $payment->amount }}">
        <div class="col-12 small text-muted">ماندهٔ هر فاکتور پیش از اعمال این دریافت نمایش داده می‌شود. تغییر سهم‌ها دریافت جدیدی ثبت نمی‌کند.</div>
        @include('payments.allocation-fields')
        <div class="col-12">
            <label for="allocation-reason" class="form-label">دلیل تغییر سهم فاکتورها</label>
            <input id="allocation-reason" class="form-control" name="reason" minlength="5" maxlength="1000" required value="{{ $paymentOld('reason') }}">
        </div>
        <div class="col-12"><button class="btn btn-primary" type="submit">ذخیره سهم فاکتورها</button></div>
    </form>
</details>
@push('scripts')<script src="{{ asset('js/payment-entry.js') }}?v={{ filemtime(public_path('js/payment-entry.js')) }}" defer></script>@endpush
