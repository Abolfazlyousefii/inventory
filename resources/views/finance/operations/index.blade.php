<x-app-layout>
    <x-slot name="title">عملیات مالی</x-slot>
    @php
        // Keep the existing calendar visibility rule; this redesign adds no grants.
        $showCalendar = auth()->user()?->hasAnyRole(['admin','finance']) || auth()->user()?->can('finance.approve');
        $fa = fn($n) => strtr((string)$n,['0'=>'۰','1'=>'۱','2'=>'۲','3'=>'۳','4'=>'۴','5'=>'۵','6'=>'۶','7'=>'۷','8'=>'۸','9'=>'۹']);
        $tools = [];
        if ($showCalendar) $tools[] = ['key'=>'calendar','title'=>'تقویم مالی آریا','tag'=>'برنامه‌ریزی مالی','description'=>'چک‌های صادره، تعهدات مالی و خواباندن چک مشتری را مدیریت کنید و کسری روزانه را بررسی کنید.','features'=>['چک‌های صادره','تعهدات مالی','خواباندن چک مشتری','کسری روزانه'],'url'=>route('finance.saeidian-cheques.index'),'action'=>'بازکردن تقویم','intro'=>'برای برنامه‌ریزی سررسیدها و تعهدات پرداخت، تقویم مالی را باز کنید. کسری روزانه بر اساس اطلاعات ثبت‌شدهٔ همان روز بررسی می‌شود؛ برنامه‌ریزی پرداخت با پرداخت یا وصول واقعی یکسان نیست.'];
        $tools[] = ['key'=>'calculator','title'=>'ماشین حساب فروش شرایطی','tag'=>'ابزار محاسبات مالی','description'=>'پیش‌پرداخت، مبلغ و سررسید چک‌های مشتری، سود روزانه و ماهانه و جمع پرداخت‌ها را محاسبه کنید.','features'=>['پیش‌پرداخت','مبلغ و سررسید چک‌ها','سود روزانه و ماهانه','جمع پرداخت‌ها'],'url'=>route('finance.reports.payment-calculator.index'),'action'=>'بازکردن ماشین‌حساب','intro'=>'برای بررسی شرایط پرداخت مشتری، ماشین حساب فروش شرایطی را باز کنید. محاسبه بر اساس ورودی‌ها و قواعد خود ابزار انجام می‌شود؛ نتیجهٔ محاسبه به‌تنهایی دریافت وجه، ثبت چک یا تأیید مالی محسوب نمی‌شود.'];
        if (\App\Support\PageAccessCatalog::userCanRoute(auth()->user(), 'finance.cheques.index')) {
            $tools[] = [
                'key' => 'cheques', 'title' => 'مدیریت چک‌های دریافتی', 'tag' => 'پیگیری وصول',
                'description' => 'چک مشتری را پیدا کنید، سررسید و فاکتورهای مرتبط را ببینید و وضعیت وصول را پیگیری کنید.',
                'features' => ['سررسیدها', 'وضعیت وصول', 'چک‌های برگشتی', 'فاکتورهای مرتبط'],
                'url' => route('finance.cheques.index'), 'action' => 'مشاهدهٔ چک‌ها',
                'intro' => 'برای پیگیری چک مشتری از این قسمت وارد شوید. دریافت چک، ثبت صیادی و وصول بانکی هرکدام وضعیت جداگانه‌ای دارند.',
            ];
        }
    @endphp
    @push('styles')
        <link rel="stylesheet" href="{{ asset('css/finance-reports.css') }}?v={{ filemtime(public_path('css/finance-reports.css')) }}">
        <link rel="stylesheet" href="{{ asset('css/finance-report-directory.css') }}?v={{ filemtime(public_path('css/finance-report-directory.css')) }}">
        <link rel="stylesheet" href="{{ asset('css/finance-operations-directory.css') }}?v={{ filemtime(public_path('css/finance-operations-directory.css')) }}">
    @endpush
    <section class="finance-report-page finance-directory finance-directory--reports finance-directory--operations" id="finance-operations-directory">
        <header class="frd-heading"><div><span class="frd-eyebrow">ابزارهای مالی</span><h1>عملیات مالی</h1><p>ابزارهای فروش، پیگیری چک‌ها و برنامه‌ریزی تعهدات مالی.</p></div><button type="button" class="frd-help" id="fop-help-open" aria-label="راهنمای ابزارهای مالی">?</button></header>
        <div class="frd-toolbar"><div class="frd-count"><h2>ابزارهای در دسترس</h2><span>{{ $fa(count($tools)) }} ابزار</span></div><a class="fop-reports-link" href="{{ route('finance.reports.index') }}"><svg aria-hidden="true" viewBox="0 0 24 24"><path d="M4 20h17M6 16v-5M12 16V4M18 16V8"/></svg>گزارش‌های مالی</a></div>
        <div class="finance-reports-grid" id="fop-grid">
            @foreach($tools as $tool)
            <article class="finance-report-directory-card frd-card fop-card is-{{ $tool['key'] }}" data-tool="{{ $tool['key'] }}" aria-labelledby="fop-title-{{ $tool['key'] }}">
                <div class="fop-card-heading"><span class="frd-icon" aria-hidden="true"><svg viewBox="0 0 24 24">@if($tool['key']==='calendar')<rect x="3" y="5" width="18" height="16" rx="3"/><path d="M7 3v5M17 3v5M3 11h18M7 15h2M14 15h2M7 18h2"/>@elseif($tool['key']==='cheques')<rect x="2" y="5" width="20" height="14" rx="3"/><path d="M6 9h5m-5 5h3m5-1 2 2 4-5"/>@else<rect x="5" y="2" width="14" height="20" rx="3"/><path d="M8 6h8M8 11h2m4 0h2m-8 4h2m4 0h2m-8 4h2m4 0h2"/>@endif</svg></span><div><span class="fop-category">{{ $tool['tag'] }}</span><h2 id="fop-title-{{ $tool['key'] }}"><a href="{{ $tool['url'] }}">{{ $tool['title'] }}</a></h2></div></div>
                <p class="fop-description">{{ $tool['description'] }}</p>
                <div class="fop-art" aria-hidden="true">
                    @if($tool['key']==='calendar')
                    <div class="fop-calendar"><div class="fop-preview-heading">تقویم شمسی <span>▦</span></div><div class="fop-days">@foreach(['ش','ی','د','س','چ','پ','ج'] as $day)<span>{{ $day }}</span>@endforeach @for($i=1;$i<=28;$i++)<span class="{{ in_array($i,[4,11,18,23])?'fop-highlight':'' }}">{{ $fa($i) }}</span>@endfor</div></div>
                    <div class="fop-art-copy"><small>نمای شماتیک ابزار</small><div><i>▤</i><p><strong>چک‌های صادره</strong><span>پیگیری سررسید</span></p></div><div><i>▣</i><p><strong>تعهدات مالی</strong><span>برنامه‌ریزی پرداخت</span></p></div><em>بررسی روزانه</em></div>
                    @elseif($tool['key']==='cheques')
                    <div class="fop-calendar fop-cheque-preview">
                        <div class="fop-preview-heading">چک دریافتی <span>✓</span></div>
                        <svg viewBox="0 0 124 72" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">
                            <rect x="5" y="12" width="114" height="51" rx="6"/><path d="M17 25h23m20 0h46M17 37h89M73 50h33"/>
                            <path d="M17 51q8-11 11-2t6-1l6 3h7"/>
                        </svg>
                    </div>
                    <div class="fop-art-copy"><small>نمای شماتیک ابزار</small><div><i>۱</i><p><strong>نزد شرکت</strong></p></div><div><i>۲</i><p><strong>در جریان وصول</strong></p></div><div><i>۳</i><p><strong>نتیجهٔ بانک</strong></p></div></div>
                    @else
                    <div class="fop-calculator"><div class="fop-display"><span>محاسبهٔ شرایط</span><strong>—</strong></div><div class="fop-keys">@foreach(['۷','۸','۹','۴','۵','۶','۱','۲','۳','٪','۰','='] as $key)<span>{{ $key }}</span>@endforeach</div></div>
                    <div class="fop-art-copy"><small>نمای شماتیک ابزار</small><div class="fop-line"><span>مبلغ فاکتور</span><i></i></div><div class="fop-line"><span>پیش‌پرداخت</span><i></i></div><div class="fop-line fop-result"><span>جمع پرداخت‌ها</span><strong>—</strong></div></div>
                    @endif
                </div>
                <ul class="fop-features">@foreach($tool['features'] as $feature)<li><svg viewBox="0 0 20 20" aria-hidden="true"><path d="m4 10 4 4 8-8"/></svg>{{ $feature }}</li>@endforeach</ul>
                <footer class="fop-card-footer"><a href="{{ $tool['url'] }}">{{ $tool['action'] }} <svg aria-hidden="true" viewBox="0 0 20 20"><path d="M15 10H5m5-5-5 5 5 5"/></svg></a><button type="button" data-tool-intro="{{ $tool['title'] }}" data-intro-text="{{ $tool['intro'] }}">معرفی ابزار</button></footer>
            </article>
            @endforeach
        </div>
        <p class="fop-footnote">تصاویر کارت‌ها شماتیک‌اند؛ برای مشاهده و انجام عملیات واقعی، ابزار موردنظر را باز کنید.</p>
        <dialog id="fop-dialog" aria-labelledby="fop-dialog-title"><header><h2 id="fop-dialog-title">راهنمای ابزارهای مالی</h2><button type="button" id="fop-dialog-close" aria-label="بستن راهنما">×</button></header><div id="fop-dialog-body"></div></dialog>
    </section>
    @push('scripts')<script src="{{ asset('js/finance-operations-directory.js') }}?v={{ filemtime(public_path('js/finance-operations-directory.js')) }}" defer></script>@endpush
</x-app-layout>
