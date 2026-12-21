<x-app-layout>
    <x-slot name="title">گزارش‌های مالی</x-slot>
    @push('styles')
        <link rel="stylesheet" href="{{ asset('css/finance-reports.css') }}?v={{ filemtime(public_path('css/finance-reports.css')) }}">
        <link rel="stylesheet" href="{{ asset('css/finance-report-directory.css') }}?v={{ filemtime(public_path('css/finance-report-directory.css')) }}">
    @endpush
    @php
        $fa = fn($n) => strtr((string)$n,['0'=>'۰','1'=>'۱','2'=>'۲','3'=>'۳','4'=>'۴','5'=>'۵','6'=>'۶','7'=>'۷','8'=>'۸','9'=>'۹']);
        $meta = [
            'returns'=>['tag'=>'برگشت از فروش','chips'=>['فروشنده','سالم و معیوب','ریز فاکتور'],'note'=>'مقایسهٔ مبلغ و تعداد اقلام برگشتی با فروش هر نفر بر اساس تاریخ فاکتور، همراه با مشاهدهٔ اسناد قطعی.'],
            'receipts'=>['tag'=>'تحلیل دریافت‌ها','chips'=>['نقدی و چکی','روند دریافت','سررسید'],'note'=>'بررسی دریافت‌های ثبت‌شده و سررسید چک‌ها؛ دریافت چک با وصول وجه متفاوت است.'],
            'sales'=>['tag'=>'تحلیل فروش','chips'=>['کالا و تنوع','تعداد و مبلغ','رتبه‌بندی'],'note'=>'مقایسهٔ کالاها و تنوع‌ها بر اساس فروش ارسال‌شده، تعداد و مبلغ فروش.'],
            'flow'=>['tag'=>'تحلیل فرایند انبار','chips'=>['ارسال مستقیم','تأیید مجدد مالی','تغییر اقلام'],'note'=>'مقایسهٔ مسیر فاکتورهای واردشده به انبار، دلایل ارجاع و تغییرات مستند جمع‌آوری.'],
        ];
    @endphp
    <section class="finance-report-page finance-directory finance-directory--reports" id="finance-report-directory" data-storage-key="ariya-finance-directory-{{ auth()->id() }}">
        <header class="frd-heading"><div><span class="frd-eyebrow">مرکز گزارش‌ها</span><h1>گزارش‌های مالی</h1><p>دریافت‌ها، فروش و مسیر فاکتورها؛ گزارش موردنیازتان را انتخاب کنید.</p></div><button type="button" class="frd-help" id="frd-help-open" aria-label="راهنمای انتخاب گزارش">?</button></header>
        <div class="frd-toolbar" role="region" aria-label="ابزارهای فهرست گزارش‌ها">
            <div class="frd-count"><h2>گزارش‌های در دسترس</h2><span id="frd-count" aria-live="polite">{{ $fa(count($reports)) }} گزارش</span></div>
            <div class="frd-tools"><button type="button" id="frd-saved" aria-pressed="false"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="m12 3 2.8 5.7 6.2.9-4.5 4.4 1.1 6.2-5.6-2.9-5.6 2.9 1.1-6.2L3 9.6l6.2-.9Z"/></svg>نشان‌شده‌ها</button><label class="frd-search"><svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="10.5" cy="10.5" r="6.5"/><path d="m16 16 4 4"/></svg><input id="frd-search" type="search" placeholder="جست‌وجو در گزارش‌ها…" aria-label="جست‌وجو در گزارش‌ها"><kbd>/</kbd></label><div class="frd-view" role="group" aria-label="نوع نمایش"><button type="button" data-frd-view="grid" aria-label="نمایش کارتی" aria-pressed="true"><svg viewBox="0 0 24 24" aria-hidden="true"><rect x="4" y="4" width="6" height="6" rx="1"/><rect x="14" y="4" width="6" height="6" rx="1"/><rect x="4" y="14" width="6" height="6" rx="1"/><rect x="14" y="14" width="6" height="6" rx="1"/></svg></button><button type="button" data-frd-view="list" aria-label="نمایش فهرستی" aria-pressed="false"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M9 6h12M9 12h12M9 18h12M3 6h2M3 12h2M3 18h2"/></svg></button></div></div>
        </div>
        <div class="finance-reports-grid" id="frd-grid">
            @foreach($reports as $report)
                @php
                    $kind = match (basename($report['url'])) {
                        'receipts'=>'receipts', 'invoice-flow'=>'flow', 'seller-returns'=>'returns', default=>'sales',
                    };
                    $info = $meta[$kind];
                @endphp
                <article class="finance-report-directory-card frd-card is-{{ $kind }}" data-report-key="{{ $kind }}" aria-labelledby="frd-title-{{ $kind }}">
                    <div class="frd-card-top"><div class="frd-card-category"><span class="frd-icon" aria-hidden="true"><svg viewBox="0 0 24 24">
                        @if($kind==='receipts')<path d="M18 7V5H5a2 2 0 0 0-2 2v12a2 2 0 0 0 2 2h15V9H5a2 2 0 0 1 0-4M20 13h-5v4h5"/>
                        @elseif($kind==='sales')<path d="M4 20h17M6 16v-5M12 16V4M18 16V8"/>
                        @elseif($kind==='returns')<path d="M9 5 4 10l5 5M4 10h10a6 6 0 0 1 0 12h-2M14 3h7v10"/>
                        @else<rect x="9" y="3" width="6" height="5" rx="1"/><rect x="3" y="16" width="6" height="5" rx="1"/><rect x="15" y="16" width="6" height="5" rx="1"/><path d="M12 8v4M6 16v-4h12v4"/>@endif
                    </svg></span><span>{{ $info['tag'] }}</span></div><button type="button" class="frd-star" data-save="{{ $kind }}" aria-label="نشان‌کردن {{ $report['title'] }}" aria-pressed="false" title="افزودن به نشان‌شده‌ها"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="m12 3 2.8 5.7 6.2.9-4.5 4.4 1.1 6.2-5.6-2.9-5.6 2.9 1.1-6.2L3 9.6l6.2-.9Z"/></svg></button></div>
                    <div class="frd-copy"><h2 id="frd-title-{{ $kind }}"><a href="{{ $report['url'] }}">{{ $report['title'] }}</a></h2><p>{{ $report['description'] }}</p></div>
                    <div class="frd-art" aria-hidden="true"><span>نمای شماتیک</span><svg viewBox="0 0 360 130" fill="none">
                        @if($kind==='receipts')
                            <path class="frd-area" d="M25 105C57 100 59 81 86 83S121 99 146 66 182 74 209 44 248 55 274 30 314 17 335 13V125H25Z"/>
                            <path class="frd-line" d="M25 105C57 100 59 81 86 83S121 99 146 66 182 74 209 44 248 55 274 30 314 17 335 13"/>
                            <path class="frd-dashed" d="M25 120C66 118 68 101 104 103S150 117 178 98 215 107 246 83 293 89 335 61"/>
                            <circle cx="209" cy="44" r="5" class="frd-point"/>
                        @elseif($kind==='returns')
                            @foreach([0.72,0.94,0.61,0.81] as $i=>$share)
                                <rect x="30" y="{{ 21+$i*27 }}" width="275" height="13" rx="4" fill="currentColor" opacity=".14"/>
                                <rect x="30" y="{{ 21+$i*27 }}" width="{{ 275*$share }}" height="13" rx="4" fill="currentColor" opacity=".8"/>
                            @endforeach
                        @elseif($kind==='sales')
                            @foreach([22,40,65,57,90,110,97,47] as $i=>$height)<rect x="{{ 26+$i*39 }}" y="{{ 120-$height }}" width="24" height="{{ $height }}" rx="4" fill="currentColor" opacity="{{ [0.14,0.25,0.4,0.55,0.7,0.9,0.8,0.15][$i] }}"/>@endforeach
                            <path class="frd-line" d="m37 74 39-22 39 13 39-25 39 9 39-39 39 14"/><circle cx="232" cy="10" r="5" class="frd-point"/>
                        @else
                            <path class="frd-line" d="M115 29h32c28 0 22 36 49 36h48"/><path class="frd-dashed" d="M115 103h32c28 0 22-38 49-38h48"/><circle cx="196" cy="65" r="5" fill="currentColor"/>
                            <rect x="52" y="8" width="68" height="43" rx="12" class="frd-node"/><rect x="52" y="81" width="68" height="43" rx="12" class="frd-node"/><rect x="244" y="36" width="65" height="60" rx="14" class="frd-node"/>
                            <g stroke="#4b9d8b" stroke-width="2"><path d="M72 22h23v15H72ZM95 27h9l5 8v2H95"/><circle cx="79" cy="39" r="3"/><circle cx="101" cy="39" r="3"/></g><g stroke="#be974d" stroke-width="2"><rect x="72" y="94" width="32" height="18" rx="3"/><path d="M72 100h32"/></g><g stroke="currentColor" stroke-width="2"><path d="M265 49h17l8 8v26h-25Z M282 49v9h8 M271 65h12M271 71h12M271 77h8"/></g>
                        @endif
                    </svg></div>
                    <div class="frd-chips">@foreach($info['chips'] as $chip)<span>{{ $chip }}</span>@endforeach</div>
                    <footer class="frd-card-footer"><a href="{{ $report['url'] }}">بازکردن گزارش <span aria-hidden="true">←</span></a><button type="button" data-intro="{{ $kind }}" aria-label="معرفی {{ $report['title'] }}" data-description="{{ $info['note'] }}">معرفی گزارش</button></footer>
                </article>
            @endforeach
        </div>
        <div class="frd-empty" id="frd-empty" role="status" hidden><h2>گزارشی پیدا نشد</h2><p>عبارت جست‌وجو یا فیلتر نشان‌شده‌ها را تغییر دهید.</p><button type="button" id="frd-reset">نمایش همهٔ گزارش‌ها</button></div>
        <p class="frd-readonly">مشاهدهٔ گزارش‌ها، تغییری در فاکتورها و اطلاعات مالی ایجاد نمی‌کند.</p>
        <dialog id="frd-dialog" aria-labelledby="frd-dialog-title"><header><h2 id="frd-dialog-title">راهنمای انتخاب گزارش</h2><button type="button" id="frd-dialog-close" aria-label="بستن راهنما">×</button></header><div id="frd-dialog-body"></div></dialog>
    </section>
    @push('scripts')<script src="{{ asset('js/finance-report-directory.js') }}?v={{ filemtime(public_path('js/finance-report-directory.js')) }}" defer></script>@endpush
</x-app-layout>
