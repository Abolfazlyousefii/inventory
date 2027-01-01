@extends('layouts.app')

@php
    $manager = $data['stage'] === 'manager';
    $credit = $data['credit'] ?? null;
    $creditIssue = !$manager ? ($data['credit_issue'] ?? null) : null;
    $returnOnly = !$manager && (!empty($data['invalidSchedule']) || filled($creditIssue));
    $heading = $manager ? 'بررسی مدیر فروش' : 'تطبیق دریافت‌های مالی';
    $client = $data['customer'];
    $diamond = $manager ? ($client['diamond'] ?? null) : null;
    $plan = $data['plan'] ?? [];
    $history = array_reverse($data['history'] ?? []);
    $lastAction = $history[0]['action'] ?? '';
    $shipping = (int) ($data['shipping'] ?? 0);
    $fa = static fn ($value) => \App\Support\SalesActivityFormat::fa(\App\Support\PhoneNormalizer::normalizeDigits((string) $value));
    $num = static fn ($value) => $fa(number_format($value, 0, '.', '٬'));
    $act = static fn ($action) => route('sales-workflow.act', ['order'=>$order, 'action'=>$action], false);
    $restore = old('version') === $data['version'];
    $field = static function ($path, $default = '') use ($restore) {
        $value = $restore ? old($path, $default) : $default;
        return is_scalar($value) ? $value : '';
    };
    $terms = $manager && $restore && is_array(old('payment')) ? old('payment') : $plan;
    $allowOpen = !empty($data['open_allowed']);
    $open = $allowOpen && !empty($terms['open_account']);
    $noReceipts = !$manager && $open && empty($plan['cash']) && empty($plan['cheques']);
    $canDefer = $data['stage'] === 'finance' && !$returnOnly && $plan
        && !array_key_exists('open_account', $plan) && !array_key_exists('open_amount', $plan);
    $deferred = $canDefer && (string) $field('defer_receipts') === '1';
    $schedule = is_array($terms['cheques'] ?? null) ? array_values(array_slice($terms['cheques'], 0, 40)) : [];
    $schedule = array_map(static function ($cheque) {
        $cheque = is_array($cheque) ? $cheque : [];
        return [
            'due_date'=>is_string($cheque['due_date'] ?? null) ? $cheque['due_date'] : '',
            'amount'=>($cheque['fixed'] ?? true) && is_scalar($cheque['amount'] ?? null) ? $cheque['amount'] : '',
            'weight'=>is_scalar($cheque['weight'] ?? null) ? $cheque['weight'] : 1,
        ];
    }, $schedule);
    $initial = [
        'open'=>$open, 'balance'=>(string) (int) ($client['balance'] ?? 0),
        'baseDate'=>$data['day'],
        'firstDue'=>$data['firstDue'] ?? '', 'checks'=>$manager ? $schedule : [],
        'cash'=>$field('payment.cash', ($open || $schedule) ? ($plan['cash'] ?? 0) : 0),
        'rate'=>$field('payment.rate', $schedule ? ($plan['rate'] ?? '') : ($data['rate'] ?? '')),
    ];
    $autoCash = $schedule && (bool) $field('payment.auto_cash', $restore ? false : ($data['auto_cash'] ?? false));
    $spread = (bool) $field('spread_fee', $data['spread_fee'] ?? false);
    $sellerEvent = collect($history)->first(fn ($e) => in_array($e['action'] ?? '', ['ارسال به مدیر فروش', 'اصلاح و ارسال مجدد به مدیر فروش'], true));
    $until = $data['expires_at'] ?? null;
    $expiryLabel = $until ? \App\Support\JalaliDate::dateTime(\Illuminate\Support\Carbon::createFromTimestamp($until, config('app.timezone'))) : null;
@endphp

@section('title', $heading)
@push('styles')
    <link rel="stylesheet" href="{{ asset('css/sales-workflow.css') }}?v={{ filemtime(public_path('css/sales-workflow.css')) }}">
    @unless($manager)
        <link rel="stylesheet" href="{{ asset('css/sales-finance-review.css') }}?v={{ filemtime(public_path('css/sales-finance-review.css')) }}">
    @endunless
@endpush

@section('content')
<form id="sw-review" class="sw-review{{ $manager ? ' sw-manager' : ' sw-finance' }}" method="POST" action="{{ $act($manager ? 'approve' : ($returnOnly ? 'return' : 'finalize')) }}"
      @if($returnOnly) data-return-only @endif
      @if($noReceipts) data-open-only @endif
      data-stage="{{ $data['stage'] }}" data-now="{{ $data['now'] ?? now()->timestamp }}" data-expires="{{ $until }}"
      @if($manager) data-preview="{{ $act('preview') }}" @endif autocomplete="off">
    @csrf
    <input type="hidden" name="version" value="{{ $data['version'] }}">
    @if($manager && $credit)
        <input type="hidden" name="credit_version" value="{{ $credit['fingerprint'] }}">
    @endif
    <header class="sw-header">
        <h2>{{ $manager ? 'شرایط فروش' : ($noReceipts ? 'بررسی حساب‌باز' : 'تطبیق دریافت‌ها') }} <span class="sw-doc">پیش‌فاکتور <bdi>{{ $fa($data['number']) }}</bdi></span></h2>
        <div class="sw-tools">
            <button type="button" class="sw-link" id="sw-open-history" data-history-open="sw-history">
                <svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" aria-hidden="true"><path d="M3 4v6h6M3 10a9 9 0 1 1 2 8M12 7v5l3 2"/></svg>تاریخچه ({{ $num(count($history)) }})
            </button>
            @if($manager)
                <button type="submit" class="sw-link" id="sw-print" data-print-preview formnovalidate formtarget="_blank" formaction="{{ $act('preview') }}?print_preview=1" disabled>
                    <svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" aria-hidden="true"><path d="M6 9V3h12v6M6 17H3V9h18v8h-3M6 14h12v7H6zM17 11h2"/></svg>پیش‌نمایش چاپ
                </button>
                <button type="submit" class="sw-link" id="sw-print-warehouse" data-print-preview formnovalidate formtarget="_blank" formaction="{{ $act('preview') }}?print_preview=1&amp;mode=warehouse" disabled>
                    <svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linejoin="round" aria-hidden="true"><path d="M3 7l9-5 9 5v10l-9 5-9-5zM3 7l9 5 9-5M12 12v10M7.5 4.5l9 5"/></svg>نسخهٔ انبار
                </button>
            @elseif(!$returnOnly)
                <a href="{{ route('sales-workflow.print', ['order'=>$order]) }}" class="sw-link" target="_blank" rel="noopener">چاپ پیش‌فاکتور</a>
                <a href="{{ route('sales-workflow.print', ['order'=>$order, 'mode'=>'warehouse']) }}" class="sw-link" id="sw-print-warehouse" target="_blank" rel="noopener">نسخهٔ انبار</a>
            @endif
            <a href="{{ $manager ? route('sales-workflow.index') : route('preinvoice.draft.index') }}" class="sw-link">بازگشت به صف
                <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path d="M15 5l-7 7 7 7"/></svg>
            </a>
        </div>
    </header>
    <section class="sw-sheet sw-client" aria-label="پروندهٔ مشتری">
        <div class="sw-profile">
            <div class="sw-identity">
                @if($manager)
                    <svg class="sw-client-icon" width="19" height="19" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" aria-hidden="true"><circle cx="12" cy="8" r="4"/><path d="M4.5 21v-1a6 6 0 0 1 6-6h3a6 6 0 0 1 6 6v1"/></svg>
                @endif
                <strong>{{ $fa($client['name'] ?: 'نام مشتری ثبت نشده') }}
                    @if($diamond !== null)
                        <span class="sw-diamond-badge d-print-none">
                            <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linejoin="round" aria-hidden="true"><path d="M3 9 7 4h10l4 5-9 11L3 9Zm0 0h18M12 20 8.5 9 12 4l3.5 5L12 20Z"/></svg>
                            دایموند
                        </span>
                    @endif
                </strong>
                @unless($manager)
                <small>
                    @if(filled($client['code'] ?? null)) <span>کد <bdi dir="ltr">{{ $fa($client['code']) }}</bdi></span> @endif
                    @if(!empty($client['mobile'])) <bdi dir="ltr">{{ $fa($client['mobile']) }}</bdi> @endif
                </small>
                @endunless
            </div>
        @if(filled($client['rating'] ?? null))
            <div><small>رتبه</small><bdi>{{ $fa($client['rating']) }}</bdi></div>
        @endif
        @if(isset($client['balance']))
            <div><small>{{ $manager && !$client['balance'] ? 'حساب' : 'ماندهٔ قبلی (ریال)' }}</small>
                <strong class="{{ $client['balance'] > 0 ? 'sw-risk' : 'sw-good' }}">{{ $client['balance'] ? $num(abs($client['balance'])).($client['balance'] > 0 ? ' بدهکار' : ' بستانکار') : 'تسویه' }}</strong>
            </div>
        @endif
        @if($manager && !empty($client['exposure']))
            <div class="sw-credit" role="group" aria-label="چک‌های باز مشتری">
                @foreach(['bounced' => 'برگشتی باز', 'pending' => 'در انتظار وصول'] as $key => $label)
                    @if(isset($client['exposure'][$key]))
                        <div class="sw-credit-{{ $key }}">
                            <span>{{ $label }} · {{ $num($client['exposure'][$key]['count']) }} چک</span>
                            <strong><bdi dir="ltr">{{ $num($client['exposure'][$key]['amount']) }}</bdi> ریال</strong>
                        </div>
                    @endif
                @endforeach
            </div>
        @elseif(isset($client['returned']))
            <div><small>چک برگشتی</small><strong class="{{ $client['returned'] ? 'sw-risk' : 'sw-good' }}">{{ $num($client['returned']) }} مورد</strong></div>
        @endif
        @if(!empty($client['last_order']))
            <div><small>آخرین خرید</small><bdi>{{ $fa($client['last_order']) }}</bdi></div>
        @endif
        @if($until)
            <div class="sw-deadline">
                @if($manager)
                    <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" aria-hidden="true"><circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 2"/></svg>
                    <small>تا پایان رزرو</small>
                @else
                    <small>پایان رزرو <bdi>{{ $fa($expiryLabel) }}</bdi></small>
                @endif
                <strong><bdi id="sw-countdown" dir="ltr"></bdi>@unless($manager) <span>باقی‌مانده</span>@endunless</strong>
            </div>
        @endif
        </div>
        @if(filled($diamond['note'] ?? null))
            <p class="sw-diamond-note d-print-none"><b>یادداشت داخلی</b> <span>{{ $fa($diamond['note']) }}</span></p>
        @endif
        <div class="sw-notes">
            @if(filled($history[0]['note'] ?? null) && $history[0] !== $sellerEvent)
                @php
                    $decisionLabel = match ($lastAction) {
                        'ارجاع مدیریت به مدیر فروش' => 'برگشت از مدیریت',
                        'تأیید مازاد اعتبار و ارسال به مالی' => 'یادداشت مدیریت',
                        default => $manager ? 'برگشت از مالی' : 'یادداشت مدیر فروش',
                    };
                @endphp
                <p class="sw-context {{ $manager ? 'sw-return-reason' : '' }}"><b>{{ $decisionLabel }}</b> {{ $fa($history[0]['note']) }}</p>
            @elseif(filled($sellerEvent['note'] ?? null))
                <p class="sw-context"><b>یادداشت فروشنده</b> {{ $fa($sellerEvent['note']) }}</p>
            @endif
            <details class="sw-more">
                <summary>{{ $manager ? 'جزئیات مشتری و سفارش' : 'جزئیات سفارش' }}</summary>
                @if($manager)
                    <div class="sw-contact">
                        @if(filled($client['code'] ?? null))<span>کد مشتری <bdi dir="ltr">{{ $fa($client['code']) }}</bdi></span>@endif
                        @if(!empty($client['mobile']))<span>موبایل <bdi dir="ltr">{{ $fa($client['mobile']) }}</bdi></span>@endif
                        @if($until)<span>پایان رزرو <bdi>{{ $fa($expiryLabel) }}</bdi></span>@endif
                    </div>
                @endif
                <p>ثبت‌کننده {{ $fa($data['issuer'] ?: '—') }} @if(!empty($data['day'])) · <bdi>{{ $fa($data['day']) }}</bdi> @endif</p>
                @if(!empty($data['description']) && $data['description'] !== ($sellerEvent['note'] ?? null))
                    <p><b>شرح سفارش</b> {{ $fa($data['description']) }}</p>
                @endif
                @if(!$manager && $lastAction === 'تأیید مازاد اعتبار و ارسال به مالی' && filled($history[1]['note'] ?? null))
                    <p><b>یادداشت مدیر فروش</b> {{ $fa($history[1]['note']) }}</p>
                @endif
                @if(filled($sellerEvent['note'] ?? null) && $history[0] !== $sellerEvent)
                    <p><b>یادداشت فروشنده</b> {{ $fa($sellerEvent['note']) }}</p>
                @endif
            </details>
        </div>
    </section>
    <p id="sw-expired" class="alert alert-danger" role="alert" hidden>مهلت رزرو به پایان رسید. برای بررسی وضعیت پیش‌فاکتور به صف بازگردید.</p>
    @if(!empty($data['open_unavailable']))
        <p class="alert alert-warning" role="alert">مجوز حساب‌باز این سفارش معتبر نیست. {{ $manager ? 'روش پرداخت را دوباره تعیین کنید.' : 'پیش‌فاکتور را برای تعیین روش پرداخت به مدیر فروش ارجاع دهید.' }}</p>
    @elseif(filled($creditIssue))
        <p class="alert alert-warning" role="alert">{{ $fa($creditIssue) }}</p>
    @elseif(!empty($data['invalidSchedule']))
        <p class="alert alert-warning" role="alert">برنامهٔ پرداخت با پیش‌فاکتور مطابقت ندارد. {{ $manager ? 'شرایط پرداخت را دوباره تعیین کنید.' : 'برای اصلاح شرایط، پیش‌فاکتور را به مدیر فروش ارجاع دهید.' }}</p>
    @endif
    <div class="sw-layout">
        <div class="sw-main">
            @if($manager)
                <section class="sw-sheet sw-terms">
                    <div class="sw-offer">
                        <div><span>جمع کالاها</span><strong><bdi id="sw-before">{{ $num($data['subtotal']) }}</bdi> <small>ریال</small></strong></div>
                        <div class="sw-discount-entry">
                            <div class="sw-discount-head">
                                <label id="sw-discount-label" for="sw-rial">تخفیف کل فاکتور</label>
                                <div class="sw-unit" role="group" aria-label="واحد تخفیف کل">
                                    <button type="button" data-discount="rial" aria-pressed="true">ریال</button>
                                    <button type="button" data-discount="percent" aria-pressed="false">درصد</button>
                                </div>
                            </div>
                            <input id="sw-rial" name="discount" type="text" dir="ltr" class="form-control" data-rial data-rial-display="fa" inputmode="numeric" min="0" maxlength="19" value="{{ $fa($field('discount', $data['discount'])) }}">
                            <input id="sw-percent" type="text" dir="ltr" class="form-control" inputmode="decimal" maxlength="6" placeholder="۰" hidden disabled aria-label="درصد تخفیف کل فاکتور">
                        </div>
                        <div class="sw-after"><span>پس از تخفیف</span><strong><bdi id="sw-net">{{ $num($data['net']) }}</bdi> <small>ریال</small></strong></div>
                    </div>
                    <div class="sw-body">
                        <div class="sw-method">
                            <h4>روش پرداخت</h4>
                            <div class="sw-modes" role="group" aria-label="روش پرداخت">
                                <button type="button" data-mode="cash" aria-pressed="{{ !$open && !$schedule ? 'true' : 'false' }}">تمام نقدی</button>
                                <button type="button" data-mode="mixed" aria-pressed="{{ !$open && $schedule ? 'true' : 'false' }}">نقد و چک</button>
                                @if($allowOpen)
                                    <button type="button" data-mode="open" aria-pressed="{{ $open ? 'true' : 'false' }}">حساب‌باز</button>
                                @endif
                            </div>
                        </div>
                        <div id="sw-mixed" @if(!$schedule && !$open) hidden @endif>
                            @if($allowOpen)
                                <input type="hidden" name="payment[open_account]" value="1" @disabled(!$open)>
                            @endif
                            <div class="sw-fields">
                                <div class="sw-cash-field">
                                    <div class="sw-cash-head">
                                        <label for="sw-cash">نقدی (ریال)</label>
                                        <label class="sw-auto-toggle" title="مبلغ نقدی را از روی چک‌های معلوم حساب کن">
                                            <input type="checkbox" id="sw-auto-cash" name="payment[auto_cash]" value="1"
                                                   @checked($autoCash) aria-label="محاسبهٔ خودکار ماندهٔ نقدی از روی چک‌های معلوم">
                                            خودکار
                                        </label>
                                    </div>
                                    <input id="sw-cash" type="text" dir="ltr" class="form-control" data-rial data-rial-display="fa" min="0" maxlength="19" name="payment[cash]" value="{{ $fa($schedule ? $initial['cash'] : $data['net']) }}">
                                </div>
                                <label id="sw-rate-field"><span>نرخ ماهانه (درصد)</span>
                                    <input type="text" dir="ltr" class="form-control" inputmode="decimal" maxlength="9" name="payment[rate]" value="{{ $schedule ? $initial['rate'] : 0 }}" required>
                                </label>
                            </div>
                            @if($credit)
                                @include('sales-workflow.credit-summary')
                            @elseif($allowOpen)
                                <small id="sw-open-hint" hidden>فقط نقد و چک قطعی را وارد کنید. باقی مبلغ بدون کارمزد روی حساب مشتری می‌ماند.</small>
                            @endif
                            <div class="sw-check-title"><h4><svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" aria-hidden="true"><rect x="3" y="5" width="18" height="16" rx="3"/><path d="M7 3v4m10-4v4M3 10h18m-13 5 2.5 2.5L16 13"/></svg>برنامهٔ چک‌ها <small>از {{ $fa($data['day']) }}</small></h4>
                                <details class="sw-weight-help">
                                    <summary aria-label="راهنمای محاسبه و وزن چک‌ها" title="راهنمای محاسبه و وزن چک‌ها">
                                        <svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" aria-hidden="true"><circle cx="12" cy="12" r="9"/><path d="M9 9a3 3 0 1 1 4.3 2.7Q12 12.5 12 14m0 3v.1"/></svg>
                                    </summary>
                                    <p>اگر نقدی مشخص است، مبلغ چک‌های نامعلوم را خالی بگذارید. مانده به نسبت وزن آن‌ها تقسیم می‌شود. اگر مبلغ همهٔ چک‌ها مشخص است، «خودکار» کنار نقدی را بزنید. مبنای محاسبه روز ارسال اول است. سررسید پیشنهادی هر چک ۳۰ روز بعد از چک قبلی است و می‌توانید آن را تغییر دهید.</p>
                                </details>
                                <button type="button" id="sw-add" class="sw-link">
                                    <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path d="M12 5v14M5 12h14"/></svg>افزودن چک
                                </button>
                            </div>
                            <div class="sw-check-grid">
                                <div class="sw-columns" aria-hidden="true"><span>چک</span><span>سررسید</span><span>مبلغ (ریال)</span><span>وزن</span><span>مبلغ نهایی</span><span></span></div>
                                <div id="sw-cheques"></div>
                            </div>
                            <fieldset class="sw-format">
                                <legend>کارمزد در چاپ مشتری</legend>
                                <label><input type="radio" name="spread_fee" value="0" @checked(!$spread)>ردیف جداگانه</label>
                                <label><input type="radio" name="spread_fee" value="1" @checked($spread)>سرشکن در فی کالاها</label>
                            </fieldset>
                        </div>
                        <div id="sw-preview-error" class="sw-error" role="alert" hidden>
                            <span></span><button type="button" class="btn btn-outline-secondary" id="sw-retry" hidden>محاسبهٔ دوباره</button>
                        </div>
                    </div>
                </section>
            @elseif(!$returnOnly)
                @if($credit && ($open || ($credit['include_pending_cheques'] && !empty($plan['cheques']))))
                    @include('sales-workflow.credit-summary')
                @endif
                @include('sales-workflow.finance-receipts')
            @endif
            <details class="sw-sheet sw-items" @if($returnOnly) open @endif>
                <summary class="sw-bar"><span class="sw-section-heading">اقلام پیش‌فاکتور <small>{{ $num(count($data['items'])) }} ردیف</small></span><span id="sw-pieces">{{ $num(array_sum(array_column($data['items'], 'qty'))) }} عدد</span></summary>
                <div class="sw-table-wrap">
                    <table class="sw-table">
                        <thead><tr><th>کالا و مدل</th>@if($manager)<th>حداکثر موجود</th>@endif<th>تعداد</th><th>فی (ریال)</th><th>جمع (ریال)</th></tr></thead>
                        <tbody>
                        @foreach($data['items'] as $item)
                            <tr data-item="{{ $item['id'] }}" data-price="{{ $item['price'] }}" data-original="{{ $item['qty'] }}"
                                data-available="{{ $item['available'] ?? '' }}" data-quota="{{ $item['quota'] ?? '' }}">
                                <td><strong>{{ $fa($item['name']) }}</strong><small>{{ $fa($item['variant'] ?? '') }} <bdi>{{ $fa($item['code'] ?? '') }}</bdi></small></td>
                                @if($manager)
                                    <td data-title="حداکثر موجود">{{ isset($item['available']) ? $num($item['available']) : '—' }}
                                        @if(isset($item['quota']))<small>سهمیه {{ $num($item['quota']) }}</small>@endif
                                    </td>
                                @endif
                                <td data-title="تعداد">
                                    @if($manager)
                                        <div class="sw-quantity">
                                            <button type="button" data-step="1" aria-label="افزایش تعداد {{ $item['name'] }}">+</button>
                                            <input name="quantities[{{ $item['id'] }}]" data-qty value="{{ $fa($field('quantities.'.$item['id'], $item['qty'])) }}"
                                                   type="text" inputmode="numeric" dir="ltr" required maxlength="9" aria-label="تعداد {{ $item['name'] }} {{ $item['variant'] ?? '' }}">
                                            <button type="button" data-step="-1" aria-label="کاهش تعداد {{ $item['name'] }}">−</button>
                                        </div>
                                        <small data-hint></small>
                                    @else
                                        {{ $num($item['qty']) }}
                                    @endif
                                </td>
                                <td data-title="فی (ریال)"><bdi>{{ $num($item['price']) }}</bdi></td>
                                <td data-title="جمع (ریال)"><bdi data-row-total>{{ $num($item['price'] * $item['qty']) }}</bdi></td>
                            </tr>
                        @endforeach
                        </tbody>
                    </table>
                </div>
                @if($manager)
                    <p class="sw-help">موجودی شامل رزرو همین سفارش است. برای افزایش تعداد مشمول سهمیهٔ هفتگی، پیش‌فاکتور را به فروشنده برگردانید تا سهمیه دوباره بررسی شود.</p>
                @endif
            </details>

        </div>

        <aside class="sw-side">
            @unless($returnOnly)
            <section class="sw-sheet sw-bill" id="sw-bill">
                <div class="sw-total" aria-live="polite">
                    <div><span>{{ $manager ? 'مبلغ نهایی فاکتور' : 'مبلغ مصوب فروش' }}</span><span id="sw-total-title">{{ $open ? 'حساب‌باز' : (empty($plan['cheques']) ? 'نقدی' : ($plan['cash'] ? 'نقد و چک' : 'تمام چکی')) }}</span></div>
                    <strong id="sw-total">{{ $num($plan['total'] ?? $data['net']) }} ریال</strong>
                    @if($manager)
                        <div id="sw-split-bar" aria-hidden="true"></div>
                    @endif
                </div>
                <div class="sw-body sw-summary">
                    <div><span>{{ $manager ? 'جمع کالاها' : 'جمع قبل از تخفیف' }}</span><bdi id="sw-subtotal">{{ $num($data['subtotal']) }}</bdi></div>
                    <div><span>{{ $manager ? 'تخفیف' : 'تخفیف کل فاکتور' }}</span><bdi id="sw-discount">{{ $num($data['discount']) }}</bdi></div>
                    @if(!$manager && $shipping > 0)
                        <div><span>کرایهٔ توافق قبلی</span><bdi>{{ $num($shipping) }}</bdi></div>
                    @endif
                    @if(!$manager && !empty($plan['cheques']) && isset($plan['rate']))
                        <div><span>{{ $open && $credit ? 'نرخ ماهانهٔ چک' : 'نرخ ماهانه' }}</span><bdi>{{ $fa($plan['rate']) }}٪</bdi></div>
                    @endif
                    <div id="sw-extra" @if(empty($plan['cheques']) && empty($plan['open_fee'])) hidden @endif>
                        <span>کارمزد اقساط <small id="sw-effective" title="درصد کل کارمزد نسبت به مبلغ پس از تخفیف">{{ $fa($data['summary']['increase_percent'] ?? 0) }}٪</small></span>
                        <bdi>{{ $num($plan['increase'] ?? 0) }}</bdi>
                    </div>
                    <section class="sw-agreement" id="sw-agreement" aria-label="تفکیک مبلغ توافق‌شده" @if($manager) hidden @endif>
                        <div class="sw-cash-share" @if($noReceipts) hidden @endif><span>سهم نقدی</span><bdi id="sw-cash-total">{{ $num($plan['cash'] ?? 0) }}</bdi></div>
                        <div class="sw-cheques-share" @if(empty($plan['cheques'])) hidden @endif>
                            <span>جمع چک‌ها <small id="sw-cheque-count">{{ $num(count($plan['cheques'] ?? [])) }} فقره</small></span>
                            <bdi id="sw-cheques-total">{{ $num($data['summary']['cheque_total'] ?? 0) }}</bdi>
                        </div>
                        @if($allowOpen)
                            <div class="sw-open-share" @if(!$open) hidden @endif>
                                <span>ماندهٔ حساب‌باز این فاکتور</span><bdi id="sw-open-total">{{ $num($plan['open_amount'] ?? 0) }}</bdi>
                            </div>
                            @php($after = (int) ($client['balance'] ?? 0) + (int) ($plan['open_amount'] ?? 0))
                            <div class="sw-open-balance" @if(!$open) hidden @endif>
                                <span>حساب مشتری پس از صدور</span><bdi id="sw-open-balance" data-initial-balance="{{ $after }}">{{ $after ? $num(abs($after)).($after > 0 ? ' بدهکار' : ' بستانکار') : 'تسویه' }}</bdi>
                            </div>
                        @endif
                    </section>
                    <div id="sw-breakdown" @if(empty($plan['cheques'])) hidden @endif>
                        @if($plan)
                            @foreach($plan['cheques'] as $i=>$check)
                                <div @unless($manager) data-summary-cheque="{{ $i }}" @endunless class="{{ $i % 2 ? 'sw-cheque-even' : 'sw-cheque-odd' }}"><span>چک {{ $num($i+1) }} · <bdi dir="ltr">{{ $fa($check['due_date']) }}</bdi></span><bdi>{{ $num($check['amount']) }}</bdi></div>
                            @endforeach
                        @endif
                    </div>
                    @if($manager)
                        <details class="sw-profit">
                            <summary><span>سود ناخالص کالا</span><bdi id="sw-gross">—</bdi></summary>
                            <div id="sw-profit-detail">
                                <div><span>بهای خرید کالاها</span><bdi id="sw-cost">—</bdi></div>
                                <div><span>سود با احتساب کارمزد</span><bdi id="sw-with-fee">—</bdi></div>
                                <small>برآورد بر اساس آخرین قیمت خرید، پس از تخفیف کل</small>
                            </div>
                            <p id="sw-missing" hidden></p>
                        </details>
                    @elseif(!empty($plan['increase']))
                        <small>چاپ مشتری · {{ $spread ? 'کارمزد در فی کالاها سرشکن می‌شود.' : 'کارمزد جداگانه درج می‌شود.' }}</small>
                    @endif
                </div>
            </section>
            @endunless
            <section class="sw-sheet sw-decision" @unless($manager) id="finance-decision" @endunless>
                @if(!$manager && !$returnOnly && !$noReceipts)
                    <div class="sf-progress">
                        <div class="sf-progress-title"><h3>تطبیق دریافت‌ها</h3><span id="sw-receipt-count" role="status"></span></div>
                        <progress id="sf-progress" max="{{ count($plan['cheques']) + (int) ($plan['cash'] > 0) }}" value="0" aria-label="تعداد دریافت‌های تطبیق‌یافته"></progress>
                        @if(($data['cash_credit']['limit'] ?? 0) > 0 && $plan['cash'] > 0)
                            <div id="sf-credit-summary" hidden>
                                <span>از بستانکاری <bdi id="sf-credit-applied"></bdi></span>
                                <span>دریافت جدید <bdi id="sf-cash-new"></bdi></span>
                            </div>
                        @endif
                        <div class="sw-matching" role="status"><span id="sf-match-label">ماندهٔ تطبیق</span><strong id="sw-to-match">{{ $num($plan['total'] - ($plan['open_amount'] ?? 0)) }} ریال</strong></div>
                        <button class="sw-link" type="button" id="sf-next" hidden></button>
                    </div>
                @endif
                <div class="sw-body">
                    <label for="sw-note">توضیح تصمیم <small class="sw-muted">الزامی</small></label>
                    <textarea id="sw-note" name="note" class="form-control" required maxlength="2000" rows="2" placeholder="{{ $manager ? 'شرح توافق یا علت برگشت' : 'نتیجهٔ بررسی یا دلیل ارجاع به مدیر فروش' }}">{{ $fa($field('note')) }}</textarea>
                    <div class="sw-actions">
                        @unless($returnOnly)
                            <button type="submit" class="btn btn-primary" id="sw-accept" disabled>{{ $manager ? 'تأیید و ارسال به مالی' : 'صدور فاکتور و ارسال به انبار' }}</button>
                        @endunless
                        <button type="submit" class="btn btn-outline-secondary" id="sw-return" formnovalidate formaction="{{ $act('return') }}">{{ $manager ? 'ارجاع به فروشنده' : 'ارجاع به مدیر فروش' }}</button>
                    </div>
                    <small class="sw-muted">{{ $manager ? 'با برگشت، مهلت رزرو تمدید نمی‌شود.' : 'با ارجاع، سندی ثبت نمی‌شود و مهلت رزرو تغییر نمی‌کند.' }}</small>
                    <details class="mt-2">
                        <summary class="sw-muted">انصراف مشتری</summary>
                        <small class="d-block my-2">علت را در توضیح تصمیم بنویسید. با لغو، تمام موجودی رزروشده آزاد می‌شود.</small>
                        <button class="btn btn-sm btn-outline-danger" id="sw-cancel" type="submit"
                            formnovalidate formaction="{{ $act('cancel') }}">لغو پیش‌فاکتور و آزادسازی رزرو</button>
                    </details>
                    <noscript><p class="sw-risk">برای محاسبهٔ زنده و ثبت تصمیم، جاوااسکریپت مرورگر را فعال کنید.</p></noscript>
                </div>
            </section>
        </aside>
    </div>

    @include('sales-workflow.history', ['dialogId'=>'sw-history'])
    @if($manager)
        <template id="sw-cheque-template">
            <div class="sw-cheque">
                <h4></h4>
                <label><span>سررسید شمسی</span><input class="form-control" type="text" data-key="due_date" data-jdp-only-date dir="ltr" maxlength="10" autocomplete="off" required></label>
                <label><span>مبلغ چک (ریال)</span><input class="form-control" type="text" data-key="amount" inputmode="numeric" dir="ltr" data-rial data-rial-display="fa" min="0" maxlength="19" placeholder="خودکار"></label>
                <label><span>وزن</span><input class="form-control" type="text" data-key="weight" inputmode="decimal" dir="ltr" maxlength="12" required><small class="sw-fixed-weight" hidden>ثابت</small></label>
                <strong data-quote></strong>
                <button type="button" class="sw-link" data-delete title="حذف چک">
                    <svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" aria-hidden="true"><path d="M4 6h16M9 6V3h6v3m3 0-1 15H7L6 6m4 4v7m4-7v7"/></svg>
                </button>
            </div>
        </template>
        <script type="application/json" id="sw-initial">@json($initial, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE)</script>
    @endif
</form>
@endsection

@push('scripts')
    @if($manager || $canDefer)
        <script defer src="{{ asset('js/finance-payment-date-utils.js') }}?v={{ filemtime(public_path('js/finance-payment-date-utils.js')) }}"></script>
    @endif
    <script defer src="{{ asset('js/sales-workflow-review.js') }}?v={{ filemtime(public_path('js/sales-workflow-review.js')) }}"></script>
@endpush
