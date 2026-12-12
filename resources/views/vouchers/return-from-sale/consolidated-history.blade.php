@extends('layouts.app')

@section('content')
<div class="container-fluid" dir="rtl">
    <header class="d-flex flex-wrap gap-3 justify-content-between align-items-center mb-3">
        <div>
            <h1 class="h4">سند برگشت از فروش <bdi>{{ $document->document_number }}</bdi></h1>
            <span class="text-muted">{{ $document->customer?->display_name }}</span>
        </div>
        <div class="d-flex gap-2">
            <a class="btn btn-primary" href="{{ route('vouchers.return-from-sale.print', $document) }}">چاپ سند</a>
            <a class="btn btn-outline-secondary" href="{{ route('vouchers.return-from-sale.index') }}">آرشیو برگشت</a>
        </div>
    </header>
    @include('vouchers.return-from-sale.partials.historical-totals')
    <div class="card">
        <div class="table-responsive">
            <table class="table align-middle mb-0">
                <thead><tr><th>کالا و تنوع</th><th>فاکتور مرجع</th><th>تعداد</th><th>مبلغ برگشت (ریال)</th><th>انبار مقصد</th><th>وضعیت</th></tr></thead>
                <tbody>
                @foreach($document->items as $item)
                    <tr>
                        <td>{{ $item->product_name_snapshot ?: $item->product?->name }} · {{ $item->variant_name_snapshot ?: $item->variant?->variant_name }}</td>
                        <td><bdi>{{ $item->invoiceItem?->invoice?->uuid ?? '—' }}</bdi></td>
                        <td>{{ number_format($item->return_quantity) }}</td>
                        <td>{{ number_format($item->refund_amount) }}</td>
                        <td>{{ $item->destinationWarehouse?->name ?? '—' }}</td>
                        <td>{{ \App\Models\SalesReturnDocument::statusLabels()[$item->document->status] ?? '—' }}</td>
                    </tr>
                @endforeach
                </tbody>
            </table>
        </div>
    </div>
    <details class="mt-3">
        <summary>سوابق ثبت اولیه</summary>
        <ul class="mt-2">
            @foreach($historicalSources as $source)
                <li><a href="{{ route('vouchers.return-from-sale.show', $source) }}">سند <bdi>{{ $source->document_number }}</bdi></a>
                    · {{ \App\Models\SalesReturnDocument::statusLabels()[$source->status] ?? '—' }}</li>
            @endforeach
        </ul>
    </details>
</div>
@endsection
