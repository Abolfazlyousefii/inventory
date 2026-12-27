<x-app-layout>
    <x-slot name="title">فروش و برگشت به تفکیک فروشنده</x-slot>
    @push('styles')
        <link rel="stylesheet" href="{{ asset('css/seller-returns.css') }}?v={{ filemtime(public_path('css/seller-returns.css')) }}">
        <link rel="stylesheet" href="{{ asset('css/seller-comparison.css') }}?v={{ filemtime(public_path('css/seller-comparison.css')) }}">
    @endpush
    @php
        $summary = $report['summary'];
        $fa = fn($v) => strtr(\App\Support\SalesActivityFormat::fa($v), [','=>'٬', '.'=>'٫']);
        $num = fn($v) => $v === null ? '—' : $fa(number_format($v));
        $rate = fn($v) => $v === null ? '—' : $fa(number_format($v, 2)).'٪';
        $url = fn($change=[]) => route('finance.reports.seller-returns', array_replace($query, $change));
        $export = fn($format, $change=[]) => route('finance.reports.seller-returns.export', array_replace($query, $change, ['format'=>$format]));
        $selected = $filters['seller_ids'];
        $selectedLabel = count($selected)>1 ? $num(count($selected)).' فروشنده' : $filters['seller_name'];
        $kind = $filters['condition'];
        $filtered = $selected || $filters['q'] !== '' || $filters['status'] !== 'all'
            || $filters['invoice_filter'] !== 'all' || $kind !== 'all'
            || [$filters['date_from'], $filters['date_to']] !== $presets['این ماه و ماه قبل'];
        $returnLabel = 'برگشت'.($kind === 'all' ? '' : ' '.$filters['condition_label']);
    @endphp
    <section class="sr" dir="rtl" aria-label="گزارش فروش و برگشت فروشندگان">
        <header class="sr-head">
            <div>
                <a class="sr-back" href="{{ route('finance.reports.index') }}">گزارش‌های مالی</a>
                <h1>فروش و برگشت فروشندگان</h1>
                <div class="sr-period">
                    <span>از <bdi>{{ $fa($filters['date_from']) }}</bdi> تا <bdi>{{ $fa($filters['date_to']) }}</bdi></span>
                    <span>مبالغ به ریال</span>
                </div>
            </div>
            <div class="sr-actions">
                <button class="sr-btn sr-primary" id="sr-more" type="button" aria-controls="sr-filters" aria-expanded="false" hidden>
                    <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M3 6h6m4 0h8M3 18h6m4 0h8M3 12h11m4 0h3"/><circle cx="11" cy="6" r="2"/><circle cx="16" cy="12" r="2"/><circle cx="11" cy="18" r="2"/></svg>
                    فیلترها
                </button>
                <a class="sr-btn" data-export="print" href="{{ $export('print') }}" target="_blank" rel="noopener">
                    <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M6 9V3h12v6M6 17H3V9h18v8h-3M6 14h12v7H6zM17 11h1"/></svg>
                    چاپ
                </a>
                <a class="sr-btn" data-export="xlsx" href="{{ $export('xlsx') }}">
                    <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 3v12m-5-5 5 5 5-5M4 16v5h16v-5"/></svg>
                    اکسل
                </a>
            </div>
        </header>
        @if($errors->any())<p role="alert" class="sr-error">{{ $errors->first() }}</p>@endif
        @if($filtered)
            <div class="sr-applied">
                @if($selected)<span id="sr-applied-sellers">{{ $filters['seller_name'] }}</span>@endif
                @if($filters['status'] !== 'all')<span>{{ $filters['status_label'] }}</span>@endif
                @if($filters['q'] !== '')<span>جست‌وجوی «{{ $filters['q'] }}»</span>@endif
                @if($kind !== 'all')<span>فقط {{ $returnLabel }}</span>@endif
                <a href="{{ route('finance.reports.seller-returns') }}">پاک کردن فیلترها</a>
            </div>
        @endif
        <form class="sr-box sr-filters" method="get" action="{{ route('finance.reports.seller-returns') }}" id="sr-filters">
            <div class="sr-tools">
                <div class="sr-pills" aria-label="بازهٔ تاریخ فاکتور">
                    @foreach($presets as $label=>[$start,$end])
                        <a href="{{ $url(['date_from'=>$start,'date_to'=>$end]) }}" data-from="{{ $start }}" data-to="{{ $end }}"
                           @if($filters['date_from']===$start && $filters['date_to']===$end) aria-current="true" @endif>{{ $label }}</a>
                    @endforeach
                </div>
                <a class="sr-reset" href="{{ route('finance.reports.seller-returns') }}">پاک کردن فیلترها</a>
            </div>
            <div class="sr-fields">
                <div class="sr-seller-field">
                    <span id="sr-seller-label">فروشنده</span>
                    <details id="sr-sellers">
                        <summary aria-labelledby="sr-seller-label sr-selection"><span id="sr-selection">{{ $selectedLabel }}</span></summary>
                        <div class="sr-options">
                            <input type="search" id="sr-find" placeholder="جست‌وجوی فروشنده" aria-label="جست‌وجوی فروشنده" autocomplete="off">
                            <button type="button" class="sr-link" id="sr-clear">همهٔ فروشندگان</button>
                            <div class="sr-options-list">
                                @foreach($sellers as $id=>$name)
                                    <label><input type="checkbox" name="seller_ids[]" value="{{ $id }}" @checked(in_array($id,$selected,true))>{{ $name }}</label>
                                @endforeach
                            </div>
                            <button type="button" class="sr-btn sr-primary" id="sr-done">تأیید انتخاب</button>
                        </div>
                    </details>
                </div>
                @foreach(['date_from'=>'از تاریخ فاکتور', 'date_to'=>'تا تاریخ فاکتور'] as $name=>$caption)
                    @php $dateValue = old($name, $filters[$name]); @endphp
                    <label class="sr-date-field">{{ $caption }}
                        <input class="sr-date" name="{{ $name }}" type="text" data-jdp data-jdp-only-date
                               required autocomplete="off" dir="ltr" maxlength="16" placeholder="سال/ماه/روز"
                               aria-describedby="sr-date-error" value="{{ is_string($dateValue) ? $dateValue : '' }}">
                        <svg viewBox="0 0 24 24" aria-hidden="true"><rect x="3" y="5" width="18" height="16" rx="3"/><path d="M7 3v4m10-4v4M3 10h18m-14 5h3m4 0h3"/></svg>
                    </label>
                @endforeach
                <label>نوع برگشت<select name="condition">
                    @foreach($conditions as $value=>$option)<option value="{{ $value }}" @selected($kind===$value)>{{ $option }}</option>@endforeach
                </select></label>
                @foreach(['status'=>['وضعیت ارسال',$statuses],'invoice_filter'=>['فاکتورها',$invoiceFilters]] as $key=>[$label,$choices])
                    <label>{{ $label }}<select name="{{ $key }}">
                        @foreach($choices as $value=>$option)<option value="{{ $value }}" @selected($filters[$key]===$value)>{{ $option }}</option>@endforeach
                    </select></label>
                @endforeach
                <label class="sr-search">جست‌وجو<input type="search" name="q" value="{{ $filters['q'] }}" placeholder="شماره فاکتور یا نام مشتری" maxlength="120"></label>
                <button class="sr-btn sr-primary" type="submit">نمایش گزارش</button>
            </div>
            <p id="sr-date-error" role="alert" class="sr-error" hidden></p>
        </form>
        @if($filters['invoice_filter']!=='all')
            <p class="sr-notice">مجموع و درصدها فقط بر اساس فاکتورهای «{{ $filters['invoice_filter_label'] }}» محاسبه شده‌اند. <a href="{{ $url(['invoice_filter'=>'all']) }}">مقایسه با همهٔ فاکتورها</a></p>
        @endif
        @if(!$summary['count'])
            <div class="sr-box sr-empty">فاکتوری با این فیلترها پیدا نشد. <a href="{{ route('finance.reports.seller-returns') }}">بازنشانی گزارش</a></div>
        @else
            <div class="sr-dashboard">
                <section class="sr-box sr-comparison" id="sr-compare" aria-label="مقایسهٔ فروشندگان">
                    <div class="sr-tools sr-inset" id="sr-comparison-tools">
                        <h2>مقایسهٔ فروشندگان</h2>
                        <div class="sr-pills" aria-label="نوع برگشت">
                            @foreach($conditions as $key=>$label)
                                @if($key!=='unknown'||$summary['unknown_quantity']||$kind==='unknown')
                                    <a href="{{ $url(['condition'=>$key]) }}" data-condition="{{ $key }}" @if($kind===$key) aria-current="true" @endif>{{ $label }}</a>
                                @endif
                            @endforeach
                        </div>
                        <button id="sr-view" class="sr-btn sr-compact" type="button" aria-controls="sr-chart sr-table-panel" hidden>
                            <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M3 20h18M5 16v-4h3v4zM11 16V4h3v12zM17 16V8h3v8z"/></svg>
                            <span>نمای جدول</span>
                        </button>
                    </div>
                    <noscript><style>.sr #sr-table-panel[hidden] { display:block!important; }</style></noscript>
                    <div class="sr-scroll" id="sr-table-panel" hidden>
                        <table class="sr-table sr-sellers" aria-label="مقایسهٔ فروش و برگشت به ریال">
                            <thead><tr><th>فروشنده</th><th aria-sort="descending">فروش</th><th>مبلغ {{ $returnLabel }}</th><th>درصد برگشت</th><th aria-label="جزئیات"></th></tr></thead>
                            <tbody>
                            @foreach($report['sellers'] as $s)
                                <tr>
                                    <td><strong>{{ $s['seller'] }}</strong></td>
                                    <td data-label="فروش"><bdi>{{ $num($s['sales']) }}</bdi></td>
                                    <td data-label="مبلغ {{ $returnLabel }}"><bdi>{{ $num($s['return_amount']) }}</bdi></td>
                                    <td data-label="درصد برگشت"><bdi>{{ $rate($s['rate']) }}</bdi></td>
                                    <td>
                                        <a class="sr-inspect" data-seller="{{ $s['seller_id'] }}" aria-label="جزئیات {{ $s['seller'] }}"
                                           href="{{ $url(['seller_ids'=>[$s['seller_id']]]) }}#sr-invoices">
                                            جزئیات <svg viewBox="0 0 16 16" aria-hidden="true"><path d="m10 3-5 5 5 5"/></svg>
                                        </a>
                                    </td>
                                </tr>
                            @endforeach
                            </tbody>
                        </table>
                    </div>
                    @include('finance.seller-returns.chart')
                </section>
                <section class="sr-box sr-highlights" id="sr-highlights" aria-label="خلاصه فروش و برگشت">
                    @php
                        $returnedUrl = $summary['returned_count'] ? $url(['invoice_filter'=>'returned']).'#sr-invoices' : null;
                        $totals = [
                            ['جمع فروش', $num($summary['sales']), 'ریال', $num($summary['count']).' فاکتور', '#sr-invoices'],
                            ['مبلغ '.$returnLabel, $num($summary['return_amount']), 'ریال', $num($summary['returned_count']).' فاکتور با برگشت', $returnedUrl],
                            ['درصد '.$returnLabel.' از فروش', $rate($summary['rate']), null, $returnedUrl ? 'مشاهدهٔ فاکتورهای دارای برگشت' : 'بدون برگشت', $returnedUrl],
                        ];
                    @endphp
                    @foreach($totals as [$title, $value, $unit, $hint, $href])
                        <a class="sr-stat" @if($href) href="{{ $href }}" @else aria-disabled="true" @endif>
                            <span>{{ $title }}</span>
                            <strong><bdi>{{ $value }}</bdi>@if($unit) <span class="sr-currency">{{ $unit }}</span>@endif</strong>
                            <small>{{ $hint }}</small>
                            @if($href)<svg viewBox="0 0 16 16" aria-hidden="true"><path d="m10 3-5 5 5 5"/></svg>@endif
                        </a>
                    @endforeach
                    <button class="sr-link" id="sr-overview" type="button" aria-controls="sr-detail" hidden>
                        <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M10 3a9 9 0 1 0 11 11H10ZM14 3v7h7a9 9 0 0 0-7-7Z"/></svg>
                        جزئیات کل فروش
                    </button>
                </section>
            </div>
            <div class="sr-box sr-folds" id="sr-folds">
                @if(count($report['months'])>1)
                    <details class="sr-months">
                        <summary>مقایسهٔ ماهانه <small>{{ $num(count($report['months'])) }} ماه دارای فاکتور</small></summary>
                        <div class="sr-scroll">
                            <table class="sr-table">
                                <thead><tr><th>ماه فاکتور</th><th>مبلغ فاکتورها</th><th>مبلغ برگشت</th><th>درصد ریالی</th><th>تعداد فروش</th><th>تعداد برگشت</th><th>درصد تعدادی</th></tr></thead>
                                <tbody>
                                @foreach($report['months'] as $m)
                                    <tr><td><bdi>{{ $fa($m['month']) }}</bdi><small>{{ $num($m['count']) }} فاکتور</small></td>
                                        @foreach(['sales'=>'مبلغ فاکتورها','return_amount'=>'مبلغ برگشت','rate'=>'درصد ریالی','quantity'=>'تعداد فروش','return_quantity'=>'تعداد برگشت','quantity_rate'=>'درصد تعدادی'] as $key=>$label)
                                            <td data-label="{{ $label }}">{{ str_ends_with($key,'rate')?$rate($m[$key]):$num($m[$key]) }}</td>
                                        @endforeach
                                    </tr>
                                @endforeach
                                </tbody>
                            </table>
                        </div>
                    </details>
                @endif
                @include('finance.seller-returns.invoices')
            </div>
            <details class="sr-method"><summary>روش محاسبه</summary>
                <p>این گزارش فروشندگان فعال واحد فروش را بر اساس اطلاعات بخش کاربران نشان می‌دهد. مبلغ فروش، جمع فاکتورهای لغونشده پس از تخفیف است. برگشت قطعی به تاریخ و فروشندهٔ فاکتور اصلی برمی‌گردد، حتی اگر در ماه بعد ثبت شده باشد. فاکتورهای جدید فرصت کمتری برای برگشت داشته‌اند.</p>
                <p>مبنای تفکیک سالم و معیوب، وضعیت هر قلم است. برگشت‌های صرفاً مالی، لغوشده، در انتظار انبار و بدون ارتباط معتبر با فاکتور داخلی در جمع نیستند. در اسناد چندفاکتوری فقط سهم همان فاکتور منظور می‌شود.</p>
                <p>درصد ریالی، نسبت مبلغ برگشت انتخابی به مبلغ فاکتورهاست. درصد تعدادی از تعداد واحد برگشتی و فروخته‌شده به دست می‌آید. اگر مخرج صفر باشد، درصد با خط تیره نمایش داده می‌شود. انتخاب «دارای برگشت» یا «بدون برگشت» خود فاکتورهای مبنای مقایسه را هم محدود می‌کند.</p>
            </details>
        @endif
    </section>
    @push('scripts')
        <script defer src="{{ asset('js/seller-returns.js') }}?v={{ filemtime(public_path('js/seller-returns.js')) }}"></script>
        <script defer src="{{ asset('js/seller-comparison.js') }}?v={{ filemtime(public_path('js/seller-comparison.js')) }}"></script>
    @endpush
</x-app-layout>
