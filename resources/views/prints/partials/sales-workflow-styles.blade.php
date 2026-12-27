.workflow-copy {
    color:#18232c; font-size:9.5pt; line-height:1.65;
    font-variant-numeric:tabular-nums; background:white;
}
.workflow-copy table { width:100%; table-layout:fixed; border-collapse:collapse; text-align:right; }
.sw-heading, .sw-settlement, .sw-closing, .workflow-copy tr {
    break-inside:avoid; page-break-inside:avoid;
}
.sw-heading { margin:0 0 3mm; break-after:avoid; }
.sw-heading-row { border-top:.65mm solid #202f39; }
.sw-heading-row td { padding:2.6mm 0; vertical-align:middle; }
.sw-heading-row .sw-mark { width:14mm; }
.sw-mark img { width:11mm; height:11mm; object-fit:contain; display:block; }
.sw-heading-row .sw-brand { width:38mm; }
.sw-brand strong { font-size:12pt; }
.sw-brand div, .sw-title span, .sw-doc span, .sw-code { font-size:8pt; color:#46515b; }
.sw-title { text-align:center; }
.sw-title h1 { margin:0; font-size:15pt; line-height:1.45; }
.sw-heading-row .sw-doc { width:52mm; text-align:left; font-size:9pt; }
.sw-doc strong, .sw-doc bdi { display:inline-block; text-align:left; min-width:23mm; margin-right:3mm; }
.sw-doc strong { font-size:10.5pt; }
.sw-party td, .sw-address { border:.22mm solid #87939b; padding:1.65mm 2mm; font-size:8.7pt; overflow-wrap:anywhere; }
.sw-party .sw-buyer { width:36%; }
.sw-party strong { font-size:9.2pt; }
.sw-caption { color:#435361; padding-left:1.3mm; font-size:8pt; }
.sw-address { border-top:0; overflow-wrap:anywhere; }
.sw-address .sw-caption:not(:first-child) { margin-right:4mm; }
.sw-lines thead { display:table-header-group; break-after:avoid; }
.sw-lines th, .sw-lines td {
    border:.2mm solid #939da5; padding:1.55mm 2mm; vertical-align:middle;
    font-size:9pt; line-height:1.65; overflow-wrap:anywhere;
}
.sw-lines th { font-size:8.5pt; font-weight:bold; background:#edf0f2; border-color:#717e87; }
.sw-lines .sw-index { width:6.5%; text-align:center; padding-inline:0; }
.sw-lines .sw-qty { width:9%; text-align:center; }
.sw-lines .sw-unit { width:19%; text-align:center; }
.sw-price-part { font-size:8.3pt; }
.sw-lines .sw-amount { width:21%; text-align:center; font-weight:bold; }
.sw-model { display:inline-block; max-width:100%; color:#374755; font-size:8.2pt; padding:0 1.6mm; }
.sw-model + .sw-model { border-right:.2mm solid #aeb8bf; }
.bundle-detail { display:block; font-size:8pt; }
.sw-lines .sw-count td { padding-block:1.15mm; font-weight:bold; background:#f5f6f7; border-bottom:.35mm solid #54616a; }
.sw-lines .sw-count { break-before:avoid; }
.sw-lines .print-cancelled th { font-size:10pt; border:.45mm double black; text-align:center; }
.sw-settlement { width:51%; margin:3mm auto 0 0; }
.sw-totals td, .sw-debt td { font-size:9pt; border:.22mm solid #939da5; padding:1.1mm 2mm; }
.sw-totals td:first-child, .sw-debt td:first-child { width:51%; }
.sw-totals td:last-child, .sw-debt td:last-child { text-align:left; }
.print-money { white-space:nowrap; }
.money-unit { font-size:7.8pt; font-weight:normal; }
.sw-totals .sw-final td { background:#e9edf0; border-top:.5mm solid #263846; font-weight:bold; font-size:10pt; padding:1.7mm 2mm; }
.sw-debt { margin-top:1.6mm; }
.sw-debt small { color:#4e5e68; font-size:7.2pt; }
.sw-closing { margin-top:4mm; }
.sw-terms { font-size:9pt; padding:1.5mm 2mm; border:.22mm solid #87939b; border-bottom:0; white-space:pre-line; }
.sw-signatures td { text-align:center; height:17mm; padding:1.8mm; vertical-align:top; border:.22mm solid #87939b; font-size:8.5pt; }
.sw-contact, .sw-bank { text-align:center; font-size:8.3pt; line-height:1.9; padding:1.2mm 0; }
.sw-contact span, .sw-bank span { margin-right:3mm; }
.sw-bank { border-top:.2mm solid #a5afb6; border-bottom:.5mm solid #263846; }
.sw-bank span { display:inline-block; white-space:nowrap; }
.sw-bank bdi, .sw-bank b { font-weight:bold; }
.sw-bank bdi { unicode-bidi:isolate; }
