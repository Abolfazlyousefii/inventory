<?php

namespace Tests\Browser;

use App\Models\{Category, Product, ProductVariant, User, Warehouse};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class WarehouseSalesLimitFixtureTest extends TestCase
{
    use RefreshDatabase;

    public function test_render_sales_limit_page_and_responses_for_offline_browser_checks(): void
    {
        $this->withoutVite();
        $this->travelTo(now()->setDate(2026, 12, 20)->setTime(12, 0));
        $user = User::factory()->create(['name' => 'مدیر انبار آزمایشی', 'is_active' => true, 'can_access_erp' => true]);
        $permission = Permission::firstOrCreate(['key' => 'page.warehouse.sales_limits'], ['name' => 'سهمیه و حدود فروش کالا', 'guard_name' => 'web']);
        $user->permissions()->attach($permission->id);
        $this->actingAs($user->fresh())->withSession(['_token' => 'quota-fixture'])->withHeader('X-CSRF-TOKEN', 'quota-fixture');

        $warehouse = Warehouse::firstOrCreate(['type' => 'central'], ['name' => 'انبار مرکزی', 'is_active' => true]);
        $main = Category::create(['name' => 'لوازم جانبی']);
        $sub = Category::create(['name' => 'گارد گوشی', 'parent_id' => $main->id]);
        foreach (['گارد اقیانوسی', 'گارد دوتکه'] as $index => $name) {
            $product = Product::withoutEvents(fn () => Product::create([
                'category_id' => $sub->id, 'name' => $name, 'sku' => 'GUARD-'.$index, 'price' => 1000, 'is_sellable' => true,
            ]));
            foreach (range(1, 14) as $n) {
                $variant = ProductVariant::withoutEvents(fn () => ProductVariant::create([
                    'product_id' => $product->id, 'variant_name' => 'سامسونگ A'.($n + 10).' مشکی',
                    'variant_code' => sprintf('CASE-%02d', $index * 14 + $n), 'sell_price' => 1000,
                    'is_active' => true, 'sales_enabled' => true,
                ]));
                DB::table('warehouse_stocks')->insert([
                    'warehouse_id' => $warehouse->id, 'product_id' => $product->id,
                    'product_variant_id' => $variant->id, 'quantity' => 100,
                ]);
            }
        }

        $base = '/warehouse/sales-limits';
        File::ensureDirectoryExists(base_path('tmp'));
        File::put(base_path('tmp/warehouse-limits.html'), $this->get($base)->assertOk()->getContent());
        $fixtures = [];
        foreach (['products' => ['level' => 'product'], 'first' => [], 'next' => ['page' => 2],
            'all' => ['all' => 1], 'single' => ['q' => 'CASE-28']] as $name => $query) {
            $fixtures[$name] = $this->getJson($base.'/lookup?'.http_build_query($query + ['level' => 'variant']))->assertOk()->json();
        }
        $this->assertSame(28, $fixtures['all']['total']);
        $ids = [$fixtures['first']['data'][0]['id'], $fixtures['next']['data'][0]['id'], $fixtures['single']['data'][0]['id']];
        $this->assertCount(3, array_unique($ids));
        $body = [
            'level' => 'variant', 'target_ids' => $ids, 'period' => 'range', 'scope' => 'customer',
            'date_from' => '1405/09/27', 'date_to' => '1405/10/11', 'allocation' => 'shared',
            'mode' => 'percent', 'percent' => '10', 'minimum' => 0,
        ];
        $fixtures['empty'] = $this->getJson($base.'/rules')->assertOk()->json();
        $fixtures['preview'] = $this->postJson($base.'/preview', $body)->assertOk()->assertJsonPath('limit', 30)->json();
        $fixtures['created'] = $this->postJson($base.'/rules', $body + ['request_key' => (string) Str::uuid()])
            ->assertCreated()->assertJsonPath('enabled', false)->json();
        $fixtures['drafts'] = $this->getJson($base.'/rules')->assertOk()->json();
        $rule = $base.'/rules/'.$fixtures['created']['id'];
        $fixtures['detail'] = $this->getJson($rule.'?current=1')->assertOk()->assertJsonPath('current.limit', 30)->json();
        $fixtures['activated'] = $this->postJson($rule.'/activation', ['version' => 1, 'enabled' => true])
            ->assertOk()->assertJsonPath('enforced', true)->json();
        $fixtures['enabled'] = $this->getJson($base.'/rules')->assertOk()->json();
        File::put(base_path('tmp/warehouse-limits.json'), json_encode($fixtures, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
    }
}
