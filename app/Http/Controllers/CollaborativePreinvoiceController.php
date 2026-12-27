<?php

namespace App\Http\Controllers;

use App\Models\PreinvoiceOrder;
use App\Models\ProductVariant;
use App\Services\SalesDocumentAccessService;
use App\Services\PreinvoiceBundleStockService;
use App\Services\PreinvoiceReservationService;
use App\Services\PreinvoiceDraftReservationService;
use App\Services\PreinvoiceDiscountService;
use App\Services\PreinvoiceDiscountHydrator;
use App\Support\ActivityLogger;
use App\Support\ReservationSideEffects;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class CollaborativePreinvoiceController extends Controller
{
    private function order(string $uuid): PreinvoiceOrder
    {
        return PreinvoiceOrder::where('uuid', $uuid)->with('invoice')->firstOrFail();
    }

    private function authorizeOrder(PreinvoiceOrder $order): bool
    {
        // Once submitted, changes must pass through the workflow, including a
        // returned order whose existing reservation must not be duplicated.
        abort_if($order->sales_stage !== null && $order->status === PreinvoiceOrder::STATUS_PENDING_FINANCE, 403);
        $access = app(SalesDocumentAccessService::class);
        $finance = app(PreinvoiceController::class)->canFinanceEditPreinvoice($order, auth()->user());
        abort_unless($finance || $access->canSellerEditPreinvoiceItems($order, auth()->user()), 403);
        return $finance;
    }

    private function document(PreinvoiceOrder $order): array
    {
        $order->load('items.product', 'items.variant');
        return ['uuid' => $order->uuid, 'status' => $order->status, 'total' => (int) $order->total_price,
                'items' => $order->items->map(fn ($item) => [
                    'id' => $item->id, 'variant_id' => $item->variant_id, 'product_id' => $item->product_id, 'source_warehouse_id' => $item->source_warehouse_id,
                    'name' => ($item->product?->name ?? '').' / '.($item->variant?->variant_name ?? '').' — '.\App\Services\SalesWarehouseSource::label($item->source_warehouse_id),
                    'quantity' => (int) $item->quantity, 'price' => (int) $item->price,
                    'line_discount_amount' => (int) $item->line_discount_amount,
                ])->values()->all()];
    }

    public function show(string $uuid)
    {
        $order = $this->order($uuid);
        if ($order->invoice) {
            abort_unless(app(SalesDocumentAccessService::class)->canSellerEditInvoiceItems($order->invoice, auth()->user()), 403);
            return redirect()->route('preinvoice.my.invoice-correction.edit', $order->invoice->uuid);
        }
        $this->authorizeOrder($order);
        return view('preinvoice.collaborative', ['order' => $order]);
    }

    public function state(string $uuid)
    {
        $order = $this->order($uuid);
        if ($order->invoice) {
            abort_unless(app(SalesDocumentAccessService::class)->canViewInvoiceReadonly($order->invoice, auth()->user()), 403);
            return response()->json(['converted' => true, 'url' => route('preinvoice.my.invoice-correction.edit', $order->invoice->uuid)]);
        }
        $this->authorizeOrder($order);
        return response()->json(['document' => $this->document($order)]);
    }

    public function search(string $uuid, Request $request)
    {
        $this->authorizeOrder($this->order($uuid));
        $query = trim((string) $request->query('q', ''));
        if (mb_strlen($query) < 2) return response()->json(['items' => []]);
        $variants = ProductVariant::with('product:id,name')->where('is_active', true)
            ->whereHas('product', fn ($p) => $p->forErpSales(false))
            ->where(function ($builder) use ($query) {
                $builder->where('variant_name', 'like', '%'.$query.'%')
                    ->orWhereHas('product', fn ($p) => $p->where('name', 'like', '%'.$query.'%'));
            })->orderBy('id')->limit(30)->get();
        return response()->json(['items' => $variants->map(fn ($variant) => [
            'id' => $variant->id, 'name' => ($variant->product?->name ?? '').' / '.$variant->variant_name,
            'price' => (int) $variant->sell_price, 'stock' => (int) $variant->stock,
        ])]);
    }

    public function change(string $uuid, Request $request)
    {
        $data = $request->validate([
            'action' => 'required|in:add,set,remove', 'item_id' => 'nullable|integer',
            'variant_id' => 'nullable|integer', 'field' => 'nullable|in:quantity,price',
            'value' => 'nullable|integer|min:0|max:1000000000000',
            'expected' => 'nullable|integer|min:0', 'expected_quantity' => 'nullable|integer|min:0',
            'expected_price' => 'nullable|integer|min:0', 'reason' => 'required|string|min:3|max:1000',
        ]);
        $result = ReservationSideEffects::transaction(function () use ($uuid, $data) {
            auth()->user()->newQuery()->whereKey(auth()->id())->lockForUpdate()->firstOrFail();
            $order = PreinvoiceOrder::where('uuid', $uuid)->lockForUpdate()->with('invoice')->firstOrFail();
            if ($order->invoice) {
                abort_unless(app(SalesDocumentAccessService::class)->canViewInvoiceReadonly($order->invoice, auth()->user()), 403);
                return ['converted' => true, 'url' => route('preinvoice.my.invoice-correction.edit', $order->invoice->uuid)];
            }
            $finance = $this->authorizeOrder($order);
            if (!$finance && \App\Support\SalesWorkflow::enabled() && ($data['field'] ?? '') === 'price') {
                throw ValidationException::withMessages(['price' => 'قیمت هر ردیف از نرخ فروش کالا تعیین می‌شود.']);
            }
            if ($finance) app(PreinvoiceReservationService::class)->assertFinanceApprovable($order, auth()->user(), true);
            if (!$finance && $order->customer_id) {
                $customer = \App\Models\Customer::lockForUpdate()->findOrFail($order->customer_id);
                app(\App\Services\CustomerSaleAuthorization::class)->assertCanSell($customer, auth()->user(), null, $order);
            }
            $items = $order->items()->lockForUpdate()->get();
            $before = $items->map->getAttributes()->all();
            $discountState = app(PreinvoiceDiscountHydrator::class)->hydrateForEditing($order);
            $item = $items->firstWhere('id', (int) ($data['item_id'] ?? 0));
            if ($data['action'] === 'add') {
                $variant = ProductVariant::whereKey((int) ($data['variant_id'] ?? 0))->where('is_active', true)->lockForUpdate()->firstOrFail();
                if ($items->contains('variant_id', $variant->id)) return ['conflict' => 'این کالا قبلاً اضافه شده است.', 'document' => $this->document($order)];
                if ((int) $variant->sell_price <= 0) throw ValidationException::withMessages(['price' => 'قیمت فروش کالا را ابتدا تعیین کنید.']);
                if (! $finance) app(PreinvoiceBundleStockService::class)->assertErpIncrease((int) $variant->product_id, (int) $variant->id);
                $item = $order->items()->create(['product_id' => $variant->product_id, 'variant_id' => $variant->id,
                                                 'quantity' => 1, 'price' => (int) $variant->sell_price, 'line_total' => (int) $variant->sell_price,
                                                 'line_discount_amount' => 0, 'sort_order' => ((int) $items->max('sort_order')) + 1]);
                if ($finance) app(PreinvoiceReservationService::class)->adjustOfficialReservationDelta($order, $item, 1, auth()->user());
            } elseif ($data['action'] === 'remove') {
                if (!$item) return ['document' => $this->document($order)];
                if (!isset($data['expected_quantity'], $data['expected_price']) || (int) $item->quantity !== $data['expected_quantity'] || (int) $item->price !== $data['expected_price']) {
                    return ['conflict' => 'این ردیف در تب دیگری تغییر کرده است. پیش از حذف بررسی کنید.', 'document' => $this->document($order)];
                }
                if ($items->count() <= 1) throw ValidationException::withMessages(['items' => 'حداقل یک قلم باید در سند باقی بماند.']);
                if ($finance) app(PreinvoiceReservationService::class)->adjustOfficialReservationDelta($order, $item, -(int) $item->quantity, auth()->user());
                $item->delete();
            } else {
                if (!$item) return ['conflict' => 'این ردیف در تب دیگری حذف شده است.', 'document' => $this->document($order)];
                $field = $data['field'] ?? null;
                if (!$field || !isset($data['value'], $data['expected'])) throw ValidationException::withMessages(['items' => 'تغییر ارسالی ناقص است.']);
                if ($field === 'quantity' && ($data['value'] < 1 || $data['value'] > 1000000)) throw ValidationException::withMessages(['quantity' => 'تعداد باید بین ۱ و ۱۰۰۰۰۰۰ باشد.']);
                if ($field === 'price' && $data['value'] < 1) throw ValidationException::withMessages(['price' => 'قیمت باید بیشتر از صفر باشد.']);
                if ((int) $item->{$field} !== $data['expected'] && (int) $item->{$field} !== $data['value']) {
                    return ['conflict' => 'این مقدار در تب دیگری تغییر کرده است.', 'document' => $this->document($order)];
                }
                if ($field === 'quantity') {
                    $delta = $data['value'] - (int) $item->quantity;
                    if ($finance) app(PreinvoiceReservationService::class)->adjustOfficialReservationDelta($order, $item, $delta, auth()->user());
                    elseif ($delta > 0) app(PreinvoiceBundleStockService::class)->assertErpIncrease((int) $item->product_id, (int) $item->variant_id);
                }
                $item->update([$field => $data['value']]);
            }
            // Active drafts sync the delta below. Releasing first would turn a
            // previously held unit into a new sale after a channel change.
            if (! $finance && $order->status !== PreinvoiceOrder::STATUS_DRAFT && $order->is_auto_draft && $order->draft_token) {
                app(PreinvoiceDraftReservationService::class)->releaseTokenReservations(
                    (string) $order->draft_token,
                    (int) $order->created_by,
                    'draft_no_reservation',
                    'ویرایش همزمان پیش‌نویس بدون رزرو موجودی انجام شد؛ رزرو موقت قدیمی آزاد شد.'
                );
            }
            // Preserve the existing discount contract; recalculate allocations against new items.
            $order->load('items.product', 'items.variant');
            app(PreinvoiceDiscountService::class)->applyToOrder($order, [
                'invoice_discount_type' => $discountState['invoice_discount']['type'] ?? $order->invoice_discount_type,
                'invoice_discount_value' => $discountState['invoice_discount']['value'] ?? $order->invoice_discount_value,
                'discount_breakdown' => ['groups' => $discountState['product_groups'] ?? []],
            ]);
            if ($order->is_auto_draft) $order->update(['auto_saved_at' => now()]);
            if (! $finance && $order->status === PreinvoiceOrder::STATUS_DRAFT) {
                $draftToken = trim((string) ($order->draft_token ?? ''));
                if ($draftToken === '') {
                    $draftToken = (string) Str::uuid();
                    $order->update(['draft_token' => $draftToken]);
                }$draftItems = $order->items()->get(['product_id', 'variant_id', 'quantity', 'source_warehouse_id'])
                    ->map(fn ($row) => [
                        'product_id' => (int) $row->product_id,
                        'variant_id' => (int) $row->variant_id,
                        'source_warehouse_id' => $row->source_warehouse_id,
                        'quantity' => (int) $row->quantity,
                    ])->all();$reservationResult = app(PreinvoiceDraftReservationService::class)->syncReservationRows($draftToken,
                    (int) $order->created_by,
                    $draftItems,
                    (bool) $order->is_in_person,
                    $order->uuid,
                );if (! empty($reservationResult['skipped'])) {
                    throw ValidationException::withMessages(['items' => 'توکن پیش‌نویس به سند دیگری متصل است؛ سند را دوباره باز کنید.']);
                }}

            ActivityLogger::log('preinvoice_collaborative_item_edit', $order, $data['reason'], ['before' => $before, 'after' => $order->items()->get()->map->getAttributes()->all()]);
            return ['document' => $this->document($order->fresh())];
        });
        return response()->json($result);
    }
}
