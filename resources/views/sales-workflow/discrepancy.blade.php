@extends('layouts.app')
@php
    use App\Support\SalesActivityFormat as Fmt;
    use App\Services\SalesWorkflow\SaleDiscrepancy;
    $finance = is_array($proposal);
    $heading = $finance ? 'تطبیق مجدد فاکتور' : 'اعلام مغایرت';
    $params = ['uuid' => $invoice->uuid] + ($context ?? []);
    $back = $finance ? route('preinvoice.draft.index',['tab'=>'reapprovals']) : route('vouchers.sales.queue.collect', $params);
    $num = static fn ($value) => Fmt::number($value);
    $before = (int) $invoice->total;
    $after = $proposal['total'] ?? $before;
    $discount = $proposal['discount'] ?? (int) $invoice->invoice_discount_amount;
    $fee = (int) $invoice->sales_increase;
    $prior = is_string(old('items_json')) ? json_decode(old('items_json'), true, 4) : old('qty');
    $prior = is_array($prior) && old('version') === $version ? $prior : ($workspaceCounts ?? []);
    $oldDiscount = old('discount');
    $oldReason = old('reason');
    $paymentOnly = $finance && $proposal['kind'] === 'payment';
@endphp
@section('title', $heading)
@push('styles')
<link rel="stylesheet" href="{{ asset('css/sale-discrepancy.css') }}?v={{ filemtime(public_path('css/sale-discrepancy.css')) }}">
@endpush
@section('content')
<div class="sd-page" dir="rtl">
    <header class="sd-header">
        <div><h1>{{ $heading }}</h1><span>فاکتور <bdi>{{ Fmt::fa($invoice->uuid) }}</bdi> · {{ Fmt::fa($invoice->customer_name) }}</span></div>
        <a href="{{ $back }}">{{ $finance ? 'بازگشت به صف' : 'بازگشت به جمع‌آوری' }} <span aria-hidden="true">←</span></a>
    </header>
    @if($errors->any())<div class="sd-alert" role="alert">{{ Fmt::fa($errors->first()) }}</div>@endif
    <form method="post" id="sd-form" action="{{ route($finance ? 'finance.invoices.decide' : 'vouchers.sales.queue.report',$params) }}" data-fee="{{ $pricing ? $fee : 0 }}">
        @csrf
        <input type="hidden" name="version" value="{{ $version }}">
        @if($finance)
            <input type="hidden" name="request_id" value="{{ $proposal['id'] }}">
            <section class="sd-message">
                <strong>{{ SaleDiscrepancy::KINDS[$proposal['kind']] }}</strong>
                <span>{{ Fmt::fa($proposal['actor']) }}</span>
                <p>{{ Fmt::fa($proposal['reason']) }}</p>
            </section>
        @endif
        <div class="sd-grid">
            <section class="sd-block">
                <div class="sd-title"><h2>{{ $paymentOnly ? 'دریافت‌های فاکتور' : 'اقلام فاکتور' }}</h2>
                    @if(!$finance)
                        <select name="kind" aria-label="نوع مغایرت" required>
                            @foreach(SaleDiscrepancy::KINDS as $key=>$label)
                                @continue($key === 'payment' || ($key === 'discount' && !$pricing))
                                <option value="{{ $key }}" @selected(old('kind') === $key)>{{ $label }}</option>
                            @endforeach
                        </select>
                    @else
                        @if(\App\Support\PageAccessCatalog::userCanRoute(auth()->user(), 'invoices.show'))
                            <a href="{{ route('invoices.show',$invoice->uuid) }}" target="_blank" rel="noopener">مشاهدهٔ فاکتور ↗</a>
                        @endif
                    @endif
                </div>
                @unless($paymentOnly)
                <div class="sd-row sd-caption"><span>کالا و تنوع</span><span>فاکتور</span><span>{{ $finance ? 'پیشنهادی' : 'تعداد واقعی' }}</span></div>
                @foreach($invoice->items as $item)
                    @php
                        $qty = (int)$item->quantity;
                        $target = $proposal['quantities'][$item->id] ?? $prior[$item->id] ?? $qty;
                        $name = $item->product?->name ?: 'کالا';
                        $variant = $item->variant?->variant_name ?: $item->variant?->variant_code;
                    @endphp
                    <div class="sd-row {{ $finance && $target != $qty ? 'sd-changed' : '' }}">
                        <div><b>{{ Fmt::fa($name) }}</b>
                            <small>{{ Fmt::fa($variant) }} · {{ $item->source_warehouse_id === null ? 'مرکزی' : 'شوروم' }}@if($pricing) · {{ $num($item->price) }} ریال@endif</small>
                        </div>
                        <span>{{ $num($qty) }}</span>
                        @if($finance)
                            <strong>{{ $target ? $num($target) : 'حذف' }}</strong>
                        @else
                            <input name="qty[{{ $item->id }}]" data-row="{{ $item->id }}" data-max="{{ $qty }}"
                                @if($pricing) data-price="{{ (int)$item->price }}" @endif
                                inputmode="numeric" autocomplete="off" dir="ltr" required value="{{ Fmt::fa(is_scalar($target) ? $target : $qty) }}"
                                aria-label="تعداد واقعی {{ $name }} {{ $variant }}">
                        @endif
                    </div>
                @endforeach
                @if(!$finance)<p class="sd-hint">برای حذف یک ردیف، تعداد آن را صفر وارد کنید.</p>@endif
                @endunless
                @if($finance)
                    <div class="sd-title sd-payment-title"><b>مبالغ ثبت‌شده</b><span>ریال</span></div>
                    @if($offset)
                        <div class="sd-line"><span>بستانکاری حساب مشتری</span><bdi>{{ $num($offset) }}</bdi></div>
                    @endif
                    @forelse($invoice->appliedPayments() as $payment)
                        <div class="sd-line"><span>{{ $payment->method === 'cheque' ? 'چک' : 'نقدی' }} <bdi>{{ Fmt::fa($payment->payment_identifier) }}</bdi>@if(isset($invoice->preinvoiceOrder->sales_terms['customer_credit']['receipt_shares'][$payment->id])) · از بستانکاری @endif</span><bdi>{{ $num($payment->invoiceShare()) }}</bdi></div>
                    @empty
                        @unless($offset)<p class="sd-hint">دریافتی به این فاکتور وصل نشده است.</p>@endunless
                    @endforelse
                    @if($warning || $short)
                        <div class="sd-alert">{{ $warning ?: 'ابتدا دریافت کسری را به همین فاکتور ارجاع دهید. سپس صفحه را تازه کنید.' }}
                            @if(\App\Support\PageAccessCatalog::userCanRoute(auth()->user(), 'account-statements.show'))
                                <a href="{{ route('account-statements.show',$invoice->customer_id) }}" target="_blank" rel="noopener">گردش حساب مشتری ↗</a>
                            @endif
                        </div>
                    @endif
                @endif
            </section>
            <aside class="sd-block sd-aside">
                @if($pricing)
                    <div class="sd-title"><h2>تطبیق مبلغ</h2><span>ریال</span></div>
                    <div class="sd-line"><span>مبلغ فعلی</span><bdi>{{ $num($before) }}</bdi></div>
                    @if($finance)
                        @if($proposal['old_discount'] !== $discount)
                            <div class="sd-line"><span>تخفیف قبلی</span><bdi>{{ $num($proposal['old_discount']) }}</bdi></div>
                        @endif
                        <div class="sd-line"><span>تخفیف کل</span><bdi>{{ $num($discount) }}</bdi></div>
                    @else
                        <label class="sd-line" for="sd-discount">تخفیف کل
                            <input id="sd-discount" name="discount" value="{{ Fmt::fa(is_scalar($oldDiscount) ? $oldDiscount : $num($discount)) }}" inputmode="numeric" dir="ltr" required>
                        </label>
                    @endif
                    @if($fee)<div class="sd-line"><span>کارمزد قبلی</span><bdi>{{ $num($fee) }}</bdi></div>@endif
                    <div class="sd-line sd-final"><strong>مبلغ پس از اصلاح</strong><output id="sd-total">{{ $num($after) }}</output></div>
                    @if($finance)
                        <div class="sd-line"><span>{{ $offset ? 'جمع دریافت و بستانکاری' : 'جمع دریافت' }}</span><bdi>{{ $num($paid) }}</bdi></div>
                        @if($proposal['open_amount'])
                            <div class="sd-line"><span>سقف حساب‌باز باقیمانده</span><bdi>{{ $num($proposal['open_amount']) }}</bdi></div>
                        @endif
                        @if(!$warning && $paid > $after)
                            <div class="sd-line sd-credit"><strong>مازاد به نفع مشتری</strong><bdi>{{ $num($paid - $after) }}</bdi></div>
                        @elseif($short)
                            <div class="sd-line sd-short"><strong>کسری دریافت</strong><bdi>{{ $num($short) }}</bdi></div>
                        @endif
                    @endif
                @endif
                <div class="sd-decision">
                    <label for="sd-reason">{{ $finance ? 'توضیح تصمیم مالی' : 'دلیل مغایرت' }}</label>
                    <textarea id="sd-reason" name="reason" minlength="3" maxlength="1000" required rows="3" placeholder="{{ $finance ? 'نتیجهٔ بررسی را بنویسید' : 'مثلاً دو عدد از رنگ مشکی موجود نبود' }}">{{ is_string($oldReason) ? $oldReason : '' }}</textarea>
                    @if($finance)
                        <button class="sd-approve" name="decision" value="approve" @disabled($warning || $short)>{{ $paymentOnly ? 'تأیید و بازگشت به صف ارسال' : 'تأیید و بازگشت به جمع‌آوری' }}</button>
                        <button class="sd-secondary" name="decision" value="return">برگشت به انبار بدون اصلاح</button>
                    @else
                        <button class="sd-approve">ارجاع به مالی</button>
                        <small>تا تأیید مالی، فاکتور و موجودی تغییر نمی‌کنند.</small>
                    @endif
                </div>
            </aside>
        </div>
    </form>
</div>
@if(!$finance)
<script>
(() => {
    const form = document.getElementById('sd-form');
    const inputs = Array.from(form.querySelectorAll('[data-row]'));
    const output = document.getElementById('sd-total');
    const price = document.getElementById('sd-discount');
    const normalize = s => s.replace(/[۰-۹]/g,c=>'۰۱۲۳۴۵۶۷۸۹'.indexOf(c)).replace(/[٠-٩]/g,c=>'٠١٢٣٤٥٦٧٨٩'.indexOf(c));
    const fa = s => s.replace(/\d/g,c=>'۰۱۲۳۴۵۶۷۸۹'[c]);
    const total = () => {
        let value = Number(form.dataset.fee);
        for (const field of inputs) {
            const n = normalize(field.value.trim()), valid = /^\d+$/.test(n) && Number(n) <= Number(field.dataset.max);
            field.setCustomValidity(valid ? '' : 'عددی از صفر تا تعداد فاکتور وارد کنید.');
            field.closest('.sd-row').classList.toggle('sd-changed', !valid || Number(n) !== Number(field.dataset.max));
            if (output) value += valid ? Number(n) * Number(field.dataset.price) : NaN;
        }
        if (output) {
            const amount = normalize(price.value).replace(/[٬,]/g,'');
            value -= /^\d+$/.test(amount) ? Number(amount) : NaN;
            output.textContent = Number.isSafeInteger(value) && value > Number(form.dataset.fee) ? value.toLocaleString('fa-IR') : '—';
        }
    };
    form.addEventListener('input', e => {
        if (e.target.matches('input')) {
            const pos = e.target.selectionStart;
            e.target.value = fa(normalize(e.target.value));
            if (pos !== null) e.target.setSelectionRange(pos, pos);
            total();
        }
    });
    form.addEventListener('formdata', e => {
        const items = {};
        for (const field of inputs) {
            items[field.dataset.row] = normalize(field.value);
            e.formData.delete(field.name);
        }
        e.formData.set('items_json', JSON.stringify(items));
    });
    total();
})();
</script>
@endif
@endsection
