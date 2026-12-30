<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\View;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class WorkspacePerformanceTest extends TestCase
{
    use RefreshDatabase;

    public function test_dashboard_renders_without_reloading_catalog_data_or_legacy_table_assets(): void
    {
        $this->withoutVite();
        $user = User::factory()->create(['is_active' => true, 'can_access_erp' => true]);
        $user->assignRole(Role::findOrCreate('Owner', 'web'));
        DB::enableQueryLog();
        $this->actingAs($user)->get(route('dashboard'))->assertOk()
            ->assertSee('js/page-loading.js', false)
            ->assertDontSee('lib/jquery-', false)
            ->assertDontSee('lib/datatables', false)
            ->assertDontSee('lib/select2', false);
        $this->assertSame(0, $this->categoryReads());

        $this->get(route('activity-logs.index'))->assertOk()
            ->assertSeeInOrder(['jquery-3.7.1.min.js', 'datatables.min.js', 'datatables.bootstrap5.min.js', 'select2.min.js'], false);
    }

    public function test_catalog_controls_share_one_read_and_see_fresh_data_on_the_next_request(): void
    {
        Category::create(['name' => 'A', 'code' => '101']);
        DB::enableQueryLog();
        $read = static function (string $name) {
            $view = view($name);
            View::callComposer($view);

            return $view->getData()['categories']->pluck('name')->all();
        };
        $this->assertContains('A', $read('products.create'));
        $this->assertContains('A', $read('products.partials.bundle-items'));
        $this->assertSame(1, $this->categoryReads());

        Category::create(['name' => 'B', 'code' => '102']);
        $this->app->instance('request', \Illuminate\Http\Request::create('/products/create'));
        $this->assertContains('B', $read('products.create'));
        $this->assertSame(2, $this->categoryReads());
    }

    private function categoryReads(): int
    {
        return collect(DB::getQueryLog())->filter(
            fn ($query) => preg_match('/from ["`]?categories\b/i', $query['query'])
        )->count();
    }
}
