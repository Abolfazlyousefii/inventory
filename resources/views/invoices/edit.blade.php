@extends('layouts.app')
@php
	use Morilog\Jalali\Jalalian;
	$rial = fn($v) => number_format((int) $v) . ' ریال';
	$statusFa = fn($s) => $statusLabels[$s] ?? ($s ?: '—');
	$receivable = $invoice->net_receivable ?? $invoice->total;
	$paymentText = $paidTotal > $receivable ? 'پرداخت اضافه' : ($remainingAmount === 0 ? 'تسویه‌شده' : ($paidTotal > 0 ? 'پرداخت ناقص' : 'پرداخت‌نشده'));
	if ($invoice->site_account_allocation > 0) $paymentText = 'تخصیص از حساب مشتری';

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
@section('content')
	@if($canReassignSeller)
		<div id="invoice-seller-assignment" class="card card-body mb-3" style="scroll-margin-top: 6rem">
			<h2 class="h6">{{ $invoice->isUnassignedSiteSale() ? 'انتقال به فروشنده' : 'تغییر فروشنده' }}</h2>
			<p class="small text-muted mb-2">
				فاکتور <bdi>{{ $invoice->uuid }}</bdi> · {{ $invoice->customer_name ?: $invoice->customer?->display_name }} ·
				فروشندهٔ فعلی <strong>{{ $invoice->sellerDisplayName() ?? 'تعیین‌نشده' }}</strong>
				@if($invoice->external_order_id)
					· سفارش سایت <bdi>{{ $invoice->external_order_id }}</bdi>
					<span class="d-block mt-1">فقط این فاکتور منتقل می‌شود. مسئول مشتری و ماندهٔ حساب تغییر نمی‌کنند. پورسانت طبق ضوابط فروشندهٔ جدید بررسی می‌شود.</span>
				@endif
			</p>
			<form method="POST" action="{{ route('invoices.reassign-seller', $invoice->uuid) }}" class="row g-2 align-items-end" onsubmit="return confirm('تغییر فروشنده این فاکتور تأیید می‌شود؟')">@csrf
				@if($invoice->isUnassignedSiteSale())<input type="hidden" name="assign_site_sale" value="1">@endif
				<div class="col-md-4">
					<label class="form-label" for="invoice-target-seller">فروشندهٔ مقصد</label>
					<select class="form-select" id="invoice-target-seller" name="seller_id" required>
						<option value="">انتخاب کنید</option>
						@foreach($sellers as $seller)<option value="{{ $seller->id }}">{{ $seller->name }} (#{{ $seller->id }})</option>@endforeach
					</select>
				</div>
				<div class="col-md">
					<label class="form-label" for="invoice-seller-reason">دلیل تغییر</label>
					<input class="form-control" id="invoice-seller-reason" name="reason" maxlength="1000" required>
				</div>
				@if(!$invoice->external_order_id && $invoice->preinvoice_order_id)
					<input type="hidden" name="sync_preinvoice" value="0">
					<div class="col-md-auto"><label class="form-check"><input class="form-check-input" type="checkbox" name="sync_preinvoice" value="1" checked> تغییر پیش‌فاکتور مرتبط</label></div>
				@endif
				<div class="col-md-auto"><button type="submit" class="btn btn-primary">ثبت انتقال</button></div>
			</form>
			@error('seller_id')<div role="alert" class="text-danger mt-2">{{ $message }}</div>@enderror
			@error('reason')<div role="alert" class="text-danger mt-2">{{ $message }}</div>@enderror
		</div>
	@endif
	<style>
		.invoice-edit-page{--blue:#2563eb;--blue-soft:#eff6ff;--border:#dbeafe;--text:#0f172a;--muted:#64748b;max-width:100%;overflow-x:hidden;background:#f8fbff;font-size:.88rem;color:var(--text)}.invoice-edit-card{background:#fff;border:1px solid rgba(37,99,235,.12);border-radius:18px;box-shadow:0 12px 28px rgba(15,23,42,.05);overflow:hidden}.invoice-edit-card__head{background:#f8fbff;border-bottom:1px solid var(--border);padding:13px 16px;font-weight:900;color:#1e3a8a}.invoice-edit-actionbar{display:flex;flex-wrap:wrap;gap:8px;justify-content:flex-start;margin-bottom:16px}.invoice-edit-actionbar .btn{border-radius:12px;font-size:.8rem;font-weight:800;padding:8px 13px}.info-grid{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:.75rem}.info-box{background:#fff;border:1px solid #e2e8f0;border-radius:12px;padding:.75rem;min-width:0}.info-label{font-size:.76rem;color:var(--muted)}.info-value{font-weight:800;overflow-wrap:anywhere}.soft-table{width:100%;border-collapse:separate;border-spacing:0 6px}.soft-table th{font-size:.75rem;color:var(--muted);font-weight:800}.soft-table td{background:#fff;border-top:1px solid #eef2ff;border-bottom:1px solid #eef2ff;padding:.65rem}.soft-table td:first-child{border-right:1px solid #eef2ff;border-radius:0 12px 12px 0}.soft-table td:last-child{border-left:1px solid #eef2ff;border-radius:12px 0 0 12px}.table-responsive{overflow-x:auto}#invoiceItemsTable{min-width:760px}.modal{z-index:1060}.modal-backdrop{z-index:1055}.modal-content{border-radius:18px;border:0}.modal-body{overflow-x:hidden}.payment-segment .btn{border-radius:999px;font-weight:900}.notes-box{background:#f8fafc;border:1px solid #e2e8f0;border-radius:14px;padding:.75rem}.removed-history-row td{background:#f8fafc!important;color:#94a3b8!important}.removed-history-row .removed-history-text{text-decoration:line-through}.removed-history-badge,.revision-added-badge,.revision-changed-badge{display:inline-flex;border-radius:999px;padding:3px 8px;font-size:.7rem;font-weight:900;white-space:nowrap}.removed-history-badge{border:1px solid #fecaca;background:#fef2f2;color:#991b1b}.revision-added-row td{background:#f0fdf4!important;border-color:#bbf7d0!important}.revision-changed-row td{background:#fffbeb!important;border-color:#fde68a!important}.revision-added-badge{border:1px solid #bbf7d0;background:#dcfce7;color:#166534}.revision-changed-badge{border:1px solid #fde68a;background:#fef3c7;color:#92400e}.removed-history-meta,.revision-meta{display:block;color:#64748b;font-size:.68rem;margin-top:4px;line-height:1.7}.removed-history-lock{display:inline-flex;border:1px solid #e2e8f0;background:#fff;color:#64748b;border-radius:999px;padding:3px 7px;font-size:.68rem;font-weight:700}.revision-old{color:#94a3b8;text-decoration:line-through}.revision-arrow{color:#64748b;font-size:.75rem;margin:0 3px}@media(max-width:768px){.info-grid{grid-template-columns:1fr 1fr}.invoice-edit-actionbar .btn{flex:1 1 150px}.modal-dialog{max-width:calc(100% - 16px);margin:.5rem auto}}@media(max-width:576px){.info-grid{grid-template-columns:1fr}.soft-table{min-width:680px}#invoiceItemsTable{min-width:680px}}
	</style>
	<div class="container py-4 invoice-edit-page">
		<div class="d-flex justify-content-between align-items-start flex-wrap gap-2 mb-3">
			<div><h3 class="mb-1">ویرایش فاکتور {{ $invoice->uuid }}</h3><div class="text-muted">مدیریت اقلام، پرداخت‌ها و یادداشت‌های فاکتور</div></div>
		</div>

		@if(session('success'))<div class="alert alert-success">{{ session('success') }}</div>@endif
		@if(session('error'))<div class="alert alert-danger">{{ session('error') }}</div>@endif
		@if($errors->any())<div class="alert alert-danger"><ul class="mb-0">@foreach($errors->all() as $e)<li>{{ $e }}</li>@endforeach</ul></div>@endif

		<div class="invoice-edit-actionbar">
			<a class="btn btn-outline-secondary" href="{{ route('invoices.show', $invoice->uuid) }}">بازگشت به مشاهده</a>
			<a class="btn btn-outline-success" href="{{ route('invoices.print', $invoice->uuid) }}" target="_blank">چاپ فاکتور</a>
			<button type="button" class="btn btn-success" data-bs-toggle="modal" data-bs-target="#paymentModal" @disabled(!$canRegisterPayments || $remainingAmount <= 0)>افزودن پرداخت</button>
			<button type="button" class="btn btn-outline-primary" data-bs-toggle="modal" data-bs-target="#noteModal">افزودن یادداشت</button>
		</div>

		<div class="invoice-edit-card mb-3"><div class="invoice-edit-card__head">خلاصه فاکتور</div><div class="card-body"><div class="info-grid">
					@foreach([['شماره فاکتور',$invoice->uuid],['مشتری',$invoice->customer_name ?: $invoice->customer?->display_name],['موبایل',$invoice->customer_mobile ?: $invoice->customer?->mobile],['فروشنده',$invoice->sellerDisplayName()],['تاریخ صدور',$invoice->display_document_date ? Jalalian::fromDateTime($invoice->display_document_date)->format('Y/m/d H:i') : '—'],['وضعیت فعلی',$statusFa($invoice->status)],['مبلغ کل',$rial($invoice->total)],['دریافت ثبت‌شده',$rial($paidTotal)],['تخصیص حساب مشتری',$rial($invoice->site_account_allocation)],['مبلغ مصوب قبلی',$invoice->approved_ledger_amount === null ? 'نیازمند بررسی' : $rial($invoice->approved_ledger_amount)],...($invoice->applied_return_amount > 0 ? [['برگشت قطعی از فروش',$rial($invoice->applied_return_amount)]] : []),['مانده',$rial($remainingAmount)],['وضعیت پرداخت',$paymentText]] as [$label,$value])
						<div class="info-box"><div class="info-label">{{ $label }}</div><div class="info-value">{{ $value ?: '—' }}</div></div>
					@endforeach
				</div></div></div>

		<div class="invoice-edit-card mb-3">
			<form method="POST" action="{{ route('invoices.update', $invoice->uuid) }}" id="items-editor">
				@csrf @method('PUT')
				<input type="hidden" name="items_payload" id="financeItemsPayload">
				<input type="hidden" name="items_payload_count" id="financeItemsPayloadCount">
				<div class="invoice-edit-card__head d-flex justify-content-between align-items-center gap-2 flex-wrap">
					<span>اقلام فاکتور</span>
					<button type="button" class="btn btn-sm btn-primary" data-bs-toggle="modal" data-bs-target="#addInvoiceItemModal" @disabled(!$canEditItemsWithCollectionFlow)>+ افزودن کالا</button>
				</div>
				<div class="card-body">
					<div id="addItemNotice" class="alert alert-info d-none">کالا به جدول اضافه شد. برای اعمال نهایی، «ذخیره تغییرات فاکتور» را بزنید.</div>
					@unless($canEditItemsWithCollectionFlow)
						<div class="alert alert-warning">{{ $invoice->status === \App\Models\Invoice::STATUS_SHIPPED
							? 'فاکتور ارسال‌شده قابل تغییر اقلام نیست.'
							: 'شرایط فروش به تأیید مالی رسیده است. تغییر اقلام به بررسی مجدد مالی نیاز دارد.' }}</div>
					@endunless
					<div class="table-responsive"><table class="soft-table" id="invoiceItemsTable"><thead><tr><th>محصول</th><th>تنوع / مدل</th><th>کد کالا</th><th>تعداد</th><th>قیمت واحد</th><th>تخفیف واحد (ریال)</th><th>جمع ردیف</th><th>عملیات حذف</th></tr></thead><tbody id="invoiceItemsBody">
							@foreach($invoice->items as $it)
								@php
									$itemRevisions = $currentItemRevisionHistory->get($it->id, collect());
									$latestRevision = $itemRevisions->last();
									$addedRevision = $itemRevisions->firstWhere('change_type', 'added');
									$isChangedRevision = $latestRevision && $latestRevision->change_type === 'multiple_changes';
									$revisionReason = $latestRevision ? ($removedReasonLabels[$latestRevision->reason_type] ?? ($latestRevision->reason_type ?: 'اصلاح فاکتور')) : null;
									$revisionAt = $latestRevision?->changed_at ? \Morilog\Jalali\Jalalian::fromDateTime(\Illuminate\Support\Carbon::parse($latestRevision->changed_at))->format('Y/m/d H:i') : null;
								@endphp
								<tr class="{{ $addedRevision ? 'revision-added-row' : ($isChangedRevision ? 'revision-changed-row' : '') }}" data-variant-id="{{ $it->variant_id }}">
									<td>
										{{ $it->product?->name ?? '#'.$it->product_id }}
										<span class="badge bg-info-subtle text-info-emphasis">{{ \App\Services\SalesWarehouseSource::label($it->source_warehouse_id) }}</span>
										<input type="hidden" name="items[{{ $loop->index }}][id]" value="{{ $it->id }}">
										<input type="hidden" name="items[{{ $loop->index }}][product_id]" value="{{ $it->product_id }}">
										@if($addedRevision)<span class="revision-meta"><span class="revision-added-badge">اضافه‌شده به فاکتور</span> · اصلاح #{{ $addedRevision->revision_number }}</span>@endif
										@if($isChangedRevision)<span class="revision-meta"><span class="revision-changed-badge">ویرایش‌شده</span> · اصلاح #{{ $latestRevision->revision_number }} · {{ $revisionReason }} · {{ $latestRevision->changed_by_name ?: ('کاربر #'.$latestRevision->changed_by) }} · {{ $revisionAt }}</span>@endif
									</td>
									<td>{{ $it->variant?->variant_name ?? $it->variant?->name ?? '—' }}<input type="hidden" name="items[{{ $loop->index }}][variant_id]" value="{{ $it->variant_id }}"></td>
									<td>{{ $it->variant?->sku ?? $it->variant?->variant_code ?? $it->variant?->code ?? '—' }}</td>
									<td>
										<input type="number" min="0" step="1" name="items[{{ $loop->index }}][quantity]" value="{{ (int)$it->quantity }}" data-original="{{ (int)$it->quantity }}" class="form-control js-item-field js-item-quantity" @disabled(!$canEditItemsWithCollectionFlow)>
										@if($isChangedRevision && $latestRevision->old_quantity !== null && (int)$latestRevision->old_quantity !== (int)$latestRevision->new_quantity)<span class="revision-meta"><span class="revision-old">{{ number_format((int)$latestRevision->old_quantity) }}</span><span class="revision-arrow">←</span>{{ number_format((int)$latestRevision->new_quantity) }}</span>@endif
									</td>
									<td>
										<input data-rial type="text" inputmode="numeric" min="1" step="1" name="items[{{ $loop->index }}][price]" value="{{ (int)$it->price }}" data-original="{{ (int)$it->price }}" class="form-control js-item-field js-money js-item-price" @readonly(!$canEditPrices) @disabled(!$canEditItemsWithCollectionFlow)>
										@if($isChangedRevision && $latestRevision->old_price !== null && (int)$latestRevision->old_price !== (int)$latestRevision->new_price)<span class="revision-meta"><span class="revision-old">{{ $rial($latestRevision->old_price) }}</span><span class="revision-arrow">←</span>{{ $rial($latestRevision->new_price) }}</span>@endif
									</td>
									<td>
										<input data-rial type="text" inputmode="numeric" min="0" step="1" name="items[{{ $loop->index }}][line_discount_amount]" value="{{ (int)($it->line_discount_amount ?? 0) }}" data-original="{{ (int)($it->line_discount_amount ?? 0) }}" class="form-control js-item-field js-money js-item-discount" @readonly(!$canEditPrices) @disabled(!$canEditItemsWithCollectionFlow)>
										@if($isChangedRevision && $latestRevision->old_discount !== null && (int)$latestRevision->old_discount !== (int)$latestRevision->new_discount)<span class="revision-meta"><span class="revision-old">{{ $rial($latestRevision->old_discount) }}</span><span class="revision-arrow">←</span>{{ $rial($latestRevision->new_discount) }}</span>@endif
									</td>
									<td class="text-nowrap fw-bold js-line-total">
										{{ $rial($it->line_total ?? ((int)$it->quantity * (int)$it->price - (int)($it->line_discount_amount ?? 0))) }}
										@if($isChangedRevision && $latestRevision->old_line_total !== null && (int)$latestRevision->old_line_total !== (int)$latestRevision->new_line_total)<span class="revision-meta"><span class="revision-old">{{ $rial($latestRevision->old_line_total) }}</span><span class="revision-arrow">←</span>{{ $rial($latestRevision->new_line_total) }}</span>@endif
									</td>
									<td><button type="button" class="btn btn-outline-danger btn-sm js-zero-item" @disabled(!$canEditItemsWithCollectionFlow)>حذف</button></td>
								</tr>
							@endforeach
							@foreach($removedItems as $removed)
								@php
									$removedReason = $removedReasonLabels[$removed->reason_type] ?? ($removed->reason_type ?: 'اصلاح انبار');
									$removedAt = $removed->changed_at ? \Morilog\Jalali\Jalalian::fromDateTime(\Illuminate\Support\Carbon::parse($removed->changed_at))->format('Y/m/d H:i') : '—';
								@endphp
								<tr class="removed-history-row" data-removed-history="1" data-variant-id="{{ $removed->product_variant_id }}">
									<td><span class="removed-history-text">{{ $removed->product_name_snapshot ?: '#'.$removed->product_id }}</span><span class="removed-history-meta">اصلاح #{{ $removed->revision_number }} · {{ $removedReason }}</span></td>
									<td><span class="removed-history-text">{{ $removed->variant_name_snapshot ?: '—' }}</span></td>
									<td dir="ltr"><span class="removed-history-text">{{ $removed->sku_snapshot ?: '—' }}</span></td>
									<td>{{ number_format((int)($removed->old_quantity ?? 0)) }} ← <span class="removed-history-lock">۰ · قفل‌شده</span></td>
									<td>{{ $rial($removed->old_price ?? 0) }}</td>
									<td>{{ $rial($removed->old_discount ?? 0) }}</td>
									<td class="text-nowrap">{{ $rial($removed->old_line_total ?? 0) }}</td>
									<td><span class="removed-history-badge">حذف‌شده از فاکتور</span><span class="removed-history-meta">{{ $removed->changed_by_name ?: ('کاربر #'.$removed->changed_by) }} · {{ $removedAt }}</span></td>
								</tr>
							@endforeach
							</tbody></table></div>
					<div class="row g-2 mt-3">
						<div class="col-md-4"><label class="form-label">دلیل تغییر</label><select name="change_reason" class="form-select" @disabled(!$canEditItemsWithCollectionFlow)><option value="invoice_correction" selected>اصلاح فاکتور</option><option value="physical_shortage">کسری فیزیکی</option><option value="customer_cancelled">انصراف مشتری</option><option value="wrong_item">کالای اشتباه</option><option value="warehouse_correction">اصلاح انبار</option><option value="replacement">جایگزینی کالا</option><option value="other">سایر</option></select></div>
						<div class="col-md-8"><label class="form-label">توضیح تغییرات</label><textarea name="change_note" class="form-control" rows="2" placeholder="شرح کوتاه تغییر؛ برای تغییر قیمت یا تخفیف بهتر است توضیح وارد شود." @disabled(!$canEditItemsWithCollectionFlow)></textarea></div>
					</div>
					<div class="d-flex justify-content-end mt-3"><button class="btn btn-success" @disabled(!$canEditItemsWithCollectionFlow)>ذخیره تغییرات فاکتور</button></div>
				</div>
			</form>
		</div>

		<div class="invoice-edit-card mb-3"><div class="invoice-edit-card__head d-flex justify-content-between align-items-center gap-2 flex-wrap"><span>پرداخت‌ها</span><button type="button" class="btn btn-sm btn-success" data-bs-toggle="modal" data-bs-target="#paymentModal" @disabled(!$canRegisterPayments || $remainingAmount <= 0)>افزودن پرداخت</button></div><div class="card-body"><div class="info-grid mb-3"><div class="info-box"><div class="info-label">پرداخت‌شده</div><div class="info-value text-success">{{ $rial($paidTotal) }}</div></div><div class="info-box"><div class="info-label">مانده</div><div class="info-value {{ $remainingAmount > 0 ? 'text-danger' : 'text-success' }}">{{ $rial($remainingAmount) }}</div></div></div>@forelse($invoice->appliedPayments()->sortByDesc('created_at')->take(3) as $payment)<div class="notes-box mb-2 d-flex justify-content-between gap-2 flex-wrap"><span>{{ match($payment->method){ 'cash' => 'نقدی', 'cheque' => 'چکی', 'card' => 'کارت', 'bank_transfer' => 'حواله بانکی', 'online' => 'آنلاین', 'wallet' => 'کیف پول', default => ($payment->method ?: 'نامشخص') } }} - {{ $rial($payment->invoiceShare()) }}</span><span class="text-muted small">{{ $payment->created_at ? Jalalian::fromDateTime($payment->created_at)->format('Y/m/d H:i') : '—' }}</span></div>@empty<div class="text-muted">پرداختی ثبت نشده است.</div>@endforelse</div></div>

		<div class="invoice-edit-card"><div class="invoice-edit-card__head d-flex justify-content-between align-items-center gap-2 flex-wrap"><span>یادداشت‌ها</span><button type="button" class="btn btn-sm btn-outline-primary" data-bs-toggle="modal" data-bs-target="#noteModal">افزودن یادداشت</button></div><div class="card-body">@forelse($invoice->notes as $note)<div class="border rounded p-2 mb-2 bg-white">{{ $note->body ?? $note->note }}<div class="small text-muted">{{ $note->user?->name ?? '—' }} | {{ $note->created_at ? Jalalian::fromDateTime($note->created_at)->format('Y/m/d H:i') : '—' }}</div></div>@empty<div class="text-muted">یادداشتی ثبت نشده است.</div>@endforelse</div></div>
	</div>

	<div class="modal fade" id="addInvoiceItemModal" tabindex="-1" aria-labelledby="addInvoiceItemModalLabel" aria-hidden="true" dir="rtl">
		<div class="modal-dialog modal-xl modal-dialog-scrollable">
			<div class="modal-content border-0 shadow">
				<div class="modal-header bg-primary-subtle">
					<h5 class="modal-title" id="addInvoiceItemModalLabel">افزودن کالا به فاکتور</h5>
					<button type="button" class="btn-close ms-0 me-auto" data-bs-dismiss="modal" aria-label="بستن"></button>
				</div>
				<div class="modal-body">
					<div class="row g-3">
						<div class="col-md-6"><label class="form-label">دسته‌بندی اصلی</label><select class="form-select" id="mainCategorySelect"><option value="">در حال بارگذاری...</option></select></div>
						<div class="col-md-6"><label class="form-label">زیر‌دسته‌بندی</label><select class="form-select" id="childCategorySelect" disabled><option value="">ابتدا دسته اصلی را انتخاب کنید</option></select></div>
						<div class="col-lg-5">
							<label class="form-label">جستجوی کالا</label>
							<input type="search" class="form-control mb-2" id="productSearchInput" placeholder="نام، کد یا SKU" disabled>
							<div class="border rounded bg-light p-2" id="productsList" style="min-height:220px;max-height:360px;overflow:auto;">ابتدا دسته‌بندی و زیر‌دسته را انتخاب کنید.</div>
						</div>
						<div class="col-lg-7">
							<div class="d-flex justify-content-between align-items-center mb-2"><label class="form-label mb-0">تنوع‌های قابل فروش</label><span class="badge text-bg-light" id="selectedProductBadge">محصولی انتخاب نشده</span></div>
							<div class="border rounded p-2" id="variantsList" style="min-height:260px;max-height:420px;overflow:auto;">بعد از انتخاب محصول، تنوع‌های موجودی‌دار نمایش داده می‌شود.</div>
						</div>
					</div>
				</div>
				<div class="modal-footer justify-content-between position-sticky bottom-0 bg-white">
					<div class="fw-bold">جمع تعداد انتخاب‌شده: <span id="selectedQtyTotal">0</span></div>
					<div class="d-flex gap-2"><button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">بستن</button><button type="button" class="btn btn-primary" id="confirmAddItemsBtn" disabled>افزودن به فاکتور</button></div>
				</div>
			</div>
		</div>
	</div>



<div class="modal fade" id="paymentModal" tabindex="-1" aria-hidden="true" dir="rtl"><div class="modal-dialog modal-lg modal-dialog-scrollable"><div class="modal-content"><div class="modal-header bg-primary-subtle"><h5 class="modal-title">افزودن پرداخت</h5><button type="button" class="btn-close ms-0 me-auto" data-bs-dismiss="modal"></button></div><div class="modal-body"><div class="alert alert-light border d-flex justify-content-between flex-wrap"><span>مانده قابل پرداخت:</span><strong>{{ $rial($remainingAmount) }}</strong></div>@if($remainingAmount <= 0)<div class="text-muted">این فاکتور تسویه شده است و پرداخت جدید قابل ثبت نیست.</div>@elseif($canRegisterPayments)<form method="POST" action="{{ route('invoices.payments.store', $invoice->uuid) }}" class="row g-3 payment-fields" id="invoiceEditPaymentForm">@csrf<input type="hidden" name="receipt_token" value="{{ (string) \Illuminate\Support\Str::uuid() }}"><div class="col-md-6"><label class="form-label">روش پرداخت</label><div class="btn-group w-100 payment-segment" role="group"><input type="radio" class="btn-check" name="method" id="method_cash" value="cash" checked><label class="btn btn-outline-primary" for="method_cash">نقدی</label><input type="radio" class="btn-check" name="method" id="method_cheque" value="cheque"><label class="btn btn-outline-primary" for="method_cheque">چکی</label></div></div><div class="col-md-6"><label class="form-label">مبلغ پرداخت</label><input data-rial name="amount" type="text" inputmode="numeric" autocomplete="off" class="form-control" required></div><div class="col-md-6 cash-field"><label class="form-label">تاریخ پرداخت شمسی</label><input name="payment_date" type="text" class="form-control" required data-jdp data-jdp-only-date value="{{ \Morilog\Jalali\Jalalian::fromCarbon(now())->format('Y/m/d') }}"></div><div class="col-md-6 common-bank"><label class="form-label">اسم بانک / نام بانک</label><input name="bank_name" class="form-control"></div><div class="col-md-6 cash-field"><label class="form-label">شماره پیگیری / رسید</label><input name="tracking_number" class="form-control"></div><div class="col-md-6 cheque-field d-none"><label class="form-label">شماره چک</label><input name="cheque_number" class="form-control"></div><div class="col-md-6 cheque-field d-none"><label class="form-label">نام شعبه</label><input name="branch_name" class="form-control"></div><div class="col-md-6 cheque-field d-none"><label class="form-label">تاریخ سررسید</label><input name="due_date" type="text" class="form-control" data-jdp data-jdp-only-date></div><div class="col-md-6 cheque-field d-none"><label class="form-label">تاریخ دریافت</label><input name="received_date" type="text" class="form-control" data-jdp data-jdp-only-date></div><div class="col-md-6 cheque-field d-none"><label class="form-label">نام مشتری</label><input name="cheque_owner_name" class="form-control" placeholder="{{ $invoice->customer_name ?: $invoice->customer?->display_name }}"></div><div class="col-md-6 cheque-field d-none"><label class="form-label">کد مشتری</label><input name="customer_code" class="form-control" placeholder="{{ $invoice->customer?->crm_customer_id ?: $invoice->customer_id }}"></div><div class="col-md-6 cheque-field d-none"><label class="form-label">وضعیت چک</label><select name="cheque_status" class="form-select"><option value="unregistered">ثبت‌نشده</option><option value="registered">ثبت‌شده</option></select></div><div class="col-12"><label class="form-label">توضیحات</label><textarea name="description" class="form-control" rows="2"></textarea></div><div class="col-12 d-flex gap-2 justify-content-end"><button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">انصراف</button><button class="btn btn-success">ثبت پرداخت</button></div></form>@else<div class="text-muted">ثبت پرداخت فقط برای نقش مالی/admin/manager فعال است.</div>@endif</div></div></div></div>
<div class="modal fade" id="noteModal" tabindex="-1" aria-hidden="true" dir="rtl"><div class="modal-dialog"><div class="modal-content"><div class="modal-header bg-primary-subtle"><h5 class="modal-title">افزودن یادداشت فاکتور</h5><button type="button" class="btn-close ms-0 me-auto" data-bs-dismiss="modal"></button></div><form method="POST" action="{{ route('invoices.notes.store', $invoice->uuid) }}">@csrf<div class="modal-body"><label class="form-label">متن یادداشت</label><textarea name="body" class="form-control" rows="4" placeholder="یادداشت جدید را وارد کنید..." required></textarea></div><div class="modal-footer"><button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">انصراف</button><button class="btn btn-primary">ثبت یادداشت</button></div></form></div></div></div>
<script>
const canEditItems = @json($canEditItemsWithCollectionFlow);
const endpoints = {categories: @json(route('vouchers.sales.products.categories')), products: @json(route('vouchers.sales.products.by-category')), variantsBase: @json(url('/vouchers/sales/products'))};
let categories = [], selectedProduct = null, debounceTimer = null, nextItemIndex = {{ $invoice->items->count() }};
const reasonSelect = document.querySelector('textarea[name="change_note"]');
const modalEl = document.getElementById('addInvoiceItemModal');
const mainCategorySelect = document.getElementById('mainCategorySelect');
const childCategorySelect = document.getElementById('childCategorySelect');
const productSearchInput = document.getElementById('productSearchInput');
const productsList = document.getElementById('productsList');
const variantsList = document.getElementById('variantsList');
const selectedProductBadge = document.getElementById('selectedProductBadge');
const selectedQtyTotal = document.getElementById('selectedQtyTotal');
const confirmAddItemsBtn = document.getElementById('confirmAddItemsBtn');

		function itemFields() { return document.querySelectorAll('.js-item-field'); }
		function syncChangeReasonRequired() {
			const changed = Array.from(itemFields()).some((field) => RialInput.raw(field.value || '') !== RialInput.raw(field.dataset.original || ''));
			if (reasonSelect) reasonSelect.required = Array.from(document.querySelectorAll('.js-item-price,.js-item-discount')).some((field) => RialInput.raw(field.value || '') !== RialInput.raw(field.dataset.original || ''));
		}
		function updateLineTotal(row) { window.CollectionUnitDiscount?.syncAll(); if (!row) return; const q=Number(row.querySelector('.js-item-quantity')?.value||0); const p=RialInput.number(row.querySelector('.js-item-price')?.value||0); const d=RialInput.number(row.querySelector('.js-item-discount')?.value||0); const el=row.querySelector('.js-line-total'); if (el) el.textContent = Math.max((q*p)-d,0).toLocaleString() + ' ریال'; }
		function bindRowButtons(scope = document) {
			scope.querySelectorAll('.js-zero-item').forEach((button) => {
				if (button.dataset.bound) return;
				button.dataset.bound = '1';
				button.addEventListener('click', () => {
					const row = button.closest('tr');
					if (row?.dataset.newRow === '1') row.remove();
					else {
						const quantity = row?.querySelector('input[name$="[quantity]"]');
						if (quantity) { quantity.value = 0; row.classList.add('table-danger'); updateLineTotal(row); }
					}
					syncChangeReasonRequired();
				});
			});
			scope.querySelectorAll('.js-item-field').forEach((field) => field.addEventListener('input', () => { updateLineTotal(field.closest('tr')); syncChangeReasonRequired(); }));
		}
		async function fetchJson(url) { const res = await fetch(url, {headers: {'Accept': 'application/json'}}); if (!res.ok) throw new Error('خطا در دریافت اطلاعات'); return res.json(); }
		function resetModal() {
			selectedProduct = null; productSearchInput.value = ''; productSearchInput.disabled = true;
			productsList.textContent = 'ابتدا دسته‌بندی و زیر‌دسته را انتخاب کنید.'; variantsList.textContent = 'بعد از انتخاب محصول، تنوع‌های موجودی‌دار نمایش داده می‌شود.';
			selectedProductBadge.textContent = 'محصولی انتخاب نشده'; selectedQtyTotal.textContent = '0'; confirmAddItemsBtn.disabled = true;
			childCategorySelect.innerHTML = '<option value="">ابتدا دسته اصلی را انتخاب کنید</option>'; childCategorySelect.disabled = true;
		}
		async function loadCategories() {
			resetModal(); mainCategorySelect.innerHTML = '<option value="">در حال بارگذاری...</option>';
			const data = await fetchJson(endpoints.categories); categories = data.categories || [];
			mainCategorySelect.innerHTML = '<option value="">انتخاب دسته اصلی</option>' + categories.map(c => `<option value="${c.id}">${c.name}</option>`).join('');
		}
		function loadChildCategories() {
			const parent = categories.find(c => String(c.id) === String(mainCategorySelect.value));
			childCategorySelect.disabled = !parent; productSearchInput.disabled = true; productsList.textContent = 'ابتدا دسته‌بندی و زیر‌دسته را انتخاب کنید.'; variantsList.textContent = 'بعد از انتخاب محصول، تنوع‌های موجودی‌دار نمایش داده می‌شود.';
			childCategorySelect.innerHTML = '<option value="">انتخاب زیر‌دسته</option>' + (parent?.children || []).map(c => `<option value="${c.id}">${c.name}</option>`).join('');
		}
		async function loadProducts() {
			if (!childCategorySelect.value) return;
			productSearchInput.disabled = false; productsList.textContent = 'در حال دریافت کالاها...';
			const url = `${endpoints.products}?category_id=${encodeURIComponent(childCategorySelect.value)}&q=${encodeURIComponent(productSearchInput.value || '')}`;
			const data = await fetchJson(url); const products = data.products || [];
			if (!products.length) { productsList.textContent = 'کالایی در این دسته پیدا نشد.'; return; }
			productsList.innerHTML = products.map(p => `<div class="card mb-2 product-card" data-id="${p.id}" data-name="${p.name}" data-sku="${p.sku || ''}"><div class="card-body py-2 d-flex justify-content-between gap-2"><div><div class="fw-bold">${p.name}</div><div class="small text-muted">${p.sku || 'بدون کد'} | ${p.active_variants_count} تنوع فعال</div></div><button type="button" class="btn btn-sm btn-outline-primary js-select-product">انتخاب</button></div></div>`).join('');
		}
		async function loadVariants(productId, productName) {
			selectedProduct = {id: productId, name: productName}; selectedProductBadge.textContent = productName; variantsList.textContent = 'در حال دریافت تنوع‌ها...';
			const data = await fetchJson(`${endpoints.variantsBase}/${productId}/variants`); const variants = data.variants || [];
			if (!variants.length) { variantsList.textContent = 'تنوع قابل فروش برای این محصول وجود ندارد.'; updateSelectedTotal(); return; }
			variantsList.innerHTML = variants.map(v => `<div class="border rounded p-2 mb-2 variant-row" data-variant='${JSON.stringify(v).replace(/'/g, '&#39;')}'><div class="row g-2 align-items-center"><div class="col-md-5"><div class="fw-bold">${v.title}</div><div class="small text-muted">${v.sku || 'بدون کد'}</div></div><div class="col-6 col-md-2"><span class="badge text-bg-success">موجودی: ${v.available_stock}</span></div><div class="col-6 col-md-2 small">${Number(v.sell_price).toLocaleString()} ریال</div><div class="col-md-3"><input type="number" min="0" max="${v.available_stock}" value="0" class="form-control variant-qty" placeholder="تعداد"></div><div class="col-12 small text-danger variant-error d-none">تعداد از موجودی قابل فروش بیشتر است.</div></div></div>`).join('');
			updateSelectedTotal();
		}
		function updateSelectedTotal() {
			let total = 0; document.querySelectorAll('.variant-qty').forEach(input => { const max = Number(input.max || 0); let val = Math.max(0, Number(input.value || 0)); if (val > max) { val = max; input.value = max; input.closest('.variant-row').querySelector('.variant-error')?.classList.remove('d-none'); } else input.closest('.variant-row').querySelector('.variant-error')?.classList.add('d-none'); total += val; });
			selectedQtyTotal.textContent = total; confirmAddItemsBtn.disabled = total <= 0;
		}
		function addItemRow(variant, qty) {
			const existing = document.querySelector(`#invoiceItemsBody tr[data-variant-id="${variant.id}"]:not([data-removed-history="1"])`);
			if (existing) { const input = existing.querySelector('input[name$="[quantity]"]'); input.value = Number(input.value || 0) + qty; existing.classList.add('table-warning'); return; }
			const idx = nextItemIndex++;
			document.getElementById('invoiceItemsBody').insertAdjacentHTML('beforeend', `<tr data-variant-id="${variant.id}" data-new-row="1" class="table-success"><td>${selectedProduct.name} <span class="badge text-bg-primary">جدید</span><input type="hidden" name="items[${idx}][product_id]" value="${variant.product_id}"></td><td>${variant.title}<input type="hidden" name="items[${idx}][variant_id]" value="${variant.id}"></td><td>${variant.sku || '—'}</td><td><input type="number" min="0" step="1" name="items[${idx}][quantity]" value="${qty}" data-original="0" class="form-control js-item-field js-item-quantity"></td><td><input data-rial type="text" inputmode="numeric" min="1" step="1" name="items[${idx}][price]" value="${variant.sell_price}" data-original="${variant.sell_price}" class="form-control js-item-field js-money js-item-price" ${@json($canEditPrices) ? '' : 'readonly'}></td><td><input data-rial type="text" inputmode="numeric" min="0" step="1" name="items[${idx}][line_discount_amount]" value="0" data-original="0" class="form-control js-item-field js-money js-item-discount" ${@json($canEditPrices) ? '' : 'readonly'}></td><td class="text-nowrap fw-bold js-line-total">${(qty * Number(variant.sell_price)).toLocaleString()} ریال</td><td><button type="button" class="btn btn-outline-danger btn-sm js-zero-item">حذف</button></td></tr>`);
			bindRowButtons(document.getElementById('invoiceItemsBody'));
		}
		modalEl?.addEventListener('shown.bs.modal', () => { if (canEditItems) loadCategories().catch(e => mainCategorySelect.innerHTML = `<option value="">${e.message}</option>`); });
		mainCategorySelect?.addEventListener('change', loadChildCategories);
		childCategorySelect?.addEventListener('change', loadProducts);
		productSearchInput?.addEventListener('input', () => { clearTimeout(debounceTimer); debounceTimer = setTimeout(loadProducts, 300); });
		productsList?.addEventListener('click', (e) => { const card = e.target.closest('.product-card'); if (card && e.target.classList.contains('js-select-product')) loadVariants(card.dataset.id, card.dataset.name); });
		variantsList?.addEventListener('input', (e) => { if (e.target.classList.contains('variant-qty')) updateSelectedTotal(); });
		confirmAddItemsBtn?.addEventListener('click', () => { document.querySelectorAll('.variant-row').forEach(row => { const qty = Number(row.querySelector('.variant-qty').value || 0); if (qty > 0) addItemRow(JSON.parse(row.dataset.variant), qty); }); bootstrap.Modal.getInstance(modalEl)?.hide(); document.getElementById('addItemNotice')?.classList.remove('d-none'); syncChangeReasonRequired(); });

document.getElementById('items-editor')?.addEventListener('submit', function (event) {
	const rows = Array.from(
		this.querySelectorAll('#invoiceItemsBody tr:not([data-removed-history="1"])')
	);

	const rowInput = (row, field) =>
		row.querySelector(`input[name^="items["][name$="[${field}]"]`);

	try {
		if (rows.length < 1 || rows.length > 2000) {
			throw new Error('تعداد اقلام فاکتور نامعتبر است.');
		}

		const items = rows.map((row) => {
			const id = rowInput(row, 'id');
			const product = rowInput(row, 'product_id');
			const variant = rowInput(row, 'variant_id');
			const quantity = rowInput(row, 'quantity');
			const price = rowInput(row, 'price');
			const discount = rowInput(row, 'line_discount_amount');

			if (
				(!id && row.dataset.newRow !== '1') ||
				!product || !variant || !quantity || !price || !discount
			) {
				throw new Error('اطلاعات یکی از ردیف‌های فاکتور ناقص است.');
			}

			return {
				id: id?.value || null,
				product_id: product.value,
				variant_id: variant.value,
				quantity: quantity.value,
				price: RialInput.raw(price.value),
				line_discount_amount: RialInput.raw(discount.value)
			};
		});

		this.querySelector('#financeItemsPayload').value = JSON.stringify(items);
		this.querySelector('#financeItemsPayloadCount').value = String(items.length);

		this.querySelectorAll('input[name^="items["]').forEach((input) => {
			input.disabled = true;
		});

	} catch (error) {
		event.preventDefault();
		alert(error.message || 'خطا در آماده‌سازی اقلام فاکتور.');
	}
});

bindRowButtons(); syncChangeReasonRequired();

	</script>

<script>(function(){const methods=document.querySelectorAll('input[name="method"]');function selectedMethod(){return document.querySelector('input[name="method"]:checked')?.value || 'cash';}function toggle(){const cheque=selectedMethod()==='cheque';document.querySelectorAll('.cheque-field').forEach(el=>el.classList.toggle('d-none',!cheque));document.querySelectorAll('.cash-field').forEach(el=>el.classList.toggle('d-none',cheque));document.querySelectorAll('[name="cheque_number"],[name="due_date"],[name="received_date"]').forEach(el=>el.required=cheque);const paymentDate=document.querySelector('#invoiceEditPaymentForm [name="payment_date"]');if(paymentDate)paymentDate.required=!cheque;}methods.forEach(el=>el.addEventListener('change',toggle));toggle();document.querySelectorAll('#invoiceEditPaymentForm [name="amount"]').forEach(input=>input.addEventListener('input',()=>{const digits=input.value.replace(/[۰-۹]/g,d=>'۰۱۲۳۴۵۶۷۸۹'.indexOf(d)).replace(/[٠-٩]/g,d=>'٠١٢٣٤٥٦٧٨٩'.indexOf(d)).replace(/\D/g,'');input.value=digits.replace(/\B(?=(\d{3})+(?!\d))/g,',')}));})();</script>
<script type="module" src="{{ asset('js/collection-unit-discount.js') }}?v=20261121a"></script>
@endsection
