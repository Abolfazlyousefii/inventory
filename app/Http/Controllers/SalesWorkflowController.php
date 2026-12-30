<?php

namespace App\Http\Controllers;

use App\Models\Cheque;
use App\Models\Invoice;
use App\Models\PreinvoiceOrder;
use App\Models\User;
use App\Services\PreinvoiceReservationExpiryService;
use App\Services\PreinvoiceReservationService;
use App\Services\ReceivedChequeRegister;
use App\Services\SalesActivity\QuotaInbox;
use App\Services\SalesPrintDocumentService;
use App\Services\SalesQuotaAccess;
use App\Services\SalesQuotaApprovalService;
use App\Services\SalesWorkflow\CustomerCashCredit;
use App\Services\SalesWorkflow\FinalizeSale;
use App\Services\SalesWorkflow\ManagerReview;
use App\Services\SalesWorkflow\SalesCredit;
use App\Services\SalesWorkflowItems;
use App\Support\DiamondCustomers;
use App\Support\JalaliDate;
use App\Support\OpenAccountAccess;
use App\Support\PageAccessCatalog;
use App\Support\PhoneNormalizer;
use App\Support\ReservationSideEffects;
use App\Support\SalesWorkflow;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

final class SalesWorkflowController extends Controller
{
    public function index(Request $request)
    {
        abort_unless(SalesWorkflow::enabled(), 404);
        abort_unless(SalesWorkflow::canReview($request->user(), 'manager'), 403);
        $request->validate(['q' => 'nullable|string|max:120', 'filter' => 'nullable|in:all,returned,urgent,archive,quota']);
        $q = trim(PhoneNormalizer::normalizeDigits((string) $request->query('q')));
        $filter = $request->query('filter') ?: 'all';
        $canViewQuotaRequests = app(SalesQuotaAccess::class)->canApprove($request->user())
            && PageAccessCatalog::userCanRoute($request->user(), 'commercial.sales-activity.quota-requests.show');
        if ($filter === 'quota') {
            abort_unless($canViewQuotaRequests, 403);
            $filters = $request->validate(QuotaInbox::FILTERS + ['page' => 'nullable|integer|min:1']);
            $quota = app(QuotaInbox::class)->panel($request->user(), $filters);
            $q = '';
        } else {
            app(PreinvoiceReservationExpiryService::class)->releaseOverdueSalesOrders();
        }
        $deadline = now()->addHours(2);
        $base = PreinvoiceOrder::query()
            ->when($q !== '', fn ($query) => $query->where(fn ($s) => $s
                ->where('uuid', 'like', "%$q%")->orWhere('customer_name', 'like', "%$q%")
                ->orWhere('customer_mobile', 'like', "%$q%")));
        $query = (clone $base)->awaitingSalesReview('manager');
        $counts = (clone $query)->selectRaw('COUNT(*) AS total, COUNT(sales_terms) AS returned_count,
            COUNT(CASE WHEN stock_frozen_until <= ? THEN 1 END) AS urgent_count', [$deadline])->first();
        // Only orders from this workflow. Older sales and unrelated drafts stay out of this archive.
        $archive = (clone $base)->whereNotNull('sales_history')->whereNotNull('sales_stage')
            ->where(fn ($orders) => $orders
                ->whereIn('sales_stage', ['finance', 'completed', 'returned'])
                ->orWhere('status', '<>', PreinvoiceOrder::STATUS_PENDING_FINANCE));
        $counts->archive_count = (clone $archive)->count();
        $tabs = [
            'all' => ['در انتظار بررسی', $counts->total],
            'returned' => ['برگشت از مالی', $counts->returned_count],
            'urgent' => ['کمتر از ۲ ساعت', $counts->urgent_count],
            'archive' => ['بایگانی', $counts->archive_count],
        ];
        $data = compact('q', 'filter', 'counts', 'deadline', 'canViewQuotaRequests', 'tabs');
        if ($filter === 'quota') {
            return response()->view($request->ajax() ? 'sales-workflow.quota-panel' : 'sales-workflow.index', $data + $quota)
                ->header('Cache-Control', 'private, no-store');
        }
        if ($canViewQuotaRequests) {
            $data['quotaPendingCount'] = app(SalesQuotaApprovalService::class)->pendingCount($request->user());
        }
        $total = (int) $tabs[$filter][1];
        $page = min(max(1, (int) filter_var($request->query('page'), FILTER_VALIDATE_INT)), max(1, (int) ceil($total / 30)));
        $orders = ($filter === 'archive' ? $archive : $query)->with(['creator', 'seller'])->withSum('items', 'quantity')
            ->when($filter === 'returned', fn ($query) => $query->whereNotNull('sales_terms'))
            ->when($filter === 'urgent', fn ($query) => $query->where('stock_frozen_until', '<=', $deadline))
            ->when($filter === 'archive', fn ($query) => $query->latest('updated_at')->latest('id'),
                fn ($query) => $query->orderBy('stock_frozen_until')->orderBy('id'))
            ->paginate(30, ['*'], 'page', $page, $total)->appends(['filter' => $filter, 'q' => $q]);

        return response()->view('sales-workflow.index', $data + compact('orders'))
            ->header('Cache-Control', 'private, no-store');
    }

    private function checkStage(PreinvoiceOrder $order, User $actor, ?string $action = null): void
    {
        abort_unless(SalesWorkflow::enabled(), 404);
        abort_unless(SalesWorkflow::canReview($actor, $order->sales_stage), 403);
        $manager = $order->sales_stage === 'manager';
        abort_if($action && ! in_array($action, $manager ? ['preview', 'approve', 'return', 'cancel'] : ['finalize', 'return', 'cancel'], true), 403);
        abort_if($order->status !== PreinvoiceOrder::STATUS_PENDING_FINANCE || $order->stock_released_at
            || $order->invoice()->exists(), 409, 'این پیش‌فاکتور دیگر در صف بررسی نیست.');
    }

    private function checkVersion(PreinvoiceOrder $order, mixed $version): void
    {
        if (! is_string($version) || ! hash_equals(SalesWorkflow::version($order), $version)) {
            throw ValidationException::withMessages(['version' => 'این پیش‌فاکتور تغییر کرده است. صفحه را دوباره باز کنید و شرایط را بررسی کنید.']);
        }
    }

    private function expired(PreinvoiceOrder $order, Request $request)
    {
        if ($order->stock_frozen_until?->isFuture()) {
            return null;
        }
        $route = $order->sales_stage === 'manager' ? 'sales-workflow.index' : 'preinvoice.draft.index';
        app(PreinvoiceReservationExpiryService::class)->releaseOverdueSalesOrders($order->id);
        $message = 'مهلت ۲۴ ساعتهٔ این پیش‌فاکتور به پایان رسید. امکان تأیید وجود ندارد.';
        if ($request->expectsJson()) {
            throw ValidationException::withMessages(['reservation' => $message]);
        }

        return redirect()->route($route)->withErrors(['reservation' => $message]);
    }

    public function show(Request $request, PreinvoiceOrder $order, ManagerReview $review, SalesWorkflowItems $stock)
    {
        $this->checkStage($order, $request->user());
        if ($response = $this->expired($order, $request)) {
            return $response;
        }
        $order->load(['creator', 'seller', 'customer', 'items.product', 'items.variant']);
        $base = $review->baseDate($order);
        $limits = $order->sales_stage === 'manager' ? $stock->limits($order) : [];
        $items = $order->items->map(fn ($item) => [
            'id' => $item->id, 'name' => $item->product?->name ?: $item->product_name_snapshot,
            'code' => $item->variant?->variant_code ?: $item->product?->code,
            'variant' => $item->variant?->variant_name ?: $item->variant_name_snapshot,
            'price' => $item->price, 'qty' => $item->quantity,
        ] + ($limits[$item->id] ?? []))->values()->all();
        $subtotal = $order->items->sum(fn ($row) => $row->price * $row->quantity);
        $discount = (int) $order->discount_amount;
        // Only a previously signed finance agreement can still contain an old delivery charge.
        $shipping = $order->sales_stage === 'finance' ? (int) $order->shipping_price : 0;
        $customer = ['code' => $order->customer_id, 'mobile' => $order->customer_mobile, 'name' => $order->customer_name];
        if ($order->customer) {
            $customer['balance'] = $order->customer->balance;
            if ($order->sales_stage === 'manager') {
                $customer['diamond'] = DiamondCustomers::forSalesManager((int) $order->customer_id);
                $customer['exposure'] = $this->chequeExposure((int) $order->customer_id);
            } else {
                $customer['returned'] = Cheque::returned()
                    ->whereHas('payment', fn ($query) => $query->where('customer_id', $order->customer_id))->count();
            }
            $last = Invoice::active()->where('customer_id', $order->customer_id)
                ->orderByRaw('COALESCE(document_date, created_at) DESC')->first(['document_date', 'created_at']);
            $customer['last_order'] = $last ? JalaliDate::date($last->document_date ?? $last->created_at) : null;
        }
        $plan = $order->sales_terms['plan'] ?? null;
        $openAllowed = OpenAccountAccess::allowed($order->customer_id);
        $credit = app(SalesCredit::class);
        $policy = $credit->policy($order->customer_id);
        $projection = $policy ? $credit->projection($policy, $plan ?? [], financePreview: $order->sales_stage === 'finance') : null;
        $creditIssue = $order->sales_stage === 'finance' ? $credit->issue($order, $projection) : null;
        $openUnavailable = ! empty($plan['open_account']) && (! $openAllowed
            || ($order->sales_terms['open_customer_id'] ?? null) !== (int) $order->customer_id);
        $invalidSchedule = ($order->sales_stage === 'finance' || $plan !== null)
            && ($openUnavailable || ! SalesWorkflow::hasMatchingSchedule($plan, (int) $order->total_price));
        if ($invalidSchedule) {
            $plan = null;
        }
        $data = compact('customer', 'items', 'subtotal', 'discount', 'shipping', 'plan', 'invalidSchedule') + [
            'cash_credit' => $order->sales_stage === 'finance' && $plan && $order->customer?->credit > 0
                ? app(CustomerCashCredit::class)->preview($request->user(), $order, $plan['cash']) : null,
            'credit' => $projection, 'credit_issue' => $creditIssue,
            'open_allowed' => $openAllowed, 'open_unavailable' => $openUnavailable,
            'version' => SalesWorkflow::version($order), 'stage' => $order->sales_stage,
            'number' => $order->uuid, 'issuer' => $order->creator?->displayStaffName() ?: $order->seller?->displayStaffName(),
            'now' => now()->timestamp, 'expires_at' => $order->stock_frozen_until->timestamp,
            'day' => JalaliDate::date($base), 'description' => $order->description,
            'firstDue' => JalaliDate::date($base->copy()->addDays(30)),
            'history' => $order->sales_history ?? [], 'net' => $subtotal - $discount + $shipping,
            'auto_cash' => $order->sales_terms['auto_cash'] ?? false,
            'summary' => SalesWorkflow::paymentSummary($plan ?? []),
            'spread_fee' => (bool) ($order->sales_terms['spread_fee'] ?? false),
        ];

        return response()->view('sales-workflow.review', compact('order', 'data'))
            ->header('Cache-Control', 'private, no-store');
    }

    /** Only aggregate exposure for the customer on the authorized order. Never expose bank details. */
    private function chequeExposure(int $customerId): array
    {
        if (! Cheque::tracksCollection() || ! Schema::hasTable('cheque_tracking_start')) {
            return [];
        }

        return app(ReceivedChequeRegister::class)->current(['customer_id' => $customerId])
            ->where('conflict', 0)
            ->whereIn('bank_state', ['bounced', 'in_hand', 'deposited'])
            ->selectRaw("CASE WHEN bank_state = 'bounced' THEN 'bounced' ELSE 'pending' END AS bucket,
                COUNT(*) AS qty, SUM(amount) AS total")
            ->groupBy('bucket')->get()->mapWithKeys(static fn ($row) => [
                $row->bucket => ['count' => (int) $row->qty, 'amount' => (int) $row->total],
            ])->all();
    }

    public function print(Request $request, PreinvoiceOrder $order, SalesPrintDocumentService $service)
    {
        $this->checkStage($order, $request->user());
        if ($response = $this->expired($order, $request)) {
            return $response;
        }
        $printData = $service->preinvoiceData($order, $request->query('mode') === 'warehouse' ? 'warehouse' : 'customer');
        $printData['backUrl'] = route('sales-workflow.show', $order);

        return view('prints.invoice', compact('printData'));
    }

    public function act(Request $request, PreinvoiceOrder $order, string $action, ManagerReview $review, FinalizeSale $finance)
    {
        $actor = $request->user();
        $this->checkStage($order, $actor, $action);
        if ($response = $this->expired($order, $request)) {
            return $response;
        }
        $this->checkVersion($order, $request->input('version'));
        $terms = $request->only(['quantities', 'discount', 'shipping', 'payment', 'spread_fee', 'credit_version']);
        if ($action === 'preview') {
            $quote = $review->quote($order, $terms);
            if ($request->boolean('print_preview')) {
                $mode = $request->input('mode') === 'warehouse' ? 'warehouse' : 'customer';

                return $this->proposedPrint($order, $quote, $mode);
            }

            return response()->json($quote + [
                'profit' => $review->profit($order, $quote),
                'summary' => SalesWorkflow::paymentSummary($quote['plan']),
            ])
                ->header('Cache-Control', 'private, no-store');
        }

        $note = trim($request->validate(['note' => ['required', 'string', 'max:2000']], [
            'note.required' => 'توضیح این تصمیم را وارد کنید.',
        ])['note']);
        $manager = $order->sales_stage === 'manager';
        if ($action === 'cancel') {
            $request->validate(['confirm_cancel' => 'required|accepted'], [
                'confirm_cancel.*' => 'لغو پیش‌فاکتور و آزادسازی رزرو را تأیید کنید.',
            ]);
        }
        $invoice = ReservationSideEffects::transaction(function () use ($order, $request, $actor, $action, $review, $terms, $finance, $note) {
            if ($action === 'approve') {
                // Match seller submission lock order before the manager can change quantities.
                app(\App\Services\InventoryCountFreezeService::class)->fence();
                app(\App\Services\SalesLimitGuard::class)->lockRules();
            }
            $locked = PreinvoiceOrder::query()->lockForUpdate()->findOrFail($order->id);
            $this->checkStage($locked, $actor, $action);
            $locked->setRelation('items', $locked->items()->with(['product', 'variant'])->lockForUpdate()->get());
            $this->checkVersion($locked, $request->input('version'));
            if (! $locked->stock_frozen_until?->isFuture()) {
                throw ValidationException::withMessages(['reservation' => 'مهلت رزرو به پایان رسید.']);
            }
            if ($action === 'cancel') {
                $reservations = app(PreinvoiceReservationService::class);
                $reservations->assertFinanceApprovable($locked, $actor);
                $released = $reservations->releaseOfficialReservationsForOrder($locked, 'customer_cancelled', $note, $actor);
                if ($released['released_quantity'] !== (int) $locked->items->sum('quantity')) {
                    throw ValidationException::withMessages(['reservation' => 'تعداد رزرو با اقلام پیش‌فاکتور یکسان نیست. لغو انجام نشد.']);
                }
                $stage = $locked->sales_stage === 'manager' ? 'مدیر فروش' : 'مالی';
                $locked->forceFill([
                    'sales_stage' => 'cancelled', 'status' => PreinvoiceOrder::STATUS_CANCELLED_BY_FINANCE,
                    'stock_released_at' => now(), 'stock_frozen_until' => null, 'warehouse_reject_reason' => $note,
                ]);
                SalesWorkflow::record($locked, $actor, 'انصراف مشتری در مرحلهٔ '.$stage,
                    $note, 'رزرو '.$released['released_quantity'].' عدد کالا آزاد شد.');
                $locked->save();
                return null;
            }
            if ($action === 'finalize') {
                return $finance->finalize($locked, $actor, $request->only([
                    'cash_received', 'cash_reference', 'cash_receipt', 'inquiry', 'cheques',
                    'customer_credit', 'customer_credit_version',
                    'defer_receipts', 'follow_up_date', 'allow_early_dispatch',
                ]) + ['note' => $note]);
            }
            if ($action === 'approve') {
                $review->approve($locked, $actor, $terms, $note);
            } else {
                $toSeller = $locked->sales_stage === 'manager';
                $locked->sales_stage = $toSeller ? 'returned' : 'manager';
                SalesWorkflow::record($locked, $actor, $toSeller ? 'برگشت به ثبت‌کننده' : 'برگشت به مدیر فروش',
                    $note, 'مهلت رزرو تغییر نکرد.');
                $locked->save();
            }

            return null;
        });

        if ($invoice) {
            $next = PageAccessCatalog::userCan($actor, 'page.sales.invoices')
                ? redirect()->route('invoices.show', $invoice->uuid) : redirect()->route('preinvoice.draft.index');

            return $next->with('success', 'فاکتور '.\App\Support\SalesActivityFormat::fa($invoice->uuid).' صادر شد و در صف جمع‌آوری قرار گرفت.');
        }
        if ($action === 'cancel') {
            return redirect()->route($manager ? 'sales-workflow.index' : 'preinvoice.draft.index')
                ->with('success', 'پیش‌فاکتور لغو و رزرو کالا آزاد شد.');
        }
        $forward = $action === 'approve';
        $message = $forward ? 'پیش‌فاکتور به مالی ارسال شد.' : ($manager
            ? 'پیش‌فاکتور برای اصلاح به '.($order->creator?->displayStaffName() ?: 'ثبت‌کنندهٔ اصلی').' ارجاع شد. مهلت رزرو تغییر نکرد.'
            : 'پیش‌فاکتور به مدیر فروش ارجاع شد. مهلت رزرو تغییر نکرد.');
        if (($forward && SalesWorkflow::canReview($actor, 'finance')) || (! $manager && SalesWorkflow::canReview($actor, 'manager'))) {
            return redirect()->route('sales-workflow.show', $order)->with('success', $message);
        }

        return redirect()->route($manager ? 'sales-workflow.index' : 'preinvoice.draft.index')->with('success', $message);
    }

    /** Render the proposed values without updating the reservation, document or audit trail. */
    private function proposedPrint(PreinvoiceOrder $order, array $quote, string $mode)
    {
        $proposal = clone $order;
        $proposal->setRelation('items', $order->items->map(function ($item) use ($quote) {
            $row = clone $item;
            $row->quantity = $quote['quantities'][$row->id];
            $row->line_total = $row->quantity * $row->price;

            return $row;
        }));
        $proposal->forceFill([
            'sales_terms' => $quote, 'shipping_price' => $quote['shipping'],
            'discount_allocation_mode' => 'product_lines', 'invoice_discount_amount' => $quote['discount'],
            'discount_amount' => $quote['discount'], 'total_price' => $quote['plan']['total'],
        ]);
        $printData = app(SalesPrintDocumentService::class)->preinvoiceData($proposal, $mode, true);
        $printData['backUrl'] = route('sales-workflow.show', $order);

        return response()->view('prints.invoice', compact('printData'))->header('Cache-Control', 'private, no-store');
    }
}
