<?php

namespace App\Support;

use App\Models\{ActivityLog, CustomerLedger, FinancialAccountDocument, Invoice, InvoicePayment, PersonnelAccountDocument, SalesReturnDocument, WarehouseTransfer};

/** Shared read-only document labels for the statement, print and XLSX. */
final class AccountStatementRow
{
    public static function describe(CustomerLedger $ledger, array $references): array
    {
        $referenceModel = static fn ($type, $key) => $ledger->reference_type === $type
            ? ($references[$key][$ledger->reference_id] ?? null) : null;
        $invoice = $referenceModel(Invoice::class, 'invoices');
        $payment = $referenceModel(InvoicePayment::class, 'payments');
        $adjustmentDocument = $referenceModel(ActivityLog::class, 'adjustmentDocuments');
        $transfer = $referenceModel(WarehouseTransfer::class, 'transfers');
        $salesReturn = $referenceModel(SalesReturnDocument::class, 'salesReturnDocuments');
        $personnelDocument = $referenceModel(PersonnelAccountDocument::class, 'personnelDocuments');
        $financialDocument = $referenceModel(FinancialAccountDocument::class, 'financialDocuments');
        $reference = (string) $ledger->id;
        $description = $ledger->note ?: ($ledger->type === 'debit' ? 'ثبت بدهکار' : 'ثبت بستانکار');
        $details = [];

        if ($ledger->reference_type === CustomerLedger::ARCHIVED_SALE) {
            $description = 'بایگانی فروش · '.SalesActivityFormat::fa($description);
        } elseif ($invoice) {
            $reference = $invoice->uuid;
            $description = 'فاکتور فروش';
            $invoiceCustomerName = trim((string) ($invoice->customer_name ?? ''));
            if ($invoiceCustomerName === '') {
                $invoiceCustomerName = trim((string) ($invoice->customer?->display_name ?? ''));
            }
            $details[] = ['text' => 'مشتری فاکتور: '.($invoiceCustomerName !== '' ? $invoiceCustomerName : 'نام مشتری ثبت نشده'), 'class' => 'asd-invoice-customer'];
        } elseif ($payment) {
            $reference = (string) $payment->id;
            $description = match ($payment->method) {
                'cash' => 'دریافت نقدی', 'cheque' => 'دریافت چک', 'online' => 'دریافت آنلاین',
                'card' => 'دریافت کارت', 'bank_transfer' => 'دریافت حواله', default => 'دریافت وجه',
            };
            $invoiceUuid = $payment->invoice?->uuid ?: ($references['invoices'][$payment->invoice_id]->uuid ?? null);
            if ($invoiceUuid) $description .= ' · فاکتور '.$invoiceUuid;
            if ($payment->invoice_id === null) {
                $invoicesForReceipt = $payment->allocatedInvoices;
                if ($invoicesForReceipt->isNotEmpty()) {
                    $description .= ' · فاکتور '.SalesActivityFormat::fa($invoicesForReceipt->take(3)->pluck('uuid')->implode('، '));
                    if ($invoicesForReceipt->count() > 3) $description .= ' و '.SalesActivityFormat::number($invoicesForReceipt->count() - 3).' مورد دیگر';
                }
                if ($payment->unappliedAmount() > 0) $details[] = [
                    'text' => 'تخصیص‌نیافته '.SalesActivityFormat::fa(Currency::formatRial($payment->unappliedAmount())),
                ];
            }
            if ($payment->method === 'cheque') {
                $numbers = $payment->relationLoaded('currentInstruments')
                    ? $payment->currentInstruments->pluck('cheque_number')->filter()
                    : collect([$payment->cheque?->cheque_number])->filter();
                if ($numbers->isNotEmpty()) $description .= ' · چک '.$numbers->take(2)->implode('، ');
                if ($numbers->count() > 2) $description .= ' و '.SalesActivityFormat::number($numbers->count() - 2).' مورد دیگر';
            }
        } elseif ($salesReturn) {
            $reference = $salesReturn->document_number;
            $description = 'برگشت از فروش';
        } elseif ($transfer) {
            $reference = $transfer->reference ?: 'TR-'.$transfer->id;
            $description = WarehouseTransfer::typeOptions()[$transfer->voucher_type] ?? 'سند انتقال';
        }
        if ($personnelDocument) {
            $reference = 'PER-'.$personnelDocument->id;
            $description = 'سند پرسنلی · '.$personnelDocument->description;
            if ($personnelDocument->reference) $details[] = ['text' => 'ارجاع سازه‌حساب: '.$personnelDocument->reference];
            $details[] = ['text' => 'ثبت‌کننده: '.($personnelDocument->creator?->name ?: '—')];
        }
        if ($financialDocument) {
            $reference = 'FIN-'.$financialDocument->id;
            $description = $financialDocument->title;
            $details[] = ['text' => $financialDocument->description];
            $details[] = ['text' => 'ثبت‌کننده: '.($financialDocument->creator?->name ?: '—')];
            if ($financialDocument->cancelled_at) $details[] = ['text' => 'سند حذف شده — بدون اثر در مانده', 'class' => 'text-danger'];
        }

        return compact('invoice', 'payment', 'adjustmentDocument', 'transfer', 'salesReturn', 'personnelDocument',
            'financialDocument', 'reference', 'description', 'details');
    }
}
