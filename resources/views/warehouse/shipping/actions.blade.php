<div class="shipping-actions">
    <a class="btn btn-sm btn-outline-secondary" href="{{ route('vouchers.sales.show', $invoice->uuid) }}">مشاهده</a>
    <a class="btn btn-sm btn-outline-dark" target="_blank" href="{{ route('warehouse.shipping.sheet', $invoice->uuid) }}" rel="noopener">چاپ نسخه مشتری</a>
    @if($invoice->hasApprovedSalesTerms())
        <button type="button" class="btn btn-sm btn-outline-secondary" data-bs-toggle="modal" data-bs-target="#referModal{{ $invoice->id }}">ارجاع</button>
    @endif
    <button type="button" class="btn btn-sm btn-primary" data-bs-toggle="modal" data-bs-target="#shipModal{{ $invoice->id }}">ثبت ارسال</button>
</div>
