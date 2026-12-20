<?php

namespace Tests\Feature;

use App\Models\Product;
use App\Models\User;
use App\Support\BundlePublication;
use App\Support\SalesActivityFormat;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class BundlePublicationTest extends TestCase
{
    private function publication(array $fields, ?Product $product = null): array
    {
        $request = Request::create('/', 'POST', $fields);
        $user = $this->createStub(User::class);
        $user->method('hasPermission')->willReturn(true);
        $request->setUserResolver(fn () => $user);
        return BundlePublication::attributes($request, $product);
    }

    public function test_schedule_is_an_explicit_tehran_minute_across_server_timezones(): void
    {
        $previous = date_default_timezone_get();
        try {
            foreach (['UTC', 'America/New_York', 'Asia/Tokyo'] as $timezone) {
                date_default_timezone_set($timezone);
                $this->travelTo(Carbon::parse('2026-12-20 17:29:59', 'UTC'));
                $fields = ['bundle_channel' => 'both', 'bundle_publish_mode' => 'scheduled',
                    'bundle_publish_date' => '۱۴۰۵/۰۹/۲۹', 'bundle_publish_time' => '٢١:٠٠'];
                $data = $this->publication($fields);
                $bundle = new Product($data + ['is_sellable' => true, 'is_bundle' => true, 'bundle_stock_mode' => 'automatic']);
                $this->assertSame('2026-12-20 17:30:00', $bundle->bundle_site_publish_at);
                $this->assertSame('۱۴۰۵/۰۹/۲۹ ۲۱:۰۰', SalesActivityFormat::dateTime(
                    $bundle->bundlePublicationTime()->setTimezone(BundlePublication::TIMEZONE)
                ));
                $this->assertSame(['published' => true, 'publish_date' => '2026-12-20 21:00:00'],
                    BundlePublication::siteFields($bundle));
                $this->assertTrue($bundle->allowsErpSales());
                $this->assertFalse($bundle->allowsSiteSales());
                $this->travelTo(Carbon::parse('2026-12-20 17:30:00', 'UTC'));
                $this->assertTrue($bundle->allowsSiteSales());
                $this->assertSame($data, $this->publication($fields, $bundle));
                $bundle->bundle_archived_at = now();
                $this->assertFalse($bundle->allowsSiteSales());
                $this->assertFalse($bundle->allowsErpSales());
            }
        } finally {
            $this->travelBack();
            date_default_timezone_set($previous);
        }
    }

    public function test_site_requires_a_choice_and_a_complete_valid_future_schedule(): void
    {
        $this->travelTo(Carbon::parse('2026-12-20 21:00:00', 'Asia/Tehran'));
        $this->assertFalse($this->publication([])['bundle_site_auto_publish']);
        $this->assertNull($this->publication(['bundle_channel' => 'site', 'bundle_publish_mode' => 'immediate'])['bundle_site_publish_at']);
        foreach ([
            ['unknown', null, null], ['scheduled', null, '21:01'], ['scheduled', '1405/09/29', null],
            ['scheduled', '1405/09/31', '21:01'], ['scheduled', '1405/09/29', '24:00'],
            ['scheduled', '1405/09/29', '21:60'], ['scheduled', '1405/09/29', '20:59'],
        ] as [$mode, $date, $time]) {
            try {
                $this->publication(['bundle_channel' => 'site', 'bundle_publish_mode' => $mode,
                    'bundle_publish_date' => $date, 'bundle_publish_time' => $time]);
                $this->fail('Invalid new schedule accepted');
            } catch (ValidationException $e) {
                $this->assertNotEmpty($e->errors());
            }
        }
    }
}
