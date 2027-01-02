<?php

namespace App\Services\OperationsOverview;

use App\Models\Purchase;
use App\Models\Supplier;
use App\Support\JalaliDate;
use App\Support\PhoneNormalizer;
use App\Support\ProductFinderSearchNormalizer;
use Illuminate\Database\Eloquent\Builder;

final class SuppliersOverview
{
    public function statuses(): array
    {
        return ['with_purchase' => 'دارای خرید', 'without_purchase' => 'بدون خرید'];
    }

    public static function search(Builder $query, string $search, bool $matchId = true): void
    {
        $query->where(function (Builder $where) use ($search, $matchId) {
            foreach (array_unique([$search, ...ProductFinderSearchNormalizer::databaseVariants($search)]) as $term) {
                $pattern = '%'.strtr($term, ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
                $where->orWhereRaw("suppliers.name LIKE ? ESCAPE '!'", [$pattern]);
            }
            if ($matchId && ctype_digit($search)) {
                $where->orWhere('suppliers.id', (int) $search);
            }
            if (preg_match('/^[+0-9 ()-]+$/D', $search)) {
                $digits = preg_replace('/\D+/', '', $search);
                if (strlen($digits) >= 4) {
                    $number = strlen($digits) >= 10 ? PhoneNormalizer::normalize($digits) : $digits;
                    $where->orWhere('suppliers.phone', 'like', '%'.$number.'%');
                }
            }
        });
    }

    private function suppliers(): Builder
    {
        return Supplier::query()->where('suppliers.is_inventory_adjustment_source', false);
    }

    public function listing(array $filters): array
    {
        $purchases = PurchasesOverview::registered($filters)->groupBy('supplier_id')
            ->selectRaw('supplier_id, COUNT(*) AS invoice_count, SUM(total_amount) AS invoice_amount, MAX(created_at) AS latest_registration');
        $query = $this->suppliers()->leftJoinSub($purchases, 'history', 'suppliers.id', '=', 'history.supplier_id');
        if (($filters['q'] ?? '') !== '') {
            self::search($query, $filters['q']);
        }
        if (($filters['status'] ?? '') === 'without_purchase') {
            $query->whereNull('history.supplier_id');
        } elseif (($filters['status'] ?? '') === 'with_purchase' || !empty($filters['from']) || !empty($filters['to'])) {
            $query->whereNotNull('history.supplier_id');
        }

        $summary = (clone $query)->toBase()
            ->selectRaw('COUNT(*) AS supplier_count, SUM(invoice_count) AS invoice_count, SUM(invoice_amount) AS invoice_amount')
            ->first();
        $rows = $query->orderByDesc('history.latest_registration')->orderBy('suppliers.id')
            ->paginate(15, ['suppliers.id', 'suppliers.name', 'suppliers.phone', 'history.*'], 'page', $filters['page'] ?? 1, (int) $summary->supplier_count)
            ->through(fn (Supplier $supplier) => [
                'id' => $supplier->id,
                'cells' => [
                    ['text' => $supplier->name, 'sub' => 'کد '.$supplier->id],
                    $supplier->phone ?: '—',
                    JalaliDate::date($supplier->latest_registration),
                    (int) $supplier->invoice_count,
                    (int) $supplier->invoice_amount,
                ],
            ]);

        return [
            'stats' => [
                ['label' => 'تأمین‌کنندگان', 'value' => $rows->total(), 'unit' => ''],
                ['label' => 'فاکتورهای خرید', 'value' => (int) $summary->invoice_count, 'unit' => 'سند'],
                ['label' => 'جمع فاکتورها', 'value' => (int) $summary->invoice_amount, 'unit' => 'ریال'],
            ],
            'columns' => ['تأمین‌کننده', 'شماره تماس', 'آخرین خرید', 'تعداد فاکتور', 'جمع فاکتورها (ریال)'],
            'rows' => $rows,
        ];
    }

    public function detail(array $filters, int $id): array
    {
        $supplier = $this->suppliers()->findOrFail($id);
        $history = PurchasesOverview::documents($filters)->where('purchases.supplier_id', $supplier->id);
        $summary = (clone $history)->toBase()->select([])
            ->selectRaw('COUNT(*) AS invoice_count, SUM(total_amount) AS invoice_amount, SUM(returned_amount) AS returned_amount')
            ->first();
        $rows = $history->orderByDesc('purchases.created_at')->orderByDesc('purchases.id')
            ->paginate(20, ['*'], 'detail_page', $filters['detail_page'] ?? 1, (int) $summary->invoice_count)
            ->through(fn (Purchase $purchase) => ['cells' => [
                ['text' => (string) $purchase->id, 'link' => ['tab' => 'purchases', 'id' => $purchase->id]],
                JalaliDate::dateTime($purchase->created_at),
                PurchasesOverview::state($purchase),
                (int) $purchase->total_amount,
            ]]);
        $address = implode('، ', array_filter([$supplier->province, $supplier->city, $supplier->address]));

        return [
            'title' => $supplier->name,
            'subtitle' => 'کد تأمین‌کننده '.$supplier->id,
            'facts' => [
                ['label' => 'شماره تماس', 'value' => $supplier->phone ?: '—'],
                ['label' => 'نشانی', 'value' => $address ?: '—'],
                ['label' => 'تعداد فاکتور', 'value' => $rows->total()],
                ['label' => 'جمع فاکتورها (ریال)', 'value' => (int) $summary->invoice_amount],
                ['label' => 'برگشت از این خریدها (ریال)', 'value' => (int) $summary->returned_amount],
            ],
            'heading' => !empty($filters['from']) || !empty($filters['to']) ? 'خریدهای بازهٔ انتخابی' : 'سوابق خرید',
            'columns' => ['شماره خرید', 'تاریخ ثبت', 'وضعیت', 'مبلغ فاکتور (ریال)'],
            'rows' => $rows,
        ];
    }
}
