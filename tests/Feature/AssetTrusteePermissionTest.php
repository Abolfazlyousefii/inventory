<?php

namespace Tests\Feature;

use App\Models\AssetDocument;
use App\Models\AssetPersonnel;
use App\Models\User;
use App\Support\PermissionCatalog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class AssetTrusteePermissionTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        PermissionCatalog::syncToDatabase();
        $this->artisan('permissions:sync')->assertSuccessful();
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function test_page_assets_alone_can_view_asset_pages_but_cannot_run_document_actions(): void
    {
        $user = $this->userWithRolePermissions(['page.assets']);
        $document = $this->assetDocument();

        $this->actingAs($user)->get(route('asset.hub'))->assertOk();
        $this->actingAs($user)->get(route('asset.documents.index'))->assertOk();
        $this->actingAs($user)->get(route('asset.documents.show', $document))->assertOk();

        $this->actingAs($user)->get(route('asset.documents.create'))->assertForbidden();
        $this->actingAs($user)->post(route('asset.documents.store'), [])->assertForbidden();
        $this->actingAs($user)->get(route('asset.documents.edit', $document))->assertForbidden();
        $this->actingAs($user)->put(route('asset.documents.update', $document), [])->assertForbidden();
        $this->actingAs($user)->patch(route('asset.documents.finalize', $document))->assertForbidden();
        $this->actingAs($user)->patch(route('asset.documents.cancel', $document))->assertForbidden();
        $this->actingAs($user)->get(route('asset.documents.print', $document))->assertForbidden();
        $this->actingAs($user)->get(route('asset.codes.search'))->assertForbidden();
        $this->actingAs($user)->get(route('asset.codes.find', ['code' => '1234']))->assertForbidden();
    }

    public function test_asset_document_action_permissions_unlock_only_their_own_operations(): void
    {
        $creator = $this->userWithRolePermissions(['page.assets', 'assets.documents.create']);
        $this->actingAs($creator)->get(route('asset.documents.create'))->assertOk();

        $editor = $this->userWithRolePermissions(['page.assets', 'assets.documents.edit']);
        $editableDocument = $this->assetDocument();
        $this->actingAs($editor)->get(route('asset.documents.edit', $editableDocument))->assertOk();

        $confirmer = $this->userWithRolePermissions(['page.assets', 'assets.documents.confirm']);
        $finalizeDocument = $this->assetDocument(['status' => AssetDocument::STATUS_DRAFT]);
        $this->actingAs($confirmer)
            ->from(route('asset.documents.show', $finalizeDocument))
            ->patch(route('asset.documents.finalize', $finalizeDocument))
            ->assertRedirect();
        $this->assertSame(AssetDocument::STATUS_FINALIZED, $finalizeDocument->fresh()->status);

        $canceller = $this->userWithRolePermissions(['page.assets', 'assets.documents.cancel']);
        $cancelDocument = $this->assetDocument(['status' => AssetDocument::STATUS_DRAFT]);
        $this->actingAs($canceller)
            ->from(route('asset.documents.show', $cancelDocument))
            ->patch(route('asset.documents.cancel', $cancelDocument))
            ->assertRedirect();
        $this->assertSame(AssetDocument::STATUS_CANCELLED, $cancelDocument->fresh()->status);

        $printer = $this->userWithRolePermissions(['page.assets', 'assets.documents.print']);
        $printDocument = $this->assetDocument();
        $this->actingAs($printer)->get(route('asset.documents.print', $printDocument))->assertOk();

        $searcher = $this->userWithRolePermissions(['page.assets', 'assets.codes.search']);
        $this->actingAs($searcher)->get(route('asset.codes.search'))->assertOk();
    }

    public function test_asset_action_permission_without_page_assets_cannot_enter_asset_workflow(): void
    {
        $user = $this->userWithRolePermissions(['assets.documents.create']);

        $this->actingAs($user)->get(route('asset.documents.create'))->assertForbidden();
    }

    public function test_asset_document_trustee_picker_only_lists_active_asset_personnel_with_active_user_accounts(): void
    {
        $creator = $this->userWithRolePermissions(['page.assets', 'assets.documents.create']);

        $eligible = User::factory()->create(['name' => 'امین اموال فعال', 'is_active' => true]);
        $this->assetPersonnelFor($eligible, true);

        User::factory()->create(['name' => 'کاربر فعال بدون پرونده اموال', 'is_active' => true]);

        $inactivePersonnelUser = User::factory()->create(['name' => 'پرسنل غیرفعال', 'is_active' => true]);
        $this->assetPersonnelFor($inactivePersonnelUser, false);

        $inactiveUser = User::factory()->create(['name' => 'کاربر غیرفعال', 'is_active' => false]);
        $this->assetPersonnelFor($inactiveUser, true);

        $response = $this->actingAs($creator)->get(route('asset.documents.create'))->assertOk();

        $response->assertSee('امین اموال فعال')
            ->assertDontSee('کاربر فعال بدون پرونده اموال')
            ->assertDontSee('پرسنل غیرفعال')
            ->assertDontSee('کاربر غیرفعال');
    }

    public function test_asset_document_rejects_trustees_without_an_active_asset_personnel_record(): void
    {
        $creator = $this->userWithRolePermissions(['page.assets', 'assets.documents.create']);
        $unregisteredUser = User::factory()->create(['is_active' => true]);

        $this->actingAs($creator)
            ->from(route('asset.documents.create'))
            ->post(route('asset.documents.store'), [
                'document_date' => now()->toDateString(),
                'trustee_user_id' => $unregisteredUser->id,
                'items' => [[
                    'item_name' => 'لپ‌تاپ تست',
                    'quantity' => 1,
                    'asset_codes_input' => '7314',
                ]],
            ])
            ->assertSessionHasErrors('trustee_user_id');

        $this->assertDatabaseMissing('asset_personnel', ['user_id' => $unregisteredUser->id]);
    }

    public function test_asset_document_uses_existing_active_asset_personnel_record_without_creating_a_duplicate(): void
    {
        $creator = $this->userWithRolePermissions(['page.assets', 'assets.documents.create']);
        $trustee = User::factory()->create(['name' => 'امین ثبت‌شده', 'is_active' => true]);
        $personnel = $this->assetPersonnelFor($trustee, true);

        $this->actingAs($creator)
            ->post(route('asset.documents.store'), [
                'document_date' => now()->toDateString(),
                'trustee_user_id' => $trustee->id,
                'items' => [[
                    'item_name' => 'مانیتور تست',
                    'quantity' => 1,
                    'asset_codes_input' => '7315',
                ]],
            ])
            ->assertRedirect();

        $this->assertDatabaseHas('asset_documents', [
            'trustee_user_id' => $trustee->id,
            'personnel_id' => $personnel->id,
        ]);
        $this->assertDatabaseCount('asset_personnel', 1);
    }

    private function userWithRolePermissions(array $keys): User
    {
        $role = Role::findOrCreate('AssetPermissionRole-'.str_replace('.', '-', implode('-', $keys)).'-'.bin2hex(random_bytes(3)), 'web');

        foreach ($keys as $key) {
            $role->givePermissionTo($this->permission($key));
        }

        $user = User::factory()->create();
        $user->assignRole($role);
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        return $user;
    }

    private function assetDocument(array $overrides = []): AssetDocument
    {
        $trustee = User::factory()->create(['name' => 'امین تست']);
        $personnel = AssetPersonnel::query()->create([
            'user_id' => $trustee->id,
            'user_name_snapshot' => $trustee->name,
            'full_name' => $trustee->name,
            'personnel_code' => 'TST-'.$trustee->id,
            'department' => 'انبار',
            'position' => 'امین اموال',
            'mobile' => '0912000'.str_pad((string) $trustee->id, 4, '0', STR_PAD_LEFT),
            'is_active' => true,
        ]);

        return AssetDocument::query()->create(array_merge([
            'document_number' => 'TST-'.str_pad((string) ($trustee->id), 4, '0', STR_PAD_LEFT),
            'document_date' => now()->toDateString(),
            'personnel_id' => $personnel->id,
            'trustee_user_id' => $trustee->id,
            'trustee_name_snapshot' => $trustee->name,
            'status' => AssetDocument::STATUS_DRAFT,
            'description' => 'سند تست دسترسی امین اموال',
            'created_by' => $trustee->id,
            'updated_by' => $trustee->id,
        ], $overrides));
    }

    private function assetPersonnelFor(User $user, bool $active): AssetPersonnel
    {
        return AssetPersonnel::query()->create([
            'user_id' => $user->id,
            'user_name_snapshot' => $user->name,
            'full_name' => $user->name,
            'personnel_code' => 'TST-' . $user->id,
            'department' => 'انبار',
            'position' => 'امین اموال',
            'is_active' => $active,
        ]);
    }

    private function permission(string $key): Permission
    {
        return Permission::query()->where('key', $key)->firstOrFail();
    }
}
