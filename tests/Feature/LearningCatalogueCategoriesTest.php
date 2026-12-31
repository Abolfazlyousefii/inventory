<?php

namespace Tests\Feature;

use App\Models\LearningCategory;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class LearningCatalogueCategoriesTest extends TestCase
{
    use RefreshDatabase;

    public function test_catalogue_excludes_even_active_legacy_categories_and_includes_active_custom_categories(): void
    {
        $staff = User::factory()->create(['is_active' => true, 'can_access_erp' => true]);
        $legacy = LearningCategory::create([
            'name' => 'legacy-product-filter-only', 'slug' => 'legacy-product-filter-only',
            'is_active' => true, 'is_custom' => false, 'sidebar_key' => null,
        ]);
        $custom = LearningCategory::create([
            'name' => 'custom-learning-filter-only', 'slug' => 'custom-learning-filter-only',
            'is_active' => true, 'is_custom' => true, 'sidebar_key' => null,
        ]);
        $inactive = LearningCategory::create([
            'name' => 'inactive-learning-filter-only', 'slug' => 'inactive-learning-filter-only',
            'is_active' => false, 'is_custom' => true, 'sidebar_key' => null,
        ]);

        $response = $this->actingAs($staff)->get(route('learning.index', ['category' => $legacy->id]));
        $response->assertOk()->assertViewHas('selectedCategoryId', fn ($id) => $id === null)
            ->assertViewHas('sidebarCategories', fn ($categories) => $categories->count() === 6)
            ->assertViewHas('customCategories', fn ($categories) => $categories->contains('id', $custom->id)
                && ! $categories->contains('id', $legacy->id) && ! $categories->contains('id', $inactive->id))
            ->assertSee($custom->name)->assertDontSee($legacy->name)->assertDontSee($inactive->name);

        $this->actingAs($staff)->get(route('learning.index', ['category' => $custom->id]))
            ->assertOk()->assertViewHas('selectedCategoryId', (int) $custom->id);
        $this->assertDatabaseHas('learning_categories', ['id' => $legacy->id, 'is_active' => true]);
    }
}
