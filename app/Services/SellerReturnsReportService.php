<?php

namespace App\Services;

use App\Models\Invoice;
use App\Models\User;
use App\Support\JalaliDate;
use App\Support\PhoneNormalizer;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

final class SellerReturnsReportService
{
    private const ADDITIVE = [
        'sales', 'shipped', 'quantity', 'healthy_amount', 'damaged_amount', 'unknown_amount',
        'return_quantity', 'return_amount', 'net', 'healthy_quantity', 'damaged_quantity', 'unknown_quantity',
    ];

    public function __construct(private InvoiceReturnLines $returnLines) {}

    private function salesTeam(): Builder
    {
        // Other departments can issue invoices but do not belong in this comparison.
        return User::query()->activeSellers()->where('department', 'فروش');
    }

    /** @return array<int, string> */
    public function sellers(): array
    {
        return $this->salesTeam()->orderBy('name')->pluck('name', 'id')->all();
    }

    /** One row per invoice, regardless of how many items and return documents it has. */
    public function report(array $filters): array
    {
        $seller = Invoice::effectiveSellerSql('i', 'p');
        $date = 'COALESCE(i.document_date, i.created_at)';
        $query = DB::table('invoices as i')
            ->leftJoin('preinvoice_orders as p', 'p.id', 'i.preinvoice_order_id')
            ->joinSub($this->salesTeam()->select('id', 'name'), 'u', 'u.id', '=', DB::raw($seller))
            ->whereNull('i.cancelled_at')
            ->where(fn ($q) => $q->whereNull('i.status')->orWhereNotIn('i.status', Invoice::cancelledStatuses()))
            ->whereRaw("$date >= ? AND $date < ?", [$filters['from'], CarbonImmutable::parse($filters['to'])->addDay()->toDateString()])
            ->select('i.id', 'i.uuid', 'i.total', 'i.status', 'i.customer_name', 'u.name as seller', 'u.id as seller_id')
            ->selectRaw("$date as sale_date")
            ->selectSub(DB::table('invoice_items as items')->selectRaw('SUM(items.quantity)')
                ->whereColumn('items.invoice_id', 'i.id'), 'quantity');

        if ($filters['seller_ids']) {
            $query->whereIntegerInRaw('u.id', $filters['seller_ids']);
        }
        if ($filters['status'] === 'shipped') {
            $query->where('i.status', Invoice::STATUS_SHIPPED);
        }

        $needle = $this->normalize($filters['q']);
        $invoices = [];
        $labels = Invoice::statusLabels();
        foreach ($query->orderByDesc('i.id')->cursor() as $row) {
            if ($needle !== '' && ! str_contains($this->normalize($row->uuid.' '.$row->customer_name), $needle)) {
                continue;
            }

            $id = (int) $row->id;
            $invoices[$id] = [
                'id' => $id, 'number' => (string) $row->uuid, 'seller_id' => (int) $row->seller_id,
                'seller' => $row->seller,
                'customer' => $row->customer_name ?: 'بدون نام',
                'date' => JalaliDate::date($row->sale_date), 'status' => $labels[$row->status] ?? 'نامشخص',
                'is_shipped' => $row->status === Invoice::STATUS_SHIPPED,
                'sales' => (int) $row->total, 'quantity' => (int) $row->quantity,
                'shipped' => $row->status === Invoice::STATUS_SHIPPED ? (int) $row->total : 0,
                'returns' => [],
            ] + array_fill_keys(self::ADDITIVE, 0);
        }

        $lines = $this->returnLines->forInvoices(array_keys($invoices));
        $itemIds = array_unique(array_filter(array_column($lines, 'invoice_item_id')));
        $sold = $itemIds ? DB::table('invoice_items')->whereIntegerInRaw('id', $itemIds)->pluck('quantity', 'id') : [];
        foreach ($lines as $line) {
            $kind = $line['condition'];
            if ($filters['condition'] !== 'all' && $filters['condition'] !== $kind) {
                continue;
            }
            $line['date'] = JalaliDate::date($line['date']);
            $line['sold_quantity'] = $sold[$line['invoice_item_id']] ?? null;
            $invoice = &$invoices[$line['invoice_id']];
            $invoice['returns'][] = $line;
            $invoice[$kind.'_amount'] += $line['amount'];
            $invoice[$kind.'_quantity'] += $line['quantity'];
            $invoice['return_quantity'] += $line['quantity'];
            $invoice['return_amount'] += $line['amount'];
            unset($invoice);
        }

        $summary = $this->blank();
        $sellers = $months = $rows = [];
        foreach ($invoices as $row) {
            $returned = (bool) $row['returns'];
            if (($filters['invoice_filter'] === 'returned' && ! $returned)
                || ($filters['invoice_filter'] === 'without' && $returned)) {
                continue;
            }
            $row['net'] = $row['sales'] - $row['return_amount'];
            $rows[] = $this->rates($row);
            $sellerId = $row['seller_id'];
            $month = substr($row['date'], 0, 7);
            $sellers[$sellerId] ??= ['seller_id' => $sellerId, 'seller' => $row['seller']] + $this->blank();
            $months[$month] ??= ['month' => $month] + $this->blank();
            $this->add($summary, $row);
            $this->add($sellers[$sellerId], $row);
            $this->add($months[$month], $row);
        }

        $sort = $filters['sort'];
        usort($rows, static fn ($a, $b) => ($b[$sort] <=> $a[$sort]) ?: ($b['date'] <=> $a['date']) ?: ($b['id'] <=> $a['id']));
        usort($sellers, static fn ($a, $b) => ($b['sales'] <=> $a['sales']) ?: ($a['seller_id'] <=> $b['seller_id']));
        ksort($months);

        return [
            'summary' => $this->rates($summary),
            'sellers' => array_map($this->rates(...), $sellers),
            'months' => array_map($this->rates(...), array_values($months)),
            'invoices' => $rows,
        ];
    }

    private function blank(): array
    {
        return ['count' => 0, 'returned_count' => 0, 'shipped_count' => 0] + array_fill_keys(self::ADDITIVE, 0);
    }

    private function add(array &$group, array $row): void
    {
        $group['count']++;
        $group['returned_count'] += (int) (bool) $row['returns'];
        $group['shipped_count'] += (int) $row['is_shipped'];
        foreach (self::ADDITIVE as $column) {
            $group[$column] += $row[$column];
        }
    }

    private function rates(array $row): array
    {
        // Never average percentages across invoices or sellers. A zero denominator has no rate.
        return $row + [
            'rate' => $row['sales'] > 0 ? round($row['return_amount'] * 100 / $row['sales'], 2) : null,
            'quantity_rate' => $row['quantity'] > 0 ? round($row['return_quantity'] * 100 / $row['quantity'], 2) : null,
        ];
    }

    private function normalize(string $text): string
    {
        return mb_strtolower(str_replace(['ي', 'ك', '‌', ' '], ['ی', 'ک', '', ''], PhoneNormalizer::normalizeDigits($text)));
    }
}
