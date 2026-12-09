<?php
namespace App\Services;

use App\Models\{ActivityLog,Customer,Invoice,InvoiceItem,SalesReturnDocument,User};
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class CustomerPurchaseReturnService
{
    public function invoices(int $customer)
    {
        return Invoice::where('customer_id',$customer)->where('status',Invoice::STATUS_SHIPPED)
            ->where(fn($q)=>$q->where('stock_deduction_status',Invoice::STOCK_DEDUCTED)->orWhere(fn($legacy)=>$legacy->whereNull('stock_deduction_status')->where(fn($internal)=>$internal->whereNull('external_order_id')->orWhere('external_order_id','<=',0))));
    }

    public function catalogue(int $customer, array $filters): array
    {
        $query=InvoiceItem::whereIn('invoice_id',$this->invoices($customer)->select('id'));
        if(!empty($filters['category_id']))$query->whereHas('product',fn($p)=>$p->whereIn('category_id',\App\Models\Category::selfAndDescendantIds((int)$filters['category_id'])));
        $q=trim((string)($filters['q']??''));
        if ($q !== '') {
            // Legacy databases do not all have optional barcode columns.
            $productColumns = array_intersect(['name', 'code', 'sku', 'barcode', 'short_barcode'], \Illuminate\Support\Facades\Schema::getColumnListing('products'));
            $variantColumns = array_intersect(['variant_name', 'variant_code', 'barcode', 'short_barcode'], \Illuminate\Support\Facades\Schema::getColumnListing('product_variants'));
            $query->where(function ($search) use ($q, $productColumns, $variantColumns) {
                $search->whereHas('product', function ($product) use ($q, $productColumns) {
                    $product->where(function ($fields) use ($q, $productColumns) {
                        foreach ($productColumns as $column) $fields->orWhere('products.'.$column, 'like', '%'.$q.'%');
                    });
                })->orWhereHas('variant', function ($variant) use ($q, $variantColumns) {
                    $variant->where(function ($fields) use ($q, $variantColumns) {
                        foreach ($variantColumns as $column) $fields->orWhere('product_variants.'.$column, 'like', '%'.$q.'%');
                    });
                });
            });
        }
        $page=$query->select('product_id','variant_id')->groupBy('product_id','variant_id')->orderBy('product_id')->orderBy('variant_id')->paginate(20);
        $rows=[];
        foreach($page as $key){$items=InvoiceItem::with('product','variant','invoice')->whereIn('invoice_id',$this->invoices($customer)->select('id'))->where('product_id',$key->product_id)->where('variant_id',$key->variant_id)->orderByDesc('invoice_id')->orderByDesc('id')->get();$first=$items->first();$prev=app(SalesReturnCalculationService::class)->previouslyReturnedQuantities($items->pluck('id')->all());$sold=(int)$items->sum('quantity');$remaining=$items->sum(fn($i)=>max((int)$i->quantity-(int)($prev[$i->id]??0),0));$rows[]=['key'=>$key->product_id.':'.($key->variant_id??0),'product_id'=>$key->product_id,'variant_id'=>$key->variant_id,'name'=>$first->product?->name??'کالای حذف‌شده','variant'=>$first->variant?->variant_name??'—','sku'=>$first->variant?->variant_code??$first->product?->sku,'sold'=>$sold,'returned'=>$sold-$remaining,'available'=>$remaining];}
        return ['data'=>$rows,'page'=>$page->currentPage(),'last_page'=>$page->lastPage(),'total'=>$page->total()];
    }

    public function allocate(int $customer,array $selections): array
    {
        $groups=[];$seen=[];$calculator=app(SalesReturnCalculationService::class);
        foreach($selections as $selection){$key=$selection['product_id'].':'.($selection['variant_id']??0);if(isset($seen[$key]))throw ValidationException::withMessages(['items'=>'هر کالا و تنوع فقط یک بار انتخاب شود.']);$seen[$key]=true;
            app(SimpleSalesReturnWorkflow::class)->normalize(['default_destination_warehouse_id'=>$selection['warehouse_id'],'items'=>[['destination_warehouse_id'=>$selection['warehouse_id'],'item_condition'=>$selection['condition']]]]);
            $items=InvoiceItem::with('invoice.items','product','variant')->whereIn('invoice_id',$this->invoices($customer)->select('id'))->where('product_id',$selection['product_id'])->where('variant_id',$selection['variant_id']??null)->orderByDesc('invoice_id')->orderByDesc('id')->get();
            $prev=$calculator->previouslyReturnedQuantities($items->pluck('id')->all());$left=(int)$selection['quantity'];
            foreach($items as $item){$take=min($left,max((int)$item->quantity-(int)($prev[$item->id]??0),0));if(!$take)continue;$left-=$take;$invoice=$item->invoice;$row=['item_source'=>'invoice_item','invoice_item_id'=>$item->id,'return_quantity'=>$take,'item_condition'=>$selection['condition'],'destination_warehouse_id'=>$selection['warehouse_id']];$price=$calculator->calculatePartitionedPreview($invoice,[$row]);$amount=(int)$price[0]['refund_amount'];
                $groups[$invoice->id]['invoice_id']=$invoice->id;$groups[$invoice->id]['number']=$invoice->uuid;$groups[$invoice->id]['items'][]=$row;
                $groups[$invoice->id]['lines'][]=['name'=>$item->product?->name,'variant'=>$item->variant?->variant_name,'quantity'=>$take,'amount'=>$amount,'invoice_item_id'=>$item->id];
                if(!$left)break;
            }
            if($left)throw ValidationException::withMessages(['items'=>'تعداد انتخاب‌شده بیشتر از خرید قابل برگشت است؛ فهرست را تازه کنید.']);
        }
        ksort($groups);$groups=array_values($groups);return ['groups'=>$groups,'amount'=>array_sum(array_map(fn($g)=>array_sum(array_column($g['lines'],'amount')),$groups)),'version'=>hash('sha256',json_encode($groups,JSON_UNESCAPED_UNICODE))];
    }

    public function save(int $customer,array $data,int $actor): array
    {
        return DB::transaction(function()use($customer,$data,$actor){
            Customer::lockForUpdate()->findOrFail($customer);
            $hash=hash('sha256',json_encode([$customer,$data['items'],$data['action'],$data['version']]));
            $old=ActivityLog::where('action','sales_return.purchase_batch')->where('subject_type',Customer::class)->where('subject_id',$customer)->get()->first(fn($log)=>($log->properties['request_key']??null)===$data['request_key']);
            if($old){if(($old->properties['request_hash']??null)!==$hash)throw ValidationException::withMessages(['request_key'=>'این درخواست قبلاً با اطلاعات دیگری ثبت شده است.']);return $old->properties['documents'];}
            $this->invoices($customer)->orderBy('id')->lockForUpdate()->get(['id']);
            $allocation=$this->allocate($customer,$data['items']);if(!hash_equals($allocation['version'],$data['version']))throw ValidationException::withMessages(['version'=>'سوابق خرید یا برگشت تغییر کرده است؛ پیش‌نمایش را دوباره بررسی کنید.']);
            $docs=[];$service=app(SalesReturnService::class);
            foreach($allocation['groups'] as $group){$token=hash('sha256',$data['request_key'].':'.$group['invoice_id']);$token=substr($token,0,8).'-'.substr($token,8,4).'-4'.substr($token,13,3).'-8'.substr($token,17,3).'-'.substr($token,20,12);
                $doc=$service->createSimpleDraft(['submission_token'=>$token,'source_type'=>'internal_invoice','customer_id'=>$customer,'invoice_id'=>$group['invoice_id'],'items'=>$group['items'],'default_destination_warehouse_id'=>$group['items'][0]['destination_warehouse_id']],$actor);
                if($data['action']==='apply')$doc=$service->apply($doc,$actor);
                $docs[]=['id'=>$doc->id,'number'=>$doc->document_number,'invoice'=>$group['number'],'status'=>$doc->status,'url'=>route('vouchers.return-from-sale.show',$doc)];
            }
            \App\Support\ActivityLogger::logForActor($actor,'sales_return.purchase_batch',Customer::findOrFail($customer),'ثبت برگشت از خریدهای مشتری با تخصیص خودکار به فاکتورهای مرجع',['request_key'=>$data['request_key'],'request_hash'=>$hash,'documents'=>$docs]);return $docs;
        },3);
    }
}
