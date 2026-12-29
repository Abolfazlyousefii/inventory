<?php

namespace App\Services;

use App\Support\ArchivedUsers;
use App\Models\Invoice;
use App\Support\JalaliDate;
use App\Support\SiteInvoiceSeller;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

/** Read-only projection. Source amounts remain integer rials. */
final class InvoiceFlowReportService
{
    public const GROUPS = ['direct'=>'ارسال مستقیم', 'reapproval'=>'دارای تأیید مجدد مالی', 'open'=>'در فرایند انبار', 'cancelled'=>'خروج از مسیر', 'unknown'=>'نیازمند بررسی'];
    public const REASONS = ['physical_shortage'=>'کسری فیزیکی', 'customer_cancelled'=>'انصراف مشتری', 'wrong_item'=>'کالای اشتباه', 'warehouse_correction'=>'اصلاح انبار', 'replacement'=>'جایگزینی', 'other'=>'سایر', 'unrecorded'=>'دلیل ثبت نشده'];
    private const WAREHOUSE = ['pending_collection', 'warehouse_received', 'collecting'];

    private function entries()
    {
        // MIN is evaluated across ALL history before applying the reporting dates.
        $entries = DB::table('sales_havaleh_histories')->where('field_name', 'status')
            ->where('new_value', Invoice::STATUS_PENDING_COLLECTION)->whereNotNull('done_at')
            ->selectRaw('invoice_id, done_at AS entered_at');
        if (Schema::hasTable('hall_queue_transitions')) {
            $entries->unionAll(DB::table('hall_queue_transitions')->where('source_type', 'invoice')
                ->where('status_to', Invoice::STATUS_PENDING_COLLECTION)
                ->selectRaw('source_id AS invoice_id, entered_at'));
        }
        return DB::query()->fromSub($entries, 'entry_events')->selectRaw('invoice_id, MIN(entered_at) AS entered_at')->groupBy('invoice_id');
    }

    public function report(array $filters): array
    {
        // A single snapshot keeps cohorts, event history and revision details consistent.
        return DB::transaction(fn () => $this->build($filters));
    }

    private function build(array $f): array
    {
        $asOf = CarbonImmutable::now();
        $base = DB::table('invoices as i')->joinSub($this->entries(), 'entry', 'entry.invoice_id', '=', 'i.id')
            ->leftJoin('preinvoice_orders as p', 'p.id', '=', 'i.preinvoice_order_id')
            ->leftJoin('users as seller', 'seller.id', '=', DB::raw(Invoice::effectiveSellerSql('i', 'p')))
            ->where('entry.entered_at', '>=', $f['from'].' 00:00:00')->where('entry.entered_at', '<', CarbonImmutable::parse($f['to'])->addDay()->toDateString())
            ->where('entry.entered_at', '<=', $asOf)
            ->when($f['seller_id'] ?? null, fn ($q, $id) => $q->whereRaw(Invoice::effectiveSellerSql('i', 'p').' = ?', [$id]))
            ->when($f['customer_id'] ?? null, fn ($q, $id) => $q->where('i.customer_id', $id));
        if ((clone $base)->count() > 20000) {
            throw ValidationException::withMessages(['date_from'=>'بیش از ۲۰٬۰۰۰ فاکتور در این بازه وجود دارد؛ بازه یا فیلترها را محدود کنید.']);
        }
        $rows = []; $options = ['sellers'=>[], 'customers'=>[], 'actors'=>[]];
        $base->select(['i.id','i.uuid','i.customer_id','i.customer_name','i.status','i.total','i.external_order_id','entry.entered_at',DB::raw(SiteInvoiceSeller::nameSql('i', 'seller').' AS seller_name')])
            ->selectRaw(Invoice::effectiveSellerSql('i', 'p').' AS seller_id')->orderBy('i.id')
            ->chunkById(250, function ($batch) use (&$rows, &$options, $f, $asOf) {
                $ids = $batch->pluck('id');
                $history = DB::table('sales_havaleh_histories')->whereIn('invoice_id', $ids)->where('field_name', 'status')->where('done_at', '<=', $asOf)->orderBy('done_at')->orderBy('id')->get()->groupBy('invoice_id');
                $hall = Schema::hasTable('hall_queue_transitions') ? DB::table('hall_queue_transitions')->where('source_type', 'invoice')->whereIn('source_id', $ids)->where('entered_at', '<=', $asOf)->orderBy('entered_at')->orderBy('id')->get()->groupBy('source_id') : collect();
                $revisions = Schema::hasTable('invoice_collection_revisions') ? DB::table('invoice_collection_revisions')->whereIn('invoice_id', $ids)->where('created_at', '<=', $asOf)->orderBy('revision_number')->get()->groupBy('invoice_id') : collect();
                $revisionIds = $revisions->flatten(1)->pluck('id');
                $items = $revisionIds->isNotEmpty() ? DB::table('invoice_collection_revision_items')->whereIn('invoice_collection_revision_id', $revisionIds)->get()->groupBy('invoice_collection_revision_id') : collect();
                $actors = DB::table('users')->whereIn('id', $history->flatten(1)->pluck('done_by')->merge($revisions->flatten(1)->pluck('changed_by'))->filter()->unique())->pluck('name', 'id')
                    ->map(fn ($name, $id) => ArchivedUsers::display($id, $name));
                foreach ($batch as $invoice) {
                    $events = [];
                    foreach ($history->get($invoice->id, collect()) as $event) {
                        $events[] = ['at'=>(string)$event->done_at, 'from'=>(string)$event->old_value, 'to'=>(string)$event->new_value, 'action'=>$event->action_type, 'actor_id'=>$event->done_by, 'actor'=>$actors[$event->done_by] ?? 'ثبت نشده', 'note'=>$event->description, 'source'=>'history'];
                    }
                    foreach ($hall->get($invoice->id, collect()) as $event) {
                        // The observer and operational history describe the same transition.
                        $duplicate = collect($events)->contains(fn ($h) => $h['from'] === (string)$event->status_from && $h['to'] === $event->status_to && abs(strtotime($h['at']) - strtotime($event->entered_at)) <= 2);
                        if (!$duplicate) $events[] = ['at'=>(string)$event->entered_at, 'from'=>(string)$event->status_from, 'to'=>$event->status_to, 'action'=>'status', 'actor_id'=>null, 'actor'=>'ثبت نشده', 'note'=>null, 'source'=>'hall'];
                    }
                    // Operational timestamps have second precision; Hall may have microseconds.
                    usort($events, fn ($a,$b) => strtotime($a['at']) <=> strtotime($b['at']) ?: (($a['to']==='pending_collection' && !$a['from']) ? -1 : (($b['to']==='pending_collection' && !$b['from']) ? 1 : 0)));
                    $row = $this->classify((array)$invoice, $events);
                    // Legacy site imports may have no seller ID. Do not mix them with unassigned internal sales.
                    $row['seller_group'] = SiteInvoiceSeller::matches($invoice->external_order_id, $invoice->seller_id)
                        ? 'site' : (int) $invoice->seller_id;
                    unset($row['external_order_id']);
                    $row['revisions'] = [];
                    foreach ($revisions->get($invoice->id, collect()) as $revision) {
                        // Revisions are shared with other editors: attach only a matching collection event.
                        $match = collect($row['events'])->first(fn ($e) => $e['action'] === 'collection_items_updated' && $e['to']==='pending_finance_reapproval' && in_array($e['from'],array_merge(self::WAREHOUSE,['ready_to_ship','pending_finance_reapproval']),true) && (int)$e['actor_id'] === (int)$revision->changed_by && abs(strtotime($e['at']) - strtotime($revision->created_at)) <= 2);
                        if (!$match) continue;
                        $row['revisions'][] = ['id'=>$revision->id,'at'=>$revision->created_at,'actor_id'=>$revision->changed_by,'actor'=>$actors[$revision->changed_by] ?? 'ثبت نشده','reason'=>array_key_exists($revision->reason_type ?? '', self::REASONS) ? $revision->reason_type : 'unrecorded','note'=>$revision->reason_note,'old_total'=>(int)$revision->old_total,'new_total'=>(int)$revision->new_total,'items'=>$items->get($revision->id, collect())->map(fn ($i)=>(array)$i)->all()];
                    }
                    foreach ($row['referrals'] as &$event) {
                        $matches = array_values(array_filter($row['revisions'], fn ($r) => (int)$r['actor_id'] === (int)$event['actor_id'] && abs(strtotime($r['at'])-strtotime($event['at'])) <= 2));
                        $event['reason'] = count($matches) === 1 ? $matches[0]['reason'] : 'unrecorded';
                        $event['reason_note'] = count($matches) === 1 ? $matches[0]['note'] : $event['note'];
                        if ($event['actor_id'] && !ArchivedUsers::contains($event['actor_id'])) $options['actors'][$event['actor_id']] = $event['actor'];
                    } unset($event);
                    if ($row['seller_id'] && !ArchivedUsers::contains($row['seller_id'])) $options['sellers'][$row['seller_id']] = $row['seller_name'];
                    if ($row['customer_id']) $options['customers'][$row['customer_id']] = $row['customer_name'];
                    // Both filters must match ONE event; preserve full history of the selected invoice.
                    if (($f['reason'] ?? '') || ($f['actor_id'] ?? null)) {
                        if (!collect($row['referrals'])->contains(fn ($e) => (!$f['reason'] || $e['reason'] === $f['reason']) && (!$f['actor_id'] || (int)$e['actor_id'] === (int)$f['actor_id']))) continue;
                    }
                    $rows[] = $row;
                }
            }, 'i.id', 'id');
        $groups = array_fill_keys(array_keys(self::GROUPS), 0); $days=[]; $sellers=[]; $reasons=[]; $products=[]; $netProducts=[]; $durations=['direct'=>[], 'reapproval'=>[]]; $referred=0; $rounds=0;
        foreach ($rows as $row) {
            $groups[$row['group']]++;
            $day=substr($row['entered_at'],0,10); $days[$day] ??= ['day'=>$day,'label'=>JalaliDate::date($day),'groups'=>array_fill_keys(array_keys(self::GROUPS),0)]; $days[$day]['groups'][$row['group']]++;
            $key=$row['seller_group']; $sellers[$key] ??= ['id'=>$key,'name'=>$row['seller_name'] ?: 'فروشنده ثبت نشده','total'=>0,'referred'=>0]; $sellers[$key]['total']++;
            if ($row['referrals']) { $referred++; $rounds+=count($row['referrals']); $sellers[$key]['referred']++; }
            foreach ($row['referrals'] as $event) { $key=$event['reason']; $reasons[$key] ??= ['key'=>$key,'name'=>self::REASONS[$key],'rounds'=>0,'ids'=>[]]; $reasons[$key]['rounds']++; $reasons[$key]['ids'][$row['id']]=true; }
            if ($row['hours'] !== null && isset($durations[$row['group']])) $durations[$row['group']][]=$row['hours'];
            foreach ($row['revisions'] as $revision) foreach ($revision['items'] as $item) {
                $before=(int)($item['old_quantity'] ?? 0); $after=(int)($item['new_quantity'] ?? 0);
                $types=[];
                if ($before !== $after) $types[]= $after===0?'removed':($before===0?'added':($after<$before?'decreased':'increased'));
                if ($before>0 && $after>0 && (int)$item['old_price'] !== (int)$item['new_price']) $types[]='price';
                foreach ($types as $type) {
                    $key=$type.':'.$item['product_id'].':'.$item['product_variant_id'].':'.$item['product_name_snapshot'].':'.$item['variant_name_snapshot'];
                    $products[$key] ??= ['key'=>sha1($key),'type'=>$type,'name'=>trim(($item['product_name_snapshot'] ?? 'کالای ثبت نشده').' / '.($item['variant_name_snapshot'] ?? ''),' /'),'ids'=>[],'events'=>0,'units'=>0];
                    $products[$key]['ids'][$row['id']]=true; $products[$key]['events']++; $products[$key]['units']+=abs($after-$before);
                }
            }
            // Net of documented collection edits, not a reconstruction of an
            // unavailable entry snapshot. Restored quantities cancel here only.
            $net=[];
            foreach ($row['revisions'] as $revision) foreach ($revision['items'] as $item) {
                $key=$item['product_id'].':'.$item['product_variant_id'].':'.$item['product_name_snapshot'].':'.$item['variant_name_snapshot'];
                $net[$key] ??= ['delta'=>0,'old_price'=>null,'new_price'=>null,'last_qty'=>null,'name'=>trim(($item['product_name_snapshot']??'کالا').' / '.($item['variant_name_snapshot']??''),' /')];
                $net[$key]['delta']+=(int)($item['new_quantity']??0)-(int)($item['old_quantity']??0);
                $net[$key]['last_qty']=(int)($item['new_quantity']??0);
                if ($item['old_price']!==null && $net[$key]['old_price']===null) $net[$key]['old_price']=(int)$item['old_price'];
                if ($item['new_price']!==null) $net[$key]['new_price']=(int)$item['new_price'];
            }
            foreach ($net as $key=>$change) {
                $types=[];
                if ($change['delta']<0) $types[]=$change['last_qty']===0?'removed':'decreased';
                if ($change['delta']>0) $types[]='increased';
                if ($change['old_price']!==null && $change['new_price']!==null && $change['old_price']!==$change['new_price']) $types[]='price';
                foreach($types as $type){
                    $k=$type.':'.$key; $netProducts[$k] ??= ['key'=>sha1('net:'.$k),'type'=>$type,'name'=>$change['name'],'ids'=>[],'events'=>0,'units'=>0];
                    $netProducts[$k]['ids'][$row['id']]=true;$netProducts[$k]['events']++;$netProducts[$k]['units']+=abs($change['delta']);
                }
            }
        }
        foreach ($reasons as &$r) { $r['invoices']=count($r['ids']); unset($r['ids']); } unset($r);
        foreach ($products as &$p) { $p['invoices']=count($p['ids']); $p['invoice_ids']=array_keys($p['ids']); unset($p['ids']); } unset($p);
        foreach ($netProducts as &$p) { $p['invoices']=count($p['ids']); $p['invoice_ids']=array_keys($p['ids']); unset($p['ids']); } unset($p);
        foreach ($durations as &$values) { sort($values); $n=count($values); $values=$n ? round(($values[(int)floor(($n-1)/2)]+$values[(int)floor($n/2)])/2,1) : null; } unset($values);
        ksort($days); usort($rows,fn($a,$b)=>strcmp($b['entered_at'],$a['entered_at']) ?: $b['id']<=>$a['id']);
        usort($sellers,fn($a,$b)=>$b['total']<=>$a['total']); usort($reasons,fn($a,$b)=>$b['rounds']<=>$a['rounds']); usort($products,fn($a,$b)=>$b['invoices']<=>$a['invoices']);
        usort($netProducts,fn($a,$b)=>$b['invoices']<=>$a['invoices']);
        $undated = DB::table('invoices as i')->leftJoinSub($this->entries(),'entry','entry.invoice_id','=','i.id')->whereNull('entry.invoice_id')->count();
        return ['rows'=>$rows,'groups'=>$groups,'total'=>count($rows),'referred'=>$referred,'rounds'=>$rounds,'days'=>array_values($days),'reasons'=>array_values($reasons),'sellers'=>array_values($sellers),'products'=>array_values($products),'net_products'=>array_values($netProducts),'durations'=>$durations,'undated_global'=>$undated,'options'=>$options,'as_of'=>JalaliDate::dateTime($asOf)];
    }

    /** Kept pure so ambiguity, repeat entries and cancelled referrals are testable. */
    public function classify(array $invoice, array $events): array
    {
        $events=array_values(array_filter($events,fn($e)=>strtotime($e['at']) >= strtotime($invoice['entered_at'])));
        $referrals=array_values(array_filter($events,fn($e)=>$e['to']==='pending_finance_reapproval' && in_array($e['from'],array_merge(self::WAREHOUSE,['ready_to_ship']),true)));
        $ready=collect($events)->first(fn($e)=>$e['to']==='ready_to_ship');
        $last=$events ? $events[array_key_last($events)] : null;
        $cancelled=in_array($invoice['status'],Invoice::cancelledStatuses(),true);
        $unknown=!$last || $last['to'] !== $invoice['status'];
        $previous=null;
        foreach ($events as $event) {
            if ($previous!==null && $event['from']!==$previous) {
                // Hall intentionally omits transitions within a stage; warehouse
                // substates are compatible, financial gaps are never inferred.
                if (!(in_array($previous,self::WAREHOUSE,true) && in_array($event['from'],self::WAREHOUSE,true))) $unknown=true;
            }
            $previous=$event['to'];
        }
        // A ready-to-ship event before a later unrecorded change is not proof of a direct path.
        $group=$unknown?'unknown':($cancelled?'cancelled':($referrals?'reapproval':(in_array($invoice['status'],self::WAREHOUSE,true)?'open':($ready?'direct':'unknown'))));
        return $invoice+['group'=>$group,'referrals'=>$referrals,'events'=>$events,'hours'=>$ready ? round(max(0,(strtotime($ready['at'])-strtotime($invoice['entered_at']))/3600),2) : null];
    }
}
