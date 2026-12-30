@extends('layouts.app')
@section('title', 'گردش حساب '.($customer->display_name ?: 'شخص'))
@push('styles')
<link rel="stylesheet" href="{{ asset('css/account-statement-document.css') }}?v=20261207-aria002">
@endpush
@section('content')
@php
    $rial = fn ($value) => \App\Support\Currency::formatRial(abs((int) $value));
    $financeActor = auth()->user();
    $canAddPayment = $financeActor && \App\Support\PageAccessCatalog::userCanRoute($financeActor, 'account-statements.payments.store');
    $canManagePayments = $financeActor && !\App\Support\AccountStatementAccess::readOnly($financeActor) && ($financeActor->isAdministrator() || $financeActor->hasAnyRole(['Manager','manager','finance','Accountant']) || $financeActor->can('finance.approve')) && \App\Support\PageAccessCatalog::userCanRoute($financeActor, 'account-statements.payments.edit');
    $balanceText = fn ($value) => $value > 0 ? 'بدهکار' : ($value < 0 ? 'بستانکار' : 'تسویه');
    $canManageDocuments = $canManagePayments || $canAdjustBalance;
    $hasOpenAccount = (bool) ($openAccountHistory?->first()?->allowed ?? false);
    $manageOpenAccount = isset($openAccountHistory) && ($customer->is_active || $hasOpenAccount);
@endphp
<div class="as-document asd-statement">
    <header class="asd-toolbar">
        <div><span class="asd-eyebrow">دفتر حساب شخص</span><h1>{{ $customer->display_name ?: 'شخص' }}</h1><div class="asd-identity"><span>کد: {{ $customer->crm_customer_id ?: $customer->id }}</span><span dir="ltr">{{ $customer->mobile ?: '—' }}</span></div></div>
        <div class="asd-actions">
            @if($manageOpenAccount)
                <button type="button" class="btn asd-secondary d-print-none" data-bs-toggle="modal" data-bs-target="#openAccountPermissionModal">
                    فروش حساب‌باز
                    @if($hasOpenAccount)<span class="badge bg-success-subtle text-success-emphasis me-1">{{ $customer->is_active ? 'فعال' : 'معلق' }}</span>@endif
                </button>
            @endif
            @if($canAddPayment)<button type="button" class="btn asd-primary" id="openPaymentModalBtn" data-bs-toggle="modal" data-bs-target="#paymentModal">+ افزودن پرداخت</button>@endif
            @if($canAdjustBalance)<button type="button" class="btn asd-secondary" data-bs-toggle="modal" data-bs-target="#financialDocumentModal">+ افزودن سند مالی</button>@endif
            @if($financeActor && \App\Support\AccountStatementAccess::cannotPost($financeActor))<span class="badge bg-light text-secondary">فقط مشاهده</span>@endif
            @if($canAdjustBalance)<button type="button" class="btn asd-secondary" data-bs-toggle="modal" data-bs-target="#balanceAdjustmentModal">اصلاح مانده</button>@endif
            @if($canManagePersonnelLinks)
                <button type="button" class="btn asd-secondary" data-bs-toggle="modal" data-bs-target="#personnelAccountLinkModal">
                    {{ $personnelLink ? 'اتصال پرسنلی · '.$personnelLink->user->name : 'اتصال به پرسنل' }}
                </button>
            @endif
            <a href="{{ route('account-statements.index') }}" class="btn asd-secondary">بازگشت</a>
        </div>
    </header>
    @if($errors->any())<div class="alert alert-danger" role="alert"><ul class="mb-0">@foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul></div>@endif
    @if(session('success'))<div class="alert alert-success" role="status">{{ session('success') }}</div>@endif
    @include('account-statements.partials.date-range', ['rangeAction' => route('account-statements.show', $customer)])
    @include('account-statements.partials.summary', ['openingBalance' => $statementTotals['opening_balance']])
    @if($appliedRange)@include('account-statements.partials.range-summary')@endif
    @if(!empty($chequeSummary))@include('account-statements.partials.received-cheques')@endif
    @if($canManagePayments && $openReceipts->isNotEmpty())
        <details class="border rounded-3 bg-body p-3 mb-3">
            <summary class="fw-bold text-primary">دریافت‌های تخصیص‌نیافته · {{ \App\Support\SalesActivityFormat::fa($rial($openReceipts->sum(fn ($row) => $row->unappliedAmount()))) }}</summary>
            @foreach($openReceipts as $receipt)
                <div class="d-flex align-items-center gap-2 flex-wrap py-2 border-top mt-2">
                    <span>{{ $receipt->method === 'cheque' ? 'چک' : 'نقدی' }} · سند {{ \App\Support\SalesActivityFormat::number($receipt->id) }}</span>
                    <span>{{ \App\Support\SalesActivityFormat::fa(\App\Support\JalaliDate::date($receipt->paid_at)) }}</span>
                    <strong>{{ \App\Support\SalesActivityFormat::fa($rial($receipt->unappliedAmount())) }}</strong>
                    <a class="btn btn-sm btn-outline-primary" href="{{ route('account-statements.payments.edit', [$customer, $receipt, 'return_to' => 'account-statement', 'allocate' => 1]) }}">تخصیص به فاکتور</a>
                </div>
            @endforeach
        </details>
    @endif
    <section class="asd-book">
        <div class="asd-book-heading"><h2>گردش حساب — {{ $rangeLabel }}</h2><span>بر اساس تاریخ سند، جدیدترین ابتدا · مبالغ به ریال</span></div>
        @include('account-statements.partials.ledger-table')
        <footer class="asd-book-footer"><span>{{ number_format($ledgers->total()) }} ثبت</span>{{ $ledgers->links() }}</footer>
    </section>
    @if(!$printStatement)@include('account-statements.partials.balance-adjustment', ['collapseBalanceHistory' => true])@endif
</div>
@if($manageOpenAccount)@include('account-statements.partials.open-account')@endif
@if($canManagePersonnelLinks)@include('account-statements.partials.personnel-link')@endif
@if($canAddPayment)@include('payments.entry-modal', ['paymentModalId' => 'paymentModal', 'paymentAction' => route('account-statements.payments.store', $customer->id), 'paymentInvoiceOptions' => $paymentInvoiceOptions])@endif
@if($canAdjustBalance)@include('account-statements.partials.financial-document-modal', ['financialDocumentAction'=>route('account-statements.financial-documents.store',$customer), 'financialDocumentRoles'=>['customer'=>'دفتر مشتری'], 'financialDocumentPersonName'=>$customer->display_name])@endif
@endsection

@push('scripts')<script src="{{ asset('js/account-statement-display.js') }}?v={{ filemtime(public_path('js/account-statement-display.js')) }}" defer></script>@endpush
