<?php

namespace Tests\Feature;

use App\Http\Controllers\VoucherSalesReturnController;
use App\Models\Warehouse;
use App\Models\Customer;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Services\Commissions\CommissionReturnSyncOutboxService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Http;
use App\Models\CustomerLedger;
use App\Models\SalesReturnCorrection;
use App\Models\SalesReturnDocument;
use App\Models\StockMovement;
use App\Models\User;
use App\Models\WarehouseStock;
use App\Services\SalesReturnCorrectionService;
use App\Services\SalesReturnReportService;
use App\Support\InboundReviewVersion;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;

class FinalizedCentralSalesReturnLockTest extends \Tests\TestCase
{
    public function test_historical_missing_return_stock_is_red_and_repair_is_idempotent_without_financial_or_central_changes(): void
    {
        $doc = $this->document(false);
        $service = app(\App\Services\SalesReturnStockRepairService::class);
        $this->assertFalse(app(SalesReturnReportService::class)->appliedHealthCheck($doc)['checks']['stock_movements_complete']);
        $ledgers = CustomerLedger::orderBy('id')->get()->toJson();
        WarehouseStock::create(['warehouse_id'=>1,'product_id'=>1,'product_variant_id'=>1,'quantity'=>17]);
        $central = WarehouseStock::where('warehouse_id',1)->first()->toJson();
        $plan = $service->preview($doc);
        $this->assertSame(2,$plan['lines'][0]['quantity']);
        $result = $service->repair($doc,$plan['version'],1);
        $this->assertCount(1,$result['written']);
        $this->assertSame(2,(int)WarehouseStock::where('warehouse_id',2)->value('quantity'));
        $this->assertSame($ledgers,CustomerLedger::orderBy('id')->get()->toJson());
        $this->assertSame($central,WarehouseStock::where('warehouse_id',1)->first()->toJson());
        $this->assertTrue(app(SalesReturnReportService::class)->appliedHealthCheck($doc->fresh('items'))['ok']);
        $next = $service->preview($doc->fresh());
        $this->assertSame([],$service->repair($doc,$next['version'],1)['written']);
        $this->assertDatabaseCount('stock_movements',1);
    }

    public function test_repair_only_adds_missing_quantity_and_rejects_stale_preview(): void
    {
        $doc=$this->document(false);
        WarehouseStock::create(['warehouse_id'=>2,'product_id'=>1,'product_variant_id'=>1,'quantity'=>5]);
        StockMovement::create(['warehouse_id'=>2,'product_id'=>1,'product_variant_id'=>1,'type'=>'in','reason'=>'return','quantity'=>1,'reference_type'=>\App\Models\SalesReturnDocumentItem::class,'reference_id'=>$doc->items->first()->id]);
        $service=app(\App\Services\SalesReturnStockRepairService::class);$plan=$service->preview($doc);
        $this->assertSame(1,$plan['lines'][0]['quantity']);
        WarehouseStock::where('warehouse_id',2)->update(['quantity'=>6]);
        try{$service->repair($doc,$plan['version'],1);$this->fail('Stale plan accepted');}catch(ValidationException $e){$this->assertArrayHasKey('version',$e->errors());}
        $this->assertDatabaseCount('stock_movements',1);
        $plan=$service->preview($doc->fresh());$service->repair($doc,$plan['version'],1);
        $this->assertSame(7,(int)WarehouseStock::where('warehouse_id',2)->value('quantity'));
    }

    public function test_later_returns_stocktake_blocks_automatic_repair_and_audit_failure_rolls_back(): void
    {
        $doc=$this->document(false);$service=app(\App\Services\SalesReturnStockRepairService::class);
        StockMovement::create(['warehouse_id'=>2,'product_id'=>1,'product_variant_id'=>1,'type'=>'in','reason'=>'adjustment','quantity'=>1,'created_at'=>now()->addMinute()]);
        $plan=$service->preview($doc);$this->assertSame([],$plan['lines']);$this->assertCount(1,$plan['skipped']);
        StockMovement::query()->delete();
        \App\Models\ActivityLog::creating(fn()=>throw new \RuntimeException('audit failed'));
        try{$plan=$service->preview($doc->fresh());$service->repair($doc,$plan['version'],1);$this->fail('Audit failure ignored');}catch(\RuntimeException $e){$this->assertSame('audit failed',$e->getMessage());}finally{\App\Models\ActivityLog::flushEventListeners();}
        $this->assertDatabaseCount('stock_movements',0);$this->assertDatabaseCount('warehouse_stocks',0);$this->assertDatabaseCount('customer_ledgers',1);
    }

    protected function setUp(): void
    {
        parent::setUp();
        \Illuminate\Support\Facades\File::ensureDirectoryExists(storage_path('app/purchase-returns-20261011'));
        Http::fake();
        Schema::create('site_stock_sync_outbox', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('product_id');
            $table->unsignedBigInteger('variant_id')->default(0);
            $table->string('origin', 16)->default('inventory');
            $table->dateTime('created_at');
            $table->dateTime('available_at');
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->string('claimed_by', 36)->nullable();
            $table->dateTime('locked_until')->nullable();
            $table->string('last_error', 500)->nullable();
            $table->index(
                ['available_at', 'id'],
                'site_stock_outbox_due_idx'
            );
        });
        $models = ['SalesReturnDocument', 'SalesReturnDocumentItem', 'SalesReturnDocumentRevision', 'WarehouseInboundReceipt', 'WarehouseInboundReceiptItem', 'Customer', 'CustomerLedger', 'ActivityLog', 'StockMovement', 'Warehouse', 'WarehouseStock', 'Product', 'ProductVariant', 'Category', 'Invoice', 'InvoiceItem', 'WarehouseTransfer', 'WarehouseTransferItem', 'Color', 'ModelList', 'User'];
        foreach ($models as $name) {
            $class = 'App\\Models\\'.$name;
            $m = new $class;
            $table = $m->getTable();
            if (Schema::hasTable($table)) {
                continue;
            }$fields = array_unique(array_merge($m->getFillable(), ['created_at', 'updated_at', 'deleted_at']));
            Schema::create($table, function (Blueprint $t) use ($fields) {
                $t->id();
                foreach ($fields as $f) {
                    if ($f !== 'id') {
                        $t->text($f)->nullable();
                    }
                }
            });
        }
        Schema::create('document_sequences', function (Blueprint $t) {
            $t->id();
            $t->string('type')->unique();
            $t->integer('last_number')->default(0);
            $t->timestamps();
        });
        $this->mock(CommissionReturnSyncOutboxService::class, fn ($m) => $m->shouldReceive('stage')->andReturnNull());
        Warehouse::create(['id' => 1, 'name' => 'انبار مرکزی', 'type' => 'central', 'is_active' => true]);
        Warehouse::create(['id' => 2, 'name' => 'مرجوعی', 'type' => 'return', 'is_active' => true]);
        Customer::create(['name' => 'مشتری نمونه', 'mobile' => '09121111111', 'opening_balance' => 0]);
        $p = Product::create(['name' => 'کالای نمونه', 'stock' => 0, 'reserved' => 0]);
        ProductVariant::create(['product_id' => $p->id, 'variant_name' => 'مشکی', 'variant_code' => '123', 'stock' => 0, 'reserved' => 0]);
        (require database_path('migrations/2026_10_13_160000_create_sales_return_corrections_table.php'))->up();
        foreach ([1, 2, 3] as $id) {
            User::create(['id' => $id, 'name' => 'Reviewer '.$id, 'password' => 'test']);
        }
    }
    private function document(bool $central = true): SalesReturnDocument
    {
        $warehouse = $central ? 1 : 2;
        $document = SalesReturnDocument::create([
            'document_number' => 'LOCK-1',
            'source_type' => 'sazeh_hesab',
            'status' => 'applied',
            'customer_id' => 1,
            'external_invoice_number' => 'REF-1',
            'default_destination_warehouse_id' => $warehouse,
            'total_quantity' => 2,
            'items_count' => 1,
            'total_refund_amount' => 200,
            'return_reason' => 'other',
        ]);
        $document->items()->create([
            'item_source' => 'existing_product',
            'product_id' => 1,
            'product_variant_id' => 1,
            'product_name_snapshot' => 'کالا',
            'return_quantity' => 2,
            'refund_unit_price' => 100,
            'refund_amount' => 200,
            'destination_warehouse_id' => $warehouse,
            'item_condition' => $central ? 'healthy' : 'damaged',
            'sort_order' => 1,
        ]);
        CustomerLedger::create([
            'customer_id' => 1, 'reference_type' => SalesReturnDocument::class,
            'reference_id' => $document->id, 'type' => 'credit', 'amount' => 200,
        ]);
        if ($central) {
            WarehouseStock::create([
                'warehouse_id' => 1, 'product_id' => 1,
                'product_variant_id' => 1, 'quantity' => 2,
            ]);
            StockMovement::create([
                'product_id' => 1, 'product_variant_id' => 1,
                'warehouse_id' => 1, 'user_id' => 2,
                'type' => 'in', 'reason' => 'return',
                'quantity' => 2, 'stock_before' => 0, 'stock_after' => 2,
                'reference_type' => SalesReturnDocument::class,
                'reference_id' => $document->id,
            ]);
        }

        return $document->fresh('items');
    }

    private function payload(SalesReturnDocument $document, int $quantity = 1): array
    {
        $warehouse = (int) $document->items->first()->destination_warehouse_id;

        return [
            'document_version' => InboundReviewVersion::token($document),
            'source_type' => 'sazeh_hesab',
            'customer_id' => 1,
            'external_invoice_number' => 'REF-1',
            'return_reason' => 'other',
            'default_destination_warehouse_id' => $warehouse,
            'items' => [[
                'item_source' => 'existing_product',
                'product_variant_id' => 1,
                'return_quantity' => $quantity,
                'refund_unit_price' => 100,
                'destination_warehouse_id' => $warehouse,
                'item_condition' => $warehouse === 1 ? 'healthy' : 'damaged',
            ]],
        ];
    }

    private function assertDenied(callable $operation): void
    {
        try {
            $operation();
            $this->fail('Confirmed central return was modified.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('document', $exception->errors());
            $this->assertStringContainsString('نهایی', $exception->errors()['document'][0]);
        }
    }

    public function test_confirmed_central_cannot_be_directly_edited_even_with_warehouse_mode(): void
    {
        $document = $this->document();
        $this->assertDenied(fn () => app(SalesReturnCorrectionService::class)->updateDirect(
            $document, $this->payload($document), 2, 'اصلاح پس از دریافت', true
        ));
        $this->assertSame(2, (int) WarehouseStock::first()->quantity);
        $this->assertSame(200, (int) $document->fresh()->total_refund_amount);
        $this->assertSame(1, StockMovement::count());
        $this->assertSame(1, CustomerLedger::count());
        $this->assertSame(0, SalesReturnCorrection::count());
    }

    public function test_confirmed_central_cannot_be_voided_even_with_warehouse_mode(): void
    {
        $document = $this->document();
        $this->assertDenied(fn () => app(SalesReturnCorrectionService::class)->voidDirect(
            $document, 2, 'ابطال پس از دریافت', InboundReviewVersion::token($document), true
        ));
        $this->assertSame('applied', $document->fresh()->status);
        $this->assertSame(2, (int) WarehouseStock::first()->quantity);
        $this->assertSame(1, StockMovement::count());
        $this->assertSame(1, CustomerLedger::count());
    }

    public function test_confirmed_central_cannot_accept_new_correction_request(): void
    {
        $document = $this->document();
        $this->assertDenied(fn () => app(SalesReturnCorrectionService::class)->request(
            $document, $this->payload($document), 1, 'درخواست تغییر'
        ));
        $this->assertSame(0, SalesReturnCorrection::count());
    }

    public function test_admin_sees_locked_list_row_without_edit_and_void_actions(): void
    {
        $document = $this->document();
        $admin = \Mockery::mock(User::class)->makePartial();
        $admin->id = 3;
        $admin->shouldReceive('isAdministrator')->andReturn(true);
        auth()->setUser($admin);

        $row = app(SalesReturnReportService::class)->normalizeNewRow($document);
        $this->assertFalse($row['can_edit']);
        $this->assertFalse($row['can_cancel']);
        $this->assertTrue($row['is_locked']);
        $this->assertStringContainsString('نهایی', $row['status_label']);

        $html = view('vouchers.return-from-sale.partials.index-results', ['returnRows' => collect([$row])])->render();
        $this->assertStringContainsString('نهایی شده؛ غیرقابل اصلاح', $html);
        $this->assertStringNotContainsString('data-void-url=', $html);
        $this->assertStringNotContainsString('href="'.route('vouchers.return-from-sale.applied.edit', $document).'"', $html);

        try {
            app(VoucherSalesReturnController::class)->editApplied($document);
            $this->fail('Admin opened locked editor.');
        } catch (HttpException $exception) {
            $this->assertSame(403, $exception->getStatusCode());
        }
    }

    public function test_approved_inbound_remains_locked_when_all_items_are_received_into_returns_warehouse(): void
    {
        $document = $this->document(false);
        $receipt = \App\Models\WarehouseInboundReceipt::create([
            'receipt_number' => 'WI-RECLASS-1',
            'source_type' => 'sales_return',
            'source_id' => $document->id,
            'source_document_number' => $document->document_number,
            'operation_key' => 'initial',
            'status' => 'received',
            'expected_quantity' => 2,
            'accepted_quantity' => 2,
            'reviewed_by' => 2,
            'reviewed_at' => now(),
        ]);
        $receipt->items()->create([
            'source_item_type' => \App\Models\SalesReturnDocumentItem::class,
            'source_item_id' => $document->items->first()->id,
            'product_id' => 1,
            'product_variant_id' => 1,
            'suggested_warehouse_id' => 1,
            'received_warehouse_id' => 2,
            'expected_quantity' => 2,
            'accepted_quantity' => 2,
        ]);
        $this->assertTrue(\App\Support\SalesReturnFinalization::isLocked($document));
        $this->assertDenied(fn () => app(SalesReturnCorrectionService::class)->updateDirect(
            $document, $this->payload($document), 2, 'اصلاح پس از دریافت در مرجوعی', true
        ));
        $this->assertDenied(fn () => app(SalesReturnCorrectionService::class)->voidDirect(
            $document, 2, 'ابطال پس از دریافت', InboundReviewVersion::token($document), true
        ));
        $this->assertSame('applied', $document->fresh()->status);
        $this->assertSame(1, CustomerLedger::count());
        $this->assertSame(0, StockMovement::count());
    }

    public function test_confirmed_central_void_endpoint_returns_forbidden_even_with_admin_permissions(): void
    {
        $document = $this->document();
        $admin = \Mockery::mock(User::class)->makePartial();
        $admin->id = 3;
        $admin->shouldReceive('isAdministrator')->andReturn(true);
        auth()->setUser($admin);

        try {
            app(VoucherSalesReturnController::class)->voidApplied(
                new \App\Http\Requests\VoidAppliedSalesReturnRequest(),
                $document
            );
            $this->fail('Admin voided a received central return.');
        } catch (HttpException $exception) {
            $this->assertSame(403, $exception->getStatusCode());
        }
        $this->assertSame('applied', $document->fresh()->status);
        $this->assertSame(2, (int) WarehouseStock::first()->quantity);
        $this->assertSame(1, StockMovement::count());
    }

    public function test_warehouse_discrepancy_confirmation_also_finalizes_a_return(): void
    {
        // A warehouse manager has completed inspection, but the received
        // quantity or destination differed from the original request.
        $document = $this->document(false);
        \App\Models\WarehouseInboundReceipt::create([
            'receipt_number' => 'LOCK-DISCREPANCY-1',
            'source_type' => 'sales_return',
            'source_id' => $document->id,
            'operation_key' => 'initial',
            'status' => 'discrepancy',
            'expected_quantity' => 2,
            'accepted_quantity' => 1,
            'reviewed_by' => 2,
            'reviewed_at' => now(),
        ]);

        $this->assertTrue(\App\Support\SalesReturnFinalization::isLocked($document));

        $this->assertDenied(fn () => app(SalesReturnCorrectionService::class)->updateDirect(
            $document, $this->payload($document), 2, 'اصلاح سند با مغایرت', true
        ));
        $this->assertDenied(fn () => app(SalesReturnCorrectionService::class)->voidDirect(
            $document, 2, 'ابطال سند با مغایرت', InboundReviewVersion::token($document), true
        ));

        $this->assertSame('applied', $document->fresh()->status);
        $this->assertSame(200, (int) $document->fresh()->total_refund_amount);
        $this->assertSame(0, StockMovement::count());
        $this->assertSame(1, CustomerLedger::count());
        $this->assertSame(0, SalesReturnCorrection::count());
    }

    public function test_unconfirmed_inbound_receipt_does_not_lock_return_only_document(): void
    {
        $document = $this->document(false);
        \App\Models\WarehouseInboundReceipt::create([
            'receipt_number' => 'LOCK-PENDING-1',
            'source_type' => 'sales_return',
            'source_id' => $document->id,
            'operation_key' => 'initial',
            'status' => 'pending',
            'expected_quantity' => 2,
            'accepted_quantity' => 0,
        ]);

        $this->assertFalse(\App\Support\SalesReturnFinalization::isLocked($document));
        $this->assertSame(1, CustomerLedger::count());
        $this->assertSame(0, StockMovement::count());
    }

    public function test_cancelled_inbound_receipt_does_not_lock_return_only_document(): void
    {
        $document = $this->document(false);
        \App\Models\WarehouseInboundReceipt::create([
            'receipt_number' => 'LOCK-CANCELLED-1',
            'source_type' => 'sales_return',
            'source_id' => $document->id,
            'operation_key' => 'initial',
            'status' => 'cancelled',
            'expected_quantity' => 2,
            'accepted_quantity' => 0,
            'cancelled_by' => 2,
            'cancelled_at' => now(),
        ]);

        $this->assertFalse(\App\Support\SalesReturnFinalization::isLocked($document));
        $this->assertSame('applied', $document->fresh()->status);
    }

    public function test_receipt_from_another_operation_does_not_lock_sales_return_with_same_numeric_id(): void
    {
        $document = $this->document(false);
        \App\Models\WarehouseInboundReceipt::create([
            'receipt_number' => 'LOCK-UNRELATED-1',
            'source_type' => 'invoice_cancel',
            'source_id' => $document->id,
            'operation_key' => 'initial',
            'status' => 'received',
            'expected_quantity' => 2,
            'accepted_quantity' => 2,
            'reviewed_by' => 2,
            'reviewed_at' => now(),
        ]);

        $this->assertFalse(\App\Support\SalesReturnFinalization::isLocked($document));
        $this->assertSame(0, StockMovement::count());
        $this->assertSame(1, CustomerLedger::count());
    }

    public function test_return_only_document_still_allows_direct_edit_without_creating_stock(): void
    {
        $document = $this->document(false);
        app(SalesReturnCorrectionService::class)->updateDirect(
            $document, $this->payload($document), 1, 'اصلاح مرجوعی'
        );
        $this->assertSame(1, (int) $document->fresh()->total_quantity);
        $this->assertSame(0, WarehouseStock::count());
        $this->assertSame(0, StockMovement::count());
    }


    /** A received CENTRAL line may change its monetary value, never its stock movement. */
    private function confirmCentralPriceOnlyReceipt(SalesReturnDocument $document, int $warehouseId = 1): void
    {
        $receipt = \App\Models\WarehouseInboundReceipt::create([
            'receipt_number' => 'WI-PRICE-'.$document->id,
            'source_type' => 'sales_return',
            'source_id' => $document->id,
            'operation_key' => 'initial',
            'status' => 'received',
            'expected_quantity' => 2,
            'accepted_quantity' => 2,
            'reviewed_by' => 2,
            'reviewed_at' => now(),
        ]);
        $receipt->items()->create([
            'source_item_type' => \App\Models\SalesReturnDocumentItem::class,
            'source_item_id' => $document->items->first()->id,
            'product_id' => 1,
            'product_variant_id' => 1,
            'received_warehouse_id' => $warehouseId,
            'expected_quantity' => 2,
            'accepted_quantity' => 2,
        ]);
    }

    public function test_confirmed_central_sazeh_return_price_can_be_corrected_without_stock_or_quantity_changes(): void
    {
        $document = $this->document();
        $this->confirmCentralPriceOnlyReceipt($document);
        $version = InboundReviewVersion::token($document);
        $beforeMovement = StockMovement::first()->getAttributes();
        $beforeStock = WarehouseStock::first()->getAttributes();
        $beforeReceipt = \App\Models\WarehouseInboundReceipt::first()->getAttributes();
        $beforeReceiptItem = \App\Models\WarehouseInboundReceiptItem::first()->getAttributes();
        $itemId = $document->items->first()->id;

        app(\App\Services\ReceivedSalesReturnPriceCorrectionService::class)->correct(
            $document, $itemId, 175, $version, 'اصلاح قیمت توافق شده', 2
        );

        $fresh = $document->fresh('items');
        $this->assertSame('applied', $fresh->status);
        $this->assertSame(2, (int) $fresh->total_quantity);
        $this->assertSame(350, (int) $fresh->total_refund_amount);
        $this->assertSame(2, (int) $fresh->items->first()->return_quantity);
        $this->assertSame(1, (int) $fresh->items->first()->product_id);
        $this->assertSame(1, (int) $fresh->items->first()->product_variant_id);
        $this->assertSame(1, (int) $fresh->items->first()->destination_warehouse_id);
        $this->assertSame('healthy', $fresh->items->first()->item_condition);
        $this->assertSame(175, (int) $fresh->items->first()->refund_unit_price);
        $this->assertSame(350, (int) $fresh->items->first()->refund_amount);
        $this->assertSame($beforeReceipt, \App\Models\WarehouseInboundReceipt::first()->getAttributes());
        $this->assertSame($beforeReceiptItem, \App\Models\WarehouseInboundReceiptItem::first()->getAttributes());
        $this->assertSame($beforeStock, WarehouseStock::first()->getAttributes());
        $this->assertSame($beforeMovement, StockMovement::first()->getAttributes());
        $this->assertSame(1, StockMovement::count());
        $this->assertSame(200, (int) CustomerLedger::where('reference_type', SalesReturnDocument::class)->sum('amount'));
        $this->assertSame(150, (int) CustomerLedger::where('reference_type', SalesReturnCorrection::class)->where('type', 'credit')->sum('amount'));
        $this->assertSame(-350, (int) Customer::findOrFail(1)->balance);
        $health = app(\App\Services\SalesReturnQueryService::class)->appliedHealthCheck($fresh);
        $this->assertTrue($health['checks']['ledger_amount_matches']);
        $this->assertTrue($health['checks']['stock_movements_complete']);
        $this->assertTrue($health['ok']);
        $this->assertSame(1, SalesReturnCorrection::where('status', 'applied')->count());
        $this->assertSame(1, \App\Models\SalesReturnDocumentRevision::where('action', 'received_price_corrected')->count());
        $audit = \App\Models\ActivityLog::where('action', 'sales_return.received_price_corrected')->firstOrFail();
        $this->assertSame(0, (int) data_get($audit->properties, 'stock_change'));
        $this->assertSame(150, (int) data_get($audit->properties, 'ledger_delta'));
        $this->assertSame(2, (int) data_get($audit->properties, 'quantity'));
    }

    public function test_duplicate_or_stale_price_correction_does_not_create_another_credit(): void
    {
        $document = $this->document();
        $this->confirmCentralPriceOnlyReceipt($document);
        $version = InboundReviewVersion::token($document);
        $service = app(\App\Services\ReceivedSalesReturnPriceCorrectionService::class);
        $service->correct($document, $document->items->first()->id, 175, $version, 'اصلاح قیمت', 2);

        try {
            $service->correct($document, $document->items->first()->id, 175, $version, 'تکرار درخواست', 2);
            $this->fail('A stale price correction was accepted.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('document_version', $exception->errors());
        }
        $this->assertSame(2, CustomerLedger::count());
        $this->assertSame(1, SalesReturnCorrection::count());
        $this->assertSame(350, (int) $document->fresh()->total_refund_amount);
    }

    public function test_price_correction_rejects_receipt_that_did_not_enter_central_warehouse(): void
    {
        $document = $this->document(false);
        $this->confirmCentralPriceOnlyReceipt($document, 2);
        $service = app(\App\Services\ReceivedSalesReturnPriceCorrectionService::class);

        try {
            $service->correct($document, $document->items->first()->id, 175, InboundReviewVersion::token($document), 'اصلاح قیمت', 2);
            $this->fail('Non-central received item accepted a central-only price correction.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('item_id', $exception->errors());
        }
        $this->assertSame(200, (int) $document->fresh()->total_refund_amount);
        $this->assertSame(1, CustomerLedger::count());
        $this->assertSame(0, SalesReturnCorrection::count());
    }

    public function test_price_correction_rejects_mismatched_historical_ledger(): void
    {
        $document = $this->document();
        $this->confirmCentralPriceOnlyReceipt($document);
        CustomerLedger::where('reference_type', SalesReturnDocument::class)->update(['amount' => 180]);

        try {
            app(\App\Services\ReceivedSalesReturnPriceCorrectionService::class)->correct(
                $document, $document->items->first()->id, 175, InboundReviewVersion::token($document), 'اصلاح قیمت', 2
            );
            $this->fail('Mismatched historical ledger was not rejected.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('document', $exception->errors());
        }
        $this->assertSame(200, (int) $document->fresh()->total_refund_amount);
        $this->assertSame(0, SalesReturnCorrection::count());
    }


    public function test_decreasing_a_received_central_return_price_creates_debit_not_stock_movement(): void
    {
        $document = $this->document();
        $this->confirmCentralPriceOnlyReceipt($document);
        $movementBefore = StockMovement::first()->getAttributes();

        app(\App\Services\ReceivedSalesReturnPriceCorrectionService::class)->correct(
            $document, $document->items->first()->id, 75,
            InboundReviewVersion::token($document), 'اصلاح قیمت برگشتی', 2
        );

        $fresh = $document->fresh('items');
        $this->assertSame(150, (int) $fresh->total_refund_amount);
        $this->assertSame(2, (int) $fresh->total_quantity);
        $this->assertSame(50, (int) CustomerLedger::where('reference_type', SalesReturnCorrection::class)
            ->where('type', 'debit')->sum('amount'));
        $this->assertSame(-150, (int) Customer::findOrFail(1)->balance);
        $this->assertSame($movementBefore, StockMovement::first()->getAttributes());
        $this->assertSame(2, (int) WarehouseStock::first()->quantity);
        $this->assertTrue(app(\App\Services\SalesReturnQueryService::class)->appliedHealthCheck($fresh)['checks']['ledger_amount_matches']);
    }

    public function test_internal_invoice_return_is_not_subject_to_sazeh_price_override(): void
    {
        $document = $this->document();
        $this->confirmCentralPriceOnlyReceipt($document);
        $document->update(['source_type' => 'internal_invoice']);
        $this->assertSame([], app(\App\Services\ReceivedSalesReturnPriceCorrectionService::class)
            ->eligibleItemIds($document->fresh('items')));

        try {
            app(\App\Services\ReceivedSalesReturnPriceCorrectionService::class)->correct(
                $document, $document->items->first()->id, 175,
                InboundReviewVersion::token($document->fresh('items')), 'اصلاح قیمت', 2
            );
            $this->fail('Internal invoice price override was accepted.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('document', $exception->errors());
        }
        $this->assertSame(200, (int) $document->fresh()->total_refund_amount);
        $this->assertSame(1, CustomerLedger::count());
    }


    public function test_partial_central_receipt_is_not_eligible_for_price_only_correction(): void
    {
        $document = $this->document();
        $receipt = \App\Models\WarehouseInboundReceipt::create([
            'receipt_number' => 'WI-PARTIAL-'.$document->id,
            'source_type' => 'sales_return',
            'source_id' => $document->id,
            'operation_key' => 'initial',
            'status' => 'discrepancy',
            'expected_quantity' => 2,
            'accepted_quantity' => 1,
            'reviewed_by' => 2,
            'reviewed_at' => now(),
        ]);
        $receipt->items()->create([
            'source_item_type' => \App\Models\SalesReturnDocumentItem::class,
            'source_item_id' => $document->items->first()->id,
            'product_id' => 1,
            'product_variant_id' => 1,
            'received_warehouse_id' => 1,
            'expected_quantity' => 2,
            'accepted_quantity' => 1,
        ]);

        $this->assertNotContains(
            (int) $document->items->first()->id,
            app(\App\Services\ReceivedSalesReturnPriceCorrectionService::class)->eligibleItemIds($document)
        );

        try {
            app(\App\Services\ReceivedSalesReturnPriceCorrectionService::class)->correct(
                $document, $document->items->first()->id, 175,
                InboundReviewVersion::token($document), 'اصلاح قیمت', 2
            );
            $this->fail('A partially received item was eligible for full-line repricing.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('item_id', $exception->errors());
        }

        $this->assertSame(200, (int) $document->fresh()->total_refund_amount);
        $this->assertSame(1, CustomerLedger::count());
        $this->assertSame(0, SalesReturnCorrection::count());
        $this->assertSame(2, (int) WarehouseStock::first()->quantity);
    }

    public function test_mixed_central_and_noncentral_acceptance_is_not_eligible(): void
    {
        $document = $this->document();
        $receipt = \App\Models\WarehouseInboundReceipt::create([
            'receipt_number' => 'WI-MIXED-'.$document->id,
            'source_type' => 'sales_return',
            'source_id' => $document->id,
            'operation_key' => 'initial',
            'status' => 'discrepancy',
            'expected_quantity' => 2,
            'accepted_quantity' => 2,
            'reviewed_by' => 2,
            'reviewed_at' => now(),
        ]);
        foreach ([[1, 1], [2, 1]] as [$warehouseId, $accepted]) {
            $receipt->items()->create([
                'source_item_type' => \App\Models\SalesReturnDocumentItem::class,
                'source_item_id' => $document->items->first()->id,
                'product_id' => 1,
                'product_variant_id' => 1,
                'received_warehouse_id' => $warehouseId,
                'expected_quantity' => 1,
                'accepted_quantity' => $accepted,
            ]);
        }

        $this->assertNotContains(
            (int) $document->items->first()->id,
            app(\App\Services\ReceivedSalesReturnPriceCorrectionService::class)->eligibleItemIds($document)
        );
    }

    public function test_pending_receipt_prevents_price_correction_even_if_another_receipt_was_received(): void
    {
        $document = $this->document();
        $this->confirmCentralPriceOnlyReceipt($document);
        $pending = \App\Models\WarehouseInboundReceipt::create([
            'receipt_number' => 'WI-PENDING-'.$document->id,
            'source_type' => 'sales_return',
            'source_id' => $document->id,
            'operation_key' => 'retry',
            'status' => 'pending',
            'expected_quantity' => 1,
            'accepted_quantity' => 0,
        ]);
        $pending->items()->create([
            'source_item_type' => \App\Models\SalesReturnDocumentItem::class,
            'source_item_id' => $document->items->first()->id,
            'product_id' => 1,
            'product_variant_id' => 1,
            'received_warehouse_id' => 1,
            'expected_quantity' => 1,
            'accepted_quantity' => 0,
        ]);

        $this->assertNotContains(
            (int) $document->items->first()->id,
            app(\App\Services\ReceivedSalesReturnPriceCorrectionService::class)->eligibleItemIds($document)
        );
    }

    public function test_repeated_sequential_price_corrections_keep_net_ledger_and_stock_consistent(): void
    {
        $document = $this->document();
        $this->confirmCentralPriceOnlyReceipt($document);
        $service = app(\App\Services\ReceivedSalesReturnPriceCorrectionService::class);
        $itemId = $document->items->first()->id;

        $service->correct($document, $itemId, 175, InboundReviewVersion::token($document), 'افزایش قیمت', 2);
        $service->correct($document->fresh('items'), $itemId, 150, InboundReviewVersion::token($document->fresh('items')), 'اصلاح مجدد قیمت', 2);

        $fresh = $document->fresh('items');
        $this->assertSame(300, (int) $fresh->total_refund_amount);
        $this->assertSame(2, (int) $fresh->total_quantity);
        $this->assertSame(150, (int) $fresh->items->first()->refund_unit_price);
        $this->assertSame(150, (int) CustomerLedger::where('reference_type', SalesReturnCorrection::class)->where('type', 'credit')->sum('amount'));
        $this->assertSame(50, (int) CustomerLedger::where('reference_type', SalesReturnCorrection::class)->where('type', 'debit')->sum('amount'));
        $this->assertSame(-300, (int) Customer::findOrFail(1)->balance);
        $this->assertTrue(app(\App\Services\SalesReturnQueryService::class)->appliedHealthCheck($fresh)['checks']['ledger_amount_matches']);
        $this->assertSame(1, StockMovement::count());
        $this->assertSame(2, (int) WarehouseStock::first()->quantity);
        $this->assertSame(2, (int) \App\Models\WarehouseInboundReceipt::first()->accepted_quantity);
    }

    public function test_price_correction_permission_uses_the_erp_permission_catalog(): void
    {
        $user = \Mockery::mock(User::class)->makePartial();
        $user->shouldReceive('isAdministrator')->andReturn(false);
        $user->shouldReceive('hasRole')->andReturn(false);
        $user->shouldReceive('hasPermission')->andReturnUsing(fn ($key) => $key === 'page.sales.returns');

        $this->assertTrue(\App\Services\ReceivedSalesReturnPriceCorrectionService::allowed($user));
    }

    public function test_price_correction_permission_denies_users_without_catalog_permission(): void
    {
        $user = \Mockery::mock(User::class)->makePartial();
        $user->shouldReceive('isAdministrator')->andReturn(false);
        $user->shouldReceive('hasRole')->andReturn(false);
        $user->shouldReceive('hasPermission')->andReturn(false);

        $this->assertFalse(\App\Services\ReceivedSalesReturnPriceCorrectionService::allowed($user));
    }


    public function test_receipt_header_must_reconcile_with_its_item_rows_before_price_correction(): void
    {
        $document = $this->document();
        $receipt = \App\Models\WarehouseInboundReceipt::create([
            'receipt_number' => 'WI-HEADER-MISMATCH-'.$document->id,
            'source_type' => 'sales_return',
            'source_id' => $document->id,
            'operation_key' => 'initial',
            'status' => 'discrepancy',
            'expected_quantity' => 2,
            'accepted_quantity' => 1,
            'reviewed_by' => 2,
            'reviewed_at' => now(),
        ]);
        $receipt->items()->create([
            'source_item_type' => \App\Models\SalesReturnDocumentItem::class,
            'source_item_id' => $document->items->first()->id,
            'product_id' => 1,
            'product_variant_id' => 1,
            'received_warehouse_id' => 1,
            'expected_quantity' => 2,
            'accepted_quantity' => 2,
        ]);

        $this->assertNotContains(
            (int) $document->items->first()->id,
            app(\App\Services\ReceivedSalesReturnPriceCorrectionService::class)->eligibleItemIds($document)
        );
        $this->assertSame(200, (int) $document->fresh()->total_refund_amount);
        $this->assertSame(1, CustomerLedger::count());
        $this->assertSame(0, SalesReturnCorrection::count());
    }

    public function test_accepted_quantity_cannot_exceed_receipt_line_expected_quantity(): void
    {
        $document = $this->document();
        $receipt = \App\Models\WarehouseInboundReceipt::create([
            'receipt_number' => 'WI-OVER-ACCEPTED-'.$document->id,
            'source_type' => 'sales_return',
            'source_id' => $document->id,
            'operation_key' => 'initial',
            'status' => 'received',
            'expected_quantity' => 1,
            'accepted_quantity' => 2,
            'reviewed_by' => 2,
            'reviewed_at' => now(),
        ]);
        $receipt->items()->create([
            'source_item_type' => \App\Models\SalesReturnDocumentItem::class,
            'source_item_id' => $document->items->first()->id,
            'product_id' => 1,
            'product_variant_id' => 1,
            'received_warehouse_id' => 1,
            'expected_quantity' => 1,
            'accepted_quantity' => 2,
        ]);

        $this->assertNotContains(
            (int) $document->items->first()->id,
            app(\App\Services\ReceivedSalesReturnPriceCorrectionService::class)->eligibleItemIds($document)
        );
    }


    public function test_multiple_finalized_central_receipts_can_cover_the_full_return_quantity(): void
    {
        $document = $this->document();
        foreach ([1, 2] as $sequence) {
            $receipt = \App\Models\WarehouseInboundReceipt::create([
                'receipt_number' => 'WI-SPLIT-'.$document->id.'-'.$sequence,
                'source_type' => 'sales_return',
                'source_id' => $document->id,
                'operation_key' => 'split-'.$sequence,
                'status' => 'received',
                'expected_quantity' => 1,
                'accepted_quantity' => 1,
                'reviewed_by' => 2,
                'reviewed_at' => now(),
            ]);
            $receipt->items()->create([
                'source_item_type' => \App\Models\SalesReturnDocumentItem::class,
                'source_item_id' => $document->items->first()->id,
                'product_id' => 1,
                'product_variant_id' => 1,
                'received_warehouse_id' => 1,
                'expected_quantity' => 1,
                'accepted_quantity' => 1,
            ]);
        }

        $this->assertContains(
            (int) $document->items->first()->id,
            app(\App\Services\ReceivedSalesReturnPriceCorrectionService::class)->eligibleItemIds($document)
        );
    }


    public function test_other_central_type_warehouse_is_not_mistaken_for_the_canonical_central_warehouse(): void
    {
        $document = $this->document();
        Warehouse::create(['id' => 3, 'name' => 'انبار مرکزی فرعی', 'type' => 'central', 'is_active' => true]);
        $receipt = \App\Models\WarehouseInboundReceipt::create([
            'receipt_number' => 'WI-OTHER-CENTRAL-'.$document->id,
            'source_type' => 'sales_return',
            'source_id' => $document->id,
            'operation_key' => 'initial',
            'status' => 'received',
            'expected_quantity' => 2,
            'accepted_quantity' => 2,
            'reviewed_by' => 2,
            'reviewed_at' => now(),
        ]);
        $receipt->items()->create([
            'source_item_type' => \App\Models\SalesReturnDocumentItem::class,
            'source_item_id' => $document->items->first()->id,
            'product_id' => 1,
            'product_variant_id' => 1,
            'received_warehouse_id' => 3,
            'expected_quantity' => 2,
            'accepted_quantity' => 2,
        ]);

        $this->assertNotContains(
            (int) $document->items->first()->id,
            app(\App\Services\ReceivedSalesReturnPriceCorrectionService::class)->eligibleItemIds($document)
        );
    }


    public function test_real_document_377_price_change_keeps_63_units_and_posts_exact_ledger_delta(): void
    {
        $document = $this->document();
        $item = $document->items->first();
        $item->update([
            'return_quantity' => 63,
            'refund_unit_price' => 690000,
            'refund_amount' => 43470000,
        ]);
        $document->update(['total_quantity' => 63, 'total_refund_amount' => 43470000]);
        CustomerLedger::where('reference_type', SalesReturnDocument::class)
            ->where('reference_id', $document->id)
            ->update(['amount' => 43470000]);
        WarehouseStock::where('warehouse_id', 1)->where('product_variant_id', 1)->update(['quantity' => 63]);
        StockMovement::where('reference_type', SalesReturnDocument::class)
            ->where('reference_id', $document->id)
            ->update(['quantity' => 63, 'stock_after' => 63]);
        $this->confirmCentralPriceOnlyReceipt($document);
        \App\Models\WarehouseInboundReceipt::first()->update([
            'expected_quantity' => 63,
            'accepted_quantity' => 63,
        ]);
        \App\Models\WarehouseInboundReceiptItem::first()->update([
            'expected_quantity' => 63,
            'accepted_quantity' => 63,
        ]);

        $beforeStock = WarehouseStock::first()->getAttributes();
        $beforeMovement = StockMovement::first()->getAttributes();
        $beforeReceipt = \App\Models\WarehouseInboundReceipt::first()->getAttributes();
        $beforeReceiptItem = \App\Models\WarehouseInboundReceiptItem::first()->getAttributes();

        app(\App\Services\ReceivedSalesReturnPriceCorrectionService::class)->correct(
            $document->fresh('items'),
            $item->id,
            1750000,
            InboundReviewVersion::token($document->fresh('items')),
            'اصلاح قیمت سند ۳۷۷ از ۶۹ هزار به ۱۷۵ هزار تومان',
            2
        );

        $fresh = $document->fresh('items');
        $this->assertSame(63, (int) $fresh->total_quantity);
        $this->assertSame(110250000, (int) $fresh->total_refund_amount);
        $this->assertSame(63, (int) $fresh->items->first()->return_quantity);
        $this->assertSame(1750000, (int) $fresh->items->first()->refund_unit_price);
        $this->assertSame(110250000, (int) $fresh->items->first()->refund_amount);
        $this->assertSame(66780000, (int) CustomerLedger::where('reference_type', SalesReturnCorrection::class)
            ->where('type', 'credit')->sum('amount'));
        $this->assertSame(-110250000, (int) Customer::findOrFail(1)->balance);
        $this->assertSame($beforeStock, WarehouseStock::first()->getAttributes());
        $this->assertSame($beforeMovement, StockMovement::first()->getAttributes());
        $this->assertSame($beforeReceipt, \App\Models\WarehouseInboundReceipt::first()->getAttributes());
        $this->assertSame($beforeReceiptItem, \App\Models\WarehouseInboundReceiptItem::first()->getAttributes());
        $this->assertTrue(app(\App\Services\SalesReturnQueryService::class)->appliedHealthCheck($fresh)['checks']['ledger_amount_matches']);
    }


    public function test_price_correction_rejects_incomplete_historical_stock_movement_history(): void
    {
        $document = $this->document();
        $this->confirmCentralPriceOnlyReceipt($document);
        StockMovement::where('reference_type', SalesReturnDocument::class)
            ->where('reference_id', $document->id)
            ->delete();

        try {
            app(\App\Services\ReceivedSalesReturnPriceCorrectionService::class)->correct(
                $document, $document->items->first()->id, 175,
                InboundReviewVersion::token($document), 'اصلاح قیمت', 2
            );
            $this->fail('Price correction must not bypass an incomplete central stock history.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('document', $exception->errors());
        }

        $this->assertSame(200, (int) $document->fresh()->total_refund_amount);
        $this->assertSame(1, CustomerLedger::count());
        $this->assertSame(0, SalesReturnCorrection::count());
        $this->assertSame(2, (int) WarehouseStock::first()->quantity);
    }

    private function priceCorrectionHttpUser(bool $canCorrect): User
    {
        $user = \Mockery::mock(User::class)->makePartial();
        $user->id = 2;
        $user->setRelation('roles', new \Illuminate\Database\Eloquent\Collection());
        $user->shouldReceive('isAdministrator')->andReturn(false);
        $user->shouldReceive('hasRole')->andReturn(false);
        $user->shouldReceive('hasPermission')->andReturnUsing(
            static fn (string $permission): bool => $canCorrect && $permission === 'page.sales.returns'
        );

        return $user;
    }

    private function priceCorrectionHttpPayload(SalesReturnDocument $document, string $csrfToken): array
    {
        return [
            '_token' => $csrfToken,
            'item_id' => (int) $document->items->first()->id,
            'refund_unit_price' => 175,
            'document_version' => InboundReviewVersion::token($document),
            'reason' => 'اصلاح قیمت اشتباه ثبت‌شده',
        ];
    }

    public function test_price_correction_http_endpoint_requires_existing_return_edit_access(): void
    {
        $document = $this->document();
        $this->confirmCentralPriceOnlyReceipt($document);
        $token = str_repeat('a', 40);

        $this->actingAs($this->priceCorrectionHttpUser(false))
            ->withSession(['_token' => $token])
            ->patch(
                route('vouchers.return-from-sale.applied.price', $document),
                $this->priceCorrectionHttpPayload($document, $token)
            )
            ->assertForbidden();

        $this->assertSame(200, (int) $document->fresh()->total_refund_amount);
        $this->assertSame(100, (int) $document->fresh('items')->items->first()->refund_unit_price);
        $this->assertSame(1, CustomerLedger::count());
        $this->assertSame(0, SalesReturnCorrection::count());
        $this->assertSame(2, (int) WarehouseStock::first()->quantity);
        $this->assertSame(1, StockMovement::count());
    }

    public function test_price_correction_http_endpoint_rejects_invalid_csrf_token(): void
    {
        $document = $this->document();
        $this->confirmCentralPriceOnlyReceipt($document);
        $sessionToken = str_repeat('b', 40);
        $invalidToken = str_repeat('c', 40);

        $this->actingAs($this->priceCorrectionHttpUser(true))
            ->withSession(['_token' => $sessionToken])
            ->patch(
                route('vouchers.return-from-sale.applied.price', $document),
                $this->priceCorrectionHttpPayload($document, $invalidToken)
            )
            ->assertStatus(419);

        $this->assertSame(200, (int) $document->fresh()->total_refund_amount);
        $this->assertSame(1, CustomerLedger::count());
        $this->assertSame(0, SalesReturnCorrection::count());
        $this->assertSame(2, (int) WarehouseStock::first()->quantity);
        $this->assertSame(1, StockMovement::count());
    }

    public function test_price_correction_http_endpoint_applies_only_the_financial_delta(): void
    {
        $document = $this->document();
        $this->confirmCentralPriceOnlyReceipt($document);
        $token = str_repeat('d', 40);
        $beforeStock = WarehouseStock::first()->getAttributes();
        $beforeMovement = StockMovement::first()->getAttributes();
        $beforeReceipt = \App\Models\WarehouseInboundReceipt::first()->getAttributes();
        $beforeReceiptItem = \App\Models\WarehouseInboundReceiptItem::first()->getAttributes();

        $this->actingAs($this->priceCorrectionHttpUser(true))
            ->withSession(['_token' => $token])
            ->patch(
                route('vouchers.return-from-sale.applied.price', $document),
                $this->priceCorrectionHttpPayload($document, $token)
            )
            ->assertRedirect(route('vouchers.return-from-sale.show', $document));

        $fresh = $document->fresh('items');
        $this->assertSame(350, (int) $fresh->total_refund_amount);
        $this->assertSame(2, (int) $fresh->total_quantity);
        $this->assertSame(175, (int) $fresh->items->first()->refund_unit_price);
        $this->assertSame(2, (int) $fresh->items->first()->return_quantity);
        $this->assertSame(150, (int) CustomerLedger::where('reference_type', SalesReturnCorrection::class)
            ->where('type', 'credit')->sum('amount'));
        $this->assertSame(1, SalesReturnCorrection::where('status', 'applied')->count());
        $this->assertSame($beforeStock, WarehouseStock::first()->getAttributes());
        $this->assertSame($beforeMovement, StockMovement::first()->getAttributes());
        $this->assertSame($beforeReceipt, \App\Models\WarehouseInboundReceipt::first()->getAttributes());
        $this->assertSame($beforeReceiptItem, \App\Models\WarehouseInboundReceiptItem::first()->getAttributes());
    }

}
