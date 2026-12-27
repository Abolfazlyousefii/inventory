<!doctype html>
<html lang="fa" dir="rtl"><head><meta charset="utf-8"><style>
    body { font-family:{{ $fontFamily }}; font-size:9pt; direction:rtl; }
    .no-print { display:none; }
    @include('prints.partials.sales-workflow-styles')
    .sw-settlement { margin-right:48%; }
    .sw-totals td.sw-label { text-align:right; }
    .sw-signatures td { height:14mm; }
</style></head>
<body>@include('prints.partials.sales-invoice-template')</body></html>
