<div class="hr-form-grid">
    @if($kind === 'payment')
        <label class="hr-span">نوع درخواست
            <select name="request_kind" data-hr-payment-kind required>
                @foreach(\App\Models\PersonnelEntry::PAYMENT_REQUESTS as $value => $label)
                    <option value="{{ $value }}" @selected(old('request_kind', 'advance') === $value)>{{ $label }}</option>
                @endforeach
            </select>
        </label>
    @endif
    <label>مبلغ به تومان
        <input name="amount_toman" inputmode="numeric" dir="ltr" data-rial data-rial-display="fa" data-rial-unit="toman" required maxlength="20" value="{{ old('amount_toman') }}" placeholder="مثلاً ۲٬۰۰۰٬۰۰۰">
    </label>
    <label>تاریخ پیشنهادی پرداخت
        <div class="hr-date-field">
            <input name="payment_date" value="{{ old('payment_date', \App\Services\Personnel\PersonnelDates::display(today())) }}" data-hr-date dir="ltr" maxlength="10" required>
            <button type="button" data-hr-calendar aria-label="انتخاب تاریخ پرداخت">@include('personnel.workflows.icon',['name'=>'calendar'])</button>
        </div>
    </label>
    <label class="hr-span">در وجه
        @if($kind === 'payment')
            <input name="beneficiary" value="{{ old('beneficiary') }}" data-hr-payment-beneficiary data-person-name="{{ auth()->user()->name }}" maxlength="255" placeholder="نام شخص یا شرکت دریافت‌کننده">
        @elseif($kind === 'advance')
            <input value="{{ auth()->user()->name }}" readonly>
        @else
            <input name="beneficiary" value="{{ old('beneficiary') }}" required maxlength="255" placeholder="نام شخص یا شرکت دریافت‌کننده">
        @endif
    </label>
    <label class="hr-span">بابت
        <textarea name="description" rows="3" required maxlength="1000" placeholder="{{ $kind === 'advance' ? 'علت درخواست مساعده' : 'مثلاً خرید ملزومات انبار' }}">{{ old('description') }}</textarea>
    </label>
    <details class="hr-span hr-payment-attachments">
        <summary>افزودن پیوست (اختیاری)</summary>
        <label class="hr-upload">فایل پیوست
            <input type="file" name="attachments[]" multiple accept=".pdf,.jpg,.jpeg,.png,.webp">
            <small>تا ۳ فایل PDF یا تصویر، هر فایل حداکثر ۱۰ مگابایت.</small>
        </label>
    </details>
</div>
<p class="hr-help">بعد از ارسال، مرحلهٔ جاری را در «درخواست‌های من» می‌بینید.</p>
