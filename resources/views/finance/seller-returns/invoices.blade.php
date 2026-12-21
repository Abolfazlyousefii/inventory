<details class="sr-invoices" id="sr-invoices" @if($page > 1) open @endif>
    <summary>ریز فاکتورها <small>{{ $num($summary['count']) }} فاکتور</small></summary>
    <div class="sr-tools sr-inset">
        <h2>{{ $selectedLabel }} <small>{{ $filters['condition_label'] }} · {{ $filters['invoice_filter_label'] }} · مبالغ به ریال</small></h2>
        <div class="sr-actions">
            @if($filters['invoice_filter'] !== 'all')<a href="{{ $url(['invoice_filter'=>'all']) }}#sr-invoices">همهٔ فاکتورها</a>@endif
            @if($selected)<a href="{{ $url(['seller_ids'=>[]]) }}#sr-chart">مقایسهٔ همهٔ فروشندگان</a>@endif
            <label>ترتیب
                <select form="sr-filters" name="sort" id="sr-sort">
                    @foreach($sortOptions as $key=>$name)<option value="{{ $key }}" @selected($filters['sort']===$key)>{{ $name }}</option>@endforeach
                </select>
            </label>
        </div>
    </div>
    @foreach($rows as $invoice)
        <article class="sr-invoice">
            <div class="sr-main">
                <div class="sr-identity">
                    <strong>{{ $invoice['customer'] }}</strong>
                    <small>فاکتور <bdi>{{ $fa($invoice['number']) }}</bdi> · <bdi>{{ $fa($invoice['date']) }}</bdi></small>
                </div>
                <div>{{ $invoice['seller'] }}<small>{{ $invoice['status'] }}</small></div>
                <div><small>مبلغ فاکتور</small><bdi>{{ $num($invoice['sales']) }}</bdi></div>
                <div><small>تعداد برگشت از فروش</small>{{ $num($invoice['return_quantity']) }} از {{ $num($invoice['quantity']) }} عدد</div>
                <div><small>مبلغ برگشت · {{ $rate($invoice['rate']) }}</small><bdi @class(['sr-refund'=>$invoice['return_amount']])>{{ $num($invoice['return_amount']) }}</bdi></div>
                @if($invoice['url'])
                    <a class="sr-btn sr-compact" href="{{ $invoice['url'] }}" target="_blank" rel="noopener" aria-label="مشاهدهٔ فاکتور {{ $fa($invoice['number']) }}">مشاهده فاکتور</a>
                @endif
            </div>
            @if($invoice['returns'])
                <details class="sr-lines">
                    <summary>اقلام برگشتی <small>{{ $num(count($invoice['returns'])) }} ردیف · پس از کسر برگشت انتخابی {{ $num($invoice['net']) }} ریال</small></summary>
                    <div class="sr-scroll">
                        <table class="sr-table">
                            <thead><tr><th>کالا و تنوع</th><th>وضعیت</th><th>تعداد در ردیف فروش</th><th>تعداد برگشت</th><th>مبلغ برگشت</th><th>تاریخ برگشت</th><th>سند برگشت</th></tr></thead>
                            <tbody>
                            @foreach($invoice['returns'] as $line)
                                <tr>
                                    <td>{{ $line['product'] }}<small>{{ $line['variant'] }}</small></td>
                                    <td data-label="وضعیت"><span class="sr-kind sr-kind-{{ $line['condition'] }}">{{ $conditions[$line['condition']] }}</span></td>
                                    <td data-label="تعداد در ردیف فروش">{{ $num($line['sold_quantity']) }}</td>
                                    <td data-label="تعداد برگشت">{{ $num($line['quantity']) }}</td>
                                    <td data-label="مبلغ برگشت">{{ $num($line['amount']) }}</td>
                                    <td data-label="تاریخ برگشت"><bdi>{{ $fa($line['date']) }}</bdi></td>
                                    <td data-label="سند برگشت">
                                        @if($openReturn[$line['source']])
                                            <a target="_blank" rel="noopener" href="{{ route($line['source']==='document'?'vouchers.return-from-sale.show':'account-statements.documents.returns.show', $line['document_id']) }}">مشاهده سند <bdi>{{ $fa($line['number']) }}</bdi></a>
                                        @else
                                            <bdi>{{ $fa($line['number']) }}</bdi>
                                        @endif
                                    </td>
                                </tr>
                            @endforeach
                            </tbody>
                        </table>
                    </div>
                </details>
            @endif
        </article>
    @endforeach
    @if($pages>1)
        <nav class="sr-paging" aria-label="صفحات فاکتور">
            @if($page>1)<a class="sr-btn sr-compact" href="{{ $url(['page'=>$page-1]) }}#sr-invoices">قبلی</a>@endif
            <span>صفحه {{ $num($page) }} از {{ $num($pages) }}</span>
            @if($page<$pages)<a class="sr-btn sr-compact" href="{{ $url(['page'=>$page+1]) }}#sr-invoices">بعدی</a>@endif
        </nav>
    @endif
</details>
