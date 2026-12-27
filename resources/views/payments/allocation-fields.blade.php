@php
    $editingShares = isset($existingShares);
    $allocationMode = $paymentOld('allocation_mode', $editingShares ? 'manual' : 'oldest');
    $openInvoices = collect($paymentInvoiceOptions)
        ->filter(fn ($row) => $row['remaining'] > 0)
        ->sortBy([['date', 'asc'], ['id', 'asc']]);
    $shares = $restorePayment ? (array) $paymentOld('allocations', []) : ($existingShares ?? []);
    $fa = fn ($value) => \App\Support\SalesActivityFormat::fa($value);
@endphp
<fieldset id="{{ $paymentModalId }}-allocation" class="col-12 payment-distribution" data-distribution
          @if(!$editingShares && !($splitSelected ?? false)) hidden disabled @endif>
    <legend class="visually-hidden">تقسیم مبلغ دریافت بین فاکتورهای باز</legend>
    <div class="distribution-panel">
        @if(!$editingShares && isset($netBalance) && $openInvoices->isNotEmpty() && $openInvoices->sum('remaining') !== (int) $netBalance)
            <div class="small text-muted mb-2">جمع ماندهٔ فاکتورها با ماندهٔ حساب یکسان نیست. پیش از تقسیم، اسناد مستقل و برگشت‌ها را بررسی کنید.</div>
        @endif
        <div class="distribution-toolbar" @if($openInvoices->isEmpty()) hidden @endif>
            <div class="distribution-choices" role="group" aria-label="روش تقسیم">
                <input class="btn-check" id="{{ $paymentModalId }}-oldest" name="allocation_mode" type="radio" value="oldest" @checked($allocationMode !== 'manual')>
                <label for="{{ $paymentModalId }}-oldest">از قدیمی‌ترین فاکتور</label>
                <input class="btn-check" id="{{ $paymentModalId }}-manual" name="allocation_mode" type="radio" value="manual" @checked($allocationMode === 'manual')>
                <label for="{{ $paymentModalId }}-manual">تقسیم دستی</label>
            </div>
            @if($openInvoices->isNotEmpty())
                <input class="form-control" data-share-search type="search" autocomplete="off" placeholder="جست‌وجوی شماره فاکتور" aria-label="جست‌وجوی شماره فاکتور">
            @endif
        </div>
        @if($openInvoices->isNotEmpty())
            <div class="distribution-list">
                <div class="distribution-line distribution-head" aria-hidden="true">
                    <span>فاکتور</span><span>مانده فعلی</span><span>سهم از دریافت (ریال)</span><span>مانده بعد</span>
                </div>
                @foreach($openInvoices as $option)
                    @php
                        $invoiceNumber = $fa($option['uuid']);
                        $shareValue = $shares[$option['id']] ?? '';
                    @endphp
                    <div class="distribution-line" data-share-row data-invoice-id="{{ $option['id'] }}"
                         data-number="{{ $option['uuid'] }}" data-remaining="{{ $option['remaining'] }}">
                        <div class="distribution-identity"><bdi>{{ $invoiceNumber }}</bdi><small dir="ltr">{{ $fa($option['date_label']) }}</small></div>
                        <div class="distribution-value"><small>مانده فعلی</small><bdi>{{ $fa(number_format($option['remaining'], 0, '.', '٬')) }}</bdi></div>
                        <label class="distribution-input">
                            <small>سهم از دریافت (ریال)</small>
                            <input type="text" inputmode="numeric" class="form-control" placeholder="۰" autocomplete="off"
                                   value="{{ is_scalar($shareValue) ? $shareValue : '' }}" data-rial data-rial-display="fa" data-share
                                   aria-label="سهم فاکتور {{ $invoiceNumber }} به ریال" @readonly($allocationMode !== 'manual')>
                        </label>
                        <div class="distribution-value"><small>مانده بعد</small><bdi data-after></bdi></div>
                    </div>
                @endforeach
                <p class="distribution-empty" data-no-matches hidden>فاکتوری با این شماره پیدا نشد.</p>
            </div>
            <div class="distribution-hidden-count" data-hidden-shares hidden></div>
        @else
            <p class="distribution-empty">این مشتری فاکتور باز ندارد.</p>
        @endif
        <div class="distribution-summary" aria-live="polite">
            <div><span data-share-count>جمع سهم‌ها</span><strong data-share-total></strong></div>
            <div><span data-remainder-label>مبلغ تخصیص‌نیافته</span><strong data-remainder></strong></div>
        </div>
        <p data-share-error class="distribution-error" role="alert" hidden></p>
        <label class="distribution-confirm" data-credit-prompt hidden>
            <input class="form-check-input m-0" name="confirm_credit" value="1" type="checkbox" disabled>
            <span>تأیید می‌کنم <b data-credit-amount></b> برای تخصیص بعدی در حساب مشتری بماند.</span>
        </label>
    </div>
</fieldset>
