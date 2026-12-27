<?php
namespace App\Services;

use App\Models\Customer;
use App\Models\CustomerLedger;
use App\Models\InvoicePayment;
use App\Models\PersonnelAccountDocument;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Schema;

class AccountStatementPresentationService
{
    /** One date definition for pagination and balances; never rewrite registration timestamps. */
    public function entries(Customer $customer): Builder
    {
        return $this->datedLedgers($customer->id);
    }

    public function datedLedgers(?int $customerId = null): Builder
    {
        // Preserve the booked date even if the reused invoice/payment ID
        // later changes or disappears. The original registration stays intact.
        $archiveDate = once(fn () => Schema::hasTable('legacy_sale_archives'))
            ? '(SELECT a.statement_date FROM legacy_sale_archives a
                WHERE a.ledger_id = customer_ledgers.id AND a.ledger_id = customer_ledgers.reference_id
                AND customer_ledgers.reference_type = ?),'
            : '';

        $datedEntries = CustomerLedger::query()
            ->when($customerId !== null, fn ($query) => $query->where('customer_id', $customerId))
            ->select('customer_ledgers.*')
            ->selectRaw('DATE(COALESCE((SELECT invoice_payments.paid_at FROM invoice_payments
                WHERE invoice_payments.id = customer_ledgers.reference_id
                AND customer_ledgers.reference_type = ?),
                (SELECT personnel_account_documents.document_date FROM personnel_account_documents
                WHERE personnel_account_documents.id = customer_ledgers.reference_id
                AND customer_ledgers.reference_type = ?),
                (SELECT financial_account_documents.document_date FROM financial_account_documents
                WHERE financial_account_documents.id = customer_ledgers.reference_id
                AND customer_ledgers.reference_type = ?),
                (SELECT i.document_date FROM invoices i WHERE i.id = customer_ledgers.reference_id AND customer_ledgers.reference_type = ?),
                (SELECT p.purchased_at FROM purchases p WHERE p.id = customer_ledgers.reference_id AND customer_ledgers.reference_type = ?),
                (SELECT wt.transferred_at FROM warehouse_transfers wt WHERE wt.id = customer_ledgers.reference_id AND customer_ledgers.reference_type = ?),
                (SELECT sr.applied_at FROM sales_return_documents sr WHERE sr.id = customer_ledgers.reference_id AND customer_ledgers.reference_type = ?),
                '.$archiveDate.'
                customer_ledgers.created_at)) AS statement_date', [
                    InvoicePayment::class, PersonnelAccountDocument::class, \App\Models\FinancialAccountDocument::class,
                    \App\Models\Invoice::class, \App\Models\Purchase::class, \App\Models\WarehouseTransfer::class, \App\Models\SalesReturnDocument::class,
                    ...($archiveDate !== '' ? [CustomerLedger::ARCHIVED_SALE] : []),
                ]);

        return CustomerLedger::query()->fromSub($datedEntries, 'customer_ledgers');
    }

    /** Validate Jalali input once; every consumer uses the same document-date boundaries. */
    public function dateRange(\Illuminate\Http\Request $request): array
    {
        $input = $request->validate(['from' => 'nullable|string|max:10', 'to' => 'nullable|string|max:10']);
        $range = ['from' => null, 'to' => null];
        foreach ($range as $key => $_) {
            if (filled($input[$key] ?? null)) {
                $range[$key] = \App\Support\JalaliDate::toGregorianDate($input[$key]);
                if (!$range[$key]) throw \Illuminate\Validation\ValidationException::withMessages([$key => 'تاریخ شمسی معتبر وارد کنید.']);
            }
        }
        if ($range['from'] && $range['to'] && $range['from'] > $range['to']) {
            throw \Illuminate\Validation\ValidationException::withMessages(['to' => 'تاریخ پایان نباید قبل از تاریخ شروع باشد.']);
        }
        return $range;
    }

    public function inRange(Builder $query, array $range): Builder
    {
        return $query->when($range['from'], fn ($q, $date) => $q->where('statement_date', '>=', $date))
            ->when($range['to'], fn ($q, $date) => $q->where('statement_date', '<=', $date));
    }

    public function rangeTotals(Customer $customer, array $range): array
    {
        $base = $this->entries($customer)->effectiveForBalance();
        $opening = (int) $customer->opening_balance;
        if ($range['from']) {
            $opening += (int) (clone $base)->where('statement_date', '<', $range['from'])
                ->selectRaw("COALESCE(SUM(CASE WHEN type = 'debit' THEN amount WHEN type = 'credit' THEN -amount ELSE 0 END), 0) AS movement")->value('movement');
        }
        $period = $this->inRange(clone $base, $range);
        $debit = (int) (clone $period)->where('type', 'debit')->sum('amount');
        $credit = (int) (clone $period)->where('type', 'credit')->sum('amount');
        return ['opening' => $opening, 'debit' => $debit, 'credit' => $credit, 'closing' => $opening + $debit - $credit];
    }

    /** Balances after each entry, in document-date order, including across page boundaries. */
    public function pageBalances(Customer $customer, Collection $rows, Collection $effectiveIds, int $netBalance): array
    {
        if ($rows->isEmpty()) return [];
        $first = $rows->first();
        $newer = $this->entries($customer)->effectiveForBalance()
            ->where(function ($query) use ($first) {
                if ($first->statement_date === null) {
                    $query->whereNotNull('statement_date')->orWhere(function ($sameDay) use ($first) {
                        $sameDay->whereNull('statement_date')
                            ->where(fn ($same) => $this->newerRegistration($same, $first));
                    });
                } else {
                    $query->where('statement_date', '>', $first->statement_date)->orWhere(function ($sameDay) use ($first) {
                        $sameDay->where('statement_date', $first->statement_date)
                            ->where(fn ($same) => $this->newerRegistration($same, $first));
                    });
                }
            })->selectRaw("COALESCE(SUM(CASE WHEN type = 'debit' THEN amount WHEN type = 'credit' THEN -amount ELSE 0 END), 0) AS movement")->value('movement');
        $balance = $netBalance - (int) $newer;
        $balances = [];
        foreach ($rows as $row) {
            $balances[$row->id] = $balance;
            if ($effectiveIds->has($row->id)) {
                $balance -= match ($row->type) {'debit' => (int) $row->amount, 'credit' => -(int) $row->amount, default => 0};
            }
        }
        return $balances;
    }

    private function newerRegistration(Builder $query, CustomerLedger $first): void
    {
        if ($first->created_at === null) {
            $query->whereNotNull('created_at')->orWhere(function ($same) use ($first) {
                $same->whereNull('created_at')->where('id', '>', $first->id);
            });

            return;
        }

        $query->where('created_at', '>', $first->created_at)->orWhere(function ($same) use ($first) {
            $same->where('created_at', $first->created_at)->where('id', '>', $first->id);
        });
    }
}
