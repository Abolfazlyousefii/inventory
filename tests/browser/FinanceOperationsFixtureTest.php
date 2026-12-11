<?php

namespace Tests\Browser;

use App\Models\User;
use App\Support\PermissionCatalog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\{Role, Permission};
use Tests\TestCase;

class FinanceOperationsFixtureTest extends TestCase
{
    use RefreshDatabase;
    public function test_render_authorized_and_restricted_operations_views(): void
    {
        $this->withoutVite();PermissionCatalog::syncToDatabase();
        $owner=User::factory()->create(['name'=>'مدیر مالی']);$owner->assignRole(Role::findOrCreate('Owner','web'));$owner->assignRole(Role::findOrCreate('finance','web'));
        $full=$this->actingAs($owner)->get(route('finance.operations.index'))->assertOk()->assertSee('data-tool="calendar"',false)->assertSee('data-tool="calculator"',false);
        file_put_contents(base_path('tmp/finance-operations-fixture.html'),$full->getContent());
        $reader=User::factory()->create();$role=Role::findOrCreate('OperationsBrowserReader','web');$role->givePermissionTo(Permission::query()->where('key','page.finance.accounts')->firstOrFail());$reader->assignRole($role);
        $restricted=$this->actingAs($reader)->get(route('finance.operations.index'))->assertOk()->assertDontSee('data-tool="calendar"',false)->assertSee('data-tool="calculator"',false);
        file_put_contents(base_path('tmp/finance-operations-restricted-fixture.html'),$restricted->getContent());
        $this->get(route('finance.saeidian-cheques.index'))->assertForbidden();
    }
}
