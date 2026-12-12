<?php

namespace App\Http\Controllers;

use App\Models\ActivityLog;
use App\Models\Category;
use App\Models\PreinvoiceOrder;
use App\Models\Product;
use App\Models\User;
use App\Services\InventoryCountFreezeService;
use App\Support\InventoryCountFreezeAccess;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;

class InventoryCountFreezeController extends Controller
{
    public function index(Request $request, InventoryCountFreezeService $service)
    {
        abort_unless(InventoryCountFreezeAccess::allows($request->user()), 403);

        $state = $service->state();
        $affectedIds = $state?->enabled ? json_decode($state->product_ids ?? '[]', true) : [];
        $previousProductIds = array_slice(array_filter((array) $request->old('product_ids', []), 'is_numeric'), 0, 100);

        return view('inventory-count-freeze.index', [
            'state' => $state,
            'categories' => Category::with('parent')->orderBy('name')->get(),
            'scopeLabel' => $service->scopeLabel($state),
            'affectedCount' => count($affectedIds),
            'affectedProducts' => $affectedIds !== [] && ! $state->all_products
                ? Product::whereKey($affectedIds)->orderBy('name')->limit(30)->get(['id', 'name', 'code'])
                : collect(),
            'changedBy' => $state?->enabled ? User::find($state->changed_by)?->name : null,
            'previousProducts' => $previousProductIds
                ? Product::whereKey($previousProductIds)->orderBy('name')->get(['id', 'name', 'code'])
                : collect(),
            'history' => $this->recentHistory(),
        ]);
    }

    private function recentHistory()
    {
        if (! Schema::hasTable('activity_logs')) {
            return collect();
        }

        // Keep this summary bounded on installations that have no index on action.
        $latestId = (int) ActivityLog::max('id');

        return ActivityLog::with('user:id,name')
            ->where('id', '>', max(0, $latestId - 20_000))
            ->whereIn('action', ['inventory_count_freeze.enabled', 'inventory_count_freeze.disabled'])
            ->latest('id')->limit(6)->get();
    }

    public function products(Request $request)
    {
        abort_unless(InventoryCountFreezeAccess::allows($request->user()), 403);
        $data = $request->validate([
            'q' => 'nullable|string|max:100',
            'category_id' => 'nullable|integer|exists:categories,id',
            'page' => 'sometimes|integer|min:1|max:10000',
        ]);
        $query = trim(strtr($data['q'] ?? '', array_combine(
            preg_split('//u', '۰۱۲۳۴۵۶۷۸۹', -1, PREG_SPLIT_NO_EMPTY), range(0, 9)
        )));
        $categoryId = $data['category_id'] ?? null;
        if (($query !== '' && mb_strlen($query) < 2) || ($query === '' && ! $categoryId)) {
            return response()->json(['products' => [], 'has_more' => false]);
        }

        $products = Product::query()
            ->when($categoryId, fn ($builder) => $builder->whereIn('category_id', Category::selfAndDescendantIds((int) $categoryId)))
            ->when($query !== '', fn ($builder) => $builder
                ->where(fn ($match) => $match->where('name', 'like', '%'.$query.'%')->orWhere('code', 'like', '%'.$query.'%'))
                ->orderByRaw('CASE WHEN code = ? THEN 0 ELSE 1 END', [$query]))
            ->orderBy('name')->orderBy('id')->simplePaginate(20, ['id', 'name', 'code']);

        return response()->json(['products' => $products->items(), 'has_more' => $products->hasMorePages()]);
    }

    public function preview(Request $request, InventoryCountFreezeService $service)
    {
        abort_unless(InventoryCountFreezeAccess::allows($request->user()), 403);
        $data = $this->validated($request);

        $impact = $service->preview($data['category_ids'] ?? [], $request->boolean('all_products'), $data['product_ids'] ?? []);
        $documents = PreinvoiceOrder::whereKey(array_slice($impact['affected_order_ids'], 0, 30))
            ->orderBy('id')->get(['id', 'uuid'])->map(fn ($order) => [
                'reference' => $order->uuid ?: (string) $order->id,
                'release_rows' => $impact['release_rows_by_order'][$order->id] ?? 0,
            ]);
        unset($impact['affected_order_ids'], $impact['release_rows_by_order']);

        return response()->json($impact + ['documents' => $documents]);
    }

    public function update(Request $request, InventoryCountFreezeService $service)
    {
        abort_unless(InventoryCountFreezeAccess::allows($request->user()), 403);
        $data = $this->validated($request);
        if ($request->boolean('enabled')) {
            $request->validate(['acknowledge' => 'accepted', 'version' => 'required|integer|min:0']);
            $result = $service->activate($data['category_ids'] ?? [], $request->boolean('all_products'), $request->user(), (int) $request->input('version'), $data['product_ids'] ?? []);
            $message = 'انبارگردانی فعال شد. '.$result['released_rows'].' ردیف رزرو آزاد و '.$result['archived_rows'].' ردیف تاریخی بایگانی شد.';
        } else {
            $request->validate(['version' => 'required|integer|min:0']);
            $service->deactivate($request->user(), (int) $request->input('version'));
            $message = 'انبارگردانی پایان یافت. رزروها خودکار برنمی‌گردند؛ پیش‌فاکتورها باید دوباره ثبت و بررسی شوند.';
        }

        $destination = $request->boolean('enabled') && $request->input('return_to') === 'control'
            ? 'inventory-count-freeze.index' : 'stocktake.index';

        return redirect()->route($destination)->with('success', $message);
    }

    private function validated(Request $request): array
    {
        return $request->validate([
            'enabled' => 'sometimes|boolean',
            'all_products' => 'sometimes|boolean',
            'category_ids' => 'sometimes|array|max:1000|prohibits:product_ids',
            'category_ids.*' => 'integer|distinct|exists:categories,id',
            'product_ids' => ['sometimes', 'array', 'max:100', Rule::prohibitedIf($request->boolean('all_products'))],
            'product_ids.*' => 'integer|distinct|exists:products,id',
        ]);
    }
}
