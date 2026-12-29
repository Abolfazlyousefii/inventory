{{-- Amounts and due dates are read from the signed agreement. Only receipt details are posted. --}}
@php
    $prior = app(\App\Services\SalesWorkflow\PriorReceipts::class)->options(auth()->user(), (int) $order->customer_id, $plan);
    $cashCredit = $data['cash_credit'] ?? null;
    $canUseCredit = ($cashCredit['limit'] ?? 0) > 0 && $plan['cash'] > 0;
    $usingCredit = $canUseCredit && !$field('cash_receipt') && filled($field('customer_credit'))
        && $field('customer_credit_version') === $cashCredit['version'];
@endphp
@if($canUseCredit || $prior['cash'] || $prior['cheques'] || ($canDefer && $credit && $credit['include_pending_cheques'] && $plan['cheques']))
    @push('scripts')
        <script defer src="{{ asset('js/sales-prior-receipts.js') }}?v={{ filemtime(public_path('js/sales-prior-receipts.js')) }}"></script>
    @endpush
@endif
@if($canDefer)
    <section class="sw-sheet sf-defer" aria-label="دریافت ناقص">
        <label class="sw-tick">
            <input id="sf-defer" type="checkbox" name="defer_receipts" value="1" aria-controls="sf-defer-options" @checked($deferred)>
            <strong>تأیید با دریافت ناقص</strong>
        </label>
        <fieldset id="sf-defer-options" @disabled(!$deferred) @if(!$deferred) hidden @endif>
            <p class="sw-muted">مانده به حساب مشتری منظور می‌شود. فقط آنچه تحویل گرفته‌اید ثبت کنید.</p>
            <div class="sf-defer-fields">
                <div>
                    <label for="sf-follow-up">تاریخ پیگیری (شمسی)</label>
                    <input type="text" id="sf-follow-up" class="form-control" name="follow_up_date" required
                           dir="ltr" data-jdp-only-date maxlength="10" autocomplete="off" placeholder="سال/ماه/روز"
                           data-today="{{ \App\Support\JalaliDate::date(now()) }}" value="{{ $fa($field('follow_up_date')) }}"
                           aria-describedby="sf-date-error">
                    <p class="sf-feedback" role="alert" id="sf-date-error" hidden></p>
                </div>
                <label class="sw-tick">
                    <input type="checkbox" name="allow_early_dispatch" value="1" @checked($deferred && (string) $field('allow_early_dispatch') === '1')>
                    <span>اجازهٔ ارسال قبل از تکمیل دریافت‌ها</span>
                </label>
            </div>
            <small class="sw-muted" id="sf-dispatch-hint">تا تکمیل دریافت‌ها، فقط جمع‌آوری مجاز است.</small>
        </fieldset>
    </section>
@endif
@if($open)
    <section class="sw-sheet sw-open-notice" aria-label="فروش حساب‌باز">
        <strong>حساب‌باز <bdi>{{ $num($plan['open_amount']) }}</bdi> ریال</strong>
        <span>{{ $noReceipts ? 'فاکتور بدون دریافت نقد یا چک صادر و تمام مبلغ به حساب مشتری منظور می‌شود.' : 'فقط دریافت‌های زیر را ثبت کنید. باقی مبلغ روی حساب مشتری می‌ماند.' }}</span>
    </section>
@endif
@if($plan['cheques'])
    <section class="sw-sheet sf-inquiry" aria-label="بررسی استعلام">
        <label class="sw-tick">
            <input type="checkbox" name="inquiry" value="1" required @checked($field('inquiry'))>
            <span>نتیجهٔ استعلام مشتری را برای این سفارش بررسی و تأیید کردم.</span>
        </label>
        <a href="#finance-decision" class="sw-link" data-referral>ارجاع به مدیر فروش</a>
    </section>
@endif

@if($plan['cash'] > 0)
    <section class="sw-sheet sw-receipt" data-cash-row aria-labelledby="sf-cash-heading">
        <div class="sw-check-title">
            <h3 id="sf-cash-heading">
                <svg width="19" height="19" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" aria-hidden="true"><rect x="2" y="5" width="20" height="14" rx="2"/><circle cx="12" cy="12" r="3"/><path d="M5 12h1m12 0h1"/></svg>
                دریافت نقدی
            </h3>
            <strong><bdi>{{ $num($plan['cash']) }}</bdi> ریال</strong>
        </div>
        <div class="sf-entry">
            @if($canUseCredit)
                <div class="sf-credit" data-available="{{ $cashCredit['available'] }}">
                    <div class="sf-credit-head">
                        <label class="sw-tick">
                            <input id="sf-use-credit" type="checkbox" aria-controls="sf-credit-fields" @checked($usingCredit)>
                            <strong>استفاده از بستانکاری</strong>
                        </label>
                        <span>قابل استفاده <bdi id="sf-credit-available">{{ $num($cashCredit['limit']) }}</bdi> ریال</span>
                    </div>
                    <fieldset id="sf-credit-fields" class="sw-fields" @disabled(!$usingCredit) @if(!$usingCredit) hidden @endif>
                        <input type="hidden" name="customer_credit_version" value="{{ $cashCredit['version'] }}">
                        <label>مبلغ از بستانکاری (ریال)
                            <input type="text" class="form-control" dir="ltr" inputmode="numeric" name="customer_credit"
                                   data-rial data-rial-display="fa" maxlength="23" required autocomplete="off"
                                   aria-describedby="sf-credit-error" value="{{ $usingCredit ? $fa($field('customer_credit')) : '' }}">
                        </label>
                        <span class="sf-credit-due" role="status">نقدی موردنیاز <strong id="sf-credit-due"></strong></span>
                    </fieldset>
                    <p class="sf-feedback" role="alert" id="sf-credit-error" hidden></p>
                </div>
            @elseif(($cashCredit['withheld'] ?? 0) > 0)
                <small class="sw-muted">از بستانکاری مشتری، مبلغی برای کسر از سهم نقدی در دسترس نیست.</small>
            @endif
            @if($prior['cash'])
                <label class="mb-2" @if($usingCredit) hidden @endif>منبع وجه نقد
                    <select class="form-control mt-1" style="appearance:auto" name="cash_receipt" data-prior-receipt="cash">
                        <option value="">ثبت دریافت جدید</option>
                        @foreach($prior['cash'] as $entry)
                            <option value="{{ $entry['token'] }}" @selected($field('cash_receipt') === $entry['token'])>
                                دریافت {{ $fa($entry['id']) }} · {{ $fa($entry['date']) }} · مانده {{ $num($entry['available']) }} ریال@if(filled($entry['reference'])) · {{ $fa($entry['reference']) }}@endif
                            </option>
                        @endforeach
                    </select>
                </label>
                <small class="sw-muted" data-prior-hint hidden>فقط مبلغ مصوب از این رسید به فاکتور ارجاع می‌شود. دریافتی دوباره ثبت نمی‌شود.</small>
            @endif
            <div class="sw-fields">
                <div>
                    <label for="sf-cash">مبلغ دریافتی (ریال)</label>
                    <div class="sw-receive">
                        <input id="sf-cash" name="cash_received" class="form-control" type="text" dir="ltr" inputmode="numeric" required data-rial data-rial-display="fa" min="0" maxlength="23"
                               data-expected="{{ $plan['cash'] }}" value="{{ $field('cash_receipt') ? '' : $field('cash_received') }}" aria-describedby="sf-cash-hint">
                        <button type="button" class="btn btn-outline-primary" id="sw-received">دریافت کامل</button>
                    </div>
                    @if($canDefer)<small class="sw-muted" id="sf-cash-empty" hidden>اگر وجهی نگرفته‌اید، خالی بگذارید.</small>@endif
                </div>
                <label>شناسهٔ رسید <small>اختیاری</small>
                    <input type="text" dir="ltr" name="cash_reference" class="form-control" maxlength="190" value="{{ $fa($field('cash_reference')) }}">
                </label>
            </div>
            <p class="sf-feedback" role="status" id="sf-cash-hint" hidden></p>
        </div>
    </section>
@else
    <input type="hidden" name="cash_received" value="0">
@endif

@foreach($plan['cheques'] as $i=>$cheque)
    @php
        $prefix = 'cheques.'.$i.'.';
        $hasDetails = filled($field($prefix.'account_holder')) || filled($field($prefix.'branch')) || filled($field($prefix.'account_number'));
        $chequeError = $restore ? $errors->first($prefix.'*') : '';
        $skip = $deferred && (string) $field($prefix.'defer') === '1';
    @endphp
    <section id="sf-cheque-{{ $i }}" class="sw-sheet sw-receipt" data-cheque-row data-value="{{ $cheque['amount'] }}" aria-labelledby="sf-cheque-title-{{ $i }}">
        <div class="sw-check-title">
            <h3 id="sf-cheque-title-{{ $i }}">
                <svg width="19" height="19" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="2" y="5" width="20" height="14" rx="2"/><path d="M6 9h6m-6 4h3m5 1 1.5 1.5L19 12"/></svg>
                چک {{ $num($i+1) }}
                <span>سررسید <bdi dir="ltr">{{ $fa($cheque['due_date']) }}</bdi></span>
            </h3>
            <strong><bdi>{{ $num($cheque['amount']) }}</bdi> ریال</strong>
            @if($canDefer)
                <input type="hidden" name="cheques[{{ $i }}][defer]" value="1" data-defer-value @disabled(!$skip)>
                <button class="sw-link sf-skip" type="button" data-defer-cheque @if(!$deferred) hidden @endif
                        aria-controls="sf-entry-{{ $i }}" aria-pressed="{{ $skip ? 'true' : 'false' }}">
                    {{ $skip ? 'دریافت نشده · ثبت چک' : 'چک را نگرفته‌ام' }}
                </button>
            @endif
        </div>
        <fieldset class="sf-entry" id="sf-entry-{{ $i }}" @disabled($skip) @if($skip) hidden @endif>
            @if(!empty($prior['cheques'][$i]))
                <label class="d-block mb-2">منبع چک
                    <select class="form-control mt-1" style="appearance:auto" name="cheques[{{ $i }}][receipt]" data-prior-receipt="cheque">
                        <option value="">ثبت چک جدید</option>
                        @foreach($prior['cheques'][$i] as $entry)
                            <option value="{{ $entry['token'] }}" data-bank-name="{{ $fa($entry['bank']) }}" data-serial="{{ $fa($entry['number']) }}"
                                data-credit-reserved="{{ $entry['credit_reserved'] ?? 0 }}"
                                @selected($field($prefix.'receipt') === $entry['token'])>
                                دریافت {{ $fa($entry['id']) }} · {{ $fa($entry['bank']) }} · چک {{ $fa($entry['number']) }} · {{ $fa($entry['date']) }}
                            </option>
                        @endforeach
                    </select>
                </label>
            @endif
            <div class="sw-fields">
                <div>
                    <div class="sf-bank-label">
                        <label for="sf-bank-{{ $i }}">نام بانک</label>
                        @if($i > 0)<button type="button" class="sw-link" data-copy-bank hidden>بانک چک قبلی</button>@endif
                    </div>
                    <input class="form-control" id="sf-bank-{{ $i }}" name="cheques[{{ $i }}][bank]" required maxlength="120" data-bank value="{{ $fa($field($prefix.'bank')) }}">
                </div>
                <label>شمارهٔ چک
                    <input class="form-control" name="cheques[{{ $i }}][number]" required dir="ltr" maxlength="64" data-number
                           aria-describedby="sf-error-{{ $i }}" value="{{ $fa($field($prefix.'number')) }}">
                </label>
            </div>
            <p id="sf-error-{{ $i }}" class="sf-feedback" data-cheque-error role="alert" @if(!$chequeError) hidden @endif>{{ $fa($chequeError) }}</p>
            <details class="sf-extra" @if($hasDetails) open @endif>
                <summary>شعبه و مشخصات حساب <small>اختیاری</small></summary>
                <div class="sw-fields">
                    <label>شعبه<input class="form-control" name="cheques[{{ $i }}][branch]" maxlength="255" value="{{ $fa($field($prefix.'branch')) }}"></label>
                    <label>نام صاحب حساب<input class="form-control" name="cheques[{{ $i }}][account_holder]" maxlength="255" value="{{ $fa($field($prefix.'account_holder')) }}"></label>
                    <label>شماره حساب<input class="form-control" name="cheques[{{ $i }}][account_number]" dir="ltr" maxlength="255" value="{{ $fa($field($prefix.'account_number')) }}"></label>
                </div>
            </details>
            <label class="sw-tick">
                <input type="checkbox" name="cheques[{{ $i }}][registered]" value="1" required @checked(!$chequeError && $field($prefix.'registered'))>
                <span data-new-label>اصل چک را تحویل گرفتم و مشخصات و ثبت صیادی آن را تأیید می‌کنم.</span>
                @if(!empty($prior['cheques'][$i]))
                    <span data-prior-label hidden>مشخصات و ارجاع چک قبلی به این فاکتور را تأیید می‌کنم.</span>
                @endif
            </label>
        </fieldset>
    </section>
@endforeach
@if($plan['cheques'])
    <p class="sw-muted sf-caption">ثبت چک به معنی وصول آن نیست. برای تغییر مبلغ یا سررسید، پیش‌فاکتور را به مدیر فروش ارجاع دهید.</p>
@endif
