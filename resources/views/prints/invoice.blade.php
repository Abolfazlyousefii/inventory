@if($printData['mode'] === 'warehouse' && !($printData['isCancelled'] ?? false))
    @include('prints.warehouse-sheet')
@else
<!doctype html>
<html lang="fa" dir="rtl">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    @php($printNumber = \Morilog\Jalali\CalendarUtils::convertNumbers((string) $printData['number']))
    <title>{{ $printData['title'] }} {{ $printNumber }}</title>
    <style>
        @font-face { font-family:VazirmatnPrint; src:url("{{ asset('fonts/vazirmatn/Vazirmatn-Regular.woff2') }}") format('woff2'); font-weight:400; }
        @font-face { font-family:VazirmatnPrint; src:url("{{ asset('fonts/vazirmatn/Vazirmatn-Bold.woff2') }}") format('woff2'); font-weight:700 900; }
        * { box-sizing: border-box; }
        html, body { margin:0; padding:0; direction:rtl; }
        body { font-family:VazirmatnPrint,Tahoma,Arial,sans-serif; color:#172b3a; background:#edf1f5; font-size:11.5px; line-height:1.65; }
        .no-print { width:190mm; margin:12px auto; display:flex; justify-content:space-between; gap:8px; }
        .btn { border:1px solid #111827; background:#fff; color:#111827; border-radius:8px; padding:7px 12px; text-decoration:none; cursor:pointer; }
        .btn-primary { background:#111827; color:#fff; }
        .invoice-page { width:190mm; margin:0 auto 16px; background:#fff; padding:5mm; border:1px solid #d1d5db; }
        @media print {
            html, body { background:#fff; }
            .no-print { display:none !important; }
            .invoice-page { width:100%; margin:0; border:none; padding:0 .4mm; }
        }
        @include('prints.partials.sales-workflow-styles')
        @page {
            size:A4 portrait; margin:11mm 12mm 15mm;
            @bottom-left {
                content:"صفحه " counter(page, persian) " از " counter(pages, persian);
                direction:rtl; text-align:left; font:8pt VazirmatnPrint,Tahoma,sans-serif; color:#465b71;
            }
            @bottom-right {
                content:"{{ $printData['title'] }}  {{ preg_replace('/[^۰-۹A-Za-z-]/u', '', $printNumber) }}";
                direction:rtl; text-align:right; font:8pt VazirmatnPrint,Tahoma,sans-serif; color:#465b71;
            }
        }
        @media screen {
            .workflow-copy { width:min(210mm,100%); padding:11mm 12mm; border:1px solid #d8e0e8; }
            .no-print { width:min(210mm,100%); align-items:center; flex-wrap:wrap; }
            .no-print > div { display:flex; flex-wrap:wrap; gap:5px; }
            .no-print .btn { font-family:inherit; border-color:#bccbda; border-radius:5px; font-size:13px; padding:7px 14px; color:#1e4267; }
            .no-print .btn-primary { background:#173d64; color:white; border-color:#173d64; }
        }
        @media screen and (max-width:725px) {
            .workflow-copy { padding:3mm; }
            .workflow-copy .sw-settlement { width:100%; }
            .workflow-copy .sw-bank span { white-space:normal; }
            .workflow-copy .sw-party tr td { padding:1mm; }
            .workflow-copy .sw-party { border:.22mm solid #87939b; }
            .workflow-copy .sw-party tr { display:grid; grid-template-columns:1fr 1fr; gap:2mm; }
            .workflow-copy .sw-party td { width:auto; border:0; }
            .sw-heading-row tr { display:grid; grid-template-columns:14mm 1fr auto; align-items:center; padding:3mm 0; }
            .sw-heading-row td { padding:0; }
            .sw-mark img { width:11mm; height:11mm; }
            .sw-heading-row .sw-brand, .sw-heading-row .sw-doc { width:auto; }
            .sw-brand strong { font-size:10pt; }
            .sw-heading-row .sw-doc { grid-column:1 / -1; display:flex; justify-content:space-between; margin-top:2mm; }
            .sw-doc strong, .sw-doc bdi { min-width:0; margin-right:1mm; }
            .workflow-copy .sw-title h1 { font-size:11pt; }
            .workflow-copy .sw-lines th, .workflow-copy .sw-lines td { font-size:7.5pt; padding:1.8mm .6mm; }
            .workflow-copy .sw-lines .sw-model, .workflow-copy .sw-lines .sw-unit div { font-size:7.2pt; }
            .workflow-copy .sw-lines .sw-index { width:8%; padding-inline:0; white-space:nowrap; }
            .workflow-copy .sw-lines .sw-qty { width:10%; }
            .workflow-copy .sw-lines .sw-unit { width:25%; }
            .workflow-copy .sw-lines .sw-amount { width:25%; }
        }
    </style>
</head>
<body>
@include('prints.partials.sales-invoice-template')
</body>
</html>
@endif
