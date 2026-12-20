<?php

namespace Tests\Browser;

use App\Models\User;
use App\Services\TopProductsReportService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class ProductTurnoverFixtureTest extends TestCase
{
    use RefreshDatabase;

    public function test_create_local_product_report_pages(): void
    {
        $this->withoutVite();
        $user = User::factory()->create();
        $user->assignRole(Role::findOrCreate('Owner', 'web'));
        $this->actingAs($user);
        $this->travelTo(now()->setDate(2026, 12, 20));
        $this->mock(TopProductsReportService::class, function ($mock) {
            $mock->shouldReceive('report')->andReturnUsing(function ($filters) {
                $rows = [];
                foreach (range(1, 25) as $i) {
                    $rows[] = ['product_id' => $i, 'variant_id' => 0, 'name' => ($i % 2 ? 'گلس آریا سامسونگ' : 'کابل سه در یک مدل CA-18'),
                        'variant_name' => '', 'category_id' => null, 'code' => 'C-0'.$i, 'stock' => 100 + $i, 'quantity' => 100, 'image_path' => null,
                        'revenue' => 57000000, 'is_active' => $i !== 1 || $filters['scope'] === 'active', 'buyers' => 26 - $i,
                        'previous_quantity' => 47, 'days_sold' => 7, 'invoice_count' => 27, 'largest_share' => 60,
                        'return_qty' => 2, 'velocity' => 5, 'available_days' => 20, 'coverage' => 20, 'share' => 4];
                }

                return ['rows' => $rows, 'summary' => ['quantity' => 2500, 'revenue' => 1425000000, 'invoices' => 97, 'items' => 25, 'buyers' => 80],
                    'trend' => [['day' => '2026-12-19', 'quantity' => 2500, 'revenue' => 1425000000]], 'invoices' => [], 'stock_available' => true,
                    'undated_invoices' => 0, 'observed_days' => 20, 'history_complete' => false, 'through' => '2026-12-19'];
            });
        });
        foreach (['active' => [], 'all' => ['scope' => 'all'], 'speed' => ['metric' => 'velocity']] as $name => $query) {
            $page = $this->get(route('finance.reports.top-products', $query))->assertOk();
            file_put_contents(base_path("tmp/turnover-{$name}.html"), $page->getContent());
        }
    }
}
