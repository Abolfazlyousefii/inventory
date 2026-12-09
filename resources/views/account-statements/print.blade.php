<!doctype html>
<html lang="fa" dir="rtl"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>گردش حساب {{ $customer->display_name }}</title>
<link rel="stylesheet" href="{{ asset('lib/bootstrap.rtl.min.css') }}"><link rel="stylesheet" href="{{ asset('css/Vazirmatn.css') }}"><link rel="stylesheet" href="{{ asset('css/account-statement-document.css') }}?v=20261207-aria002">
<style>body{font-family:Vazirmatn,sans-serif;background:#eef3f7;padding:20px}.as-document{max-width:1200px;margin:auto}.asd-print-controls{max-width:1200px;margin:0 auto 15px;display:flex;gap:10px}@media print{body.asd-print{padding:0;background:white}body.asd-print *{visibility:visible}.asd-print .as-document{position:static!important}.asd-print-controls{display:none!important}}</style></head>
<body class="asd-print">
@php
    $rial = fn ($value) => \App\Support\Currency::formatRial(abs((int) $value));
    $balanceText = fn ($value) => $value > 0 ? 'بدهکار' : ($value < 0 ? 'بستانکار' : 'تسویه');
    $canManageDocuments = $canManagePayments = false;
@endphp
<div class="asd-print-controls"><button type="button" class="btn btn-primary" onclick="window.print()">چاپ / ذخیره PDF</button><a class="btn btn-outline-secondary" href="{{ route('account-statements.show', ['customer' => $customer] + $appliedRange) }}">بازگشت به گردش حساب</a></div>
<main class="as-document asd-statement"><header class="asd-toolbar"><div><span class="asd-eyebrow">گزارش گردش حساب · مبالغ به ریال</span><h1>{{ $customer->display_name }}</h1><div class="asd-identity">کد: {{ $customer->crm_customer_id ?: $customer->id }} · {{ $customer->mobile }}</div></div></header>
@include('account-statements.partials.summary', ['openingBalance'=>$statementTotals['opening_balance']])
@if($appliedRange)@include('account-statements.partials.range-summary')@endif
<section class="asd-book"><div class="asd-book-heading"><h2>گردش حساب — {{ $rangeLabel }}</h2><span>{{ number_format($ledgers->total()) }} ثبت · بر اساس تاریخ سند، جدیدترین ابتدا</span></div>@include('account-statements.partials.ledger-table')</section>
</main></body></html>
