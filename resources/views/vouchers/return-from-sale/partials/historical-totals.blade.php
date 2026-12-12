<div class="d-flex flex-wrap gap-3 border rounded p-3 mb-3">
    <span>تعداد کل <strong>{{ number_format($document->total_quantity) }}</strong></span>
    <span>مبلغ کل <strong>{{ number_format($document->total_refund_amount) }}</strong> ریال</span>
    <span>بستانکارشده <strong>{{ number_format($historicalBreakdown['credited']) }}</strong> ریال</span>
    <span>در انتظار دریافت انبار <strong>{{ number_format($historicalBreakdown['pending']) }}</strong> ریال</span>
</div>
