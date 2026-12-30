<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Product;
use App\Models\User;
use App\Services\ProductSearchService;
use App\Support\ProductThumbnail;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class ProductImagePerformanceTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        config([
            'cache.stores.file' => ['driver' => 'array'],
            'services.site.base_url' => 'https://shop.test',
            'filesystems.disks.arvan.url' => 'https://cdn.test',
        ]);
        Cache::forgetDriver('file');
        Storage::set('public', Storage::fake('image-test-public'));
        Storage::set('arvan', Storage::fake('image-test-cloud', ['url' => 'https://cdn.test']));
        $permission = Permission::query()->where('key', 'page.products')->first()
            ?? Permission::findOrCreate('page.products', 'web');
        $permission->forceFill(['key' => 'page.products'])->save();
        $role = Role::findOrCreate('products-viewer', 'web');
        $role->givePermissionTo($permission);
        $this->actingAs(User::factory()->create()->assignRole($role));
    }

    private function product(string $image): Product
    {
        return Product::create([
            'name' => 'Test product', 'category_id' => Category::create(['name' => 'Test'])->id,
            'sku' => 'CACHE-1', 'stock' => 1, 'price' => 1000, 'image_path' => $image,
        ])->refresh();
    }

    public function test_catalog_url_is_private_and_cache_hits_do_not_fetch_the_cloud_again(): void
    {
        $product = $this->product('products/first.webp');
        Storage::disk('arvan')->put('uploads/products/first.webp', "original\x00bytes");
        $url = $product->catalogImageUrl();
        $this->getJson(route('products.data'))->assertOk()->assertJsonPath('data.0.image_url', $url);
        $response = $this->get($url)->assertOk()->assertContent("original\x00bytes")
            ->assertHeader('Content-Type', 'image/webp')->assertHeader('Vary', 'Cookie');
        $this->assertSame(300, $response->getMaxAge());
        $this->assertTrue($response->headers->hasCacheControlDirective('private'));
        $etag = $response->headers->get('ETag');
        $this->assertNotEmpty($etag);
        Storage::disk('arvan')->delete('uploads/products/first.webp');
        $this->get($url, ['If-None-Match' => $etag])->assertStatus(304);
        $this->get(route('products.image', $product))->assertOk()->assertContent("original\x00bytes");
        $this->actingAs(User::factory()->create());
        $this->get($url)->assertForbidden();
        Http::assertNothingSent();
    }

    public function test_replacing_or_removing_a_photo_never_serves_the_old_cache_slot(): void
    {
        $product = $this->product('products/a.jpg');
        Storage::disk('arvan')->put('products/a.jpg', 'old');
        $old = $product->catalogImageUrl();
        $this->get($old)->assertOk()->assertContent('old');
        Storage::disk('arvan')->put('products/b.jpg', 'new');
        $product->update(['image_path' => 'products/b.jpg']);
        $this->assertNotSame($old, $product->catalogImageUrl());
        $response = $this->get($old)->assertOk()->assertContent('new');
        $this->assertSame(0, $response->getMaxAge());
        $this->travel(2)->seconds();
        Storage::disk('arvan')->put('products/b.jpg', 'overwritten');
        $product->touch();
        $this->get($product->catalogImageUrl())->assertOk()->assertContent('overwritten');
        $product->update(['image_path' => null]);
        $this->assertNull($product->catalogImageUrl());
        $this->get($old)->assertNotFound();
    }

    public function test_verified_legacy_redirect_is_reused_and_expires_but_errors_are_not_cached(): void
    {
        $product = $this->product('products/legacy.jpg');
        $url = $product->catalogImageUrl();
        Http::fake([
            'https://shop.test/uploads/products/legacy.jpg' => Http::response('', 404),
            'https://shop.test/uploads/uploads/products/legacy.jpg' => Http::sequence()
                ->push('', 200, ['Content-Type' => 'image/jpeg'])
                ->push('', 404)
                ->push('', 200, ['Content-Type' => 'image/jpeg']),
        ]);
        $target = 'https://shop.test/uploads/uploads/products/legacy.jpg';
        $this->get($url)->assertRedirect($target);
        $this->get($url)->assertRedirect($target);
        Http::assertSentCount(2);
        $this->travel(16)->minutes();
        $this->get($url)->assertNotFound();
        $this->get($url)->assertRedirect($target);
        Http::assertSentCount(6);
    }

    public function test_large_images_stream_intact_and_local_files_take_precedence(): void
    {
        $product = $this->product('products/large.jpg');
        $bytes = str_repeat('ABC', 190000).'end';
        Storage::disk('arvan')->put($product->image_path, $bytes);
        $response = $this->get($product->catalogImageUrl())->assertOk();
        $this->assertSame($bytes, $response->streamedContent());
        $this->assertFalse(Cache::store('file')->has('product-image:v1:'.$product->id));
        Storage::disk('public')->put($product->image_path, 'local');
        $this->get($product->catalogImageUrl())->assertOk()->assertContent('local');
    }

    public function test_thumbnail_is_small_and_cached_separately_from_the_full_image(): void
    {
        if (!ProductThumbnail::supported()) {
            $this->markTestSkipped('GD WebP conversion is unavailable.');
        }
        $product = $this->product('products/preview.png');
        $source = imagecreatetruecolor(1200, 600);
        imagealphablending($source, false);
        imagesavealpha($source, true);
        imagefill($source, 0, 0, imagecolorallocatealpha($source, 0, 0, 0, 127));
        imagefilledrectangle($source, 100, 100, 1000, 500, imagecolorallocate($source, 255, 0, 0));
        ob_start();
        imagepng($source, null, 0);
        $original = ob_get_clean();
        Storage::disk('arvan')->put($product->image_path, $original);
        $thumb = $product->catalogImageUrl(true);
        $this->getJson(route('products.data'))->assertOk()->assertJsonPath('data.0.thumbnail_url', $thumb);
        $response = $this->get($thumb)->assertOk()->assertHeader('Content-Type', 'image/webp');
        $bytes = $response->getContent();
        $this->assertSame([160, 80], array_slice(getimagesizefromstring($bytes), 0, 2));
        $this->assertLessThan(strlen($original) / 10, strlen($bytes));
        $this->assertSame(127, imagecolorat(imagecreatefromstring($bytes), 0, 0) >> 24);
        $this->assertSame($original, $this->get($product->catalogImageUrl())
            ->assertOk()->assertHeader('Content-Type', 'image/png')->streamedContent());
        Storage::disk('arvan')->delete($product->image_path);
        $this->get($thumb)->assertOk()->assertHeader('Content-Type', 'image/webp')->assertContent($bytes);
        $this->get($thumb, ['If-None-Match' => $response->headers->get('ETag')])->assertStatus(304);
        Http::assertNothingSent();
    }

    public function test_small_or_unsupported_images_are_served_as_received_without_upscaling(): void
    {
        $product = $this->product('products/preview.png');
        ob_start();
        imagepng(imagecreatetruecolor(20, 20));
        $tiny = ob_get_clean();
        Storage::disk('public')->put($product->image_path, $tiny);
        $this->get($product->catalogImageUrl(true))->assertOk()->assertHeader('Content-Type', 'image/png')->assertContent($tiny);
        $this->assertNull(ProductThumbnail::make('invalid'));
        $this->assertNull(ProductThumbnail::make(str_repeat('x', ProductThumbnail::MAX_INPUT_BYTES + 1)));
    }

    public function test_explicit_cdn_and_external_urls_remain_redirects(): void
    {
        $product = $this->product('https://cdn.test/products/explicit.jpg');
        Storage::disk('arvan')->put('products/explicit.jpg', 'cloud');
        Storage::disk('public')->put('products/explicit.jpg', 'local');
        $this->get($product->catalogImageUrl())->assertRedirect('https://cdn.test/products/explicit.jpg');
        $product->update(['image_path' => 'https://images.test/products/x.jpg']);
        $this->get($product->catalogImageUrl())->assertRedirect($product->image_path);
        Http::assertNothingSent();
    }

    public function test_catalog_builds_all_descendant_filters_in_one_query_and_loads_images_lazily(): void
    {
        $root = Category::create(['name' => 'root']);
        $child = Category::create(['name' => 'child', 'parent_id' => $root->id]);
        Category::create(['name' => 'leaf', 'parent_id' => $child->id]);
        Category::create(['name' => 'other']);
        DB::enableQueryLog();
        DB::flushQueryLog();
        $tree = app(ProductSearchService::class)->categoriesTree();
        $this->assertCount(1, DB::getQueryLog());
        DB::disableQueryLog();
        foreach ($tree as $row) {
            $this->assertEqualsCanonicalizing(Category::selfAndDescendantIds($row['id']), $row['descendant_ids']);
        }
        $this->get(route('products.index'))->assertOk()->assertSee('loading="lazy" decoding="async"', false);
    }
}
