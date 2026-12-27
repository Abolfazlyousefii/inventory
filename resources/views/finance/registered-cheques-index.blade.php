@extends('layouts.app')
@section('title','مدیریت چک‌های دریافتی')
@push('styles')
<link rel="stylesheet" href="{{ asset('css/received-cheques.css') }}?v={{ filemtime(public_path('css/received-cheques.css')) }}">
@endpush
@section('content')
@php
    use App\Services\ReceivedChequeRegister as Register;
    use App\Support\SalesActivityFormat as Fmt;
    use App\Support\PageAccessCatalog;
    $canReceipt = PageAccessCatalog::userCanRoute(auth()->user(), 'account-statements.documents.payments.show');
    $calendar = auth()->user()->hasAnyRole(['admin', 'finance']) || auth()->user()->can('finance.approve');
    $selected = $filters['state'] ?? '';
    $due = $filters['due'] ?? '';
    $clean = route('finance.cheques.index', $archive ? ['archive'=>1] : []);
    $filtered = (bool) array_diff_key($filters, ['archive'=>true]);
    $labels = Register::STATES;
    if ($selected !== 'cash_settled' && !$counts->has('cash_settled')) unset($labels['cash_settled']);
    if ($archive) $labels['unknown'] = 'وصول نامشخص';
    $more = array_intersect_key($filters, array_flip(['bank','seller_id','link','status','received_from','received_to','due_from','due_to','customer_name','cheque_number']));
    $url = static function ($args) use ($filters) {
        return route('finance.cheques.index', array_filter(array_replace($filters, $args), static fn ($value) => filled($value)));
    };
    $icons = [
        'in_hand' => 'M5 5h14a2 2 0 012 2v10a2 2 0 01-2 2H5a2 2 0 01-2-2V7a2 2 0 012-2z M3 10h18 M7 15h4',
        'deposited' => 'M12 3a9 9 0 109 9 9 9 0 00-9-9 M12 7v5l3 2',
        'cash_settled' => 'M3 5h18v14H3z M9 12a3 3 0 106 0 3 3 0 00-6 0 M6 12h1 M17 12h1',
        'cleared' => 'M21 12a9 9 0 11-4-7 M9 11l3 3 9-10',
        'bounced' => 'M9 5l-6 6 6 6 M3 11h11a6 6 0 016 6v2',
        'unknown' => 'M12 3a9 9 0 109 9 9 9 0 00-9-9 M12 8v5 M12 16v.2',
    ];
@endphp
<section dir="rtl" class="rc" id="rc-register">
    <header class="rc-head">
        <div><h1>چک‌های دریافتی</h1><span>{{ Fmt::number($counts->sum('qty')) }} فقره <i></i> {{ Fmt::number($counts->sum('total')) }} ریال</span></div>
        <div class="rc-head-actions">
            @if(PageAccessCatalog::userCanRoute(auth()->user(), 'finance.cheques.report'))
                <a class="rc-btn" href="{{ route('finance.cheques.report') }}">گزارش چک‌ها</a>
            @endif
            @if($calendar)
                <a class="rc-btn" href="{{ route('finance.saeidian-cheques.index') }}">
                    <svg aria-hidden="true"><use href="#rc-calendar"/></svg>تقویم مالی
                </a>
            @endif
            @if(!$archive && PageAccessCatalog::userCanRoute(auth()->user(), 'account-statements.payments.store'))
                <a class="rc-btn rc-primary" href="{{ route('account-statements.index', ['role'=>'customer']) }}" title="مشتری را انتخاب کنید و افزودن پرداخت را بزنید">
                    <svg aria-hidden="true"><use href="#rc-plus"/></svg>ثبت دریافت
                </a>
            @endif
        </div>
    </header>
    @if($archiveCount || $archive)
        <nav class="rc-period" aria-label="دورهٔ ثبت چک">
            <a href="{{ route('finance.cheques.index') }}" @if(!$archive) aria-current="page" @endif>چک‌های جدید</a>
            <a href="{{ route('finance.cheques.index',['archive'=>1]) }}" @if($archive) aria-current="page" @endif>سوابق قبلی <b>{{ Fmt::number($archiveCount) }}</b></a>
            @if($archive)<small>فقط برای مشاهده، خارج از پیگیری روزانه</small>@endif
        </nav>
    @endif
    <svg xmlns="http://www.w3.org/2000/svg" class="rc-defs" aria-hidden="true">
        <symbol id="rc-calendar" viewBox="0 0 24 24"><path d="M5 5h14a2 2 0 012 2v12a2 2 0 01-2 2H5a2 2 0 01-2-2V7a2 2 0 012-2zM3 10h18M8 3v4m8-4v4M8 15h2m4 0h2"/></symbol>
        <symbol id="rc-plus" viewBox="0 0 24 24"><path d="M12 5v14M5 12h14"/></symbol>
        <symbol id="rc-arrow" viewBox="0 0 24 24"><path d="M15 5l-7 7 7 7"/></symbol>
        <symbol id="rc-close" viewBox="0 0 24 24"><path d="M6 6l12 12M6 18L18 6"/></symbol>
        <symbol id="rc-filter" viewBox="0 0 24 24"><path d="M3 7h3m5 0h10M3 17h10m5 0h3"/><circle cx="8.5" cy="7" r="2.5"/><circle cx="15.5" cy="17" r="2.5"/></symbol>
        <symbol id="rc-search-icon" viewBox="0 0 24 24"><circle cx="10.5" cy="10.5" r="6.8"/><path d="M16 16l5 5"/></symbol>
    </svg>
    <p id="rc-saved" role="status" hidden></p>
    @if($errors->any())<div class="alert alert-danger" role="alert">{{ $errors->first() }}</div>@endif
    @unless($archive)
    <nav class="rc-states" aria-label="فیلتر وضعیت وصول">
        @foreach($labels as $key => $label)
            <a href="{{ $url(['state'=>$selected === $key ? null : $key, 'due'=>in_array($key,['in_hand','deposited']) || $due==='missing' ? $due : null]) }}" class="rc-stat rc-{{ $key }}" data-rc-state="{{ $key }}" @if($selected === $key) aria-current="true" @endif>
                <span><svg viewBox="0 0 24 24" aria-hidden="true"><path d="{{ $icons[$key] }}"/></svg>{{ $label }}<b>{{ Fmt::number($counts->get($key)?->qty ?? 0) }}</b></span>
                <strong><bdi>{{ Fmt::number($counts->get($key)?->total ?? 0) }}</bdi> <small>ریال</small></strong>
            </a>
        @endforeach
    </nav>
    @endunless
    <div class="rc-panel">
        <form action="{{ route('finance.cheques.index') }}" method="get" id="rc-search" autocomplete="off">
            @foreach(['archive','state','due','customer_id','customer_name','cheque_number'] as $name)
                @if(isset($filters[$name]))<input type="hidden" name="{{ $name }}" value="{{ $filters[$name] }}">@endif
            @endforeach
            <div class="rc-bar">
                <div class="rc-query">
                    <input type="search" dir="rtl" name="q" id="rc-q" maxlength="120" value="{{ Fmt::fa($filters['q'] ?? '') }}" placeholder="مشتری، شماره چک، شناسه صیادی یا فاکتور" aria-label="جستجوی چک">
                    <button type="submit" aria-label="جستجو"><svg aria-hidden="true"><use href="#rc-search-icon"/></svg></button>
                </div>
                <button type="button" class="rc-btn" id="rc-toggle" aria-expanded="{{ $more ? 'true' : 'false' }}" aria-controls="rc-more">
                    <svg aria-hidden="true"><use href="#rc-filter"/></svg>فیلترها @if($more)<b>{{ Fmt::number(count($more)) }}</b>@endif
                </button>
                <label class="rc-sort">ترتیب
                    <select name="sort">
                        @foreach(['received'=>'آخرین دریافت','due'=>'نزدیک‌ترین تاریخ سررسید','amount'=>'بیشترین مبلغ'] as $k => $v)
                            <option value="{{ $k }}" @selected(($filters['sort'] ?? 'received') === $k)>{{ $v }}</option>
                        @endforeach
                    </select>
                </label>
                @if($filtered)<a class="rc-link" href="{{ $clean }}">پاک کردن فیلترها</a>@endif
            </div>
            <div id="rc-more" @if(!$more) hidden @endif>
                <label>بانک<select name="bank"><option value="">همهٔ بانک‌ها</option>@foreach($banks as $bank)<option value="{{ $bank }}" @selected(($filters['bank'] ?? '') === $bank)>{{ Fmt::fa($bank) }}</option>@endforeach</select></label>
                <label>فروشنده<select name="seller_id"><option value="">همهٔ فروشندگان</option>@foreach($sellers as $seller)<option value="{{ $seller->id }}" @selected((int)($filters['seller_id'] ?? 0) === $seller->id)>{{ $seller->name }}</option>@endforeach</select></label>
                <label>وضعیت صیادی<select name="status"><option value="">همه</option>@foreach(['registered'=>'ثبت‌شده','unregistered'=>'ثبت‌نشده','pending'=>'در انتظار ثبت'] as $k=>$label)<option value="{{ $k }}" @selected(($filters['status'] ?? '') === $k)>{{ $label }}</option>@endforeach</select></label>
                <label>ارتباط با فاکتور<select name="link"><option value="">همهٔ دریافت‌ها</option>@foreach(['unallocated'=>'دارای مبلغ تخصیص‌نیافته','shared'=>'بین چند فاکتور','cancelled'=>'فاکتور لغوشده','conflict'=>'مغایرت سند'] as $k=>$label)<option value="{{ $k }}" @selected(($filters['link'] ?? '') === $k)>{{ $label }}</option>@endforeach</select></label>
                @foreach(['due_from'=>'سررسید از','due_to'=>'سررسید تا','received_from'=>'دریافت از','received_to'=>'دریافت تا'] as $field=>$label)
                    <label>{{ $label }}<input type="text" name="{{ $field }}" dir="ltr" data-jdp data-jdp-only-date value="{{ isset($filters[$field]) ? Fmt::date($filters[$field]) : '' }}" placeholder="سال/ماه/روز" maxlength="10"></label>
                @endforeach
                <button type="submit" class="rc-btn rc-primary">اعمال فیلترها</button>
            </div>
        </form>
        @if($customerName)
            <a class="rc-link rc-customer-filter" href="{{ $url(['customer_id'=>null]) }}" title="حذف فیلتر مشتری">{{ Fmt::fa($customerName) }} ×</a>
        @endif
        <div class="rc-range">
            @if($archive)
            <nav aria-label="وضعیت ثبت‌شده">
                @foreach([''=>'همهٔ سوابق'] + $labels as $key=>$label)
                    <a href="{{ $url(['state'=>$key]) }}" @if($selected===$key) aria-current="true" @endif>{{ $label }}</a>
                @endforeach
            </nav>
            @else
            <nav aria-label="زمان سررسید">
                @foreach([''=>'همهٔ سررسیدها'] + Register::DUE as $key=>$label)
                    <a href="{{ $url(['due'=>$key,'due_from'=>null,'due_to'=>null,'state'=>!$key || $key==='missing' || in_array($selected,['in_hand','deposited']) ? $selected : null]) }}" @if($due===$key && !isset($filters['due_from']) && !isset($filters['due_to'])) aria-current="true" @endif>{{ $label }}</a>
                @endforeach
            </nav>
            @endif
            <div class="rc-sum">
                @if(!$archive && ($summary->sum('awaiting_invoice') || ($filters['link'] ?? '') === 'unallocated'))
                    <a class="rc-chip rc-assign" href="{{ $url(['link'=>($filters['link'] ?? '') === 'unallocated' ? null : 'unallocated']) }}" @if(($filters['link'] ?? '') === 'unallocated') aria-current="true" @endif>
                        در انتظار ارجاع به فاکتور ({{ Fmt::number($summary->sum('awaiting_invoice')) }})
                        @if(($filters['link'] ?? '') === 'unallocated')<svg aria-label="حذف فیلتر ارجاع"><use href="#rc-close"/></svg>@endif
                    </a>
                @endif
                @if($selected && !$archive)<a class="rc-chip rc-{{ $selected }}" href="{{ $url(['state'=>null]) }}">{{ $labels[$selected] }}<svg aria-label="حذف فیلتر وضعیت"><use href="#rc-close"/></svg></a>@endif
                <span>{{ Fmt::number($results->total()) }} فقره</span>
                @if($selected)<strong>{{ Fmt::number($summary->sum('total')) }} ریال</strong>@endif
            </div>
        </div>
        @if($due && $due!=='missing')<p class="rc-hint">پیگیری سررسید فقط شامل چک‌های نزد شرکت و در جریان وصول است.</p>@endif
        <table class="rc-list">
            <thead><tr><th>مشتری و فروشنده</th><th>شماره چک و بانک</th><th>مبلغ <small>(ریال)</small></th><th>سررسید</th><th>فاکتور</th><th>وضعیت وصول</th><th><span class="visually-hidden">جزئیات</span></th></tr></thead>
            <tbody>
            @forelse($results as $item)
                @php
                    $c = $rows->get($item->id);
                    if (!$c) continue;
                    $payment = $c->payment;
                    $parts = $payment?->invoice_id ? collect([$payment->invoice])->filter() : ($payment?->allocatedInvoices ?? collect());
                    if ($item->is_split && !$item->conflict) {
                        $shares = \App\Services\ChequeReceiptParts::intervalShares($payment->shares(), (int) $item->offset_rial, (int) $c->amount);
                        $parts = $parts->filter(fn ($invoice) => isset($shares[$invoice->id]));
                    }
                    $names = $parts->map(fn ($i) => $i->effectiveSeller()?->name)->filter()->unique()->values();
                    $customerName = $payment?->customer?->display_name ?: $c->customer_name ?: $parts->first()?->customer_name ?: 'مشتری نامشخص';
                    $stage = $item->conflict ? 'unknown' : $item->bank_state;
                    $days = $item->due_on ? (int)$today->diffInDays($item->due_on, false) : null;
                    $tracking = !$archive && in_array($stage,['in_hand','deposited'], true);
                    $href = $canReceipt && $payment ? route('account-statements.documents.payments.show', $payment) : null;
                @endphp
                <tr data-rc-row>
                    <td class="rc-name"><strong>{{ Fmt::fa($customerName) }}</strong><small>{{ Fmt::fa($names->take(2)->implode('، ') ?: '—') }}@if($names->count()>2) و {{ Fmt::number($names->count()-2) }} نفر دیگر@endif</small></td>
                    <td class="rc-num"><bdi>{{ Fmt::fa($c->cheque_number ?: '—') }}</bdi><small>{{ Fmt::fa($c->bank_name ?: $payment?->bank_name ?: '—') }}</small></td>
                    <td class="rc-amount"><bdi>{{ Fmt::number($c->amount) }}</bdi><small>ریال</small></td>
                    <td class="rc-due"><span>سررسید </span><bdi>{{ Fmt::date($item->due_on) }}</bdi>
                        @if($tracking && $days !== null && $days <= 1)<small class="{{ $days<0?'rc-late':'rc-soon' }}">{{ $days<0 ? Fmt::number(abs($days)).' روز گذشته' : ($days === 0 ? 'امروز' : 'فردا') }}</small>@endif
                    </td>
                    <td class="rc-parts">
                        @if($href)<a href="{{ $href }}" title="مشاهدهٔ سند دریافت">@endif
                        @if($parts->isNotEmpty())
                            <span>فاکتور </span>{{ Fmt::fa($parts->take(2)->pluck('uuid')->implode('، ')) }}@if($parts->count()>2) و {{ Fmt::number($parts->count()-2) }} مورد دیگر@endif
                        @else
                            {{ $item->conflict ? '—' : 'بدون تخصیص به فاکتور' }}
                        @endif
                        @if($href)</a>@endif
                        @if($item->cancelled)<small class="rc-late">فاکتور لغوشده</small>@elseif($item->conflict)<small class="rc-late">مغایرت سند</small>@elseif($item->unallocated>0 && $parts->count())<small>تخصیص جزئی</small>@endif
                    </td>
                    <td class="rc-status"><span class="rc-chip rc-{{ $archive && $stage==='unknown' ? 'historical' : $stage }}">{{ $labels[$stage] }}</span></td>
                    <td class="rc-action"><button type="button" data-rc-detail="{{ route('finance.cheques.show', $c) }}" aria-haspopup="dialog" aria-label="جزئیات چک {{ Fmt::fa($c->cheque_number) }}"><svg aria-hidden="true"><use href="#rc-arrow"/></svg></button></td>
                </tr>
            @empty
                <tr><td class="rc-empty" colspan="7">
                    @if($filtered)
                        چکی با این مشخصات پیدا نشد. <a href="{{ $clean }}">پاک کردن فیلترها</a>
                    @elseif($archive)
                        سابقه‌ای برای نمایش وجود ندارد.
                    @else
                        هنوز چک جدیدی ثبت نشده است.
                        @if($archiveCount)<a href="{{ route('finance.cheques.index',['archive'=>1]) }}">مشاهدهٔ سوابق قبلی</a>@endif
                    @endif
                </td></tr>
            @endforelse
            </tbody>
        </table>
        @if($results->hasPages())
            <nav class="rc-pages" aria-label="صفحات چک‌ها">
                <span>{{ Fmt::number($results->firstItem()) }} تا {{ Fmt::number($results->lastItem()) }} از {{ Fmt::number($results->total()) }} فقره</span>
                @if($results->previousPageUrl())<a href="{{ $results->previousPageUrl() }}">قبلی</a>@endif
                @foreach($results->getUrlRange(max(1,$results->currentPage()-2),min($results->lastPage(),$results->currentPage()+2)) as $p=>$href)
                    <a href="{{ $href }}" @if($p===$results->currentPage()) aria-current="page" @endif>{{ Fmt::number($p) }}</a>
                @endforeach
                @if($results->nextPageUrl())<a href="{{ $results->nextPageUrl() }}">بعدی</a>@endif
            </nav>
        @endif
    </div>
    <dialog id="rc-detail" aria-label="جزئیات چک">
        <div class="rc-dialog-head"><h2>جزئیات چک</h2><button type="button" data-rc-close aria-label="بستن"><svg><use href="#rc-close"/></svg></button></div>
        <div id="rc-content" aria-live="polite"></div>
    </dialog>
</section>
@endsection
@push('scripts')
<script defer src="{{ asset('js/received-cheques.js') }}?v={{ filemtime(public_path('js/received-cheques.js')) }}"></script>
@endpush
