<?php

namespace App\Http\Controllers;

use App\Models\Customer;
use App\Models\CustomerLedger;
use App\Models\ActivityLog;
use App\Models\Invoice;
use App\Models\InvoicePayment;
use App\Models\PersonnelAccountLink;
use App\Models\SalesReturnDocument;
use App\Models\WarehouseTransfer;
use App\Services\SalesDocumentAccessService;
use App\Services\ReceiptAllocationService;
use App\Services\ChequeFollowUpSummary;
use App\Support\AccountStatementAccess;
use App\Support\DiamondCustomers;
use App\Support\OpenAccountAccess;
use App\Support\PageAccessCatalog;
use App\Exports\PersonAccountDirectoryExport;
use App\Models\User;
use App\Services\AccountStatementPresentationService;
use App\Services\CustomerAdjustmentHistory;
use App\Services\PersonAccountDirectory;
use Illuminate\Validation\Rule;
use Maatwebsite\Excel\Facades\Excel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class AccountStatementController extends Controller
{
    public function index(Request $request, PersonAccountDirectory $directory)
    {
        $sellers = User::activeErpUsers()->orderBy('name')->orderBy('id')->pluck('name', 'id');
        $filters = $request->validate([
            'role' => ['nullable', Rule::in(['customer', 'supplier'])],
            'q' => 'nullable|string|max:200',
            'status' => ['nullable', Rule::in(array_keys(PersonAccountDirectory::STATUSES))],
            'seller_id' => ['nullable', 'integer', Rule::in($sellers->keys()->all()), 'prohibited_if:role,supplier'],
            'sort' => 'nullable|string', 'direction' => 'nullable|string',
        ], [
            'seller_id.in' => 'فروشنده را از بین کاربران فعال سامانه انتخاب کنید.',
            'seller_id.prohibited_if' => 'فیلتر فروشنده فقط برای حساب مشتریان است.',
        ]);
        $range = app(AccountStatementPresentationService::class)->dateRange($request);
        $sellerId = $filters['seller_id'] ?? null;
        $status = $filters['status'] ?? '';
        $q = trim((string) $request->query('q', ''));

        $normalizedSearch = $this->normalizeSearchTerm($q);
        $normalizedNameSearch = strtr($normalizedSearch, ["\u{064A}" => "\u{06CC}", "\u{0643}" => "\u{06A9}"]);
        $numericSearch = preg_replace('/\D+/', '', $normalizedSearch);
        $sort = in_array($request->query('sort'), ['name', 'mobile', 'debt', 'credit', 'status'], true)
            ? $request->query('sort') : null;
        $direction = in_array($request->query('direction'), ['asc', 'desc'], true)
            ? $request->query('direction') : 'desc';

        $query = Customer::query()
            ->when($q !== '', function ($query) use ($q, $normalizedSearch, $normalizedNameSearch, $numericSearch) {
                $like = "%{$q}%";
                $normalizedLike = "%{$normalizedSearch}%";
                $nameLike = "%{$normalizedNameSearch}%";

                $query->where(function ($nested) use ($like, $normalizedLike, $nameLike, $numericSearch) {
                    $nested->where('first_name', 'like', $like)
                        ->orWhere('last_name', 'like', $like)
                        ->orWhere('name', 'like', $like)
                        ->orWhereRaw($this->fullNameExpression() . ' LIKE ?', [$like])
                        ->orWhere('mobile', 'like', $like)
                        ->orWhere('crm_customer_id', 'like', $like)
                        ->orWhereHas('cityRelation', function ($cityQuery) use ($like) {
                            $cityQuery->where('name', 'like', $like);
                        });

                    if ($normalizedLike !== $like) {
                        $nested->orWhere('first_name', 'like', $normalizedLike)
                            ->orWhere('last_name', 'like', $normalizedLike)
                            ->orWhere('name', 'like', $normalizedLike)
                            ->orWhereRaw($this->fullNameExpression() . ' LIKE ?', [$normalizedLike])
                            ->orWhere('crm_customer_id', 'like', $normalizedLike);
                    }

                    $nested->orWhereRaw($this->normalizedNameExpression('first_name') . ' LIKE ?', [$nameLike])
                        ->orWhereRaw($this->normalizedNameExpression('last_name') . ' LIKE ?', [$nameLike])
                        ->orWhereRaw($this->normalizedNameExpression('name') . ' LIKE ?', [$nameLike])
                        ->orWhereRaw($this->normalizedNameExpression($this->fullNameExpression()) . ' LIKE ?', [$nameLike]);

                    if ($numericSearch !== '') {
                        $nested->orWhereRaw($this->normalizedColumnExpression('mobile') . ' LIKE ?', ["%{$numericSearch}%"])
                            ->orWhereRaw($this->castToTextExpression('id') . ' LIKE ?', ["%{$numericSearch}%"]);
                    }
                });
            });

        $role = $sellerId ? 'customer' : ($filters['role'] ?? '');
        $applied = array_filter(compact('q', 'role', 'status') + [
            'seller_id' => $sellerId, 'from' => $request->query('from'), 'to' => $request->query('to'),
        ], fn ($value) => $value !== null && $value !== '');
        $accounts = $directory->query($query, $applied, $range, $sort, $direction);
        if ($request->query('export') === 'xlsx') {
            $caption = implode('   |   ', array_filter([
                ['customer' => 'مشتریان', 'supplier' => 'تأمین‌کنندگان'][$role] ?? 'همه اشخاص',
                PersonAccountDirectory::STATUSES[$status] ?? null,
                $sellerId ? 'فروشنده‌ '.$sellers[$sellerId] : null,
                $q !== '' ? 'جستجوی «'.$q.'»' : null,
                ($applied['from'] ?? 'ابتدای دوره').' تا '.($applied['to'] ?? 'آخرین سند'),
            ]));
            $export = DB::transaction(function () use ($accounts, $directory, $range, $caption) {
                $rows = $accounts->get();
                return new PersonAccountDirectoryExport($rows, $directory->documents($rows, $range), $caption);
            });
            return Excel::download($export, 'accounts-'.now()->format('Ymd-His').'.xlsx',
                \Maatwebsite\Excel\Excel::XLSX, ['Cache-Control' => 'private, no-store']);
        }
        $batchSize = 20;
        if ($request->header('X-Account-Rows') === '1') {
            $customers = $accounts->simplePaginate($batchSize)->withQueryString();
            $dates = array_intersect_key($applied, array_flip(['from', 'to']));

            return response()->json([
                'html' => view('account-statements.partials.directory-rows', compact('customers', 'dates'))->render(),
                'next' => $customers->nextPageUrl(),
            ])->header('Cache-Control', 'private, no-store');
        }

        $customers = $accounts->paginate($batchSize)->withQueryString();
        return view('account-statements.index', compact('customers', 'q', 'sort', 'direction', 'role', 'applied', 'sellers', 'sellerId', 'status'));
    }


    private function normalizeSearchTerm(string $value): string
    {
        return strtr($value, [
            '۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4',
            '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9',
            '٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4',
            '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9',
        ]);
    }

    private function fullNameExpression(): string
    {
        if (DB::connection()->getDriverName() === 'sqlite') {
            return "TRIM(COALESCE(first_name, '') || ' ' || COALESCE(last_name, ''))";
        }

        return "TRIM(CONCAT(COALESCE(first_name, ''), ' ', COALESCE(last_name, '')))";
    }

    private function normalizedNameExpression(string $expression): string
    {
        return "REPLACE(REPLACE({$expression}, 'ي', 'ی'), 'ك', 'ک')";
    }


    private function castToTextExpression(string $column): string
    {
        if (DB::connection()->getDriverName() === 'sqlite') {
            return "CAST({$column} AS TEXT)";
        }

        return "CAST({$column} AS CHAR)";
    }

    private function normalizedColumnExpression(string $column): string
    {
        return "REPLACE(REPLACE(REPLACE(REPLACE(REPLACE({$column}, ' ', ''), '-', ''), '(', ''), ')', ''), '+', '')";
    }

    public function show(Customer $customer, Request $request)
    {
        $presentation = app(\App\Services\AccountStatementPresentationService::class);
        try {
            $dateRange = $presentation->dateRange($request);
        } catch (ValidationException $exception) {
            if ($request->expectsJson()) throw $exception;

            // Recover only the last applied range on this statement, never the invalid query.
            $previous = parse_url(url()->previous());
            $applied = [];
            if (($previous['path'] ?? null) === $request->getPathInfo()) {
                parse_str($previous['query'] ?? '', $query);
                $candidate = array_intersect_key($query, array_flip(['from', 'to']));
                try {
                    $presentation->dateRange(Request::create('/', 'GET', $candidate));
                    $applied = $candidate;
                } catch (ValidationException $ignored) {
                    // A direct invalid link has no previously applied range.
                }
            }
            return redirect()->route('account-statements.show', ['customer' => $customer] + $applied)
                ->withErrors($exception->errors())->withInput($request->only('from', 'to'));
        }
        $appliedRange = array_filter([
            'from' => $dateRange['from'] ? \App\Support\JalaliDate::date($dateRange['from']) : null,
            'to' => $dateRange['to'] ? \App\Support\JalaliDate::date($dateRange['to']) : null,
        ]);
        $rangeLabel = match (true) {
            isset($appliedRange['from'], $appliedRange['to']) => $appliedRange['from'].' تا '.$appliedRange['to'],
            isset($appliedRange['from']) => 'از '.$appliedRange['from'],
            isset($appliedRange['to']) => 'تا '.$appliedRange['to'],
            default => 'تمام دوره',
        };
        $printStatement = $request->boolean('print');
        $exportCsv = $request->query('export') === 'csv';
        $exportXlsx = $request->query('export') === 'xlsx';
        $fullRange = $printStatement || $exportCsv || $exportXlsx;
        if (!$fullRange && $request->expectsJson() && $request->header('X-Statement-Section') === 'adjustments') {
            $adjustments = app(CustomerAdjustmentHistory::class)->forCustomer($customer);
            return response()->json([
                'count' => $adjustments->total(),
                'html' => view('account-statements.partials.balance-adjustment', [
                    'customer' => $customer,
                    'adjustments' => $adjustments,
                    'canAdjustBalance' => \App\Support\PermissionCatalog::userHasPermission(auth()->user(), 'account_statements.adjust'),
                    'historyOnly' => true,
                ])->render(),
            ])->header('Cache-Control', 'private, no-store');
        }
        $rangeTotals = $presentation->rangeTotals($customer, $dateRange);
        $statementQuery = $presentation->inRange($presentation->entries($customer), $dateRange);
        $ledgers = $statementQuery
            ->orderByDesc('statement_date')
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->paginate($fullRange ? max(1, (clone $statementQuery)->count()) : 25, ['*'], 'page', $fullRange ? 1 : null)
            ->withQueryString();
        $effectiveLedgerIds = CustomerLedger::query()
            ->effectiveForBalance()
            ->whereIn('id', $ledgers->getCollection()->pluck('id'))
            ->pluck('id')
            ->mapWithKeys(fn ($id) => [$id => true]);

        $personnelDocuments = \App\Models\PersonnelAccountDocument::with('creator:id,name')->where('customer_id', $customer->id)
            ->whereIn('id', $ledgers->getCollection()->where('reference_type', \App\Models\PersonnelAccountDocument::class)->pluck('reference_id'))->get()->keyBy('id');
        $financialDocuments = \App\Models\FinancialAccountDocument::with('creator:id,name')->where('customer_id',$customer->id)
            ->whereIn('id',$ledgers->getCollection()->where('reference_type',\App\Models\FinancialAccountDocument::class)->pluck('reference_id'))->get()->keyBy('id');
        $invoiceIds = $ledgers->getCollection()->where('reference_type', Invoice::class)->pluck('reference_id')->filter()->unique()->values();
        $paymentIds = $ledgers->getCollection()->where('reference_type', InvoicePayment::class)->pluck('reference_id')->filter()->unique()->values();
        $adjustmentDocuments = ActivityLog::query()->where('action', 'customer_balance_adjusted')
            ->where('subject_type', Customer::class)->where('subject_id', $customer->id)
            ->whereIn('id', $ledgers->getCollection()->where('reference_type', ActivityLog::class)->pluck('reference_id'))
            ->get()->keyBy('id');
        $transferIds = $ledgers->getCollection()->where('reference_type', WarehouseTransfer::class)->pluck('reference_id')->filter()->unique()->values();
        $salesReturnIds = $ledgers->getCollection()->where('reference_type', SalesReturnDocument::class)->pluck('reference_id')->filter()->unique()->values();

        $canSplitPayment = InvoicePayment::supportsAllocations();
        $payments = InvoicePayment::query()
            ->when($canSplitPayment, fn ($q) => $q->with('allocatedInvoices:id,uuid'))
            ->with(['currentInstruments', 'creator:id,name', 'invoice:id,uuid,total,customer_name'])
            ->whereIn('id', $paymentIds)
            ->get([
                'id',
                'invoice_id',
                'customer_id',
                'created_by',
                'method',
                'amount',
                'paid_at',
                'bank_name',
                'payment_identifier',
                'note',
            ])
            ->keyBy('id');

        $transfers = WarehouseTransfer::query()
            ->whereIn('id', $transferIds)
            ->get(['id', 'reference', 'voucher_type'])
            ->keyBy('id');

        $salesReturnDocuments = SalesReturnDocument::query()
            ->whereIn('id', $salesReturnIds)
            ->get(['id', 'document_number', 'source_type', 'total_refund_amount'])
            ->keyBy('id');

        $relatedInvoiceIds = $invoiceIds
            ->merge($payments->pluck('invoice_id')->filter()->unique()->values())
            ->unique()
            ->values();

        $invoices = Invoice::query()
            ->with('customer:id,name,first_name,last_name')
            ->whereIn('id', $relatedInvoiceIds)
            ->get([
                'id',
                'uuid',
                'customer_id',
                'customer_name',
                'subtotal',
                'shipping_price',
                'discount_amount',
                'product_discount_amount',
                'invoice_discount_amount',
                'total',
                'external_order_id',
                'status',
            ])
            ->keyBy('id');

        $totalDebit = (int) CustomerLedger::query()
            ->effectiveForBalance()
            ->where('customer_id', $customer->id)
            ->where('type', 'debit')
            ->sum('amount');

        $totalCredit = (int) CustomerLedger::query()
            ->effectiveForBalance()
            ->where('customer_id', $customer->id)
            ->where('type', 'credit')
            ->sum('amount');

        $netBalance = (int) $customer->opening_balance + $totalDebit - $totalCredit;
        $ledgerBalances = $presentation->pageBalances($customer, $ledgers->getCollection(), $effectiveLedgerIds, $netBalance);
        if ($exportXlsx) {
            return \Maatwebsite\Excel\Facades\Excel::download(
                new \App\Exports\AccountStatementExport($customer, $rangeLabel, $rangeTotals,
                    $ledgers->getCollection(), $effectiveLedgerIds, $ledgerBalances,
                    compact('invoices', 'payments', 'adjustmentDocuments', 'transfers', 'salesReturnDocuments', 'personnelDocuments', 'financialDocuments')),
                'account-statement-'.$customer->id.'.xlsx',
                \Maatwebsite\Excel\Excel::XLSX,
                ['Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet']
            );
        }
        if ($exportCsv) {
            return response()->streamDownload(function () use ($customer, $ledgers, $ledgerBalances, $rangeTotals, $request, $effectiveLedgerIds) {
                $out = fopen('php://output', 'w');
                fwrite($out, "\xEF\xBB\xBF");
                $safe = static fn ($value) => preg_match('/^[=+@\-\t\r]/u', (string) $value) ? "'".$value : $value;
                fputcsv($out, array_map($safe, ['گردش حساب', $customer->display_name, $request->query('from', ''), $request->query('to', '')]));
                fputcsv($out, ['مانده ابتدای بازه', $rangeTotals['opening']]);
                fputcsv($out, ['تاریخ سند', 'شناسه گردش', 'شرح', 'بدهکار', 'بستانکار', 'مانده پس از سند', 'اثر در مانده']);
                foreach ($ledgers as $row) {
                    fputcsv($out, [
                        \App\Support\JalaliDate::date($row->statement_date),
                        $row->id,
                        $safe($row->note ?? ''),
                        $row->type === 'debit' ? $row->amount : 0,
                        $row->type === 'credit' ? $row->amount : 0,
                        $ledgerBalances[$row->id] ?? '',
                        $effectiveLedgerIds->has($row->id) ? 'مؤثر' : 'غیرمؤثر',
                    ]);
                }
                fputcsv($out, ['جمع بدهکار', $rangeTotals['debit'], 'جمع بستانکار', $rangeTotals['credit']]);
                fputcsv($out, ['مانده پایان بازه', $rangeTotals['closing']]);
                fclose($out);
            }, 'customer-'.$customer->id.'-statement.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
        }
        $adjustments = $printStatement ? null : app(CustomerAdjustmentHistory::class)
            ->forCustomer($customer, deferLarge: !$request->has('adjustments_page'));
        $balanceStatus = $netBalance > 0 ? 'debtor' : ($netBalance < 0 ? 'creditor' : 'settled');
        $balanceStatusLabel = match ($balanceStatus) {
            'debtor' => 'بدهکار',
            'creditor' => 'بستانکار',
            default => 'تسویه',
        };
        $balanceAmount = abs($netBalance);

        /*
         * Invoice settlement view:
         * Keep ledger accounting untouched, but expose the financial story of each
         * invoice (gross amount, discounts, warehouse revisions, payments, remaining
         * debt / overpayment) in a human-readable way.
         */
        $customerInvoices = Invoice::query()
            ->where('customer_id', $customer->id)
            ->orderByDesc('id')
            ->select([
                'id',
                'customer_id',
                'uuid',
                'external_order_id',
                'document_date',
                'created_at',
                'subtotal',
                'shipping_price',
                'discount_amount',
                'product_discount_amount',
                'invoice_discount_amount',
                'discount_breakdown',
                'total',
                'status',
                'items_updated_at',
                'cancelled_at',
            ])->withAppliedReturns()->withCustomerCredit()->get();

        $customerInvoiceIds = $customerInvoices->pluck('id');

        $allInvoicePayments = InvoicePayment::query()
            ->with(['cheque', 'creator:id,name'])
            ->joinSub(InvoicePayment::appliedRows(), 'applied', 'applied.id', '=', 'invoice_payments.id')
            ->whereIntegerInRaw('applied.invoice_id', $customerInvoiceIds)
            ->orderBy('invoice_payments.paid_at')->orderBy('invoice_payments.id')
            ->get(['invoice_payments.id', 'applied.invoice_id', 'applied.amount', 'invoice_payments.customer_id',
                'invoice_payments.created_by', 'invoice_payments.method', 'invoice_payments.paid_at',
                'invoice_payments.bank_name', 'invoice_payments.payment_identifier', 'invoice_payments.note',
                'invoice_payments.created_at'])
            ->groupBy('invoice_id');

        $revisionsByInvoice = collect();

        if (
            $customerInvoiceIds->isNotEmpty()
            && DB::getSchemaBuilder()->hasTable('invoice_collection_revisions')
        ) {
            $revisionsByInvoice = DB::table('invoice_collection_revisions')
                ->whereIn('invoice_id', $customerInvoiceIds)
                ->orderBy('invoice_id')
                ->orderBy('revision_number')
                ->get([
                    'id',
                    'invoice_id',
                    'revision_number',
                    'old_total',
                    'new_total',
                    'reason_type',
                    'reason_note',
                    'changed_by',
                    'created_at',
                ])
                ->groupBy('invoice_id');
        }

        $allocationRows = CustomerLedger::query()->where('customer_id', $customer->id)->where('type', 'debit')
            ->whereIn('reference_type', [CustomerLedger::SITE_ACCOUNT_ALLOCATION, CustomerLedger::SITE_SHIPPING_INVOICED])->whereIn('reference_id', $customerInvoices->pluck('external_order_id')->filter())
            ->get()->groupBy('reference_id');
        $approvedRows = CustomerLedger::query()->where('customer_id', $customer->id)->where('type', 'debit')
            ->where('reference_type', Invoice::class)->whereIn('reference_id', $customerInvoices->pluck('id'))
            ->get()->groupBy('reference_id');
        foreach ($customerInvoices as $invoice) {
            $invoice->setRelation('siteAccountAllocationRows', $allocationRows->get($invoice->external_order_id, new \Illuminate\Database\Eloquent\Collection()));
            $invoice->setRelation('approvedDebitRows', $approvedRows->get($invoice->id, new \Illuminate\Database\Eloquent\Collection()));
        }

        $invoiceSummaries = $customerInvoices
            ->take(30)
            ->map(function (Invoice $invoice) use ($allInvoicePayments, $revisionsByInvoice) {
                $invoicePayments = $allInvoicePayments->get($invoice->id, collect());
                $revisions = $revisionsByInvoice->get($invoice->id, collect());

                $paidTotal = (int) $invoicePayments->sum('amount');
                $finalTotal = (int) $invoice->total;
                $allocation = $invoice->account_allocation;
                $approved = $invoice->approved_ledger_amount;
                $receivable = $invoice->net_receivable ?? $finalTotal;
                $remaining = max($receivable - $paidTotal - $allocation, 0);
                $overpayment = max($paidTotal + $allocation - $receivable, 0);

                $subtotal = (int) $invoice->subtotal;
                $shipping = (int) $invoice->shipping_price;
                $productDiscount = (int) $invoice->product_discount_amount;
                $invoiceDiscount = (int) $invoice->invoice_discount_amount;
                $totalDiscount = (int) $invoice->discount_amount;

                // Legacy rows may only have discount_amount populated.
                if ($productDiscount === 0 && $invoiceDiscount === 0 && $totalDiscount > 0) {
                    $invoiceDiscount = $totalDiscount;
                }

                return [
                    'invoice' => $invoice,
                    'subtotal' => $subtotal,
                    'shipping' => $shipping,
                    'gross_before_discount' => $subtotal + $shipping,
                    'product_discount' => $productDiscount,
                    'invoice_discount' => $invoiceDiscount,
                    'total_discount' => $totalDiscount,
                    'final_total' => $finalTotal,
                    'paid_total' => $paidTotal,
                    'account_allocation' => $allocation,
                    'approved_total' => $approved,
                    'applied_return' => $invoice->applied_return_amount,
                    'remaining' => $remaining,
                    'overpayment' => $overpayment,
                    'payments' => $invoicePayments,
                    'revisions' => $revisions,
                    'has_adjustment' => $revisions->isNotEmpty(),
                    'first_total_before_adjustment' => $revisions->isNotEmpty()
                        ? (int) $revisions->first()->old_total
                        : null,
                    'last_total_after_adjustment' => $revisions->isNotEmpty()
                        ? (int) $revisions->last()->new_total
                        : null,
                ];
            });

        $allocator = app(ReceiptAllocationService::class);
        $reviewTargets = $canSplitPayment && !$printStatement
            ? $allocator->reviewTargets($request->user(), $customerInvoices, $allInvoicePayments) : [];
        $paymentInvoiceOptions = $customerInvoices
            ->reject(fn (Invoice $invoice) => $invoice->isCancelled() || $invoice->cancelled_at)
            ->map(fn (Invoice $invoice) => $allocator->option($invoice,
                (int) $allInvoicePayments->get($invoice->id, collect())->sum('amount') + $invoice->account_allocation));
        $chequeActivity = $printStatement ? null : app(ChequeFollowUpSummary::class)->forCustomer($request->user(), $customer);
        $chequeSummary = $chequeActivity['groups'] ?? null;
        $openReceipts = $canSplitPayment && !$printStatement
            ? InvoicePayment::where('customer_id', $customer->id)->whereNull('invoice_id')
                ->where(function ($query) use ($chequeActivity) {
                    $query->where('method', '<>', 'cheque')->orWhereNull('method');
                    if (!empty($chequeActivity['pending_cheque_ids'])) {
                        $query->orWhereHas('cheque', fn ($q) => $q->whereIn('cheques.id', $chequeActivity['pending_cheque_ids']));
                    }
                })
                ->with('allocatedInvoices:id,uuid')->latest('id')->get()->filter(fn ($row) => $row->unappliedAmount() > 0)
            : collect();

        $canAdjustBalance = \App\Support\PermissionCatalog::userHasPermission(auth()->user(), 'account_statements.adjust');
        $canManagePersonnelLinks = ! $printStatement
            && AccountStatementAccess::canManagePersonnelLinks($request->user());
        $openAccountHistory = ! $printStatement && OpenAccountAccess::canManage($request->user())
            && ! DiamondCustomers::ready()
            ? OpenAccountAccess::history($customer) : null;
        $personnelLink = null;
        $availableEmployees = collect();
        if ($canManagePersonnelLinks) {
            $personnelLink = PersonnelAccountLink::with('user:id,name,personnel_code')
                ->where('customer_id', $customer->id)->first();
            // An inactive account cannot receive a new link, but finance can release an existing one.
            if (! $personnelLink && ! $customer->is_active) {
                $canManagePersonnelLinks = false;
            } elseif (! $personnelLink) {
                $availableEmployees = User::activeErpUsers()->where('show_in_organization_chart', true)
                    ->whereNotIn('id', PersonnelAccountLink::select('user_id'))
                    ->orderBy('name')->orderBy('id')->get(['id', 'name', 'personnel_code']);
            }
        }

        $statementTotals = [
            'opening_balance' => (int) $customer->opening_balance,
            'total_debit' => $totalDebit,
            'total_credit' => $totalCredit,
            'invoice_final_total' => (int) $customerInvoices->sum('total'),
            'invoice_discount_total' => (int) $customerInvoices->sum('discount_amount'),
            'invoice_payment_total' => (int) $allInvoicePayments->flatten(1)->sum('amount'),
        ];

        return view($printStatement ? 'account-statements.print' : 'account-statements.show', compact(
            'customer',
            'ledgers',
            'effectiveLedgerIds',
            'ledgerBalances',
            'invoices',
            'payments',
            'adjustmentDocuments',
            'personnelDocuments',
            'financialDocuments',
            'transfers',
            'salesReturnDocuments',
            'netBalance',
            'balanceStatus',
            'balanceStatusLabel',
            'balanceAmount',
            'totalDebit',
            'totalCredit',
            'adjustments',
            'canAdjustBalance',
            'canManagePersonnelLinks',
            'openAccountHistory',
            'personnelLink',
            'availableEmployees',
            'customerInvoices',
            'paymentInvoiceOptions', 'reviewTargets', 'canSplitPayment', 'openReceipts', 'chequeSummary',
            'invoiceSummaries',
            'statementTotals',
            'dateRange',
            'appliedRange',
            'rangeLabel',
            'rangeTotals',
            'printStatement'
        ));
    }

    public function storeAdjustment(Customer $customer, Request $request)
    {
        abort_unless(\App\Support\PermissionCatalog::userHasPermission(auth()->user(), 'account_statements.adjust'), 403);
        $data = $request->validate([
            'balance_type' => ['required', 'in:debit,credit,settled'],
            'target_amount' => ['required', 'string', 'max:32'],
            'expected_balance' => ['required', 'integer'],
            'reason' => ['required', 'string', 'min:10', 'max:1000'],
        ]);

        $amount = strtr(trim($data['target_amount']), [
            '۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4',
            '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9',
            '٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4',
            '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9',
        ]);
        $amount = preg_replace('/[\s,٬،]+/u', '', $amount);
        if (! preg_match('/^\d{1,16}$/', $amount) || (int) $amount > 1_000_000_000_000_000) {
            throw ValidationException::withMessages(['target_amount' => 'مبلغ مانده باید یک عدد معتبر به ریال باشد.']);
        }
        $amount = (int) $amount;
        if (($data['balance_type'] === 'settled' && $amount !== 0) || ($data['balance_type'] !== 'settled' && $amount === 0)) {
            throw ValidationException::withMessages(['target_amount' => 'برای وضعیت تسویه مبلغ صفر و برای بدهکار یا بستانکار مبلغ بیشتر از صفر وارد کنید.']);
        }
        $targetBalance = match ($data['balance_type']) {
            'debit' => $amount,
            'credit' => -$amount,
            default => 0,
        };

        DB::transaction(function () use ($customer, $data, $targetBalance) {
            $lockedCustomer = Customer::query()->whereKey($customer->id)->lockForUpdate()->firstOrFail();
            $before = $this->balanceForCustomer($lockedCustomer);
            if ($before !== (int) $data['expected_balance']) {
                throw ValidationException::withMessages(['target_amount' => 'مانده حساب از زمان باز شدن صفحه تغییر کرده است؛ صفحه را تازه‌سازی و دوباره بررسی کنید.']);
            }
            $difference = $targetBalance - $before;
            if ($difference === 0) {
                throw ValidationException::withMessages(['target_amount' => 'مانده جدید با مانده فعلی یکسان است.']);
            }

            $log = ActivityLog::query()->create([
                'user_id' => auth()->id(),
                'action' => 'customer_balance_adjusted',
                'subject_type' => Customer::class,
                'subject_id' => $lockedCustomer->id,
                'description' => 'مانده حساب مشتری با سند اصلاحی تنظیم شد.',
                'properties' => [
                    'balance_before' => $before,
                    'balance_after' => $targetBalance,
                    'difference' => $difference,
                    'reason' => trim($data['reason']),
                ],
                'occurred_at' => now(),
            ]);
            $ledger = CustomerLedger::query()->create([
                'customer_id' => $lockedCustomer->id,
                'type' => $difference > 0 ? 'debit' : 'credit',
                'amount' => abs($difference),
                'reference_type' => ActivityLog::class,
                'reference_id' => $log->id,
                'note' => 'سند اصلاح مانده حساب #' . $log->id,
            ]);
            $log->update(['properties' => array_merge($log->properties, ['ledger_id' => $ledger->id])]);
        }, 3);

        return redirect()->route('account-statements.show', $customer)->with('success', 'مانده حساب با سند اصلاحی ثبت شد.');
    }

    private function balanceForCustomer(Customer $customer): int
    {
        $debit = CustomerLedger::query()->effectiveForBalance()->where('customer_id', $customer->id)->where('type', 'debit')->sum('amount');
        $credit = CustomerLedger::query()->effectiveForBalance()->where('customer_id', $customer->id)->where('type', 'credit')->sum('amount');

        return (int) $customer->opening_balance + (int) $debit - (int) $credit;
    }

    public function showInvoice(string $uuid)
    {
        $invoice = Invoice::query()
            ->with(['items.product', 'items.variant'])
            ->where('uuid', $uuid)
            ->firstOrFail();

        $user = auth()->user();
        $canPrintInvoice = $user
            && PageAccessCatalog::userCanRoute($user, 'invoices.print')
            && app(SalesDocumentAccessService::class)->canViewInvoiceReadonly($invoice, $user);

        return view('account-statements.documents.invoice-view', compact('invoice', 'canPrintInvoice'));
    }

    public function showReturnFromSale(WarehouseTransfer $voucher)
    {
        abort_unless($voucher->voucher_type === WarehouseTransfer::TYPE_CUSTOMER_RETURN, 404);

        $voucher->load([
            'items.product',
            'items.variant.modelList',
            'items.variant.color',
            'fromWarehouse',
            'toWarehouse',
            'relatedInvoice',
            'customer',
            'user',
        ]);

        return view('account-statements.documents.return-from-sale-view', compact('voucher'));
    }

    public function showPayment(InvoicePayment $payment)
    {
        $payment->load([
            'currentInstruments.depositEntry',
            'invoice:id,uuid,customer_name,customer_mobile,total',
        ]);

        if (!$payment->invoice_id) $payment->load('allocatedInvoices:id,uuid');
        $payment->setRelation('cheque', $payment->currentInstruments->first());
        $pieces = \App\Services\ChequeReceiptParts::active([$payment->id])->get($payment->id, collect());
        return view('account-statements.documents.payment-view', compact('payment', 'pieces'));
    }
}
