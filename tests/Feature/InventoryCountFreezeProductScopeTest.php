<?php

namespace Tests\Feature;

use App\Models\AccessPermission;
use App\Models\Category;
use App\Models\Product;
use App\Models\User;
use App\Services\InventoryCountFreezeService;
use App\Support\InventoryCountFreezeAccess;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\InventorySqliteTestSchema;
use Tests\TestCase;

class InventoryCountFreezeProductScopeTest extends TestCase
{
    use RefreshDatabase;

    public function test_direct_delegate_can_find_and_freeze_one_product_then_reopen_it(): void
    {
        InventorySqliteTestSchema::forReservationProductLookup();
        $delegate = User::factory()->create(['is_active' => true, 'can_access_erp' => true]);
        $permission = AccessPermission::create([
            'key' => InventoryCountFreezeAccess::PERMISSION,
            'name' => InventoryCountFreezeAccess::PERMISSION,
            'group' => 'انبارداری',
            'guard_name' => 'web',
        ]);
        $delegate->permissions()->attach($permission);
        $category = Category::create(['name' => 'دسته آزمایشی']);
        $child = Category::create(['name' => 'زیردسته آزمایشی', 'parent_id' => $category->id]);
        $outside = Category::create(['name' => 'دستهٔ دیگر']);
        $selected = Product::create(['name' => 'کالای شمارش', 'category_id' => $child->id, 'code' => '0432', 'sku' => 'COUNT-0432', 'price' => 1000]);
        $other = Product::create(['name' => 'کالای دیگر', 'category_id' => $category->id, 'code' => '0433', 'sku' => 'COUNT-0433', 'price' => 1000]);
        Product::create(['name' => 'کالای خارج از دسته', 'category_id' => $outside->id, 'code' => '0434', 'sku' => 'COUNT-0434', 'price' => 1000]);

        $this->actingAs($delegate)->get(route('stocktake.index'))->assertOk()->assertSee('کنترل انبارگردانی');
        $this->get(route('inventory-count-freeze.index'))->assertOk()->assertSee('کالاهای مشخص');
        $this->getJson(route('inventory-count-freeze.products', ['q' => '۰۴۳۲']))
            ->assertOk()->assertJsonCount(1, 'products')->assertJsonPath('products.0.id', $selected->id);
        $this->getJson(route('inventory-count-freeze.products', ['category_id' => $category->id]))
            ->assertOk()->assertJsonCount(2, 'products')->assertJsonPath('has_more', false);
        $this->getJson(route('inventory-count-freeze.products', ['category_id' => $category->id, 'q' => '۰۴۳۲']))
            ->assertOk()->assertJsonCount(1, 'products')->assertJsonPath('products.0.id', $selected->id);
        $this->getJson(route('inventory-count-freeze.products', ['category_id' => $category->id, 'q' => '0434']))
            ->assertOk()->assertJsonCount(0, 'products');
        $scope = ['product_ids' => [$selected->id]];
        $this->postJson(route('inventory-count-freeze.preview'), $scope + ['all_products' => true])
            ->assertUnprocessable()->assertJsonValidationErrors('product_ids');
        $this->postJson(route('inventory-count-freeze.preview'), $scope)
            ->assertOk()->assertJsonPath('can_activate', true)->assertJsonPath('products', 1)
            ->assertJsonPath('scope_count', 1)->assertJsonPath('dependent_bundle_count', 0)
            ->assertJsonPath('release_rows', 0)->assertJsonCount(0, 'documents');
        $this->post(route('inventory-count-freeze.update'), $scope + ['enabled' => 1, 'version' => 0, 'acknowledge' => 1, 'return_to' => 'control'])
            ->assertRedirect(route('inventory-count-freeze.index'))->assertSessionHasNoErrors();

        $freeze = app(InventoryCountFreezeService::class);
        $this->assertTrue($freeze->blocked($selected->id));
        $this->assertFalse($freeze->blocked($other->id));
        $this->get(route('inventory-count-freeze.index'))->assertOk()
            ->assertSee($selected->name)->assertSee('شمارش در جریان است')
            ->assertSee('ثبت ارسال فاکتور از انبار مرکزی')
            ->assertDontSee('کدام کالاها را می‌شمارید؟');
        $this->postJson(route('inventory-count-freeze.update'), ['enabled' => 0, 'version' => 0])
            ->assertUnprocessable()->assertJsonValidationErrors('version');
        $this->post(route('inventory-count-freeze.update'), ['enabled' => 0, 'version' => 1])
            ->assertRedirect(route('stocktake.index'))->assertSessionHasNoErrors();
        $this->assertFalse($freeze->blocked($selected->id));
    }

    public function test_archive_view_permission_does_not_grant_freeze_control(): void
    {
        $viewer = User::factory()->create(['is_active' => true, 'can_access_erp' => true]);
        $permission = AccessPermission::firstOrCreate(['key' => 'inventory.count.view'], [
            'name' => 'inventory.count.view',
            'group' => 'انبارداری',
            'guard_name' => 'web',
        ]);
        $viewer->permissions()->attach($permission);
        $this->actingAs($viewer)->get(route('stocktake.index'))->assertOk()->assertDontSee('کنترل انبارگردانی');
        $this->get(route('inventory-count-freeze.index'))->assertForbidden();
        $this->getJson(route('inventory-count-freeze.products', ['q' => '04']))->assertForbidden();
        $this->postJson(route('inventory-count-freeze.preview'))->assertForbidden();
        $this->postJson(route('inventory-count-freeze.update'), ['enabled' => 1])->assertForbidden();
        $this->postJson(route('inventory-count-freeze.update'), ['enabled' => 0])->assertForbidden();
    }
}
