<?php

namespace App\Support;

use App\Models\Invoice;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;

final class DispatchQueue
{
    private const BUCKETS = ['ready', 'incoming', 'finance', 'today', 'archive'];

    public readonly string $bucket;
    public readonly string $q;
    private readonly int $page;

    public function __construct(Request $request)
    {
        $filter = $request->query('bucket');
        $this->bucket = in_array($filter, self::BUCKETS, true) ? $filter : 'ready';
        $search = new CollectionQueue($request);
        $this->q = $search->q;
        $this->page = $search->page;
    }

    public function context(?int $page = null): array
    {
        $context = [];
        if ($this->bucket !== 'ready') $context['bucket'] = $this->bucket;
        if ($this->q !== '') $context['q'] = $this->q;
        if (($page ?? $this->page) > 1) $context['page'] = $page ?? $this->page;
        return $context;
    }

    public static function outgoing(): Builder
    {
        return Invoice::query()->where('status', Invoice::STATUS_READY_TO_SHIP)
            ->whereNull('cancelled_at')->whereNull('shipped_at');
    }

    public static function incoming(): Builder
    {
        return Invoice::query()->whereIn('status', CollectionQueue::activeStatuses())
            ->whereNull('cancelled_at')->whereNull('shipped_at');
    }

    public static function shipped(): Builder
    {
        return Invoice::query()->where('status', Invoice::STATUS_SHIPPED)->whereNull('cancelled_at')->whereNotNull('shipped_at');
    }

    private function query(string $bucket): Builder
    {
        $query = match ($bucket) {
            'incoming' => self::incoming(),
            'finance' => Invoice::query()->where('status', Invoice::STATUS_PENDING_FINANCE_REAPPROVAL)
                ->whereNull('cancelled_at')->whereNull('shipped_at')
                ->whereHas('preinvoiceOrder', fn ($order) => $order->where('sales_terms->review_request->kind', 'payment')),
            'today' => self::shipped()->where('shipped_at', '>=', today())->where('shipped_at', '<', today()->addDay()),
            'archive' => self::shipped(),
            default => self::outgoing(),
        };
        return CollectionQueue::searchInvoices($query, $this->q, in_array($bucket, ['today', 'archive'], true));
    }

    public function listing(): array
    {
        $bucket = $this->bucket;
        $q = $this->q;
        $counts = [];
        foreach (['ready', 'incoming', 'finance', 'today'] as $name) {
            $counts[$name] = $this->query($name)->count();
        }
        $query = $this->query($bucket);
        $total = $counts[$bucket] ?? (clone $query)->count();
        $page = min($this->page, max(1, (int) ceil($total / 20)));
        $context = $this->context($page);
        if (in_array($bucket, ['today', 'archive'], true)) {
            $query->orderByDesc('shipped_at')->orderByDesc('id');
        } else {
            $query->orderBy('status_changed_at')->orderBy('id');
        }
        $invoices = $query->withCasts(['status_changed_at' => 'datetime'])
            ->with([
                'seller:id,name', 'preinvoiceOrder:id,seller_id,created_by,sales_stage',
                'preinvoiceOrder.seller:id,name', 'preinvoiceOrder.creator:id,name',
                'collectedBy:id,name', 'collectionStartedBy:id,name', 'shippedBy:id,name',
                'customer:id,address', 'dispatchReceipt', 'dispatchShippingMethod:id,name',
            ])
            ->withCount('items as lines_count')->withSum('items as units_count', 'quantity')
            ->withSum(['items as showroom_units' => fn ($i) => $i->whereNotNull('source_warehouse_id')], 'quantity')
            ->paginate(20, ['*'], 'page', $page, $total)->appends($this->context(1));
        return compact('invoices', 'counts', 'bucket', 'q', 'context');
    }
}
