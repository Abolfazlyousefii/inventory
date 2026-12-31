@extends('layouts.app')
@section('title','فروش ویژه')
@section('content_class','app-content-wide')
@push('styles')
<link rel="stylesheet" href="{{ asset('css/special-sales.css') }}?v={{ filemtime(public_path('css/special-sales.css')) }}">
@endpush
@section('content')
@php
    $fa = static fn($s) => strtr((string)$s, ['0'=>'۰','1'=>'۱','2'=>'۲','3'=>'۳','4'=>'۴','5'=>'۵','6'=>'۶','7'=>'۷','8'=>'۸','9'=>'۹',','=>'٬']);
    $n = static fn($s) => $fa(number_format((int)$s));
    $time = static fn($v) => $fa(\App\Support\JalaliDate::dateTime($v));
    $customer = static fn($r) => $r->customer?->display_name ?: ($r->customer?->company_name ?: 'مشتری '.$fa($r->customer_id));
    $seller = static fn($r) => $r->seller?->name ?: ($r->requester?->name ?: '—');
    $state = static fn($r) => match ($r->display_status) {
        'pending' => $r->executive_id ? 'نزد مدیر اجرایی' : ($r->requiresExecutive() ? 'نیاز به ارجاع' : 'نزد مدیر فروش'),
        'approved'=>'تأیید شده', 'consumed'=>'ارسال شده', 'rejected'=>'رد شده', 'expired'=>'منقضی',
        'cancelled'=>'لغو شده', 'stale'=>'نیاز به درخواست تازه', default=>'بسته شده',
    };
    $index = route('commercial.special-sales.index');
    $params = request()->only(['history','q','page']);
@endphp
<div class="special" dir="rtl">
    <header class="sp-top">
        <div><h1>فروش ویژه</h1><span>{{ $executive ? 'ارجاع‌های مدیر فروش' : 'درخواست‌های افزایش سهمیه' }}</span></div>
        <nav><a href="{{ $index }}" @if(!$history) aria-current="page" @endif>در انتظار من</a>
            <a href="{{ $index }}?history=1" @if($history) aria-current="page" @endif>همه و سوابق</a></nav>
    </header>
    @if(session('quota_notice'))<div class="sp-notice" role="status">{{ session('quota_notice') }}</div>@endif
    @if($selected)
        @php
            $r = $selected;
            $escalate = $r->requiresExecutive() && !$r->executive_id;
            $post = route('commercial.special-sales.decide', $r->uuid);
            $exceptions = $items->reject(fn($line) => $line['result'] === 'normal');
        @endphp
        <article class="sp-card">
            <div class="sp-head">
                <div><span class="sp-tag">{{ $state($r) }}</span><span>پیش‌فاکتور {{ $fa($r->preinvoice_uuid) }}</span></div>
                <a href="{{ route('commercial.special-sales.index', $params) }}">بازگشت به فهرست ←</a>
            </div>
            <div class="sp-meta">
                <div><small>مشتری</small><strong>{{ $fa($customer($r)) }}</strong></div>
                <div><small>فروشنده</small><strong>{{ $seller($r) }}</strong></div>
                <div><small>مبلغ سند{{ $proposal ? ' ذخیره‌شده' : '' }} (ریال)</small><strong>{{ $r->order ? $n($r->order->total_price) : '—' }}</strong></div>
                <div><small>{{ $canAct ? 'مهلت تصمیم' : 'زمان درخواست' }}</small><bdi dir="ltr">{{ $time($canAct ? $r->expires_at : $r->requested_at) }}</bdi></div>
            </div>
            <div class="sp-notes">
                <p><b>دلیل فروشنده</b> {{ $fa($r->reason) }}</p>
                @if($r->forwarded_at)<p><b>ارجاع {{ $r->forwardedBy?->name }}</b> <bdi dir="ltr">{{ $time($r->forwarded_at) }}</bdi> {{ $fa($r->forward_note) }}</p>@endif
                @if($r->decision_reason)<p><b>دلیل رد</b> {{ $fa($r->decision_reason) }}</p>@endif
                @if($r->decided_at)
                    <p><b>{{ $r->system_approved_at ? 'تأیید سیستمی' : 'تصمیم' }} {{ $r->decidedBy?->name }}</b> <bdi dir="ltr">{{ $time($r->decided_at) }}</bdi></p>
                @endif
            </div>
            <div class="sp-section"><strong>{{ $n($exceptions->count()) }} تنوع نیازمند مجوز</strong>
                <span>{{ $canAct ? 'موجودی قابل فروش پیش از این سفارش' : 'موجودی زمان درخواست' }}</span></div>
            <div class="sp-table" tabindex="0" role="region" aria-label="تنوع‌های نیازمند مجوز">
                <table><thead><tr><th>کالا و تنوع</th><th>موجودی</th><th>مصرف هفته</th><th>ماندهٔ عادی</th><th>درخواست</th><th>موجودی پس از فروش</th></tr></thead>
                <tbody>
                @foreach($exceptions as $line)
                    <tr><td><strong>{{ $fa($line['product']) }}</strong><small>{{ $fa($line['variant']) }} · {{ $fa($line['code']) }}</small></td>
                        <td data-label="موجودی">{{ $n($line['available_stock']) }}</td>
                        <td data-label="مصرف هفته">{{ $n($line['used']) }} <small>از مبنای {{ $n($line['base_quantity']) }}</small></td>
                        <td data-label="ماندهٔ عادی">{{ $n($line['normal_available']) }}</td>
                        <td data-label="درخواست"><span class="sp-tag {{ $line['result']==='absolute_limit' ? 'sp-warm' : '' }}">{{ $n($line['requested']) }} عدد</span>
                            <small>{{ $line['result']==='absolute_limit' ? 'بیش از ۵۰٪' : 'تا ۵۰٪' }}</small></td>
                        <td data-label="پس از فروش">{{ $n(max(0, $line['available_stock']-$line['requested'])) }}</td></tr>
                @endforeach
                </tbody></table>
            </div>
            <details class="sp-lines"><summary>همهٔ اقلام درخواست ({{ $n(count($r->document_snapshot ?? [])) }} ردیف)</summary>
                @foreach($r->document_snapshot ?? [] as $line)
                    <p><span>{{ $fa(($line['product'] ?? '').' · '.($line['variant'] ?? '')) }}</span><b>{{ $n($line['quantity']) }} عدد</b></p>
                @endforeach
            </details>
            @if($canAct)
                <div class="sp-controls">
                    <form method="post" action="{{ $post }}">
                        @csrf<input type="hidden" name="version" value="{{ $r->version }}">
                        @if($escalate)
                            <label>یادداشت برای مهندس دست‌آموز (اختیاری)<textarea name="reason" rows="2" maxlength="1500"></textarea></label>
                            <button class="sp-primary" name="action" value="forward">تأیید و ارجاع به مهندس دست‌آموز</button>
                        @elseif($systemApproval)
                            <button type="submit" class="sp-primary" name="action" value="system_approve">تأیید سیستمی</button>
                        @else
                            @if($otpReady)
                                <label>کد پیامک‌شده به شما<input name="code" type="text" inputmode="numeric" dir="ltr" autocomplete="one-time-code" maxlength="6" pattern="[0-9۰-۹٠-٩]{6}" required autofocus></label>
                                <button class="sp-primary" name="action" value="approve">تأیید فروش ویژه</button>
                            @endif
                            <button @class(['sp-primary'=>!$otpReady]) name="action" value="otp" formnovalidate>{{ $otpReady ? 'ارسال مجدد کد' : 'دریافت کد تأیید' }}</button>
                        @endif
                    </form>
                    <details><summary>رد درخواست</summary>
                        <form method="post" action="{{ $post }}">@csrf<input type="hidden" name="version" value="{{ $r->version }}">
                            <label>دلیل رد برای فروشنده<textarea rows="2" name="reason" required minlength="5" maxlength="1500"></textarea></label>
                            <button class="sp-reject" name="action" value="reject">ثبت رد درخواست</button>
                        </form>
                    </details>
                </div>
                @push('scripts')
                    <script>
                        (() => {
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
            @endif
        </article>
    @else
        <section class="sp-card">
            <div class="sp-head"><strong>{{ $n($rows->total()) }} درخواست</strong>
                <form method="get" action="{{ $index }}">
                    @if($history)<input type="hidden" name="history" value="1">@endif
                    <input type="search" aria-label="جست‌وجو در درخواست‌ها" placeholder="شماره، مشتری یا فروشنده" name="q" maxlength="80" value="{{ $search }}">
                    <button>جست‌وجو</button>
                </form>
            </div>
            @forelse($rows as $row)
                <a class="sp-row" href="{{ route('commercial.special-sales.index', $params+['request'=>$row->uuid]) }}">
                    <span><strong>{{ $fa($customer($row)) }}</strong><small>پیش‌فاکتور {{ $fa($row->preinvoice_uuid) }} · {{ $seller($row) }}</small></span>
                    <span>{{ $n(collect($row->items_snapshot)->where('result','!=','normal')->count()) }} تنوع<small><bdi dir="ltr">{{ $time($row->requested_at) }}</bdi></small></span>
                    <span class="sp-tag {{ $row->requiresExecutive() && $row->display_status==='pending' ? 'sp-warm' : '' }}">{{ $state($row) }}</span>
                    <b>{{ $row->display_status==='pending' && ($row->executive_id ? $executive : !$executive) ? 'بررسی' : 'مشاهده' }} ←</b>
                </a>
            @empty
                <p class="sp-empty">{{ $search ? 'درخواستی با این مشخصات پیدا نشد.' : ($history ? 'هنوز درخواستی ثبت نشده است.' : 'درخواستی در انتظار تصمیم شما نیست.') }}</p>
            @endforelse
            @if($rows->hasPages())<div class="sp-head">
                @if($rows->previousPageUrl())<a href="{{ $rows->previousPageUrl() }}">قبلی</a>@endif
                <span>{{ $n($rows->currentPage()) }} از {{ $n($rows->lastPage()) }}</span>
                @if($rows->nextPageUrl())<a href="{{ $rows->nextPageUrl() }}">بعدی</a>@endif
            </div>@endif
        </section>
    @endif
</div>
@endsection
