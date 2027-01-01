@extends('layouts.app')


@section('content')
    @push('styles')
        <link rel="stylesheet" href="{{ asset('css/preinvoice-sales-quota.css') }}?v={{ filemtime(public_path('css/preinvoice-sales-quota.css')) }}">
    @endpush
    @include('preinvoice.partials.count-freeze-notice', ['order' => $order ?? null])
    <div id="preinvoiceStocktakeWarning" class="alert alert-warning" role="status" aria-live="polite" hidden>
        <div id="preinvoiceStocktakeWarningMessage"></div>
        <ul id="preinvoiceStocktakeWarningItems" class="mb-0 mt-2"></ul>
    </div>
	@php
		$order = $order ?? null;
        $salesWorkflow = \App\Support\SalesWorkflow::enabled();
        $returnedByManager = $salesWorkflow && $order?->sales_stage === 'returned'
            && $order->status === \App\Models\PreinvoiceOrder::STATUS_PENDING_FINANCE;
        $customersPageUrl = $customersPageUrl ?? route('persons.index', ['role' => 'customer', 'create' => 'customer', 'source' => 'preinvoice']);

$initRows = old('products');
$oldProductsPayload = old('products_payload');
if (!$initRows && is_string($oldProductsPayload) && trim($oldProductsPayload) !== '') {
    try {
        $decodedOldProductsPayload = json_decode($oldProductsPayload, true, 512, JSON_THROW_ON_ERROR);
        if (is_array($decodedOldProductsPayload)) {
            $initRows = $decodedOldProductsPayload;
        }
    } catch (\Throwable $e) {
        // Keep DB/local autosave fallback intact when the old JSON payload is corrupt.
    }
}

if (!$initRows && $order) {
$initRows = $order->items->map(function ($it) {
$product = $it->product ?? null;
$variant = $it->variant ?? null;
return [
'id' => (int) $it->product_id,
'product_id' => (int) $it->product_id,
'product_name' => $product->title ?? $product->name ?? null,
'product_code' => $product->code ?? $product->sku ?? null,
'variety_id' => (int) $it->variant_id,
'variant_id' => (int) $it->variant_id,
'variant_name' => $variant->variant_name ?? null,
'source_warehouse_id' => $it->source_warehouse_id !== null ? (int) $it->source_warehouse_id : null,
'quantity' => (int) $it->quantity,
'price' => (int) $it->price,
'item_id' => (int) $it->id,
'line_discount_amount' => (int) ($it->line_discount_amount ?? 0),
];
})->values();
}

if (!$initRows) { $initRows = []; }

$isEdit = (bool) ($isEdit ?? false);
$oldCustomerTitle = trim((string) old('customer_name', $order->customer_name ?? ''));
$oldCustomerMobile = trim((string) old('customer_mobile', $order->customer_mobile ?? ''));
$oldPaymentTermsNote = old('payment_terms_note', $order->payment_terms_note ?? '');
if ($salesWorkflow) {
    $oldPaymentTermsNote = old('sales_note', $order?->sales_stage ? '' : $oldPaymentTermsNote);
}
	@endphp

	<style>
        @import url("{{ asset('css/pages/preinvoice-create-theme.css') }}?v={{ filemtime(public_path('css/pages/preinvoice-create-theme.css')) }}");
		:root {
			--brand: #33c7c0;
			--brand-dark: #0c5367;
			--brand-darker: #083d50;
			--accent: #f1ab27;
			--accent-dark: #dd991b;
			--bg: #f7f3eb;
			--card: #fffdf9;
			--border: #dde6e3;
			--text: #173543;
			--text-soft: #2e4f5d;
			--muted: #6d8087;
			--success: #178c63;
			--danger: #d14d4d;
			--danger-soft: rgba(209, 77, 77, .08);
			--shadow-sm: 0 4px 14px rgba(8, 61, 80, .05);
			--shadow-md: 0 8px 26px rgba(8, 61, 80, .08);
		}

		html,
		body {
			max-width: 100%;
			overflow-x: hidden;
		}

		body {
			background: #f5f6f8;
			font-size: 14px;
			color: var(--text);
		}

		.page-shell {
			max-width: 960px;
		}

		.soft-card,
		.soft-card-lg {
			background: var(--card);
			border: 1px solid var(--border);
			border-radius: 16px;
			box-shadow: var(--shadow-sm);
			position: relative;
			overflow: hidden;
		}

		.soft-card::before,
		.soft-card-lg::before {
			content: "";
			position: absolute;
			inset: 0 auto auto 0;
			width: 100%;
			height: 3px;
			background: var(--brand-dark);
		}

		.soft-card-lg {
			background: var(--card);
			border-color: rgba(51, 199, 192, .2);
			box-shadow: var(--shadow-md);
		}

		.compact-card {
			padding: 14px;
		}

		.product-focus {
			padding: 16px;
		}

		.final-card {
			padding: 15px;
			margin-bottom: 24px;
			background: var(--card);
		}

		.page-title {
			font-size: 1.15rem;
			font-weight: 900;
			margin: 0;
			color: var(--brand-darker);
		}

		.section-title {
			font-size: .95rem;
			font-weight: 900;
			margin: 0;
			color: var(--brand-darker);
		}

		.hint {
			color: var(--muted);
			font-size: .8rem;
			line-height: 1.7;
		}

		.label-sm {
			font-size: .77rem;
			font-weight: 800;
			color: var(--text-soft);
			margin-bottom: 5px;
			display: block;
		}

		.customer-box {
			background: #f8fafc;
			border: 1px solid var(--border);
			border-radius: 12px;
			padding: 10px 13px;
			min-height: 60px;
		}

		.customer-box.is-selected {
			background: #eef8f7;
			border-color: rgba(51, 199, 192, .35);
		}

		.quick-area {
			background: #f8fafc;
			border: 1px solid rgba(12, 83, 103, .12);
			border-radius: 14px;
			padding: 12px;
		}

		.code-input {
			height: 46px;
			font-size: 1.4rem;
			font-weight: 900;
			text-align: center;
			letter-spacing: 6px;
			direction: ltr;
			border-radius: 12px;
			border: 1px solid rgba(12, 83, 103, .15);
			background: #fff;
			color: var(--brand-darker);
			width: 100%;
		}

		.code-input:focus {
			border-color: var(--brand);
			box-shadow: 0 0 0 .18rem rgba(51, 199, 192, .14);
			outline: none;
		}

		.find-btn {
			height: 46px;
			border-radius: 12px;
			font-weight: 900;
			font-size: .88rem;
			background: var(--brand-dark);
			border: none;
			color: #fff;
			padding: 0 18px;
			white-space: nowrap;
		}

		.find-btn:hover {
			background: var(--brand-darker);
		}

		.badge-soft {
			display: inline-flex;
			align-items: center;
			background: #f7f5ef;
			color: var(--text-soft);
			border: 1px solid rgba(12, 83, 103, .10);
			border-radius: 999px;
			padding: 3px 8px;
			font-size: .72rem;
			font-weight: 800;
			line-height: 1.6;
		}

		.badge-brand {
			background: rgba(51, 199, 192, .12);
			color: var(--brand-dark);
			border-color: rgba(51, 199, 192, .25);
		}

		.badge-stock {
			background: rgba(23, 140, 99, .09);
			color: var(--success);
			border-color: rgba(23, 140, 99, .18);
		}

		.badge-no-stock {
			background: var(--danger-soft);
			color: var(--danger);
			border-color: rgba(209, 77, 77, .18);
		}

		.local-draft-banner {
			display: none;
			border: 1px solid rgba(241, 171, 39, .30);
			background: linear-gradient(180deg, rgba(241, 171, 39, .14), rgba(241, 171, 39, .06));
			border-radius: 15px;
			padding: 12px 14px;
			margin-bottom: 12px;
			box-shadow: var(--shadow-sm);
		}

		.local-draft-banner.is-visible {
			display: block;
		}

		.autosave-pill {
			display: inline-flex;
			align-items: center;
			gap: 5px;
			border-radius: 999px;
			padding: 4px 9px;
			font-size: .72rem;
			font-weight: 900;
			border: 1px solid rgba(12, 83, 103, .10);
			background: #fff;
			color: var(--muted);
		}

		.autosave-pill.is-saved {
			color: var(--success);
			border-color: rgba(23, 140, 99, .18);
			background: rgba(23, 140, 99, .06);
		}

		.recent-wrap {
			display: none;
			margin-top: 10px;
			gap: 6px;
			flex-wrap: wrap;
			align-items: center;
		}

		.recent-chip {
			border: 1px solid rgba(12, 83, 103, .12);
			background: #fff;
			color: var(--brand-dark);
			border-radius: 999px;
			padding: 5px 10px;
			font-size: .74rem;
			font-weight: 800;
			cursor: pointer;
			transition: all .15s;
		}

		.recent-chip:hover {
			background: rgba(51, 199, 192, .08);
			border-color: rgba(51, 199, 192, .32);
		}

		#groupSummaryList {
			max-height: 320px;
			overflow-y: auto;
			padding: 2px;
			scrollbar-width: thin;
		}

		.group-card {
			border: 1px solid rgba(12, 83, 103, .10);
			border-radius: 13px;
			background: #fff;
			overflow: hidden;
			margin-bottom: 7px;
			box-shadow: 0 2px 8px rgba(8, 61, 80, .03);
		}

		.group-main {
			width: 100%;
			border: 0;
			background: linear-gradient(180deg, #fffefb, #fbf8f2);
			display: grid;
			grid-template-columns: minmax(0, 1fr) auto 26px;
			gap: 8px;
			align-items: center;
			padding: 10px 12px;
			cursor: pointer;
			text-align: right;
			transition: background .15s;
		}

		.group-main:hover {
			background: linear-gradient(180deg, #fdfaf5, #f6f1e8);
		}

		.group-title {
			font-weight: 900;
			color: var(--brand-darker);
			font-size: .9rem;
			white-space: nowrap;
			overflow: hidden;
			text-overflow: ellipsis;
		}

		.group-amount {
			font-weight: 900;
			color: var(--accent-dark);
			font-size: .86rem;
			white-space: nowrap;
		}

		.group-arrow {
			width: 24px;
			height: 24px;
			border-radius: 8px;
			border: 1px solid rgba(12, 83, 103, .12);
			color: var(--muted);
			display: inline-flex;
			align-items: center;
			justify-content: center;
			transition: transform .15s, all .15s;
			font-size: .76rem;
			background: #fff;
		}

		.group-card.is-open .group-arrow {
			transform: rotate(180deg);
			color: #fff;
			border-color: var(--brand);
			background: linear-gradient(135deg, var(--brand-dark), var(--brand));
		}

		.group-details {
			display: none;
			border-top: 1px solid rgba(12, 83, 103, .08);
			background: linear-gradient(180deg, #fcfaf6, #f8f4ed);
			padding: 10px;
		}

		.group-card.is-open .group-details {
			display: block;
		}

		.group-actions {
			display: flex;
			flex-wrap: wrap;
			gap: 6px;
			margin-bottom: 8px;
		}

		.details-grid {
			display: grid;
			grid-template-columns: repeat(2, minmax(0, 1fr));
			gap: 7px;
		}

		.detail-pill {
			border: 1px solid rgba(12, 83, 103, .08);
			background: #fff;
			border-radius: 10px;
			padding: 7px 9px;
			font-size: .75rem;
		}

		.empty-state {
			border: 1px dashed rgba(12, 83, 103, .18);
			border-radius: 12px;
			background: linear-gradient(180deg, #fbf8f2, #f7f2e9);
			color: var(--muted);
			padding: 16px;
			text-align: center;
			font-weight: 800;
		}

		.final-grid {
			display: grid;
			grid-template-columns: 1fr auto;
			gap: 10px;
			align-items: end;
		}

		.total-view {
			font-weight: 900;
			color: var(--brand-darker);
			background: linear-gradient(180deg, #f8f7f1, #f1ede4) !important;
			border-color: rgba(12, 83, 103, .12);
		}

		.discount-control {
			display: grid;
			grid-template-columns: 80px 1fr;
			gap: 6px;
		}

		.submit-disabled-hint {
			font-size: .74rem;
			color: var(--muted);
			margin-top: 5px;
			text-align: center;
			font-weight: 700;
		}

		.btn-primary {
			background: linear-gradient(135deg, var(--brand), #24b8c4);
			border-color: var(--brand);
			color: #fff;
			font-weight: 800;
		}

		.btn-primary:hover,
		.btn-primary:focus {
			background: var(--brand-darker);
			border-color: var(--brand-dark);
			color: #fff;
		}

		.btn-outline-primary {
			color: var(--brand-dark);
			border-color: rgba(12, 83, 103, .22);
			background: #fff;
		}

		.btn-outline-primary:hover {
			background: linear-gradient(135deg, var(--brand), var(--brand-dark));
			border-color: var(--brand-dark);
			color: #fff;
		}

		.btn-outline-secondary {
			color: var(--brand-dark);
			border-color: rgba(12, 83, 103, .18);
			background: #fff;
		}

		.btn-outline-secondary:hover {
			background: rgba(12, 83, 103, .06);
			color: var(--brand-dark);
		}

		.btn-outline-success {
			color: var(--success);
			border-color: rgba(23, 140, 99, .26);
			background: #fff;
		}

		.btn-outline-success:hover {
			background: rgba(23, 140, 99, .07);
			color: var(--success);
		}

		.btn-outline-danger {
			color: var(--danger);
			border-color: rgba(209, 77, 77, .22);
			background: #fff;
		}

		.btn-outline-danger:hover {
			background: rgba(209, 77, 77, .07);
			color: var(--danger);
		}

		.btn-light.border {
			background: #fff;
			border-color: rgba(12, 83, 103, .13) !important;
		}

		.form-control,
		.form-select {
			border-radius: 10px;
			border-color: rgba(12, 83, 103, .13);
			color: var(--text);
			background-color: #fff;
		}

		.form-control:focus,
		.form-select:focus {
			border-color: var(--brand);
			box-shadow: 0 0 0 .18rem rgba(51, 199, 192, .12);
		}

		.select2-container {
			max-width: 100% !important;
		}

		.select2-container .select2-selection--single {
			min-height: 38px !important;
			border-color: rgba(12, 83, 103, .13) !important;
			border-radius: .7rem !important;
			padding-top: 4px;
			background: #fff !important;
		}

		.select2-container .select2-selection--single .select2-selection__rendered {
			line-height: 28px !important;
			padding-right: 12px !important;
			color: var(--text) !important;
		}

		.select2-container .select2-selection--single .select2-selection__arrow {
			height: 36px !important;
		}

		.alert-success {
			background: linear-gradient(180deg, rgba(23, 140, 99, .10), rgba(23, 140, 99, .05));
			color: #146948;
		}

		.alert-danger {
			background: linear-gradient(180deg, rgba(209, 77, 77, .10), rgba(209, 77, 77, .05));
			color: #9d3434;
		}

		.modal-dialog {
			margin: .5rem auto;
		}

		.modal-xl {
			max-width: 860px;
			width: calc(100vw - 16px);
		}

		.modal-content {
			border: 0;
			border-radius: 16px;
			overflow: hidden;
			box-shadow: 0 16px 36px rgba(8, 61, 80, .13);
		}

		.picker-head {
			background: linear-gradient(135deg, rgba(12, 83, 103, .96), rgba(51, 199, 192, .92));
			color: #fff;
			border-bottom: 0;
			padding: 10px 16px;
		}

		.picker-head .modal-title,
		.picker-head .hint {
			color: #fff !important;
		}

		.picker-head .btn-close {
			filter: invert(1);
			opacity: .9;
		}

		.variant-list {
			max-height: 52vh;
			overflow-y: auto;
			overflow-x: hidden;
			border: 1px solid rgba(12, 83, 103, .08);
			border-radius: 12px;
			background: linear-gradient(180deg, #fffefc, #faf6ef);
			padding: 7px;
		}

		.variant-row {
			display: grid;
			grid-template-columns: minmax(0, 1fr) auto;
			gap: 10px;
			align-items: center;
			border: 1px solid rgba(12, 83, 103, .08);
			border-radius: 11px;
			padding: 9px 11px;
			background: #fff;
			margin-bottom: 6px;
			transition: border-color .12s;
		}

		.variant-row:last-child {
			margin-bottom: 0;
		}

		.variant-row.row-selected {
			background: linear-gradient(180deg, rgba(51, 199, 192, .09), rgba(51, 199, 192, .04));
			border-color: rgba(51, 199, 192, .30);
		}

		.variant-row.row-empty-stock {
			opacity: .52;
			pointer-events: none;
			background: #fcfaf7;
		}

		.variant-title {
			font-weight: 900;
			color: var(--brand-darker);
			font-size: .88rem;
			line-height: 1.6;
		}

		.variant-meta {
			display: flex;
			flex-wrap: wrap;
			gap: 5px;
			margin-top: 5px;
		}

		.qty-control {
			display: inline-flex;
			align-items: center;
			gap: 5px;
			direction: ltr;
		}

		.qty-btn {
			width: 32px;
			height: 32px;
			border: 1px solid rgba(12, 83, 103, .14);
			background: #fff;
			border-radius: 9px;
			font-weight: 900;
			font-size: 1rem;
			line-height: 1;
			color: var(--brand-dark);
			cursor: pointer;
			display: flex;
			align-items: center;
			justify-content: center;
			transition: background .12s;
		}

		.qty-btn:hover {
			background: rgba(51, 199, 192, .10);
			border-color: rgba(51, 199, 192, .30);
		}

		.qty-input {
			width: 54px;
			height: 32px;
			text-align: center;
			font-weight: 900;
			direction: ltr;
			border-radius: 9px;
			border: 1px solid rgba(12, 83, 103, .13);
			font-size: .9rem;
		}

		.qty-input:focus {
			border-color: var(--brand);
			box-shadow: 0 0 0 .15rem rgba(51, 199, 192, .12);
			outline: none;
		}

		.modal-summary-bar {
			background: linear-gradient(180deg, #f4f9f8, #edf6f5);
			border: 1px solid rgba(51, 199, 192, .18);
			border-radius: 11px;
			padding: 10px 14px;
			display: flex;
			align-items: center;
			justify-content: space-between;
			flex-wrap: wrap;
			gap: 8px;
		}

		.summary-stat {
			text-align: center;
		}

		.summary-stat .s-label {
			font-size: .7rem;
			color: var(--muted);
			font-weight: 700;
		}

		.summary-stat .s-val {
			font-size: .95rem;
			font-weight: 900;
			color: var(--brand-darker);
			margin-top: 1px;
		}

		.modal-discount-box {
			margin-top: 10px;
			background: linear-gradient(180deg, #fffefb, #f9f5ee);
			border: 1px solid rgba(12, 83, 103, .08);
			border-radius: 12px;
			padding: 10px 12px;
		}

		.discount-line {
			color: var(--brand-dark);
			font-size: .78rem;
			margin-top: 5px;
			font-weight: 700;
		}

		.picker-search {
			border: 1px solid rgba(12, 83, 103, .13);
			border-radius: 10px;
			padding: 7px 12px;
			font-size: .88rem;
			width: 100%;
			background: #fff;
			color: var(--text);
		}

		.picker-search:focus {
			border-color: var(--brand);
			box-shadow: 0 0 0 .15rem rgba(51, 199, 192, .12);
			outline: none;
		}

		@media (max-width: 991.98px) {
			.page-shell {
				max-width: 100%;
			}

			.final-grid {
				grid-template-columns: 1fr;
			}

			.details-grid {
				grid-template-columns: 1fr;
			}
		}

		@media (max-width: 575.98px) {
			body {
				font-size: 13px;
			}

			.container {
				padding-left: 9px;
				padding-right: 9px;
			}

			.compact-card,
			.product-focus,
			.final-card {
				padding: 10px;
				border-radius: 12px;
			}

			#groupSummaryList {
				max-height: 240px;
			}

			.modal-dialog {
				width: 100%;
				max-width: 100%;
				margin: 0;
			}

			.modal-content {
				min-height: 100vh;
				border-radius: 0;
			}

			.modal-body {
				padding: 9px;
			}

			.modal-header,
			.modal-footer {
				padding: 10px;
			}

			.modal-footer {
				position: sticky;
				bottom: 0;
				z-index: 20;
				background: linear-gradient(180deg, #f9f6ee, #f3eee5) !important;
			}

			.variant-list {
				max-height: calc(100vh - 380px);
				min-height: 200px;
				padding: 5px;
			}

			.variant-row {
				grid-template-columns: 1fr;
				gap: 7px;
				padding: 8px 9px;
			}

			.qty-control {
				width: 100%;
				justify-content: space-between;
			}

			.qty-btn {
				width: 36px;
				height: 36px;
			}

			.qty-input {
				width: 60px;
				height: 36px;
			}

			.details-grid {
				grid-template-columns: 1fr;
			}

			.modal-summary-bar {
				flex-direction: column;
				gap: 10px;
			}

			.summary-stat {
				width: 100%;
				display: flex;
				justify-content: space-between;
				align-items: center;
				text-align: right;
			}

			.summary-stat .s-label {
				font-size: .75rem;
			}

			.summary-stat .s-val {
				font-size: 1rem;
			}
		}


		/* Final mobile cleanup: simpler cards, safer modal height, and easier numeric typing */
		.preinvoice-note-box textarea {
			min-height: 72px;
			resize: vertical;
		}

		input[type="number"] {
			direction: ltr;
		}

		.qty-input {
			-webkit-user-select: text;
			user-select: text;
			touch-action: manipulation;
		}

		#submitOrderBtn {
			min-width: 150px;
		}

		@media (max-width: 575.98px) {
			.page-shell {
				padding-top: 8px !important;
				padding-bottom: 12px !important;
			}

			.page-title {
				font-size: 1.05rem;
			}

			.page-shell>.d-flex:first-child {
				align-items: flex-start !important;
				margin-bottom: 10px !important;
			}

			.page-shell>.d-flex:first-child>div:last-child {
				width: 100%;
				display: grid !important;
				grid-template-columns: 1fr 1fr;
				gap: 7px !important;
			}

			#localDraftStatus {
				grid-column: 1 / -1;
				justify-content: center;
				min-height: 34px;
			}

			.page-shell>.d-flex:first-child>div:last-child>a {
				width: 100%;
				min-height: 36px;
			}

			.soft-card,
			.soft-card-lg {
				border-radius: 14px;
				box-shadow: 0 4px 16px rgba(8, 61, 80, .055);
			}

			.soft-card::before,
			.soft-card-lg::before {
				height: 2px;
			}

			.section-title {
				font-size: .9rem;
			}

			.hint {
				font-size: .76rem;
			}

			.quick-area {
				padding: 10px;
			}

			.code-input {
				height: 44px;
				font-size: 1.25rem;
				letter-spacing: 4px;
			}

			.find-btn {
				height: 42px;
			}

			.group-main {
				grid-template-columns: minmax(0, 1fr) auto 24px;
				padding: 9px 10px;
			}

			.group-title,
			.group-amount {
				font-size: .82rem;
			}

			.final-card {
				margin-bottom: 14px;
			}

			.final-grid {
				gap: 9px;
			}

			#submitOrderBtn {
				width: 100%;
				min-height: 44px;
			}

			.submit-disabled-hint {
				text-align: center;
			}

			.modal-dialog.modal-xl,
			.modal-dialog {
				width: 100%;
				max-width: 100%;
				height: 100dvh;
				margin: 0;
			}

			.modal-dialog-scrollable .modal-content,
			.modal-content {
				height: 100dvh;
				max-height: 100dvh;
				min-height: 0;
				border-radius: 0;
			}

			.picker-head {
				flex: 0 0 auto;
			}

			.modal-body {
				display: block;
				overflow-y: auto;
				max-height: calc(100dvh - 118px);
				min-height: 0;
				padding: 9px 9px 76px;
				-webkit-overflow-scrolling: touch;
			}

			.variant-list {
				min-height: 0;
				max-height: none;
				overflow: visible;
				padding: 5px;
			}

			.variant-modal__footer-extra {
				flex-direction: column;
				gap: 6px;
			}

			.variant-modal__footer-extra .modal-discount-box {
				min-width: 0;
				width: 100%;
			}

			.variant-modal__footer-extra .modal-summary-bar {
				width: 100%;
			}

			.modal-discount-box {
				margin-top: 0;
				padding: 8px 9px;
				position: static;
			}

			.modal-discount-box .discount-control {
				gap: 6px;
			}

			.modal-discount-box .discount-line {
				margin-top: 4px;
				font-size: .74rem;
			}

			.modal-summary-bar {
				margin-top: 10px !important;
				padding: 8px 9px;
				position: static;
				display: grid;
				grid-template-columns: 1fr 1fr;
				gap: 7px 10px;
			}

			.modal-footer {
				flex: 0 0 auto;
				position: sticky;
				bottom: 0;
				z-index: 20;
				background: linear-gradient(180deg, #f9f6ee, #f3eee5) !important;
				padding-bottom: calc(10px + env(safe-area-inset-bottom));
				display: grid;
				grid-template-columns: 1fr 1fr 1.25fr;
				gap: 7px;
			}

			.modal-footer .btn {
				width: 100%;
				margin: 0 !important;
				min-height: 40px;
				padding-left: 6px;
				padding-right: 6px;
				font-size: .82rem;
			}

			.variant-row {
				grid-template-columns: 1fr;
				gap: 8px;
			}

			.variant-meta {
				gap: 4px;
			}

			.badge-soft {
				font-size: .68rem;
				padding: 3px 7px;
			}

			.modal-summary-bar .summary-stat {
				width: auto;
			}

			.modal-summary-bar .summary-stat .s-label {
				font-size: .68rem;
			}

			.modal-summary-bar .summary-stat .s-val {
				font-size: .84rem;
			}

			.qty-control {
				display: grid;
				grid-template-columns: 42px minmax(64px, 1fr) 42px;
				gap: 7px;
				width: 100%;
			}

			.qty-btn,
			.qty-input {
				height: 40px;
				width: 100%;
			}

			.qty-input {
				font-size: 1rem;
			}
		}

		/* Wholesale variant picker: one-scroll compact modal */
		.variant-modal-dialog {
			max-width: 900px;
		}

		.variant-modal-content {
			max-height: calc(100vh - 48px);
			display: flex;
			flex-direction: column;
			overflow: hidden;
		}

		.variant-modal__header,
		.variant-modal__search,
		.variant-modal__footer,
		.variant-modal__footer-extra {
			flex: 0 0 auto;
		}

		.variant-modal__search {
			display: grid;
			grid-template-columns: minmax(0, 1fr) auto;
			gap: 10px;
			align-items: center;
			padding: 10px 14px;
			background: #fffdf9;
			border-bottom: 1px solid rgba(12, 83, 103, .08);
		}

		.variant-modal__body {
			flex: 1 1 auto;
			min-height: 0;
			overflow-y: auto;
			overflow-x: hidden;
			padding: 10px 12px;
			background: linear-gradient(180deg, #fffefc, #faf6ef);
		}

		.variant-modal__footer-extra {
			padding: 6px 12px;
			background: #fffdf9;
			border-top: 1px solid rgba(12, 83, 103, .08);
			display: flex;
			align-items: flex-start;
			gap: 10px;
		}

		.variant-modal__footer-extra .modal-discount-box {
			flex: 0 0 auto;
			margin-top: 0;
			min-width: 190px;
		}

		.variant-modal__footer-extra .modal-summary-bar {
			flex: 1 1 auto;
			margin-top: 0 !important;
		}

		.variant-modal__footer {
			gap: 8px;
		}

		.picker-search-wrap {
			position: relative;
			min-width: 0;
		}

		.picker-search-wrap .picker-search {
			padding-left: 34px;
		}

		.picker-search-clear {
			position: absolute;
			left: 6px;
			top: 50%;
			transform: translateY(-50%);
			width: 24px;
			height: 24px;
			border: 0;
			border-radius: 999px;
			background: #eef2f7;
			color: #64748b;
			font-weight: 900;
			line-height: 1;
		}

		.stock-toggle {
			display: inline-flex;
			align-items: center;
			gap: 6px;
			margin: 0;
			white-space: nowrap;
			font-size: .78rem;
			font-weight: 800;
			color: var(--text-soft);
		}

		.variant-list {
			max-height: none;
			overflow: visible;
			border: 0;
			border-radius: 0;
			background: transparent;
			padding: 0;
		}

		.variant-row {
			display: grid;
			grid-template-columns: minmax(0, 1fr) 150px;
			gap: 12px;
			align-items: center;
			padding: 9px 12px;
			border: 1px solid #e2e8f0;
			border-radius: 12px;
			background: #fff;
			margin-bottom: 7px;
		}

		.variant-row__title {
			font-size: .84rem;
			font-weight: 900;
			color: #083344;
			line-height: 1.8;
			overflow: hidden;
			text-overflow: ellipsis;
			white-space: nowrap;
		}

		.variant-row__meta {
			display: flex;
			flex-wrap: wrap;
			gap: 6px;
			margin-top: 4px;
			font-size: .70rem;
			color: #64748b;
		}

		.variant-pill {
			padding: 2px 7px;
			border-radius: 999px;
			background: #f8fafc;
			border: 1px solid #e2e8f0;
			white-space: nowrap;
			font-weight: 800;
		}

		.variant-pill--stock { background: #ecfdf5; color: #047857; border-color: #bbf7d0; }
		.variant-pill--selected { background: #eff6ff; color: #1d4ed8; border-color: #bfdbfe; }
		.variant-pill--muted { opacity: .66; }

		.variant-row__qty {
			display: grid;
			grid-template-columns: 36px 1fr 36px;
			gap: 6px;
			align-items: center;
			direction: ltr;
		}

		.variant-row__qty button,
		.variant-row__qty input {
			width: 100%;
			height: 36px;
			border-radius: 10px;
		}

		.qty-btn:disabled,
		.qty-input:disabled {
			opacity: .45;
			cursor: not-allowed;
		}

		@media (max-width: 991.98px) {
			.variant-modal-dialog {
				margin: 0;
				max-width: none;
				width: 100%;
				height: 100dvh;
			}

			.variant-modal-content {
				height: 100dvh;
				max-height: 100dvh;
				border-radius: 0;
			}
		}

		@media (max-width: 575.98px) {
			.variant-modal-dialog {
				margin: 0;
				max-width: none;
				width: 100%;
				height: 100dvh;
			}

			.variant-modal-content {
				height: 100dvh;
				max-height: 100dvh;
				border-radius: 0;
			}

			.variant-modal__search {
				grid-template-columns: 1fr;
				gap: 7px;
				padding: 8px 10px;
			}

			.variant-modal__body {
				padding: 8px 9px;
				max-height: none;
			}

			.variant-row {
				display: block;
				padding: 10px;
			}

			.variant-row__title {
				white-space: normal;
				font-size: .82rem;
				line-height: 1.8;
			}

			.variant-row__meta {
				gap: 5px;
				margin-top: 6px;
			}

			.variant-row__qty {
				margin-top: 8px;
				grid-template-columns: 42px 1fr 42px;
			}
		}

        .preinvoice-customer-heading {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 12px;
            margin-bottom: 10px;
        }
        .preinvoice-customer-heading .section-title {
            margin: 0;
        }
        .preinvoice-customer-add {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            gap: 5px;
            min-height: 36px;
            padding-inline: 12px;
            white-space: nowrap;
        }
        @media (max-width: 575.98px) {
            .preinvoice-customer-heading {
                flex-wrap: wrap;
            }
        }

	</style>

	<div class="container page-shell py-3">

		<div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-3">
			<div>
				<h1 class="page-title">{{ $isEdit ? 'ویرایش پیش‌فاکتور' : 'ثبت پیش‌فاکتور' }}</h1>
				@if($isEdit)
					<div class="hint mt-1">کد سند: {{ $order->uuid }} | وضعیت: {{ $order->status_label }}</div>
				@endif
			</div>
			<div class="d-flex align-items-center gap-2 flex-wrap">
				@unless($isEdit)
					<span class="autosave-pill" id="localDraftStatus">ذخیره خودکار فعال</span>
					<a href="{{ route('preinvoice.my.index', ['tab' => 'drafts']) }}" class="btn btn-sm btn-outline-primary rounded-3">پیش‌نویس‌های من</a>
                    @if(\App\Support\SalesWorkflow::canReview(auth()->user(), 'manager'))
                        <a href="{{ route('sales-workflow.index') }}" class="btn btn-sm btn-outline-primary rounded-3">صف مدیر فروش</a>
                    @endif
				@else
					<span class="autosave-pill is-saved" id="localDraftStatus">{{ $order->status_label }} · {{ $returnedByManager ? 'با حفظ مهلت رزرو اولیه' : 'ذخیره خودکار فعال' }}</span>
					@if($order->invoice)
						<span class="autosave-pill">فاکتور: {{ $order->invoice->uuid }}</span>
					@endif
				@endunless
			</div>
		</div>

        @if($order && $order->items->contains(fn($item) => $item->product?->uniform_sale_price !== null && (int) $item->price !== (int) $item->product->uniform_sale_price))
            <div class="alert alert-warning" role="alert">قیمت روز بعضی اقلام با قیمت ذخیره‌شدهٔ این پیش‌نویس متفاوت است. قیمت‌های ذخیره‌شده خودکار تغییر نکرده‌اند؛ پیش از ثبت نهایی، قیمت اقلام را بررسی و در صورت نیاز اصلاح کنید.</div>
        @endif
		<div class="local-draft-banner" id="localDraftBanner">
			<div class="d-flex justify-content-between align-items-center gap-2 flex-wrap">
				<div>
					<div class="fw-bold" style="color:var(--brand-darker)">پیش‌نویس ذخیره‌شده پیدا شد</div>
					<div class="hint mt-1" id="localDraftBannerText">پیش‌نویس موردنظر را از فهرست پیش‌نویس‌های من انتخاب کنید.</div>
				</div>
				<div class="d-flex gap-2 flex-wrap">
					<a href="{{ route('preinvoice.my.index', ['tab' => 'drafts']) }}" target="_blank" rel="noopener" class="btn btn-sm btn-primary rounded-3">مشاهده پیش‌نویس‌های من</a>
				</div>
			</div>
		</div>

		@if(session('success') && !$salesWorkflow)
			<div class="alert alert-success border-0 shadow-sm rounded-4 fw-bold py-2">✅ {{ session('success') }}</div>
		@endif

		@if(session('warning'))
			<div class="alert alert-warning border-0 shadow-sm rounded-4 fw-bold py-2" role="status">{{ session('warning') }}</div>
		@endif
		@if(session('error'))
			<div class="alert alert-danger border-0 shadow-sm rounded-4 fw-bold py-2" style="white-space:pre-wrap">{!! session('error') !!}</div>
		@endif
            @php
                $quotaErrorCode = (string) $errors->first('sales_quota');
                $quotaNeedsApproval = $quotaErrorCode === 'SALES_QUOTA_APPROVAL_REQUIRED';
                $quotaSetupUnavailable = $quotaErrorCode === 'SALES_QUOTA_APPROVAL_DISABLED';
                $dailyOrRangeLimit = (string) $errors->first('sales_limit') === 'SALES_LIMIT_DAILY_OR_RANGE';
                $showQuotaGuidance = $quotaNeedsApproval || $quotaSetupUnavailable || $dailyOrRangeLimit;
                $visibleErrorMessages = collect($errors->getMessages())->except(['sales_quota', 'sales_limit'])->flatten();
            @endphp
            @if($visibleErrorMessages->isNotEmpty())
                <div class="alert {{ $showQuotaGuidance ? 'alert-warning sales-quota-validation-warning' : 'alert-danger' }} border-0 shadow-sm rounded-4 py-2" id="topStockErrorSummary" role="{{ $showQuotaGuidance ? 'status' : 'alert' }}">
                    <div class="fw-bold mb-1">{{ $showQuotaGuidance ? 'توجه:' : 'ثبت انجام نشد:' }}</div>
                    @if(session('preinvoice_item_errors'))
                        <div class="d-flex align-items-center justify-content-between gap-2 flex-wrap">
                            <span>{{ count(session('preinvoice_item_errors', [])) }} قلم نیاز به اصلاح موجودی دارند.</span>
                            <label class="form-check small mb-0"><input class="form-check-input" type="checkbox" id="showOnlyStockErrors"> نمایش فقط اقلام دارای خطا</label>
                        </div>
                    @else
                        <ul class="mb-0">
                            @foreach($visibleErrorMessages as $error)
                                <li>{{ $error }}</li>
                            @endforeach
                        </ul>
                    @endif
                </div>
            @endif

        <dialog id="salesQuotaRequestDialog" class="sales-quota-request-dialog" dir="rtl" aria-labelledby="salesQuotaDialogTitle">
            <div class="sales-quota-request-dialog__inner">
                <header>
                    <div class="sales-quota-request-dialog__title">
                        <h3 id="salesQuotaDialogTitle">بررسی سهمیه مشتری</h3>
                        <span id="salesQuotaDocument"></span>
                    </div>
                    <ol id="salesQuotaLevels" aria-label="سطح تأیید سهمیه هفتگی" hidden>
                        <li><span>تا ۳۰٪</span><b>فروشنده</b></li>
                        <li><span>بیش از ۳۰٪ تا ۵۰٪</span><b>مدیر فروش</b></li>
                        <li><span>بیش از ۵۰٪ تا ۱۰۰٪</span><b>مدیر داخلی</b></li>
                    </ol>
                    <p id="salesQuotaRequestFeedback" role="status" aria-live="polite" hidden></p>
                </header>
                <div id="salesQuotaAdjustment" hidden>
                    <span id="salesQuotaAdjustmentText" role="status"></span>
                    <button type="button" id="salesQuotaUndo">برگرداندن</button>
                </div>
                <div id="salesQuotaRequestItems" tabindex="0" aria-label="اقلام نیازمند بررسی" hidden></div>
                <div id="salesQuotaRequestFields" hidden>
                    <label for="salesQuotaRequestReason">دلیل درخواست</label>
                    <textarea id="salesQuotaRequestReason" rows="2" minlength="5" maxlength="1500" required aria-describedby="salesQuotaRequestHelp" placeholder="مثلاً مشتری برای تکمیل سفارش به این تعداد نیاز دارد."></textarea>
                    <p id="salesQuotaRequestHelp"></p>
                </div>
                <div class="sales-quota-request-dialog__actions">
                    <button type="button" class="btn btn-light border" id="salesQuotaRequestClose">بازگشت به پیش‌فاکتور</button>
                    <button type="button" class="btn btn-light border" id="salesQuotaReviewRetry" hidden>بررسی دوباره</button>
                    <button type="button" class="btn btn-primary" id="salesQuotaRequestSubmit" disabled hidden>ارسال درخواست برای مدیر فروش</button>
                </div>
            </div>
        </dialog>

		<form action="{{ $isEdit ? route('preinvoice.draft.update', [$order->uuid], false) : route('preinvoice.draft.save', absolute: false) }}" method="POST" id="orderForm" autocomplete="off">
			@csrf
			@if($isEdit) @method('PUT') @endif

			<input type="hidden" name="customer_id" id="customer_id" value="{{ old('customer_id', $order->customer_id ?? '') }}">
			<input type="hidden" name="customer_name" id="customer_name" value="{{ old('customer_name', $order->customer_name ?? '') }}">
			<input type="hidden" name="customer_mobile" id="customer_mobile" value="{{ old('customer_mobile', $order->customer_mobile ?? '') }}">
			<input type="hidden" name="payment_status" value="pending">
			<input type="hidden" name="reservation_token" id="reservation_token" value="{{ old('reservation_token', $order->draft_token ?? '') }}">			<input type="hidden" name="autosave_uuid" id="autosave_uuid" value="{{ old('autosave_uuid') }}">
            <input type="hidden" name="autosave_version" id="autosave_version" value="{{ old('autosave_version') }}">
			<input type="hidden" name="discount_breakdown" id="discount_breakdown" value="">
			<input type="hidden" name="products_payload" id="products_payload" value="">
			<input type="hidden" name="products_payload_count" id="products_payload_count" value="0">
			<input type="hidden" name="products_payload_version" id="products_payload_version" value="1">
			<input type="hidden" name="products_payload_complete" id="products_payload_complete" value="0">
			<input type="hidden" name="products_payload_total_quantity" id="products_payload_total_quantity" value="0">
			<input type="hidden" name="products_payload_gross_total" id="products_payload_gross_total" value="0">



			<div class="soft-card compact-card mb-3">
				<div class="row g-2 align-items-end">
					<div class="col-lg-5">
						<div class="preinvoice-customer-heading">
							<h2 class="section-title mb-0">مشتری</h2>
							@if(\App\Support\PageAccessCatalog::userCanRoute(auth()->user(), 'persons.index'))
								@canPermission('customers.create')
									<a href="{{ $customersPageUrl }}" target="_blank" rel="noopener" class="btn btn-sm btn-outline-success rounded-3 preinvoice-customer-add text-nowrap flex-shrink-0">
										<span aria-hidden="true">＋</span> ثبت مشتری
									</a>
								@endcanPermission
							@endif
						</div>
						<select id="customer_search_select" class="form-select"></select>
						@include('preinvoice.partials.customer-sale-approval')
					</div>
					<div class="col-lg-7">
						<div id="customerSummaryBox" class="customer-box h-100 {{ old('customer_id') || $oldCustomerTitle ? 'is-selected' : '' }}">
							<div class="d-flex justify-content-between align-items-center gap-2 flex-wrap">
								<div>
									<div class="fw-bold" id="selectedCustomerTitle">
										@if($oldCustomerTitle)
											{{ $oldCustomerTitle }} @if($oldCustomerMobile) - {{ $oldCustomerMobile }} @endif
										@else هنوز مشتری انتخاب نشده است @endif
									</div>
									<div class="hint mt-1" id="customer_owner_hint"></div>
									<div class="hint mt-1" id="customer_balance_hint"></div>
									<div class="hint mt-1" id="customer_reservation_hint">سطح رزرو پس از انتخاب مشتری نمایش داده می‌شود.</div>
								</div>
								<button type="button" id="clearCustomerBtn" class="btn btn-sm btn-light border rounded-3">تغییر</button>
							</div>
						</div>
					</div>
				</div>
			</div>



			<div class="soft-card-lg product-focus mb-3">
				<div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-3">
					<div>
						<h2 class="section-title">کالاها</h2>
						<div class="hint mt-1">کد ۴ رقمی محصول مادر را وارد کنید</div>
					</div>

				</div>

				<div class="quick-area mb-3">
					<div class="row g-2 align-items-end">
						<div class="col-lg-4 col-sm-5">
							<label class="label-sm">کد محصول مادر</label>
							<input type="text" id="motherCodeInput" class="code-input" maxlength="4" inputmode="numeric" placeholder="4450">
						</div>
						<div class="col-lg-2 col-sm-3">
							<button type="button" id="findMotherBtn" class="find-btn w-100">مشاهده</button>
						</div>
						<div class="col-lg-6 col-sm-4">
							<label class="label-sm d-lg-none mt-2">جست‌وجوی حرفه‌ای کالا</label>
							<button type="button" id="openProductFinderBtn" class="btn btn-outline-primary finder-trigger w-100 mb-2 d-flex align-items-center justify-content-center gap-2" data-bs-toggle="modal" data-bs-target="#productFinderModal">
								<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><circle cx="11" cy="11" r="7"></circle><path d="m20 20-4-4"></path></svg>
								<span>یافتن کالا</span>
							</button>

							<div id="motherProductBox" style="display:none">
								<div class="customer-box is-selected d-flex justify-content-between align-items-center gap-2">
									<div>
										<div class="hint" style="font-size:.73rem">محصول انتخاب‌شده</div>
										<div class="fw-bold" id="motherProductTitle" style="font-size:.9rem">—</div>
										<div class="hint" id="motherProductCode">—</div>
									</div>
									<button type="button" id="openGroupPickerBtn" class="btn btn-sm btn-outline-primary rounded-3 fw-bold">انتخاب تنوع</button>
								</div>
							</div>
						</div>
					</div>

				</div>

				<div>
					<div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-2">
						<h2 class="section-title">سبد پیش‌فاکتور</h2>
						<div class="hint" id="orderItemsCountHint">۰ کالا</div>
					</div>
					<div id="groupSummaryList"></div>
					<div id="groupProductsInputs"></div>
				</div>
			</div>

            @unless($salesWorkflow)
			<div class="soft-card compact-card mb-3">
				<h2 class="section-title mb-1">یادداشت سفارش</h2>
				<div class="hint mb-2">مثلاً: ۲۰٪ نقدی، ۸۰٪ چک سه‌ماهه در سه فقره</div>
				<textarea id="payment_terms_note" name="payment_terms_note" class="form-control form-control-sm" rows="2" placeholder="مثلاً ۲۰٪ نقدی، ۸۰٪ چک سه‌ماهه در سه فقره...">{{ $oldPaymentTermsNote }}</textarea>
			</div>
            @endunless

            @if($salesWorkflow)
                <div class="soft-card compact-card mb-3">
                    @if($returnedByManager)
                        <input type="hidden" name="sales_referral_version" value="{{ old('sales_referral_version', \App\Support\SalesWorkflow::version($order)) }}">
                        <div class="alert alert-warning mb-2">
                            <strong>دلیل ارجاع مدیر فروش</strong>
                            <p class="mb-1">{{ data_get(collect($order->sales_history)->last(), 'note') }}</p>
                            @include('preinvoice.partials.reservation-countdown', ['order' => $order, 'compact' => true])
                        </div>
                    @endif
                    <label class="section-title mb-1" for="sales_note">توضیح برای مدیر فروش</label>
                    <div class="hint mb-2" id="salesNoteHint">هنگام ارسال الزامی است و در تاریخچهٔ سند ثبت می‌شود. تخفیف کل را مدیر فروش تعیین می‌کند.</div>
                    <textarea id="sales_note" name="sales_note" class="form-control form-control-sm" rows="2" maxlength="2000"
                        aria-describedby="salesNoteHint" placeholder="توافق با مشتری یا دلیل اصلاح سفارش">{{ $oldPaymentTermsNote }}</textarea>
                    @error('sales_note')<div class="text-danger mt-1">{{ $message }}</div>@enderror
                </div>
            @endif

            <section id="salesQuotaRequestPanel" class="sales-quota-request-panel" hidden
                     data-review="{{ $salesWorkflow ? 'manager' : 'finance' }}"
                data-error-code="{{ $errors->first('sales_quota') }}"
                data-preview-url="{{ route('preinvoice.quota-requests.preview', [], false) }}"
                data-request-url="{{ route('preinvoice.quota-requests.store', [], false) }}"
                data-status-url="{{ route('preinvoice.quota-requests.status', ['draftUuid' => '__UUID__'], false) }}"
                data-cancel-url-template="{{ route('preinvoice.quota-requests.cancel', ['uuid' => '__UUID__'], false) }}">
                <div role="status" aria-live="polite">
                    <strong data-sales-quota-title>سهمیه هفتگی مشتری</strong>
                    <p data-sales-quota-status></p>
                    <p data-sales-quota-reason hidden></p>
                    <p data-sales-quota-connection hidden></p>
                </div>
                <div class="sales-quota-request-actions">
                    <a href="{{ route('preinvoice.my.index') }}" class="btn btn-success" id="salesQuotaRequestFollowUp" hidden>پیگیری در پیش‌فاکتورهای من</a>
                    <button type="button" class="btn btn-warning" id="salesQuotaRequestOpen" hidden>بررسی سهمیه</button>
                    <button type="button" class="btn btn-light" id="salesQuotaRequestRefresh">بررسی وضعیت</button>
                    <button type="button" class="btn btn-outline-secondary" id="salesQuotaRequestCancel" hidden>لغو درخواست</button>
                </div>
            </section>

			<div class="soft-card final-card">
				<input type="hidden" name="discount_amount" id="discount" value="0">
				<div class="final-grid">

					<div>
						<label class="label-sm">جمع کل</label>
						<input type="text" name="total_price" id="total_price" class="form-control form-control-sm total-view" readonly value="0">
					</div>
					<div>
						<div class="d-flex flex-wrap gap-2">
                            @unless($returnedByManager)
								<button class="btn btn-outline-primary px-4 py-2 rounded-3 fw-bold" id="saveDraftBtn" name="intent" value="draft" disabled>ذخیره پیش‌نویس</button>
                            @endunless
							<button class="btn btn-primary px-4 py-2 rounded-3 fw-bold" id="submitOrderBtn" name="intent" value="submit" disabled>{{ $salesWorkflow ? ($returnedByManager ? 'ارسال مجدد به مدیر فروش' : 'ارسال به مدیر فروش') : 'ثبت نهایی و ارسال به مالی' }}</button>
						</div>
                        @if($salesWorkflow)
                            <div class="hint mt-2">{{ $returnedByManager ? 'ارسال مجدد مهلت رزرو را تمدید نمی‌کند.' : 'پس از ارسال، کالا برای ۲۴ ساعت رزرو می‌شود.' }}</div>
                        @else
						<div class="hint mt-2">با رزرو موجودی و بدون ارسال به مالی</div>
						<div class="hint">بررسی موجودی، رزرو رسمی و ارسال به مالی</div>
                        @endif
						<div class="submit-disabled-hint" id="submitHint">برای ثبت، مشتری و حداقل یک کالا لازم است.</div>
					</div>
				</div>
			</div>
		</form>
	</div>

	@include('preinvoice.partials.product-finder-modal')

	<div class="modal fade" id="groupPickerModal" tabindex="-1" aria-hidden="true">
		<div class="modal-dialog modal-xl variant-modal-dialog">
			<div class="modal-content variant-modal-content">
				<div class="modal-header picker-head variant-modal__header">
					<div>
						<h5 class="modal-title fw-bold" id="pickerModalTitle">انتخاب تنوع</h5>
						<div class="hint mt-1" id="pickerModalSubTitle">—</div>
                        <div id="pickerBundleContents"></div>
					</div>
					<button type="button" class="btn-close m-0" data-bs-dismiss="modal"></button>
				</div>

				<div class="variant-modal__search">
					<div class="picker-search-wrap">
						<input type="text" id="pickerSearchInput" class="picker-search" placeholder="جستجو در تنوع‌ها...">
						<button type="button" id="clearPickerSearchBtn" class="picker-search-clear" aria-label="پاک کردن جستجو">×</button>
					</div>
					<label class="stock-toggle" id="onlyInStockWrap">
						<input type="checkbox" id="onlyInStockToggle" checked>
						<span>فقط موجودها</span>
					</label>
				</div>

				<div class="modal-body variant-modal__body">
					<div id="pickerLoading" class="empty-state d-none">در حال دریافت کالاها...</div>

					<div class="variant-list" id="pickerTableWrap">
						<div id="groupPickerRows"></div>
					</div>
				</div>

				<div class="variant-modal__footer-extra">

					<div class="modal-summary-bar mt-2">
						<div class="summary-stat">
							<div class="s-label">ردیف انتخاب‌شده</div>
							<div class="s-val" id="modalSelectedRows">0</div>
						</div>
						<div class="summary-stat">
							<div class="s-label">جمع تعداد</div>
							<div class="s-val" id="modalTotalQty">0</div>
						</div>

						<div class="summary-stat">
							<div class="s-label">جمع نهایی</div>
							<div class="s-val" id="modalTotalAmount" style="color:var(--accent-dark)">0 ریال</div>
						</div>
					</div>
				</div>

				<div class="modal-footer variant-modal__footer" style="background:linear-gradient(180deg,#f9f6ee,#f3eee5);border-top:1px solid rgba(12,83,103,.08);">
					<button type="button" class="btn btn-light border rounded-3" id="clearPickerQtyBtn">پاک کردن</button>
					<button type="button" class="btn btn-outline-secondary rounded-3" data-bs-dismiss="modal">لغو</button>
					<button type="button" id="saveGroupSelectionBtn" class="btn btn-primary rounded-3 fw-bold px-4">افزودن به سبد</button>
				</div>
			</div>
		</div>
	</div>


	<script src="{{ asset('js/preinvoice-merge.js') }}"></script>
	<script src="{{ asset('js/preinvoice-stocktake-warning.js') }}?v=20261030"></script>
	<script src="{{ asset('js/variant-search.js') }}?v=20261018"></script>
	<script>
		window.PREINVOICE_BOOT = {
			api: {
				products: '/preinvoice/api/products',
				product: '/preinvoice/api/products',
				reservationsSync: @json(route('preinvoice.api.reservations.sync', absolute: false)),
				reservationsRelease: @json(route('preinvoice.api.reservations.release', absolute: false)),
				autosave: @json(route('preinvoice.autosave', absolute: false)),
				autosaveLatest: @json(route('preinvoice.autosave.latest', absolute: false)),
				autosaveDiscardBase: '/preinvoice/autosave',
				reservationsHeartbeat: @json(route('preinvoice.reservations.heartbeat', absolute: false)),
				reservationsReleaseToken: @json(route('preinvoice.reservations.release-token', absolute: false)),
				csrfToken: @json(route('session.csrf-token', absolute: false)),
				area: '/preinvoice/api/area',
				customers: '/preinvoice/api/customers',
				customer: '/preinvoice/api/customers'
			},
			initRows: @json($initRows),
			oldCustomerId: @json(old('customer_id', $order->customer_id ?? '')),
			oldCustomerName: @json(old('customer_name', $order->customer_name ?? '')),
			oldCustomerMobile: @json(old('customer_mobile', $order->customer_mobile ?? '')),
			oldPaymentTermsNote: @json($oldPaymentTermsNote),




			isEdit: @json($isEdit),
			orderUuid: @json($order->uuid ?? null),
			editAutosaveVersion: @json($editAutosaveVersion ?? null),
			orderStatus: @json($order->status ?? null)
		};

		const API = window.PREINVOICE_BOOT.api;
		const INIT_ROWS = window.PREINVOICE_BOOT.initRows || [];
		const OLD_CUSTOMER_ID = window.PREINVOICE_BOOT.oldCustomerId;
		const OLD_CUSTOMER_NAME = window.PREINVOICE_BOOT.oldCustomerName;
		const OLD_CUSTOMER_MOBILE = window.PREINVOICE_BOOT.oldCustomerMobile;




		const IS_EDIT = !!window.PREINVOICE_BOOT.isEdit;
        const SALES_WORKFLOW = @json($salesWorkflow);
        const ORDER_NOTE_ID = SALES_WORKFLOW ? 'sales_note' : 'payment_terms_note';
        const WORKFLOW_RESERVATION_HINT = @json($returnedByManager ? 'مهلت رزرو همان ۲۴ ساعت از ارسال اول است.' : 'رزرو کالا از زمان ارسال به مدیر فروش به مدت ۲۴ ساعت است.');
		const EDIT_ORDER_UUID = window.PREINVOICE_BOOT.orderUuid || null;
		const EDIT_AUTOSAVE_VERSION = window.PREINVOICE_BOOT.editAutosaveVersion || null;
		const ENABLE_SERVER_AUTOSAVE = !IS_EDIT || window.PREINVOICE_BOOT.orderStatus === 'draft';
		const SUBMIT_SUCCEEDED = @json(session()->pull('preinvoice_submit_succeeded', false));

		const productCache = new Map();

		let selectedMotherProduct = null;
		let activeProductId = null;
		let activeProduct = null;
		let activeModalItems = [];
		let modalQuantities = new Map();


		let modalOnlyInStock = true;

		let groupedSelections = {};
		let motherAutoTimer = null;
		let lastMotherAutoCode = '';
		let isSubmittingProgrammatically = false;
		let isHydratingLocalDraft = false;
		let isBootingPage = true;
		let localDraftSaveTimer = null;
		let isSavingGroupSelection = false;
		let isSwitchingBetweenProductModals = false;

		const groupPickerElement = document.getElementById('groupPickerModal');
		const groupPickerModal = bootstrap.Modal.getOrCreateInstance(groupPickerElement);

		function cleanupOrphanedProductModalArtifacts() {
			if (isSwitchingBetweenProductModals || document.querySelector('.modal.show')) return;
			document.querySelectorAll('.modal-backdrop').forEach(backdrop => backdrop.remove());
			document.body.classList.remove('modal-open');
			document.body.style.removeProperty('overflow');
			document.body.style.removeProperty('padding-right');
		}

		function scheduleProductModalCleanup() {
			requestAnimationFrame(() => {
				if (!isSwitchingBetweenProductModals && !document.querySelector('.modal.show')) {
					cleanupOrphanedProductModalArtifacts();
				}
			});
		}

		window.PreinvoiceProductModalLifecycle = {
			beginSwitch() { isSwitchingBetweenProductModals = true; },
			endSwitch() { isSwitchingBetweenProductModals = false; },
			scheduleCleanup: scheduleProductModalCleanup,
		};

		const RECENT_PRODUCTS_KEY = 'aria_preinvoice_recent_mothers_v3';
		const LOCAL_DRAFT_VERSION = 2;
		const LEGACY_LOCAL_DRAFT_KEY = 'aria_preinvoice_local_draft_create_v1';
		const LEGACY_RESERVATION_TOKEN_KEY = 'aria_preinvoice_reservation_token_v1_' + @json((string) auth()->id());
		const FORM_INSTANCE_KEY = 'aria_preinvoice_create_form_instance_v2';

		// A refresh keeps sessionStorage, whereas a new or duplicated tab starts a
		// navigation and gets an independent draft/token namespace.
		function createFormInstanceId() {
			const navigationType = performance.getEntriesByType?.('navigation')?.[0]?.type;
			let id = sessionStorage.getItem(FORM_INSTANCE_KEY);
			if (!id || navigationType === 'navigate') {
				id = window.crypto?.randomUUID ? window.crypto.randomUUID() : cryptoRandomUuidFallback();
				sessionStorage.setItem(FORM_INSTANCE_KEY, id);
			}
			return id;
		}
		const FORM_INSTANCE_ID = IS_EDIT ? 'edit-' + (EDIT_ORDER_UUID || 'current') : createFormInstanceId();
		const LOCAL_DRAFT_KEY = 'aria_preinvoice_local_draft_create_v2_' + FORM_INSTANCE_ID;
		const RESERVATION_TOKEN_KEY = 'aria_preinvoice_reservation_token_v2_' + FORM_INSTANCE_ID;

		// v1 state was shared between tabs; retire it, but never import its token or
		// draft into a v2 form namespace.
		if (!IS_EDIT && !localStorage.getItem(LOCAL_DRAFT_KEY)) {
			try {
				localStorage.removeItem(LEGACY_LOCAL_DRAFT_KEY);
				localStorage.removeItem(LEGACY_RESERVATION_TOKEN_KEY);
			} catch (e) {}
		}

		const SERVER_ITEM_ERRORS = @json(session('preinvoice_item_errors', []));

		class SessionChangedError extends Error {}
		class CsrfMismatchError extends Error {}

		function currentCsrfToken() {
			return document.querySelector('meta[name="csrf-token"]')?.content || '';
		}

		function preserveDraftAfterSessionChange() {
			try {
				if (hasAnyFormData()) {
					localStorage.setItem(LOCAL_DRAFT_KEY, JSON.stringify(collectLocalDraftPayload()));
				}
			} catch (e) {
				// Keep the visible form untouched even when browser storage is unavailable.
			}
			updateLocalDraftStatus('نشست منقضی شده؛ اطلاعات فرم محفوظ است', false);
		}

		function sessionChangedMessage() {
			return 'نشست کاربری شما تغییر کرده یا منقضی شده است. اطلاعات فرم محفوظ است؛ صفحه را دوباره بارگذاری و وارد حساب شوید.';
		}

		function jsonErrorMessage(errors, fallback = '') {
			const messages = [];
			const visit = value => {
				if (typeof value === 'string' && value.trim()) { messages.push(value.trim()); return; }
				if (Array.isArray(value)) { value.forEach(visit); return; }
				if (value && typeof value === 'object') {
					if (typeof value.message === 'string' && value.message.trim()) messages.push(value.message.trim());
					else Object.values(value).forEach(visit);
				}
			};
			visit(errors);
			return messages.join('\n') || fallback;
		}

		async function fetchJson(url, options = {}, allowErrorResponse = false) {
			const headers = new Headers(options.headers || {});
			headers.set('Accept', 'application/json');
			if (options.method && options.method.toUpperCase() !== 'GET') {
				headers.set('X-CSRF-TOKEN', currentCsrfToken());
			}
			const response = await fetch(url, {...options, headers, credentials: 'same-origin'});
			const contentType = response.headers.get('content-type') || '';
			if (response.status === 419) {
				throw new CsrfMismatchError('اعتبار امنیتی فرم تغییر کرده است. اطلاعات انتخاب‌شده محفوظ مانده؛ لطفاً دوباره تلاش کنید.');
			}
			if (response.status === 401 || response.redirected || !contentType.includes('application/json')) {
				preserveDraftAfterSessionChange();
				throw new SessionChangedError(sessionChangedMessage());
			}
			const json = await response.json();
			if (!allowErrorResponse && (!response.ok || json?.ok === false)) {
				throw new Error(jsonErrorMessage(json?.errors, json?.message || 'خطا در ارتباط با سرور.'));
			}
			return {response, json};
		}

		async function refreshCsrfToken() {
			const {json} = await fetchJson(API.csrfToken);
			if (!json?.csrf_token) {
				preserveDraftAfterSessionChange();
				throw new SessionChangedError(sessionChangedMessage());
			}
			const meta = document.querySelector('meta[name="csrf-token"]');
			const input = document.querySelector('#orderForm input[name="_token"]');
			if (meta) meta.content = json.csrf_token;
			if (input) input.value = json.csrf_token;
			return json.csrf_token;
		}

		function applyServerItemErrors() {
			if (!Array.isArray(SERVER_ITEM_ERRORS) || !SERVER_ITEM_ERRORS.length) return;
			const first = SERVER_ITEM_ERRORS[0];
			SERVER_ITEM_ERRORS.forEach(error => {
				const variantId = Number(error.variant_id || 0);
				if (!variantId) return;
				document.querySelectorAll(`[data-variant-pill="${variantId}"]`).forEach(pill => {
					pill.classList.add('border', 'border-danger', 'bg-danger-subtle');
					const msg = pill.querySelector('[data-stock-row-error]');
					if (msg) {
						msg.textContent = error.message || 'موجودی آزاد این تنوع کافی نیست.';
						msg.classList.remove('d-none');
					}
				});
			});
			const toggle = document.getElementById('showOnlyStockErrors');
			if (toggle) {
				toggle.addEventListener('change', () => {
					const errorVariants = new Set(SERVER_ITEM_ERRORS.map(e => String(Number(e.variant_id || 0))));
					document.querySelectorAll('[data-variant-pill]').forEach(pill => {
						pill.classList.toggle('d-none', toggle.checked && !errorVariants.has(String(Number(pill.dataset.variantPill || 0))));
					});
					document.querySelectorAll('[data-group-card]').forEach(card => {
						const hasVisible = !!card.querySelector('[data-variant-pill]:not(.d-none)');
						card.classList.toggle('d-none', toggle.checked && !hasVisible);
					});
				});
			}
			const firstPill = document.querySelector(`[data-variant-pill="${Number(first.variant_id || 0)}"]`);
			if (firstPill) {
				firstPill.closest('[data-group-card]')?.classList.add('is-open');
				firstPill.scrollIntoView({behavior: 'smooth', block: 'center'});
				firstPill.setAttribute('tabindex', '-1');
				firstPill.focus({preventScroll: true});
			}
		}

		const BROWSER_SESSION_KEY = 'aria_preinvoice_browser_session_v1';
		let isSyncingReservation = false;
		let currentAutosaveUuid = IS_EDIT ? EDIT_ORDER_UUID : (document.getElementById('autosave_uuid')?.value || null);
		let currentAutosaveVersion = IS_EDIT ? EDIT_AUTOSAVE_VERSION : (document.getElementById('autosave_version')?.value || null);
        let resolvePreinvoiceQuotaReady;
        window.PreinvoiceQuotaReady = new Promise(resolve => { resolvePreinvoiceQuotaReady = resolve; });
		let autosaveQueue = Promise.resolve();
		let confirmedAutosavePayload = null;
		let autosaveConflict = false;
		let collaborativeBase = null;
		let collaborativeBusy = false;
		let autosaveTimer = null;
		let autosaveDirty = false;
		let autosaveInFlight = false;
		let heartbeatTimer = null;


		function cryptoRandomUuidFallback() {
			return 'xxxxxxxx-xxxx-4xxx-yxxx-xxxxxxxxxxxx'.replace(/[xy]/g, function(c) {
				const r = Math.random() * 16 | 0;
				const v = c === 'x' ? r : (r & 0x3 | 0x8);
				return v.toString(16);
			});
		}

		function ensureReservationToken() {
			if (IS_EDIT) {
				const input = document.getElementById('reservation_token');
				if (!input.value) input.value = window.crypto?.randomUUID ? window.crypto.randomUUID() : cryptoRandomUuidFallback();
				return input.value;
			}
			let token = normalize(document.getElementById('reservation_token')?.value);
			if (!token) token = normalize(localStorage.getItem(RESERVATION_TOKEN_KEY));
			if (!token) token = window.crypto?.randomUUID ? window.crypto.randomUUID() : cryptoRandomUuidFallback();
			localStorage.setItem(RESERVATION_TOKEN_KEY, token);
			const input = document.getElementById('reservation_token');
			if (input) input.value = token;
			return token;
		}

		function browserSessionId() {
			let id = normalize(sessionStorage.getItem(BROWSER_SESSION_KEY));
			if (!id) {
				id = (crypto?.randomUUID ? crypto.randomUUID() : cryptoRandomUuidFallback());
				sessionStorage.setItem(BROWSER_SESSION_KEY, id);
			}
			return id;
		}

		function reservationItemsFromGroups(sourceGroups = groupedSelections) {
			const rows = [];
			Object.values(sourceGroups || {}).forEach(group => {
				const productId = Number(group?.product?.id || 0);
				if (!productId) return;
				(group.items || []).forEach(item => {
					const variantId = Number(item.variant_id || 0);
					const quantity = Number(item.quantity || 0);
					if (variantId > 0 && quantity > 0) {
						rows.push({ product_id: productId, variant_id: variantId, quantity,
							source_warehouse_id: Number(item.source_warehouse_id || 0) || null });
					}
				});
			});
			return rows;
		}

		async function postReservation(url, body, csrfRetry = true) {
			let result;
			try {
				result = await fetchJson(url, {
					credentials: 'same-origin',
					method: 'POST',
					headers: {
						'Accept': 'application/json',
						'Content-Type': 'application/json',
						'X-Requested-With': 'XMLHttpRequest'
					},
					body: JSON.stringify(body)
				}, true);
			} catch (error) {
				if (csrfRetry && error instanceof CsrfMismatchError) {
					await refreshCsrfToken();
					return postReservation(url, body, false);
				}
				if (error instanceof CsrfMismatchError) preserveDraftAfterSessionChange();
				throw error;
			}
			const {response: res, json} = result;
			if (!res.ok || json?.ok === false) {
				console.warn('[preinvoice autosave]', res.status, json?.code, json?.message, json?.errors);
				const error = new Error(jsonErrorMessage(json?.errors, json?.message || 'همگام‌سازی پیش‌نویس انجام نشد.'));
				error.itemErrors = json?.item_errors || [];
				if (error.itemErrors.length) showReservationItemErrors(error.itemErrors);
				throw error;
			}
			if (Object.prototype.hasOwnProperty.call(json || {}, 'stocktake_warning')) {
				globalThis.PreinvoiceStocktakeWarning?.render(json.stocktake_warning);
			}
			return json;
		}

		function showReservationItemErrors(errors) {
			(errors || []).forEach(error => {
				const variantId = Number(error?.variant_id || 0);
				document.querySelectorAll(`[data-variant-pill="${variantId}"]`).forEach(pill => {
					pill.classList.add('border', 'border-danger', 'bg-danger-subtle');
					const message = pill.querySelector('[data-stock-row-error]');
					if (message) {
						message.textContent = error.message || `موجودی قابل فروش: ${formatNum(error.available_quantity || 0)} | درخواست: ${formatNum(error.requested_quantity || 0)}`;
						message.classList.remove('d-none');
					}
					pill.scrollIntoView({behavior: 'smooth', block: 'center'});
				});
			});
		}


		let reservationSyncQueue = Promise.resolve();
		function syncDraftReservation(sourceGroups = groupedSelections) {
			const snapshot = JSON.parse(JSON.stringify(sourceGroups));
			const pending = reservationSyncQueue.then(() => sendDraftReservation(snapshot));
			reservationSyncQueue = pending.catch(() => {});
			return pending;
		}

		async function sendDraftReservation(sourceGroups) {
			// Draft editing is persistence-only. Stock is checked and officially reserved
			// by the server in the final submission transaction.
			if (!IS_EDIT) scheduleDbAutosave();
			return {ok: true, draft_reservation_disabled: true};
		}

		async function releaseDraftReservation() {
			const token = normalize(document.getElementById('reservation_token')?.value) || normalize(localStorage.getItem(RESERVATION_TOKEN_KEY));
			if (!token) return;
			await postReservation(API.reservationsRelease, { reservation_token: token, submission_token: token });
			localStorage.removeItem(RESERVATION_TOKEN_KEY);
			const input = document.getElementById('reservation_token');
			if (input) input.value = '';
			productCache.clear();
		}

		function toEnglishDigits(str) {
			return String(str || '').replace(/[۰-۹]/g, d => '۰۱۲۳۴۵۶۷۸۹'.indexOf(d)).replace(/[٠-٩]/g, d => '٠١٢٣٤٥٦٧٨٩'.indexOf(d));
		}

		function toInt(val) {
			const s = toEnglishDigits(val).replaceAll(',', '').replaceAll('٬', '').replaceAll('،', '').replace(/[^\d.-]/g, '').trim();
			const n = parseFloat(s);
			return Number.isFinite(n) ? Math.trunc(n) : 0;
		}

		function formatMoney(val) {
			return Number(val || 0).toLocaleString('fa-IR') + ' ریال';
		}

		function formatNum(val) {
			return Number(val || 0).toLocaleString('fa-IR');
		}

		function esc(val) {
			return String(val ?? '').replaceAll('&', '&amp;').replaceAll('<', '&lt;').replaceAll('>', '&gt;').replaceAll('"', '&quot;').replaceAll("'", '&#039;');
		}

		function normalize(val) {
			return String(val || '').trim();
		}

		function isEmptyLabel(value) {
			const v = normalize(value);
			return !v || v === '—' || v === '-' || v === 'بدون مدل' || v === 'عمومی';
		}


		function customerFullName(c) {
			if (!c) return '';
			const full = `${c.first_name || ''} ${c.last_name || ''}`.trim();
			return full || normalize(c.customer_name || c.name);
		}

		function productTitle(product) {
			return normalize(product?.title || product?.name) || 'بدون نام';
		}

		function productCode(product) {
			return normalize(product?.code || product?.sku || product?.short_code);
		}

		function getProductVarieties(product) {
			if (!product) return [];
			if (Array.isArray(product.varieties)) return product.varieties;
			if (Array.isArray(product.variants)) return product.variants;
			return [];
		}

		function variantId(v) {
			return Number(v?.id || 0);
		}

		function variantModel(v) {
			return normalize(v?.model_list_name || v?.model_name || v?.model_list?.name) || '—';
		}

		function variantDesign(v) {
			return normalize(v?.design_name || v?.pattern_name || v?.variety_name || v?.type_name) || '—';
		}

		function variantName(v) {
			return normalize(v?.variant_name || v?.color_name || v?.color || v?.name) || '—';
		}

		function variantPrice(v, product = null) {
			return Number(v?.sell_price ?? v?.price ?? product?.sell_price ?? product?.price ?? 0);
		}

		// Central rows use numeric keys; showroom rows use "variant:warehouse" keys.
		// Keeping the key per source prevents quantity edits leaking between warehouses.
		function pickerKey(value) {
			if (typeof value === 'string' && /^\d+:\d+$/.test(value)) return value;
			const id = typeof value === 'object' ? variantId(value) : Number(value);
			const sourceId = typeof value === 'object'
				? Number(value?.sales_source_warehouse_id ?? value?.source_warehouse_id ?? 0) : 0;
			return sourceId > 0 ? `${id}:${sourceId}` : id;
		}

		function variantAvailability(v) {
			const showroom = Number(v?.sales_source_warehouse_id ?? v?.source_warehouse_id ?? 0) > 0;
			const freeStock = Math.max(0, Number(showroom
				? (v?.showroom_free_stock ?? 0)
				: (v?.free_stock ?? v?.stock ?? v?.quantity ?? 0)) || 0);
			const currentTokenReserved = Math.max(0, Number(showroom
				? (v?.showroom_current_token_reserved ?? 0)
				: (v?.current_token_reserved ?? 0)) || 0);
			const maxSelectable = Math.max(0, Number(showroom
				? (v?.showroom_max_selectable_for_current_form ?? v?.showroom_sellable_stock ?? (freeStock + currentTokenReserved))
				: (v?.max_selectable_for_current_form ?? v?.sellable_stock ?? (freeStock + currentTokenReserved))) || 0);
			const totalReserved = Math.max(0, Number(showroom
				? (v?.showroom_total_reserved_including_current ?? v?.showroom_reserved ?? 0)
				: (v?.total_reserved_including_current ?? v?.reserved ?? 0)) || 0);
			const reservedByOthers = Math.max(0, Number(showroom
				? (v?.showroom_reserved_by_others ?? Math.max(0, totalReserved - currentTokenReserved))
				: (v?.reserved_by_others ?? Math.max(0, totalReserved - currentTokenReserved))) || 0);
			const totalStock = Math.max(0, Number(showroom
				? (v?.showroom_total_stock ?? (freeStock + totalReserved))
				: (v?.total_stock ?? (freeStock + totalReserved))) || 0);

			return {
				freeStock,
				currentTokenReserved,
				maxSelectable,
				reservedByOthers,
				totalReserved,
				totalStock,
			};
		}

		function variantStock(v) {
			return variantAvailability(v).maxSelectable;
		}

		function buildVariantTitle(v) {
			const model = variantModel(v);
			const design = variantDesign(v);
			const name = variantName(v);
			const parts = [];
			if (!isEmptyLabel(model)) parts.push(model);
			if (!isEmptyLabel(design)) parts.push(design);
			if (!isEmptyLabel(name)) parts.push(name);
			if (parts.length) return parts.join(' / ');
			return 'تنوع پیش‌فرض';
		}

		function groupRawSubtotal(group) {
			if (!group || !Array.isArray(group.items)) return 0;
			return group.items.reduce((sum, item) => sum + Number(item.quantity || 0) * Number(item.price || 0), 0);
		}


		function hasAnyFormData() {
			return !!(
				normalize(document.getElementById('customer_id')?.value) ||
				normalize(document.getElementById('customer_name')?.value) ||
				normalize(document.getElementById('customer_mobile')?.value) ||
				normalize(document.getElementById(ORDER_NOTE_ID)?.value) ||
				Object.keys(groupedSelections || {}).length
			);
		}

		function localDraftExists() {
			try {
				const raw = localStorage.getItem(LOCAL_DRAFT_KEY);
				if (!raw) return false;
				const data = JSON.parse(raw);
				return data && data.version === LOCAL_DRAFT_VERSION;
			} catch (e) {
				return false;
			}
		}

		function getLocalDraft() {
			try {
				const raw = localStorage.getItem(LOCAL_DRAFT_KEY);
				if (!raw) return null;
				const data = JSON.parse(raw);
				if (!data || data.version !== LOCAL_DRAFT_VERSION) return null;
				return data;
			} catch (e) {
				return null;
			}
		}

		async function removeLocalDraft(showMessage = true, releaseReservation = false) {
			localStorage.removeItem(LOCAL_DRAFT_KEY);
			hideLocalDraftBanner();
			if (releaseReservation) {
				try {
					await releaseDraftReservation();
				} catch (e) {
					alert(e.message || 'خطا در آزادسازی موجودی فریز شده.');
				}
			}
			if (showMessage) updateLocalDraftStatus('پیش‌نویس پاک شد', false);
		}

		function updateLocalDraftStatus(text, saved = false) {
			const el = document.getElementById('localDraftStatus');
			if (!el) return;
			el.textContent = text;
			el.classList.toggle('is-saved', !!saved);
		}

		function showLocalDraftBanner(message = '') {
			const banner = document.getElementById('localDraftBanner');
			const text = document.getElementById('localDraftBannerText');
			if (text) text.textContent = message || 'برای مشاهده، ادامه ویرایش یا حذف، پیش‌نویس موردنظر را از فهرست انتخاب کنید.';
			banner?.classList.add('is-visible');
		}

		function hideLocalDraftBanner() {
			document.getElementById('localDraftBanner')?.classList.remove('is-visible');
		}

		function collectLocalDraftPayload() {
			return {
				version: LOCAL_DRAFT_VERSION,
				autosave_uuid: currentAutosaveUuid,
				autosave_version: currentAutosaveVersion,
				saved_at: new Date().toISOString(),
				reservation_token: ensureReservationToken(),
                sale_authorization_context: document.getElementById('sale_authorization_context')?.value || null,
				customer: {
					id: document.getElementById('customer_id')?.value || '',
					name: document.getElementById('customer_name')?.value || '',
					mobile: document.getElementById('customer_mobile')?.value || '',
					title: document.getElementById('selectedCustomerTitle')?.textContent || '',
					balance_hint: document.getElementById('customer_balance_hint')?.textContent || '',
					reservation_hint: document.getElementById('customer_reservation_hint')?.textContent || ''
				},
				payment_terms_note: document.getElementById(ORDER_NOTE_ID)?.value || '',
				discount: {
					type: 'amount',
					value: 0
				},
				groupedSelections: groupedSelections || {}
			};
		}

		function collectProductsForAutosave() {
			const rows = [];
			Object.values(groupedSelections || {}).forEach(group => {
				const productId = Number(group.product?.id || 0);
				(group.items || []).forEach(item => {
					rows.push({
						id: productId,
						variety_id: Number(item.variant_id || 0),
						quantity: Number(item.quantity || 0),
						source_warehouse_id: Number(item.source_warehouse_id || 0) || null,
						price: Number(item.price || 0),
						line_discount_amount: 0
					});
				});
			});
			// Never turn malformed selections into a smaller, apparently valid snapshot.
			if (rows.some(row => !Number.isSafeInteger(row.id) || row.id <= 0 ||
				!Number.isSafeInteger(row.variety_id) || row.variety_id <= 0 ||
				!Number.isSafeInteger(row.quantity) || row.quantity <= 0 ||
				!Number.isSafeInteger(row.price) || row.price < 0)) {
				throw new Error('اطلاعات اقلام ناقص است؛ پیش‌نویس قبلی حفظ شد.');
			}
			return rows;
		}

		function collectAutosavePayload() {
			return {
				reservation_token: ensureReservationToken(),
                sale_authorization_context: document.getElementById('sale_authorization_context')?.value || null,
				edit_existing_draft: IS_EDIT ? 1 : 0,
				customer_id: document.getElementById('customer_id')?.value || null,
				customer_name: document.getElementById('customer_name')?.value || '',
				customer_mobile: document.getElementById('customer_mobile')?.value || '',
				payment_terms_note: document.getElementById(ORDER_NOTE_ID)?.value || '',
				discount_amount: toInt(document.getElementById('discount')?.value || 0),
				invoice_discount_type: 'amount',
				invoice_discount_value: 0,
				discount_breakdown: document.getElementById('discount_breakdown')?.value || '',
				products: collectProductsForAutosave()
			};
		}

		function confirmAutosaveChanges() {
			// Called only by explicit confirmation buttons, never by a timer or hydration.
			confirmedAutosavePayload = JSON.stringify(collectAutosavePayload());
		}

		function saveDbAutosaveNow() {
			// Returned/expired documents must retain their status until an explicit form submit.
			// The server autosave endpoint only accepts ordinary drafts.
			if (!ENABLE_SERVER_AUTOSAVE || window.PreinvoiceQuota?.isSubmitted()) return Promise.resolve();
			const pending = autosaveQueue.then(persistDbAutosave);
			autosaveQueue = pending.catch(() => {});
			return pending;
		}

		async function persistDbAutosave(retry = 0) {
			if (isBootingPage || isHydratingLocalDraft || isSubmittingProgrammatically ||
				(!hasAnyFormData() && !confirmedAutosavePayload)) return;
			if (autosaveConflict) {
				const message = 'پیشنویس سرور جدیدتر است؛ ذخیره خودکار تا بازیابی متوقف شد';
				updateLocalDraftStatus(message, false);
				throw new Error(message);
			}
			const snapshot = collectAutosavePayload();
			const signature = JSON.stringify(snapshot);
			const explicitlyConfirmed = signature === confirmedAutosavePayload;
			const payload = {
				...snapshot,
				draft_uuid: currentAutosaveUuid,
				base_version: currentAutosaveVersion,
				action: explicitlyConfirmed ? 'confirm_changes' : 'autosave'
			};
			autosaveDirty = false;
			updateLocalDraftStatus('در حال ذخیره...', false);
			const send = () => fetchJson(API.autosave, {
				credentials: 'same-origin',
				method: 'POST',
				keepalive: IS_EDIT,
				headers: {
					'Accept': 'application/json',
					'Content-Type': 'application/json',
					'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content || ''
				},
				body: JSON.stringify(payload)
			}, true);
			let result;
			autosaveInFlight = true;
			try {
				result = await send();
				if (result.json?.code === 'snapshot_reduction' && explicitlyConfirmed &&
					signature === confirmedAutosavePayload && signature === JSON.stringify(collectAutosavePayload())) {
					payload.confirmation_token = result.json.confirmation_token;
					result = await send();
				}
			} catch (error) {
				autosaveDirty = true;
				throw error;
			} finally {
				autosaveInFlight = false;
			}
			const {response: res, json} = result;
			if (!IS_EDIT && res.status === 409 && json?.code === 'draft_version_conflict' && retry < 3 && collaborativeBase) {
				await refreshCollaborativeDraft(true);
				return persistDbAutosave(retry + 1);
			}
			if (!res.ok || json?.ok === false) {
				autosaveConflict = res.status === 409;
				autosaveDirty = res.status >= 500;
				if (res.status === 409 && json?.code === 'draft_version_conflict') {
					const message = IS_EDIT
						? 'نسخه جدیدتری از این پیش‌نویس در سرور ذخیره شده است. برای جلوگیری از بازنویسی اطلاعات، ذخیره و ثبت در این صفحه متوقف شد. این صفحه را نبندید؛ فهرست پیش‌نویس‌ها را در زبانه جدید باز کنید و آخرین نسخه را بازیابی کنید.'
						: 'نسخه دیگری از این پیش‌نویس در سرور تغییر کرده است. آخرین نسخه را از فهرست پیش‌نویس‌ها بررسی و بازیابی کنید.';
					showLocalDraftBanner(message);
					updateLocalDraftStatus('نسخه سرور جدیدتر است؛ ذخیره تا بازیابی نسخه معتبر متوقف شد.', false);
				}
				throw new Error(json?.message || 'ذخیره انجام نشد؛ پیش‌نویس قبلی حفظ شد.');
			}
			if (Object.prototype.hasOwnProperty.call(json || {}, 'stocktake_warning')) {
				globalThis.PreinvoiceStocktakeWarning?.render(json.stocktake_warning);
			}
			currentAutosaveUuid = json.uuid || currentAutosaveUuid;
			currentAutosaveVersion = json.version;
            const autosaveVersionInput = document.getElementById('autosave_version');
            if (autosaveVersionInput) autosaveVersionInput.value = currentAutosaveVersion || '';
			if (json.draft_token && json.draft_token !== snapshot.reservation_token) {
				const tokenInput = document.getElementById('reservation_token');
				if (tokenInput) tokenInput.value = json.draft_token;
				localStorage.setItem(RESERVATION_TOKEN_KEY, json.draft_token);
			}
			collaborativeBase = structuredClone({
				...snapshot,
				reservation_token: json.draft_token || snapshot.reservation_token
			});
			if (confirmedAutosavePayload === signature) confirmedAutosavePayload = null;
			const autosaveInput = document.getElementById('autosave_uuid');
			if (autosaveInput) autosaveInput.value = currentAutosaveUuid || '';
            const versionInput = document.getElementById('autosave_version'); if (versionInput) versionInput.value = currentAutosaveVersion || '';
			const local = getLocalDraft();
			if (local && local.reservation_token === snapshot.reservation_token) {
				local.reservation_token = json.draft_token || snapshot.reservation_token;
				local.autosave_uuid = currentAutosaveUuid;
				local.autosave_version = currentAutosaveVersion;
				try { localStorage.setItem(LOCAL_DRAFT_KEY, JSON.stringify(local)); } catch (e) {}
			}
			const date = json.saved_at ? new Date(json.saved_at) : new Date();
			updateLocalDraftStatus('ذخیره شد در ' + date.toLocaleTimeString('fa-IR', {hour: '2-digit', minute: '2-digit'}), true);
		}

		function scheduleDbAutosave(delay = 1500) {
			if (!ENABLE_SERVER_AUTOSAVE || isSubmittingProgrammatically) return;
			autosaveDirty = true;
			clearTimeout(autosaveTimer);
			autosaveTimer = setTimeout(() => {
				// A timer is not explicit consent to reduce or delete saved content.
				saveDbAutosaveNow().catch(error => updateLocalDraftStatus(error.message, false));
			}, delay);
		}

		function saveLocalDraftNow() {
			if (isBootingPage || isHydratingLocalDraft || isSubmittingProgrammatically || window.PreinvoiceQuota?.isSubmitted()) return;

			if (IS_EDIT) {
				scheduleDbAutosave(0);
				return;
			}

			// خیلی مهم:
			// اگر فرم خالی بود، پیش‌نویس قبلی را پاک نمی‌کنیم.
			// فقط ذخیره انجام نمی‌دهیم.
			// حذف پیش‌نویس فقط با دکمه حذف یا بعد از ثبت موفق انجام می‌شود.
			if (!hasAnyFormData() && !confirmedAutosavePayload) {
				updateLocalDraftStatus('ذخیره خودکار فعال', false);
				return;
			}

			try {
				localStorage.setItem(LOCAL_DRAFT_KEY, JSON.stringify(collectLocalDraftPayload()));
				scheduleDbAutosave();
				updateLocalDraftStatus('ذخیره محلی انجام شد؛ در انتظار ذخیره سرور', false);
			} catch (e) {
				updateLocalDraftStatus('خطا در ذخیره محلی', false);
			}
		}

		function scheduleLocalDraftSave() {
			if (isBootingPage || isHydratingLocalDraft || isSubmittingProgrammatically) return;
            window.PreinvoiceQuota?.changed();
			if (IS_EDIT) {
				scheduleDbAutosave(300);
				return;
			}
			clearTimeout(localDraftSaveTimer);
			localDraftSaveTimer = setTimeout(saveLocalDraftNow, 350);
		}


		function setMotherSearchHintVisible(visible = true) {
			const hint = document.getElementById('motherSearchHint');
			if (hint) hint.style.display = visible ? '' : 'none';
		}

		function clearVisibleFormOnly() {
			customerSelectionVersion++;
			document.dispatchEvent(new CustomEvent('customer-sale-selection-cleared'));
			document.getElementById('customer_id').value = '';
			document.getElementById('customer_name').value = '';
			document.getElementById('customer_mobile').value = '';
			const paymentTermsEl = document.getElementById(ORDER_NOTE_ID);
			if (paymentTermsEl) paymentTermsEl.value = '';
			document.getElementById('selectedCustomerTitle').textContent = 'هنوز مشتری انتخاب نشده است';
			document.getElementById('customer_owner_hint').textContent = '';
			document.getElementById('customer_balance_hint').textContent = '';
			document.getElementById('customer_reservation_hint').textContent = 'سطح رزرو پس از انتخاب مشتری نمایش داده می‌شود.';
			document.getElementById('customerSummaryBox').classList.remove('is-selected');
			if (window.jQuery) $('#customer_search_select').val(null).trigger('change');


			groupedSelections = {};
			selectedMotherProduct = null;
			document.getElementById('motherCodeInput').value = '';
			document.getElementById('motherProductBox').style.display = 'none';
			setMotherSearchHintVisible(true);
		}


		async function applyLocalDraft(draft) {
			if (!draft) return;
			await autosaveQueue;
			isHydratingLocalDraft = true;
			collaborativeBase = null;
			currentAutosaveUuid = draft.autosave_uuid || null;
			currentAutosaveVersion = draft.autosave_version || null;
			autosaveConflict = false;
			confirmedAutosavePayload = null;
			document.getElementById('autosave_uuid').value = currentAutosaveUuid || '';
            const localVersionInput = document.getElementById('autosave_version'); if (localVersionInput) localVersionInput.value = currentAutosaveVersion || '';

			clearVisibleFormOnly();
            if (draft.sale_authorization_context) document.getElementById('sale_authorization_context').value = draft.sale_authorization_context;

			document.getElementById('customer_id').value = draft.customer?.id || '';
			document.getElementById('customer_name').value = draft.customer?.name || '';
			document.getElementById('customer_mobile').value = draft.customer?.mobile || '';

			const displayTitle = normalize(draft.customer?.title) || [draft.customer?.name, draft.customer?.mobile].filter(Boolean).join(' - ');
			if (displayTitle) {
				document.getElementById('selectedCustomerTitle').textContent = displayTitle;
				document.getElementById('customerSummaryBox').classList.add('is-selected');
			}
			document.getElementById('customer_balance_hint').textContent = draft.customer?.balance_hint || '';
			document.getElementById('customer_reservation_hint').textContent = SALES_WORKFLOW ? WORKFLOW_RESERVATION_HINT : draft.customer?.reservation_hint || 'سطح رزرو پس از انتخاب مشتری نمایش داده می‌شود.';

			if (draft.customer?.id && window.jQuery) {
				const optionText = displayTitle || draft.customer.id;
				const selectEl = document.getElementById('customer_search_select');
				selectEl.add(new Option(optionText, draft.customer.id, true, true));
				$('#customer_search_select').trigger('change');
			}
			const paymentTermsEl = document.getElementById(ORDER_NOTE_ID);
			if (paymentTermsEl) paymentTermsEl.value = draft.payment_terms_note || '';
			groupedSelections = draft.groupedSelections || {};

			if (draft.reservation_token) {
				document.getElementById('reservation_token').value = draft.reservation_token;
				localStorage.setItem(RESERVATION_TOKEN_KEY, draft.reservation_token);
			}
			try {
				await syncDraftReservation(groupedSelections);
			} catch (e) {
				alert(e.message || 'خطا در همگام‌سازی پیش‌نویس.');
			}
			renderGroupSummary();
			updateTotal();
			updateSubmitState();
			hideLocalDraftBanner();
			updateLocalDraftStatus('پیش‌نویس لود شد', true);

			isHydratingLocalDraft = false;
            window.dispatchEvent(new Event('preinvoice:quota-draft-ready'));
			scheduleLocalDraftSave();
		}

        // Older drafts can carry discounts that the current create form cannot edit.
		function requiresDiscountEditor(draft) {
            return Number(draft.discount?.value) > 0 || Number(draft.discount_amount) > 0
                || Object.values(draft.discount_breakdown?.groups || {}).some(group => Number(group?.discount_value) > 0)
                || Object.values(draft.items || {}).some(row => Number(row?.line_discount_amount) > 0);
        }

		async function applyDbAutosaveDraft(draft, synchronized = false) {
			if (!draft) return;
            if (!IS_EDIT && requiresDiscountEditor(draft)) {
                showLocalDraftBanner('این پیش‌نویس تخفیف دارد. برای حفظ اطلاعات آن، سند را از فهرست پیش‌نویس‌ها باز کنید.');
                return;
            }
			if (!synchronized) await autosaveQueue;
			isHydratingLocalDraft = true;
			collaborativeBase = null;
			currentAutosaveUuid = draft.uuid || null;
			currentAutosaveVersion = draft.version || null;
			autosaveConflict = false;
			confirmedAutosavePayload = null;
			const autosaveInput = document.getElementById('autosave_uuid');
			if (autosaveInput) autosaveInput.value = currentAutosaveUuid || '';
            const versionInput = document.getElementById('autosave_version'); if (versionInput) versionInput.value = currentAutosaveVersion || '';
			if (draft.draft_token) {
				document.getElementById('reservation_token').value = draft.draft_token;
				localStorage.setItem(RESERVATION_TOKEN_KEY, draft.draft_token);
			}
			clearVisibleFormOnly();
			document.getElementById('customer_id').value = draft.customer?.id || '';
			document.getElementById('customer_name').value = draft.customer?.name || '';
			document.getElementById('customer_mobile').value = draft.customer?.mobile || '';
			document.getElementById(ORDER_NOTE_ID).value = draft.payment_terms_note || '';
			groupedSelections = {};
			const clampedItems = [];
			for (const row of (draft.items || [])) {
				const productId = Number(row.product_id || 0);
				const draftVariantId = Number(row.variant_id || 0);
				if (!productId || !draftVariantId) continue;
				let product = null;
				try { product = await getProductDetails(productId, true); } catch (e) {}
				const varieties = getProductVarieties(product);
				const v = varieties.find(item => draftVariantId === variantId(item));
				if (!groupedSelections[productId]) {
                    // Preserve historical display metadata only. Discounts remain disabled in all outgoing payloads.
                    const savedGroup = Object.values(draft.discount_breakdown?.groups || {}).find(group => Number(group?.product_id) === productId);

					groupedSelections[productId] = {
						product: { id: productId, title: productTitle(product) || row.product?.title || ('محصول #' + productId), code: productCode(product) || row.product?.sku || '', bundle_contents: Array.isArray(product?.bundle_contents) ? product.bundle_contents : [] },
						discount_type: savedGroup?.discount_type || 'amount',
						discount_value: Number(savedGroup?.discount_value || 0),
						items: []
					};
				}
				const requestedQty = Number(row.quantity || 0);
				const availability = v ? variantAvailability(v) : null;
				const maxAllowed = availability ? Math.max(0, availability.maxSelectable) : requestedQty;
				const effectiveQty = requestedQty;
				const wasClamped = effectiveQty < requestedQty;
				if (wasClamped) {
					clampedItems.push({
						product: productTitle(product) || ('محصول #' + productId),
						variant: v ? buildVariantTitle(v) : ('تنوع #' + draftVariantId),
						requested: requestedQty,
						effective: effectiveQty,
					});
				}
				const warning = wasClamped
					? ` — تعداد از ${formatNum(requestedQty)} به ${formatNum(effectiveQty)} کاهش یافت`
					: (row.stock_warning ? ' — موجودی فعلی کافی نیست' : '');
				groupedSelections[productId].items.push({
					variant_id: draftVariantId,
					source_warehouse_id: Number(row.source_warehouse_id ?? row.sales_source_warehouse_id ?? 0) || null,
					quantity: effectiveQty,
					price: Number(row.price ?? (v ? variantPrice(v, product) : 0)),
					line_discount_amount: Number(row.line_discount_amount || 0),
					model: v ? variantModel(v) : '—',
					design: v ? variantDesign(v) : '—',
					variant: v ? variantName(v) : '—',
					label: (v ? buildVariantTitle(v) : 'تنوع پیش‌فرض') + warning
				});
			}
			renderGroupSummary();
			updateTotal();
			updateSubmitState();
			updateLocalDraftStatus('پیش‌نویس با رزرو موجودی بازیابی شد', true);
			isHydratingLocalDraft = false;
			collaborativeBase = collectAutosavePayload();
            window.dispatchEvent(new Event('preinvoice:quota-draft-ready'));
			if (!synchronized) updateLocalDraftStatus('پیش‌نویس بازیابی شد', true);
		}

		function draftToCollaborativePayload(draft) {
			return {
				reservation_token: draft.draft_token || ensureReservationToken(),
				customer_id: draft.customer?.id ? String(draft.customer.id) : null,
				customer_name: draft.customer?.name || '', customer_mobile: draft.customer?.mobile || '',
				payment_terms_note: draft.payment_terms_note || '',
				discount_amount: 0,
				invoice_discount_type: 'amount',
				invoice_discount_value: 0,
				discount_breakdown: JSON.stringify({}),
				products: (draft.items || []).map(row => ({id: Number(row.product_id), variety_id: Number(row.variant_id),
					quantity: Number(row.quantity), source_warehouse_id: Number(row.source_warehouse_id ?? row.sales_source_warehouse_id ?? 0) || null,
					price: Number(row.price), line_discount_amount: 0}))
			};
		}

		function applyCollaborativePayload(payload, remoteDraft) {
			isHydratingLocalDraft = true;
			try {
				for (const key of ['customer_id', 'customer_name', 'customer_mobile', 'payment_terms_note']) {
					const input = document.getElementById(key); if (input) input.value = payload[key] || '';
				}
				document.getElementById('selectedCustomerTitle').textContent = [payload.customer_name, payload.customer_mobile].filter(Boolean).join(' - ');
				const previous = groupedSelections;
				groupedSelections = {};
				for (const row of payload.products) {
					const oldGroup = previous[row.id];
					const oldItem = oldGroup?.items?.find(item => Number(item.variant_id) === row.variety_id &&
						(Number(item.source_warehouse_id || 0) || null) === (Number(row.source_warehouse_id || 0) || null));
					if (!groupedSelections[row.id]) groupedSelections[row.id] = {
						product: oldGroup?.product || {id: row.id, title: remoteDraft?.items?.find(item => Number(item.product_id) === row.id)?.product?.title || 'محصول #' + row.id, code: ''},
						discount_type: 'amount',
						discount_value: 0, items: []
					};
					groupedSelections[row.id].items.push({...oldItem, variant_id: row.variety_id,
						source_warehouse_id: Number(row.source_warehouse_id || 0) || null,
						quantity: row.quantity, price: row.price, line_discount_amount: 0,
						label: oldItem?.label || 'تنوع #' + row.variety_id});
				}
				renderGroupSummary(); updateTotal(); updateSubmitState();
			} finally { isHydratingLocalDraft = false; }
		}

		async function refreshCollaborativeDraft(resolveConflicts = false) {
			if (!currentAutosaveUuid || IS_EDIT || isHydratingLocalDraft || isSubmittingProgrammatically || collaborativeBusy || window.PreinvoiceQuota?.isSubmitted()) return;
			collaborativeBusy = true;
			try {
				const remoteDraft = await fetchFreshDbAutosaveDraft(currentAutosaveUuid);
				if (!remoteDraft) {
					autosaveConflict = true;
					updateLocalDraftStatus('این پیش‌نویس ثبت یا حذف شده است؛ سند را از فهرست باز کنید. اطلاعات محلی حفظ شد.', false);
					return;
				}
				if (remoteDraft.version === currentAutosaveVersion) return;

				const local = collectAutosavePayload();
				const localSignature = JSON.stringify(local);
				if (!collaborativeBase) {
					autosaveConflict = true;
					showDbAutosaveBanner(remoteDraft);
					return;
				}
				const remote = draftToCollaborativePayload(remoteDraft);
				const base = structuredClone(collaborativeBase);
				for (const value of [base, local, remote]) {
					value.product_discounts = {};
					value.invoice_discount_type = 'amount';
					value.invoice_discount_value = 0;
					delete value.discount_amount; delete value.discount_breakdown;
				}
				const conflicts = [];
				const merged = PreinvoiceMerge.merge(base, local, remote, '', conflicts);
				if (conflicts.length && !resolveConflicts) {
					updateLocalDraftStatus('تغییر هم‌زمان در همان فیلد؛ هنگام ذخیره انتخاب شما پرسیده می‌شود.', false);
					return;
				}
				let chosen = merged;
				if (conflicts.length && !confirm('همان فیلد در تب دیگری تغییر کرده است. تغییرات شما روی فیلدهای مشترک اعمال شود؟ لغو: نسخه سرور نگه داشته شود.')) {
					chosen = PreinvoiceMerge.merge(base, remote, local, '', []);
				}
				if (JSON.stringify(collectAutosavePayload()) !== localSignature) return;
				applyCollaborativePayload(chosen, remoteDraft);
				currentAutosaveVersion = remoteDraft.version;
                window.PreinvoiceQuota?.changed();
				collaborativeBase = draftToCollaborativePayload(remoteDraft);
				autosaveConflict = false;
				autosaveDirty = !PreinvoiceMerge.equal(chosen, remote);
				if (!resolveConflicts && autosaveDirty) scheduleDbAutosave();
				updateLocalDraftStatus('تغییرات تب دیگر دریافت شد', true);
			} finally { collaborativeBusy = false; }
		}

		setInterval(() => {
			if (!document.hidden && !collaborativeBusy && !isHydratingLocalDraft) {
				const pending = autosaveQueue.then(() => refreshCollaborativeDraft(false));
				autosaveQueue = pending.catch(error => updateLocalDraftStatus(error.message, false));
			}
		}, 3000);

		let latestDbAutosaveDraft = null;

		function showDbAutosaveBanner(draft) {
			showLocalDraftBanner();
		}

		async function loadLatestDbAutosaveBanner() {
			if (IS_EDIT) return;
			try {
				const {json} = await fetchJson(API.autosaveLatest);
				if (!json?.draft) return;
				latestDbAutosaveDraft = json.draft;
				showDbAutosaveBanner(json.draft);
			} catch (e) {}
		}

		async function fetchFreshDbAutosaveDraft(uuid) {
			const params = new URLSearchParams();
			if (uuid) params.set('draft_uuid', uuid);
			const {json} = await fetchJson(API.autosaveLatest + (params.size ? '?' + params.toString() : ''));
			return json?.draft || null;
		}

		function flushEditDraftAutosaveOnExit() {
			if (!ENABLE_SERVER_AUTOSAVE || !IS_EDIT || isSubmittingProgrammatically || isBootingPage || autosaveConflict || !autosaveDirty || autosaveInFlight) return;
			if (!currentAutosaveUuid || !currentAutosaveVersion) return;

			let snapshot;
			try {
				snapshot = collectAutosavePayload();
			} catch (e) {
				return;
			}

			clearTimeout(autosaveTimer);
			autosaveDirty = false;
			const payload = {
				...snapshot,
				draft_uuid: currentAutosaveUuid,
				base_version: currentAutosaveVersion,
				action: 'autosave'
			};

			fetch(API.autosave, {
				credentials: 'same-origin',
				method: 'POST',
				keepalive: true,
				headers: {
					'Accept': 'application/json',
					'Content-Type': 'application/json',
					'X-CSRF-TOKEN': currentCsrfToken()
				},
				body: JSON.stringify(payload)
			}).catch(() => {});
		}

		function bindLocalDraftEvents() {
			[ORDER_NOTE_ID].forEach(id => {
				const el = document.getElementById(id);
				if (!el) return;
				el.addEventListener('change', scheduleLocalDraftSave);
				el.addEventListener('input', scheduleLocalDraftSave);
			});

			window.addEventListener('beforeunload', function() {
				if (IS_EDIT) flushEditDraftAutosaveOnExit();
				else saveLocalDraftNow();
			});
			window.addEventListener('pagehide', function() {
				flushEditDraftAutosaveOnExit();
				releaseTokenWithBeacon();
			});
			window.addEventListener('beforeunload', releaseTokenWithBeacon);
			window.addEventListener('pageshow', function(event) {
				if (IS_EDIT && event.persisted) window.location.reload();
			});
			startReservationHeartbeat();
			setInterval(() => {
				if (autosaveDirty) {
					saveDbAutosaveNow().catch(error => updateLocalDraftStatus(error.message, false));
				}
			}, 30000);
		}

		function releaseTokenWithBeacon() {
			if (isSubmittingProgrammatically || window.PreinvoiceQuota?.isSubmitted()) return;
			const token = normalize(document.getElementById('reservation_token')?.value) || normalize(localStorage.getItem(RESERVATION_TOKEN_KEY));
			if (!token || !navigator.sendBeacon) return;
			const payload = new FormData();
			payload.append('token', token);
			payload.append('_token', document.querySelector('meta[name="csrf-token"]')?.content || '');
			navigator.sendBeacon(API.reservationsReleaseToken, payload);
		}

		function startReservationHeartbeat() {
			const beat = async () => {
				const token = normalize(document.getElementById('reservation_token')?.value) || normalize(localStorage.getItem(RESERVATION_TOKEN_KEY));
				if (!token) return;
				try {
					await postReservation(API.reservationsHeartbeat, {token, browser_session_id: browserSessionId()});
				} catch (e) {
					console.warn('reservation heartbeat failed', e);
				}
			};
			beat();
			heartbeatTimer = setInterval(beat, 30000);
		}


		async function getProductDetails(productId, fresh = false) {
			const id = String(productId || '');
			if (!id) return null;
			const token = ensureReservationToken();
			const availabilityScope = selectedMotherProduct?._finder_include_unavailable ? 'all' : 'available';
			const cacheKey = id + ':' + token + ':' + (IS_EDIT ? (EDIT_ORDER_UUID || '') : '') + ':' + availabilityScope;
			if (!fresh && productCache.has(cacheKey)) return productCache.get(cacheKey);
			const params = new URLSearchParams();
			if (token) params.set('reservation_token', token);
			if (IS_EDIT && EDIT_ORDER_UUID) params.set('preinvoice_uuid', EDIT_ORDER_UUID);
			if (selectedMotherProduct?._finder_include_unavailable) params.set('include_unavailable', '1');
			if (fresh) params.set('_', Date.now());
			const qs = params.toString();
			const url = API.product + '/' + encodeURIComponent(id) + (qs ? '?' + qs : '');
			const res = await fetch(url, {
				headers: {
					'Accept': 'application/json'
				}
			});
			const json = await res.json();
			const product = json?.data?.product || null;
			if (product) productCache.set(cacheKey, product);
			return product;
		}

		async function searchProducts(query) {
			const res = await fetch(API.products + '?q=' + encodeURIComponent(query), {
				headers: {
					'Accept': 'application/json'
				}
			});
			const json = await res.json();
			return json?.data?.products?.data || [];
		}

		function applyMotherProduct(product, autoOpen = true) {
			if (!product) return;
			selectedMotherProduct = product;
			setMotherSearchHintVisible(false);
			document.getElementById('motherProductBox').style.display = 'block';
			document.getElementById('motherProductTitle').textContent = productTitle(product);
			document.getElementById('motherProductCode').textContent = 'کد: ' + (productCode(product) || '—');
			const codeInput = document.getElementById('motherCodeInput');
			if (codeInput && productCode(product)) codeInput.value = String(productCode(product)).replace(/\D/g, '').slice(-4);
			saveRecentProduct(product);
			if (autoOpen) openGroupPicker(product.id);
		}

		function initSelect2Basic(selectEl, placeholder) {
			if (!window.jQuery || !window.jQuery.fn?.select2 || !selectEl) return;
			const $el = $(selectEl);
			if ($el.hasClass('select2-hidden-accessible')) {
				$el.off('select2:select select2:clear');
				$el.select2('destroy');
			}
			$el.select2({
				width: '100%',
				dir: 'rtl',
				placeholder,
				allowClear: true
			});
			$el.on('select2:select select2:clear', function() {
				this.dispatchEvent(new Event('change', {
					bubbles: true
				}));
			});
		}


		function reservationTierLabel(c) {
			return normalize(c?.reservation_tier_label) || 'معمولی پیش‌فرض';
		}

		function reservationDurationShort(c) {
			const full = normalize(c?.reservation_duration_label) || 'رزرو ۳ ساعته';
			if (full.includes('بدون محدودیت')) return 'بدون محدودیت زمانی';
			if (full.includes('۱') || full.includes('1')) return '۱ ساعت';
			return '۳ ساعت';
		}

		function applyCustomerToForm(c) {
			if (!c) return;
			const name = customerFullName(c);
			const mobile = normalize(c.mobile);
			document.getElementById('customer_id').value = c.id || '';
			document.getElementById('customer_name').value = name;
			document.getElementById('customer_mobile').value = mobile;
			document.getElementById('selectedCustomerTitle').textContent = name + (mobile ? ' - ' + mobile : '');
			document.getElementById('customer_owner_hint').textContent = 'مسئول مشتری: ' + (normalize(c.owner_name) || 'تعیین نشده؛ نیازمند تخصیص مشتری');
			document.getElementById('customer_balance_hint').textContent = 'مانده حساب: ' + formatMoney(c.balance || 0);
			document.getElementById('customer_reservation_hint').textContent = SALES_WORKFLOW ? WORKFLOW_RESERVATION_HINT : 'سطح رزرو: ' + reservationTierLabel(c) + ' | مدت رزرو پس از ثبت نهایی: ' + reservationDurationShort(c);
			document.getElementById('customerSummaryBox').classList.add('is-selected');
			updateSubmitState();
			scheduleLocalDraftSave();
		}

		let customerSelectionVersion = 0;
		function clearCustomer() {
			customerSelectionVersion++;
			document.dispatchEvent(new CustomEvent('customer-sale-selection-cleared'));
			document.getElementById('customer_id').value = '';
			document.getElementById('customer_name').value = '';
			document.getElementById('customer_mobile').value = '';
			document.getElementById('selectedCustomerTitle').textContent = 'هنوز مشتری انتخاب نشده است';
			document.getElementById('customer_owner_hint').textContent = '';
			document.getElementById('customer_balance_hint').textContent = '';
			document.getElementById('customer_reservation_hint').textContent = 'سطح رزرو پس از انتخاب مشتری نمایش داده می‌شود.';
			document.getElementById('customerSummaryBox').classList.remove('is-selected');
			if (window.jQuery) $('#customer_search_select').val(null).trigger('change');
			updateSubmitState();
			scheduleLocalDraftSave();
		}

		function preloadCustomerOption(selectEl, customer) {
			if (!selectEl || !customer || !window.jQuery) return;
			const text = customerFullName(customer) + (customer.mobile ? ' - ' + customer.mobile : '');
			selectEl.add(new Option(text, customer.id, true, true));
			$(selectEl).trigger('change');
		}

        function customerReadUrl(id) {
            const params = new URLSearchParams({sale_authorization_context:document.getElementById('sale_authorization_context')?.value || ''});
            const draft = currentAutosaveUuid || EDIT_ORDER_UUID;
            if (draft) params.set('draft_uuid', draft);
            return API.customer + '/' + encodeURIComponent(id) + '?' + params;
        }
        document.addEventListener('customer-sale-approved', function (e) {
            applyCustomerToForm(e.detail);
            preloadCustomerOption(document.getElementById('customer_search_select'), e.detail);
            confirmAutosaveChanges();
            scheduleLocalDraftSave();
        });
		function initCustomerSearch() {
			const selectEl = document.getElementById('customer_search_select');
			if (!window.jQuery || !window.jQuery.fn?.select2) return;
			$(selectEl).select2({
				width: '100%',
				dir: 'rtl',
				placeholder: 'نام، موبایل یا کد مشتری…',
				allowClear: true,
				minimumInputLength: 1,
				ajax: {
					url: API.customers,
					dataType: 'json',
					delay: 250,
					data: params => ({
						q: params.term || ''
					}),
					processResults: resp => {
						const items = resp?.data?.customers || [];
						return {
							results: items.map(c => ({
								...c,
								text: customerFullName(c) + (c.code ? ' · کد ' + c.code : '') + (c.mobile ? ' · ' + c.mobile : '') + (c.is_active === false ? ' · مشتری غیرفعال' : '') + (c.requires_approval ? ' · ' + (c.owner_name ? 'مسئول: ' + c.owner_name : 'نیازمند تخصیص') : '')
							}))
						};
					}
				}
			});
			$(selectEl).on('select2:select', async function(e) {
				const choice = e?.params?.data;
				const id = choice?.id;
				if (!id) return;
				clearCustomer();
				const version = customerSelectionVersion;
				selectEl.add(new Option(choice.text, id, true, true));
				$(selectEl).trigger('change');
				if (choice.requires_approval) {
					document.dispatchEvent(new CustomEvent('customer-sale-approval-required', {detail: choice}));
					return;
				}
				try {
					const res = await fetch(customerReadUrl(id), {
						headers: {
							'Accept': 'application/json'
						}
					});
					const json = await res.json();
					const customer = json?.data?.customer || null;
					if (res.ok && customer && version === customerSelectionVersion) applyCustomerToForm(customer);
				} catch (error) {}
			});
			$(selectEl).on('select2:clear', clearCustomer);
		}

		async function loadOldCustomer() {
			const version = customerSelectionVersion;
			const cid = document.getElementById('customer_id').value || OLD_CUSTOMER_ID || '';
			if (!cid) return;
			try {
				const res = await fetch(customerReadUrl(cid), {
					headers: {
						'Accept': 'application/json'
					}
				});
				const json = await res.json();
				const customer = json?.data?.customer || null;
				if (res.ok && customer && version === customerSelectionVersion) {
					applyCustomerToForm(customer);
					preloadCustomerOption(document.getElementById('customer_search_select'), customer);
				}
			} catch (e) {}
		}

		function getRecentProducts() {
			return [];
		}

		function saveRecentProduct(product) {
			// حذف بخش «آخرین سرچ‌ها» برای خلوت‌تر شدن صفحه.
			return;
		}

		function renderRecentProducts() {
			document.getElementById('recentProductsWrap')?.remove();
		}

		async function findMotherProductByCode(autoOpen = false) {
			const input = document.getElementById('motherCodeInput');
			const code = toEnglishDigits(input.value).replace(/\D/g, '').slice(0, 4);
			input.value = code;
			if (code.length !== 4) {
				if (!autoOpen) {
					alert('کد مادر باید ۴ رقم باشد.');
					input.focus();
				}
				return;
			}
			const btn = document.getElementById('findMotherBtn');
			const originalText = btn.textContent;
			btn.disabled = true;
			btn.textContent = '...';
			try {
				const rows = await searchProducts(code);
				selectedMotherProduct = rows.find(p => String(productCode(p)).trim() === code) || rows.find(p => String(p.code || '').trim() === code) || rows.find(p => String(p.sku || '').trim() === code) || rows[0] || null;
				if (!selectedMotherProduct) {
					document.getElementById('motherProductBox').style.display = 'none';
					setMotherSearchHintVisible(true);
					if (!autoOpen) {
						alert('محصول مادری با این کد پیدا نشد.');
						input.select();
					}
					return;
				}
				setMotherSearchHintVisible(false);
				document.getElementById('motherProductBox').style.display = 'block';
				document.getElementById('motherProductTitle').textContent = productTitle(selectedMotherProduct);
				document.getElementById('motherProductCode').textContent = 'کد: ' + (productCode(selectedMotherProduct) || code);
				saveRecentProduct(selectedMotherProduct);
				if (autoOpen) {
					await openGroupPicker(selectedMotherProduct.id);
				} else {
					setTimeout(() => document.getElementById('openGroupPickerBtn').focus(), 50);
				}
			} catch (e) {
				if (!autoOpen) alert('خطا در جستجو. دوباره تلاش کنید.');
			} finally {
				btn.disabled = false;
				btn.textContent = originalText;
			}
		}

		async function openGroupPicker(productId = null) {
			const targetId = productId || selectedMotherProduct?.id;
			if (!targetId) return;
			activeProductId = Number(targetId);
			activeProduct = groupedSelections[activeProductId]?.product || selectedMotherProduct || null;
			document.getElementById('pickerLoading').classList.remove('d-none');
            document.getElementById('pickerBundleContents').innerHTML = '';
			document.getElementById('pickerTableWrap').classList.add('d-none');
			document.getElementById('groupPickerRows').innerHTML = '';
			document.getElementById('pickerSearchInput').value = Number(selectedMotherProduct?.id) === activeProductId ? (selectedMotherProduct?._finder_query || '') : '';
			document.getElementById('onlyInStockToggle').checked = true;
			modalOnlyInStock = true;
			groupPickerModal.show();
			try {
				const product = await getProductDetails(activeProductId);
				if (!product) {
					alert('اطلاعات محصول دریافت نشد.');
					groupPickerModal.hide();
					return;
				}
				activeProduct = product;
				activeModalItems = getProductVarieties(product);
				modalQuantities = new Map();
				const oldItems = groupedSelections[activeProductId]?.items || [];
				oldItems.forEach(item => modalQuantities.set(pickerKey({id: item.variant_id,
					source_warehouse_id: item.source_warehouse_id}), Number(item.quantity || 0)));
				document.getElementById('pickerModalTitle').textContent = productTitle(product);
				document.getElementById('pickerModalSubTitle').textContent = 'کد: ' + (productCode(product) || '—') + ' | ' + formatNum(activeModalItems.length) + ' تنوع';
                document.getElementById('pickerBundleContents').innerHTML = bundlePillsHtml(product.bundle_contents);
				saveRecentProduct(product);
				renderPickerRows();
				updateModalSummary();
				document.getElementById('pickerLoading').classList.add('d-none');
				document.getElementById('pickerTableWrap').classList.remove('d-none');
				setTimeout(() => document.getElementById('pickerSearchInput').focus(), 200);
			} catch (e) {
				alert('خطا در باز کردن لیست.');
				groupPickerModal.hide();
			}
		}

		function pickerSourceRows() {
			return activeModalItems.flatMap(v => {
				// A pre-split server row is already tied to one warehouse.
				if (Number(v.sales_source_warehouse_id ?? v.source_warehouse_id ?? 0) > 0) return [v];
				const central = {...v, sales_source_warehouse_id: null};
				const showroomId = Number(v.showroom_warehouse_id || 0);
				return showroomId > 0 ? [central, {...v, sales_source_warehouse_id: showroomId}] : [central];
			});
		}

		function filteredModalItems() {
			const q = document.getElementById('pickerSearchInput').value;
			return pickerSourceRows().filter(v => {
				const availability = variantAvailability(v);
				if (modalOnlyInStock && availability.maxSelectable <= 0 && Number(modalQuantities.get(pickerKey(v)) || 0) <= 0) return false;
				if (!q) return true;
				return window.InventoryVariantSearch.matches(q, [variantModel(v), variantDesign(v), variantName(v), v?.sku, v?.code, v?.variant_code, v?.variety_code, v?.barcode]);
			});
		}

		function modalMaxQty(v) {
			const currentQty = Number(modalQuantities.get(pickerKey(v)) || 0);
			return Math.max(variantStock(v), currentQty);
		}

        // Same compact recipe chips in picker, collapsed pre-invoice groups and product list.
        function bundlePillsHtml(parts, bundleCount = 1) {
            if (!Array.isArray(parts) || !parts.length) return '';
            const chips = parts.filter(p => Number(p.quantity_per_bundle ?? p.quantity ?? 0) > 0).map(p => {
                const name = p.product_name || p.name || 'کالا';
                const variant = p.variant_name || p.variant || '';
                const n = Number(p.quantity_per_bundle ?? p.quantity);
                return `<span class="bundle-component-chip" style="display:inline-flex;align-items:center;gap:5px;max-width:100%;overflow-wrap:anywhere;border:1px solid #bfdbfe;background:#eff6ff;color:#1e40af;padding:4px 9px;border-radius:999px;font-size:11px">${esc(name)}${variant && variant !== name ? ' (' + esc(variant) + ')' : ''}<b>× ${formatNum(n)}</b>${bundleCount > 1 ? `<small style="color:#64748b">(جمع ${formatNum(n * bundleCount)})</small>` : ''}</span>`;
            }).join('');
            return chips ? `<div class="bundle-components" dir="rtl" aria-label="محتویات بسته" style="display:flex;flex-wrap:wrap;align-items:center;gap:5px;margin-top:7px"><span class="hint">شامل:</span>${chips}</div>` : '';
        }

		function renderPickerRows() {
			const wrap = document.getElementById('groupPickerRows');
			const rows = filteredModalItems();
			const q = normalize(document.getElementById('pickerSearchInput')?.value || '');
			if (!rows.length) {
				wrap.innerHTML = `<div class="empty-state">${q ? 'تنوعی با این جستجو پیدا نشد.' : 'موردی برای نمایش وجود ندارد.'}</div>`;
				return;
			}
			wrap.innerHTML = rows.map(v => {
				const id = pickerKey(v);
				const fromShowroom = Number(v.sales_source_warehouse_id ?? v.source_warehouse_id ?? 0) > 0;
				const availability = variantAvailability(v);
				const stock = availability.maxSelectable;
				const freeStock = availability.freeStock;
				const currentTokenReserved = availability.currentTokenReserved;
				const reservedByOthers = availability.reservedByOthers;
				const max = modalMaxQty(v);
				const qty = Number(modalQuantities.get(id) || 0);
				const price = variantPrice(v, activeProduct);
				const selectedClass = qty > 0 ? 'row-selected' : '';
				const noStockClass = stock <= 0 && qty <= 0 ? 'row-empty-stock' : '';
				const disabled = stock <= 0 && qty <= 0 ? 'disabled' : '';
				const minusDisabled = qty <= 0 || disabled ? 'disabled' : '';
				const plusDisabled = qty >= max || disabled ? 'disabled' : '';
				const title = buildVariantTitle(v);
				return `
        <div class="variant-row ${selectedClass} ${noStockClass}" data-row-variant="${id}">
            <div class="variant-row__info">
                <div class="variant-row__title" title="${esc(title)}">${esc(title)}</div>
                ${bundlePillsHtml(activeProduct?.bundle_contents)}
                <div class="variant-row__meta">
                    <span class="variant-pill">${fromShowroom ? 'از انبار شوروم' : 'از انبار مرکزی'}</span>
                    <span class="variant-pill variant-pill--stock">آزاد: ${freeStock > 0 ? formatNum(freeStock) : 'ناموجود'}</span>
                    ${reservedByOthers > 0 ? `<span class="variant-pill">رزرو: ${formatNum(reservedByOthers)}</span>` : ''}
                    <span class="variant-pill ${stock === freeStock ? 'variant-pill--muted' : ''}" title="سقف قابل انتخاب">سقف: ${formatNum(stock)}</span>
                    <span class="variant-pill">قیمت: ${formatMoney(price)}</span>
                    ${v?.is_current_preinvoice_item ? `<span class="variant-pill variant-pill--selected">در پیش‌فاکتور موجود است${stock <= 0 ? ' / موجودی فعلی ناکافی است' : ''}</span>` : ''}
                    ${qty > 0 ? `<span class="variant-pill variant-pill--selected" data-selected-pill="${id}">انتخاب شما: ${formatNum(qty)}</span>` : ''}
                    ${currentTokenReserved > 0 && qty <= 0 ? `<span class="variant-pill variant-pill--selected">رزرو شما: ${formatNum(currentTokenReserved)}</span>` : ''}
                </div>
            </div>
            <div class="variant-row__qty qty-control">
                <button type="button" class="qty-btn picker-minus" data-id="${id}" ${minusDisabled}>−</button>
                <input type="tel" class="qty-input picker-qty" data-id="${id}" data-price="${price}" min="0" max="${max}" value="${qty}" inputmode="numeric" pattern="[0-9]*" autocomplete="off" ${disabled}>
                <button type="button" class="qty-btn picker-plus" data-id="${id}" data-step="1" ${plusDisabled}>+</button>
            </div>
        </div>`;
			}).join('');
		}

		function setModalQty(id, value, shouldRender = false) {
			id = typeof id === 'string' && id.includes(':') ? id : Number(id);
			let item = activeModalItems.find(v => pickerKey(v) === id);
			if (!item && typeof id === 'string') {
				const [variantPart, sourcePart] = id.split(':').map(Number);
				const base = activeModalItems.find(v => variantId(v) === variantPart && Number(v.showroom_warehouse_id) === sourcePart);
				if (base) item = {...base, sales_source_warehouse_id: sourcePart};
			}
			if (!item) return;
			const max = modalMaxQty(item);
			const cleanedValue = toEnglishDigits(value).replace(/[^0-9]/g, '');
			let qty = parseInt(cleanedValue || '0', 10);
			if (!Number.isFinite(qty)) qty = 0;
			if (qty < 0) qty = 0;
			if (qty > max) qty = max;
			modalQuantities.set(id, qty);
			updateModalSummary();

			// روی تایپ مستقیم ردیف‌ها را دوباره رندر نمی‌کنیم؛ چون در موبایل باعث از دست رفتن فوکوس input می‌شد.
			if (shouldRender) {
				renderPickerRows();
				return;
			}

			const row = document.querySelector(`[data-row-variant="${id}"]`);
			if (row) {
				row.classList.toggle('row-selected', qty > 0);
				const qtyInput = row.querySelector('.picker-qty');
				if (qtyInput) qtyInput.value = qty;
				row.querySelector('.picker-minus').disabled = qty <= 0;
				row.querySelector('.picker-plus').disabled = qty >= max;
				const meta = row.querySelector('.variant-row__meta');
				const oldPill = row.querySelector(`[data-selected-pill="${id}"]`);
				if (oldPill) oldPill.remove();
				if (qty > 0 && meta) meta.insertAdjacentHTML('beforeend', `<span class="variant-pill variant-pill--selected" data-selected-pill="${id}">انتخاب شما: ${formatNum(qty)}</span>`);
			}
		}

		function changeModalQty(id, delta) {
			const key = typeof id === 'string' && id.includes(':') ? id : Number(id);
			const current = Number(modalQuantities.get(key) || 0);
			setModalQty(id, current + Number(delta || 0), true);
		}

		function updateModalSummary() {
			let selectedRows = 0,
			    totalQty = 0,
			    totalAmount = 0;
			pickerSourceRows().forEach(v => {
				const id = pickerKey(v);
				const qty = Number(modalQuantities.get(id) || 0);
				const price = variantPrice(v, activeProduct);
				if (qty > 0) {
					selectedRows++;
					totalQty += qty;
					totalAmount += qty * price;
				}
			});

			document.getElementById('modalSelectedRows').textContent = formatNum(selectedRows);
			document.getElementById('modalTotalQty').textContent = formatNum(totalQty);
			document.getElementById('modalTotalAmount').textContent = formatMoney(Math.max(0, totalAmount));
			const saveBtn = document.getElementById('saveGroupSelectionBtn');
			if (saveBtn) {
				saveBtn.disabled = selectedRows === 0;
				saveBtn.textContent = selectedRows > 0 ? `افزودن ${formatNum(selectedRows)} قلم به سبد` : 'افزودن به سبد';
			}
		}

		function clearPickerQuantities() {
			if (!confirm('همه تعدادهای انتخاب‌شده پاک شود؟')) return;
			modalQuantities = new Map();
			renderPickerRows();
			updateModalSummary();
		}

		async function saveGroupSelection() {
			if (!activeProductId || !activeProduct) return;
			const items = [];
			pickerSourceRows().forEach(v => {
				const id = variantId(v);
				const qty = Number(modalQuantities.get(pickerKey(v)) || 0);
				if (qty > 0) items.push({
					variant_id: id,
					source_warehouse_id: Number(v.sales_source_warehouse_id ?? v.source_warehouse_id ?? 0) || null,
					quantity: qty,
					price: variantPrice(v, activeProduct),
					model: variantModel(v),
					design: variantDesign(v),
					variant: variantName(v),
					label: buildVariantTitle(v)
				});
			});
			if (!items.length) {
				alert('حداقل یک کالا را انتخاب کنید.');
				return;
			}
			if (isSavingGroupSelection) return;
			isSavingGroupSelection = true;
			const previousSelections = JSON.parse(JSON.stringify(groupedSelections || {}));
			groupedSelections[activeProductId] = {
				product: {
					id: activeProductId,
					title: productTitle(activeProduct),
					code: productCode(activeProduct),
					bundle_contents: Array.isArray(activeProduct?.bundle_contents) ? activeProduct.bundle_contents : []
				},
				items,
				discount_type: 'amount',
				discount_value: 0
			};

			const saveBtn = document.getElementById('saveGroupSelectionBtn');
			const oldSaveText = saveBtn?.textContent || '';
			if (saveBtn) {
				saveBtn.disabled = true;
				saveBtn.textContent = 'در حال ذخیره...';
			}

			try {
				await syncDraftReservation(groupedSelections);
			} catch (e) {
				if (!(e instanceof CsrfMismatchError)) groupedSelections = previousSelections;
				alert(e.message || 'ذخیره انتخاب انجام نشد.');
				isSavingGroupSelection = false;
				if (saveBtn) {
					saveBtn.disabled = false;
					saveBtn.textContent = oldSaveText;
				}
				return;
			} finally {
				if (saveBtn) {
					saveBtn.disabled = false;
					saveBtn.textContent = oldSaveText;
				}
			}

			renderGroupSummary();
			updateTotal();
			confirmAutosaveChanges();
			scheduleLocalDraftSave();
			groupPickerModal.hide();
			document.getElementById('motherCodeInput').value = '';
			document.getElementById('motherProductBox').style.display = 'none';
			setMotherSearchHintVisible(true);
			selectedMotherProduct = null;
			lastMotherAutoCode = '';
			setTimeout(() => document.getElementById('motherCodeInput').focus(), 100);
		}

		async function deleteGroup(productId) {
			const group = groupedSelections[productId];
			if (!group) return;
			if (!confirm(`محصول «${group.product.title}» حذف شود؟`)) return;
			const previousSelections = JSON.parse(JSON.stringify(groupedSelections || {}));
			delete groupedSelections[productId];
			try {
				await syncDraftReservation(groupedSelections);
			} catch (e) {
				groupedSelections = previousSelections;
				alert(e.message || 'حذف انتخاب انجام نشد.');
				return;
			}
			renderGroupSummary();
			updateTotal();
			confirmAutosaveChanges();
			scheduleLocalDraftSave();
		}

		function toggleGroupDetails(productId) {
			const card = document.querySelector(`[data-group-card="${productId}"]`);
			if (!card) return;
			const isOpen = card.classList.toggle('is-open');
			const btn = card.querySelector('.group-main');
			if (btn) btn.setAttribute('aria-expanded', isOpen ? 'true' : 'false');
		}

		function renderGroupSummary() {
			const wrap = document.getElementById('groupSummaryList');
			const inputWrap = document.getElementById('groupProductsInputs');
			wrap.innerHTML = '';
			inputWrap.innerHTML = '';
			const groups = Object.values(groupedSelections);
			const totalItems = groups.reduce((s, g) => s + g.items.reduce((ss, it) => ss + Number(it.quantity || 0), 0), 0);
			document.getElementById('orderItemsCountHint').textContent = formatNum(groups.length) + ' کالا | ' + formatNum(totalItems) + ' عدد';
			if (!groups.length) {
				wrap.innerHTML = `<div class="empty-state">هنوز کالایی اضافه نشده است.</div>`;
				updateSubmitState();
				return;
			}
			let idx = 0;
			groups.forEach(group => {
				const productId = Number(group.product.id);
				const qty = group.items.reduce((s, it) => s + Number(it.quantity || 0), 0);
				const rowsCount = group.items.length;
				const subtotal = groupRawSubtotal(group);
				const finalAmount = subtotal;
                const bundleMarkup = bundlePillsHtml(group.product.bundle_contents, qty);

				const details = group.items.map(it => `
            <div class="detail-pill" data-variant-pill="${Number(it.variant_id)}">
                <div class="fw-bold">${esc(it.label || 'تنوع پیش‌فرض')}</div>
                <div class="text-muted mt-1">تعداد: ${formatNum(it.quantity)} | مبلغ: ${formatMoney(Number(it.quantity) * Number(it.price))}</div>
                <div class="small text-danger mt-1 d-none" data-stock-row-error></div>
            </div>`).join('');
				wrap.insertAdjacentHTML('beforeend', `
        <div class="group-card" data-group-card="${productId}">
            <button type="button" class="group-main" onclick="toggleGroupDetails(${productId})" aria-expanded="false">
                <div class="group-title" title="${esc(group.product.title)}">${esc(group.product.title)}</div>
                <div class="group-amount">${formatMoney(finalAmount)}</div>
                <div class="group-arrow">▼</div>
            </button>
            <div style="padding:0 12px 8px">${bundleMarkup}</div>
            <div class="group-details">
                <div class="d-flex flex-wrap gap-2 mb-2">
                    <span class="badge-soft">کد: ${esc(group.product.code || '—')}</span>
                    <span class="badge-soft">ردیف: ${formatNum(rowsCount)}</span>
                    <span class="badge-soft">تعداد: ${formatNum(qty)}</span>
                </div>
                <div class="group-actions">
                    <button type="button" class="btn btn-sm btn-outline-primary rounded-3" onclick="openGroupPicker(${productId})">ویرایش</button>
                    <button type="button" class="btn btn-sm btn-outline-danger rounded-3" onclick="deleteGroup(${productId})">حذف</button>
                </div>
                <div class="mb-2 hint">مبلغ: ${formatMoney(subtotal)}</div>
                <div class="details-grid">${details}</div>
            </div>
        </div>`);
				group.items.forEach(item => {
					inputWrap.insertAdjacentHTML('beforeend', `
                <input type="hidden" name="products[${idx}][item_id]" value="${Number(item.item_id || 0)}">
                <input type="hidden" name="products[${idx}][id]" value="${productId}">
                <input type="hidden" name="products[${idx}][variety_id]" value="${Number(item.variant_id)}">
                <input type="hidden" name="products[${idx}][source_warehouse_id]" value="${Number(item.source_warehouse_id || 0) || ''}">
                <input type="hidden" name="products[${idx}][quantity]" value="${Number(item.quantity)}">
                <input type="hidden" name="products[${idx}][price]" value="${Number(item.price)}">`);
					idx++;
				});
			});
			updateSubmitState();
		}

		function buildDiscountBreakdown(subtotal) {
			// Preserve the server's discount contract; preinvoice forms always send zero discounts.
			const groups = [];
			return {
				subtotal,
				group_discount_amount: 0,
				order_discount_type: 'amount',
				order_discount_value: 0,
				order_discount_amount: 0,
				total_discount_amount: 0,
				groups
			};
		}

		function updateTotal() {
			const subtotal = Object.values(groupedSelections).reduce((sum, group) => sum + groupRawSubtotal(group), 0);
			document.getElementById('discount').value = '0';
			document.getElementById('total_price').value = formatMoney(subtotal);
			document.getElementById('discount_breakdown').value = JSON.stringify(buildDiscountBreakdown(subtotal));
			updateSubmitState();
			scheduleLocalDraftSave();
		}

		async function hydrateInitialGroups() {
			if (!INIT_ROWS || !INIT_ROWS.length) {
				renderGroupSummary();
				updateTotal();
				return;
			}
			const grouped = {};
			INIT_ROWS.forEach(row => {
				const productId = Number(row.id || row.product_id || 0);
				if (!productId) return;
				if (!grouped[productId]) grouped[productId] = [];
				grouped[productId].push(row);
			});
			for (const [productId, rows] of Object.entries(grouped)) {
				let product = null;
				try {
					product = await getProductDetails(productId);
				} catch (e) {}
				const varieties = getProductVarieties(product);
				groupedSelections[Number(productId)] = {
					product: {
						id: Number(productId),
						title: productTitle(product) || rows[0]?.product_name || ('محصول #' + productId),
						code: productCode(product) || rows[0]?.product_code || '',
						bundle_contents: Array.isArray(product?.bundle_contents) ? product.bundle_contents : []
					},
					discount_type: 'amount',
					discount_value: 0,
					items: rows.map(row => {
						const vid = Number(row.variety_id || row.variant_id || 0);
						const v = varieties.find(item => variantId(item) === vid);
						return {
							variant_id: vid,
							source_warehouse_id: Number(row.source_warehouse_id ?? row.sales_source_warehouse_id ?? 0) || null,
							item_id: Number(row.item_id || row.id || 0),
							quantity: Number(row.quantity || 0),
							price: Number(row.price || (v ? variantPrice(v, product) : 0)),
							model: v ? variantModel(v) : '—',
							design: v ? variantDesign(v) : '—',
							variant: v ? variantName(v) : (row.variant_name || '—'),
							label: v ? buildVariantTitle(v) : (row.variant_name || 'تنوع پیش‌فرض'),
							line_discount_amount: 0
						};
					}).filter(item => item.variant_id && item.quantity > 0)
				};
			}
			renderGroupSummary();
			updateTotal();
		}

		function updateSubmitState() {
			const btn = document.getElementById('submitOrderBtn');
			const draftBtn = document.getElementById('saveDraftBtn');
			const hint = document.getElementById('submitHint');
			const customerName = normalize(document.getElementById('customer_name')?.value);
			const customerMobile = normalize(document.getElementById('customer_mobile')?.value);
			const hasProducts = document.querySelectorAll('#groupProductsInputs input[name$="[quantity]"]').length > 0;
			const ok = !!customerName && !!customerMobile && hasProducts;
            const submitted = window.PreinvoiceQuota?.isSubmitted();
            const pending = window.PreinvoiceQuota?.isPending();
			if (btn) btn.disabled = !ok || submitted || pending;
			if (draftBtn) draftBtn.disabled = !ok || submitted;
			if (submitted || pending) {
                hint.textContent = submitted ? 'پیش‌فاکتور به مدیر فروش ارسال شد.' : 'درخواست سهمیه در حال بررسی است.';
                hint.style.color = '';
            } else if (ok) {
				hint.textContent = 'آماده ذخیره یا ثبت نهایی.';
				hint.style.color = '#178c63';
			} else {
				hint.textContent = 'انتخاب مشتری و حداقل یک کالا لازم است.';
				hint.style.color = '';
			}
		}

		async function validateSelectedStockBeforeSubmit() {
			if (IS_EDIT) return true;
			const errors = [];
			for (const group of Object.values(groupedSelections)) {
				const product = await getProductDetails(group.product.id, true);
				const varieties = getProductVarieties(product);
				for (const item of group.items) {
					const v = varieties.find(row => Number(variantId(row)) === Number(item.variant_id));
					if (!v) {
						errors.push(`${group.product.title}: تنوع ${item.variant_id} پیدا نشد.`);
						continue;
					}
					const stock = variantStock(Number(item.source_warehouse_id || 0) > 0
						? {...v, sales_source_warehouse_id: Number(item.source_warehouse_id)} : v);
					const requested = Number(item.quantity || 0);
					if (requested > stock) errors.push(`${group.product.title} / ${buildVariantTitle(v)}: موجودی ${stock} عدد، درخواست ${requested} عدد.`);
				}
			}
			if (errors.length) {
				alert('موجودی تغییر کرده:\n\n' + errors.slice(0, 8).join('\n'));
				return false;
			}
			return true;
		}


		function collectProductsForSubmit() {
			const rows = [];
			let rowNumber = 0;
			for (const group of Object.values(groupedSelections || {})) {
				const productId = Number(group?.product?.id || 0);
				const productTitle = group?.product?.title || ('محصول #' + productId);
				for (const item of (group?.items || [])) {
					rowNumber++;
					const row = {
						item_id: Number(item.item_id || 0) || null,
						id: productId,
						product_id: productId,
						variety_id: Number(item.variant_id || 0),
						variant_id: Number(item.variant_id || 0),
						source_warehouse_id: Number(item.source_warehouse_id || 0) || null,
						quantity: Number(item.quantity || 0),
						price: Number(item.price || 0),
						line_discount_amount: 0
					};
					if (!(row.id > 0 && row.variety_id > 0 && row.quantity > 0 && row.price >= 0)) {
						throw new Error(`اطلاعات یکی از اقلام پیش‌فاکتور ناقص است.
هیچ تغییری ثبت نشد.
ردیف ${formatNum(rowNumber)}: ${productTitle}`);
					}
					rows.push(row);
				}
			}
			return rows;
		}

		function prepareProductsPayloadForSubmit() {
			const payloadEl = document.getElementById('products_payload');
			const countEl = document.getElementById('products_payload_count');
			const versionEl = document.getElementById('products_payload_version');
			const completeEl = document.getElementById('products_payload_complete');
			const qtyEl = document.getElementById('products_payload_total_quantity');
			const grossEl = document.getElementById('products_payload_gross_total');
			if (completeEl) completeEl.value = '0';
			const rows = collectProductsForSubmit();
			if (!rows.length) {
				throw new Error('حداقل یک کالا باید اضافه شود.');
			}
			const payload = JSON.stringify(rows);
			const totalQuantity = rows.reduce((sum, row) => sum + Number(row.quantity || 0), 0);
			const grossTotal = rows.reduce((sum, row) => sum + (Number(row.quantity || 0) * Number(row.price || 0)), 0);
			payloadEl.value = payload;
			countEl.value = String(rows.length);
			versionEl.value = '1';
			qtyEl.value = String(totalQuantity);
			grossEl.value = String(grossTotal);
			completeEl.value = '1';
			// disable legacy product inputs after the JSON payload has been built successfully
			document.querySelectorAll('#groupProductsInputs input[name^="products["]').forEach(input => {
				input.disabled = true;
			});
			return rows;
		}

		function normalizeBeforeSubmit() {
			const totalEl = document.getElementById('total_price');
			if (totalEl) totalEl.value = String(toInt(totalEl.value));
			const discEl = document.getElementById('discount');
			if (discEl) discEl.value = String(toInt(discEl.value));
			document.querySelectorAll('#groupProductsInputs input').forEach(input => {
				input.value = String(toInt(input.value));
			});
		}

		let submitGuardActive = false;

		async function submitGuard(e) {
			if (isSubmittingProgrammatically) return true;
			e.preventDefault();
			if (submitGuardActive || window.PreinvoiceQuota?.isSubmitted()) return false;
			submitGuardActive = true;
			const submitter = e.submitter || document.activeElement;
			const intent = submitter?.value === 'draft' ? 'draft' : 'submit';
            const salesNote = document.getElementById('sales_note');
            if (intent === 'submit' && salesNote && !salesNote.value.trim()) {
                salesNote.setCustomValidity('توضیح ارسال به مدیر فروش را بنویسید.');
                salesNote.reportValidity();
                salesNote.setCustomValidity('');
                submitGuardActive = false;
                return false;
            }
			const customerName = normalize(document.getElementById('customer_name').value);
			const customerMobile = normalize(document.getElementById('customer_mobile').value);
			let rowsForSubmit = [];
			try {
				rowsForSubmit = collectProductsForSubmit();
			} catch (err) {
				alert(err.message || 'اطلاعات یکی از اقلام پیش‌فاکتور ناقص است.\nهیچ تغییری ثبت نشد.');
				submitGuardActive = false;
				return false;
			}
			if (!customerName || !customerMobile || (SALES_WORKFLOW && intent === 'submit' && !document.getElementById('customer_id').value)) {
				alert('لطفا مشتری را انتخاب کنید.');
				submitGuardActive = false;
				return false;
			}
			if (!rowsForSubmit.length) {
				alert('حداقل یک کالا باید اضافه شود.');
				submitGuardActive = false;
				return false;
			}
			const btn = intent === 'draft' ? document.getElementById('saveDraftBtn') : document.getElementById('submitOrderBtn');
			const oldText = btn.textContent;
			btn.disabled = true;
			saveLocalDraftNow();
			try {
				confirmAutosaveChanges();
				await saveDbAutosaveNow();
				await refreshCsrfToken();
			} catch (err) {
				submitGuardActive = false;
				btn.disabled = false;
				btn.textContent = oldText;
				if (autosaveConflict) {
					showLocalDraftBanner('نسخه جدیدتری از این پیش‌نویس در سرور وجود دارد. اطلاعات همین صفحه را نگه دارید؛ فهرست پیش‌نویس‌ها در زبانه جدید باز می‌شود تا آخرین نسخه را بررسی و بازیابی کنید.');
					updateLocalDraftStatus('ثبت متوقف شد تا نسخه جدیدتر پیش‌نویس بازیابی شود.', false);
				} else {
					alert(err.message || sessionChangedMessage());
				}
				return false;
			}
			if (intent === 'draft') {
				normalizeBeforeSubmit();
				try {
					prepareProductsPayloadForSubmit();
				} catch (err) {
					alert(err.message || 'اطلاعات اقلام پیش‌فاکتور ناقص است.\nهیچ تغییری ثبت نشد.');
					submitGuardActive = false;
					btn.disabled = false;
					btn.textContent = oldText;
					return false;
				}
				btn.textContent = 'در حال ذخیره پیش‌نویس...';
				isSubmittingProgrammatically = true;
				appendProgrammaticIntent(intent);
				document.getElementById('orderForm').submit();
				return true;
			}

			btn.textContent = 'کنترل موجودی...';
			const stockOk = await validateSelectedStockBeforeSubmit();
			if (!stockOk) {
				submitGuardActive = false;
				btn.disabled = false;
				btn.textContent = oldText;
				return false;
			}
            // The server checks the quota on submission even when the preview is unavailable.
            if (window.PreinvoiceQuota && currentAutosaveUuid) {
                btn.textContent = 'در حال بررسی سهمیه…';
                if (!await window.PreinvoiceQuota.beforeSubmit()) {
                    submitGuardActive = false;
                    btn.textContent = oldText;
                    updateSubmitState();
                    return false;
                }
            }
			normalizeBeforeSubmit();
			try {
				prepareProductsPayloadForSubmit();
			} catch (err) {
				alert(err.message || 'اطلاعات اقلام پیش‌فاکتور ناقص است.\nهیچ تغییری ثبت نشد.');
				submitGuardActive = false;
				btn.disabled = false;
				btn.textContent = oldText;
				return false;
			}
			btn.textContent = 'در حال ثبت...';
			isSubmittingProgrammatically = true;
			appendProgrammaticIntent(intent);
			document.getElementById('orderForm').submit();
			return true;
		}

		function appendProgrammaticIntent(intent) {
			const form = document.getElementById('orderForm');
			form.querySelector('input[data-programmatic-intent]')?.remove();
			const input = document.createElement('input');
			input.type = 'hidden';
			input.name = 'intent';
			input.value = intent;
			input.dataset.programmaticIntent = 'true';
			form.appendChild(input);
		}

		document.addEventListener('DOMContentLoaded', async function() {
			if (SUBMIT_SUCCEEDED && !IS_EDIT) {
				localStorage.removeItem(LOCAL_DRAFT_KEY);
				localStorage.removeItem(RESERVATION_TOKEN_KEY);
				hideLocalDraftBanner();
			}
			ensureReservationToken();
			bindLocalDraftEvents();
			if (!IS_EDIT) {
				await loadLatestDbAutosaveBanner();
			} else {
				const autosaveInput = document.getElementById('autosave_uuid');
				if (autosaveInput) autosaveInput.value = currentAutosaveUuid || '';
			}

			initCustomerSearch();
			await loadOldCustomer();
			renderRecentProducts();

			document.getElementById('clearCustomerBtn')?.addEventListener('click', clearCustomer);





			document.getElementById('motherCodeInput')?.addEventListener('input', function() {
				this.value = toEnglishDigits(this.value).replace(/\D/g, '').slice(0, 4);
				clearTimeout(motherAutoTimer);
				const code = this.value;
				if (code.length === 4 && code !== lastMotherAutoCode) {
					lastMotherAutoCode = code;
					motherAutoTimer = setTimeout(() => findMotherProductByCode(true), 350);
				}
			});
			document.getElementById('motherCodeInput')?.addEventListener('keydown', function(e) {
				if (e.key === 'Enter') {
					e.preventDefault();
					lastMotherAutoCode = '';
					findMotherProductByCode(true);
				}
			});
			document.getElementById('findMotherBtn')?.addEventListener('click', function() {
				lastMotherAutoCode = '';
				findMotherProductByCode(true);
			});
			document.getElementById('openGroupPickerBtn')?.addEventListener('click', () => openGroupPicker());
			document.addEventListener('preinvoice:product-selected', function(event) {
				const product = event.detail?.product || {id: event.detail?.productId};
				if (!product?.id) return;
				product._finder_include_unavailable = true;
                product._finder_query = product.picker_query || '';
				window.PreinvoiceProductModalLifecycle.beginSwitch();
				applyMotherProduct(product, true);
			});
			groupPickerElement.addEventListener('shown.bs.modal', () => {
				window.PreinvoiceProductModalLifecycle.endSwitch();
			});
			groupPickerElement.addEventListener('hidden.bs.modal', () => {
				window.PreinvoiceProductModalLifecycle.endSwitch();
				isSavingGroupSelection = false;
				scheduleProductModalCleanup();
			});
			document.getElementById('pickerSearchInput')?.addEventListener('input', renderPickerRows);
			document.getElementById('clearPickerSearchBtn')?.addEventListener('click', function() {
				const input = document.getElementById('pickerSearchInput');
				input.value = '';
				renderPickerRows();
				input.focus();
			});
			document.getElementById('onlyInStockToggle')?.addEventListener('change', function() {
				modalOnlyInStock = this.checked;
				renderPickerRows();
			});

			document.getElementById('clearPickerQtyBtn')?.addEventListener('click', clearPickerQuantities);
			document.getElementById('saveGroupSelectionBtn')?.addEventListener('click', saveGroupSelection);

			document.getElementById('groupPickerRows')?.addEventListener('click', function(e) {
				const plus = e.target.closest('.picker-plus');
				const minus = e.target.closest('.picker-minus');
				const input = e.target.closest('.picker-qty');
				if (plus) {
					e.stopPropagation();
					changeModalQty(plus.dataset.id, Number(plus.dataset.step || 1));
					return;
				}
				if (minus) {
					e.stopPropagation();
					changeModalQty(minus.dataset.id, -1);
					return;
				}
				if (input) {
					e.stopPropagation();
					return;
				}
			});
			document.getElementById('groupPickerRows')?.addEventListener('input', function(e) {
				if (e.target.classList.contains('picker-qty')) {
					e.target.value = toEnglishDigits(e.target.value).replace(/[^0-9]/g, '');
					setModalQty(e.target.dataset.id, e.target.value, false);
				}
			});
			document.getElementById('groupPickerRows')?.addEventListener('keydown', function(e) {
				if (!e.target.classList.contains('picker-qty')) return;
				if (!['Enter', 'ArrowDown', 'ArrowUp'].includes(e.key)) return;
				e.preventDefault();
				const inputs = Array.from(document.querySelectorAll('#groupPickerRows .picker-qty:not(:disabled)'));
				const index = inputs.indexOf(e.target);
				const next = e.key === 'ArrowUp' ? inputs[index - 1] : inputs[index + 1];
				if (next) {
					next.focus();
					next.select();
				}
			});
			document.getElementById('groupPickerRows')?.addEventListener('focusout', function(e) {
				if (e.target.classList.contains('picker-qty')) renderPickerRows();
			});
			document.getElementById('orderForm')?.addEventListener('submit', submitGuard, {
				capture: true
			});

			await hydrateInitialGroups();
			applyServerItemErrors();
			updateSubmitState();

			isBootingPage = false;

			if (!IS_EDIT && !OLD_CUSTOMER_ID && !INIT_ROWS.length && localDraftExists()) {
				showLocalDraftBanner();
			} else if (!ENABLE_SERVER_AUTOSAVE) {
				updateLocalDraftStatus(@json($salesWorkflow ? 'ذخیره خودکار فعال نیست. پس از بررسی، سند را به مدیر فروش ارسال کنید.' : 'ذخیره خودکار برای این سند فعال نیست؛ از «ذخیره پیش‌نویس» یا «ارسال به مالی» استفاده کنید.'), false);
			} else {
				scheduleLocalDraftSave();
			}

			setTimeout(() => document.getElementById('motherCodeInput')?.focus(), 200);
            window.PreinvoiceQuotaBridge = {
                canAutoSubmit: () => SALES_WORKFLOW && ENABLE_SERVER_AUTOSAVE && !!document.getElementById('sales_note')?.value.trim(),
                onStateChange: () => {
                    const submitted = window.PreinvoiceQuota.isSubmitted();
                    document.querySelectorAll('#orderForm > .soft-card, #orderForm > .soft-card-lg').forEach(section => {
                        section.inert = submitted;
                    });
                    if (submitted) {
                        clearTimeout(autosaveTimer);
                        clearTimeout(localDraftSaveTimer);
                        autosaveDirty = false;
                        updateLocalDraftStatus('به مدیر فروش ارسال شد', true);
                    }
                    updateSubmitState();
                },
                ensureSaved: async () => {
                    if (isHydratingLocalDraft || isSubmittingProgrammatically) throw new Error('ابتدا منتظر پایان ذخیره پیش‌نویس بمانید.');
                    if (ENABLE_SERVER_AUTOSAVE) {
                        clearTimeout(autosaveTimer);
                        await saveDbAutosaveNow();
                    }
                    return currentAutosaveUuid;
                },
                draftUuid: () => currentAutosaveUuid,
                // Only a single unambiguous central line may be adjusted from the quota review.
                // Keep the same totals, local backup and explicit reduction consent as picker edits.
                setQuotaQuantity: (productId, variantId, expected, quantity) => {
                    if (isHydratingLocalDraft || isSubmittingProgrammatically || isSavingGroupSelection ||
                        autosaveConflict || window.PreinvoiceQuota.isSubmitted() || window.PreinvoiceQuota.isPending() ||
                        !Number.isSafeInteger(quantity) || quantity <= 0) return false;
                    const matches = groupedSelections[productId]?.items.filter(item =>
                        Number(item.variant_id) === variantId && !Number(item.source_warehouse_id));
                    if (matches?.length !== 1 || Number(matches[0].quantity) !== expected) return false;
                    matches[0].quantity = quantity;
                    renderGroupSummary();
                    updateTotal();
                    confirmAutosaveChanges();
                    return true;
                },
                snapshot: () => ({
                    draft_uuid: currentAutosaveUuid,
                    customer_id: Number(document.getElementById('customer_id')?.value || 0) || null,
                    products: collectProductsForAutosave().map(({id, variety_id, source_warehouse_id, quantity}) =>
                        ({id, variety_id, source_warehouse_id, quantity})),
                }),
                csrf: () => document.querySelector('meta[name="csrf-token"]')?.content || document.querySelector('#orderForm input[name="_token"]')?.value || ''
            };
            resolvePreinvoiceQuotaReady?.();
		});
	</script>
    @push('scripts')
        <script defer src="{{ asset('js/preinvoice-sales-quota.js') }}?v={{ filemtime(public_path('js/preinvoice-sales-quota.js')) }}"></script>
    @endpush
@endsection
