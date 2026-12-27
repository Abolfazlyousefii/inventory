@php
    $company = $printData['company'];
    $buyer = $printData['customer'];
    $lines = \App\Services\SalesPrintRows::group($printData['items']);
@endphp
<header class="sw-heading" aria-label="مشخصات سند">
    <table class="sw-heading-row"><tbody>
        <tr>
            <td class="sw-mark">
                @if(filled($printData['logo']))
                    <img src="{{ $printData['logo'] }}" alt="{{ $fa($company['name']) }}">
                @endif
            </td>
            <td class="sw-brand">
                <strong>{{ $fa($company['name']) }}</strong>
                @if(filled($company['phone']))
                    <div>تلفن <bdi dir="ltr">{{ $fa($company['phone']) }}</bdi></div>
                @endif
            </td>
            <td class="sw-title">
                <h1>{{ $fa($printData['title']) }}</h1>
                @if($isCancelled || ($workflow['proposal'] ?? false))
                    <span>{{ $fa($printData['status']) }}</span>
                @elseif(isset($workflow['approved']) && !$workflow['approved'])
                    <span>در انتظار تأیید مدیر فروش</span>
                @endif
            </td>
            <td class="sw-doc">
                <div><span>شماره سند</span> <strong dir="ltr">{{ $fa($printData['number']) }}</strong></div>
                <div><span>تاریخ سند</span> <bdi dir="ltr">{{ $fa($fmtDate($printData['registeredAt'], 'Y/m/d')) }}</bdi></div>
            </td>
        </tr>
    </tbody></table>
    <table class="sw-party" aria-label="خریدار و اطلاعات فروش"><tbody>
        <tr>
            <td class="sw-buyer">
                <span class="sw-caption">خریدار</span> <strong>{{ $fa($dash($buyer['name'])) }}</strong>
                @if(filled($buyer['code']))<span class="sw-code"> (کد {{ $fa($buyer['code']) }})</span>@endif
            </td>
            @if(filled($buyer['mobile']))
                <td><span class="sw-caption">شماره تماس</span> <bdi dir="ltr">{{ $fa($buyer['mobile']) }}</bdi></td>
            @endif
            @if(filled($printData['seller']))
                <td><span class="sw-caption">فروشنده</span> {{ $fa($printData['seller']) }}</td>
            @endif
            @if(filled($printData['shipping']['method']))
                <td><span class="sw-caption">روش ارسال</span> {{ $fa($printData['shipping']['method']) }}</td>
            @endif
        </tr>
    </tbody></table>
    @if(filled($buyer['address']) || filled($printData['customerNumber']))
        <div class="sw-address">
            @if(filled($buyer['address']))
                <span class="sw-caption">نشانی خریدار</span> {{ $fa($buyer['address']) }}
            @endif
            @if(filled($printData['customerNumber']))
                <span class="sw-caption">شماره فاکتور مشتری</span> <bdi>{{ $fa($printData['customerNumber']) }}</bdi>
            @endif
        </div>
    @endif
</header>

<table class="sw-lines" aria-label="اقلام فروش">
    <thead>
        @if($isCancelled)
            <tr class="print-cancelled"><th colspan="{{ $isWarehouseMode ? 3 : 5 }}">{{ $fa($printData['status']) }} · این سند فقط برای بایگانی است. برای پرداخت یا تحویل کالا اعتبار ندارد.</th></tr>
        @endif
        <tr>
            <th class="sw-index" scope="col">ردیف</th>
            <th scope="col">نام کالا و مشخصات</th>
            <th class="sw-qty" scope="col">تعداد</th>
            @unless($isWarehouseMode)
            <th class="sw-unit" scope="col">فی (ریال)</th>
            <th class="sw-amount" scope="col">مبلغ کل ردیف (ریال)</th>
            @endunless
        </tr>
    </thead>
    <tbody>
        @forelse($lines as $item)
            @php
                $index = $loop->iteration;
                // Keep one priced row. Long lists of models may flow to the next page.
                $chunks = array_chunk($item['variants'], 12) ?: [[]];
            @endphp
            @foreach($chunks as $variants)
                <tr class="{{ $loop->first ? 'sw-item' : 'sw-continuation' }}">
                    <td class="sw-index">{{ $num($index) }}</td>
                    <td @unless($loop->first) colspan="{{ $isWarehouseMode ? 2 : 4 }}" @endunless>
                        @if($loop->first)
                            <strong>{{ $fa($item['productName']) }}</strong>
                        @else
                            <small>ادامهٔ تنوع‌ها</small>
                        @endif
                        @if($variants)
                            <span class="sw-variants">
                                @foreach($variants as $variant)
                                    <span class="sw-model">{{ $fa($variant['label']) }}@if(count($item['variants']) > 1)&nbsp;×&nbsp;<b>{{ $num($variant['quantity']) }}</b>@endif</span>
                                @endforeach
                            </span>
                        @endif
                        @if($loop->first)
                            @foreach($item['bundle_contents'] as $part)
                                <small class="bundle-detail">{{ $fa($part['name']) }}@if($part['variant'] && $part['variant'] !== $part['name']) — {{ $fa($part['variant']) }}@endif × {{ $num($part['quantity']) }} در هر بسته</small>
                            @endforeach
                        @endif
                    </td>
                    @if($loop->first)
                        <td class="sw-qty">{{ $num($item['quantity']) }}</td>
                        @unless($isWarehouseMode)
                            <td class="sw-unit">
                                @if(isset($item['priceParts']))
                                    @foreach($item['priceParts'] as $price => $quantity)
                                        <div class="sw-price-part" dir="ltr">{{ $num($quantity) }} × {{ $num($price) }}</div>
                                    @endforeach
                                @else
                                    {{ $num($item['unitPrice']) }}
                                @endif
                            </td>
                            <td class="sw-amount">{{ $num($item['lineTotal']) }}</td>
                        @endunless
                    @endif
                </tr>
            @endforeach
        @empty
            <tr><td colspan="{{ $isWarehouseMode ? 3 : 5 }}">کالایی ثبت نشده است.</td></tr>
        @endforelse
        <tr class="sw-count">
            <td colspan="2">جمع تعداد کالاها</td>
            <td class="sw-qty">{{ $num($totalQuantity) }}</td>
            @unless($isWarehouseMode)<td colspan="2"></td>@endunless
        </tr>
    </tbody>
</table>
