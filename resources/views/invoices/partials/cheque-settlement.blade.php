@php
    use App\Services\InvoiceChequeSettlement as Settlement;
    use App\Support\SalesActivityFormat as Fmt;
    $money = static fn ($value) => $value === null ? 'نامشخص' : Fmt::fa(number_format($value, 0, '.', '٬')).' ریال';
    $mayManage = !($customerReadOnly ?? false) && $canHandleFinanceActions
        && Settlement::canManage(auth()->user()) && \App\Models\Cheque::tracksCollection();
    $showBank = $canHandleFinanceActions && !($customerReadOnly ?? false);
    $editingId = is_numeric(old('_collection_cheque')) ? (int) old('_collection_cheque') : 0;
    $today = Fmt::date(now('Asia/Tehran'));
@endphp
<link rel="stylesheet" href="{{ asset('css/invoice-cheques.css') }}?v={{ filemtime(public_path('css/invoice-cheques.css')) }}">
<details class="ic-panel" id="invoice-cheques" data-invoice-cheques @if($editingId || session('cheque_saved')) open @endif>
    <summary class="ic-summary">
        <span class="ic-title">
            <svg aria-hidden="true" width="21" height="21" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round"><rect x="2" y="5" width="20" height="14" rx="2"/><path d="M6 10h5M6 14h3m5 0 2 2 3-4"/></svg>
            <span>چک‌های فاکتور<small>{{ Fmt::number($settlement['rows']->where('split_cash', false)->count()) }} فقره</small></span>
        </span>
        <span class="ic-metrics">
            @foreach(Settlement::LABELS as $key => $label)
                @if(isset($settlement['totals'][$key]))
                    <span class="ic-metric ic-{{ $key }}">
                        <small><i></i>{{ $label }} ({{ Fmt::number($settlement['totals'][$key]['count']) }})</small>
                        <strong>{{ $money($settlement['totals'][$key]['amount']) }}</strong>
                    </span>
                @endif
            @endforeach
            <span class="ic-metric ic-outstanding">
                <small>مانده تا وصول</small>
                <strong>{{ $money($settlement['outstanding']) }}</strong>
            </span>
        </span>
        <span class="ic-toggle"><span>جزئیات</span><svg width="16" height="16" viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path d="m4 8 6 6 6-6"/></svg></span>
    </summary>
    @if(session('cheque_saved'))<div class="ic-message text-success" role="status">{{ session('cheque_saved') }}</div>@endif
    @if($editingId && $errors->any())<div class="ic-message text-danger" role="alert">{{ $errors->first() }}</div>@endif
    @if(isset($settlement['totals']['conflict']))
        <div class="ic-message text-danger">مشخصات دریافت و چک هم‌خوان نیست. تا بررسی مالی، مانده تا وصول محاسبه نمی‌شود.</div>
    @elseif($settlement['outstanding'] === null)
        <div class="ic-message">مبلغ مصوب فاکتور نیاز به بررسی مالی دارد.</div>
    @elseif(isset($settlement['totals']['unknown']))
        <div class="ic-message">وصول چک‌های «نیازمند بررسی» هنوز تأیید نشده و مبلغ آن‌ها در مانده تا وصول آمده است.</div>
    @elseif(isset($settlement['totals']['legacy_unknown']))
        <div class="ic-message">مبلغ چک‌های قبلی با وصول نامشخص در مانده تا وصول لحاظ شده است. این چک‌ها در صف پیگیری جدید نیستند.</div>
    @elseif($settlement['unconfirmed'] > 0)
        <div class="ic-message">مانده تا وصول شامل مانده بدون پوشش و چک‌های وصول‌نشده است.</div>
    @endif
    @foreach($settlement['rows'] as $row)
        @php
            $record = $row['cheque'];
            $receipt = $row['payment'];
            $state = $row['state'];
            $restore = $editingId === $record?->id && old('version') === $row['version'];
            $correcting = in_array($state, ['cleared', 'bounced'], true);
        @endphp
        <div class="ic-row" data-cheque-row>
            <div class="ic-line">
                <div class="ic-identity">
                    <strong>@if($row['split_cash'])بخش نقدی @if($showBank)· رسید {{ Fmt::fa($row['cash_reference']) }}@endif @elseif($showBank && $record?->cheque_number)چک <bdi>{{ Fmt::fa($record->cheque_number) }}</bdi>@else چک {{ Fmt::number($loop->iteration) }}@endif</strong>
                    @if($showBank && $record?->bank_name)<small>{{ Fmt::fa($record->bank_name) }}</small>@endif
                </div>
                <div>
                    <small>{{ $row['split_cash'] ? 'تاریخ تسویه' : 'سررسید' }} @if($row['past'])<span class="text-danger">· گذشته</span>@endif</small>
                    <bdi dir="ltr">{{ Fmt::date($row['cash_date'] ?? $row['due']) }}</bdi>
                </div>
                <div>
                    <small>{{ $state === 'conflict' ? 'مبلغ ثبت‌شده' : ($receipt->invoice_id === null ? 'سهم این فاکتور' : ($row['split_cash'] ? 'مبلغ نقدی' : 'مبلغ چک')) }}</small>
                    <strong>{{ $money($row['share']) }}</strong>
                    @if($showBank && $receipt->invoice_id === null)<small>از {{ $money($row['part_amount']) }}</small>@endif
                </div>
                <div class="ic-{{ $state }}">
                    <span class="ic-status"><i></i>{{ Settlement::LABELS[$state] }}</span>
                    @if($correcting && $record?->collection_date)<small>{{ $state === 'bounced' ? 'برگشت' : 'وصول' }} {{ Fmt::date($record->collection_date) }}</small>@endif
                    @if($state === 'cash_settled' && $record)<small>{{ Fmt::date($record->collection_date) }}</small>@endif
                    @if($state === 'bounced' && $row['editable'] && $showBank && \App\Support\PageAccessCatalog::userCanRoute(auth()->user(), 'finance.cheques.index'))
                        <a class="small" href="{{ route('finance.cheques.index', ['customer_id'=>$receipt->customer_id,'q'=>$record->cheque_number,'state'=>'bounced']) }}">پیگیری چک</a>
                    @endif
                    @if($showBank && $state === 'conflict')<small>{{ $record ? 'مبلغ یا مشخصات دریافت مغایر است' : 'چک یکتا برای این دریافت پیدا نشد' }}</small>@endif
                </div>
            </div>
            @if($mayManage && $row['editable'])
                <details class="ic-control" data-collection-control @if($restore) open @endif>
                    <summary>{{ $correcting ? 'اصلاح وضعیت' : 'ثبت وضعیت' }}</summary>
                    <form method="post" action="{{ route('invoices.cheques.collection', [$invoice->uuid, $record]) }}" data-guard-submit
                        data-current-state="{{ $state }}" data-has-date="{{ $record->collection_date ? '1' : '0' }}">
                        @csrf @method('PATCH')
                        <input type="hidden" name="version" value="{{ $row['version'] }}">
                        <input type="hidden" name="_collection_cheque" value="{{ $record->id }}">
                        @if(!$receipt->invoice_id)
                            <div class="ic-notice">این چک مشترک است. تغییر وضعیت برای کل چک به مبلغ {{ $money($row['part_amount']) }} روی همهٔ فاکتورهای مرتبط اعمال می‌شود.</div>
                        @endif
                        <label>وضعیت چک
                            <select class="form-select" name="collection_state" required>
                                <option value="">انتخاب وضعیت</option>
                                @foreach(Settlement::STATES as $choice => $text)
                                    <option value="{{ $choice }}" @selected($restore && old('collection_state') === $choice)>{{ $text }}</option>
                                @endforeach
                            </select>
                        </label>
                        <label>تاریخ وضعیت
                            <input class="form-control" name="collection_date" dir="ltr" data-jdp data-jdp-only-date maxlength="10" required
                                value="{{ $restore && is_string(old('collection_date')) ? old('collection_date') : $today }}">
                        </label>
                        <label><span data-reason-label>{{ $correcting ? 'دلیل اصلاح' : 'توضیح' }}</span>
                            <input class="form-control" name="reason" maxlength="500" @if($correcting) required minlength="3" @endif
                                placeholder="{{ $correcting ? 'الزامی' : 'برای برگشت یا اصلاح، دلیل را بنویسید' }}"
                                value="{{ $restore && is_string(old('reason')) ? old('reason') : '' }}">
                        </label>
                        <button class="btn btn-primary" type="submit">ذخیره وضعیت</button>
                        <div class="ic-notice" data-bounce-note hidden>فقط وضعیت چک تغییر می‌کند. ثبت برگشت در گردش حساب به بررسی جداگانهٔ مالی نیاز دارد.</div>
                    </form>
                </details>
            @endif
        </div>
    @endforeach
</details>
@if($mayManage)
<script>
    document.querySelectorAll('#invoice-cheques [data-current-state]').forEach(form => {
        const select = form.elements.collection_state, reason = form.elements.reason;
        const update = () => {
            const current = form.dataset.currentState, next = select.value;
            const correction = ['cleared', 'bounced'].includes(current) || (current === 'deposited' && next === 'in_hand')
                || (current === next && form.dataset.hasDate === '1');
            reason.required = next === 'bounced' || correction;
            reason.minLength = reason.required ? 3 : 0;
            reason.placeholder = reason.required ? 'الزامی، حداقل ۳ حرف' : 'اختیاری';
            form.querySelector('[data-reason-label]').textContent = next === 'bounced' ? 'دلیل برگشت' : (correction ? 'دلیل اصلاح' : 'توضیح');
            form.querySelector('[data-bounce-note]').hidden = next !== 'bounced';
        };
        select.addEventListener('change', update);
        update();
    });
</script>
@endif
