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
        $export = fn($format) => route('finance.reports.seller-returns.export', $query+['format'=>$format]);
        $selected = $filters['seller_ids'];
        $selectedLabel = count($selected)>1 ? $num(count($selected)).' فروشنده' : $filters['seller_name'];
        $kind = $filters['condition'];
    @endphp
    <section class="sr" dir="rtl" aria-label="گزارش فروش و برگشت فروشندگان">
        <header class="sr-head">
            <div>
                <a class="sr-back" href="{{ route('finance.reports.index') }}">گزارش‌های مالی</a>
                <h1>فروش و برگشت به تفکیک فروشنده</h1>
            </div>
            <div class="sr-actions">
                <a class="sr-btn" href="{{ $export('print') }}" target="_blank" rel="noopener">
                    <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M6 9V3h12v6M6 17H3V9h18v8h-3M6 14h12v7H6zM17 11h1"/></svg>
                    چاپ گزارش
                </a>
                <a class="sr-btn sr-solid" href="{{ $export('xlsx') }}">
                    <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 3v12m-5-5 5 5 5-5M4 16v5h16v-5"/></svg>
                    خروجی اکسل
                </a>
            </div>
        </header>
        @if($errors->any())<p role="alert" class="sr-error">{{ $errors->first() }}</p>@endif
        <form class="sr-box sr-filters" method="get" action="{{ route('finance.reports.seller-returns') }}" id="sr-filters">
            <div class="sr-tools">
                <div class="sr-pills" aria-label="بازهٔ تاریخ فاکتور">
                    @foreach($presets as $label=>[$start,$end])
                        <a href="{{ $url(['date_from'=>$start,'date_to'=>$end]) }}" data-from="{{ $start }}" data-to="{{ $end }}"
                           @if($filters['date_from']===$start && $filters['date_to']===$end) aria-current="true" @endif>{{ $label }}</a>
                    @endforeach
                </div>
                <div class="sr-actions">
                    <button class="sr-link" id="sr-more" type="button" aria-controls="sr-extra-filters" aria-expanded="true" hidden>
                        <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M3 6h6m4 0h8M3 18h6m4 0h8M3 12h11m4 0h3"/><circle cx="11" cy="6" r="2"/><circle cx="16" cy="12" r="2"/><circle cx="11" cy="18" r="2"/></svg>
                        فیلترهای بیشتر
                    </button>
                    <a class="sr-reset" href="{{ route('finance.reports.seller-returns') }}">پاک کردن فیلترها</a>
                </div>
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
                <label>از تاریخ فاکتور<input class="sr-date" name="date_from" required autocomplete="off" dir="ltr" value="{{ $fa($filters['date_from']) }}"></label>
                <label>تا تاریخ فاکتور<input class="sr-date" name="date_to" required autocomplete="off" dir="ltr" value="{{ $fa($filters['date_to']) }}"></label>
                <label>نوع برگشت<select name="condition">
                    @foreach($conditions as $value=>$option)<option value="{{ $value }}" @selected($kind===$value)>{{ $option }}</option>@endforeach
                </select></label>
                <button class="sr-btn sr-primary" type="submit">نمایش گزارش</button>
            </div>
            <div class="sr-fields" id="sr-extra-filters">
                @foreach(['status'=>['وضعیت ارسال',$statuses],'invoice_filter'=>['فاکتورها',$invoiceFilters]] as $key=>[$label,$choices])
                    <label>{{ $label }}<select name="{{ $key }}">
                        @foreach($choices as $value=>$option)<option value="{{ $value }}" @selected($filters[$key]===$value)>{{ $option }}</option>@endforeach
                    </select></label>
                @endforeach
                <label class="sr-search">جست‌وجو<input type="search" name="q" value="{{ $filters['q'] }}" placeholder="شماره فاکتور یا نام مشتری" maxlength="120"></label>
            </div>
        </form>
        <div class="sr-context">
            <span>تاریخ فاکتور از <bdi>{{ $fa($filters['date_from']) }}</bdi> تا <bdi>{{ $fa($filters['date_to']) }}</bdi> · {{ $filters['condition_label'] }} · مبالغ به ریال</span>
            <details class="sr-method"><summary>روش محاسبه</summary>
                <p>مبلغ فروش، جمع فاکتورهای لغونشده پس از تخفیف است. برگشت قطعی به تاریخ و فروشندهٔ فاکتور اصلی برمی‌گردد، حتی اگر در ماه بعد ثبت شده باشد. فاکتورهای جدید فرصت کمتری برای برگشت داشته‌اند.</p>
                <p>مبنای تفکیک سالم و معیوب، وضعیت هر قلم است. برگشت‌های صرفاً مالی، لغوشده، در انتظار انبار و بدون ارتباط معتبر با فاکتور داخلی در جمع نیستند. در اسناد چندفاکتوری فقط سهم همان فاکتور منظور می‌شود.</p>
                <p>درصد ریالی، نسبت مبلغ برگشت انتخابی به مبلغ فاکتورهاست. درصد تعدادی از تعداد واحد برگشتی و فروخته‌شده به دست می‌آید. اگر مخرج صفر باشد، درصد با خط تیره نمایش داده می‌شود. انتخاب «دارای برگشت» یا «بدون برگشت» خود فاکتورهای مبنای مقایسه را هم محدود می‌کند.</p>
            </details>
        </div>
        @if($filters['invoice_filter']!=='all')
            <p class="sr-notice">مجموع و درصدها فقط بر اساس فاکتورهای «{{ $filters['invoice_filter_label'] }}» محاسبه شده‌اند. <a href="{{ $url(['invoice_filter'=>'all']) }}">مقایسه با همهٔ فاکتورها</a></p>
        @endif
        @if(!$summary['count'])
            <div class="sr-box sr-empty">فاکتوری با این فیلترها پیدا نشد. <a href="{{ route('finance.reports.seller-returns') }}">بازنشانی گزارش</a></div>
        @else
            <section class="sr-box sr-highlights" aria-label="خلاصه فروش و برگشت">
                <div><span>مبلغ فاکتورها</span><strong>{{ $num($summary['sales']) }}</strong><small>{{ $num($summary['count']) }} فاکتور · {{ $num($summary['shipped_count']) }} ارسال‌شده</small></div>
                <div class="sr-refund"><span>مبلغ برگشت{{ $kind!=='all'?' '.$filters['condition_label']:'' }}</span><strong>{{ $num($summary['return_amount']) }}</strong><small>{{ $rate($summary['rate']) }} از فروش · {{ $num($summary['returned_count']) }} فاکتور</small></div>
                <div><span>تعداد واحد برگشتی</span><strong>{{ $num($summary['return_quantity']) }} <small>از {{ $num($summary['quantity']) }} عدد</small></strong><small>{{ $rate($summary['quantity_rate']) }} از تعداد فروش</small></div>
                <div><span>مانده پس از کسر برگشت{{ $kind!=='all'?' انتخابی':'' }}</span><strong>{{ $num($summary['net']) }}</strong><small>مبلغ ارسال‌شده {{ $num($summary['shipped']) }}</small></div>
            </section>
            @include('finance.seller-returns.chart')
            <section class="sr-box sr-comparison" aria-label="جدول مقایسهٔ فروشندگان">
                <div class="sr-tools sr-inset">
                    <h2>عملکرد فروشندگان <small>{{ $num(count($report['sellers'])) }} نفر</small></h2>
                    <div class="sr-pills">
                        @foreach($conditions as $key=>$label)
                            @if($key!=='unknown'||$summary['unknown_quantity']||$kind==='unknown')
                                <a href="{{ $url(['condition'=>$key]) }}" @if($kind===$key) aria-current="true" @endif>{{ $label }}</a>
                            @endif
                        @endforeach
                    </div>
                </div>
                <div class="sr-scroll">
                    <table class="sr-table sr-sellers">
                        <thead><tr><th>فروشنده</th><th>مبلغ فاکتورها</th><th>تعداد فروش</th><th>تعداد برگشت</th><th>مبلغ برگشت</th><th>درصد ریالی</th><th>پس از برگشت</th><th>بررسی</th></tr></thead>
                        <tbody>
                        @foreach($report['sellers'] as $s)
                            <tr>
                                <td><strong>{{ $s['seller'] }}</strong><small>{{ $num($s['count']) }} فاکتور · {{ $num($s['returned_count']) }} با برگشت</small></td>
                                <td data-label="مبلغ فاکتورها">{{ $num($s['sales']) }}</td>
                                <td data-label="تعداد فروش">{{ $num($s['quantity']) }}</td>
                                <td data-label="تعداد برگشت">{{ $num($s['return_quantity']) }}<small>{{ $rate($s['quantity_rate']) }} از تعداد</small></td>
                                <td class="sr-refund" data-label="مبلغ برگشت"><b>{{ $num($s['return_amount']) }}</b></td>
                                <td data-label="درصد ریالی"><bdi>{{ $rate($s['rate']) }}</bdi>
                                    @if($s['rate']!==null)<meter value="{{ min(100,$s['rate']) }}" max="100" aria-label="درصد ریالی برگشت {{ $s['seller'] }}"></meter>@endif
                                </td>
                                <td data-label="پس از برگشت">{{ $num($s['net']) }}</td>
                                <td><a class="sr-btn sr-compact" href="{{ $url(['seller_ids'=>[$s['seller_id']]]) }}#sr-invoices">ریز فاکتورها</a></td>
                            </tr>
                        @endforeach
                        </tbody>
                    </table>
                </div>
                <div class="sr-breakdown">
                    @foreach(['healthy','damaged','unknown'] as $key)
                        @if(($kind==='all'||$kind===$key)&&($key!=='unknown'||$summary['unknown_quantity']))
                            <span>{{ $conditions[$key] }} · {{ $num($summary[$key.'_quantity']) }} عدد <b>{{ $num($summary[$key.'_amount']) }} ریال</b></span>
                        @endif
                    @endforeach
                </div>
            </section>
            @if(count($report['months'])>1)
                <details class="sr-box sr-months">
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
        @endif
    </section>
    @push('scripts')
        <script defer src="{{ asset('js/seller-returns.js') }}?v={{ filemtime(public_path('js/seller-returns.js')) }}"></script>
        <script defer src="{{ asset('js/seller-comparison.js') }}?v={{ filemtime(public_path('js/seller-comparison.js')) }}"></script>
    @endpush
</x-app-layout>
