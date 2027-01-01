@extends('layouts.app')
@section('title', 'فروش ویژه و سهمیه')
@section('content_class', 'app-content-wide')
@push('styles')
<link rel="stylesheet" href="{{ asset('css/special-sales.css') }}?v={{ filemtime(public_path('css/special-sales.css')) }}">
@endpush
@section('content')
@php
    $fa = [\App\Support\SalesActivityFormat::class, 'fa'];
    $n = static fn($value) => $fa(number_format((int) $value, 0, '.', '٬'));
    $time = [\App\Support\SalesActivityFormat::class, 'dateTime'];
    $customer = static fn($r) => $fa($r->customer?->display_name ?: ($r->customer?->company_name ?: 'مشتری '.$r->customer_id));
    $seller = static fn($r) => $r->seller?->name ?: ($r->requester?->name ?: '—');
    $state = static fn($r) => match ($r->display_status) {
        'pending' => match (true) {
            $r->is($selected) ? $emergencyApproval : ($r->executive_id && !$history && !$executive) => ['بررسی اضطراری', 'sp-warm'],
            $r->executive_id && $executive => ['تأیید نهایی', 'sp-warm'],
            (bool) $r->executive_id => ['نزد مدیر داخلی', 'sp-warm'],
            $r->requiresExecutive() => ['نیاز به ارجاع', 'sp-warm'],
            default => ['تا ۵۰٪', ''],
        },
        'approved' => [$r->isEmergencyDecision() ? 'تأیید اضطراری' : 'تأیید شده', 'sp-good'],
        'consumed' => ['ارسال شده', 'sp-good'],
        'rejected' => ['رد شده', 'sp-negative'],
        'expired' => ['منقضی شده', 'sp-muted'],
        'cancelled' => ['لغو شده', 'sp-muted'],
        'stale' => ['نیاز به درخواست تازه', 'sp-warm'],
        default => ['بسته شده', 'sp-muted'],
    };
    $index = 'commercial.special-sales.index';
    $params = request()->only('history', 'q', 'page');
    $query = $search !== '' ? ['q' => $search] : [];
    $direct = request()->filled('request');
@endphp
<div class="special" dir="rtl">
    <header class="sp-top sp-split">
        <h1>فروش ویژه و سهمیه</h1>
        <nav class="sp-tabs" aria-label="نمای درخواست‌ها">
            <a href="{{ route($index, $query) }}" @if(!$history) aria-current="page" @endif>
                در انتظار من @unless($history)<span class="sp-count">{{ $n($rows->total()) }}</span>@endunless
            </a>
            <a href="{{ route($index, ['history' => 1] + $query) }}" @if($history) aria-current="page" @endif>
                <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M3 11a9 9 0 1 1 2.6 7M3 4v7h6m3-3v5l3 2"/></svg>
                سوابق @if($history)<span class="sp-count">{{ $n($rows->total()) }}</span>@endif
            </a>
        </nav>
    </header>
    @if(session('quota_conflict'))<p class="sp-notice sp-warm" role="alert">{{ session('quota_conflict') }}</p>@endif
    @if(session('quota_notice'))<p class="sp-notice sp-good" role="status">{{ session('quota_notice') }}</p>@endif
    <div @class(['sp-workspace', 'sp-direct' => $direct, 'sp-no-selection' => !$selected])>
        <aside class="sp-inbox sp-card" aria-label="{{ $history ? 'سوابق درخواست‌ها' : 'درخواست‌های در انتظار من' }}">
            <form method="get" action="{{ route($index) }}" class="sp-search" role="search">
                @if($history)<input type="hidden" name="history" value="1">@endif
                <input type="search" aria-label="شماره، مشتری یا فروشنده" placeholder="شماره، مشتری یا فروشنده" name="q" maxlength="80" value="{{ $search }}">
                <button type="submit" aria-label="جست‌وجو">
                    <svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="10.5" cy="10.5" r="7"/><path d="m16 16 5 5"/></svg>
                </button>
            </form>
            @if($search !== '')
                <div class="sp-filter sp-split"><span>{{ $n($rows->total()) }} نتیجه</span>
                    <a href="{{ route($index, $history ? ['history' => 1] : []) }}">پاک کردن جست‌وجو</a>
                </div>
            @endif
            <div class="sp-list">
                @forelse($rows as $row)
                    @php
                        [$label, $tone] = $state($row);
                        $count = collect($row->items_snapshot)->whereIn('result', ['approval_required', 'absolute_limit'])->count();
                    @endphp
                    <a class="sp-row" href="{{ route($index, ['request' => $row->uuid] + $params) }}" @if($row->is($selected)) aria-current="true" @endif>
                        <span class="sp-split">
                            <strong>{{ $customer($row) }}</strong>
                            <bdi class="sp-time" dir="ltr">{{ $fa(\App\Support\JalaliDate::format($row->requested_at, $history ? 'Y/m/d' : 'H:i')) }}</bdi>
                        </span>
                        <small>پیش‌فاکتور {{ $fa($row->preinvoice_uuid) }} · {{ $n($count) }} ردیف مازاد</small>
                        <span class="sp-tag {{ $tone }}">{{ $label }}</span>
                    </a>
                @empty
                    <p class="sp-empty">{{ $search !== '' ? 'درخواستی با این مشخصات پیدا نشد.' : ($history ? 'هنوز سابقه‌ای ثبت نشده است.' : 'درخواستی در انتظار تصمیم شما نیست.') }}</p>
                @endforelse
            </div>
            @if($rows->hasPages())
                <nav class="sp-pages sp-split" aria-label="صفحه‌های درخواست‌ها">
                    @if(!$rows->onFirstPage())
                        <a rel="prev" href="{{ route($index, ['page' => $rows->currentPage() - 1] + $params) }}">قبلی</a>
                    @endif
                    <span>{{ $n($rows->currentPage()) }} از {{ $n($rows->lastPage()) }}</span>
                    @if($rows->hasMorePages())
                        <a rel="next" href="{{ route($index, ['page' => $rows->currentPage() + 1] + $params) }}">بعدی</a>
                    @endif
                </nav>
            @endif
        </aside>
        @if($selected)
            @php
                $r = $selected;
                [$label, $tone] = $state($r);
                $forward = $r->requiresExecutive() && !$r->executive_id;
                $post = route('commercial.special-sales.decide', ['uuid' => $r->uuid] + $params);
                $oldReason = is_string(old('reason')) ? old('reason') : '';
                $document = $r->document_snapshot ?? [];
                $proposed = !empty($document[0]['proposed']);
            @endphp
            <section class="sp-detail" aria-labelledby="sp-customer">
                @if($direct)<a class="sp-back" href="{{ route($index, $params) }}">بازگشت به فهرست</a>@endif
                <article class="sp-card">
                    <header class="sp-head sp-split">
                        <div class="sp-identity">
                            <span class="sp-shop">
                                <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M3 10v10h18V10M2 9l2-6h16l2 6a3.4 3.4 0 0 1-6.7 0 3.3 3.3 0 0 1-6.6 0A3.4 3.4 0 0 1 2 9ZM9 20v-6h6v6"/></svg>
                            </span>
                            <div>
                                <h2 id="sp-customer">{{ $customer($r) }}</h2>
                                <small>پیش‌فاکتور {{ $fa($r->preinvoice_uuid) }} · فروشنده {{ $seller($r) }}</small>
                            </div>
                        </div>
                        <span class="sp-tag {{ $tone }}">{{ $label }}</span>
                    </header>
                    <div class="sp-body">
                        <div class="sp-section sp-split">
                            <strong>{{ $n($exceptions->count()) }} ردیف نیازمند مجوز</strong>
                            @if($document)<small>از {{ $n(count($document)) }} ردیف پیش‌فاکتور{{ $proposed ? ' پیشنهادی' : '' }}</small>@endif
                        </div>
                        <div class="sp-columns sp-grid" aria-hidden="true">
                            <span>کالا و تنوع</span><span>مجاز بدون تأیید</span><span>درخواست</span><span>مازاد بر ۳۰٪</span>
                        </div>
                        @foreach($exceptions as $line)
                            @php $special = $line['result'] === 'absolute_limit'; @endphp
                            <div class="sp-item sp-grid">
                                <div class="sp-product">
                                    <strong>{{ $fa($line['product']) }}</strong>
                                    <div class="sp-info">
                                        <small>{{ $fa($line['variant']) }} @if(filled($line['code']))· <bdi>{{ $fa($line['code']) }}</bdi>@endif</small>
                                        <span @class(['sp-band', 'sp-warm' => $special])>{{ $special ? 'بیش از ۵۰٪' : 'تا ۵۰٪' }}</span>
                                    </div>
                                </div>
                                <div><small class="sp-mobile">مجاز</small>{{ $n($line['normal_available']) }}</div>
                                <div><small class="sp-mobile">درخواست</small><strong>{{ $n($line['requested']) }}</strong></div>
                                <div><small class="sp-mobile">مازاد</small><strong class="sp-excess">{{ $n($line['requested'] - $line['normal_available']) }} عدد</strong></div>
                            </div>
                        @endforeach
                        <details class="sp-math">
                            <summary>مبنای محاسبه</summary>
                            <div class="sp-calc">
                                @foreach($exceptions as $line)
                                    @php
                                        $projected = $line['used'] + $line['requested'];
                                        $share = $line['base_quantity'] > 0 ? round($projected * 100 / $line['base_quantity'], 1) : null;
                                    @endphp
                                    <p>
                                        <b>{{ $fa($line['product']) }} · {{ $fa($line['variant']) }}</b><br>
                                        مبنای هفته {{ $n($line['base_quantity']) }} عدد، خرید قبلی {{ $n($line['used']) }} عدد،
                                        مجموع پس از سفارش {{ $n($projected) }} عدد
                                        @if($share !== null)({{ $fa(str_replace('.', '٫', (string) $share)) }}٪)@endif
                                        <br>سقف این سفارش بدون تأیید {{ $n($line['normal_available']) }} عدد و با تأیید مدیر فروش {{ $n($line['absolute_available']) }} عدد است.
                                        <br>موجودی {{ $r->display_status === 'pending' ? 'قابل فروش' : 'زمان درخواست' }} {{ $n($line['available_stock']) }} عدد،
                                        مانده پس از فروش {{ $n(max(0, $line['available_stock'] - $line['requested'])) }} عدد
                                    </p>
                                @endforeach
                                @if($r->order)
                                    <p>مبلغ پیش‌فاکتور{{ $proposed ? ' ذخیره‌شده' : '' }} {{ $n($r->order->total_price) }} ریال</p>
                                @endif
                            </div>
                        </details>
                        <div class="sp-notes">
                            <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M4 4h16a1 1 0 0 1 1 1v11a1 1 0 0 1-1 1H9l-6 4V5a1 1 0 0 1 1-1Z"/><path d="M7 9h10M7 13h6"/></svg>
                            <div>
                                <p><b>دلیل فروشنده</b> {{ $fa($r->reason) }}</p>
                                @if($r->forwarded_at)
                                    <p><b>ارجاع به مدیر داخلی</b> {{ $r->forwardedBy?->name }} · <bdi dir="ltr">{{ $time($r->forwarded_at) }}</bdi>
                                        @if(filled($r->forward_note))<br>{{ $fa($r->forward_note) }}@endif
                                    </p>
                                @endif
                            </div>
                        </div>
                        <div class="sp-timing sp-split">
                            <span>زمان درخواست <bdi dir="ltr">{{ $time($r->requested_at) }}</bdi></span>
                            @if($r->display_status === 'pending')<span>مهلت تصمیم <bdi dir="ltr">{{ $time($r->expires_at) }}</bdi></span>@endif
                        </div>
                    </div>
                    @if($r->decided_at)
                        <footer class="sp-decision">
                            @if($r->display_status === 'cancelled')
                                <p><strong>لغو درخواست</strong> · {{ $r->requester?->name }} · <bdi dir="ltr">{{ $time($r->decided_at) }}</bdi></p>
                                @if($r->approved_by)
                                    <p>{{ $r->isEmergencyDecision() ? 'تأیید اضطراری پیش از لغو' : 'تأیید پیش از لغو' }} · {{ $r->decidedBy?->name }}
                                        @if($r->system_approved_at) · <bdi dir="ltr">{{ $time($r->system_approved_at) }}</bdi>@endif
                                    </p>
                                @endif
                            @else
                                <p><strong>{{ $r->isEmergencyDecision() ? 'تأیید اضطراری' : ($r->display_status === 'rejected' ? 'رد درخواست' : 'تأیید سهمیه') }}</strong>
                                    · {{ $r->decidedBy?->name }} · <bdi dir="ltr">{{ $time($r->decided_at) }}</bdi>
                                </p>
                            @endif
                            @if($r->decision_reason)<p>دلیل رد · {{ $fa($r->decision_reason) }}</p>@endif
                            @if($r->isEmergencyDecision())<p>دلیل تأیید اضطراری · {{ $fa($r->emergency_reason) }}</p>@endif
                            @if($r->consumed_at)
                                <p>{{ $r->auto_submitted_at ? 'ارسال خودکار به صف تعیین شرایط فروش' : 'ثبت نهایی پیش‌فاکتور' }} · <bdi dir="ltr">{{ $time($r->consumed_at) }}</bdi></p>
                            @elseif($r->display_status === 'approved')
                                <p>مهلت ثبت نهایی فروشنده تا <bdi dir="ltr">{{ $time($r->approval_expires_at) }}</bdi></p>
                            @endif
                        </footer>
                    @elseif($canAct)
                        <footer class="sp-controls">
                            @unless($forward)
                                <small>{{ $r->submit_version ? 'پس از تأیید، در صورت امکان پیش‌فاکتور خودکار برای تعیین شرایط فروش ارسال می‌شود.' : 'پس از تأیید سهمیه، ثبت نهایی پیش‌فاکتور با فروشنده است.' }}</small>
                            @endunless
                            @if($emergencyApproval)
                                <form method="post" action="{{ $post }}">
                                    @csrf
                                    <input type="hidden" name="version" value="{{ $r->version }}">
                                    <label>دلیل تأیید اضطراری
                                        <textarea name="reason" rows="2" required minlength="5" maxlength="1500" placeholder="حداقل ۵ نویسه">{{ old('action') === 'emergency_approve' ? $oldReason : '' }}</textarea>
                                    </label>
                                    <div class="sp-split">
                                        <small>تصمیم و دلیل آن به نام شما ثبت می‌شود.</small>
                                        <button class="sp-approve" name="action" value="emergency_approve">تأیید اضطراری</button>
                                    </div>
                                </form>
                            @else
                                <div class="sp-actions">
                                    <details class="sp-rejection" @if(old('action') === 'reject') open @endif>
                                        <summary>رد با ذکر دلیل</summary>
                                        <form method="post" action="{{ $post }}">
                                            @csrf
                                            <input type="hidden" name="version" value="{{ $r->version }}">
                                            <label>دلیل رد برای فروشنده
                                                <textarea name="reason" rows="2" required minlength="5" maxlength="1500" placeholder="حداقل ۵ نویسه">{{ old('action') === 'reject' ? $oldReason : '' }}</textarea>
                                            </label>
                                            <button class="sp-reject" name="action" value="reject">ثبت رد درخواست</button>
                                        </form>
                                    </details>
                                    @if($forward)
                                        <details class="sp-forward-note" @if(old('action') === 'forward') open @endif>
                                            <summary>یادداشت برای مدیر داخلی (اختیاری)</summary>
                                            <textarea form="sp-decision" aria-label="یادداشت برای مدیر داخلی" name="reason" rows="2" maxlength="1500">{{ old('action') === 'forward' ? $oldReason : '' }}</textarea>
                                        </details>
                                    @endif
                                    <form id="sp-decision" method="post" action="{{ $post }}">
                                        @csrf
                                        <input type="hidden" name="version" value="{{ $r->version }}">
                                        @if($forward)
                                            <button name="action" value="forward">ارجاع به مدیر داخلی
                                                <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M20 12H4m6 6-6-6 6-6"/></svg>
                                            </button>
                                        @else
                                            <button class="sp-approve" name="action" value="system_approve">
                                                {{ $r->executive_id ? 'تأیید نهایی فروش ویژه' : 'تأیید سهمیه' }}
                                                <svg viewBox="0 0 24 24" aria-hidden="true"><path d="m5 12 4 4L19 6"/></svg>
                                            </button>
                                        @endif
                                    </form>
                                </div>
                            @endif
                        </footer>
                    @endif
                </article>
            </section>
        @endif
    </div>
    <details class="sp-guide">
        <summary>راهنمای سهمیه</summary>
        <div class="sp-calc">
            <p>سهم هر مشتری از مبنای هفتگی هر تنوع با احتساب خریدهای قبلی محاسبه می‌شود.</p>
            <p><b>تا ۳۰٪</b> فروشنده بدون مجوز ثبت می‌کند.</p>
            <p><b>بیش از ۳۰٪ تا ۵۰٪</b> تأیید مدیر فروش لازم است.</p>
            <p><b>بیش از ۵۰٪ تا ۱۰۰٪</b> مدیر فروش درخواست را به مدیر داخلی ارجاع می‌دهد و مدیر داخلی می‌تواند فروش تا کل موجودی قابل فروش را تأیید کند.</p>
            <p>موجودی قابل فروش ۱ تا ۴ عدد از سهمیه معاف است. فروش بیش از موجودی امکان‌پذیر نیست.</p>
        </div>
    </details>
</div>
@endsection
@push('scripts')
<script>
    (() => {
        const list = document.querySelector('.special .sp-list');
        const current = list?.querySelector('[aria-current]');
        if (current && current.offsetTop + current.offsetHeight > list.clientHeight) {
            list.scrollTop = current.offsetTop - (list.clientHeight - current.offsetHeight) / 2;
        }
        const controls = document.querySelector('.special .sp-controls');
        if (!controls) return;
        controls.addEventListener('submit', event => {
            if (controls.getAttribute('aria-busy') === 'true') return event.preventDefault();
            if (!event.defaultPrevented) controls.setAttribute('aria-busy', 'true');
        });
        window.addEventListener('pageshow', () => controls.removeAttribute('aria-busy'));
    })();
</script>
@endpush
