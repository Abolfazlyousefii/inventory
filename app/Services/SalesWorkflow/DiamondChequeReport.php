<?php

namespace App\Services\SalesWorkflow;

use App\Models\ActivityLog;
use App\Models\SaeidianChequeEntry;
use App\Services\ChequeTrackingStart;
use App\Services\ReceivedChequeRegister;
use App\Support\PhoneNormalizer;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class DiamondChequeReport
{
    public function __construct(private readonly ReceivedChequeRegister $register) {}

    /** Amounts in rials. Only in_hand and deposited belong in the open cheque total. */
    public function forCustomers(array $ids): array
    {
        $ids = array_filter(array_map('intval', $ids), static fn ($id) => $id > 0);
        $report = array_fill_keys($ids, [
            'in_hand' => 0, 'deposited' => 0, 'bounced' => 0, 'unknown' => 0, 'overdue' => 0, 'items' => [],
        ]);
        if (!$report || !Schema::hasTable('cheques') || !Schema::hasTable('invoice_payments')
            || !Schema::hasTable('invoices')) {
            return $report;
        }

        $today = today('Asia/Tehran')->toDateString();
        $boundary = ChequeTrackingStart::lastChequeId();
        $seen = [];
        foreach ($this->register->customerInstruments(array_keys($report))->get() as $row) {
            $customer = (int) $row->customer_id;
            $number = $this->number($row->cheque_number);
            // A stale manual calendar entry cannot reopen a settled or replaced receipt.
            $seen[$customer][ltrim($number, '0')] = true;
            if (in_array($row->collection_state ?? null, ['replaced', 'cash_settled', 'cleared'], true)
                || !in_array($row->bank_state, ['in_hand', 'deposited', 'bounced', 'unknown'], true)) {
                continue;
            }
            $this->add($report[$customer], $today, $row->conflict ? 'unknown' : $row->bank_state,
                (int) $row->amount, $row->due_on, $row->id <= $boundary ? 'archive' : 'register',
                (int) $row->id, $number);
        }

        foreach ($this->calendarDeposits() as [$customer, $entry]) {
            $number = $this->number($entry->cheque_number);
            $key = ltrim($number, '0');
            if (!isset($report[$customer]) || $key === '' || isset($seen[$customer][$key])) {
                continue;
            }
            $seen[$customer][$key] = true;
            $this->add($report[$customer], $today, 'deposited', (int) $entry->amount,
                substr($entry->effective_date, 0, 10), 'calendar', (int) $entry->id, $number);
        }

        foreach ($report as &$summary) {
            usort($summary['items'], static fn ($a, $b) =>
                [$a['due_on'] ?? '9999', $a['source'], $a['id']] <=> [$b['due_on'] ?? '9999', $b['source'], $b['id']]);
        }

        return $report;
    }

    /** The accounting import stores the cheque serial and number as "serial/number". */
    private function number(?string $value): string
    {
        $parts = explode('/', PhoneNormalizer::normalizeDigits((string) $value));

        return preg_replace('/\D+/', '', end($parts)) ?? '';
    }

    /**
     * Linked deposits are already reflected in the register. Historical standalone
     * imports require a customer ID and a bank disposition, never a name match.
     */
    private function calendarDeposits(): iterable
    {
        if (!Schema::hasColumn('saeidian_cheque_entries', 'status') || !Schema::hasTable('activity_logs')) {
            return;
        }
        $entries = DB::table('saeidian_cheque_entries')->whereNull('cheque_id')
            ->where('kind', 'deposit')->where('status', 'active')->orderBy('id')
            ->get(['id', 'cheque_number', 'amount', 'effective_date']);
        if ($entries->isEmpty()) {
            return;
        }
        // Scope by the subject index before reading import metadata. Calendar notes are editable.
        $events = ActivityLog::query()->where('subject_type', SaeidianChequeEntry::class)
            ->whereIntegerInRaw('subject_id', $entries->pluck('id'))->where('action', 'saeidian_cheque.created')
            ->get()->keyBy('subject_id');
        foreach ($entries as $entry) {
            $meta = $events[$entry->id]->properties ?? null;
            if (str_starts_with($meta['source'] ?? '', 'accounting_excel_')
                && ($meta['external_cheque'] ?? false) === true && trim($meta['source_status'] ?? '') === 'نزد بانک'
                && (int) ($meta['amount'] ?? 0) === (int) $entry->amount
                && ($meta['due_date'] ?? null) === substr($entry->effective_date, 0, 10)) {
                yield [(int) ($meta['customer_id'] ?? 0), $entry];
            }
        }
    }

    private function add(array &$summary, string $today, string $state, int $amount, ?string $due_on,
        string $source, int $id, string $number): void
    {
        $summary[$state] += $amount;
        if ($due_on && $due_on < $today && in_array($state, ['in_hand', 'deposited'], true)) {
            $summary['overdue'] += $amount;
        }
        $suffix = substr($number, -4);
        $summary['items'][] = compact('state', 'amount', 'due_on', 'source', 'id', 'suffix');
    }
}
