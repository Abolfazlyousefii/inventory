<?php

use App\Models\{Category,CnyExchangeRate,Product,ProductCnyPricing,ProductVariant,Purchase,Supplier,User};
use App\Services\{CnyPricingService,WarehouseStockService};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);
beforeEach(function(){
    config(['cache.default'=>'array','cny_pricing.enabled'=>true,'cny_pricing.allow_sample'=>true,'cny_pricing.production_mode'=>false, 'navasan.enabled'=>false, 'nobitex.enabled'=>false]);
    $this->withoutVite();$this->actor=User::factory()->create();$this->actor->assignRole(Role::findOrCreate('Owner','web'));$this->actingAs($this->actor);
    $this->supplier=Supplier::create(['name'=>'تأمین‌کننده نمونه']);
    $category=Category::create(['name'=>'چین']);
    $this->product=Product::withoutEvents(fn()=>Product::create(['name'=>'کالای یوانی','sku'=>'CNY-1','code'=>'CNY-1','category_id'=>$category->id,'price'=>1000000,'uniform_sale_price'=>1000000,'is_sellable'=>true]));
    $this->variants=collect();foreach(['کروم','سفید'] as $i=>$name)$this->variants->push(ProductVariant::create(['product_id'=>$this->product->id,'variant_name'=>$name,'variant_code'=>'CNY-'.$i,'variety_code'=>'0000','sell_price'=>1000000,'buy_price'=>800000,'is_active'=>true]));
    $this->rate=CnyExchangeRate::create(['provider'=>'sample','rate_rial'=>400000,'quoted_at'=>now()]);
    $this->payload=['submission_token'=>(string)Str::uuid(),'supplier_id'=>(string)$this->supplier->id,'purchase_origin'=>'china','cny_rate_id'=>$this->rate->id,
        'sale_price_change_confirmed'=>1,'sale_price_change_reason'=>'تأیید مبنای یوانی و قیمت‌گذاری خودکار',
        'items'=>[['product_id'=>$this->product->id,'variant_id'=>$this->variants[0]->id,'quantity'=>2,'buy_cny'=>'۵','cny_margin'=>'30','buy_price'=>1,'sell_price'=>1,'expected_current_sell_price'=>1000000]]];
    $this->payload['items'][0]['product_price_version']=app(\App\Services\UniformPurchasePriceService::class)->version($this->product);
});

it('shows only the latest site synchronization state for each CNY product', function () {
    $baseRevision = [
        'product_id' => $this->product->id,
        'buy_cny_units' => 50000,
        'rate_id' => $this->rate->id,
        'old_price' => 1000000,
        'new_price' => 2000000,
        'policy' => 'margin30-buffer2-ceil1000-v2',
        'reason' => 'rate',
        'approved_by' => $this->actor->id,
        'run_id' => null,
        'created_at' => now(),
        'updated_at' => now(),
    ];
    DB::table('cny_price_revisions')->insert($baseRevision + ['site_sync_status' => 'synced']);
    DB::table('cny_price_revisions')->insert($baseRevision + ['site_sync_status' => 'failed']);

    $this->get(route('admin.cny-pricing.index'))->assertOk()
        ->assertSee('data-site-synced="0"', false)
        ->assertSee('data-site-failed="1"', false);
});

it('uses server prices and stores fixed purchase amounts while enabling uniform yuan pricing',function(){
    $this->payload['uniform_product_prices']=1;
    $version=app(\App\Services\UniformPurchasePriceService::class)->version($this->product);
    foreach($this->payload['items'] as &$row)$row['product_price_version']=$version;unset($row);
    $this->post(route('purchases.store'),$this->payload)->assertSessionHasNoErrors()->assertRedirect(route('purchases.index'));
    $purchase=Purchase::latest('id')->first();$item=$purchase->items()->sole();
    expect($purchase->purchase_origin)->toBe('china')->and((int)$purchase->cny_rate_id)->toBe($this->rate->id)
        ->and((int)$purchase->total_amount)->toBe(4000000)->and((int)$item->buy_price)->toBe(2000000)
        ->and((int)$item->sell_price)->toBe(2920000)->and((int)$item->buy_cny_units)->toBe(50000)
        ->and($this->product->fresh()->uniform_buy_price)->toBe(2000000)
        ->and($this->product->fresh()->uniform_sale_price)->toBe(2920000)
        ->and($this->product->variants()->pluck('sell_price')->unique()->all())->toBe([2920000])
        ->and(ProductCnyPricing::where('product_id',$this->product->id)->sole()->enabled)->toBeTrue()
        ->and(WarehouseStockService::available(WarehouseStockService::centralWarehouseId(),$this->product->id,$this->variants[0]->id))->toBe(2);
    $purchaseRevision = DB::table('cny_price_revisions')->where('product_id', $this->product->id)->latest('id')->first();
    expect($purchaseRevision->run_id)->toBeNull()->and($purchaseRevision->site_sync_status)->toBe('pending');
    $this->get(route('purchases.show',$purchase))->assertOk()->assertSee('خرید از چین')->assertSee('5.0000');
    $this->get(route('purchases.edit',$purchase))->assertOk()->assertSee('purchaseCnyEnabled')->assertSee('5.0000');
});


it('preserves each historical variant CNY basis when one product has mixed saved margins', function () {
    $this->payload['uniform_product_prices'] = 1;
    $version = app(\App\Services\UniformPurchasePriceService::class)->version($this->product);
    foreach ($this->payload['items'] as &$row) $row['product_price_version'] = $version;
    unset($row);
    $this->post(route('purchases.store'), $this->payload)->assertSessionHasNoErrors();

    $purchase = Purchase::latest('id')->firstOrFail();
    $first = $purchase->items()->sole();
    $secondQuote = app(\App\Services\CnyPriceCalculator::class)->calculate('6', $this->rate->rate_rial, '20', app(\App\Services\CnyPricingSettings::class)->formula(app(\App\Services\CnyPricingSettings::class)->current()));
    $second = $purchase->items()->create([
        'product_id' => $this->product->id,
        'product_variant_id' => $this->variants[1]->id,
        'product_name' => $first->product_name,
        'product_code' => $first->product_code,
        'variant_name' => 'سفید',
        'quantity' => 1,
        'buy_cny_units' => $secondQuote['buy_cny_units'],
        'cny_policy' => $secondQuote['policy'],
        'buy_price' => $secondQuote['buy_rial'],
        'sell_price' => $secondQuote['sell_rial'],
        'line_subtotal' => $secondQuote['buy_rial'],
        'discount_type' => null,
        'discount_value' => 0,
        'discount_amount' => 0,
        'line_total' => $secondQuote['buy_rial'],
    ]);

    $payload = ['purchase_origin' => 'china', 'items' => [
        ['id' => $first->id, 'product_id' => $this->product->id, 'variant_id' => $this->variants[0]->id],
        ['id' => $second->id, 'product_id' => $this->product->id, 'variant_id' => $this->variants[1]->id],
    ]];

    $prepared = app(CnyPricingService::class)->prepare($payload, $purchase);
    expect($prepared['items'][0]['buy_cny_units'])->toBe((int) $first->buy_cny_units)
        ->and($prepared['items'][0]['cny_policy'])->toBe($first->cny_policy)
        ->and($prepared['items'][1]['buy_cny_units'])->toBe((int) $second->buy_cny_units)
        ->and($prepared['items'][1]['cny_policy'])->toBe($second->cny_policy)
        ->and($prepared['items'][0]['sell_price'])->toBe((int) $first->sell_price)
        ->and($prepared['items'][1]['sell_price'])->toBe((int) $second->sell_price);

    foreach (['buy_cny' => [null, '', '0', '8'], 'cny_margin' => [null, '', '30foo', '30.001', '25']] as $field => $invalidValues) {
        foreach ($invalidValues as $invalid) {
            $tampered = $payload;
            $tampered['items'][0][$field] = $invalid;
            expect(fn () => app(CnyPricingService::class)->prepare($tampered, $purchase))
                ->toThrow(\Illuminate\Validation\ValidationException::class);
        }
    }

    $matching = $payload;
    $matching['items'][0]['buy_cny'] = '۵٫۰۰۰۰';
    $matching['items'][0]['cny_margin'] = '۳۰';
    expect(app(CnyPricingService::class)->prepare($matching, $purchase)['items'][0]['buy_cny_units'])->toBe(50000);
});

it('compares each rate with the last applied rate and never rewrites purchase or supplier history',function(){
    $this->post(route('purchases.store'),$this->payload)->assertSessionHasNoErrors();
    $purchase=Purchase::latest('id')->first();$snapshot=DB::table('purchase_items')->where('purchase_id',$purchase->id)->first();
    $ledgers=DB::table('supplier_ledgers')->get()->toJson();
    CnyExchangeRate::create(['provider'=>'sample','rate_rial'=>409000,'quoted_at'=>now()]);
    expect(app(CnyPricingService::class)->reprice())->toBe(0)->and($this->product->fresh()->price)->toBe(2920000);
    $rate=CnyExchangeRate::create(['provider'=>'sample','rate_rial'=>410000,'quoted_at'=>now()]);
    expect(app(CnyPricingService::class)->reprice())->toBe(1)->and($this->product->fresh()->price)->toBe(2990000)
        ->and($this->product->fresh()->uniform_buy_price)->toBe(2000000)
        ->and(app(CnyPricingService::class)->reprice())->toBe(0)
        ->and(ProductCnyPricing::where('product_id',$this->product->id)->value('applied_rate_id'))->toBe($rate->id)
        ->and(DB::table('purchase_items')->where('purchase_id',$purchase->id)->first())->toEqual($snapshot)
        ->and(DB::table('supplier_ledgers')->get()->toJson())->toBe($ledgers);
    CnyExchangeRate::create(['provider'=>'sample','rate_rial'=>390000,'quoted_at'=>now()]);
    expect(app(CnyPricingService::class)->reprice())->toBe(1)->and($this->product->fresh()->price)->toBe(2850000);
});

it('rejects stale rates, conflicting product bases and missing approval without any purchase or stock write',function($case){
    if($case==='stale')$this->rate->update(['quoted_at'=>now()->subMinutes((int) config('cny_pricing.max_rate_age_minutes') + 2)]);
    if($case==='approval')$this->payload['sale_price_change_confirmed']=0;
    if($case==='conflict'){$row=$this->payload['items'][0];$row['variant_id']=$this->variants[1]->id;$row['buy_cny']='6';$this->payload['items'][]=$row;}
    if($case==='catalog')$this->payload['items'][0]['expected_current_sell_price']=123;
    $this->post(route('purchases.store'),$this->payload)->assertSessionHasErrors();
    expect(Purchase::count())->toBe(0)->and(ProductCnyPricing::count())->toBe(0)->and($this->product->fresh()->price)->toBe(1000000);
})->with(['stale','approval','conflict','catalog']);

it('does not enable sample rates outside the explicitly allowed sample mode',function(){
    config(['cny_pricing.allow_sample'=>false]);
    $this->post(route('purchases.store'),$this->payload)->assertSessionHasErrors();
    expect(Purchase::count())->toBe(0);
});

it('does not allow sample purchase pricing when live Navasan fetching is enabled', function () {
    config(['navasan.enabled' => true]);
    $this->post(route('purchases.store'), $this->payload)->assertSessionHasErrors();
    expect(Purchase::count())->toBe(0)->and(ProductCnyPricing::count())->toBe(0);
});

it('does not allow sample purchase pricing when the live Nobitex source is enabled', function () {
    config(['nobitex.enabled' => true]);
    $this->post(route('purchases.store'), $this->payload)->assertSessionHasErrors();
    expect(Purchase::count())->toBe(0)->and(ProductCnyPricing::count())->toBe(0);
});

it('requires approval to switch an active yuan product back to fixed prices even when the selling price is unchanged',function(){
    $this->post(route('purchases.store'),$this->payload)->assertSessionHasNoErrors();
    $fixed=$this->payload;$fixed['purchase_origin']='domestic';$fixed['submission_token']=(string)Str::uuid();$fixed['sale_price_change_confirmed']=0;
    $fixed['items'][0]['buy_price']=2000000;$fixed['items'][0]['sell_price']=2920000;$fixed['items'][0]['expected_current_sell_price']=2920000;
    $this->post(route('purchases.store'),$fixed)->assertSessionHasErrors('sale_price_change_confirmed');
    expect(ProductCnyPricing::where('product_id',$this->product->id)->sole()->enabled)->toBeTrue();
    $fixed['sale_price_change_confirmed']=1;$fixed['submission_token']=(string)Str::uuid();
    $this->post(route('purchases.store'),$fixed)->assertSessionHasNoErrors();
    CnyExchangeRate::create(['provider'=>'sample','rate_rial'=>410000,'quoted_at'=>now()]);
    expect(app(CnyPricingService::class)->reprice())->toBe(0)->and($this->product->fresh()->price)->toBe(2920000);
});

it('requires the existing price-change permission even when purchase creation is allowed',function(){
    $user=User::factory()->create();
    $user->permissions()->attach(DB::table('permissions')->where('key','page.warehouse.purchases')->value('id'));
    $this->actingAs($user)->get(route('purchases.create'))->assertOk();
    $this->post(route('purchases.store'),$this->payload)->assertForbidden();
    expect(Purchase::count())->toBe(0)->and(ProductCnyPricing::count())->toBe(0);
});

it('edits historical quantities using the stored yuan rate and keeps automatic pricing unchanged',function(){
    $this->post(route('purchases.store'),$this->payload)->assertSessionHasNoErrors();
    $purchase=Purchase::latest('id')->first();$item=$purchase->items()->sole();
    CnyExchangeRate::create(['provider'=>'sample','rate_rial'=>410000,'quoted_at'=>now()]);app(CnyPricingService::class)->reprice();
    $data=$this->payload;$data['submission_token']=(string)Str::uuid();$data['items'][0]['id']=$item->id;$data['items'][0]['quantity']=3;
    $this->put(route('purchases.update',$purchase),$data)->assertSessionHasNoErrors();
    expect($this->product->fresh()->price)->toBe(2990000)->and((int)$item->fresh()->buy_price)->toBe(2000000)
        ->and((int)$item->fresh()->sell_price)->toBe(2920000)->and((int)$purchase->fresh()->total_amount)->toBe(6000000)
        ->and(ProductCnyPricing::where('product_id',$this->product->id)->sole()->enabled)->toBeTrue();
});

it('preserves the historical CNY basis when both fields are omitted from a quantity-only edit', function () {
    $this->post(route('purchases.store'), $this->payload)->assertSessionHasNoErrors();
    $purchase = Purchase::latest('id')->firstOrFail();
    $item = $purchase->items()->sole();
    $edited = $this->payload;
    $edited['submission_token'] = (string) Str::uuid();
    $edited['items'][0]['id'] = $item->id;
    $edited['items'][0]['quantity'] = 3;
    unset($edited['items'][0]['buy_cny'], $edited['items'][0]['cny_margin']);
    $this->put(route('purchases.update', $purchase), $edited)->assertSessionHasNoErrors();
    expect((int)$item->fresh()->buy_cny_units)->toBe(50000)
        ->and($item->fresh()->cny_policy)->toBe('margin30-buffer2-ceil1000-v2')
        ->and((int)$item->fresh()->buy_price)->toBe(2000000)
        ->and((int)$item->fresh()->sell_price)->toBe(2920000)
        ->and((int)$purchase->fresh()->total_amount)->toBe(6000000)
        ->and($this->product->fresh()->price)->toBe(2920000);
});

it('pauses automatic pricing before a manual price document can be overwritten',function(){
    $this->post(route('purchases.store'),$this->payload)->assertSessionHasNoErrors();
    $service=app(\App\Services\PriceChangeService::class);
    $payload=['category_id'=>$this->product->category_id,'uniform_pricing'=>true,'product_id'=>$this->product->id,'change_type'=>\App\Models\PriceChangeDocument::CHANGE_SET_FIXED_PRICE,'change_value'=>3100000,'rounding_mode'=>'none'];
    $document=$service->storeDraft($payload,$service->buildPreview($payload));
    $service->applyDocument($document,$this->actor);
    CnyExchangeRate::create(['provider'=>'sample','rate_rial'=>410000,'quoted_at'=>now()]);
    expect(app(CnyPricingService::class)->reprice())->toBe(0)->and($this->product->fresh()->price)->toBe(3100000)
        ->and(ProductCnyPricing::where('product_id',$this->product->id)->sole()->enabled)->toBeFalse();
});

it('preserves the last valid price when the latest quote is unsafe',function($kind){
    $this->post(route('purchases.store'),$this->payload)->assertSessionHasNoErrors();
    if($kind==='stale')$this->rate->update(['quoted_at'=>now()->subMinutes((int) config('cny_pricing.max_rate_age_minutes') + 2)]);
    else CnyExchangeRate::create(['provider'=>'sample','rate_rial'=>$kind==='zero'?0:410000,'quoted_at'=>$kind==='future'?now()->addDay():now()]);
    expect(fn()=>app(CnyPricingService::class)->reprice())->toThrow(\Illuminate\Validation\ValidationException::class);
    expect($this->product->fresh()->price)->toBe(2920000)->and(DB::table('cny_price_revisions')->count())->toBe(1);
})->with(['stale','zero','future']);

it('refuses stale catalog versions even when uniform pricing was disabled by a tampered request',function(){
    $this->payload['uniform_product_prices']=0;
    $this->payload['items'][0]['product_price_version']=str_repeat('0',64);
    $this->post(route('purchases.store'),$this->payload)->assertSessionHasErrors();
    expect(Purchase::count())->toBe(0)->and(ProductCnyPricing::count())->toBe(0)
        ->and($this->product->fresh()->price)->toBe(1000000);
});

it('never accepts sample rates in explicit production mode even if APP_ENV is local',function(){
    config(['cny_pricing.production_mode'=>true]);
    $this->post(route('purchases.store'),$this->payload)->assertSessionHasErrors();
    expect(Purchase::count())->toBe(0);
});

it('upgrades legacy v1 automatic pricing policy only when a new price revision is applied', function () {
    $this->post(route('purchases.store'), $this->payload)->assertSessionHasNoErrors();
    $policy=ProductCnyPricing::where('product_id', $this->product->id)->sole();
    $policy->update(['policy' => 'margin30-buffer2-round1000-v1']);
    $purchase=Purchase::latest('id')->first();
    $historicalSale=$purchase->items()->sole()->sell_price;
    CnyExchangeRate::create(['provider' => 'sample', 'rate_rial' => 410000, 'quoted_at' => now()]);
    expect(app(CnyPricingService::class)->reprice())->toBe(1)
        ->and($policy->fresh()->policy)->toBe(\App\Services\CnyPriceCalculator::POLICY)
        ->and($purchase->items()->sole()->sell_price)->toBe($historicalSale);
});


it('reprices only opted-in yuan products and preserves domestic and paused catalog prices', function () {
    $this->post(route('purchases.store'), $this->payload)->assertSessionHasNoErrors();
    $domestic=Product::withoutEvents(fn()=>Product::create(['name'=>'کالای تومانی','sku'=>'DOM-1','code'=>'DOM-1','category_id'=>$this->product->category_id,'price'=>7654321,'uniform_sale_price'=>7654321,'is_sellable'=>true]));
    $domesticVariant=ProductVariant::create(['product_id'=>$domestic->id,'variant_name'=>'مدل داخلی','variant_code'=>'DOM-V','variety_code'=>'0000','sell_price'=>7654321,'buy_price'=>3000000,'is_active'=>true]);
    $paused=Product::withoutEvents(fn()=>Product::create(['name'=>'یوانی متوقف','sku'=>'PAUSED-1','code'=>'PAUSED-1','category_id'=>$this->product->category_id,'price'=>9876543,'uniform_sale_price'=>9876543,'is_sellable'=>true]));
    ProductCnyPricing::create(['product_id'=>$paused->id,'buy_cny_units'=>50000,'enabled'=>false,'applied_rate_id'=>$this->rate->id,'approved_by'=>$this->actor->id,'policy'=>\App\Services\CnyPriceCalculator::POLICY]);
    $domesticBefore=$domestic->fresh()->getAttributes();$variantBefore=$domesticVariant->fresh()->getAttributes();$pausedBefore=$paused->fresh()->getAttributes();
    $historical=DB::table('purchase_items')->get()->toJson();$supplier=DB::table('supplier_ledgers')->get()->toJson();$stock=DB::table('warehouse_stocks')->get()->toJson();
    CnyExchangeRate::create(['provider'=>'sample','rate_rial'=>410000,'quoted_at'=>now()]);
    $catalog=DB::table('products')->get()->toJson();$revisions=DB::table('cny_price_revisions')->count();
    $this->artisan('cny:reprice --dry-run')->expectsOutput('Eligible yuan products (no changes): 1')->assertSuccessful();
    expect(DB::table('products')->get()->toJson())->toBe($catalog)->and(DB::table('cny_price_revisions')->count())->toBe($revisions);
    expect(app(CnyPricingService::class)->reprice())->toBe(1)
        ->and($this->product->fresh()->price)->toBe(2990000)
        ->and($domestic->fresh()->getAttributes())->toBe($domesticBefore)
        ->and($domesticVariant->fresh()->getAttributes())->toBe($variantBefore)
        ->and($paused->fresh()->getAttributes())->toBe($pausedBefore)
        ->and(DB::table('purchase_items')->get()->toJson())->toBe($historical)
        ->and(DB::table('supplier_ledgers')->get()->toJson())->toBe($supplier)
        ->and(DB::table('warehouse_stocks')->get()->toJson())->toBe($stock);
});

it('uses the entered percentage for the purchase, the stored policy, and subsequent currency repricing', function () {
    $this->payload['items'][0]['cny_margin'] = '20';
    $this->post(route('purchases.store'), $this->payload)->assertSessionHasNoErrors();
    $item = Purchase::latest('id')->first()->items()->sole();
    $policy = ProductCnyPricing::where('product_id', $this->product->id)->sole();
    expect($item->buy_price)->toBe(2000000)->and($item->sell_price)->toBe(2550000)
        ->and($item->cny_policy)->toBe('margin20-buffer2-ceil1000-v2')
        ->and($policy->policy)->toBe('margin20-buffer2-ceil1000-v2');
    CnyExchangeRate::create(['provider'=>'sample','rate_rial'=>410000,'quoted_at'=>now()]);
    expect(app(CnyPricingService::class)->reprice())->toBe(1)
        ->and($this->product->fresh()->price)->toBe(2620000)
        ->and($policy->fresh()->policy)->toBe('margin20-buffer2-ceil1000-v2')
        ->and($item->fresh()->sell_price)->toBe(2550000);
});

it('rejects missing, zero, negative, and invalid yuan profit margins without saving a purchase', function () {
    foreach (['', '0', '-0', '-0.01', '-20', '100', '99.01', 'invalid', '20.123'] as $percent) {
        $this->payload['submission_token'] = (string) Str::uuid();
        $this->payload['items'][0]['cny_margin'] = $percent;
        $this->post(route('purchases.store'), $this->payload)->assertSessionHasErrors('cny_pricing');
        expect(Purchase::count())->toBe(0)->and(ProductCnyPricing::count())->toBe(0);
    }
});

it('rejects different margins on variants of the same product', function () {
    $second = $this->payload['items'][0];
    $second['variant_id'] = $this->variants[1]->id;
    $second['cny_margin'] = '15';
    $this->payload['items'][] = $second;
    $this->post(route('purchases.store'), $this->payload)->assertSessionHasErrors('cny_pricing');
    expect(Purchase::count())->toBe(0);
});

it('edits yuan base and positive margin using the original rate without overwriting the live catalog', function () {
    $this->post(route('purchases.store'), $this->payload)->assertSessionHasNoErrors();
    $purchase = Purchase::latest('id')->first();
    $originalItem = $purchase->items()->sole();
    CnyExchangeRate::create(['provider' => 'sample', 'rate_rial' => 410000, 'quoted_at' => now()]);
    app(CnyPricingService::class)->reprice();
    $livePrice = $this->product->fresh()->price;
    $activePolicy = ProductCnyPricing::where('product_id', $this->product->id)->sole()->policy;

    $edited = $this->payload;
    $edited['submission_token'] = (string) Str::uuid();
    $edited['items'][0]['id'] = $originalItem->id;
    $edited['items'][0]['buy_cny'] = '8';
    $edited['items'][0]['cny_margin'] = '20';
    $this->put(route('purchases.update', $purchase), $edited)->assertSessionHasNoErrors();

    $updated = $originalItem->fresh();
    expect((int) $updated->buy_cny_units)->toBe(80000)
        ->and($updated->cny_policy)->toBe('margin20-buffer2-ceil1000-v2')
        ->and((int) $updated->buy_price)->toBe(3200000)
        ->and((int) $updated->sell_price)->toBe(4080000)
        ->and((int) $purchase->fresh()->total_amount)->toBe(6400000)
        ->and((int) $purchase->fresh()->cny_rate_id)->toBe($this->rate->id)
        ->and((int) $this->product->fresh()->price)->toBe((int) $livePrice)
        ->and(ProductCnyPricing::where('product_id', $this->product->id)->sole()->policy)->toBe($activePolicy);
    $this->get(route('purchases.edit', $purchase))->assertOk()->assertSee('8.0000')->assertSee('20');
});

it('rejects invalid margin edits without modifying the stored yuan purchase', function () {
    $this->post(route('purchases.store'), $this->payload)->assertSessionHasNoErrors();
    $purchase = Purchase::latest('id')->first();
    $item = $purchase->items()->sole();
    foreach (['0', '-10', '100', '', null] as $invalid) {
        $edited = $this->payload;
        $edited['submission_token'] = (string) Str::uuid();
        $edited['items'][0]['id'] = $item->id;
        $edited['items'][0]['cny_margin'] = $invalid;
        $this->put(route('purchases.update', $purchase), $edited)->assertSessionHasErrors('cny_pricing');
        expect($item->fresh()->cny_policy)->toBe('margin30-buffer2-ceil1000-v2')
            ->and((int) $item->fresh()->buy_cny_units)->toBe(50000);
    }
});

it('rejects an explicitly cleared yuan amount without restoring the old amount', function () {
    $this->post(route('purchases.store'), $this->payload)->assertSessionHasNoErrors();
    $purchase = Purchase::latest('id')->first();
    $item = $purchase->items()->sole();
    $originalItem = $item->getAttributes();
    $originalPurchase = $purchase->getAttributes();
    $originalLedger = DB::table('supplier_ledgers')->get()->toJson();
    $originalStock = DB::table('warehouse_stocks')->get()->toJson();
    $originalPrice = $this->product->fresh()->price;
    foreach (['', null, ' ', '0', '-1', 'abc', '5.12345'] as $invalid) {
        $edited = $this->payload;
        $edited['submission_token'] = (string) Str::uuid();
        $edited['items'][0]['id'] = $item->id;
        $edited['items'][0]['buy_cny'] = $invalid;
        $this->put(route('purchases.update', $purchase), $edited)->assertSessionHasErrors('cny_pricing');
        expect($item->fresh()->getAttributes())->toEqual($originalItem)
            ->and($purchase->fresh()->getAttributes())->toEqual($originalPurchase)
            ->and(DB::table('supplier_ledgers')->get()->toJson())->toBe($originalLedger)
            ->and(DB::table('warehouse_stocks')->get()->toJson())->toBe($originalStock)
            ->and($this->product->fresh()->price)->toBe($originalPrice);
    }
});

it('requires approval before a yuan edit changes the recorded selling price', function () {
    $this->post(route('purchases.store'), $this->payload)->assertSessionHasNoErrors();
    $purchase = Purchase::latest('id')->first();
    $item = $purchase->items()->sole();
    $edited = $this->payload;
    $edited['submission_token'] = (string) Str::uuid();
    $edited['items'][0]['id'] = $item->id;
    $edited['items'][0]['cny_margin'] = '20';
    $edited['sale_price_change_confirmed'] = 0;
    $this->put(route('purchases.update', $purchase), $edited)->assertSessionHasErrors('cny_pricing');
    expect($item->fresh()->cny_policy)->toBe('margin30-buffer2-ceil1000-v2')
        ->and((int) $item->fresh()->sell_price)->toBe(2920000);
});

/** Form payload uses the same public Toman/Jalali boundary as the management page. */
function cnyDynamicSettingsPayload(array $overrides=[]): array
{
    $settings=app(\App\Services\CnyPricingSettings::class)->current();
    return array_replace([
        'version'=>$settings['version'], 'buffer_percent'=>(string)($settings['buffer_bp']/100),
        'default_margin'=>$settings['default_margin'], 'rounding_mode'=>$settings['rounding_mode'],
        'rounding_step_toman'=>intdiv($settings['rounding_step_rial'],10), 'threshold_toman'=>intdiv($settings['threshold_rial'],10),
        'auto_fetch'=>0,'auto_apply'=>1,'max_rate_age_minutes'=>$settings['max_rate_age_minutes'],
        'max_quote_age_minutes'=>$settings['max_quote_age_minutes'],'max_fx_age_hours'=>$settings['max_fx_age_hours'],
        'max_spread_percent'=>$settings['max_spread_percent'],'max_change_percent'=>$settings['max_change_percent'],
        'slots'=>array_map(fn($slot)=>array_replace($slot,['enabled'=>(int)$slot['enabled']]),$settings['slots']),
        'exceptions'=>array_map(fn($exception)=>array_replace($exception,['date'=>\App\Support\JalaliDate::date(\Carbon\Carbon::parse($exception['date'],'Asia/Tehran')),'enabled'=>(int)$exception['enabled']]),$settings['exceptions']),
    ],$overrides);
}

it('previews a new formula without writes then applies it automatically at the same rate only once',function(){
    $this->post(route('purchases.store'),$this->payload)->assertSessionHasNoErrors();
    $purchaseItem=Purchase::latest('id')->first()->items()->sole()->getAttributes();
    $input=cnyDynamicSettingsPayload(['buffer_percent'=>'4']);
    $preview=$this->postJson(route('admin.cny-pricing.preview'),$input)->assertOk()->assertJsonPath('count',1)->assertJsonPath('samples.0.new_rial',2980000);
    expect($this->product->fresh()->price)->toBe(2920000)->and(DB::table('cny_price_revisions')->count())->toBe(1);
    $this->post(route('admin.cny-pricing.update'),$input+['preview_token'=>$preview->json('preview_token')])->assertSessionHasNoErrors();
    $runner=app(\App\Services\CnyPricingRunner::class); $tick=\Carbon\CarbonImmutable::now('Asia/Tehran')->setTime(10,1);
    $runner->tick($tick); $runner->tick($tick->addMinute());
    expect($this->product->fresh()->price)->toBe(2980000)->and(DB::table('cny_price_revisions')->count())->toBe(2)
        ->and(Purchase::latest('id')->first()->items()->sole()->getAttributes())->toEqual($purchaseItem);
});

it('defers a formula while global apply is stopped and resumes with the preserved custom margin',function(){
    $this->payload['items'][0]['cny_margin']='20';
    $this->post(route('purchases.store'),$this->payload)->assertSessionHasNoErrors();
    $service=app(\App\Services\CnyPricingSettings::class); $runner=app(\App\Services\CnyPricingRunner::class);
    $tick=\Carbon\CarbonImmutable::now('Asia/Tehran')->setTime(10,1);
    $service->save(cnyDynamicSettingsPayload(['buffer_percent'=>'4','auto_apply'=>0]),$this->actor->id);
    $runner->tick($tick);
    expect($this->product->fresh()->price)->toBe(2550000)->and($runner->pending($service->current()))->toBe(1);
    $service->save(cnyDynamicSettingsPayload(['default_margin'=>'45']),$this->actor->id);
    $runner->tick($tick->addMinute());
    expect($this->product->fresh()->price)->toBe(2600000)->and($runner->pending($service->current()))->toBe(0)
        ->and(app(\App\Services\CnyPriceCalculator::class)->marginFromPolicy(ProductCnyPricing::sole()->policy))->toBe('20');
});

it('does not reprice for a default-margin-only edit and rejects an old manual preview version',function(){
    $this->post(route('purchases.store'),$this->payload)->assertSessionHasNoErrors();
    $service=app(\App\Services\CnyPricingSettings::class);
    $service->save(cnyDynamicSettingsPayload(['default_margin'=>'45']),$this->actor->id);
    app(\App\Services\CnyPricingRunner::class)->tick(\Carbon\CarbonImmutable::now('Asia/Tehran')->setTime(10,1));
    expect($this->product->fresh()->price)->toBe(2920000)->and(DB::table('cny_price_revisions')->count())->toBe(1);
    expect(fn()=>app(CnyPricingService::class)->reprice(false,$this->rate->id,$this->actor->id,0))->toThrow(\Illuminate\Validation\ValidationException::class);
});

it('overrides a single Tehran slot on one Jalali date and deduplicates a scheduled minute',function(){
    $service=app(\App\Services\CnyPricingSettings::class); $runner=app(\App\Services\CnyPricingRunner::class);
    $noon=\Carbon\CarbonImmutable::now('Asia/Tehran')->addDay()->setTime(12,0);
    $input=cnyDynamicSettingsPayload(); $slot=collect($input['slots'])->firstWhere('time','12:00');
    $input['exceptions']=[['slot_id'=>$slot['id'],'date'=>\App\Support\JalaliDate::date($noon),'enabled'=>0]];
    $service->save($input,$this->actor->id); $settings=$service->current();
    expect($service->due($settings,$noon))->toBeNull()->and($service->due($settings,$noon->addDay())['id'])->toBe($slot['id']);
    $runner->tick($noon); $runner->tick($noon->addDay()); $runner->tick($noon->addDay());
    expect(DB::table('cny_pricing_runs')->where('reason','scheduled')->count())->toBe(1);
});

it('denies ordinary users and accepts direct pricing settings permission without a broad role',function(){
    $user=User::factory()->create(); $this->actingAs($user);
    $input=cnyDynamicSettingsPayload(['buffer_percent'=>'4']);
    $this->get(route('admin.cny-pricing.index'))->assertForbidden();
    $this->postJson(route('admin.cny-pricing.preview'),$input)->assertForbidden();
    $this->post(route('admin.cny-pricing.update'),$input)->assertForbidden();
    expect(DB::table('cny_pricing_settings')->count())->toBe(0);
    \App\Support\PermissionCatalog::syncToDatabase();
    $user->permissions()->attach(DB::table('permissions')->where('key','page.settings.cny_pricing')->value('id'));
    $this->actingAs($user->fresh())->get(route('admin.cny-pricing.index'))
        ->assertOk()
        ->assertSee('قیمت‌گذاری یوآنی')
        ->assertSee('وضعیت اجرای خودکار')
        ->assertSee('پیش‌نمایش و فعال‌سازی')
        ->assertSee('09:00')
        ->assertSee('12:00')
        ->assertSee('17:00');
    $this->postJson(route('admin.cny-pricing.preview'),$input)->assertOk();
});
