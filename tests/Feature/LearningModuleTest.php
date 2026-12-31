<?php

namespace Tests\Feature;

use App\Models\LearningCategory;
use App\Models\LearningCourse;
use App\Models\LearningLesson;
use App\Models\LearningMedia;
use App\Models\User;
use App\Services\Learning\LearningS3MultipartClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Mockery;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class LearningModuleTest extends TestCase
{
    use RefreshDatabase;

    private function staff(array $attributes = []): User
    {
        return User::factory()->create($attributes + [
            'is_active' => true,
            'can_access_erp' => true,
        ]);
    }

    private function administrator(): User
    {
        $user = $this->staff();
        $role = Role::findOrCreate('admin', 'web');
        $user->assignRole($role);

        return $user;
    }

    private function publishedLesson(): LearningLesson
    {
        $category = LearningCategory::query()->where('sidebar_key', 'warehouse')->firstOrFail();
        $course = LearningCourse::create([
            'learning_category_id' => $category->id,
            'title' => 'مدیریت موجودی',
            'slug' => 'inventory-management',
            'is_published' => true,
            'sort_order' => 1,
        ]);
        $lesson = LearningLesson::create([
            'learning_course_id' => $course->id,
            'title' => 'ثبت ورود کالا',
            'slug' => 'register-stock-in',
            'description' => 'آموزش ثبت ورود کالا در سامانه.',
            'is_published' => true,
            'sort_order' => 1,
        ]);
        LearningMedia::create([
            'learning_lesson_id' => $lesson->id,
            'uploaded_by' => null,
            'kind' => 'video',
            'disk' => 'learning',
            'path' => 'videos/register-stock-in.mp4',
            'original_name' => 'register-stock-in.mp4',
            'mime_type' => 'video/mp4',
            'size_bytes' => 1024,
            'status' => 'ready',
            'is_primary' => true,
        ]);

        return $lesson;
    }

    public function test_active_erp_staff_can_browse_published_learning_content_but_not_drafts(): void
    {
        $staff = $this->staff();
        $published = $this->publishedLesson();

        $draftCategory = LearningCategory::query()->where('sidebar_key', 'finance')->firstOrFail();
        $draftCourse = LearningCourse::create([
            'learning_category_id' => $draftCategory->id,
            'title' => 'آموزش محرمانه پیش‌نویس',
            'slug' => 'private-draft-course',
            'is_published' => false,
        ]);

        $this->actingAs($staff)
            ->get(route('learning.index'))
            ->assertOk()
            ->assertSee('مدیریت موجودی')
            ->assertDontSee('sidebar-icon-learning', false)
            ->assertDontSee('آموزش محرمانه پیش‌نویس');

        $this->actingAs($staff)
            ->get(route('learning.course', $published->course->slug))
            ->assertOk()
            ->assertSee('ثبت ورود کالا');

        $this->assertDatabaseHas('learning_courses', ['id' => $draftCourse->id, 'is_published' => false]);
    }

    public function test_only_administrators_can_manage_learning_courses(): void
    {
        $staff = $this->staff();
        $category = LearningCategory::query()->where('sidebar_key', 'personnel')->firstOrFail();
        $this->actingAs($staff)
            ->post(route('learning.admin.courses.store'), [
                'learning_category_id' => $category->id,
                'title' => 'آموزش مرخصی',
            ])
            ->assertForbidden();

        $admin = $this->administrator();
        $this->actingAs($admin)
            ->post(route('learning.admin.courses.store'), [
                'learning_category_id' => $category->id,
                'title' => 'آموزش مرخصی',
            ])
            ->assertRedirect();

        $this->assertDatabaseHas('learning_courses', ['title' => 'آموزش مرخصی', 'learning_category_id' => $category->id]);
    }

    public function test_learning_categories_are_the_sidebar_sections_not_product_categories(): void
    {
        $admin = $this->administrator();
        $this->assertSame(6, LearningCategory::query()->forSidebarSections()->count());
        $legacyProductCategory = LearningCategory::create([
            'name' => 'آداپتور',
            'slug' => 'adapter-legacy',
            'is_active' => false,
            'sort_order' => 1,
        ]);

        $this->actingAs($admin)
            ->get(route('learning.admin.index'))
            ->assertOk()
            ->assertSee('کالاهای آریا')
            ->assertSee(config('app.warehouse_section_name', 'انبارداری شرکت آریا'))
            ->assertSee('بازرگانی و فروش')
            ->assertSee('مالی')
            ->assertSee('پرسنل و همکاری')
            ->assertSee('پیکربندی')
            ->assertSee('بخش‌های اصلی سامانه')
            ->assertSee('دسته‌های آموزشی')
            ->assertSee('نام دسته')
            ->assertDontSee('آداپتور');

        $this->actingAs($admin)
            ->post(route('learning.admin.courses.store'), [
                'learning_category_id' => $legacyProductCategory->id,
                'title' => 'آموزش دسته قدیمی',
            ])
            ->assertSessionHasErrors('learning_category_id');
    }

    public function test_admin_can_create_custom_learning_categories_without_changing_sidebar_sections(): void
    {
        $admin = $this->administrator();
        $this->assertSame(6, LearningCategory::query()->forSidebarSections()->count());

        $this->actingAs($admin)
            ->post(route('learning.admin.categories.store'), [
                'name' => 'آموزش اختصاصی مدیریت',
                'description' => 'دسته آموزشی مستقل از منوی اصلی سامانه',
                'sort_order' => 10,
            ])
            ->assertRedirect(route('learning.admin.index'));

        $this->assertDatabaseHas('learning_categories', [
            'name' => 'آموزش اختصاصی مدیریت',
            'sidebar_key' => null,
            'is_custom' => true,
            'is_active' => true,
        ]);
        $this->assertSame(6, LearningCategory::query()->forSidebarSections()->count());

        $this->actingAs($admin)
            ->get(route('learning.admin.index'))
            ->assertOk()
            ->assertSee('بخش‌های اصلی سامانه')
            ->assertSee('دسته‌های آموزشی')
            ->assertSee('آموزش اختصاصی مدیریت');
    }

    public function test_fixed_sidebar_sections_cannot_be_renamed_or_deleted_from_learning_admin(): void
    {
        $admin = $this->administrator();
        $section = LearningCategory::query()->where('sidebar_key', 'personnel')->firstOrFail();

        $this->actingAs($admin)
            ->put(route('learning.admin.categories.update', $section), [
                'name' => 'منوی جدید',
                'is_active' => '0',
            ])
            ->assertNotFound();

        $this->actingAs($admin)
            ->delete(route('learning.admin.categories.destroy', $section))
            ->assertNotFound();

        $this->assertDatabaseHas('learning_categories', [
            'id' => $section->id,
            'sidebar_key' => 'personnel',
            'is_active' => true,
        ]);
        $this->assertSame(6, LearningCategory::query()->forSidebarSections()->count());
    }

    public function test_custom_learning_category_can_be_used_for_published_courses_and_lessons(): void
    {
        $admin = $this->administrator();
        $this->actingAs($admin)->post(route('learning.admin.categories.store'), [
            'name' => 'آموزش‌های منابع انسانی',
        ])->assertRedirect(route('learning.admin.index'));

        $category = LearningCategory::query()->where('name', 'آموزش‌های منابع انسانی')->firstOrFail();
        $this->actingAs($admin)->post(route('learning.admin.courses.store'), [
            'learning_category_id' => $category->id,
            'title' => 'فرآیندهای داخلی شرکت',
        ])->assertRedirect();

        $course = LearningCourse::query()->where('title', 'فرآیندهای داخلی شرکت')->firstOrFail();
        $this->actingAs($admin)->post(route('learning.admin.lessons.store'), [
            'learning_course_id' => $course->id,
            'title' => 'ثبت درخواست داخلی',
        ])->assertRedirect();

        $lesson = LearningLesson::query()->where('title', 'ثبت درخواست داخلی')->firstOrFail();
        LearningMedia::create([
            'learning_lesson_id' => $lesson->id,
            'uploaded_by' => $admin->id,
            'kind' => 'video',
            'disk' => 'learning',
            'path' => 'videos/custom-category-lesson.mp4',
            'original_name' => 'custom-category-lesson.mp4',
            'mime_type' => 'video/mp4',
            'size_bytes' => 1024,
            'status' => 'ready',
            'is_primary' => true,
        ]);

        $this->actingAs($admin)->put(route('learning.admin.lessons.update', $lesson), [
            'learning_course_id' => $course->id,
            'title' => $lesson->title,
            'is_published' => '1',
        ])->assertRedirect();

        $this->actingAs($admin)->put(route('learning.admin.courses.update', $course), [
            'learning_category_id' => $category->id,
            'title' => $course->title,
            'is_published' => '1',
        ])->assertRedirect();

        $this->assertDatabaseHas('learning_lessons', ['id' => $lesson->id, 'is_published' => true]);
        $this->assertTrue(LearningCourse::query()->published()->whereKey($course->id)->exists());

        $staff = $this->staff();
        $this->actingAs($staff)
            ->get(route('learning.index'))
            ->assertOk()
            ->assertSee('فرآیندهای داخلی شرکت')
            ->assertSee('آموزش‌های منابع انسانی');
    }

    public function test_custom_categories_can_be_edited_but_not_deleted_while_courses_exist(): void
    {
        $admin = $this->administrator();
        $this->actingAs($admin)->post(route('learning.admin.categories.store'), [
            'name' => 'آموزش سفارشی',
        ])->assertRedirect();

        $category = LearningCategory::query()->where('name', 'آموزش سفارشی')->firstOrFail();
        $this->actingAs($admin)->put(route('learning.admin.categories.update', $category), [
            'name' => 'آموزش سفارشی ویرایش‌شده',
            'is_active' => '1',
        ])->assertRedirect(route('learning.admin.index'));

        $category->refresh();
        $course = LearningCourse::create([
            'learning_category_id' => $category->id,
            'title' => 'دوره آزمایشی',
            'slug' => 'custom-category-test-course',
        ]);

        $this->actingAs($admin)
            ->delete(route('learning.admin.categories.destroy', $category))
            ->assertSessionHas('error');

        $this->assertDatabaseHas('learning_categories', ['id' => $category->id]);
        $this->assertDatabaseHas('learning_courses', ['id' => $course->id]);
    }

    public function test_personal_notes_and_ratings_are_isolated_per_user(): void
    {
        $lesson = $this->publishedLesson();
        $first = $this->staff();
        $second = $this->staff();

        $this->actingAs($first)
            ->postJson(route('learning.notes.store', $lesson), ['content' => 'نکته اختصاصی من'])
            ->assertOk();
        $this->actingAs($first)
            ->postJson(route('learning.ratings.store', $lesson), ['rating' => 5])
            ->assertOk();

        $this->actingAs($second)
            ->get(route('learning.lesson', $lesson->slug))
            ->assertOk()
            ->assertDontSee('نکته اختصاصی من');

        $this->actingAs($first)
            ->get(route('learning.lesson', $lesson->slug))
            ->assertOk()
            ->assertSee('نکته اختصاصی من');

        $this->assertDatabaseHas('learning_notes', [
            'user_id' => $first->id,
            'learning_lesson_id' => $lesson->id,
            'content' => 'نکته اختصاصی من',
        ]);
        $this->assertDatabaseHas('learning_ratings', [
            'user_id' => $first->id,
            'learning_lesson_id' => $lesson->id,
            'rating' => 5,
        ]);
        $this->assertDatabaseMissing('learning_notes', [
            'user_id' => $second->id,
            'learning_lesson_id' => $lesson->id,
        ]);
    }

    public function test_video_progress_is_saved_and_lesson_is_completed_near_the_end(): void
    {
        $lesson = $this->publishedLesson();
        $staff = $this->staff();

        $this->actingAs($staff)
            ->postJson(route('learning.progress.update', $lesson), [
                'position' => 42,
                'duration' => 100,
                'completed' => false,
            ])
            ->assertOk()
            ->assertJson(['progress_percent' => 42, 'completed' => false]);

        $this->actingAs($staff)
            ->postJson(route('learning.progress.update', $lesson), [
                'position' => 92,
                'duration' => 100,
                'completed' => false,
            ])
            ->assertOk()
            ->assertJson(['progress_percent' => 92, 'completed' => true]);

        $this->assertDatabaseHas('learning_progress', [
            'user_id' => $staff->id,
            'learning_lesson_id' => $lesson->id,
            'last_position_seconds' => 92,
        ]);
    }

    public function test_published_lesson_requires_a_ready_primary_video(): void
    {
        $admin = $this->administrator();
        $category = LearningCategory::query()->where('sidebar_key', 'sales')->firstOrFail();
        $course = LearningCourse::create([
            'learning_category_id' => $category->id,
            'title' => 'مدیریت فروش',
            'slug' => 'sales-management',
            'is_published' => false,
        ]);
        $lesson = LearningLesson::create([
            'learning_course_id' => $course->id,
            'title' => 'ثبت سفارش',
            'slug' => 'register-order',
            'is_published' => false,
        ]);

        $this->actingAs($admin)
            ->put(route('learning.admin.lessons.update', $lesson), [
                'learning_course_id' => $course->id,
                'title' => 'ثبت سفارش',
                'is_published' => '1',
            ])
            ->assertSessionHasErrors('is_published');

        $this->assertDatabaseHas('learning_lessons', ['id' => $lesson->id, 'is_published' => false]);
    }

    public function test_floating_player_and_picture_in_picture_settings_are_per_video_and_opt_in(): void
    {
        $staff = $this->staff();
        $lesson = $this->publishedLesson();
        $secondLesson = LearningLesson::create([
            'learning_course_id' => $lesson->learning_course_id,
            'title' => 'ویرایش مشخصات کالا',
            'slug' => 'edit-product-details',
            'is_published' => true,
            'sort_order' => 2,
        ]);

        $this->actingAs($staff)
            ->get(route('learning.preferences.edit'))
            ->assertRedirect(route('learning.index'));

        $this->actingAs($staff)
            ->putJson(route('learning.lesson-preferences.update', $lesson), [
                'mini_player_enabled' => '1',
                'pip_enabled' => '1',
            ])
            ->assertOk()
            ->assertJson(['mini_player_enabled' => true, 'pip_enabled' => true]);

        $this->assertDatabaseHas('learning_lesson_preferences', [
            'user_id' => $staff->id,
            'learning_lesson_id' => $lesson->id,
            'mini_player_enabled' => true,
            'pip_enabled' => true,
        ]);

        $this->assertDatabaseMissing('learning_lesson_preferences', [
            'user_id' => $staff->id,
            'learning_lesson_id' => $secondLesson->id,
        ]);

        $this->actingAs($staff)
            ->get(route('learning.lesson', $lesson->slug))
            ->assertOk()
            ->assertSee('data-learning-lesson-preferences', false)
            ->assertSee('name="mini_player_enabled" value="1" checked', false)
            ->assertSee('name="pip_enabled" value="1" checked', false);

        $this->actingAs($staff)
            ->get(route('learning.mini-player', $lesson->slug))
            ->assertOk();

        $this->actingAs($staff)
            ->get(route('learning.mini-player', $secondLesson->slug))
            ->assertNotFound();
    }


    public function test_learning_admin_uses_three_compact_panels_and_places_video_upload_with_lesson_details(): void
    {
        $admin = $this->administrator();

        $response = $this->actingAs($admin)->get(route('learning.admin.index'));

        $response->assertOk()
            ->assertSee('data-learning-admin-step="categories"', false)
            ->assertSee('data-learning-admin-step="courses"', false)
            ->assertSee('data-learning-admin-step="lessons"', false)
            ->assertSee('data-learning-create-lesson', false)
            ->assertSee('data-learning-video-upload', false)
            ->assertDontSee('data-learning-sidebar-sections-panel', false);

        $this->assertSame(3, substr_count($response->getContent(), 'data-learning-admin-step='));
        $this->assertMatchesRegularExpression(
            '/<form[^>]*data-learning-create-lesson[\s\S]*?data-learning-video-upload[\s\S]*?<\/form>/',
            $response->getContent(),
        );
    }

    public function test_existing_lesson_video_upload_is_inside_the_same_form_as_title_and_description(): void
    {
        $admin = $this->administrator();
        $lesson = $this->publishedLesson();

        $response = $this->actingAs($admin)->get(route('learning.admin.lessons.edit', $lesson));
        $response->assertOk();

        $html = $response->getContent();
        $formStart = strpos($html, 'data-learning-lesson-form');
        $upload = strpos($html, 'data-learning-video-upload');
        $formEnd = $upload === false ? false : strpos($html, '</form>', $upload);

        $this->assertNotFalse($formStart);
        $this->assertNotFalse($upload);
        $this->assertNotFalse($formEnd);
        $this->assertTrue($formStart < $upload && $upload < $formEnd);
    }

    public function test_large_video_upload_is_initialized_as_resumable_multipart_not_single_put(): void
    {
        $admin = $this->administrator();
        $category = LearningCategory::query()->where('sidebar_key', 'warehouse')->firstOrFail();
        $course = LearningCourse::create([
            'learning_category_id' => $category->id,
            'title' => 'مدیریت انبار',
            'slug' => 'warehouse-management-multipart',
            'is_published' => false,
        ]);
        $lesson = LearningLesson::create([
            'learning_course_id' => $course->id,
            'title' => 'ثبت ورود کالا',
            'slug' => 'register-inbound-multipart',
            'is_published' => false,
        ]);

        config(['learning.multipart_relay_part_size_mb' => 8]);
        $multipart = Mockery::mock(LearningS3MultipartClient::class);
        $multipart->shouldReceive('initiate')
            ->once()
            ->with('learning', Mockery::type('string'), 'video/mp4')
            ->andReturn('arvan-multipart-upload-id');
        $this->app->instance(LearningS3MultipartClient::class, $multipart);

        $this->actingAs($admin)
            ->postJson(route('learning.admin.lessons.video-multipart.initiate', $lesson), [
                'file_name' => 'training.mp4',
                'mime_type' => 'video/mp4',
                'size_bytes' => 886 * 1024 * 1024,
            ])
            ->assertCreated()
            ->assertJsonPath('part_size_bytes', 8 * 1024 * 1024)
            ->assertJsonPath('part_count', 111)
            ->assertJsonStructure(['media_id', 'part_size_bytes', 'part_count']);

        $this->assertDatabaseHas('learning_media', [
            'learning_lesson_id' => $lesson->id,
            'kind' => 'video',
            'status' => 'pending',
            'multipart_upload_id' => 'arvan-multipart-upload-id',
        ]);
    }

    public function test_multipart_upload_part_urls_are_signed_only_for_owned_pending_media(): void
    {
        $admin = $this->administrator();
        $lesson = $this->publishedLesson();
        $media = LearningMedia::create([
            'learning_lesson_id' => $lesson->id,
            'uploaded_by' => $admin->id,
            'kind' => 'video',
            'disk' => 'learning',
            'path' => 'videos/'.$lesson->id.'/multipart.mp4',
            'original_name' => 'multipart.mp4',
            'mime_type' => 'video/mp4',
            'size_bytes' => 64 * 1024 * 1024,
            'status' => 'pending',
            'is_primary' => false,
            'multipart_upload_id' => 'upload-session-123',
            'upload_expires_at' => now()->addHours(24),
        ]);

        $multipart = Mockery::mock(LearningS3MultipartClient::class);
        $multipart->shouldReceive('presignPart')->twice()->andReturn(
            'https://storage.example.test/part-1',
            'https://storage.example.test/part-2',
        );
        $this->app->instance(LearningS3MultipartClient::class, $multipart);

        $this->actingAs($admin)
            ->postJson(route('learning.admin.lessons.video-multipart.parts', [$lesson, $media]), [
                'part_numbers' => [1, 2],
            ])
            ->assertOk()
            ->assertJsonCount(2, 'parts')
            ->assertJsonPath('parts.0.part_number', 1)
            ->assertJsonPath('parts.1.part_number', 2);

        $otherUser = $this->administrator();
        $this->actingAs($otherUser)
            ->postJson(route('learning.admin.lessons.video-multipart.parts', [$lesson, $media]), [
                'part_numbers' => [1],
            ])
            ->assertNotFound();
    }


    public function test_multipart_video_cannot_be_finalized_until_every_expected_part_is_uploaded(): void
    {
        $admin = $this->administrator();
        $lesson = $this->publishedLesson();
        $partSize = 5 * 1024 * 1024;
        config(['learning.multipart_part_size_mb' => 5]);
        $media = LearningMedia::create([
            'learning_lesson_id' => $lesson->id,
            'uploaded_by' => $admin->id,
            'kind' => 'video',
            'disk' => 'learning',
            'path' => 'videos/'.$lesson->id.'/incomplete.mp4',
            'original_name' => 'incomplete.mp4',
            'mime_type' => 'video/mp4',
            'size_bytes' => $partSize + 1024,
            'status' => 'pending',
            'is_primary' => false,
            'multipart_upload_id' => 'incomplete-session',
            'upload_expires_at' => now()->addHours(24),
        ]);

        $multipart = Mockery::mock(LearningS3MultipartClient::class);
        $multipart->shouldReceive('listParts')->once()->andReturn([
            ['PartNumber' => 1, 'Size' => $partSize, 'ETag' => '"part-one"'],
        ]);
        $multipart->shouldNotReceive('complete');
        $this->app->instance(LearningS3MultipartClient::class, $multipart);

        $this->actingAs($admin)
            ->postJson(route('learning.admin.lessons.video-multipart.complete', [$lesson, $media]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('video');

        $this->assertDatabaseHas('learning_media', [
            'id' => $media->id,
            'status' => 'pending',
            'multipart_upload_id' => 'incomplete-session',
        ]);
    }

    public function test_multipart_video_becomes_ready_only_after_server_verifies_and_completes_all_parts(): void
    {
        $admin = $this->administrator();
        $lesson = $this->publishedLesson();
        $partSize = 5 * 1024 * 1024;
        $totalSize = $partSize + 1024;
        config(['learning.multipart_part_size_mb' => 5]);
        $media = LearningMedia::create([
            'learning_lesson_id' => $lesson->id,
            'uploaded_by' => $admin->id,
            'kind' => 'video',
            'disk' => 'learning',
            'path' => 'videos/'.$lesson->id.'/complete.mp4',
            'original_name' => 'complete.mp4',
            'mime_type' => 'video/mp4',
            'size_bytes' => $totalSize,
            'status' => 'pending',
            'is_primary' => false,
            'multipart_upload_id' => 'complete-session',
            'upload_expires_at' => now()->addHours(24),
        ]);

        $multipart = Mockery::mock(LearningS3MultipartClient::class);
        $multipart->shouldReceive('listParts')->once()->andReturn([
            ['PartNumber' => 1, 'Size' => $partSize, 'ETag' => '"part-one"'],
            ['PartNumber' => 2, 'Size' => 1024, 'ETag' => '"part-two"'],
        ]);
        $multipart->shouldReceive('complete')->once()->with(
            'learning',
            $media->path,
            'complete-session',
            [
                ['PartNumber' => 1, 'ETag' => '"part-one"'],
                ['PartNumber' => 2, 'ETag' => '"part-two"'],
            ],
        );
        $multipart->shouldReceive('objectSize')->once()->andReturn($totalSize);
        $this->app->instance(LearningS3MultipartClient::class, $multipart);

        $this->actingAs($admin)
            ->postJson(route('learning.admin.lessons.video-multipart.complete', [$lesson, $media]), [
                'duration_seconds' => 125,
            ])
            ->assertOk()
            ->assertJson(['ok' => true]);

        $this->assertDatabaseHas('learning_media', [
            'id' => $media->id,
            'status' => 'ready',
            'is_primary' => true,
            'multipart_upload_id' => null,
            'size_bytes' => $totalSize,
        ]);
        $this->assertDatabaseHas('learning_lessons', [
            'id' => $lesson->id,
            'duration_seconds' => 125,
        ]);
    }

    public function test_new_course_returns_to_video_form_with_course_selected(): void
    {
        $admin = $this->administrator();
        $category = LearningCategory::query()->where('sidebar_key', 'warehouse')->firstOrFail();
        $response = $this->actingAs($admin)->post(route('learning.admin.courses.store'), [
            'learning_category_id' => $category->id,
            'title' => 'New course for videos',
        ]);
        $course = LearningCourse::where('title', 'New course for videos')->firstOrFail();
        $response->assertRedirect(route('learning.admin.index', ['course' => $course->id]).'#learning-new-video');
        $this->get(route('learning.admin.index', ['course' => $course->id]))
            ->assertOk()->assertSee('id="learning-new-video"', false)
            ->assertSee('value="'.$course->id.'" selected', false)
            ->assertSee('data-learning-select-file', false);
    }

    public function test_same_origin_relay_checks_ownership_and_exact_chunk_length(): void
    {
        $admin = $this->administrator();
        $lesson = $this->publishedLesson();
        $body = 'sample-last-part';
        $media = LearningMedia::create([
            'learning_lesson_id' => $lesson->id, 'uploaded_by' => $admin->id,
            'kind' => 'video', 'disk' => 'learning', 'path' => 'videos/test-relay.mp4',
            'original_name' => 'test-relay.mp4', 'mime_type' => 'video/mp4',
            'size_bytes' => strlen($body), 'status' => 'pending', 'is_primary' => false,
            'multipart_upload_id' => 'relay-session', 'multipart_part_size_bytes' => 8 * 1024 * 1024,
            'upload_expires_at' => now()->addHour(),
        ]);
        $url = route('learning.admin.lessons.video-multipart.upload-part', [$lesson, $media, 1]);
        $server = ['CONTENT_TYPE' => 'application/octet-stream', 'HTTP_ACCEPT' => 'application/json', 'HTTP_X_CSRF_TOKEN' => 'learning-test-token'];
        $multipart = Mockery::mock(LearningS3MultipartClient::class);
        $multipart->shouldReceive('uploadPart')->once()->withArgs(function ($disk, $path, $id, $part, $stream, $length) use ($body, $media) {
            return $disk === 'learning' && $path === $media->path && $id === 'relay-session' && $part === 1 && $length === strlen($body) && stream_get_contents($stream) === $body;
        });
        $this->app->instance(LearningS3MultipartClient::class, $multipart);
        $this->actingAs($this->administrator())->call('PUT', $url, [], [], [], $server, $body)->assertNotFound();
        $this->actingAs($admin)->call('PUT', $url, [], [], [], $server, 'short')->assertUnprocessable();
        $this->actingAs($admin)->call('PUT', $url, [], [], [], $server, $body)->assertOk()->assertJsonPath('part_number', 1);
        $this->assertDatabaseHas('learning_media', ['id' => $media->id, 'status' => 'pending', 'is_primary' => false]);
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->withSession(['_token' => 'learning-test-token']);
        $this->withHeader('X-CSRF-TOKEN', 'learning-test-token');
        Storage::fake('learning');
        Storage::disk('learning')->buildTemporaryUrlsUsing(
            fn (string $path, $expiration, array $options = []): string => 'https://storage.example.test/'.$path
        );
    }
}
