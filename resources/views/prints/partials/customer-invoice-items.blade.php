@php($showNetUnitPrice = !$isWarehouseMode && ($printData['documentType'] ?? null) === 'invoice')
<table class="items-table customer-items">
    <caption>
        {{ $isWarehouseMode && !$isCancelled ? ($isWarehouseInvoice ? 'نسخه انبار — کنترل جمع‌آوری · مبالغ به ریال' : 'نسخه انبار — کنترل جمع‌آوری') : 'تمام مبالغ به ریال' }}
        @if($showProductPrices && !$isWorkflow)<span class="print-pricing-formula">{{ $showNetUnitPrice ? 'قیمت تمام‌شده واحد = قیمت واحد − تخفیف واحد' : 'مبلغ نهایی ردیف = تعداد × قیمت واحد − تخفیف کل' }}</span>@endif
    </caption>
    @php($showCheck = $isWarehouseMode && !$isCancelled)
    @php($columnCount = ($showProductPrices ? ($isWorkflow ? 5 : 7) : 3) + (int) $isWarehouseMode + (int) $showCheck)
    @php($variantRowNumber = 0)
    <thead>
        <tr>
            <th class="col-index">ردیف</th>
            <th class="col-desc">مدل / رنگ</th>
            @if($isWarehouseMode)<th class="col-code">کد انبار</th>@endif
            <th class="col-qty">تعداد</th>
            @if($showProductPrices)
                <th class="col-price">قیمت واحد</th>
                @unless($isWorkflow)
                <th class="col-discount-unit">تخفیف واحد</th>
                <th class="col-discount-total">{{ $showNetUnitPrice ? 'قیمت تمام‌شده واحد' : 'تخفیف کل' }}</th>
                @endunless
                <th class="col-total">{{ $isWorkflow ? 'مبلغ کل' : 'مبلغ نهایی' }}</th>
            @endif
            @if($showCheck)<th class="col-check">کنترل انبار</th>@endif
        </tr>
        @if($isCancelled)
            <tr class="print-cancelled"><th colspan="{{ $columnCount }}">فاکتور {{ $fa($printData['number']) }} لغوشده و فقط برای بایگانی است. برای پرداخت یا تحویل کالا اعتبار ندارد.</th></tr>
        @endif
    </thead>
    @forelse($printData['customerGroups'] as $group)
        <tbody class="customer-product-group">
            <tr class="product-heading">
                <td colspan="{{ $columnCount }}">
                    <div class="product-heading-content">
                        <strong>{{ $fa($group['name']) }}</strong>
                        <span class="product-summary">جمع تعداد: {{ $num($group['quantity']) }}</span>
                    </div>
                </td>
            </tr>
            @foreach($group['items'] as $item)
                @php($variantRowNumber++)
                <tr class="variant-row">
                    <td class="col-index"><span class="model-row-number">{{ $num($variantRowNumber) }}</span></td>
                    <td class="col-desc">
                        <span class="variant-name">{{ $fa($item['variantDescription']) }}</span>
                        @if($item['sourceWarehouseId'])
                            <strong class="showroom-source">شوروم</strong>
                        @endif
                        @foreach($item['bundle_contents'] as $part)
                            <small class="bundle-detail">{{ $fa($part['name']) }}@if($part['variant'] && $part['variant'] !== $part['name']) — {{ $fa($part['variant']) }}@endif × {{ $num($part['quantity']) }} در هر بسته</small>
                        @endforeach
                    </td>
                    @if($isWarehouseMode)
                        <td class="col-code">{{ $item['inventoryCode'] !== '—' ? $fa($item['inventoryCode']) : '—' }}</td>
                    @endif
                    <td class="col-qty">{{ $num($item['quantity']) }}</td>
                    @if($showProductPrices)
                        <td class="col-price">{{ $num($item['unitPrice']) }}</td>
                        @unless($isWorkflow)
                        <td class="col-discount-unit">
                            @if($item['lineDiscount'] > 0)
                                @if($item['unitDiscountApproximate'])
                                    <span class="approximate-discount" title="تخفیف واحد تقریبی است؛ مبلغ نهایی ردیف دقیق است" aria-label="تخفیف واحد تقریبی">≈{{ $num($item['unitDiscount']) }}</span>
                                @else
                                    {{ $num($item['unitDiscount']) }}
                                @endif
                            @else
                                —
                            @endif
                        </td>
                        <td class="col-discount-total">@if($showNetUnitPrice)@if($item['unitDiscountApproximate'])≈@endif{{ $num($item['unitPrice'] - $item['unitDiscount']) }}@elseif($item['lineDiscount'] > 0){{ $num($item['lineDiscount']) }}@else — @endif</td>
                        @endunless
                        <td class="col-total">{{ $num($item['lineTotal']) }}</td>
                    @endif
                    @if($showCheck)
                        <td class="col-check"><span class="collection-checkbox" aria-label="کنترل جمع‌آوری"></span></td>
                    @endif
                </tr>
            @endforeach
        </tbody>
    @empty
        <tbody><tr><td colspan="{{ $columnCount }}">آیتمی ثبت نشده است.</td></tr></tbody>
    @endforelse
    <tfoot>
        <tr>
            <td></td>
            <td>{{ $showProductPrices ? ($isWorkflow ? 'جمع کالاها' : 'جمع کالاها پس از تخفیف کالا') : 'جمع تعداد اقلام' }}</td>
            @if($isWarehouseMode)<td></td>@endif
            <td class="col-qty">{{ $num($totalQuantity) }}</td>
            @if($showProductPrices)
                <td></td>
                @unless($isWorkflow)
                <td></td>
                <td class="col-discount-total">@unless($showNetUnitPrice){{ $num($printData['totals']['itemsDiscount']) }}@endunless</td>
                @endunless
                <td class="col-total">{{ $num($totalLineAmount) }}</td>
            @endif
            @if($showCheck)<td></td>@endif
        </tr>
    </tfoot>
</table>
