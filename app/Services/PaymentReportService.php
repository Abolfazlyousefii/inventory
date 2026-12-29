<?php
namespace App\Services;

use App\Support\ArchivedUsers;
use App\Models\Cheque;
use App\Models\InvoicePayment;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use App\Support\JalaliDate;

/** Read-only report: one invoice_payments row is one receipt, never a ledger row. */
class PaymentReportService
{
    public const DUE_BUCKETS = [
        'past' => 'سررسید گذشته', 'today' => 'سررسید امروز', 'week' => '۷ روز آینده',
        'later' => 'پس از ۷ روز', 'undated' => 'بدون سررسید', 'review' => 'نیازمند بررسی',
    ];

    private const SPLIT = "p.method = 'cheque' AND p.amount > 0 AND cq.is_split = 1 AND cq.split_total = p.amount";
    private const AMOUNT = 'CASE WHEN cq.by_instrument = 1 AND '.self::SPLIT.' THEN c.amount ELSE p.amount END';

    public function base(array $f, bool $byInstrument = false)
    {
        // A split has one original receipt, but each current cheque has a separate maturity.
        // Invalid duplicates keep the existing single review row, never one row per duplicate.
        $latest = ChequeCollectionProjection::perReceipt()->selectRaw(($byInstrument ? '1' : '0').' AS by_instrument');
        $selection = $byInstrument && Cheque::tracksCollection()
            ? "CASE WHEN ".self::SPLIT." THEN CASE WHEN c.collection_state = 'replaced' THEN 0 ELSE 1 END
                WHEN c.id = cq.latest_id THEN 1 ELSE 0 END = 1"
            : 'c.id = CASE WHEN '.self::SPLIT.' THEN cq.first_replaced_id ELSE cq.latest_id END';
        $q=DB::table('invoice_payments as p')->leftJoinSub($latest,'cq',fn($j)=>$j->on('cq.invoice_payment_id','=','p.id'))
            ->leftJoin('cheques as c', fn ($j) => $j->on('c.invoice_payment_id', '=', 'p.id')->whereRaw($selection))
            ->leftJoin('invoices as i','i.id','=','p.invoice_id')
            ->leftJoin('cheques as original_c','original_c.id','=','cq.first_replaced_id')
            ->leftJoin('customers as customer','customer.id','=',DB::raw('COALESCE(p.customer_id,i.customer_id)'))
            ->leftJoin('users as u','u.id','=','p.created_by')->whereIn('p.method',['cash','online','cheque']);
        if($f['method']==='cash')$q->whereIn('p.method',['cash','online']);
        elseif($f['method'])$q->where('p.method',$f['method']);
        if($f['customer']){$term='%'.addcslashes($f['customer'],'%_\\').'%';$q->where(fn($x)=>$x->where('customer.name','like',$term)->orWhereRaw("TRIM(CONCAT(COALESCE(customer.first_name,''),' ',COALESCE(customer.last_name,''))) LIKE ?",[$term])->orWhere('customer.mobile','like',$term)->orWhere('i.customer_name','like',$term)->orWhere('i.customer_mobile','like',$term));}
        if($f['bank'])$q->whereRaw("COALESCE(NULLIF(c.bank_name,''),p.bank_name) = ?",[$f['bank']]);
        return $q;
    }

    public function dateSql(): string
    {
        $received = ChequeDate::sql('c.received_at');
        $first = ChequeDate::sql('original_c.received_at');
        return "CASE WHEN p.method = 'cheque' THEN COALESCE(CASE WHEN cq.first_replaced_id IS NULL OR cq.by_instrument = 1 THEN $received ELSE $first END,p.paid_at) ELSE p.paid_at END";
    }
    public function received(array $f)
    {
        return $this->base($f)->whereRaw($this->dateSql().' >= ?',[$f['from']])
            ->whereRaw($this->dateSql().' < ?',[(new \DateTimeImmutable($f['to']))->modify('+1 day')->format('Y-m-d')]);
    }
    private function collectionSql(): string
    {
        $state = ChequeCollectionProjection::stateSql();
        return "CASE WHEN p.method <> 'cheque' THEN NULL
            WHEN ".self::SPLIT." THEN CASE WHEN cq.by_instrument = 1 THEN $state ELSE 'split' END
            WHEN c.id IS NULL OR cq.is_split = 1 OR cq.copies <> 1 OR c.amount IS NULL OR c.amount <> p.amount OR p.amount <= 0 THEN 'conflict'
            ELSE $state END";
    }

    private function dueBase(array $f)
    {
        return $this->base($f, true)->where('p.method', 'cheque')
            ->where(fn ($q) => $q->where('c.id', '>', ChequeTrackingStart::lastChequeId())
                ->orWhere(fn ($missing) => $missing->whereNull('c.id')->where('p.id', '>', ChequeTrackingStart::lastPaymentId())));
    }

    // Keep the drill-down on the exact instrument. Rejoining only on p.id
    // would pull all its siblings into every date bucket.
    private function dueBucket(): array
    {
        $today = today('Asia/Tehran');
        $state = $this->collectionSql();
        $day = 'DATE('.ChequeDate::sql().')';
        return ["CASE
            WHEN ($state) IN ('unknown', 'conflict') THEN 'review'
            WHEN ($state) NOT IN ('in_hand', 'deposited') THEN NULL
            WHEN $day IS NULL THEN 'undated'
            WHEN $day < ? THEN 'past' WHEN $day = ? THEN 'today'
            WHEN $day <= ? THEN 'week' ELSE 'later' END",
            [$today->toDateString(), $today->toDateString(), $today->addDays(7)->toDateString()]];
    }

    public function dueQuery(array $f, string $bucket)
    {
        [$sql, $bindings] = $this->dueBucket();
        return $this->dueBase($f)->whereRaw("($sql) = ?", [...$bindings, $bucket]);
    }
    public function report(array $f): array
    {
        $group="CASE WHEN p.method='cheque' THEN 'cheque' ELSE 'cash' END";
        // Project the payment date before grouping for MariaDB's ONLY_FULL_GROUP_BY mode.
        $receipts = $this->received($f)->selectRaw('DATE('.$this->dateSql().') as day, '.$group.' as method, p.amount');
        $trend = DB::query()->fromSub($receipts, 'receipts')
            ->selectRaw('day, method, COUNT(*) as count, SUM(amount) as amount')
            ->groupBy('day', 'method')->orderBy('day')->get();
        $summary = $trend->groupBy('method')->map(fn ($rows) => (object) [
            'count' => $rows->sum('count'), 'amount' => $rows->sum('amount'),
        ]);
        $days=[];foreach($trend as$r){$days[$r->day]??=['day'=>$r->day,'label'=>JalaliDate::date($r->day),'cash'=>0,'cheque'=>0,'count'=>0];$days[$r->day][$r->method]=(int)$r->amount;$days[$r->day]['count']+=(int)$r->count;}
        [$sql, $bindings] = $this->dueBucket();
        $instruments = $this->dueBase($f)->selectRaw(self::AMOUNT." AS amount, $sql AS due_bucket", $bindings);
        $groups = DB::query()->fromSub($instruments, 'follow_up')->whereNotNull('due_bucket')
            ->selectRaw('due_bucket, COUNT(*) AS count, SUM(amount) AS amount')
            ->groupBy('due_bucket')->get()->keyBy('due_bucket');
        $due = [];
        foreach (self::DUE_BUCKETS as $key => $label) {
            $due[] = ['key' => $key, 'label' => $label, 'count' => (int) ($groups[$key]->count ?? 0),
                'amount' => (int) ($groups[$key]->amount ?? 0)];
        }
        $totals=[];foreach(['cash','cheque'] as$key)$totals[$key]=['count'=>(int)($summary[$key]->count??0),'amount'=>(int)($summary[$key]->amount??0)];
        return ['totals'=>$totals,'trend'=>array_values($days),'due'=>$due,
            'undated'=>$this->base($f)->whereNull(DB::raw($this->dateSql()))->count(),
            'duplicate_cheque_payments'=>$this->base($f)->where('cq.copies','>',1)
                ->whereRaw('CASE WHEN '.self::SPLIT.' THEN 0 ELSE 1 END = 1')->count(),
            'method_mismatches'=>$this->base($f)->whereNotNull('c.id')->where('p.method','!=','cheque')->count()];
    }
    public function rows($q)
    {
        $state = $this->collectionSql();
        $boundary = ChequeTrackingStart::lastChequeId();
        $offset = ChequeReceiptParts::supported()
            ? 'CASE WHEN cq.by_instrument = 1 AND '.self::SPLIT.' THEN
                (SELECT rp.offset_rial FROM cheque_resolution_parts AS rp WHERE rp.cheque_id = c.id AND rp.invoice_payment_id = p.id) END'
            : 'NULL';
        return $q->select(['p.id','p.invoice_id','p.method','p.payment_identifier','c.cheque_number','c.status','i.uuid as invoice_uuid',DB::raw(ArchivedUsers::nameSql('u.id', 'u.name').' AS creator')])
            ->selectRaw(self::AMOUNT." AS amount, $offset AS split_offset")
            ->selectRaw(ChequeDate::sql()." AS due_date, CASE WHEN c.id <= ? AND ($state) = 'unknown' THEN 'legacy_unknown' ELSE $state END AS collection_status", [$boundary])
            ->selectRaw($this->dateSql().' as received_at, COALESCE(NULLIF(c.bank_name,\'\'),p.bank_name) as bank')
            ->selectRaw("COALESCE(NULLIF(customer.name,''),NULLIF(TRIM(CONCAT(COALESCE(customer.first_name,''),' ',COALESCE(customer.last_name,''))),''),i.customer_name,c.customer_name,'بدون نام') as customer_name")
            ->orderByDesc('p.id')->orderBy('c.id');
    }

    /**
     * Enrich only the requested page / export. Joining allocations in base()
     * would multiply the receipt totals, cheque counts and report pagination.
     */
    public function attachAllocations(Collection $rows): void
    {
        $split = $rows->whereNull('invoice_id');
        foreach ($rows->whereNotNull('invoice_id') as $direct) unset($direct->split_offset);
        if ($split->isEmpty() || ! InvoicePayment::supportsAllocations()) {
            return;
        }

        $shares = DB::table('invoice_payment_allocations as a')
            ->join('invoices as i', 'i.id', '=', 'a.invoice_id')
            ->join('invoice_payments as p', 'p.id', '=', 'a.invoice_payment_id')
            ->whereColumn('i.customer_id', 'p.customer_id')
            ->whereIntegerInRaw('a.invoice_payment_id', $split->pluck('id'))
            ->orderBy('a.id')
            ->get(['a.invoice_payment_id', 'a.invoice_id', 'i.uuid', 'a.amount'])
            ->groupBy('invoice_payment_id');

        foreach ($split as $row) {
            $parts = $shares->get($row->id, collect());
            if (isset($row->split_offset)) {
                $slices = ChequeReceiptParts::intervalShares(
                    $parts->pluck('amount','invoice_id')->all(), (int) $row->split_offset, (int) $row->amount
                );
                $parts = $parts->whereIn('invoice_id', array_keys($slices))->values()->map(function ($part) use ($slices) {
                    // The same parent allocation may appear on more than one cheque in this page.
                    $copy = clone $part;
                    $copy->amount = $slices[$part->invoice_id];
                    return $copy;
                });
            }
            unset($row->split_offset);
            $row->allocations = $parts->all();
            $row->unallocated_amount = (int) $row->amount - (int) $parts->sum('amount');
            $labels = $parts->map(fn ($part) => $part->uuid.' ('.number_format($part->amount).' ریال)');
            if ($row->unallocated_amount > 0) {
                $labels->push('تخصیص‌نیافته ('.number_format($row->unallocated_amount).' ریال)');
            }
            // Both the spreadsheet and the printable report use this column.
            $row->invoice_uuid = $labels->implode('، ');
        }
    }
}
