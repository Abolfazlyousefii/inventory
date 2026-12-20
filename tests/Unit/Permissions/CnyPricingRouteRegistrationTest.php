<?php

namespace Tests\Unit\Permissions;

use App\Http\Middleware\ProtectPersonnelCsrf;
use App\Support\PageAccessCatalog;
use App\Support\PermissionCatalog;
use Illuminate\Console\Scheduling\Schedule;
use Tests\TestCase;

class CnyPricingRouteRegistrationTest extends TestCase
{
    public function test_management_routes_are_registered_and_owned_by_the_dedicated_page(): void
    {
        $expected = [
            'index' => ['GET', 'admin/cny-pricing'],
            'preview' => ['POST', 'admin/cny-pricing/preview'],
            'update' => ['POST', 'admin/cny-pricing'],
        ];

        foreach ($expected as $action => [$method, $uri]) {
            $name = 'admin.cny-pricing.'.$action;
            $route = app('router')->getRoutes()->getByName($name);
            $this->assertNotNull($route, 'Missing route: '.$name);
            $this->assertSame($uri, $route->uri());
            $this->assertContains($method, $route->methods());
            $this->assertContains('auth', $route->gatherMiddleware());
            $this->assertContains('page.access:settings.cny_pricing', $route->gatherMiddleware());
            $this->assertContains(ProtectPersonnelCsrf::class, $route->gatherMiddleware());
            $this->assertSame(['page.settings.cny_pricing'], PageAccessCatalog::permissionsForRoute($name));
            $this->assertArrayNotHasKey($name, PermissionCatalog::routePermissions());
        }

        $this->assertContains('page.settings.cny_pricing', PermissionCatalog::activeKeys());
    }

    public function test_only_the_dynamic_cny_scheduler_is_registered(): void
    {
        // Inspect registered events only. Never invoke scheduled tasks in this test.
        $events = collect(app(Schedule::class)->events());
        $dynamic = $events->filter(fn ($event) => $event->description === 'cny-dynamic-pricing');
        $this->assertCount(1, $dynamic);
        $this->assertSame('* * * * *', $dynamic->first()->expression);
        $this->assertCount(0, $events->filter(fn ($event) => in_array($event->description, ['cny-reprice', 'cny-nobitex-update'], true)));
    }
}
