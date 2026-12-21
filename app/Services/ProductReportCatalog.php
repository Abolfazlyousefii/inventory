<?php

namespace App\Services;

use App\Models\Category;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** A single view of today's catalogue for sales, stock, history and drill-down. */
final class ProductReportCatalog
{
    public array $warehouses = [];

    public array $eligible = [];

    public array $stock = [];

    public array $items = [];

    public bool $known = false;

    public bool $hasSource;

    private ?int $central;

    private bool $all;

    private bool $byVariant;

    public function __construct(private array $filters)
    {
        $this->all = ($filters['scope'] ?? 'active') === 'all';
        $this->byVariant = $filters['group'] === 'variant';
        $this->hasSource = Schema::hasColumn('invoice_items', 'source_warehouse_id');
        $source = $filters['warehouse'] ?? 'all';
        $central = DB::table('warehouses')->where('type', 'central')->pluck('id');
        $this->central = $central->count() === 1 ? (int) $central->first() : null;
        $showroom = DB::table('warehouses')->where('type', 'showroom');
        if (Schema::hasColumn('warehouses', 'parent_id')) {
            $showroom->whereNull('parent_id');
        }
        if (Schema::hasColumn('warehouses', 'is_active')) {
            $showroom->where('is_active', 1);
        }
        if ($source !== 'showroom' && $this->central) {
            $this->warehouses[] = $this->central;
        }
        if ($source !== 'central') {
            $this->warehouses = array_merge($this->warehouses, $showroom->pluck('id')->map(fn ($id) => (int) $id)->all());
        }
        $this->known = $this->warehouses !== [] && ($source === 'showroom' || $this->central !== null);
        $this->load();
    }

    private function load(): void
    {
        $products = DB::table('products as p')
            ->leftJoin('product_variants as v', 'v.product_id', '=', 'p.id')
            ->select('p.id', 'p.name', 'p.image_path', 'p.category_id', 'v.id as vid', 'v.variant_name');
        if (! empty($this->filters['category_id'])) {
            $products->whereIn('p.category_id', Category::selfAndDescendantIds((int) $this->filters['category_id']));
        }
        if (! empty($this->filters['product_id'])) {
            $products->where('p.id', $this->filters['product_id']);
        }
        if (! empty($this->filters['variant_id'])) {
            $products->where('v.id', $this->filters['variant_id']);
        }

        $pColumns = Schema::getColumnListing('products');
        $vColumns = Schema::getColumnListing('product_variants');
        $active = in_array('is_sellable', $pColumns) ? 'p.is_sellable = 1' : '1 = 1';
        foreach (['is_active', 'sales_enabled'] as $flag) {
            if (in_array($flag, $vColumns)) {
                $active .= " AND (v.id IS NULL OR v.{$flag} = 1)";
            }
        }
        $products->selectRaw("CASE WHEN {$active} THEN 1 ELSE 0 END AS enabled");
        if (in_array('code', $pColumns)) {
            $products->addSelect('p.code');
        }
        if (in_array('variant_code', $vColumns)) {
            $products->addSelect('v.variant_code');
        }
        $bundles = in_array('bundle_stock_mode', $pColumns) && in_array('is_bundle', $pColumns);
        if ($bundles) {
            $products->addSelect('p.is_bundle', 'p.bundle_stock_mode');
        }

        $stock = [];
        if ($this->known) {
            $query = DB::table('warehouse_stocks')->whereIn('warehouse_id', $this->warehouses);
            if (! empty($this->filters['product_id'])) {
                $query->where('product_id', $this->filters['product_id']);
            }
            foreach ($query->where('quantity', '>', 0)->get(['warehouse_id', 'product_id', 'product_variant_id', 'quantity']) as $row) {
                $key = $row->product_id.':'.(int) $row->product_variant_id;
                $stock[$key][$row->warehouse_id] = ($stock[$key][$row->warehouse_id] ?? 0) + (int) $row->quantity;
            }
        }
        $kits = $bundles && $this->central && in_array($this->central, $this->warehouses, true)
            ? $this->bundleQuantities() : [];

        foreach ($products->cursor() as $p) {
            $id = (int) $p->id;
            $vid = (int) $p->vid;
            $sku = "$id:$vid";
            $key = $this->key($id, $vid);
            if (! $this->all && ! $p->enabled) {
                continue;
            }
            $this->eligible[$sku] = true;
            $this->items[$key] ??= [
                'product_id' => $id, 'variant_id' => $this->byVariant ? $vid : 0, 'name' => $p->name,
                'code' => (string) (($this->byVariant ? ($p->variant_code ?? '') : '') ?: ($p->code ?? '')),
                'variant_name' => $this->byVariant ? ($p->variant_name ?: 'بدون تنوع') : '',
                'image_path' => $p->image_path, 'category_id' => $p->category_id, 'is_active' => false,
            ];
            $this->items[$key]['is_active'] = $this->items[$key]['is_active'] || (bool) $p->enabled;
            $quantities = $stock[$sku] ?? [];
            if (! empty($p->is_bundle) && $p->bundle_stock_mode === 'automatic' && $this->central && in_array($this->central, $this->warehouses, true)) {
                $quantities[$this->central] = $p->enabled ? ($kits[$vid] ?? 0) : 0;
            }
            $this->stock[$key] = ($this->stock[$key] ?? 0) + array_sum($quantities);
        }
    }

    /** Automatic kits use reserved components, never their ordinary component or parent stock. */
    private function bundleQuantities(): array
    {
        return DB::table('product_bundle_components as recipe')
            ->leftJoin('bundle_component_allocations as allocation', function ($join) {
                $join->on('allocation.bundle_variant_id', '=', 'recipe.bundle_variant_id')
                    ->on('allocation.component_variant_id', '=', 'recipe.component_variant_id');
            })->leftJoin('product_variants as part', 'part.id', '=', 'recipe.component_variant_id')
            ->leftJoin('products as parent', 'parent.id', '=', 'part.product_id')
            ->selectRaw('recipe.bundle_variant_id, MIN(CASE WHEN part.is_active=1 AND part.sales_enabled=1 AND parent.is_sellable=1 AND parent.is_bundle=0 AND recipe.quantity>0 THEN COALESCE(allocation.remaining,0) * 1.0 / recipe.quantity ELSE 0 END) AS qty')
            ->groupBy('recipe.bundle_variant_id')->pluck('qty', 'bundle_variant_id')
            ->map(fn ($qty) => max(0, (int) $qty))->all();
    }

    public function key(int $product, int $variant): string
    {
        return $product.':'.($this->byVariant ? $variant : 0);
    }

    public function accepts(object $line): bool
    {
        if ((int) $line->quantity <= 0) {
            return false;
        }
        $source = (int) ($line->source_warehouse_id ?? 0) ?: $this->central;
        if ($source && ! in_array($source, $this->warehouses, true)) {
            return false;
        }
        if (! $source && ($this->filters['warehouse'] ?? 'all') !== 'all') {
            return false;
        }
        $id = (int) $line->product_id;
        $vid = (int) $line->variant_id;
        if (! empty($this->filters['variant_id']) && $vid !== (int) $this->filters['variant_id']) {
            return false;
        }
        if (isset($this->eligible["$id:$vid"])) {
            return true;
        }
        if (! $this->all || ! empty($this->filters['category_id']) || (! empty($this->filters['product_id']) && $id !== (int) $this->filters['product_id'])) {
            return false;
        }

        // A historical invoice can outlive a removed SKU. It is never shown under active-only.
        $this->items[$this->key($id, $vid)] ??= [
            'product_id' => $id, 'variant_id' => $this->byVariant ? $vid : 0,
            'name' => $line->name ?? 'کالای حذف‌شده #'.$id, 'code' => '', 'category_id' => $line->category_id ?? null,
            'variant_name' => $this->byVariant ? ($vid ? 'تنوع حذف‌شده #'.$vid : 'بدون تنوع') : '',
            'image_path' => null, 'is_active' => false,
        ];

        return true;
    }
}
