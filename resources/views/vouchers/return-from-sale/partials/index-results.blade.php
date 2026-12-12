<div class="sr-results-card card border-0 shadow-sm">
    <div class="card-header bg-white d-flex justify-content-between align-items-center py-2">
        <span class="small text-muted">تعداد نتایج: <span class="sr-ltr">{{ method_exists($returnRows,'total') ? number_format($returnRows->total()) : number_format($returnRows->count()) }}</span></span>
    </div>
    <div class="table-responsive">
        <table class="table table-sm align-middle mb-0 sr-results-table">
            <thead><tr><th>ردیف</th><th>شماره سند</th><th>تاریخ اولیه</th><th>مشتری</th><th>وضعیت</th><th>خلاصه اقلام</th><th>تعداد کل</th><th>سالم / معیوب</th><th>مقصد</th><th>مبلغ</th><th>عملیات</th></tr></thead>
            <tbody>
            @forelse($returnRows as $row)
                @php
                    $status = $row['status'] ?? 'legacy';
                    $badge = match($status){
                        \App\Models\SalesReturnDocument::STATUS_APPLIED => 'bg-success-subtle text-success-emphasis border border-success-subtle',
                        \App\Models\SalesReturnDocument::STATUS_DRAFT => 'bg-secondary-subtle text-secondary-emphasis border border-secondary-subtle',
                        \App\Models\SalesReturnDocument::STATUS_PENDING_WAREHOUSE => 'bg-warning-subtle text-warning-emphasis border border-warning-subtle',
                        \App\Models\SalesReturnDocument::STATUS_CANCELLED => 'bg-danger-subtle text-danger-emphasis border border-danger-subtle',
                        default => 'bg-light text-muted border'
                    };
                @endphp
                <tr data-return-source="{{ $row['source'] }}" data-return-id="{{ $row['source_id'] }}">
                    <td class="sr-ltr">{{ method_exists($returnRows,'firstItem') ? $returnRows->firstItem()+$loop->index : $loop->iteration }}</td>
                    <td class="sr-ltr">{{ $row['document_number'] }}</td>
                    <td class="sr-ltr">{{ $row['returned_at_display'] }}</td>
                    <td>{{ $row['customer_name'] }}</td>
                    <td><span class="badge {{ $badge }}">{{ $row['status_label'] ?? 'قدیمی' }}</span></td>
                    <td><div class="sr-items-summary" title="{{ $row['items_summary'] }}">{{ $row['items_summary'] }}</div></td>
                    <td class="sr-ltr">{{ number_format($row['quantity']) }}</td>
                    <td>{{ $row['condition_label'] ?? $row['return_type'] }}</td>
                    <td><span>{{ $row['destination_warehouse_name'] }}</span><div class="small text-muted sr-destination-detail" title="{{ $row['destination_warehouse_details'] ?? '' }}">{{ $row['destination_warehouse_details'] ?? '' }}</div></td>
                    <td class="sr-ltr sr-amount">{{ number_format($row['total_amount']) }}</td>
                    <td>
                        @if($row['source'] === 'batch')
                            <button class="btn btn-sm btn-outline-primary" type="button" data-bs-toggle="collapse"
                                data-bs-target="#sr-batch-{{ $row['source_id'] }}" aria-expanded="false"
                                aria-controls="sr-batch-{{ $row['source_id'] }}">جزئیات برگشت</button>
                        @else
                            @include('vouchers.return-from-sale.partials.row-actions', ['row' => $row])
                        @endif
                    </td>
                </tr>
                @if($row['source'] === 'batch')
                    <tr class="collapse" id="sr-batch-{{ $row['source_id'] }}">
                        <td colspan="11" class="p-3">
                            <div class="table-responsive border rounded">
                                <table class="table table-sm align-middle mb-0">
                                    <thead><tr><th>سند برگشت</th><th>فاکتور مرجع</th><th>وضعیت</th><th>اقلام</th><th>تعداد</th><th>مبلغ (ریال)</th><th>عملیات</th></tr></thead>
                                    <tbody>
                                    @foreach($row['documents'] as $document)
                                        <tr>
                                            <td><bdi>{{ $document['document_number'] }}</bdi></td>
                                            <td><bdi>{{ $document['invoice_number'] ?? '—' }}</bdi></td>
                                            <td>{{ $document['status_label'] }}</td>
                                            <td>{{ $document['items_summary'] }}</td>
                                            <td>{{ number_format($document['quantity']) }}</td>
                                            <td>{{ number_format($document['total_amount']) }}</td>
                                            <td>@include('vouchers.return-from-sale.partials.row-actions', ['row' => $document])</td>
                                        </tr>
                                    @endforeach
                                    </tbody>
                                </table>
                            </div>
                        </td>
                    </tr>
                @endif
            @empty
                <tr><td colspan="11" class="text-center text-muted py-4">سندی مطابق فیلترهای انتخاب‌شده پیدا نشد.</td></tr>
            @endforelse
            </tbody>
        </table>
    </div>
</div>
@if(method_exists($returnRows,'links'))<div class="mt-3">{{ $returnRows->links() }}</div>@endif
@include('vouchers.return-from-sale.partials.void-modal')
