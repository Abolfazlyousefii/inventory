<?php

namespace App\Exports;

use App\Models\{ActivityLog, FinancialAccountDocument, Invoice, InvoicePayment, PersonnelAccountDocument, Purchase, PurchaseReturn, PurchaseReturnRevision, SalesReturnDocument, SupplierAccountTransaction, WarehouseTransfer};
use App\Support\JalaliDate;
use Illuminate\Support\Collection;
use Maatwebsite\Excel\Concerns\WithMultipleSheets;

final class PersonAccountDirectoryExport implements WithMultipleSheets
{
    private array $references = [];

    public function __construct(private Collection $accounts, private Collection $documents, private string $caption)
    {
        // Resolve printed numbers in batches within the same snapshot as the balances.
        $lines = $documents->flatten(2)->groupBy('reference_type');
        foreach ([
            Invoice::class => 'uuid', SalesReturnDocument::class => 'document_number',
            WarehouseTransfer::class => 'reference', PurchaseReturn::class => 'document_number',
            FinancialAccountDocument::class => 'title', PersonnelAccountDocument::class => 'description',
            InvoicePayment::class => 'method',
        ] as $model => $field) {
            if (!$lines->has($model)) continue;
            $query = $model === PurchaseReturn::class ? $model::withTrashed() : $model::query();
            $this->references[$model] = $query->whereIntegerInRaw('id', $lines[$model]->pluck('reference_id'))
                ->pluck($field, 'id');
        }
    }

    public function sheets(): array
    {
        return [
            new PersonAccountDirectorySheet('خلاصه اشخاص', $this->caption,
                ['کد شخص','نام شخص','نوع حساب','موبایل','شهر','فروشنده فعلی','مانده اول دوره','گردش بدهکار','گردش بستانکار','مانده بدهکار','مانده بستانکار','وضعیت نهایی','تعداد اسناد','آخرین سند'],
                [14,31,18,19,18,26,23,23,23,23,23,18,16,19], ['G','H','I','J','K','M'], $this->summary()),
            new PersonAccountDirectorySheet('ریز اسناد مؤثر', $this->caption,
                ['کد شخص','نام شخص','نوع حساب','فروشنده فعلی','تاریخ سند','شماره سند','نوع سند','بدهکار','بستانکار','مانده پس از سند','زمان ثبت','شرح'],
                [14,31,18,26,18,22,32,23,23,24,24,54], ['H','I'], $this->details()),
        ];
    }

    private function summary(): \Generator
    {
        foreach ($this->accounts as $account) {
            yield [
                (string) $account->id, $account->display_name, $account->account_role === 'customer' ? 'مشتری' : 'تأمین‌کننده',
                (string) $account->mobile, $account->city, $account->seller_name, (int) $account->opening,
                (int) $account->period_debit, (int) $account->period_credit, (int) $account->debt, (int) $account->credit,
                $account->balance > 0 ? 'بدهکار' : ($account->balance < 0 ? 'بستانکار' : 'تسویه'),
                (int) $account->document_count, JalaliDate::date($account->last_document, ''),
            ];
        }
    }

    private function details(): \Generator
    {
        foreach ($this->accounts as $account) {
            $balance = (int) $account->opening;
            $rows = $this->documents[$account->account_role][$account->id] ?? [];
            foreach ($rows as $line) {
                $debit = $line->type === 'debit' ? (int) $line->amount : 0;
                $credit = $line->type === 'credit' ? (int) $line->amount : 0;
                $balance += $debit - $credit;
                [$number, $title] = $this->reference($line);
                yield [
                    (string) $account->id, $account->display_name, $account->account_role === 'customer' ? 'مشتری' : 'تأمین‌کننده',
                    $account->seller_name, JalaliDate::date($line->statement_date), (string) $number, $title,
                    $debit, $credit, $balance, JalaliDate::dateTime($line->created_at), $line->note,
                ];
            }
            if ($balance !== (int) $account->balance || count($rows) !== (int) $account->document_count) {
                throw new \LogicException('جمع اسناد با مانده گزارش همخوانی ندارد.');
            }
        }
    }

    private function reference(object $line): array
    {
        $id = $line->reference_id ?: $line->id;
        $value = $this->references[$line->reference_type][$id] ?? null;
        return match ($line->reference_type) {
            \App\Models\CustomerLedger::ARCHIVED_SALE => [$line->id, 'بایگانی فروش'],
            Invoice::class => [$value ?: $id, 'فاکتور فروش'],
            SalesReturnDocument::class => [$value ?: $id, 'برگشت از فروش'],
            WarehouseTransfer::class => [$value ?: 'TR-'.$id, 'حواله انبار'],
            Purchase::class => ['PUR-'.$id, 'خرید'],
            PurchaseReturn::class => ['PR-'.($value ?: $id), 'برگشت از خرید'],
            PurchaseReturnRevision::class => [$id, 'اصلاح برگشت از خرید'],
            FinancialAccountDocument::class => ['FIN-'.$id, $value ?: 'سند مالی'],
            PersonnelAccountDocument::class => ['PER-'.$id, $value ?: 'سند پرسنلی'],
            SupplierAccountTransaction::class => [$id, 'تراکنش تأمین‌کننده'],
            ActivityLog::class => [$line->id, 'اصلاح مانده'],
            InvoicePayment::class => [$id, match ($value) {
                'cash' => 'دریافت نقدی', 'cheque' => 'دریافت چک', 'card' => 'دریافت کارت',
                'online' => 'دریافت آنلاین', 'bank_transfer' => 'دریافت حواله', default => 'دریافت وجه',
            }],
            default => [$line->id, $line->type === 'debit' ? 'ثبت بدهکار' : 'ثبت بستانکار'],
        };
    }
}
