@extends('layouts.app')

@php
    use App\Support\SalesActivityFormat as Display;
    $canOpenInvoice = \App\Support\PageAccessCatalog::userCanRoute(auth()->user(), 'account-statements.documents.invoices.show');
@endphp

@section('content')
<div class="d-flex justify-content-between align-items-center mb-3">
    <div>
        <h4 class="mb-0">💳 نمایش جزئیات پرداخت</h4>
        <div class="text-muted small">جزئیات دریافت ثبت‌شده و اطلاعات سند مالی</div>
    </div>
    @include('payments.manage-link', ['payment' => $payment])
    <a href="{{ $payment->customer_id ? route('account-statements.show', $payment->customer_id) : url()->previous() }}" class="btn btn-outline-secondary">بازگشت به گردش حساب</a>
</div>

<div class="card border-0 shadow-sm">
    <div class="card-body">
        <div class="row g-3">
            <div class="col-md-4"><strong>نوع پرداخت:</strong>
                @if($payment->method === 'cheque')
                    <span class="badge bg-warning text-dark">چکی</span>
                @else
                    <span class="badge bg-success">نقدی</span>
                @endif
            </div>
            <div class="col-md-4"><strong>مبلغ:</strong> {{ Display::fa(\App\Support\Currency::formatRial($payment->amount)) }}</div>
            <div class="col-md-4"><strong>تاریخ پرداخت:</strong> {{ $payment->paid_at ? Display::date($payment->paid_at) : '—' }}</div>
            <div class="col-md-6"><strong>شناسه پرداخت:</strong> {{ $payment->payment_identifier ?: '—' }}</div>
            @if($payment->invoice_id)
                <div class="col-md-6"><strong>فاکتور:</strong> {{ Display::fa($payment->invoice?->uuid ?: '—') }}</div>
            @else
                <div class="col-12">
                    <h6>سهم فاکتورها از این دریافت</h6>
                    @foreach($payment->allocatedInvoices as $part)
                        <div class="d-flex justify-content-between border-bottom py-2">
                            @if($canOpenInvoice)
                                <a href="{{ route('account-statements.documents.invoices.show', $part->uuid) }}">فاکتور {{ Display::fa($part->uuid) }}</a>
                            @else
                                <span>فاکتور {{ Display::fa($part->uuid) }}</span>
                            @endif
                            <strong>{{ \App\Support\SalesActivityFormat::fa(\App\Support\Currency::formatRial($part->pivot->amount)) }}</strong>
                        </div>
                    @endforeach
                    @if($payment->unappliedAmount() > 0)
                        <div class="py-2">تخصیص‌نیافته · {{ \App\Support\SalesActivityFormat::fa(\App\Support\Currency::formatRial($payment->unappliedAmount())) }}</div>
                    @endif
                </div>
            @endif
            <div class="col-md-12"><strong>یادداشت:</strong> {{ $payment->note ?: '—' }}</div>
        </div>

        @if($payment->method === 'cheque' && $pieces->isNotEmpty())
            <hr>
            <h6 class="fw-bold mb-3">جزئیات تسویهٔ همین سند</h6>
            @php($current = $payment->currentInstruments->keyBy('id'))
            @foreach($pieces as $piece)
                @php($instrument = $current->get($piece->cheque_id))
                <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 border-bottom py-2" data-receipt-part>
                    @if($instrument)
                        <span>چک {{ Display::fa($instrument->cheque_number) }} · {{ Display::fa($instrument->bank_name) }}</span>
                        <small>سررسید {{ Display::date($instrument->due_date) }} · {{ \App\Services\InvoiceChequeSettlement::LABELS[\App\Services\InvoiceChequeSettlement::state($instrument)] }}</small>
                    @elseif(!$piece->cheque_id)
                        <span>نقدی · رسید {{ Display::fa($piece->cash_reference) }}</span>
                        <small>{{ Display::date($piece->effective_date) }}</small>
                    @else
                        <span>نیازمند بررسی</span>
                    @endif
                    <strong>{{ Display::fa(\App\Support\Currency::formatRial($piece->amount)) }}</strong>
                </div>
            @endforeach
        @elseif($payment->method === 'cheque')
            <hr>
            <h6 class="fw-bold mb-3">اطلاعات چک</h6>
            <div class="row g-3">
                <div class="col-md-4"><strong>شماره چک:</strong> {{ Display::fa($payment->cheque?->cheque_number ?: '—') }}</div>
                <div class="col-md-4"><strong>بانک:</strong> {{ $payment->cheque?->bank_name ?: '—' }}</div>
                <div class="col-md-4"><strong>شعبه:</strong> {{ $payment->cheque?->branch_name ?: '—' }}</div>
                <div class="col-md-4"><strong>صاحب حساب:</strong> {{ $payment->cheque?->account_holder ?: '—' }}</div>
                <div class="col-md-4"><strong>شماره حساب:</strong> {{ $payment->cheque?->account_number ?: '—' }}</div>
                <div class="col-md-4"><strong>مبلغ چک:</strong> {{ Display::fa(\App\Support\Currency::formatRial($payment->cheque?->amount ?: 0)) }}</div>
                <div class="col-md-4"><strong>تاریخ سررسید:</strong> {{ $payment->cheque?->due_date ? Display::date($payment->cheque->due_date) : '—' }}</div>
                <div class="col-md-4"><strong>تاریخ دریافت:</strong> {{ $payment->cheque?->received_at ? Display::date($payment->cheque->received_at) : '—' }}</div>
                <div class="col-md-4"><strong>وضعیت چک:</strong> {{ match($payment->cheque?->status) { 'registered' => 'ثبت‌شده', 'unregistered' => 'ثبت‌نشده', default => $payment->cheque?->status ?: '—' } }}</div>
            </div>
        @endif
    </div>
</div>
@endsection
