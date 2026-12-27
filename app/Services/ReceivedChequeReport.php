<?php

namespace App\Services;

use App\Models\Customer;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

final class ReceivedChequeReport
{
    public function __construct(private readonly ReceivedChequeRegister $register) {}

    /** A single snapshot for the screen, print and workbook. The first seven days are a subset of the thirty. */
    public function summary(): array
    {
        $today = CarbonImmutable::today('Asia/Tehran');
        $from = $today->addDay()->toDateString();
        $weekEnd = $today->addDays(7)->toDateString();
        $end = $today->addDays(30)->toDateString();

        // Start with one row per physical cheque, even for receipts covering several invoices.
        // Return claims have no date restriction. An unresolved bounce may have no due date at all.
        $dateKey = "CASE WHEN bank_state <> 'bounced' THEN due_on END";
        $customerKey = "CASE WHEN bank_state = 'bounced' THEN customer_id END";
        $groups = $this->register->current()
            ->where('conflict', 0)
            ->where(fn ($query) => $query->where('bank_state', 'bounced')
                ->orWhere(fn ($due) => $due->whereIn('bank_state', ['in_hand', 'deposited'])
                    ->whereBetween('due_on', [$from, $end])))
            ->selectRaw("$dateKey as day, $customerKey as client_id, MIN(due_on) as first_due,
                COUNT(*) as qty, SUM(amount) as total, SUM(CASE WHEN bank_state = 'deposited' THEN amount ELSE 0 END) as deposited")
            ->groupByRaw("$dateKey, $customerKey")->get();

        $days = $groups->whereNotNull('day')->sortBy('day')->values();
        $bounces = $groups->whereNull('day')->sortBy([['total', 'desc'], ['client_id', 'asc']])->values();
        $names = Customer::withTrashed()->whereIntegerInRaw('id', $bounces->pluck('client_id')->filter())
            ->get(['id', 'name', 'first_name', 'last_name', 'company_name'])->keyBy('id');
        foreach ($bounces as $row) {
            $customer = $names->get($row->client_id);
            $row->customer = $customer?->display_name ?: $customer?->company_name ?: 'مشتری نامشخص';
        }
        $totals = static fn (Collection $rows): array => [
            'qty' => (int) $rows->sum('qty'),
            'amount' => (int) $rows->sum('total'),
        ];

        return [
            'today' => $today->toDateString(), 'from' => $from, 'week_end' => $weekEnd, 'end' => $end,
            'week' => $totals($days->where('day', '<=', $weekEnd)),
            'month' => $totals($days), 'bounced' => $totals($bounces),
            'days' => $days, 'customers' => $bounces,
        ];
    }
}
