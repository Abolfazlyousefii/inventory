<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\DashboardWorkspaceService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CorrespondenceDashboardTest extends TestCase
{
    use RefreshDatabase;

    public function test_active_erp_staff_have_a_secondary_correspondence_shortcut(): void
    {
        $user = User::factory()->create([
            'organization_level' => 'staff',
            'is_active' => true,
            'can_access_erp' => true,
        ]);

        $cards = collect(app(DashboardWorkspaceService::class)->cards($user));
        $matches = $cards->where('route', 'correspondence.index');

        $this->assertCount(1, $matches);
        $card = $matches->first();
        $this->assertFalse($card['primary']);
        $this->assertSame('مکاتبات اداری', $card['title']);
        $this->assertSame(route('correspondence.index'), $card['url']);
    }

    public function test_site_only_and_inactive_users_have_no_correspondence_shortcut(): void
    {
        foreach ([
            ['is_active' => true, 'can_access_erp' => false],
            ['is_active' => false, 'can_access_erp' => true],
        ] as $attributes) {
            $user = User::factory()->create($attributes);
            $cards = collect(app(DashboardWorkspaceService::class)->cards($user));
            $this->assertFalse($cards->contains('route', 'correspondence.index'));
        }
    }
}
