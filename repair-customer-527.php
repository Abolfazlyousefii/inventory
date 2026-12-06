<?php

// Load from Laravel Tinker. Loading this file alone performs NO operations.
// The callable defaults to preview. Apply only on a tested restored backup,
// then on production with finance approval, current backup and writers paused.
return static function (string $mode = 'preview'): array {
    if (!in_array($mode, ['preview', 'apply'], true)) {
        throw new RuntimeException('Only preview or apply is accepted.');
    }
    $apply = $mode === 'apply';
    $db = \Illuminate\Support\Facades\DB::connection();
    $site = \Illuminate\Support\Facades\DB::connection('site');
    $customer = 527;
    $allocation = 'site_order_account_allocation';
    $check = static function ($ok, string $why): void {
        if (!$ok) throw new RuntimeException('STOP: '.$why);
    };
    $check($db->getDriverName() === 'mysql' && $site->getDriverName() === 'mysql', 'Expected MySQL connections.');
    $check($db->transactionLevel() === 0, 'An outer transaction is already open.');
    $check($db->getDatabaseName() !== $site->getDatabaseName(), 'SITE and INV must be separate schemas.');
    $run = static function () use ($apply, $db, $site, $customer, $allocation, $check): array {
        $read = static fn ($q) => $apply ? $q->lockForUpdate() : $q;
        $tables = ['customers', 'invoices', 'customer_ledgers', 'invoice_payments', 'cheques', 'activity_logs'];
        $engines = $db->table('information_schema.TABLES')->where('TABLE_SCHEMA', $db->getDatabaseName())->whereIn('TABLE_NAME', $tables)->pluck('ENGINE', 'TABLE_NAME');
        foreach ($tables as $table) $check(strtolower((string)($engines[$table] ?? '')) === 'innodb', "Missing/non-InnoDB table: {$table}");

        $invoices = $read($db->table('invoices')->whereIn('external_order_id', [97,98])->orderBy('id'))->get()->keyBy('id');
        $check($invoices->count() === 2, 'Unexpected invoice count for orders 97/98.');
        foreach ([2854 => [97,'not_shipped',102000000], 2870 => [98,'shipped',58400000]] as $id => [$order,$status,$total]) {
            $r = $invoices->get($id);
            $check($r && (int)$r->customer_id === $customer && (int)$r->external_order_id === $order && $r->status === $status && (int)$r->total === $total, "Invoice {$id} changed.");
        }
        $c = $read($db->table('customers')->where('id', $customer))->first();
        $check($c && (int)$c->site_customer_id === 174 && (int)$c->opening_balance === 1612000000 && $c->deleted_at === null, 'Customer mapping or opening balance changed.');

        // Check source records without calling a bank or writing to SITE.
        $orders = $site->table('orders')->whereIn('id',[97,98])->get()->keyBy('id');
        foreach ([97=>10200000,98=>10360000] as $id=>$price) {
            $o=$orders->get($id);
            $check($o && (int)$o->user_id===174 && $o->status==='paid' && (int)$o->price===$price && (int)$o->shipping_cost===0 && !(bool)$o->reserve, "SITE order {$id} changed.");
        }
        $txs = $site->table('transactions')->where('transactionable_type','App\\Models\\Order')->whereIn('transactionable_id',[97,98])->where('status',1)->get()->keyBy('id');
        $check($txs->count()===2,'Unexpected successful receipt count for orders 97/98.');
        foreach ([48=>[97,10206000],49=>[98,160000]] as $id=>[$order,$amount]) {
            $t=$txs->get($id);
            $check($t && (int)$t->user_id===174 && (int)$t->transactionable_id===$order && (int)$t->amount===$amount && trim((string)$t->traceNumber)!=='' && $t->inventory_account_state===null, "SITE receipt {$id} changed or is not historical.");
        }

        $expected = [
            303=>['debit',155060000,'App\\Models\\Invoice',229],
            2492=>['credit',1762000000,'App\\Models\\ActivityLog',16062742],
            3811=>['debit',248600000,'App\\Models\\Invoice',2547],
            3959=>['credit',253600000,'App\\Models\\InvoicePayment',308],
            4251=>['credit',102060000,'App\\Models\\Transaction',48],
            4252=>['debit',102000000,'App\\Models\\Order',97],
            4279=>['credit',160000,'App\\Models\\Transaction',49],
            4280=>['debit',10360000,'App\\Models\\Order',98],
            4281=>['debit',58400000,'App\\Models\\Invoice',2870],
            4282=>['credit',103600000,'App\\Models\\InvoicePayment',399],
            4412=>['debit',42355000,'App\\Models\\Invoice',2943],
        ];
        $rows=$read($db->table('customer_ledgers')->where('customer_id',$customer)->orderBy('id'))->get()->keyBy('id');
        $check($rows->count()===count($expected),'Customer ledger row count changed (or already corrected).');
        foreach ($expected as $id=>$v) {
            $r=$rows->get($id);
            $check($r && [$r->type,(int)$r->amount,$r->reference_type,(int)$r->reference_id]===$v,"Ledger {$id} changed.");
        }
        // Require unique global references, not only customer-scoped matches.
        foreach ([4251,4252,4279,4280,4282] as $id) {
            $r=$rows->get($id);
            $matches=$read($db->table('customer_ledgers')->where('reference_type',$r->reference_type)->where('reference_id',$r->reference_id))->get();
            $check($matches->count()===1 && (int)$matches->first()->id===$id,"Conflicting references for ledger {$id}.");
        }
        $check($read($db->table('customer_ledgers')->where('reference_type',$allocation)->whereIn('reference_id',[97,98]))->get()->isEmpty(),'A canonical allocation already exists.');
        $payments=$read($db->table('invoice_payments')->whereIn('invoice_id',[2854,2870]))->get();
        $p=$payments->first();
        $check($payments->count()===1 && (int)$p->id===399 && (int)$p->invoice_id===2870 && (int)$p->customer_id===527 && (int)$p->amount===103600000 && $p->method==='online' && $p->created_by===null && trim((string)$p->payment_identifier)==='' && trim((string)$p->receipt_image)==='' && $p->note==='پرداخت سفارش سایت #98','PAY-399 differs from the confirmed synthetic receipt.');
        $check($read($db->table('cheques')->where('invoice_payment_id',399))->get()->isEmpty(),'PAY-399 has a linked cheque.');
        // Do not cascade-delete any dependent record, even if it is unexpected.
        foreach (['invoice_payments'=>399,'customer_ledgers'=>4282] as $table=>$id) {
            $refs=$db->table('information_schema.KEY_COLUMN_USAGE')->where('REFERENCED_TABLE_SCHEMA',$db->getDatabaseName())->where('REFERENCED_TABLE_NAME',$table)->get();
            foreach ($refs as $fk) {
                $check($fk->REFERENCED_COLUMN_NAME==='id','Unexpected foreign key to '.$table);
                $check(!$db->table($fk->TABLE_SCHEMA.'.'.$fk->TABLE_NAME)->where($fk->COLUMN_NAME,$id)->exists(), 'Dependent foreign-key row exists for '.$table.' '.$id);
            }
        }
        $balance=static fn () => (int)\App\Models\Customer::withBalance()->findOrFail(527)->balance;
        $before=$balance();
        $check($before===7355000,'Current balance differs from approved 7,355,000 Rial.');
        $check(\App\Models\CustomerLedger::SITE_ACCOUNT_ALLOCATION===$allocation,'Canonical allocation constant differs.');
        $plan=[
            'mode'=>$apply?'apply':'preview (no writes)',
            'inventory_database'=>$db->getDatabaseName(),
            'site_database'=>$site->getDatabaseName(),
            'customer_id'=>527,
            'before_rial'=>$before,
            'expected_after_rial'=>-2845000,
            'allocations_rial'=>[4252=>102000000,4280=>103600000],
            'correct_credit_rial'=>[4279=>1600000],
            'archive_then_remove_synthetic_receipt'=>['invoice_payment_id'=>399,'ledger_id'=>4282],
        ];
        if (!$apply) return $plan;

        $snapshot=['ledger_rows'=>$rows->only([4252,4279,4280,4282])->values()->all(),'invoice_payment'=>$p,'invoices'=>$invoices->values()->all()];
        $now=now();
        $change=static function (int $id,array $values) use ($db,$customer,$check,$now): void {
            $check($db->table('customer_ledgers')->where('id',$id)->where('customer_id',$customer)->update($values+['updated_at'=>$now])===1,"Could not update ledger {$id}.");
        };
        $change(4252,['reference_type'=>$allocation,'amount'=>102000000]);
        $change(4280,['reference_type'=>$allocation,'amount'=>103600000]);
        $change(4279,['amount'=>1600000]);
        $check($db->table('customer_ledgers')->where('id',4282)->where('customer_id',$customer)->delete()===1,'Synthetic ledger removal failed.');
        $check($db->table('invoice_payments')->where('id',399)->where('customer_id',$customer)->where('invoice_id',2870)->delete()===1,'Synthetic payment removal failed.');
        $after=$balance();
        $check($after===-2845000,'Post-correction balance differs. Rolling back.');
        $check(\App\Models\CustomerLedger::effectiveForBalance()->whereIn('id',[4252,4280])->count()===0,'Old debits still effective.');
        $i97=\App\Models\Invoice::findOrFail(2854);
        $i98=\App\Models\Invoice::findOrFail(2870);
        $check((int)$i97->allocatedPaymentTotal()===0 && (int)$i98->allocatedPaymentTotal()===103600000 && (int)$i98->remaining_amount===0,'Invoice allocation or remaining amount differs.');
        $check((int)$db->table('invoices')->where('id',2870)->selectRaw(\App\Models\Invoice::allocatedPaymentSql().' AS settled')->first()->settled===103600000,'Invoice report allocation differs.');
        $log=\App\Models\ActivityLog::query()->create([
            'user_id'=>null,'action'=>'site_ledger_reconciled','subject_type'=>\App\Models\Customer::class,'subject_id'=>527,
            'description'=>'Finance-approved historical SITE reconciliation for orders 97 and 98; duplicate synthetic payment PAY-399 archived and removed. No bank refund.',
            'properties'=>['plan'=>$plan,'before'=>$snapshot,'after'=>['ledger_rows'=>$db->table('customer_ledgers')->whereIn('id',[4252,4279,4280])->get()->all(),'removed_invoice_payment_id'=>399,'removed_ledger_id'=>4282,'balance_rial'=>$after],'evidence'=>'Operator confirmed bank receipts 48 and 49 and no additional payment/refund.'],
            'occurred_at'=>$now,
        ]);
        return $plan+['actual_after_rial'=>$after,'audit_log_id'=>$log->id,'invoice_02636_allocated_rial'=>103600000,'invoice_02636_remaining_rial'=>0];
    };
    return $apply ? $db->transaction($run,1) : $run();
};
