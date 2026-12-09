        <div class="asd-table-wrap">
            <table class="asd-table">
                <thead><tr><th>تاریخ سند</th><th>شماره سند</th><th>شرح</th><th>بدهکار</th><th>بستانکار</th><th>مانده پس از سند</th>@if($canManageDocuments)<th class="asd-operations-heading"><span class="visually-hidden">عملیات سند</span></th>@endif</tr></thead>
                <tbody>
                @forelse($ledgers as $ledger)
                    @php
                        ['invoice' => $invoice, 'payment' => $payment, 'adjustmentDocument' => $adjustmentDocument,
                            'transfer' => $transfer, 'salesReturn' => $salesReturn, 'financialDocument' => $financialDocument,
                            'reference' => $reference, 'description' => $description, 'details' => $details] =
                            \App\Support\AccountStatementRow::describe($ledger, compact('invoices', 'payments', 'adjustmentDocuments', 'transfers', 'salesReturnDocuments', 'personnelDocuments', 'financialDocuments'));
                        $effective = $effectiveLedgerIds->has($ledger->id);
                        $rowBalance = $ledgerBalances[$ledger->id] ?? $netBalance;
                        $url = null;
                        if ($invoice) {
                            $url = route(\App\Support\AccountStatementAccess::readOnly(auth()->user())
                                ? 'account-statements.documents.invoices.show' : 'vouchers.sales.show', $invoice->uuid);
                        } elseif ($payment) {
                            $url = route('account-statements.documents.payments.show', $payment->id);
                        } elseif ($salesReturn) {
                            $url = route('sales-returns.show', $salesReturn->id);
                        } elseif ($transfer && $transfer->voucher_type === \App\Models\WarehouseTransfer::TYPE_CUSTOMER_RETURN) {
                            $url = route('account-statements.documents.returns.show', $transfer->id);
                        }
                        if (isset($statementDocumentUrl)) $url = $statementDocumentUrl($ledger, $invoice, $salesReturn);
                    @endphp
                    <tr class="asd-entry {{ !$effective ? 'asd-ineffective' : ($ledger->type === 'debit' ? 'asd-entry-debit' : 'asd-entry-credit') }}" data-ledger-id="{{ $ledger->id }}">
                        @include('account-statements.partials.entry-date', ['ledger' => $ledger, 'payment' => $payment])
                        <td class="asd-reference" data-label="شماره سند">
                            @if($invoice)
                                <a href="{{ $url }}" class="asd-invoice-link" title="مشاهده فاکتور {{ $reference }}" aria-label="مشاهده فاکتور {{ $reference }}">
                                    <span>{{ $reference }}</span>
                                    <span class="asd-invoice-eye" aria-hidden="true">
                                        <svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                            <path d="M2 12s3.5-6.5 10-6.5S22 12 22 12s-3.5 6.5-10 6.5S2 12 2 12Z"/>
                                            <circle cx="12" cy="12" r="3"/>
                                        </svg>
                                    </span>
                                </a>
                            @elseif($url)
                                <a href="{{ $url }}" aria-label="مشاهده سند {{ $reference }}">{{ $reference }} ↗</a>
                            @else
                                <span>{{ $reference }}</span>
                            @endif
                        </td>
                        <td class="asd-description" data-label="شرح">
                            <span>{{ $description }}</span>
                            @foreach($details as $detail)
                                <small @if(isset($detail['class']))class="{{ $detail['class'] }}"@endif>{{ $detail['text'] }}</small>
                            @endforeach
                            @if(!$effective)<small class="asd-excluded">بدون اثر در مانده</small>@endif
                        </td>
                        <td class="asd-money" data-label="بدهکار">{{ $ledger->type === 'debit' ? $rial($ledger->amount) : '—' }}</td>
                        <td class="asd-money" data-label="بستانکار">{{ $ledger->type === 'credit' ? $rial($ledger->amount) : '—' }}</td>
                        <td class="asd-row-balance {{ $rowBalance > 0 ? 'asd-debt' : ($rowBalance < 0 ? 'asd-credit' : '') }}" data-label="مانده پس از سند"><strong>{{ $rial($rowBalance) }}</strong><small>{{ $balanceText($rowBalance) }}</small></td>
                        @if($canManageDocuments)<td class="asd-operations" data-label="عملیات">
                            @if($financialDocument && !$financialDocument->cancelled_at && $canAdjustBalance)<a class="asd-payment-action" href="{{ route('financial-documents.edit',$financialDocument) }}">ویرایش / حذف</a>@endif
                            @if($payment && $canManagePayments) @include('payments.manage-link', ['payment' => $payment, 'compactPaymentLink' => true]) @endif
                            @if($adjustmentDocument && $canAdjustBalance && !data_get($adjustmentDocument->properties, 'deleted_at'))<a class="asd-payment-action" href="{{ route('account-statements.adjustments.edit', [$customer, $adjustmentDocument]) }}">ویرایش / حذف</a>@endif
                        </td>@endif
                    </tr>
                @empty
                    <tr><td colspan="{{ $canManageDocuments ? 7 : 6 }}" class="asd-empty">{{ !empty($dateRange['from']) || !empty($dateRange['to']) ? 'در بازه انتخاب‌شده سندی ثبت نشده است.' : 'گردشی برای این شخص ثبت نشده است.' }}</td></tr>
                @endforelse
                </tbody>
            </table>
        </div>
