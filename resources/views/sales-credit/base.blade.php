@extends('layouts.app')

@push('styles')
<style>
.credit-admin [hidden]{display:none!important}
.credit-admin{--cc-line:var(--bs-border-color,#dce5ed);--cc-muted:var(--bs-secondary-color,#52677e);--cc-surface:var(--bs-body-bg,#fff);--cc-tint:var(--bs-tertiary-bg,#f5f8fb);max-width:1280px;margin:auto;font-size:.92rem;line-height:1.75;font-variant-numeric:tabular-nums}
.credit-admin h1{font-size:1.4rem;margin:0;font-weight:800}.credit-admin h2{font-size:1.05rem;margin:0;font-weight:750}
.credit-admin .cc-head,.credit-admin .cc-row{display:flex;align-items:center;justify-content:space-between;gap:12px;flex-wrap:wrap}
.credit-admin .cc-head{margin:8px 0 20px}.credit-admin .cc-note{font-size:.84rem;color:var(--cc-muted);margin:4px 0 0;line-height:1.9}
.credit-admin .cc-panel{border:1px solid var(--cc-line);background:var(--cc-surface);border-radius:14px;overflow:hidden}
.credit-admin .cc-block{padding:20px 24px}.credit-admin .cc-block+.cc-block{border-top:1px solid var(--cc-line)}
.credit-admin .cc-heading{background:var(--cc-tint)}.credit-admin .btn{font-weight:600;white-space:nowrap;font-size:.88rem}
.credit-admin .cc-main{background:#185881;color:white;border:1px solid #185881;padding:10px 20px}.credit-admin .cc-main:hover{background:#113f62;color:white}
.credit-admin .cc-fields{display:grid;grid-template-columns:repeat(auto-fit,minmax(min(100%,190px),1fr));gap:16px;align-items:end}
.credit-admin label{font-size:.875rem;font-weight:650}.credit-admin .form-control,.credit-admin .form-select{min-height:44px;font-size:.92rem;margin-top:6px}
.credit-admin .cc-check{display:flex;gap:9px;align-items:center;cursor:pointer}.credit-admin .cc-check input{width:18px;height:18px;flex:none;accent-color:#146e62}
.credit-admin .cc-table{width:100%;border-collapse:collapse}.credit-admin .cc-table :is(td,th){padding:14px 18px;text-align:right;vertical-align:middle;border-top:1px solid var(--cc-line)}
.credit-admin .cc-table th{color:var(--cc-muted);font-size:.83rem;background:var(--cc-tint)}.credit-admin .cc-table tbody tr:hover{background:var(--cc-tint)}
.credit-admin .cc-table td:last-child{text-align:left}.credit-admin .cc-caption{display:block;color:var(--cc-muted);font-size:.8rem;margin-top:2px}
.credit-admin .cc-pill{display:inline-block;font-size:.8rem;font-weight:650;border-radius:7px;background:var(--cc-tint);color:var(--cc-muted);padding:4px 10px}
.credit-admin .cc-ok{background:#e5f6ef;color:#116754}.credit-admin .cc-warn{background:#fff3dd;color:#844703}
.credit-admin bdi{white-space:nowrap}.credit-admin input[dir=ltr]{text-align:left}.credit-admin .cc-change{padding:12px 0;border-bottom:1px solid var(--cc-line)}
.credit-admin .cc-change:last-child{padding-bottom:0;border-bottom:0}.credit-admin summary{cursor:pointer;font-weight:700}
@media(max-width:850px){.credit-admin .cc-table thead{display:none}.credit-admin .cc-table tr{display:block;padding:14px 16px;border-top:1px solid var(--cc-line)}.credit-admin .cc-table td{display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:3px 10px;border:0;padding:5px 0}.credit-admin .cc-table td[data-label]::before{content:attr(data-label);font-size:.82rem;color:var(--cc-muted)}.credit-admin .cc-table td:last-child .btn{width:100%}.credit-admin .cc-block{padding:16px}}
</style>
@endpush

@section('content')
<div class="credit-admin" dir="rtl">
    @yield('credit-body')
</div>
@endsection
