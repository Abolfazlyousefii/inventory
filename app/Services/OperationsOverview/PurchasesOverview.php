<?php

namespace App\Services\OperationsOverview;

use App\Models\Purchase;
use App\Models\PurchaseItem;
use App\Models\PurchaseReturn;
use App\Support\ArchivedUsers;
use App\Support\JalaliDate;
use App\Support\ProductFinderSearchNormalizer;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;

final class PurchasesOverview
{
    public function statuses(): array
    {
        return ['normal' => 'بدون برگشت', 'returned' => 'دارای برگشت'];
    }

    // The purchase register and its export use first registration, not mutable purchased_at.
    // Autosaves are private work in progress. Inventory corrections have a dedicated supplier flag.
    public static function registered(array $filters = []): Builder
    {
        $query = Purchase::query()->whereHas('supplier', fn (Builder $supplier) =>
            $supplier->where('is_inventory_adjustment_source', false)
        );
        if ($filters['from'] ?? null) {
            $query->where('purchases.created_at', '>=', $filters['from'].' 00:00:00');
        }
        if ($filters['to'] ?? null) {
            $query->where('purchases.created_at', '<', Carbon::parse($filters['to'])->addDay()->startOfDay());
        }

        return $query;
    }

    public static function documents(array $filters = []): Builder
    {
        // Aggregate returns before joining to keep each invoice and its amount counted just once.
        $returns = PurchaseReturn::query()->select('purchase_id')
            ->selectRaw('SUM(total_amount) AS returned_amount')->groupBy('purchase_id');

        return self::registered($filters)
            ->leftJoinSub($returns, 'returns_by_purchase', 'returns_by_purchase.purchase_id', '=', 'purchases.id')
            ->select('purchases.*', 'returns_by_purchase.returned_amount');
    }

    public function listing(array $filters): array
    {
        $query = self::documents($filters);
        if (($filters['status'] ?? '') === 'returned') {
            $query->whereNotNull('returns_by_purchase.purchase_id');
        } elseif (($filters['status'] ?? '') === 'normal') {
            $query->whereNull('returns_by_purchase.purchase_id');
        }
        $search = $filters['q'] ?? '';
        if ($search !== '') {
            $query->where(function (Builder $query) use ($search) {
                $query->whereHas('supplier', fn (Builder $supplier) => SuppliersOverview::search($supplier, $search, false));
                if (ctype_digit($search)) {
                    $query->orWhere('purchases.id', (int) $search);
                }
                $query->orWhereHas('items', fn (Builder $items) => $items->where(function (Builder $names) use ($search) {
                    foreach (array_unique([$search, ...ProductFinderSearchNormalizer::databaseVariants($search)]) as $term) {
                        $pattern = '%'.strtr($term, ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
                        $names->orWhereRaw("product_name LIKE ? ESCAPE '!'", [$pattern])
                            ->orWhereRaw("variant_name LIKE ? ESCAPE '!'", [$pattern])
                            ->orWhereRaw("product_code LIKE ? ESCAPE '!'", [$pattern]);
                    }
                }));
            });
        }

        $totals = (clone $query)->toBase()->select([])
            ->selectRaw('COUNT(*) AS documents_count, SUM(purchases.total_amount) AS invoices_total, SUM(returned_amount) AS returns_total')
            ->first();
        $rows = $query->with('supplier:id,name,phone')->withSum('items', 'quantity')
            ->orderByDesc('purchases.created_at')->orderByDesc('purchases.id')
            ->paginate(15, ['*'], 'page', $filters['page'] ?? 1, (int) $totals->documents_count)
            ->through(fn (Purchase $purchase) => [
                'id' => $purchase->id,
                'cells' => [
                    ['text' => (string) $purchase->id, 'sub' => JalaliDate::dateTime($purchase->created_at)],
                    ['text' => $purchase->supplier->name, 'sub' => $purchase->supplier->phone],
                    (int) $purchase->items_sum_quantity,
                    self::state($purchase),
                    (int) $purchase->total_amount,
                ],
            ]);

        return [
            'stats' => [
                ['label' => 'خرید از تأمین‌کنندگان', 'value' => $rows->total(), 'unit' => 'سند'],
                ['label' => 'جمع فاکتورها', 'value' => (int) $totals->invoices_total, 'unit' => 'ریال'],
                ['label' => 'برگشت از این خریدها', 'value' => (int) $totals->returns_total, 'unit' => 'ریال'],
            ],
            'columns' => ['شماره خرید و تاریخ ثبت', 'تأمین‌کننده', 'تعداد کالا', 'وضعیت', 'مبلغ فاکتور (ریال)'],
            'rows' => $rows,
        ];
    }

    public static function state(Purchase $purchase): array
    {
        return $purchase->returned_amount !== null
            ? ['text' => 'دارای برگشت', 'tone' => 'warn']
            : ['text' => 'ثبت‌شده', 'tone' => 'good'];
    }

    public function detail(array $filters, int $id): array
    {
        $purchase = self::documents()->with(['supplier:id,name', 'user:id,name'])
            ->withSum('items', 'quantity')->findOrFail($id);
        $facts = [
            ['label' => 'تأمین‌کننده', 'value' => [
                'text' => $purchase->supplier->name,
                'link' => ['tab' => 'suppliers', 'id' => $purchase->supplier_id],
            ]],
            ['label' => 'ثبت‌کننده', 'value' => ArchivedUsers::display($purchase->user_id, $purchase->user?->name) ?: '—'],
            ['label' => 'وضعیت', 'value' => self::state($purchase)],
            ['label' => 'تعداد کالا', 'value' => (int) $purchase->items_sum_quantity],
            ['label' => 'کل تخفیف (ریال)', 'value' => (int) $purchase->total_discount],
            ['label' => 'مبلغ فاکتور (ریال)', 'value' => (int) $purchase->total_amount],
        ];
        if ($purchase->returned_amount !== null) {
            $facts[] = ['label' => 'برگشت از خرید (ریال)', 'value' => (int) $purchase->returned_amount];
        }

        $items = $purchase->items()->orderBy('id')
            ->paginate(20, ['*'], 'detail_page', $filters['detail_page'] ?? 1)
            ->through(fn (PurchaseItem $item) => ['cells' => [
                ['text' => $item->product_name ?: '—', 'sub' => implode(' · ', array_filter([
                    $item->variant_name, $item->product_code,
                ], fn ($part) => filled($part)))],
                (int) $item->quantity,
                (int) $item->buy_price,
                (int) $item->discount_amount,
                (int) $item->line_total,
            ]]);

        return [
            'title' => 'سند خرید '.$purchase->id,
            'subtitle' => 'ثبت اولیه در '.JalaliDate::dateTime($purchase->created_at),
            'facts' => $facts,
            'heading' => 'اقلام خرید',
            'columns' => ['کالا و تنوع', 'تعداد', 'فی (ریال)', 'تخفیف (ریال)', 'جمع ردیف (ریال)'],
            'rows' => $items,
        ];
    }
}
