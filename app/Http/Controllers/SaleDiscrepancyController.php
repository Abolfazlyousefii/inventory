<?php

namespace App\Http\Controllers;

use App\Models\Invoice;
use App\Services\SalesWorkflow\{DispatchReview, SaleDiscrepancy};
use App\Services\WarehouseCollectionService;
use App\Support\CollectionQueue;
use App\Support\{PageAccessCatalog, PhoneNormalizer, SalesWorkflow};
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

final class SaleDiscrepancyController extends Controller
{
    private function invoice(Request $request, string $uuid, bool $finance): Invoice
    {
        abort_unless(SalesWorkflow::enabled(), 404);
        abort_unless($finance ? SalesWorkflow::canReview($request->user(), 'finance')
            : PageAccessCatalog::userCanRoute($request->user(), 'vouchers.sales.queue.discrepancy'), 403);
        $invoice = Invoice::with(['preinvoiceOrder','items.product','items.variant'])->where('uuid', $uuid)->firstOrFail();
        abort_unless(($finance ? $invoice->hasApprovedSalesTerms() : $invoice->canProposeCollectionChange()) && $invoice->status === ($finance
            ? Invoice::STATUS_PENDING_FINANCE_REAPPROVAL : Invoice::STATUS_COLLECTING), 409);
        return $invoice;
    }

    /** Transfer the operator's counts to the review form without posting a stock or financial change. */
    public function prepare(Request $request, string $uuid, WarehouseCollectionService $warehouse, CollectionQueue $filter)
    {
        $invoice = $this->invoice($request, $uuid, false);
        [$version, $quantities] = CollectionQueue::readCounts($request);
        $expected = $invoice->items->pluck('quantity', 'id')->all();
        if (!hash_equals($warehouse->collectionVersion($invoice), $version)
            || array_diff_key($expected, $quantities) || array_diff_key($quantities, $expected)) {
            throw ValidationException::withMessages(['items' => 'اقلام فاکتور تغییر کرده است. ابتدا شمارش را دوباره بررسی کنید.']);
        }
        foreach ($quantities as $id => $actual) {
            if ($actual > $expected[$id]) {
                throw ValidationException::withMessages(['items' => 'تعداد جمع‌آوری‌شده نمی‌تواند از تعداد فاکتور بیشتر باشد.']);
            }
        }
        return redirect()->route('vouchers.sales.queue.discrepancy', ['uuid' => $uuid] + $filter->context())
            ->with('picking_'.$invoice->id, ['version' => SaleDiscrepancy::version($invoice), 'counts' => $quantities]);
    }

    public function create(Request $request, string $uuid, CollectionQueue $filter)
    {
        $invoice = $this->invoice($request, $uuid, false);
        $version = SaleDiscrepancy::version($invoice);
        $draft = $request->session()->pull('picking_'.$invoice->id);
        if ($draft && !hash_equals($version, $draft['version'])) {
            return redirect()->route('vouchers.sales.queue.collect', ['uuid' => $uuid] + $filter->context())
                ->withErrors(['items' => 'فاکتور تغییر کرده است. شمارش را دوباره بررسی کنید.']);
        }
        return response()->view('sales-workflow.discrepancy', [
            'invoice'=>$invoice, 'proposal'=>null,
            'pricing'=>SaleDiscrepancy::canDiscount($request->user()),
            'version'=>$version, 'workspaceCounts'=>$draft['counts'] ?? [], 'context'=>$filter->context(),
        ])->header('Cache-Control', 'private, no-store');
    }

    private function integer(mixed $value): int
    {
        if (is_int($value) && $value >= 0) return $value;
        $value = is_string($value) ? PhoneNormalizer::normalizeDigits(trim($value)) : '';
        if (!preg_match('/^(?:[0-9]{1,15}|[0-9]{1,3}(?:[,٬][0-9]{3}){1,4})$/Du', $value)) {
            throw ValidationException::withMessages(['items'=>'تعداد و تخفیف باید عدد صحیح و نامنفی باشند.']);
        }
        return (int) str_replace([',','٬'], '', $value);
    }

    public function store(Request $request, string $uuid, SaleDiscrepancy $service, CollectionQueue $filter)
    {
        $invoice = $this->invoice($request, $uuid, false);
        $data = $request->validate([
            'version'=>'required|string|size:64', 'reason'=>'required|string|min:3|max:1000',
            'kind'=>'required|in:physical_shortage,quantity_decreased,discount',
            'items_json'=>'nullable|string|max:500000', 'qty'=>'required_without:items_json|array',
        ]);
        $items = isset($data['items_json']) ? json_decode($data['items_json'], true, 4) : $data['qty'];
        if (!is_array($items)) throw ValidationException::withMessages(['items'=>'اقلام کامل دریافت نشد.']);
        $service->report($invoice, $request->user(), $data['kind'], $data['reason'],
            array_map($this->integer(...), $items),
            $request->has('discount') ? $this->integer($request->input('discount')) : null, $data['version']);
        return redirect()->route('vouchers.sales.queue', $filter->context())->with('success', 'مغایرت به مالی ارجاع شد. ارسال تا بررسی مالی متوقف است.');
    }

    public function review(Request $request, string $uuid, DispatchReview $checker)
    {
        $invoice = $this->invoice($request, $uuid, true);
        $proposal = $invoice->preinvoiceOrder->sales_terms['review_request'] ?? null;
        abort_unless(is_array($proposal), 409);
        $version = null;
        $warning = null;
        try {
            $receipts = $checker->reconciledReceipts($invoice, 0, false);
            $version = SaleDiscrepancy::receiptVersion($receipts);
        } catch (ValidationException) {
            $warning = 'دریافت‌ها، بستانکاری یا وضعیت چک‌ها نیاز به بررسی دارد. ابتدا مغایرت را در پروندهٔ مالی رفع کنید.';
        }
        $offset = $invoice->customer_credit_amount;
        $paid = (int) $invoice->appliedPayments()->sum(fn ($row) => $row->invoiceShare()) + $offset;
        $short = max(0, $proposal['total'] - $proposal['open_amount'] - $paid);
        return response()->view('sales-workflow.discrepancy', compact('invoice','proposal','paid','offset','short','version','warning')
            + ['pricing'=>true])->header('Cache-Control', 'private, no-store');
    }

    public function decide(Request $request, string $uuid, SaleDiscrepancy $service)
    {
        $invoice = $this->invoice($request, $uuid, true);
        $data = $request->validate([
            'request_id'=>'required|uuid', 'reason'=>'required|string|min:3|max:1000',
            'decision'=>'required|in:approve,return', 'version'=>'required_if:decision,approve|nullable|string|size:64',
        ]);
        $approved = $data['decision'] === 'approve';
        $updated = $service->decide($invoice, $request->user(), $data['request_id'], $approved, $data['reason'], $data['version'] ?? null);
        $notice = !$approved ? 'درخواست برای بررسی به انبار برگشت.' :
            ($updated->status === Invoice::STATUS_READY_TO_SHIP ? 'تطبیق انجام شد و فاکتور به صف ارسال برگشت.' : 'اصلاح تأیید شد و فاکتور برای کنترل نهایی به جمع‌آوری برگشت.');
        return redirect()->route('preinvoice.draft.index',['tab'=>'reapprovals'])->with('success', $notice);
    }
}
