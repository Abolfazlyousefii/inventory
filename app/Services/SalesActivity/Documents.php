<?php

namespace App\Services\SalesActivity;

use App\Models\CustomerInteraction;
use App\Models\Invoice;
use App\Models\PreinvoiceOrder;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Read-only projection of actual existing sales documents. No balance, amount or stock changes. */
class Documents
{
    public function query(array $sellerIds): Builder
    {
        // Exclude autosaves, and show a conversion chain once, as its invoice if one exists.
        $pre = PreinvoiceOrder::query()->withoutTemporaryAutosaves()
            ->whereNotNull('customer_id')
            ->whereIn(DB::raw('COALESCE(seller_id,created_by)'),$sellerIds)
            ->whereNotExists(fn ($q)=>$q->selectRaw('1')->from('invoices')->whereColumn('invoices.preinvoice_order_id','preinvoice_orders.id')->whereColumn('invoices.customer_id','preinvoice_orders.customer_id'))
            ->selectRaw("'preinvoice' as doc_type, id as doc_id, id as origin_id, customer_id, COALESCE(seller_id,created_by) as seller_id, uuid as doc_number, status, COALESCE(document_date,created_at) as document_at")->toBase();
        $invoice = DB::table('invoices as i')->leftJoin('preinvoice_orders as p','p.id','=','i.preinvoice_order_id')
            ->whereNotNull('i.customer_id')
            ->whereIn(DB::raw(Invoice::effectiveSellerSql('i','p')),$sellerIds)
            ->selectRaw("'invoice' as doc_type, i.id as doc_id, CASE WHEN p.customer_id = i.customer_id THEN p.id ELSE NULL END as origin_id, i.customer_id, ".Invoice::effectiveSellerSql('i','p')." as seller_id, i.uuid as doc_number, i.status, COALESCE(i.document_date,i.created_at) as document_at");
        $base = DB::query()->fromSub($pre->unionAll($invoice),'doc_base')->select('doc_base.*')->selectRaw(Stages::caseSql().' as bucket');
        return DB::query()->fromSub($base,'sales_docs');
    }

    private function matchLink(Builder $q, string $type, int $id): Builder
    {
        return $q->where(function ($q) use ($type,$id) {
            if ($type === 'preinvoice') $q->where('origin_id',$id);
            else $q->where('doc_type','invoice')->where('doc_id',$id);
        });
    }

    public function resolve(int $authorId, int $customerId, ?string $type, ?int $id): ?object
    {
        if (!$id || !in_array($type,['preinvoice','invoice'],true)) return null;
        return $this->matchLink($this->query([$authorId])->where('customer_id',$customerId),$type,$id)->orderByDesc('doc_id')->first();
    }

    public function linked(CustomerInteraction $report): ?object
    {
        return $this->resolve((int)$report->author_id,(int)$report->customer_id,$report->sales_document_type,$report->sales_document_id);
    }

    public function validateLink(int $authorId,int $customerId,?string $token): array
    {
        if (!$token) return ['sales_document_type'=>null,'sales_document_id'=>null];
        if (!preg_match('/^(preinvoice|invoice):([1-9][0-9]{0,17})$/D',$token,$parts) || !$this->resolve($authorId,$customerId,$parts[1],(int)$parts[2])) {
            throw ValidationException::withMessages(['sales_document'=>'سند انتخاب‌شده به این مشتری و فروشنده تعلق ندارد یا در دامنهٔ مجاز نیست.']);
        }
        return ['sales_document_type'=>$parts[1],'sales_document_id'=>(int)$parts[2]];
    }

    /** Correlated condition used by both KPI and its drilldown. No historical guesses. */
    public function validLinkedReports($reports,array $sellerIds)
    {
        $docs = $this->query($sellerIds)->whereIn('bucket',Stages::validKeys())
            ->whereColumn('sales_docs.customer_id','customer_interactions.customer_id')
            ->whereColumn('sales_docs.seller_id','customer_interactions.author_id')
            ->where(function ($q) {
                $q->where(fn ($p)=>$p->where('customer_interactions.sales_document_type','preinvoice')->whereColumn('sales_docs.origin_id','customer_interactions.sales_document_id'))
                    ->orWhere(fn ($i)=>$i->where('customer_interactions.sales_document_type','invoice')->where('sales_docs.doc_type','invoice')->whereColumn('sales_docs.doc_id','customer_interactions.sales_document_id'));
            })->selectRaw('1');
        return $reports->whereExists($docs);
    }

    public function exactLabel(object $doc): string
    {
        $labels = $doc->doc_type === 'invoice' ? Invoice::statusLabels() : PreinvoiceOrder::statusLabels();
        return $labels[$doc->status] ?? ('وضعیت نامشخص ('.($doc->status ?? '—').')');
    }

    public function label(object $doc): string
    {
        return ($doc->doc_type === 'invoice' ? 'فاکتور' : 'پیش‌فاکتور').' '.$doc->doc_number.' · '.$this->exactLabel($doc);
    }

    public function definitions(): array
    {
        $labels = ['preinvoice'=>PreinvoiceOrder::statusLabels(),'invoice'=>Invoice::statusLabels()];
        return array_map(function ($def) use ($labels) {
            $def['statuses'] = [];
            foreach ($labels as $type=>$map) {
                foreach ($def[$type] ?? [] as $status) $def['statuses'][] = ($type === 'invoice'?'فاکتور: ':'پیش‌فاکتور: ').($map[$status]??$status);
            }
            return $def;
        },Stages::definitions());
    }
}
