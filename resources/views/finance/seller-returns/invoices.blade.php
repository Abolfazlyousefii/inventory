<details class="sr-invoices" id="sr-invoices" @if($page > 1) open @endif>
    <summary>ریز فاکتورها <small>{{ $num($summary['count']) }} فاکتور</small></summary>
    <div class="sr-tools sr-inset">
        <div>
            <h2>{{ $selectedLabel }}</h2>
            <small>
                @if($pages > 1)ردیف {{ $num(($page-1)*$size+1) }} تا {{ $num(($page-1)*$size+count($rows)) }} از {{ $num($summary['count']) }} فاکتور · @endif
                {{ $filters['condition_label'] }} · مبالغ به ریال
            </small>
        </div>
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
    @php $netLabel = $kind === 'all' ? 'پس از برگشت' : 'پس از '.$returnLabel; @endphp
    <table class="sr-ledger" aria-label="ریز فاکتورها به ریال">
        <thead>
            <tr>
                <th scope="col">ردیف</th>
                <th scope="col">شماره فاکتور</th>
                <th scope="col">مشتری و فروشنده</th>
                <th scope="col">وضعیت</th>
                <th scope="col">مبلغ فاکتور <small>(ریال)</small></th>
                <th scope="col">تعداد برگشتی</th>
                <th scope="col">مبلغ برگشت <small>(ریال)</small></th>
                <th scope="col">{{ $netLabel }} <small>(ریال)</small></th>
                <th scope="col">فاکتور</th>
            </tr>
        </thead>
        @foreach($rows as $invoice)
        <tbody class="sr-invoice">
            <tr class="sr-main">
                <td class="sr-seq">{{ $num(($page-1)*$size+$loop->iteration) }}</td>
                <th scope="row" class="sr-reference">
                    <bdi dir="ltr">{{ $fa($invoice['number']) }}</bdi>
                    <small><bdi dir="ltr">{{ $fa($invoice['date']) }}</bdi></small>
                </th>
                <td class="sr-identity">
                    <strong>{{ $invoice['customer'] }}</strong>
                    <small>{{ $invoice['seller'] }}</small>
                </td>
                <td class="sr-shipment"><span>{{ $invoice['status'] }}</span></td>
                <td class="sr-money" data-label="مبلغ فاکتور (ریال)"><bdi dir="ltr">{{ $num($invoice['sales']) }}</bdi></td>
                <td class="sr-quantity" data-label="تعداد برگشتی">
                    <span>{{ $num($invoice['return_quantity']) }} از {{ $num($invoice['quantity']) }} عدد</span>
                    @if($invoice['returns'])
                        <button type="button" class="sr-expand" aria-expanded="false" aria-controls="sr-lines-{{ $invoice['id'] }}"
                                aria-label="اقلام برگشتی فاکتور {{ $fa($invoice['number']) }}" hidden>
                            ریز اقلام ({{ $num(count($invoice['returns'])) }})
                            <svg viewBox="0 0 16 16" aria-hidden="true"><path d="m3 6 5 5 5-5"/></svg>
                        </button>
                    @endif
                </td>
                <td class="sr-money sr-returned" data-label="مبلغ برگشت (ریال)">
                    <bdi dir="ltr" @class(['sr-refund'=>$invoice['return_amount']])>{{ $num($invoice['return_amount']) }}</bdi>
                    @if($invoice['returns'])<small>{{ $rate($invoice['rate']) }}</small>@endif
                </td>
                <td class="sr-money sr-net" data-label="{{ $netLabel }} (ریال)"><bdi dir="ltr">{{ $num($invoice['net']) }}</bdi></td>
                <td class="sr-open">
                    @if($invoice['url'])
                        <a class="sr-btn sr-compact" href="{{ $invoice['url'] }}" target="_blank" rel="noopener" aria-label="مشاهدهٔ فاکتور {{ $fa($invoice['number']) }}">
                            <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M2 12s4-7 10-7 10 7 10 7-4 7-10 7S2 12 2 12Z"/><circle cx="12" cy="12" r="3"/></svg>
                            مشاهده
                        </a>
                    @endif
                </td>
            </tr>
            @if($invoice['returns'])
            <tr class="sr-lines" id="sr-lines-{{ $invoice['id'] }}">
                <td colspan="9">
                    <strong>اقلام برگشتی فاکتور <bdi dir="ltr">{{ $fa($invoice['number']) }}</bdi></strong>
                    <div class="sr-scroll">
                        <table class="sr-table">
                            <thead><tr><th>کالا و تنوع</th><th>وضعیت</th><th>تعداد در ردیف فروش</th><th>تعداد برگشت</th><th>مبلغ برگشت (ریال)</th><th>تاریخ برگشت</th><th>سند برگشت</th></tr></thead>
                            <tbody>
                            @foreach($invoice['returns'] as $line)
                                <tr>
                                    <td>{{ $line['product'] }}<small>{{ $line['variant'] }}</small></td>
                                    <td data-label="وضعیت"><span class="sr-kind sr-kind-{{ $line['condition'] }}">{{ $conditions[$line['condition']] }}</span></td>
                                    <td data-label="تعداد در ردیف فروش">{{ $num($line['sold_quantity']) }}</td>
                                    <td data-label="تعداد برگشت">{{ $num($line['quantity']) }}</td>
                                    <td data-label="مبلغ برگشت (ریال)">{{ $num($line['amount']) }}</td>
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
                </td>
            </tr>
            @endif
        </tbody>
        @endforeach
    </table>
    @if($pages>1)
        <nav class="sr-paging" aria-label="صفحات فاکتور">
            @if($page>1)<a class="sr-btn sr-compact" href="{{ $url(['page'=>$page-1]) }}#sr-invoices">قبلی</a>@endif
            <span>صفحه {{ $num($page) }} از {{ $num($pages) }}</span>
            @if($page<$pages)<a class="sr-btn sr-compact" href="{{ $url(['page'=>$page+1]) }}#sr-invoices">بعدی</a>@endif
        </nav>
    @endif
</details>
