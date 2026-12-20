<?php

namespace App\Services;

use App\Support\JalaliDate;
use Carbon\Carbon;

/** Display-only projections; source invoice amounts are never recalculated here. */
class TopProductsDashboard
{
    public function build(array $report, array $filters, iterable $categories): array
    {
        $catalog = [];
        foreach ($categories as $category) {
            $catalog[(int) $category->id] = $category;
        }
        // A rate or a distinct count cannot be summed across products.
        $metric = $filters['metric'] === 'revenue' ? 'revenue' : 'quantity';
        $groups = [];
        $roots = [];
        foreach ($report['rows'] as $row) {
            $id = (int) ($row['category_id'] ?? 0);
            $visited = [];
            while (isset($catalog[$id]) && $catalog[$id]->parent_id && isset($catalog[(int) $catalog[$id]->parent_id]) && ! isset($visited[$id])) {
                $visited[$id] = true;
                $id = (int) $catalog[$id]->parent_id;
            }
            $key = isset($catalog[$id]) ? $id : 0;
            $roots[(int) ($row['category_id'] ?? 0)] = $key;
            $groups[$key] ??= ['id' => $key, 'name' => $catalog[$key]->name ?? 'بدون دسته', 'quantity' => 0, 'revenue' => 0];
            $groups[$key]['quantity'] += $row['quantity'];
            $groups[$key]['revenue'] += $row['revenue'];
        }
        $groups = array_values($groups);
        usort($groups, fn ($a, $b) => ($b[$metric] <=> $a[$metric]) ?: ($a['id'] <=> $b['id']));
        // Bound the donut while preserving every rial/quantity in the denominator.
        if (count($groups) > 6) {
            $tail = array_splice($groups, 5);
            $groups[] = ['id' => null, 'name' => 'سایر دسته‌ها', 'quantity' => array_sum(array_column($tail, 'quantity')), 'revenue' => array_sum(array_column($tail, 'revenue'))];
        }
        $daily = array_column($report['trend'], null, 'day');
        $trend = [];
        $monthly = Carbon::parse($filters['from'])->diffInDays(Carbon::parse($filters['to'])) > 93;
        $end = min($filters['to'], now()->toDateString());
        for ($day = Carbon::parse($filters['from']); $day->toDateString() <= $end; $day->addDay()) {
            $date = $day->toDateString();
            $jalali = JalaliDate::date($date);
            $key = $monthly ? substr($jalali, 0, 7) : $jalali;
            $trend[$key] ??= ['day' => $key, 'quantity' => 0, 'revenue' => 0];
            $trend[$key]['quantity'] += (int) ($daily[$date]['quantity'] ?? 0);
            $trend[$key]['revenue'] += (int) ($daily[$date]['revenue'] ?? 0);
        }
        $top = $report['rows'];
        usort($top, fn ($a, $b) => $b[$metric] <=> $a[$metric]);
        $top = array_slice($top, 0, 5);
        $total = $report['summary'][$metric];

        return ['metric' => $metric, 'groups' => $groups, 'category_roots' => $roots, 'trend' => array_values($trend), 'monthly' => $monthly,
            'concentration' => $total > 0 ? round(array_sum(array_column($top, $metric)) / $total * 100, 1) : 0,
            'top_count' => count($top), 'supply_count' => count($report['supply'] ?? []),
            'bulk_count' => count(array_filter($report['rows'], fn ($r) => ($r['largest_share'] ?? 0) > 50)),
            'rated_count' => count(array_filter($report['rows'], fn ($r) => ($r['velocity'] ?? 0) > 0))];
    }
}
