<?php

namespace Tests\Feature;

use App\Models\{Category, Invoice, Product, ProductVariant, User};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

final class LegacySalesQueueSeparationTest extends TestCase
{
    use RefreshDatabase;

    private User $operator;
    private Invoice $invoice;
    private array $payload;

    protected function setUp(): void
    {
        parent::setUp();
        Http::fake();
        config([
            'sales_workflow.enabled' => true,
            'sales_workflow.separate_queues' => true,
            'sales_workflow.queue_assignments' => [],
            'sales_workflow.queue_supervisors' => [],
        ]);
        $this->operator = User::factory()->create(['is_active' => true, 'can_access_erp' => true]);
        $this->operator->assignRole(Role::findOrCreate('Admin', 'web'));
        $this->actingAs($this->operator);

        $product = Product::create([
            'name' => 'محصول', 'sku' => 'LEGACY-1', 'category_id' => Category::create(['name' => 'تست'])->id,
            'stock' => 5, 'price' => 1000,
        ]);
        $variant = ProductVariant::create([
            'product_id' => $product->id, 'variant_name' => 'مشکی', 'variant_code' => 'LEG-01',
            'stock' => 5, 'sell_price' => 1000, 'is_active' => true,
        ]);
        $this->invoice = Invoice::create([
            'uuid' => 'LEGACY-11', 'customer_name' => 'خریدار', 'status' => Invoice::STATUS_COLLECTING,
            'subtotal' => 2000, 'total' => 2000,
        ]);
        $item = $this->invoice->items()->create([
            'product_id' => $product->id, 'variant_id' => $variant->id,
            'quantity' => 2, 'price' => 1000, 'line_total' => 2000,
        ]);
        $this->payload = [
            'status' => Invoice::STATUS_PACKING,
            'items' => [['id' => $item->id, 'quantity' => 2, 'price' => 1200]],
        ];
    }

    public function test_old_page_is_read_only_even_for_a_supervisor_with_a_stale_edit_form(): void
    {
        config(['sales_workflow.queue_supervisors' => [$this->operator->id]]);
        $uuid = $this->invoice->uuid;
        $edit = route('vouchers.sale-delivery.edit', $uuid);
        $this->get(route('vouchers.sale-delivery.index'))->assertOk()->assertSee($uuid)->assertDontSee($edit, false);
        $this->get($edit)->assertForbidden();
        $this->payload['status'] = Invoice::STATUS_SHIPPED;
        $this->payload['items'][0]['quantity'] = 1;
        $this->putJson(route('vouchers.sale-delivery.update', $uuid), $this->payload)->assertForbidden();
        $this->assertSame(Invoice::STATUS_COLLECTING, $this->invoice->refresh()->status);
        $this->assertDatabaseHas('invoice_items', ['invoice_id' => $this->invoice->id, 'quantity' => 2, 'price' => 1000]);
        $this->assertDatabaseCount('stock_movements', 0);
    }

    public function test_other_voucher_list_exposes_the_collection_link_only_to_assigned_operators(): void
    {
        $list = route('vouchers.sales.index');
        $edit = route('vouchers.sales.edit', $this->invoice->uuid);
        $link = 'href="'.$edit.'"';
        $this->get($list)->assertOk()->assertSee($this->invoice->uuid)->assertDontSee($link, false);
        $this->get($edit)->assertForbidden();
        config(['sales_workflow.queue_assignments' => ['page.warehouse.collection' => [$this->operator->id]]]);
        $this->get($list)->assertOk()->assertSee($link, false);
        $this->get($edit)->assertOk();
    }

    public function test_legacy_form_and_update_still_work_without_queue_separation(): void
    {
        config(['sales_workflow.separate_queues' => false]);
        $uuid = $this->invoice->uuid;
        $edit = route('vouchers.sale-delivery.edit', $uuid);
        $this->get(route('vouchers.sale-delivery.index'))->assertOk()->assertSee($edit, false);
        $this->get($edit)->assertOk();
        $this->put(route('vouchers.sale-delivery.update', $uuid), $this->payload)
            ->assertRedirect(route('vouchers.sale-delivery.index'));
        $this->assertSame(Invoice::STATUS_PACKING, $this->invoice->refresh()->status);
        $this->assertDatabaseHas('invoice_items', ['invoice_id' => $this->invoice->id, 'price' => 1200]);
    }
}
