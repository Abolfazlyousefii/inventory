<?php
use App\Models\{Customer,Invoice,Category,Product,ProductVariant,User,Warehouse,SalesReturnDocument,CustomerLedger,WarehouseInboundReceipt};
use App\Services\{CustomerPurchaseReturnService,SalesReturnReportService,SalesReturnService,WarehouseInboundService,WarehouseStockService};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
uses(RefreshDatabase::class);
beforeEach(function(){
 $this->user=User::factory()->create();$this->actingAs($this->user);$this->user->assignRole(Spatie\Permission\Models\Role::findOrCreate('Admin','web'));
 $this->customer=Customer::create(['name'=>'خریدار تست','mobile'=>'09121111111']);
 $cat=Category::withoutEvents(fn()=>Category::create(['name'=>'کابل']));
 $this->product=Product::withoutEvents(fn()=>Product::create(['name'=>'کابل تایپ سی','category_id'=>$cat->id,'sku'=>'BUY-1','price'=>200,'is_sellable'=>true]));
 $this->variant=ProductVariant::withoutEvents(fn()=>ProductVariant::create(['product_id'=>$this->product->id,'variant_name'=>'سفید','variant_code'=>'BUY-V1','sell_price'=>200,'is_active'=>true,'stock'=>0]));
 $this->warehouse=Warehouse::firstOrCreate(['type'=>'return','name'=>'مرجوعی'],['is_active'=>true]);WarehouseStockService::centralWarehouseId();
 foreach([100,200] as $i=>$price){$invoice=Invoice::create(['uuid'=>'CPR-'.($i+1),'customer_id'=>$this->customer->id,'status'=>'shipped','total'=>$price*5,'subtotal'=>$price*5]);$invoice->items()->create(['product_id'=>$this->product->id,'variant_id'=>$this->variant->id,'quantity'=>5,'price'=>$price]);$this->invoices[]=$invoice;}
 $this->selection=collect($this->invoices)->map(fn ($invoice, $i) => [
  'invoice_item_id'=>$invoice->items()->sole()->id,'quantity'=>[2,5][$i],
  'condition'=>'healthy','warehouse_id'=>$this->warehouse->id,
 ])->all();$this->service=app(CustomerPurchaseReturnService::class);
});
it('uses the selected lines and posts the correct credit only once across invoices',function(){
 $p=$this->service->allocate($this->customer->id,$this->selection);expect($p['amount'])->toBe(1200)->and($p['groups'])->toHaveCount(2);
 expect($p['groups'][0]['items'][0]['return_quantity'])->toBe(2)->and($p['groups'][1]['items'][0]['return_quantity'])->toBe(5);
 $olderPurchase = [array_replace($this->selection[0], ['quantity'=>3])];
 expect($this->service->allocate($this->customer->id,$olderPurchase)['amount'])->toBe(300);
 $data=['items'=>$this->selection,'request_key'=>(string)Str::uuid(),'version'=>$p['version'],'action'=>'apply'];$docs=$this->service->save($this->customer->id,$data,$this->user->id);$retry=$this->service->save($this->customer->id,$data,$this->user->id);
 expect($retry)->toBe($docs)->and(SalesReturnDocument::count())->toBe(1)
  ->and(SalesReturnDocument::sole()->items()->count())->toBe(2)
  ->and(CustomerLedger::where('type','credit')->count())->toBe(1)
  ->and((int)CustomerLedger::where('type','credit')->sum('amount'))->toBe(1200)
  ->and(WarehouseStockService::available($this->warehouse->id,$this->product->id,$this->variant->id))->toBe(7);
 expect($this->service->catalogue($this->customer->id,[])['data'][0]['available'])->toBe(3);
});
it('uses one real document and one receipt for multiple invoices with a central destination',function(){
 $items = $this->selection;
 $items[1]['warehouse_id'] = WarehouseStockService::centralWarehouseId();
 $preview = $this->service->allocate($this->customer->id, $items);
 $stored = $this->service->save($this->customer->id, [
  'items'=>$items,'request_key'=>(string) Str::uuid(),'version'=>$preview['version'],'action'=>'apply',
 ],$this->user->id);
 $doc = SalesReturnDocument::sole();
 $receipt = WarehouseInboundReceipt::sole();
 expect($stored)->toHaveCount(1)->and($receipt->source_id)->toBe($doc->id)
  ->and($receipt->expected_quantity)->toBe(7)->and($doc->isPendingWarehouse())->toBeTrue()
  ->and(CustomerLedger::count())->toBe(0);
 $line = $receipt->reviewItems()->sole();
 app(WarehouseInboundService::class)->receive($receipt, [[
  'id'=>$line->id, 'accepted_quantity'=>3, 'received_warehouse_id'=>WarehouseStockService::centralWarehouseId(),
  'condition'=>'healthy', 'note'=>'دو عدد دریافت نشد',
 ]], $this->user->id, 'دریافت با کسری دو عدد');
 expect($doc->fresh()->isApplied())->toBeTrue()->and($doc->fresh()->total_quantity)->toBe(5)
  ->and($doc->fresh()->total_refund_amount)->toBe(800)
  ->and((int) CustomerLedger::sole()->amount)->toBe(800);
 expect(fn()=>app(WarehouseInboundService::class)->receive($receipt, [], $this->user->id))->toThrow(ValidationException::class);
 $this->withoutVite()->get(route('vouchers.return-from-sale.show',$doc))->assertOk()->assertSee('CPR-1')->assertSee('CPR-2');
 $this->get(route('vouchers.return-from-sale.print',$doc))->assertOk()->assertSee('CPR-1')->assertSee('CPR-2');
});
it('gives an old batch one numbered historical document without reposting stock or credit',function(){
 $items = $this->selection;
 $items[1]['warehouse_id'] = WarehouseStockService::centralWarehouseId();
 $preview = $this->service->allocate($this->customer->id, $items);
 $returns = app(SalesReturnService::class);
 $docs = collect($preview['groups'])->map(fn ($group) => $returns->apply($returns->createSimpleDraft(
  $this->service->draftData($this->customer->id, [$group]), $this->user->id
 ), $this->user->id));
 App\Support\ActivityLogger::logForActor($this->user->id, 'sales_return.purchase_batch', $this->customer, 'ثبت آزمایشی قدیمی', [
  'documents'=>$docs->map(fn ($doc)=>['id'=>$doc->id])->all(),
 ]);
 $migration = require database_path('migrations/2026_12_12_160000_link_purchase_sales_return_batches.php');
 $migration->up();
 $reports = app(SalesReturnReportService::class);
 $filters = ['customer_id'=>$this->customer->id, 'document_number'=>$docs[1]->document_number];
 $archive = $reports->getPaginatedRows($filters);
 $row = $archive->items()[0];

 expect($archive->total())->toBe(1)->and($row['source'])->toBe('batch')
  ->and($row['documents']->pluck('invoice_number')->all())->toBe(['CPR-1','CPR-2'])
  ->and($row['documents']->pluck('status')->all())->toBe(['applied','pending_warehouse'])
  ->and($row['quantity'])->toBe(7)->and($row['total_amount'])->toBe(1200)
  ->and((int) CustomerLedger::where('type','credit')->sum('amount'))->toBe(200)
  ->and($reports->getExcelRows(['customer_id'=>$this->customer->id])->pluck('document_number')->all())->toBe([$docs[0]->document_number]);

 $numbers = $docs->pluck('document_number')->all();
 $root = $returns->consolidatePurchaseHistory($this->customer->id, $docs->first()->id, $numbers, $this->user->id);
 $retry = $returns->consolidatePurchaseHistory($this->customer->id, $docs->first()->id, $numbers, $this->user->id);
 expect($retry->id)->toBe($root->id)->and($root->items()->count())->toBe(0)
  ->and(CustomerLedger::count())->toBe(1)->and(WarehouseInboundReceipt::sole()->source_id)->toBe($docs[1]->id)
  ->and($reports->getPaginatedRows($filters)->items()[0]['document_number'])->toBe($root->document_number);
 $this->withoutVite()->get(route('vouchers.return-from-sale.show',$root))->assertOk()->assertSee('CPR-2')->assertSee('1,200');
 $this->get(route('vouchers.return-from-sale.print',$root))->assertOk()->assertSee('CPR-1')->assertSee('CPR-2');

 $receipt = WarehouseInboundReceipt::sole();
 $line = $receipt->reviewItems()->sole();
 app(WarehouseInboundService::class)->receive($receipt, [[
  'id'=>$line->id, 'accepted_quantity'=>3, 'received_warehouse_id'=>WarehouseStockService::centralWarehouseId(),
  'condition'=>'healthy', 'note'=>'دو عدد دریافت نشد',
 ]], $this->user->id, 'دریافت با کسری دو عدد');
 $details = $reports->consolidatedHistoryData($root->fresh());
 expect($details['document']->total_quantity)->toBe(5)->and($details['document']->total_refund_amount)->toBe(800)
  ->and($details['historicalBreakdown'])->toBe(['credited'=>800,'pending'=>0])
  ->and((int) CustomerLedger::sum('amount'))->toBe(800)
  ->and($reports->getPaginatedRows(['customer_id'=>$this->customer->id])->total())->toBe(1);
});
it('edits a multi-invoice draft through its edit page without creating another document',function(){
 $preview = $this->service->allocate($this->customer->id,$this->selection);
 $url = '/sales-return-purchases/'.$this->customer->id;
 $this->postJson($url, ['items'=>$this->selection,'request_key'=>(string)Str::uuid(),'version'=>$preview['version'],'action'=>'draft'])
  ->assertOk()->assertJsonCount(1,'documents');
 $doc = SalesReturnDocument::sole();
 $this->withoutVite()->get(route('vouchers.return-from-sale.edit',$doc))->assertOk()->assertSee('CPR-2');
 $newItems = $this->selection;
 $newItems[0]['quantity'] = 1;
 $this->patch($url.'/'.$doc->id, ['items'=>$newItems,'document_version'=>App\Support\InboundReviewVersion::token($doc)])
  ->assertRedirect(route('vouchers.return-from-sale.show',$doc))->assertSessionHasNoErrors();
 expect(SalesReturnDocument::count())->toBe(1)->and($doc->fresh()->total_refund_amount)->toBe(1100)
  ->and(CustomerLedger::count())->toBe(0);
});
it('rejects another customer, excessive quantity and damaged central destination',function(){
 $other=Customer::create(['name'=>'دیگری','mobile'=>'09122222222']);expect(fn()=>$this->service->allocate($other->id,$this->selection))->toThrow(ValidationException::class);
 $data=$this->selection;$data[0]['quantity']=11;expect(fn()=>$this->service->allocate($this->customer->id,$data))->toThrow(ValidationException::class);
 $data=$this->selection;$data[0]['condition']='damaged';$data[0]['warehouse_id']=WarehouseStockService::centralWarehouseId();expect(fn()=>$this->service->allocate($this->customer->id,$data))->toThrow(ValidationException::class);
});
it('keeps drafts inert and rejects a stale allocation after a purchase changes',function(){
 $p=$this->service->allocate($this->customer->id,$this->selection);$data=['items'=>$this->selection,'request_key'=>(string)Str::uuid(),'version'=>$p['version'],'action'=>'draft'];
 $this->invoices[1]->items()->first()->update(['price'=>250]);expect(fn()=>$this->service->save($this->customer->id,$data,$this->user->id))->toThrow(ValidationException::class);expect(SalesReturnDocument::count())->toBe(0);
 $data['version']=$this->service->allocate($this->customer->id,$this->selection)['version'];$this->service->save($this->customer->id,$data,$this->user->id);expect(CustomerLedger::count())->toBe(0)->and(SalesReturnDocument::where('status','draft')->count())->toBe(1);
});
it('rolls back the entire document if an item cannot be stored',function(){
 $p=$this->service->allocate($this->customer->id,$this->selection);$data=['items'=>$this->selection,'request_key'=>(string)Str::uuid(),'version'=>$p['version'],'action'=>'apply'];$count=0;
 App\Models\SalesReturnDocumentItem::creating(function()use(&$count){if(++$count===2)throw new RuntimeException('second item failure');});
 try{expect(fn()=>$this->service->save($this->customer->id,$data,$this->user->id))->toThrow(RuntimeException::class);expect(SalesReturnDocument::count())->toBe(0)->and(CustomerLedger::count())->toBe(0)->and(WarehouseStockService::available($this->warehouse->id,$this->product->id,$this->variant->id))->toBe(0);}finally{App\Models\SalesReturnDocumentItem::flushEventListeners();}
});
it('filters catalogue and denies unauthorized access',function(){
 expect($this->service->catalogue($this->customer->id,['q'=>'BUY-V1'])['total'])->toBe(1)->and($this->service->catalogue($this->customer->id,['q'=>'ناموجود'])['total'])->toBe(0);
 $user=User::factory()->create();$this->actingAs($user);$this->getJson('/sales-return-purchases/'.$this->customer->id)->assertForbidden();
});
it('serves the live catalogue and preview over authenticated ajax',function(){
 $url='/sales-return-purchases/'.$this->customer->id;
 $this->getJson($url.'?q=BUY-V1')->assertOk()->assertJsonPath('total',1)->assertJsonPath('data.0.available',10)
  ->assertJsonPath('data.0.sources.0.invoice_number','CPR-2')->assertJsonPath('data.0.sources.0.unit_price',200)
  ->assertJsonPath('data.0.sources.1.invoice_number','CPR-1')->assertJsonPath('data.0.sources.1.unit_price',100);
 $this->postJson($url.'/preview',['items'=>$this->selection])->assertOk()->assertJsonPath('amount',1200)->assertJsonCount(2,'groups');
 $this->postJson($url.'/preview',['items'=>[array_diff_key($this->selection[0],['invoice_item_id'=>true])]])
  ->assertUnprocessable()->assertJsonValidationErrors('items.0.invoice_item_id');
 $this->withoutVite();view()->share('errors',new Illuminate\Support\ViewErrorBag);
 $html=app(App\Http\Controllers\VoucherSalesReturnController::class)->create()->render();
 expect($html)->toContain('openCustomerPurchases')->toContain('customerPurchasesDialog');
 if(getenv('PURCHASE_RETURN_PREVIEW'))file_put_contents(base_path('tmp/customer-purchase-return-live.html'),$html);
});

it('searches purchased products without optional barcode columns or false matches',function(){
 foreach(['products','product_variants'] as $table){
  foreach(['barcode','short_barcode'] as $column){
   foreach(Illuminate\Support\Facades\Schema::getIndexes($table) as $index){
    if(in_array($column,$index['columns'],true)&&!$index['primary'])Illuminate\Support\Facades\Schema::table($table,fn($t)=>$t->dropIndex($index['name']));
   }
   if(Illuminate\Support\Facades\Schema::hasColumn($table,$column))Illuminate\Support\Facades\Schema::table($table,fn($t)=>$t->dropColumn($column));
  }
 }
 $url='/sales-return-purchases/'.$this->customer->id;
 foreach(['کابل','BUY-1','سفید','BUY-V1'] as $term)$this->getJson($url.'?'.http_build_query(['q'=>$term]))->assertOk()->assertJsonPath('total',1);
 foreach(['barcode','short_barcode','NOT-A-PURCHASE'] as $term)$this->getJson($url.'?'.http_build_query(['q'=>$term]))->assertOk()->assertJsonPath('total',0);
});
it('searches optional barcodes when those columns exist',function(){
 foreach(['products','product_variants'] as $table){
  if(!Illuminate\Support\Facades\Schema::hasColumn($table,'barcode'))Illuminate\Support\Facades\Schema::table($table,fn($t)=>$t->string('barcode')->nullable());
 }
 Illuminate\Support\Facades\DB::table('products')->where('id',$this->product->id)->update(['barcode'=>'PRODUCT-SCAN-7788']);
 Illuminate\Support\Facades\DB::table('product_variants')->where('id',$this->variant->id)->update(['barcode'=>'VARIANT-SCAN-3344']);
 foreach(['PRODUCT-SCAN-7788','VARIANT-SCAN-3344'] as $term)$this->getJson('/sales-return-purchases/'.$this->customer->id.'?'.http_build_query(['q'=>$term]))->assertOk()->assertJsonPath('total',1);
});

it('validates selected row quantities and destinations on the server',function($quantity){
 $items=$this->selection;$items[0]['quantity']=$quantity;
 $this->postJson('/sales-return-purchases/'.$this->customer->id.'/preview',['items'=>$items])
  ->assertUnprocessable()->assertJsonValidationErrors('items.0.quantity');
})->with([0,-1,1.5,'not-a-number']);

it('rejects duplicate selections and invalid item conditions',function(){
 $url='/sales-return-purchases/'.$this->customer->id.'/preview';
 $this->postJson($url,['items'=>[$this->selection[0],$this->selection[0]]])->assertUnprocessable();
 $items=$this->selection;$items[0]['condition']='invented';
 $this->postJson($url,['items'=>$items])->assertUnprocessable()->assertJsonValidationErrors('items.0.condition');
 $items=$this->selection;$items[0]['warehouse_id']=999999;
 $this->postJson($url,['items'=>$items])->assertUnprocessable()->assertJsonValidationErrors('items.0.warehouse_id');
});
