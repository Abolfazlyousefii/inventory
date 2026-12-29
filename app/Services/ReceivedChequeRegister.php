<?php

namespace App\Services;

use App\Models\Cheque;
use App\Models\Invoice;
use App\Models\InvoicePayment;
use App\Models\User;
use App\Support\JalaliDate;
use App\Support\PhoneNormalizer;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

final class ReceivedChequeRegister
{
    public const STATES = [
        'in_hand' => 'نزد شرکت', 'deposited' => 'در جریان وصول', 'cleared' => 'وصول‌شده',
        'bounced' => 'برگشتی', 'unknown' => 'نیازمند بررسی', 'cash_settled' => 'تسویه نقدی',
    ];
    public const DUE = [
        'today' => 'امروز', 'tomorrow' => 'فردا', 'week' => '۷ روز آینده',
        'past' => 'سررسید گذشته', 'missing' => 'بدون سررسید',
    ];

    public function filters(Request $request): array
    {
        $fields = $request->validate([
            'archive' => 'nullable|in:1',
            'state' => ['nullable', Rule::in(array_keys(self::STATES))],
            'due' => ['nullable', Rule::in([...array_keys(self::DUE), 'upcoming'])],
            'customer_id' => 'nullable|integer|min:1',
            'q' => 'nullable|string|max:120', 'seller_id' => 'nullable|integer|min:1',
            'bank' => 'nullable|string|max:255', 'status' => 'nullable|string|max:30',
            'customer_name' => 'nullable|string|max:120', 'cheque_number' => 'nullable|string|max:100',
            'due_from' => 'nullable|string|max:10', 'due_to' => 'nullable|string|max:10',
            'received_from' => 'nullable|string|max:10', 'received_to' => 'nullable|string|max:10',
            'link' => ['nullable', Rule::in(['unallocated', 'cancelled', 'shared', 'conflict'])],
            'sort' => ['nullable', Rule::in(['received', 'due', 'amount'])],
        ]);
        $fields = array_filter($fields, static fn ($value) => filled($value));
        foreach (['due', 'received'] as $name) {
            foreach (['from', 'to'] as $side) {
                $key = $name.'_'.$side;
                if (!isset($fields[$key])) continue;
                $date = PhoneNormalizer::normalizeDigits($fields[$key]);
                if (preg_match('/^20\d\d-\d\d-\d\d$/D', $date) && checkdate((int)substr($date, 5, 2), (int)substr($date, 8), (int)substr($date, 0, 4))) {
                    $fields[$key] = $date;
                } else {
                    $fields[$key] = preg_match('/^1[34]\d{2}[\/-]/D', $date) ? JalaliDate::toGregorianDate($date) : null;
                    if (!$fields[$key]) throw ValidationException::withMessages([$key => 'تاریخ معتبر شمسی وارد کنید.']);
                }
            }
            if (isset($fields[$name.'_from'], $fields[$name.'_to']) && $fields[$name.'_from'] > $fields[$name.'_to']) {
                throw ValidationException::withMessages([$name.'_to' => 'تاریخ پایان نباید پیش از شروع بازه باشد.']);
            }
        }
        return $fields;
    }

    /** Match the same invoice intervals as the detail panel, before counting or paginating. */
    private function invoiceMatches(Builder $shares): Builder
    {
        $matches = DB::query()->fromSub(clone $shares, 'ps')->whereColumn('ps.id', 'p.id')->select('ps.id');
        if (ChequeReceiptParts::supported() && InvoicePayment::supportsAllocations()) {
            $start = 'coalesce((select sum(prev.amount) from invoice_payment_allocations as prev
                where prev.invoice_payment_id = ps.id and prev.invoice_id < ps.invoice_id), 0)';
            $matches->whereRaw("(piece.cheque_id is null or
                ($start < piece.offset_rial + c.amount and $start + ps.amount > piece.offset_rial))");
        }
        return $matches;
    }

    /** Keep one physical cheque per result even when a receipt covers several invoices. */
    private function base(array $filters): Builder
    {
        $shares = InvoicePayment::appliedRows();
        $links = DB::query()->fromSub($shares, 's')->leftJoin('invoices as i', 'i.id', '=', 's.invoice_id')
            ->selectRaw('s.id, count(*) as parts, sum(s.amount) as applied,
                max(case when i.status = ? or i.cancelled_at is not null then 1 else 0 end) as cancelled,
                max(case when i.id is null or i.customer_id is null or i.customer_id <> s.customer_id or s.amount < 1 then 1 else 0 end) as invalid',
                [Invoice::STATUS_NOT_SHIPPED])->groupBy('s.id');
        $copies = ChequeCollectionProjection::perReceipt();
        $query = DB::table('cheques as c')->leftJoin('invoice_payments as p', 'p.id', '=', 'c.invoice_payment_id')
            ->leftJoin('customers as client', 'client.id', '=', 'p.customer_id')
            ->leftJoinSub($links, 'links', 'links.id', '=', 'p.id')
            ->leftJoinSub($copies, 'dupes', 'dupes.invoice_payment_id', '=', 'p.id')
            ->select(['c.id', 'c.amount', 'p.customer_id', 'links.cancelled', 'links.parts'])
            ->selectRaw('DATE('.ChequeDate::sql('c.due_date').') AS due_on, DATE(coalesce('.ChequeDate::sql('c.received_at').', p.paid_at)) AS received_on')
            ->selectRaw(ChequeCollectionProjection::stateSql('c').' AS bank_state')
            ->selectRaw("CASE WHEN p.id IS NULL OR client.id IS NULL OR p.method <> 'cheque'
                OR (dupes.is_split = 0 AND (p.amount <> c.amount OR dupes.copies > 1))
                OR (dupes.is_split = 1 AND dupes.split_total <> p.amount)
                OR p.amount <= 0 OR links.invalid = 1 OR links.applied > p.amount
                THEN 1 ELSE 0 END AS conflict, dupes.is_split, dupes.has_bounce,
                CASE WHEN dupes.is_split = 1 AND (dupes.latest_id <> c.id OR dupes.has_bounce = 1) THEN 0
                ELSE p.amount - coalesce(links.applied, 0) END AS unallocated");

        if (ChequeReceiptParts::supported()) {
            $query->leftJoin('cheque_resolution_parts as piece', 'piece.cheque_id', '=', 'c.id')
                ->addSelect('piece.offset_rial');
        }
        if (isset($filters['customer_id'])) $query->where('p.customer_id', (int) $filters['customer_id']);
        if (isset($filters['status'])) $query->where('c.status', $filters['status']);
        if (isset($filters['bank'])) $query->whereRaw('TRIM(COALESCE(NULLIF(c.bank_name, ?), p.bank_name)) = ?', ['', $filters['bank']]);
        if (isset($filters['cheque_number'])) $query->where('c.cheque_number', 'like', '%'.PhoneNormalizer::normalizeDigits($filters['cheque_number']).'%');
        if (($filters['link'] ?? null) === 'shared') {
            $query->whereExists($this->invoiceMatches($shares)->groupBy('ps.id')->havingRaw('count(*) > 1'));
        }
        if (isset($filters['seller_id'])) {
            $query->whereExists($this->invoiceMatches($shares)
                ->join('invoices as si', 'si.id', '=', 'ps.invoice_id')
                ->leftJoin('preinvoice_orders as po', 'po.id', '=', 'si.preinvoice_order_id')
                ->whereRaw(Invoice::effectiveSellerSql('si', 'po').' = ?', [(int) $filters['seller_id']]));
        }
        foreach (['customer_name','q'] as $key) {
            if (!isset($filters[$key])) continue;
            $search = PhoneNormalizer::normalizeDigits($filters[$key]);
            $query->where(function (Builder $q) use ($search, $shares, $key) {
                $like = '%'.$search.'%';
                $q->where('c.customer_name', 'like', $like)->orWhere('client.name', 'like', $like)
                    ->orWhere('client.company_name', 'like', $like)->orWhere('client.mobile', 'like', $like)
                    ->orWhere(function (Builder $names) use ($search) {
                        foreach (preg_split('/\s+/u', $search) as $word) {
                            $names->where(fn ($n) => $n->where('client.first_name', 'like', '%'.$word.'%')->orWhere('client.last_name', 'like', '%'.$word.'%'));
                        }
                    })
                    ->orWhereExists($this->invoiceMatches($shares)->join('invoices as si', 'si.id', '=', 'ps.invoice_id')
                        ->where(fn ($i) => $i->where('si.customer_name', 'like', $like)->when($key === 'q', fn ($j) => $j->orWhere('si.uuid', 'like', $like))));
                if ($key === 'q') {
                    $q->orWhere('c.cheque_number', 'like', $like)->orWhere('c.account_holder', 'like', $like);
                    $q->orWhereIn('p.id', DB::table('cheques as previous')
                        ->where('previous.collection_state', 'replaced')->where('previous.cheque_number', 'like', $like)
                        ->select('previous.invoice_payment_id'));
                    if (Schema::hasTable('received_cheque_details')) {
                        $q->orWhereIn('p.id', DB::table('received_cheque_details as extra')
                            ->join('cheques as linked', 'linked.id', '=', 'extra.cheque_id')
                            ->where('extra.sayad_id', 'like', $like)->select('linked.invoice_payment_id'));
                    }
                }
            });
        }
        return $query;
    }

    /** One row per instrument, including closed ones for matching imported calendar deposits. */
    public function customerInstruments(array $customerIds): Builder
    {
        return $this->base([])->whereIntegerInRaw('p.customer_id', $customerIds)
            ->addSelect('c.cheque_number')
            ->when(Cheque::tracksCollection(), fn ($q) => $q->addSelect('c.collection_state'));
    }

    public function current(array $filters = []): Builder
    {
        $base = $this->base($filters)->where('c.id', '>', ChequeTrackingStart::lastChequeId())
            ->where(fn ($q) => $q->whereNull('c.collection_state')->orWhere('c.collection_state', '!=', 'replaced'));
        return DB::query()->fromSub($base, 'ch');
    }

    public function page(Request $request): array
    {
        $filters = $this->filters($request);
        $archive = isset($filters['archive']);
        $boundary = ChequeTrackingStart::lastChequeId();
        $archiveCount = $boundary ? DB::table('cheques')->where('id', '<=', $boundary)->count() : 0;
        if ($archive) unset($filters['due']);
        $today = today('Asia/Tehran');
        $list = $archive ? DB::query()->fromSub($this->base($filters)->where('c.id', '<=', $boundary), 'ch')
            : $this->current($filters);
        foreach (['due', 'received'] as $key) {
            if (isset($filters[$key.'_from'])) $list->where($key.'_on', '>=', $filters[$key.'_from']);
            if (isset($filters[$key.'_to'])) $list->where($key.'_on', '<=', $filters[$key.'_to']);
        }
        match ($filters['link'] ?? null) {
            'cancelled' => $list->where('cancelled', 1),
            'unallocated' => $list->where('unallocated', '>', 0)->where('conflict', 0)
                ->when(!$archive, fn ($q) => $q->where('bank_state', '!=', 'bounced')),
            'conflict' => $list->where('conflict', 1),
            default => null,
        };
        if (isset($filters['due']) && $filters['due'] !== 'missing') {
            $list->where('conflict', 0)->whereIn('bank_state', ['in_hand', 'deposited']);
        }
        match ($filters['due'] ?? null) {
            'today' => $list->where('due_on', $today->toDateString()),
            'tomorrow' => $list->where('due_on', $today->copy()->addDay()->toDateString()),
            'week' => $list->whereBetween('due_on', [$today->copy()->addDay()->toDateString(), $today->copy()->addDays(7)->toDateString()]),
            'past' => $list->where('due_on', '<', $today->toDateString()),
            'missing' => $list->whereNull('due_on'),
            default => null,
        };
        $state = "case when conflict = 1 then 'unknown' else bank_state end";
        $counts = (clone $list)->selectRaw("$state AS stage, count(*) as qty, sum(amount) as total,
                sum(case when conflict = 0 and bank_state <> 'bounced' and unallocated > 0 then 1 else 0 end) as awaiting_invoice")
            ->groupByRaw($state)->get()->keyBy('stage');
        if (isset($filters['state'])) $list->whereRaw("$state = ?", [$filters['state']]);
        match ($filters['sort'] ?? 'received') {
            'due' => $list->orderByRaw('case when due_on is null then 1 else 0 end')->orderBy('due_on'),
            'amount' => $list->orderByDesc('amount'),
            default => $list->orderByDesc('received_on'),
        };
        $summary = isset($filters['state']) ? $counts->only($filters['state']) : $counts;
        $total = (int) $summary->sum('qty');
        $perPage = 20;
        // A status update may remove the final result on this page.
        $page = max(1, min($request->integer('page', 1), (int) ceil($total / $perPage)));
        $results = $list->orderByDesc('id')->paginate($perPage, ['*'], 'page', $page, $total)->withQueryString();
        $rows = Cheque::whereKey($results->pluck('id'))->with($this->relations())->get()->keyBy('id');
        $banks = DB::table('cheques as c')->leftJoin('invoice_payments as p', 'p.id', '=', 'c.invoice_payment_id')
            ->where('c.id', $archive ? '<=' : '>', $boundary)
            ->selectRaw("TRIM(COALESCE(NULLIF(c.bank_name, ''), p.bank_name)) AS bank")->distinct()->orderBy('bank')->pluck('bank')->filter();
        $sellers = User::activeSellers()->where('department', 'فروش')->orderBy('name')->get(['id','name']);
        $customerName = isset($filters['customer_id'])
            ? $rows->first()?->payment?->customer?->display_name ?: 'کد مشتری '.$filters['customer_id'] : null;
        return compact('filters', 'results', 'counts', 'summary', 'rows', 'banks', 'sellers', 'today', 'archive', 'archiveCount', 'customerName');
    }

    public function relations(): array
    {
        $invoice = ['seller:id,name,is_seller', 'preinvoiceOrder.seller:id,name,is_seller', 'preinvoiceOrder.creator:id,name,is_seller'];
        $relations = ['payment.customer', 'payment.invoice' => fn ($q) => $q->with($invoice), 'depositEntry'];
        if (InvoicePayment::supportsAllocations()) {
            $relations['payment.allocatedInvoices'] = fn ($q) => $q->with($invoice);
        }
        return $relations;
    }

    public function detail(Cheque $cheque): object
    {
        return $this->base([])->where('c.id', $cheque->id)->firstOrFail();
    }
}
