<?php

namespace App\Services;

use App\Models\Invoice;
use App\Models\SalesReturnDocument;
use App\Models\WarehouseTransfer;
use App\Support\SalesDocumentTotals;
use Brick\Math\BigInteger;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class SalesReturnCalculationService
{
    public function partitionRowsByInvoice(array $rows): Collection
    {
        $ids = array_column($rows, 'invoice_item_id');
        $sources = \App\Models\InvoiceItem::whereIn('id', $ids)->pluck('invoice_id', 'id');
        if ($sources->count() !== count(array_unique($ids))) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'items' => 'یکی از اقلام برگشت دیگر فاکتور مرجع معتبر ندارد.',
            ]);
        }

        return collect($rows)->groupBy(fn (array $row) => $sources[$row['invoice_item_id']])->sortKeys();
    }

    public function calculateDocumentPreview(SalesReturnDocument $document, array $rows): Collection
    {
        if ($document->hasMultipleSourceInvoices()) {
            $invoices = $document->sourceInvoices()->with(['items' => fn ($items) => $items->orderBy('id')->lockForUpdate()])
                ->lockForUpdate()->get()->keyBy('id');

            return $this->partitionRowsByInvoice($rows)->flatMap(function ($group, $invoiceId) use ($document, $invoices) {
                $invoice = $invoices->get($invoiceId);
                if (! $invoice || (int) $invoice->customer_id !== (int) $document->customer_id) {
                    throw \Illuminate\Validation\ValidationException::withMessages(['items' => 'فاکتور مرجع متعلق به مشتری سند نیست.']);
                }

                return $this->calculatePartitionedPreview($invoice, $group->values()->all(), (int) $document->id);
            });
        }

        $invoice = $document->sourceInvoices()->lockForUpdate()->firstOrFail();
        $invoice->setRelation('items', $invoice->items()->orderBy('id')->lockForUpdate()->get());

        return collect($document->isSimpleWorkflow()
            ? $this->calculatePartitionedPreview($invoice, $rows, (int) $document->id)
            : $this->calculateInternalPreview($invoice, $rows, (int) $document->id));
    }

    public function allocateInvoiceDiscount(Invoice $invoice): array
    {
        $items = $this->invoiceItems($invoice);
        $gross = $items->mapWithKeys(fn ($item) => [
            $item->id => SalesDocumentTotals::lineSubtotal($item),
        ]);
        $grossTotal = (int) $gross->sum();
        $extra = $this->separateInvoiceDiscount($invoice, $items);

        if ($extra <= 0 || $grossTotal <= 0) {
            return $items->mapWithKeys(fn ($item) => [$item->id => 0])->all();
        }

        $allocations = [];
        $used = 0;
        foreach ($items as $item) {
            $value = $this->proportion($extra, (int) ($gross[$item->id] ?? 0), $grossTotal);
            $allocations[$item->id] = $value;
            $used += $value;
        }

        $remainder = $extra - $used;
        foreach ($items as $item) {
            if ($remainder <= 0) {
                break;
            }
            $allocations[$item->id]++;
            $remainder--;
        }

        return $allocations;
    }

    public function invoiceItemBreakdowns(Invoice $invoice): array
    {
        $items = $this->invoiceItems($invoice);
        $allocations = $this->allocateInvoiceDiscount($invoice);

        return $items->mapWithKeys(function ($item) use ($allocations) {
            $quantity = max((int) $item->quantity, 0);
            $historicalUnitPrice = max((int) $item->price, 0);
            $gross = $quantity * $historicalUnitPrice;
            $lineDiscount = min(max((int) ($item->line_discount_amount ?? 0), 0), $gross);
            $invoiceDiscount = min(
                max((int) ($allocations[$item->id] ?? 0), 0),
                max($gross - $lineDiscount, 0)
            );
            $net = max($gross - $lineDiscount - $invoiceDiscount, 0);

            return [$item->id => [
                'historical_unit_price' => $historicalUnitPrice,
                'gross_amount' => $gross,
                'line_discount_total' => $lineDiscount,
                'line_discount_unit' => $quantity > 0 ? intdiv($lineDiscount, $quantity) : 0,
                'allocated_invoice_discount_total' => $invoiceDiscount,
                'allocated_invoice_discount_unit' => $quantity > 0 ? intdiv($invoiceDiscount, $quantity) : 0,
                'net_refund_total' => $net,
                'net_refund_unit_price' => $quantity > 0 ? intdiv($net, $quantity) : 0,
            ]];
        })->all();
    }

    public function cumulativeRefundAmount(int $netAmount, int $soldQuantity, int $returnedQuantity): int
    {
        $netAmount = max($netAmount, 0);
        $soldQuantity = max($soldQuantity, 0);
        $returnedQuantity = max(min($returnedQuantity, $soldQuantity), 0);

        if ($soldQuantity === 0 || $returnedQuantity === 0) {
            return 0;
        }

        if ($returnedQuantity === $soldQuantity) {
            return $netAmount;
        }

        return $this->proportion($netAmount, $returnedQuantity, $soldQuantity);
    }

    /** Round down to whole rials even when the intermediate product exceeds 64 bits. */
    private function proportion(int $amount, int $part, int $total): int
    {
        if ($part === 0 || $amount <= intdiv(PHP_INT_MAX, $part)) {
            return intdiv($amount * $part, $total);
        }

        return BigInteger::of($amount)->multipliedBy($part)->quotient($total)->toInt();
    }

    public function previouslyReturnedQuantities(array $invoiceItemIds, ?int $excludeDocumentId = null): array
    {
        if (! $invoiceItemIds) {
            return [];
        }

        $new = DB::table('sales_return_document_items as i')
            ->join('sales_return_documents as d', 'd.id', '=', 'i.document_id')
            ->whereIn('d.status', [SalesReturnDocument::STATUS_APPLIED, SalesReturnDocument::STATUS_PENDING_WAREHOUSE])
            ->when($excludeDocumentId, fn ($query) => $query->where('d.id', '<>', $excludeDocumentId))
            ->whereIn('i.invoice_item_id', $invoiceItemIds)
            ->groupBy('i.invoice_item_id')
            ->select('i.invoice_item_id')->selectRaw('SUM(i.return_quantity) AS returned_quantity')
            ->pluck('returned_quantity', 'invoice_item_id')
            ->all();
        $legacy = DB::table('warehouse_transfer_items as wi')
            ->join('warehouse_transfers as wt', 'wt.id', '=', 'wi.warehouse_transfer_id')
            ->where('wt.voucher_type', WarehouseTransfer::TYPE_CUSTOMER_RETURN)
            ->whereNotNull('wi.invoice_item_id')
            ->whereIn('wi.invoice_item_id', $invoiceItemIds)
            ->groupBy('wi.invoice_item_id')
            ->select('wi.invoice_item_id')->selectRaw('SUM(wi.quantity) AS returned_quantity')
            ->pluck('returned_quantity', 'invoice_item_id')
            ->all();

        $out = [];
        foreach ($invoiceItemIds as $id) {
            $out[$id] = (int) ($new[$id] ?? 0) + (int) ($legacy[$id] ?? 0);
        }

        return $out;
    }

    public function previouslyReturnedAmounts(array $invoiceItemIds, ?int $excludeDocumentId = null): array
    {
        if (! $invoiceItemIds) {
            return [];
        }

        return DB::table('sales_return_document_items as i')
            ->join('sales_return_documents as d', 'd.id', '=', 'i.document_id')
            ->whereIn('d.status', [SalesReturnDocument::STATUS_APPLIED, SalesReturnDocument::STATUS_PENDING_WAREHOUSE])
            ->when($excludeDocumentId, fn ($query) => $query->where('d.id', '<>', $excludeDocumentId))
            ->whereIn('i.invoice_item_id', $invoiceItemIds)
            ->groupBy('i.invoice_item_id')
            ->select('i.invoice_item_id')->selectRaw('SUM(i.refund_amount) AS returned_amount')
            ->pluck('returned_amount', 'invoice_item_id')
            ->map(fn ($value) => (int) $value)
            ->all();
    }

    public function calculateInternalPreview(Invoice $invoice, array $rows, ?int $excludeDocumentId = null): array
    {
        $invoice->loadMissing('items.product', 'items.variant');
        $breakdowns = $this->invoiceItemBreakdowns($invoice);
        $ids = $invoice->items->pluck('id')->all();
        $previousQuantities = $this->previouslyReturnedQuantities($ids, $excludeDocumentId);
        $previousAmounts = $this->previouslyReturnedAmounts($ids, $excludeDocumentId);
        $byId = $invoice->items->keyBy('id');
        $result = [];

        foreach ($rows as $row) {
            $id = (int) ($row['invoice_item_id'] ?? 0);
            $item = $byId->get($id);
            $quantity = (int) ($row['return_quantity'] ?? 0);
            if (! $item || $quantity <= 0) {
                continue;
            }

            $sold = max((int) $item->quantity, 0);
            $returned = (int) ($previousQuantities[$id] ?? 0);
            $returnable = max($sold - $returned, 0);
            $quantity = min($quantity, $returnable);
            $breakdown = $breakdowns[$id];
            $net = (int) $breakdown['net_refund_total'];
            $previousEntitlement = $this->cumulativeRefundAmount($net, $sold, $returned);
            $previousAmount = min(max((int) ($previousAmounts[$id] ?? 0), $previousEntitlement), $net);
            $targetAmount = $this->cumulativeRefundAmount($net, $sold, $returned + $quantity);
            $amount = max(min($targetAmount - $previousAmount, $net - $previousAmount), 0);

            $result[] = [
                'invoice_item' => $item,
                'quantity' => $quantity,
                'previous_quantity' => $returned,
                'returnable_quantity' => $returnable,
                'allocated_discount' => (int) $breakdown['allocated_invoice_discount_total'],
                'refund_amount' => $amount,
                'refund_unit_price' => $quantity > 0 ? intdiv($amount, $quantity) : 0,
                'price_breakdown' => $breakdown,
            ];
        }

        return $result;
    }

    public function calculateSazehPreview(array $rows): array
    {
        return collect($rows)->map(function ($row) {
            $quantity = (int) ($row['return_quantity'] ?? 0);
            $unitPrice = (int) ($row['refund_unit_price'] ?? 0);

            return [
                'quantity' => $quantity,
                'refund_unit_price' => $unitPrice,
                'refund_amount' => $quantity * $unitPrice,
            ];
        })->all();
    }

    /** Split one invoice row across destinations without duplicating its refund entitlement. */
    public function calculatePartitionedPreview(Invoice $invoice, array $rows, ?int $excludeDocumentId = null): array
    {
        $groups = collect($rows)->groupBy('invoice_item_id');
        $totals = $groups->map(fn ($group, $id) => ['invoice_item_id' => (int) $id,
            'return_quantity' => (int) $group->sum('return_quantity')])->values()->all();
        $base = collect($this->calculateInternalPreview($invoice, $totals, $excludeDocumentId))
            ->keyBy(fn ($row) => (int) $row['invoice_item']->id);
        $seen = []; $offsets = []; $result = [];
        foreach ($rows as $index => $input) {
            $id = (int) ($input['invoice_item_id'] ?? 0);
            $quantity = (int) ($input['return_quantity'] ?? 0);
            $row = $base->get($id);
            $key = $id.':'.(int) ($input['destination_warehouse_id'] ?? 0);
            if (! $row || $quantity < 1 || isset($seen[$key])
                || (int) $groups->get($id)->sum('return_quantity') > (int) $row['returnable_quantity']) {
                throw \Illuminate\Validation\ValidationException::withMessages([
                    "items.$index.return_quantity" => 'قلم تکراری یا مجموع تعداد بیشتر از قابل برگشت است.',
                ]);
            }
            $seen[$key] = true;
            $offset = $offsets[$id] ?? 0;
            $amount = $this->cumulativeRefundAmount($row['refund_amount'], $row['quantity'], $offset + $quantity)
                - $this->cumulativeRefundAmount($row['refund_amount'], $row['quantity'], $offset);
            $offsets[$id] = $offset + $quantity;
            $result[] = array_replace($row, ['quantity' => $quantity, 'refund_amount' => $amount,
                'refund_unit_price' => intdiv($amount, $quantity), 'input_index' => $index,
                'return_item_id' => $input['return_item_id'] ?? null]);
        }
        return $result;
    }

    private function invoiceItems(Invoice $invoice): Collection
    {
        if ($invoice->relationLoaded('items')) {
            return $invoice->items->sortBy('id')->values();
        }

        return $invoice->items()->orderBy('id')->get();
    }

    private function separateInvoiceDiscount(Invoice $invoice, Collection $items): int
    {
        $mode = $invoice->discount_allocation_mode;
        $lineDiscount = (int) $items->sum(
            fn ($item) => SalesDocumentTotals::lineDiscount($item)
        );
        $available = max(
            (int) $items->sum(fn ($item) => SalesDocumentTotals::lineSubtotal($item)) - $lineDiscount,
            0
        );

        if ($mode === 'allocated_lines') {
            return 0;
        }

        if ($mode === 'product_lines') {
            return min(max((int) ($invoice->invoice_discount_amount ?? 0), 0), $available);
        }

        $storedInvoiceDiscount = (int) ($invoice->invoice_discount_amount ?? 0);
        $legacyFallback = max((int) ($invoice->discount_amount ?? 0) - $lineDiscount, 0);
        $discount = $storedInvoiceDiscount > 0 ? $storedInvoiceDiscount : $legacyFallback;

        return min(max($discount, 0), $available);
    }
}
