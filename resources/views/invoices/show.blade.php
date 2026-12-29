@extends('layouts.app')
@php
	use Morilog\Jalali\Jalalian;
	use App\Support\{PageAccessCatalog, SalesWorkflow};
	$isCancelled = $invoice->isCancelled();
	$showPaymentActions = !$isCancelled && !($customerReadOnly ?? false);
	$cancelledAt = $invoice->cancelled_at ?? $invoice->status_changed_at;
	$workflow = $invoice->preinvoiceOrder?->sales_stage === 'completed';
	$viewer = auth()->user();
	$canReapprove = !$workflow && $showPaymentActions && $viewer && PageAccessCatalog::userCanRoute($viewer, 'finance.invoices.reapprove');
	$canReviewDiscrepancy = $workflow && !($customerReadOnly ?? false) && $viewer && SalesWorkflow::canReview($viewer, 'finance');
	$showReceipts = !$workflow || $canHandleFinanceActions || $canReviewDiscrepancy || ($canViewArchive ?? false)
		|| ($customerReadOnly ?? false) || ($viewer && (PageAccessCatalog::userCan($viewer, 'page.sales.preinvoices')
			|| PageAccessCatalog::userCan($viewer, 'page.sales.manager_review')));
	$settlement = $showReceipts ? app(\App\Services\InvoiceChequeSettlement::class)->summary($invoice) : null;
	$deferredReceipt = $showReceipts && !($customerReadOnly ?? false) && $workflow && isset($invoice->preinvoiceOrder->sales_terms['deferred_receipts'])
		? \App\Services\SalesWorkflow\DeferredReceipts::details($invoice) : null;
	$display = static fn ($value) => ($workflow || $settlement) ? \App\Support\SalesActivityFormat::fa($value) : $value;
	$itemCount = number_format((int) $invoice->items->sum('quantity'));
	$rial = fn($v) => $display(number_format((int) $v, 0, '.', ($workflow || $settlement) ? '٬' : ',')) . ' ریال';
	$statusFa = fn($s) => $statusLabels[$s] ?? ($s ?: '—');
	$badgeStatus = fn($s) => match($s){
	  'shipped' => 'text-bg-success', 'ready_to_ship' => 'text-bg-info', 'pending_finance_reapproval' => 'text-bg-warning',
	  'not_shipped' => 'invoice-cancelled-badge', default => 'text-bg-primary'
	};
	$receivable = $invoice->net_receivable ?? $invoice->total;
	$paymentText = $paidTotal > $receivable ? 'مازاد پرداخت' : ($remainingAmount === 0 ? 'تسویه‌شده' : ($paidTotal > 0 ? 'پرداخت ناقص' : 'پرداخت‌نشده'));
	$accountAllocation = $showReceipts ? $invoice->account_allocation : 0;
	$paymentBadge = $paidTotal > $receivable ? 'text-bg-success' : ($remainingAmount === 0 ? 'text-bg-success' : ($paidTotal > 0 ? 'text-bg-warning' : 'text-bg-secondary'));
	$itemsTotal = (int) $invoice->items->sum(fn($item) => max(((int)$item->quantity * (int)$item->price) - (int)($item->line_discount_amount ?? 0), 0));
	$hasZeroPrice = $invoice->items->contains(fn($item) => (int)$item->quantity > 0 && (int)$item->price <= 0);
	$canonicalTotals = \App\Support\SalesDocumentTotals::fromDocument($invoice);
	$hasMismatch = abs((int)$invoice->total - (int)$canonicalTotals['grand_total']) > 1;
	$freight = $workflow ? $invoice->dispatchFreightAmount() : 0;
	$net = $canonicalTotals['subtotal_after_discount'] + $canonicalTotals['shipping'] - $freight;
	$terms = $workflow ? $invoice->preinvoiceOrder->sales_terms : [];
	$plan = $terms['plan'] ?? null;
	$adjustment = $terms['dispatch_adjustment'] ?? null;
	$pendingReview = $workflow && $invoice->status === \App\Models\Invoice::STATUS_PENDING_FINANCE_REAPPROVAL;
	$amountMatches = $workflow && $canonicalTotals['grand_total'] === (int) $invoice->total;
	$adjusted = $amountMatches && ($adjustment['total'] ?? null) === (int) $invoice->total - $freight
		&& ($adjustment['net'] ?? null) === $net && ($adjustment['increase'] ?? null) === (int) $invoice->sales_increase
		&& is_int($adjustment['open_amount'] ?? null) && $adjustment['open_amount'] >= 0
		&& $adjustment['open_amount'] <= min($adjustment['total'], $plan['open_amount'] ?? 0);
	$planMatches = $amountMatches && $adjustment === null
		&& ($plan['net'] ?? null) === $net
		&& SalesWorkflow::hasMatchingSchedule($plan, $canonicalTotals['grand_total'] - $freight);
	$openAtIssue = $planMatches ? ($plan['open_amount'] ?? 0) : 0;
	if ($settlement) {
		if ($settlement['outstanding'] === null || isset($settlement['totals']['unknown']) || isset($settlement['totals']['bounced'])) {
			$paymentText = isset($settlement['totals']['bounced']) ? 'چک برگشتی' : 'نیازمند بررسی مالی';
			$paymentBadge = 'text-bg-warning';
		} elseif (isset($settlement['totals']['legacy_unknown'])) {
			$paymentText = $settlement['uncovered'] > 0 ? 'پرداخت ناقص · سابقهٔ چک' : 'سابقهٔ چک · وصول نامشخص';
			$paymentBadge = 'text-bg-secondary';
		} elseif ($settlement['unconfirmed'] > 0) {
			$paymentText = $settlement['uncovered'] > 0 ? 'پرداخت ناقص و چک باز' : 'در انتظار وصول چک';
			$paymentBadge = 'text-bg-info';
		} elseif ($settlement['outstanding'] === 0) {
			$paymentText = 'تسویه‌شده';
			$paymentBadge = 'text-bg-success';
		}
	}

  $removedReasonLabels = [
      'physical_shortage' => 'کسری فیزیکی',
      'customer_cancelled' => 'انصراف مشتری',
      'wrong_item' => 'کالای اشتباه',
      'warehouse_correction' => 'اصلاح انبار',
      'replacement' => 'جایگزینی کالا',
      'invoice_correction' => 'اصلاح فاکتور',
      'other' => 'سایر',
  ];
  $removedItems = collect();
  $currentItemRevisionHistory = collect();
  if (
      \Illuminate\Support\Facades\Schema::hasTable('invoice_collection_revisions')
      && \Illuminate\Support\Facades\Schema::hasTable('invoice_collection_revision_items')
  ) {
      $changerNameColumn = \Illuminate\Support\Facades\DB::raw(\App\Support\ArchivedUsers::nameSql('changer.id', 'changer.name').' AS changed_by_name');
      $baseRevisionQuery = \Illuminate\Support\Facades\DB::table('invoice_collection_revision_items as revision_item')
          ->join('invoice_collection_revisions as revision', 'revision.id', '=', 'revision_item.invoice_collection_revision_id')
          ->leftJoin('users as changer', 'changer.id', '=', 'revision.changed_by')
          ->where('revision.invoice_id', $invoice->id);

      $removedItems = (clone $baseRevisionQuery)
          ->where('revision_item.change_type', 'removed')
          ->select([
              'revision_item.id',
              'revision_item.product_id',
              'revision_item.product_variant_id',
              'revision_item.product_name_snapshot',
              'revision_item.variant_name_snapshot',
              'revision_item.sku_snapshot',
              'revision_item.old_quantity',
              'revision_item.old_price',
              'revision_item.old_discount',
              'revision_item.old_line_total',
              'revision.revision_number',
              'revision.reason_type',
              'revision.reason_note',
              'revision.changed_by',
              'revision.created_at as changed_at',
              $changerNameColumn,
          ])
          ->orderBy('revision.revision_number')
          ->orderBy('revision_item.id')
          ->get();

      $currentItemRevisionHistory = (clone $baseRevisionQuery)
          ->whereNotNull('revision_item.invoice_item_id')
          ->whereIn('revision_item.change_type', ['added', 'multiple_changes'])
          ->select([
              'revision_item.id',
              'revision_item.invoice_item_id',
              'revision_item.change_type',
              'revision_item.old_quantity',
              'revision_item.new_quantity',
              'revision_item.old_price',
              'revision_item.new_price',
              'revision_item.old_discount',
              'revision_item.new_discount',
              'revision_item.old_line_total',
              'revision_item.new_line_total',
              'revision.revision_number',
              'revision.reason_type',
              'revision.reason_note',
              'revision.changed_by',
              'revision.created_at as changed_at',
              $changerNameColumn,
          ])
          ->orderBy('revision.revision_number')
          ->orderBy('revision_item.id')
          ->get()
          ->groupBy('invoice_item_id');
  }
@endphp
@section('title', 'مشاهدهٔ فاکتور فروش')
@section('content')
	<style>
		.invoice-page{background:#f8fbff}.invoice-card{border:1px solid #dbeafe;border-radius:16px;box-shadow:0 8px 24px rgba(30,64,175,.06)}.invoice-card .card-header{background:#eff6ff;border-bottom:1px solid #dbeafe;font-weight:700;color:#1e3a8a}.info-label{font-size:.78rem;color:#64748b}.info-value{font-weight:700;color:#0f172a}.money-row{display:flex;justify-content:space-between;border-bottom:1px dashed #dbeafe;padding:.45rem 0}.table thead th{background:#eff6ff;color:#1e3a8a}.readonly-note{background:#f8fafc;border:1px solid #e2e8f0;border-radius:12px;padding:.75rem}.removed-history-row td{background:#f8fafc!important;color:#94a3b8!important}.removed-history-row .removed-history-text{text-decoration:line-through}.removed-history-badge,.revision-added-badge,.revision-changed-badge{display:inline-flex;border-radius:999px;padding:3px 8px;font-size:.7rem;font-weight:900;white-space:nowrap}.removed-history-badge{border:1px solid #fecaca;background:#fef2f2;color:#991b1b}.revision-added-row td{background:#f0fdf4!important}.revision-changed-row td{background:#fffbeb!important}.revision-added-badge{border:1px solid #bbf7d0;background:#dcfce7;color:#166534}.revision-changed-badge{border:1px solid #fde68a;background:#fef3c7;color:#92400e}.removed-history-meta,.revision-meta{display:block;color:#64748b;font-size:.68rem;margin-top:4px;line-height:1.7}.revision-old{color:#94a3b8;text-decoration:line-through}.revision-arrow{color:#64748b;font-size:.75rem;margin:0 3px}
	</style>
	<link rel="stylesheet" href="{{ asset('css/preinvoice-detail.css') }}?v=20261007">
    <link rel="stylesheet" href="{{ asset('css/invoice-detail.css') }}?v=20261220">
    <div class="container py-4 invoice-page pd-page invoice-detail">
		<div class="pd-header">
			<div>
				<h3 class="mb-1">فاکتور شماره {{ $display($invoice->uuid) }}</h3>
				<div class="d-flex gap-2 flex-wrap">
					<span class="badge {{ $badgeStatus($invoice->status) }}">{{ $isCancelled ? 'لغوشده' : $statusFa($invoice->status) }}</span>
					@if(!$isCancelled && $showReceipts)<span class="badge {{ $paymentBadge }}">{{ $paymentText }}</span>@endif
					@if($deferredReceipt)<span class="badge text-bg-warning">در انتظار تکمیل دریافت‌ها · پیگیری <bdi dir="ltr">{{ \App\Support\SalesActivityFormat::date($deferredReceipt['follow_up_date']) }}</bdi></span>@endif
					@if($showReceipts && ($openAtIssue || ($adjusted && $adjustment['open_amount'])))<span class="badge text-bg-warning">فروش حساب‌باز</span>@endif
				</div>
			</div>
			<div class="pd-actions">
                @if($canRegisterPayments)<button type="button" class="pd-button" data-bs-toggle="modal" data-bs-target="#showPaymentModal">افزودن پرداخت</button>@endif
                @if($showReceipts)<button type="button" class="pd-button" data-pd-history>مشاهدهٔ سوابق <span>{{ $display($timeline->count()) }}</span></button>@endif
				<a class="btn btn-outline-secondary" href="{{ $backUrl }}">بازگشت</a>
				@if($canPrintInvoice)<a class="btn btn-outline-dark" href="{{ $printUrl ?? route('invoices.print', $invoice->uuid) }}" target="_blank" rel="noopener">چاپ فاکتور</a>@endif
				@if($canEditInvoice)<a class="btn btn-primary" href="{{ route('invoices.edit', $invoice->uuid) }}">ویرایش فاکتور</a>@endif
			</div>
		</div>

		@if($isCancelled)
			<section class="invoice-cancellation" aria-label="اطلاعات لغو فاکتور">
				<strong>این فاکتور لغو شده و فقط برای سوابق مالی و انبار نگهداری می‌شود.</strong>
				@if($canViewArchive ?? false)
					<dl>
						<div><dt>تاریخ لغو</dt><dd><bdi dir="ltr">{{ $display($cancelledAt ? Jalalian::fromDateTime($cancelledAt)->format('Y/m/d H:i') : '—') }}</bdi></dd></div>
						<div><dt>لغوکننده</dt><dd>{{ $invoice->canceller?->name ?? $invoice->statusChangedByUser?->name ?? '—' }}</dd></div>
						<div><dt>علت لغو</dt><dd>{{ $invoice->cancellation_reason ?: 'ثبت نشده' }}</dd></div>
						@if(filled($invoice->cancellation_note))
							<div><dt>توضیحات</dt><dd>{{ $invoice->cancellation_note }}</dd></div>
						@endif
					</dl>
				@endif
			</section>
		@endif

		@if($hasZeroPrice || $hasMismatch || in_array((string)$invoice->status, ['pending_warehouse_approval','checking_discrepancy','packing'], true))
			<div class="alert alert-warning invoice-card"><strong>هشدارها:</strong>
				@if($hasZeroPrice)<span class="badge text-bg-danger">اقلام با قیمت صفر</span>@endif
				@if($hasMismatch)<span class="badge text-bg-warning">مغایرت مبلغ اقلام و فاکتور</span>@endif
				@if(in_array((string)$invoice->status, ['pending_warehouse_approval','checking_discrepancy','packing'], true))<span class="badge text-bg-secondary">وضعیت legacy</span>@endif
			</div>
		@endif

		<div class="row g-3">
			<div class="col-lg-6"><div class="card invoice-card h-100"><div class="card-header">خلاصه فاکتور</div><div class="card-body row g-3">
						@foreach([['مشتری',$invoice->customer_name ?: $invoice->customer?->display_name],['موبایل',$invoice->customer_mobile ?: $invoice->customer?->mobile],['آدرس مشتری',$invoice->display_customer_address],['کد مشتری',$invoice->customer?->crm_customer_id ?: $invoice->customer_id],['فروشنده',$invoice->sellerDisplayName()],['تاریخ صدور',$invoice->display_document_date ? Jalalian::fromDateTime($invoice->display_document_date)->format('Y/m/d H:i') : '—'],['پیش‌فاکتور مرتبط',$invoice->preinvoiceOrder?->uuid],['وضعیت فعلی',$isCancelled ? 'لغوشده' : $statusFa($invoice->status)],($isCancelled || !$showReceipts) ? ['تعداد کل اقلام',$itemCount.' عدد'] : ['وضعیت پرداخت',$paymentText]] as [$label,$value])
							<div class="col-sm-6">
								<div class="info-label">{{ $label }}</div>
								<div class="info-value">{{ $display($value ?: '—') }}</div>
								@if($label === 'فروشنده' && ($siteResponsible = $invoice->siteResponsibleName()))
									<small class="d-block text-muted">مسئول {{ $siteResponsible }}</small>
								@endif
							</div>
						@endforeach
					</div></div></div>
			<div class="col-lg-6"><div class="card invoice-card h-100"><div class="card-header">مالی</div><div class="card-body">
					@if($workflow)
						<div class="money-row"><span>مبلغ کل قبل از تخفیف</span><strong>{{ $rial($canonicalTotals['subtotal_before_discount']) }}</strong></div>
						<div class="money-row"><span>تخفیف کل فاکتور</span><strong>{{ $rial($canonicalTotals['total_discount']) }}</strong></div>
						@if($canonicalTotals['shipping'] > 0)
							<div class="money-row"><span>هزینهٔ ارسال و بسته‌بندی</span><strong>{{ $rial($canonicalTotals['shipping']) }}</strong></div>
						@endif
						@if(!empty($canonicalTotals['sales_increase']) || ($planMatches && !empty($plan['cheques'])))
							<div class="money-row"><span>کارمزد فروش اقساطی @if(($planMatches || $adjusted) && !empty($terms['spread_fee']) && !empty($canonicalTotals['sales_increase']))<small>‌(سرشکن در چاپ مشتری)</small>@endif</span><strong>{{ $rial($canonicalTotals['sales_increase'] ?? 0) }}</strong></div>
						@endif
						<div class="money-row"><span>مبلغ نهایی فاکتور</span><strong>{{ $rial($invoice->total) }}</strong></div>
					@else
						<div class="money-row"><span>جمع جزء</span><strong>{{ $rial($invoice->subtotal ?? $itemsTotal) }}</strong></div>
						<div class="money-row"><span>تخفیف</span><strong>{{ $rial($invoice->discount_amount ?? 0) }}</strong></div>
						<div class="money-row"><span>هزینه ارسال</span><strong>{{ $rial($invoice->shipped_at && $invoice->dispatchReceipt ? $invoice->shipping_price : ($invoice->shipping_cost ?? $invoice->shippingMethod?->price ?? 0)) }}</strong></div>
						<div class="money-row"><span>مبلغ کل</span><strong>{{ $rial($invoice->total) }}</strong></div>
					@endif
					@if($showReceipts)
						@if($invoice->approved_ledger_amount !== null && $invoice->approved_ledger_amount !== (int) $invoice->total)<div class="money-row"><span>مبلغ مصوب قبلی (تغییر در انتظار تأیید)</span><strong>{{ $rial($invoice->approved_ledger_amount) }}</strong></div>@endif
                        @if($accountAllocation > 0)<div class="money-row"><span>{{ $invoice->customer_credit_amount > 0 ? 'از بستانکاری مشتری' : 'تخصیص از حساب مشتری (غیر نقدی)' }}</span><strong>{{ $rial($accountAllocation) }}</strong></div>@endif
                        @if($invoice->applied_return_amount > 0)<div class="money-row"><span>برگشت قطعی از فروش</span><strong>{{ $rial($invoice->applied_return_amount) }}</strong></div>@endif
                        <div class="money-row"><span>دریافت‌های ثبت‌شده برای فاکتور</span><strong class="text-success">{{ $rial($paidTotal - $accountAllocation) }}</strong></div>
                        @if($showPaymentActions && ($receiptCredit = $invoice->creditIncludedInReceipts()) > 0)
                            <small class="d-block text-muted py-2">
                                @if($invoice->customer_credit_amount > 0)
                                    از مجموع {{ $rial($receiptCredit + $invoice->customer_credit_amount) }} بستانکاری استفاده‌شده، {{ $rial($receiptCredit) }} در دریافت‌های بالا محاسبه شده است.
                                @else
                                    {{ $rial($receiptCredit) }} از دریافت‌های بالا مربوط به بستانکاری قبلی مشتری است.
                                @endif
                            </small>
                        @endif
						@unless($isCancelled)
							<div class="money-row border-0"><span>{{ $settlement ? 'مانده بدون پوشش' : 'مانده' }}</span><strong class="{{ $remainingAmount > 0 ? 'text-danger' : 'text-success' }}">{{ $settlement && $settlement['uncovered'] === null ? 'نامشخص' : $rial($remainingAmount) }}</strong></div>
							@if($paidTotal > $receivable)<div class="money-row border-0"><span>مازاد پرداخت فاکتور</span><strong class="text-success">{{ $rial($paidTotal - $receivable) }}</strong></div>@endif
						@endunless
					@endif
					</div></div></div>
		</div>

		@if($settlement)
			@include('invoices.partials.cheque-settlement')
		@endif

		<div class="card invoice-card mt-3"><div class="card-header">اقلام فاکتور</div><div class="table-responsive"><table class="table align-middle mb-0"><thead><tr><th>محصول</th><th>تنوع/مدل</th><th>کد کالا</th><th>تعداد</th><th>قیمت واحد</th>@unless($workflow)<th>تخفیف ردیف</th>@endunless<th>جمع</th></tr></thead><tbody>
					@foreach($invoice->items as $item)
						@php
							$itemRevisions = $currentItemRevisionHistory->get($item->id, collect());
							$latestRevision = $itemRevisions->last();
							$addedRevision = $itemRevisions->firstWhere('change_type', 'added');
							$isChangedRevision = $latestRevision && $latestRevision->change_type === 'multiple_changes';
							$revisionReason = $latestRevision ? ($removedReasonLabels[$latestRevision->reason_type] ?? ($latestRevision->reason_type ?: 'اصلاح فاکتور')) : null;
							$revisionAt = $latestRevision?->changed_at ? \Morilog\Jalali\Jalalian::fromDateTime(\Illuminate\Support\Carbon::parse($latestRevision->changed_at))->format('Y/m/d H:i') : null;
						@endphp
						<tr class="{{ $addedRevision ? 'revision-added-row' : ($isChangedRevision ? 'revision-changed-row' : '') }}">
							<td>
								{{ $display($item->product?->name ?? ('#'.$item->product_id)) }}
								<span class="badge bg-info-subtle text-info-emphasis">{{ \App\Services\SalesWarehouseSource::label($item->source_warehouse_id) }}</span>
                                @include('partials.bundle-contents', ['productIsBundle' => $item->product?->is_bundle, 'snapshot' => $item->bundle_components_snapshot, 'variantId' => $item->variant_id, 'productId' => $item->product_id, 'bundleQuantity' => $item->quantity])

								@if($addedRevision)<span class="revision-meta"><span class="revision-added-badge">اضافه‌شده به فاکتور</span> · اصلاح #{{ $display($addedRevision->revision_number) }}</span>@endif
								@if($isChangedRevision)<span class="revision-meta"><span class="revision-changed-badge">ویرایش‌شده</span> · اصلاح #{{ $display($latestRevision->revision_number) }} · {{ $revisionReason }} · {{ $latestRevision->changed_by_name ?: ('کاربر #'.$latestRevision->changed_by) }} · {{ $display($revisionAt) }}</span>@endif
							</td>
							<td>{{ $display($item->variant?->variant_name ?? $item->variant?->name ?? '—') }}</td>
							<td>{{ $display($item->variant?->sku ?? $item->variant?->variant_code ?? $item->product?->sku ?? '—') }}</td>
							<td>
								@if($isChangedRevision && $latestRevision->old_quantity !== null && (int)$latestRevision->old_quantity !== (int)$latestRevision->new_quantity)<span class="revision-old">{{ $display(number_format((int)$latestRevision->old_quantity)) }}</span><span class="revision-arrow">←</span>@endif
								{{ $display(number_format((int)$item->quantity)) }}
							</td>
							<td>
								@if($isChangedRevision && $latestRevision->old_price !== null && (int)$latestRevision->old_price !== (int)$latestRevision->new_price)<span class="revision-old">{{ $rial($latestRevision->old_price) }}</span><span class="revision-arrow">←</span>@endif
								{{ $rial($item->price) }}
							</td>
							@unless($workflow)
							<td>
								@if($isChangedRevision && $latestRevision->old_discount !== null && (int)$latestRevision->old_discount !== (int)$latestRevision->new_discount)<span class="revision-old">{{ $rial($latestRevision->old_discount) }}</span><span class="revision-arrow">←</span>@endif
								{{ $rial($item->line_discount_amount ?? 0) }}
							</td>
							@endunless
							<td>
								@if($isChangedRevision && $latestRevision->old_line_total !== null && (int)$latestRevision->old_line_total !== (int)$latestRevision->new_line_total)<span class="revision-old">{{ $rial($latestRevision->old_line_total) }}</span><span class="revision-arrow">←</span>@endif
								{{ $rial($item->line_total ?? (((int)$item->quantity * (int)$item->price) - (int)($item->line_discount_amount ?? 0))) }}
							</td>
						</tr>
					@endforeach
					@foreach($removedItems as $removed)
						@php
							$removedReason = $removedReasonLabels[$removed->reason_type] ?? ($removed->reason_type ?: 'اصلاح انبار');
							$removedAt = $removed->changed_at ? \Morilog\Jalali\Jalalian::fromDateTime(\Illuminate\Support\Carbon::parse($removed->changed_at))->format('Y/m/d H:i') : '—';
						@endphp
						<tr class="removed-history-row">
							<td><span class="removed-history-text">{{ $display($removed->product_name_snapshot ?: '#'.$removed->product_id) }}</span><span class="removed-history-meta"><span class="removed-history-badge">حذف‌شده از فاکتور</span> · اصلاح #{{ $display($removed->revision_number) }}</span></td>
							<td><span class="removed-history-text">{{ $display($removed->variant_name_snapshot ?: '—') }}</span></td>
							<td dir="ltr"><span class="removed-history-text">{{ $display($removed->sku_snapshot ?: '—') }}</span></td>
							<td>{{ $display(number_format((int)($removed->old_quantity ?? 0))) }} ← ۰</td>
							<td>{{ $rial($removed->old_price ?? 0) }}</td>
							@unless($workflow)<td>{{ $rial($removed->old_discount ?? 0) }}</td>@endunless
							<td>{{ $rial($removed->old_line_total ?? 0) }}<span class="removed-history-meta">{{ $removedReason }} · {{ $removed->changed_by_name ?: ('کاربر #'.$removed->changed_by) }} · {{ $display($removedAt) }}</span></td>
						</tr>
					@endforeach
					@if($invoice->items->isEmpty() && $removedItems->isEmpty())<tr><td colspan="{{ $workflow ? 6 : 7 }}" class="text-center text-muted py-4">قلمی ثبت نشده است.</td></tr>@endif
					</tbody></table></div></div>


		@if($showReceipts)
		<div class="card invoice-card mt-3">
			<div class="card-header">پرداخت‌ها</div>
			@if($workflow)
				<div class="card-body border-bottom">
					@if($pendingReview)
						<strong>در انتظار بررسی مجدد مالی</strong>
						@if($canReviewDiscrepancy && isset($terms['review_request']))
							<a class="btn btn-sm btn-outline-primary mx-2" href="{{ route('finance.invoices.discrepancy', $invoice->uuid) }}">بررسی مغایرت</a>
						@endif
					@elseif($adjusted)
						<strong>آخرین تأیید مالی</strong>
						<span class="d-inline-block mx-2">{{ $freight > 0 ? 'مبلغ مصوب پیش از کرایه' : 'مبلغ مصوب' }} {{ $rial($adjustment['total']) }}</span>
						@if(!empty($plan['open_amount']))
							<span class="d-inline-block">حساب‌باز مصوب {{ $rial($adjustment['open_amount']) }}</span>
						@endif
					@elseif($planMatches)
						<strong>توافق مدیر فروش هنگام صدور</strong>
						@if($freight > 0)<span class="d-inline-block mx-2">مبلغ مصوب پیش از کرایه {{ $rial($plan['total']) }}</span>@endif
						@if($openAtIssue)
							<span class="d-inline-block mx-2">مبلغ حساب‌باز هنگام صدور {{ $rial($openAtIssue) }}</span>
						@endif
						@if(!$openAtIssue || $plan['cash'])
							<span class="d-inline-block mx-2">نقدی {{ $rial($plan['cash']) }}</span>
						@endif
						@if(!empty($plan['cheques']))
							<span class="d-inline-block">{{ $display(count($plan['cheques'])) }} چک به مبلغ {{ $rial(array_sum(array_column($plan['cheques'], 'amount'))) }} در مجموع</span>
							@if(isset($plan['rate']))<span class="d-inline-block mx-2">نرخ ماهانه {{ $display($plan['rate']) }}٪</span>@endif
							<details class="mt-2">
								<summary>سررسید و مبالغ توافق‌شده</summary>
								@foreach($plan['cheques'] as $agreed)
									<div class="money-row"><bdi>{{ $display($agreed['due_date']) }}</bdi><strong>{{ $rial($agreed['amount']) }}</strong></div>
								@endforeach
							</details>
						@endif
					@else
						<div class="text-danger">توافق اولیه با مبالغ فعلی فاکتور مطابقت ندارد. سوابق تغییرات و دریافت‌های ثبت‌شده را بررسی کنید.</div>
					@endif
				</div>
			@endif
			<div class="table-responsive">
				<table class="table table-sm align-middle mb-0">
					<thead><tr><th>روش</th><th>مبلغ</th><th>تاریخ</th><th>ثبت‌کننده</th><th>توضیحات</th>@if($showPaymentActions)<th>عملیات</th>@endif</tr></thead>
					<tbody>
					@forelse($invoice->appliedPayments() as $payment)
						<tr>
							<td>{{ match($payment->method){ 'cash' => 'نقدی', 'cheque' => 'چکی', 'card' => 'کارت', 'bank_transfer' => 'حواله بانکی', 'online' => 'آنلاین', 'wallet' => 'کیف پول', default => ($payment->method ?: 'نامشخص') } }}</td>
							<td>{{ $rial($payment->invoiceShare()) }}
                                @if($payment->invoice_id === null && $canHandleFinanceActions)
                                    <div class="small text-muted">سهم از دریافت {{ $rial($payment->amount) }}</div>
                                @endif
                            </td>
							<td>{{ $display($payment->paid_at ? Jalalian::fromDateTime($payment->paid_at)->format('Y/m/d') : '—') }}</td>
							<td>{{ $payment->creator?->name ?? '—' }}</td>
							<td>
								@if($settlement && $payment->method === 'cheque')
									<a class="small" href="#invoice-cheques" onclick="document.getElementById('invoice-cheques').open=true">جزئیات چک</a>
								@elseif(($workflow || $payment->invoice_id === null) && $payment->method === 'cheque' && ($cheque = $payment->cheque))
									<div>سررسید <bdi>{{ $display($cheque->due_date ? Jalalian::fromDateTime($cheque->due_date)->format('Y/m/d') : '—') }}</bdi>
										@if($canHandleFinanceActions)
											· {{ $cheque->bank_name }} · شماره <bdi>{{ $display($cheque->cheque_number) }}</bdi>
										@endif
									</div>
								@endif
								@if($payment->note || !$settlement || $payment->method !== 'cheque'){{ $display($payment->note ?: '—') }}@endif
							</td>
							@if($showPaymentActions)<td>@include('payments.manage-link', ['payment' => $payment])</td>@endif
						</tr>
					@empty
						<tr><td colspan="{{ $showPaymentActions ? 6 : 5 }}" class="text-center text-muted py-3">پرداختی ثبت نشده است.</td></tr>
					@endforelse
					</tbody>
				</table>
			</div>
		</div>

		@endif
		@if(!$workflow && $invoice->status === \App\Models\Invoice::STATUS_PENDING_FINANCE_REAPPROVAL && ($canReapprove || $canCancelInvoice))
			<div class="card invoice-card mt-3">
				<div class="card-header">عملیات مالی</div>
				<div class="card-body d-flex gap-2 flex-wrap justify-content-end">
					@if($canReapprove)
						<form method="POST" action="{{ route('finance.invoices.reapprove', $invoice->uuid) }}" data-guard-submit>
							@csrf
							<button class="btn btn-success">{{ $invoice->shipped_at ? 'تأیید اصلاحات بدون ارسال مجدد' : 'تأیید مالی و ارسال به صف ارسال' }}</button>
						</form>
					@endif
					@if($canCancelInvoice)
						<button class="btn btn-outline-danger" data-bs-toggle="modal" data-bs-target="#cancelReapprovalInvoiceModal">لغو فاکتور</button>
					@endif
				</div>
			</div>
		@endif

		<div class="row g-3 mt-1">
			<div class="col-lg-6"><div class="card invoice-card h-100"><div class="card-header">ارسال</div><div class="card-body">
						@if($invoice->shipping_status || $invoice->shipped_at || $invoice->shippingMethod || $invoice->shipping_note)
							<div class="row g-3"><div class="col-sm-6"><div class="info-label">روش ارسال</div><div class="info-value">{{ $invoice->dispatchReceipt?->method_name ?? $invoice->dispatchShippingMethod?->name ?? $invoice->shippingMethod?->name ?? '—' }}</div></div><div class="col-sm-6"><div class="info-label">زمان ارسال</div><div class="info-value">{{ $display($invoice->shipped_at ? Jalalian::fromDateTime($invoice->shipped_at)->format('Y/m/d H:i') : '—') }}</div></div><div class="col-sm-6"><div class="info-label">ارسال‌کننده</div><div class="info-value">{{ $invoice->shippedBy?->name ?? '—' }}</div></div><div class="col-12"><div class="info-label">توضیح ارسال</div><div class="info-value">{{ $display($invoice->shipping_note ?: '—') }}</div></div></div>
						@else <div class="text-muted">اطلاعات ارسال هنوز ثبت نشده است.</div>@endif
					</div></div></div>
			<div class="col-lg-6"><div class="card invoice-card h-100"><div class="card-header">یادداشت‌ها (فقط خواندنی)</div><div class="card-body vstack gap-2">
						@forelse($invoice->notes as $note)<div class="readonly-note"><div>{{ $display($note->body ?? $note->note) }}</div><div class="small text-muted mt-1">{{ $note->user?->name ?? '—' }} | {{ $display($note->created_at ? Jalalian::fromDateTime($note->created_at)->format('Y/m/d H:i') : '—') }}</div></div>@empty<div class="text-muted">یادداشتی ثبت نشده است.</div>@endforelse
					</div></div></div>
		</div>
	</div>

    @if($showReceipts)
    <div class="pd-page invoice-history-scope">
        <dialog class="pd-dialog" id="pd-history" aria-labelledby="invoice-history-title">
            <header><div><h2 id="invoice-history-title">سوابق فاکتور {{ $display($invoice->uuid) }}</h2><p>همهٔ سوابق ثبت‌شده، از جدیدترین عملیات</p></div><button type="button" class="pd-close" data-pd-close aria-label="بستن سوابق">×</button></header>
            <div class="pd-history-body">
                @forelse($timeline as $event)
                    <article class="pd-event">
                        <div class="pd-event-meta"><span>{{ $event['source'] }}</span><time>{{ $display($event['time'] ? Jalalian::fromDateTime($event['time'])->format('Y/m/d H:i') : '—') }}</time></div>
                        <h3>{{ $display($event['title']) }}</h3>
                        <p class="pd-actor">{{ $display($event['actor']) }}</p>
                        @if(filled($event['note'] ?? null))<p class="text-break mb-2" style="white-space:pre-line">{{ $display($event['note']) }}</p>@endif
                        @if($event['details'])<details><summary>جزئیات عملیات</summary><ul>@foreach($event['details'] as $line)<li>{{ $display($line) }}</li>@endforeach</ul></details>@endif
                    </article>
                @empty<p class="pd-empty">برای این فاکتور سابقه‌ای ثبت نشده است.</p>@endforelse
            </div>
        </dialog>
    </div>
    @endif
    <script src="{{ asset('js/preinvoice-detail.js') }}?v=20261007" defer></script>
    <script src="{{ asset('js/invoice-detail.js') }}?v=20261007" defer></script>

	@if($canRegisterPayments)
		@include('payments.entry-modal', ['paymentModalId' => 'showPaymentModal', 'paymentAction' => route('invoices.payments.store', $invoice->uuid), 'paymentRemaining' => $remainingAmount])
		@if($deferredReceipt)
			<script>
				document.addEventListener('DOMContentLoaded', () => {
					if (location.hash !== '#register-payment' || !window.bootstrap?.Modal) return;
					history.replaceState(history.state, '', location.pathname + location.search);
					bootstrap.Modal.getOrCreateInstance(document.getElementById('showPaymentModal')).show();
				});
			</script>
		@endif
	@endif
	@if(!$workflow && $invoice->status === \App\Models\Invoice::STATUS_PENDING_FINANCE_REAPPROVAL && $canCancelInvoice)
		<div class="modal fade" id="cancelReapprovalInvoiceModal" tabindex="-1" aria-hidden="true" dir="rtl">
			<div class="modal-dialog">
				<form method="POST" action="{{ route('invoices.cancel', $invoice->uuid) }}" class="modal-content" data-guard-submit>@csrf
					<div class="modal-header"><h5 class="modal-title text-danger">لغو فاکتور</h5>
						<button type="button" class="btn-close ms-0 me-auto" data-bs-dismiss="modal"></button>
					</div>
					<div class="modal-body"><label class="form-label">علت
					                                                  لغو</label><select name="note" class="form-select" required>
							<option value="درخواست مشتری">درخواست مشتری</option>
							<option value="مغایرت اقلام">مغایرت اقلام</option>
							<option value="مغایرت قیمت">مغایرت قیمت</option>
							<option value="ثبت اشتباه">ثبت اشتباه</option>
							<option value="عدم تأیید مالی">عدم تأیید مالی</option>
							<option value="سایر">سایر</option>
						</select>
						<div class="form-text">لغو از مسیر رسمی فاکتور انجام می‌شود و رکورد حذف نمی‌شود.</div>
					</div>
					<div class="modal-footer">
						<button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">انصراف</button>
						<button class="btn btn-danger">لغو فاکتور</button>
					</div>
				</form>
			</div>
		</div>
	@endif
	<script>
	document.querySelectorAll('[data-guard-submit]').forEach(f=>f.addEventListener('submit',()=>{const b=f.querySelector('button[type="submit"],button:not([type])');if(b){b.disabled=true;b.innerHTML='<span class="spinner-border spinner-border-sm"></span> در حال ارسال';}}));

	</script>

@endsection
