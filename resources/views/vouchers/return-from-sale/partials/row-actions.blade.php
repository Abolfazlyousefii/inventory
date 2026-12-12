<div class="sr-row-actions">
    <a class="btn btn-sm btn-outline-primary" href="{{ $row['show_url'] }}">مشاهده</a>
    @if($row['can_edit'] ?? false)<a class="btn btn-sm btn-outline-dark" href="{{ $row['edit_url'] }}">{{ $row['edit_label'] ?? 'ویرایش' }}</a>@endif
    @if($row['can_cancel'] ?? false)
        @if(($row['status'] ?? null) !== \App\Models\SalesReturnDocument::STATUS_DRAFT)
            <button class="btn btn-sm btn-outline-danger" type="button" data-bs-toggle="modal" data-bs-target="#voidSalesReturnModal" data-status="{{ $row['status'] }}" data-version="{{ $row['document_version'] ?? '' }}" data-void-url="{{ $row['cancel_url'] }}" data-doc="{{ $row['document_number'] }}" data-customer="{{ $row['customer_name'] }}" data-amount="{{ number_format($row['total_amount']) }}" data-qty="{{ number_format($row['quantity']) }}">حذف</button>
        @else
            <form class="d-inline" method="POST" action="{{ $row['cancel_url'] }}" onsubmit="return confirm('این پیش‌نویس هنوز روی موجودی و حساب مشتری اثری ندارد. حذف شود؟')">@csrf<button class="btn btn-sm btn-outline-danger">حذف</button></form>
        @endif
    @endif
</div>
