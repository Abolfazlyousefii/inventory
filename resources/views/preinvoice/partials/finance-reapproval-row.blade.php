@php
    use App\Support\SalesActivityFormat as ReviewDisplay;
    $agreed = $invoice->hasApprovedSalesTerms();
    $requestData = $agreed ? ($invoice->preinvoiceOrder->sales_terms['review_request'] ?? null) : null;
    $oldTotal = $requestData['old_total'] ?? $financeReapprovalChanges[$invoice->id]['original_total'] ?? null;
    $newTotal = $requestData['total'] ?? (int) $invoice->total;
    $diff = isset($oldTotal) ? $newTotal - $oldTotal : null;
    $delta = match (true) {
        $diff === null => '—',
        $diff === 0 => 'بدون تغییر',
        default => ($diff > 0 ? 'افزایش ' : 'کاهش ').$rial(abs($diff)),
    };
    $date = $fmtDate($requestData ? $invoice->status_changed_at : $invoice->items_updated_at);
    $seller = $requestData['actor'] ?? $invoice->preinvoiceOrder?->creator?->name ?? $invoice->statusChangedByUser?->name ?? '—';
    $note = ReviewDisplay::fa($invoice->collection_note ?: '—');
    $number = ReviewDisplay::fa($invoice->uuid);
    $customer = ReviewDisplay::fa($invoice->customer_name ?: '—');
    $canViewInvoice = \App\Support\PageAccessCatalog::userCanRoute(auth()->user(), 'invoices.show');
@endphp
@if($mobile)
    <div class="doc-mobile">
        <div class="d-flex justify-content-between gap-2"><strong>{{ $number }} · {{ $customer }}</strong><span>{{ $rial($newTotal) }}</span></div>
        <div class="small fq-muted mb-2">{{ $date }} · {{ $delta }}</div>
        @if($requestData)<p class="small text-break">{{ $note }}</p>@endif
@else
    <tr>
        <td>@if($canViewInvoice)<a href="{{ route('invoices.show',$invoice->uuid) }}">{{ $number }}</a>@else{{ $number }}@endif</td>
        <td>{{ $customer }}</td>
        <td>{{ ReviewDisplay::fa($seller) }}</td>
        <td>{{ isset($oldTotal) ? $rial($oldTotal) : '—' }}</td>
        <td>{{ $rial($newTotal) }}</td>
        <td class="{{ $diff > 0 ? 'text-danger' : ($diff < 0 ? 'text-success' : '') }}">{{ $delta }}</td>
        <td><div>{{ $date }}</div><div class="small text-muted text-break">{{ $note }}</div></td>
        <td class="text-end">
@endif
<div class="fq-actions">
    @if($agreed)
        @if($requestData && $salesDesk)
            <a class="btn btn-sm btn-primary" href="{{ route('finance.invoices.discrepancy',$invoice->uuid) }}">بررسی مغایرت</a>
        @else
            <span class="small text-muted">نیازمند بررسی سند قبلی</span>
        @endif
    @else
        <button class="btn btn-sm btn-outline-secondary" data-bs-toggle="modal" data-bs-target="#invoiceChanges{{ $invoice->id }}">مشاهده تغییرات</button>
        <form method="POST" action="{{ route('finance.invoices.reapprove',$invoice->uuid) }}" data-guard-submit>
            @csrf
            <button type="submit" class="btn btn-sm btn-success">{{ $invoice->shipped_at ? 'تأیید اصلاحات بدون ارسال مجدد' : ($mobile ? 'تأیید تغییرات' : 'تأیید تغییرات و ارسال به صف ارسال') }}</button>
        </form>
    @endif
    @if($canViewInvoice)<a class="btn btn-sm btn-outline-primary" href="{{ route('invoices.show',$invoice->uuid) }}">مشاهده فاکتور</a>@endif
    @if((!$salesDesk && !$agreed) || \App\Support\PageAccessCatalog::userCanRoute(auth()->user(), 'invoices.print'))
        <a class="btn btn-sm btn-outline-secondary" href="{{ route('invoices.print',$invoice->uuid) }}">چاپ</a>
    @endif
</div>
@if($mobile)
    </div>
@else
    </td></tr>
@endif
