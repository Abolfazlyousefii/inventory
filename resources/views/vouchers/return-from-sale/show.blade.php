@extends('layouts.app')
@php use App\Models\SalesReturnDocument; use App\Models\SalesReturnDocumentItem; use Morilog\Jalali\Jalalian; $labels=SalesReturnDocument::statusLabels(); $sources=SalesReturnDocument::sourceTypeLabels(); @endphp
@section('content')
@if(session('return_edit_notice'))<div class="alert alert-info" role="status">{{ session('return_edit_notice') }}</div>@endif
	<div class="container-fluid" dir="rtl">
        @if($document->return_flow && !$document->isSimpleWorkflow())<div class="alert alert-light border">نوع عملیات: <strong>{{ $document->isFinancialOnly() ? 'صرفاً مالی؛ بدون تحویل کالا' : 'برگشت فیزیکی به انبار' }}</strong>@if($document->isFinancialOnly())<div class="small mt-1">دلیل: {{ $document->financial_only_reason }}</div>@endif</div>@endif
        @php
            $protectedReturn=\App\Support\SalesReturnFinalization::isLocked($document);
            $canDirectReturn=!($customerReadOnly ?? false) && $document->isApplied() && !$document->isSimpleWorkflow() && !$protectedReturn && auth()->user() && \App\Support\PageAccessCatalog::userCanRoute(auth()->user(),'vouchers.return-from-sale.applied.update');
            $canVoidReturn=!($customerReadOnly ?? false) && $document->isApplied() && !$protectedReturn && \App\Support\SalesReturnVoidAccess::allowed(auth()->user(), false);
        @endphp

<header class="return-detail-header"><div><div class="text-muted small mb-2">بازرگانی و فروش / برگشت از فروش</div><h1>برگشت از فروش <span dir="ltr">{{ $document->document_number }}</span></h1><p class="text-muted mb-0">{{ $document->customer?->display_name ?: '—' }} · {{ $document->created_at ? Jalalian::fromDateTime($document->created_at)->format('Y/m/d H:i') : '—' }}</p></div><div class="return-detail-actions"><a class="btn btn-primary" href="{{ $printUrl ?? route('vouchers.return-from-sale.print',$document) }}">چاپ</a><a class="btn btn-outline-secondary" href="{{ $backUrl ?? route(auth()->user() && !\App\Support\PageAccessCatalog::userCanRoute(auth()->user(),'vouchers.return-from-sale.index') ? 'warehouse.inbound.index' : 'vouchers.return-from-sale.index') }}">برگشت</a></div></header>
<style>.return-detail-header{display:flex;align-items:center;justify-content:space-between;gap:16px;padding:24px;border:1px solid #d5e4f0;border-radius:18px;background:linear-gradient(120deg,#eff6ff,#f0faf7);margin-bottom:20px}.return-detail-header h1{font-size:24px;font-weight:700;margin:0 0 10px}.return-detail-actions{display:flex;gap:8px;flex-shrink:0}.return-detail-actions .btn{min-height:44px;min-width:80px;display:inline-flex;align-items:center;justify-content:center}@media(max-width:576px){.return-detail-header{padding:18px;align-items:stretch;flex-direction:column}.return-detail-actions .btn{flex:1}}</style>

		@if($document->isPendingWarehouse())<div class="alert alert-warning border mb-3"><strong>در انتظار دریافت انبار</strong><div class="small mt-1">این سند هنوز روی موجودی و حساب مشتری اثر نهایی نگذاشته است. پس از بررسی مدیر انبار، فقط تعداد تأییدشده وارد موجودی و سند نهایی می‌شود.</div></div>@endif
		<div class="row g-3 mb-3"><div class="col-md-4"><div class="card"><div class="card-body"><h6>اطلاعات سند</h6><div>وضعیت: <b>{{ $protectedReturn ? (!empty($correctablePriceItemIds) ? 'نهایی‌شده؛ فقط اصلاح قیمت' : 'نهایی‌شده؛ ویرایش عمومی قفل') : ($labels[$document->status] ?? '—') }}</b></div><div>مبلغ کل: {{ number_format($document->total_refund_amount) }}</div><div>تعداد کل: {{ number_format($document->total_quantity) }}</div>@if(!$document->isSimpleWorkflow())<div>علت: {{ $document->return_reason ?: '—' }}</div>@endif</div></div></div><div class="col-md-4"><div class="card"><div class="card-body"><h6>مشتری</h6><div>{{ $document->customer?->display_name ?: '—' }}</div><div>{{ $document->customer?->mobile ?: '—' }}</div><div>کد: {{ $document->customer?->crm_customer_id ?: $document->customer_id }}</div><div>مانده فعلی: {{ number_format((int)($document->customer?->balance ?? 0)) }}</div></div></div></div><div class="col-md-4"><div class="card"><div class="card-body"><h6>مرجع</h6>@if($document->isInternal())<div>فاکتور داخلی: @if($document->invoice && $canViewSourceInvoice)<a href="{{ $sourceInvoiceUrl ?? route('vouchers.sales.show',$document->invoice->uuid) }}">{{ $document->invoice->uuid }}</a>@elseif($document->invoice){{ $document->invoice->uuid }}@elseif($document->hasMultipleSourceInvoices()) در ردیف هر کالا @else — @endif</div>@else<div>فاکتور سازه‌حساب: {{ $document->external_invoice_number ?: '—' }}</div><div>تاریخ: {{ $document->external_invoice_date ? Jalalian::fromDateTime($document->external_invoice_date)->format('Y/m/d') : '—' }}</div>@endif<div>مرجع: {{ $document->reference_number ?: '—' }}</div></div></div></div></div>
		<div class="card mb-3"><div class="card-header bg-white fw-bold">اقلام</div><div class="table-responsive"><table class="table table-sm align-middle"><thead><tr><th>کالا</th><th>تنوع</th>@if($document->hasMultipleSourceInvoices())<th>فاکتور مرجع</th>@endif<th>کد</th><th>تعداد</th><th>وضعیت</th><th>مقصد</th><th>مبلغ واحد</th><th>مبلغ کل</th></tr></thead><tbody>@foreach($document->items as $item)<tr><td>{{ $item->product_name_snapshot ?: $item->product?->name }}</td><td>{{ $item->variant_name_snapshot ?: $item->variant?->variant_name }}</td>@if($document->hasMultipleSourceInvoices())<td><bdi>{{ $item->invoiceItem?->invoice?->uuid ?? '—' }}</bdi></td>@endif<td>{{ $item->sku_snapshot ?: $item->barcode_snapshot ?: '—' }}</td><td>{{ number_format($item->return_quantity) }}</td><td>{{ SalesReturnDocumentItem::conditionLabels()[$item->item_condition]??'—' }}</td><td>{{ $item->destinationWarehouse?->name }}</td><td>{{ number_format($item->refund_unit_price) }}</td><td>{{ number_format($item->refund_amount) }}</td></tr>@endforeach</tbody></table></div></div>
        @if(request()->boolean('edit') && !empty($correctablePriceItemIds))
        <div class="card border-primary mb-3" id="received-price-correction">
            <div class="card-header bg-light fw-bold">اصلاح فقط قیمت برگشت پس از دریافت انبار مرکزی</div>
            <div class="card-body">
                <p class="text-muted small">این عملیات فقط قیمت برگشتی و اختلاف گردش حساب مشتری را اصلاح می‌کند. تعداد، کالا، مقصد، رسید تأییدشده و موجودی انبار قابل تغییر نیستند. مبلغ‌ها به ریال هستند.</p>
                @if($errors->any())
                    <div class="alert alert-danger">
                        @foreach($errors->all() as $error)<div>{{ $error }}</div>@endforeach
                    </div>
                @endif
                @foreach($document->items as $item)
                    @if(in_array((int) $item->id, $correctablePriceItemIds, true))
                    <form method="POST" action="{{ route('vouchers.return-from-sale.applied.price', $document) }}" class="border rounded p-3 mb-3">
                        @csrf
                        @method('PATCH')
                        <input type="hidden" name="item_id" value="{{ $item->id }}">
                        <input type="hidden" name="document_version" value="{{ \App\Support\InboundReviewVersion::token($document) }}">
                        <div class="row g-3 align-items-end">
                            <div class="col-lg-4">
                                <strong>{{ $item->product_name_snapshot ?: $item->product?->name }}</strong>
                                <div class="small text-muted">تنوع: {{ $item->variant_name_snapshot ?: $item->variant?->variant_name ?: '—' }}</div>
                                <div class="small text-muted">تعداد تأییدشده: {{ number_format($item->return_quantity) }} (قفل)</div>
                                <div class="small text-muted">قیمت قبلی: {{ number_format($item->refund_unit_price) }} ریال</div>
                            </div>
                            <div class="col-lg-3">
                                <label class="form-label" for="received-price-{{ $item->id }}">قیمت جدید هر عدد (ریال)</label>
                                <input class="form-control" id="received-price-{{ $item->id }}" type="number"
                                    name="refund_unit_price" min="1" max="1000000000000" step="1"
                                    value="{{ $item->refund_unit_price }}" required>
                            </div>
                            <div class="col-lg-3">
                                <label class="form-label" for="received-reason-{{ $item->id }}">دلیل اصلاح</label>
                                <textarea class="form-control" id="received-reason-{{ $item->id }}" name="reason"
                                    minlength="3" maxlength="1000" rows="2" required></textarea>
                            </div>
                            <div class="col-lg-2">
                                <button class="btn btn-primary w-100" type="submit"
                                    onclick="return confirm('فقط قیمت و اختلاف حساب مشتری اصلاح شود؟ موجودی و تعداد بدون تغییر می‌مانند.')">
                                    ثبت اصلاح قیمت
                                </button>
                            </div>
                        </div>
                    </form>
                    @endif
                @endforeach
            </div>
        </div>
        @endif

		<div class="row g-3"><div class="col-md-6"><div class="card"><div class="card-body"><h6>سابقه ثبت سند</h6><div>ایجادکننده: {{ $document->creator?->name ?: '—' }} | {{ $document->created_at ? Jalalian::fromDateTime($document->created_at)->format('Y/m/d H:i') : '—' }}</div><div>نهایی‌کننده: {{ $document->applier?->name ?: '—' }} | {{ $document->applied_at ? Jalalian::fromDateTime($document->applied_at)->format('Y/m/d H:i') : '—' }}</div>@if($document->isApplied())<div>بستانکاری ثبت‌شده: {{ number_format($healthCheck['ledger_amount'] ?? 0) }}</div><div>تعداد عملیات انبار: {{ number_format($healthCheck['stock_movement_count'] ?? 0) }}</div>@endif</div></div></div><div class="col-md-6"><div class="card"><div class="card-body"><h6>وضعیت ثبت مالی و انباری</h6>@if($document->isPendingWarehouse())<div class="fw-bold text-warning">در انتظار تأیید مدیر انبار</div><div class="small text-muted">تا زمان تأیید صف، موجودی و بستانکاری مشتری ثبت نهایی نمی‌شود.</div>@elseif($document->isApplied())<div class="fw-bold {{ ($healthCheck['ok']??false)?'text-success':'text-danger' }}">{{ ($healthCheck['ok']??false)?'سالم':'نیاز به بررسی' }}</div>@foreach(($healthCheck['checks']??[]) as $name=>$ok)<div class="small">{{ $ok ? '✓' : '×' }} {{ ['status_applied'=>'ثبت نهایی سند','ledger_exists'=>'ثبت حساب مشتری','ledger_amount_matches'=>'تطبیق مبلغ حساب','stock_movements_complete'=>'ثبت کامل موجودی'][$name] ?? 'کنترل ثبت سند' }}</div>@endforeach<div class="text-muted small">این بررسی فقط وضعیت ثبت سند را نمایش می‌دهد.</div>@else<div class="text-muted">این سند هنوز ثبت نهایی نشده است.</div>@endif</div></div></div></div>
	</div>
    @php($pendingRevisions = $document->revisions()->orderBy('id')->with('creator:id,name')->get())
    @if($pendingRevisions->isNotEmpty())
    <details class="card p-3 mt-3"><summary>سوابق تغییرات سند ({{ $pendingRevisions->count() }})</summary>
        @foreach($pendingRevisions as $revision)
        <article class="border-top pt-3 mt-3"><strong>{{ $revision->creator?->name ?: 'کاربر' }}</strong> · {{ \App\Support\JalaliDate::dateTime($revision->created_at) }}<p class="mt-2">{{ $revision->reason }}</p>
        <div class="row g-2">@foreach(['before_snapshot'=>'قبل از اصلاح','after_snapshot'=>'بعد از اصلاح'] as $field=>$label)<div class="col-md-6"><b>{{ $label }}</b>@foreach(($revision->$field['items'] ?? []) as $line)<div class="small mt-1">{{ $line['product_name_snapshot'] ?? 'کالا' }} · {{ $line['variant_name_snapshot'] ?? '' }} — تعداد: {{ $line['return_quantity'] ?? 0 }} · {{ \App\Models\SalesReturnDocumentItem::conditionLabels()[$line['item_condition'] ?? ''] ?? '—' }} · مبلغ: {{ number_format((int)($line['refund_amount'] ?? 0)) }} ریال</div>@endforeach</div>@endforeach</div>
        </article>@endforeach
    </details>@endif

@endsection
