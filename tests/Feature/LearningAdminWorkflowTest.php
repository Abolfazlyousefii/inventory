<?php

namespace Tests\Feature;

use App\Models\LearningCategory;
use App\Models\LearningCourse;
use App\Models\LearningLesson;
use App\Models\LearningMedia;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class LearningAdminWorkflowTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->withSession(['_token' => 'learning-workflow-token']);
        $this->withHeader('X-CSRF-TOKEN', 'learning-workflow-token');
        Storage::fake('learning');
        Storage::disk('learning')->buildTemporaryUrlsUsing(fn ($path, $expiration, $options = []) => 'https://storage.example.test/'.$path);
    }

    private function user(bool $admin = false): User
    {
        $user = User::factory()->create(['is_active' => true, 'can_access_erp' => true]);
        if ($admin) {
            $user->assignRole(Role::findOrCreate('admin', 'web'));
        }
        return $user;
    }

    private function lesson(bool $published = false): LearningLesson
    {
        $course = LearningCourse::create([
            'learning_category_id' => LearningCategory::where('sidebar_key', 'warehouse')->firstOrFail()->id,
            'title' => 'Workflow course', 'slug' => 'workflow-course', 'is_published' => false,
        ]);
        $lesson = LearningLesson::create([
            'learning_course_id' => $course->id, 'title' => 'Workflow video', 'slug' => 'workflow-video', 'is_published' => $published,
        ]);
        Storage::disk('learning')->put('videos/workflow.mp4', 'test');
        LearningMedia::create([
            'learning_lesson_id' => $lesson->id, 'kind' => 'video', 'disk' => 'learning', 'path' => 'videos/workflow.mp4',
            'original_name' => 'workflow.mp4', 'mime_type' => 'video/mp4', 'size_bytes' => 4, 'status' => 'ready', 'is_primary' => true,
        ]);
        return $lesson;
    }

    public function test_admin_preview_works_for_drafts_without_exposing_them_to_staff(): void
    {
        $lesson = $this->lesson();
        $url = route('learning.admin.lessons.preview', $lesson);
        $this->actingAs($this->user(true))->get($url)->assertOk()
            ->assertSee('پیش‌نمایش مدیر')->assertSee('https://storage.example.test/videos/workflow.mp4')
            ->assertDontSee('data-learning-note-form', false);
        $this->get(route('learning.admin.lessons.edit', $lesson))->assertOk()->assertSee($url);
        $this->actingAs($this->user())->get($url)->assertForbidden();
        $this->get(route('learning.lesson', $lesson->slug))->assertNotFound();
        $this->assertFalse($lesson->fresh()->is_published);
    }

    public function test_upload_creation_response_points_to_filtered_video_list(): void
    {
        $lesson = $this->lesson();
        $this->actingAs($this->user(true))->postJson(route('learning.admin.lessons.store'), [
            'learning_course_id' => $lesson->learning_course_id, 'title' => 'Second lesson',
        ])->assertCreated()->assertJsonPath('list_url', route('learning.admin.index', ['course' => $lesson->learning_course_id]).'#learning-video-list');
        $this->get(route('learning.admin.index', ['course' => $lesson->learning_course_id]))
            ->assertOk()->assertSee('id="learning-video-list"', false)->assertSee('Second lesson')
            ->assertSee(route('learning.admin.lessons.edit', $lesson))
            ->assertSee(route('learning.admin.lessons.destroy', $lesson));
    }

    public function test_deleting_lesson_removes_video_and_attachment_and_returns_to_list(): void
    {
        $lesson = $this->lesson(true);
        Storage::disk('learning')->put('attachments/workflow.pdf', 'pdf');
        LearningMedia::create([
            'learning_lesson_id' => $lesson->id, 'kind' => 'attachment', 'disk' => 'learning', 'path' => 'attachments/workflow.pdf',
            'original_name' => 'workflow.pdf', 'status' => 'ready', 'is_primary' => false,
        ]);
        $this->actingAs($this->user(true))->post(route('learning.admin.lessons.destroy', $lesson), [
            '_method' => 'DELETE', '_token' => 'learning-workflow-token',
        ])->assertRedirect(route('learning.admin.index', ['course' => $lesson->learning_course_id]).'#learning-video-list');
        $this->assertDatabaseMissing('learning_lessons', ['id' => $lesson->id]);
        $this->assertDatabaseMissing('learning_media', ['learning_lesson_id' => $lesson->id]);
        Storage::disk('learning')->assertMissing(['videos/workflow.mp4', 'attachments/workflow.pdf']);
    }

    public function test_storage_failure_preserves_lesson_and_reports_error(): void
    {
        $lesson = $this->lesson(true);
        $disk = \Mockery::mock(\Illuminate\Filesystem\FilesystemAdapter::class);
        $disk->shouldReceive('delete')->once()->with('videos/workflow.mp4')->andReturn(false);
        Storage::shouldReceive('disk')->with('learning')->andReturn($disk);
        $this->actingAs($this->user(true))->delete(route('learning.admin.lessons.destroy', $lesson))
            ->assertRedirect(route('learning.admin.index', ['course' => $lesson->learning_course_id]).'#learning-video-list')
            ->assertSessionHas('error');
        $this->assertDatabaseHas('learning_lessons', ['id' => $lesson->id]);
        $this->assertDatabaseHas('learning_media', ['learning_lesson_id' => $lesson->id]);
    }

    public function test_preview_with_related_lessons_does_not_type_error_or_expose_personal_progress(): void
    {
        $lesson = $this->lesson();
        $related = LearningLesson::create([
            'learning_course_id' => $lesson->learning_course_id, 'title' => 'Related draft',
            'slug' => 'related-draft', 'is_published' => false,
        ]);
        $this->actingAs($this->user(true))->get(route('learning.admin.lessons.preview', $lesson))
            ->assertOk()->assertSee($related->title)->assertDontSee('data-learning-note-form', false);
        $this->assertDatabaseMissing('learning_progress', ['learning_lesson_id' => $lesson->id]);
    }

    public function test_explicit_video_publication_enables_parent_course_and_all_employee_views(): void
    {
        $lesson = $this->lesson();
        $draft = LearningLesson::create([
            'learning_course_id' => $lesson->learning_course_id, 'title' => 'Unpublished sibling',
            'slug' => 'unpublished-sibling', 'is_published' => false,
        ]);
        $related = LearningLesson::create([
            'learning_course_id' => $lesson->learning_course_id, 'title' => 'Published sibling',
            'slug' => 'published-sibling', 'is_published' => true,
        ]);
        LearningMedia::create([
            'learning_lesson_id' => $related->id, 'kind' => 'video', 'disk' => 'learning',
            'path' => 'videos/related.mp4', 'original_name' => 'related.mp4', 'mime_type' => 'video/mp4',
            'size_bytes' => 4, 'status' => 'ready', 'is_primary' => true,
        ]);
        $this->actingAs($this->user(true))->putJson(route('learning.admin.lessons.update', $lesson), [
            'learning_course_id' => $lesson->learning_course_id,
            'title' => $lesson->title, 'is_published' => true,
        ])->assertOk();
        $this->assertTrue($lesson->fresh()->is_published);
        $this->assertTrue($lesson->course()->firstOrFail()->is_published);
        $this->assertFalse($draft->fresh()->is_published);
        $this->actingAs($this->user())->get(route('learning.index'))->assertOk()->assertSee('Workflow course');
        $this->get(route('learning.course', $lesson->course->slug))->assertOk()->assertSee($lesson->title)
            ->assertSee($related->title)->assertDontSee($draft->title);
        $this->get(route('learning.lesson', $lesson->slug))->assertOk()->assertSee($related->title)->assertDontSee($draft->title);
        $this->get(route('learning.lesson', $draft->slug))->assertNotFound();
    }

    public function test_existing_hidden_course_requires_explicit_admin_publication(): void
    {
        $lesson = $this->lesson(true);
        $course = $lesson->course;
        $staff = $this->user();
        $this->actingAs($staff)->get(route('learning.index'))->assertOk()->assertDontSee($course->title);
        $this->post(route('learning.admin.courses.publish', $course))->assertForbidden();
        $this->actingAs($this->user(true))->get(route('learning.admin.index', ['course' => $course->id]))
            ->assertOk()->assertSee('آماده انتشار؛ دوره منتشر نشده')->assertSee('انتشار دوره');
        $this->post(route('learning.admin.courses.publish', $course))->assertRedirect();
        $this->assertTrue($course->fresh()->is_published);
        $this->actingAs($staff)->get(route('learning.index'))->assertOk()->assertSee($course->title);
    }

    public function test_employee_course_with_no_ready_primary_video_remains_hidden(): void
    {
        $lesson = $this->lesson(true);
        $lesson->course()->update(['is_published' => true]);
        $lesson->media()->update(['status' => 'pending', 'is_primary' => false]);
        $this->actingAs($this->user())->get(route('learning.index'))->assertOk()->assertDontSee('Workflow course');
        $this->get(route('learning.lesson', $lesson->slug))->assertNotFound();
    }

    public function test_video_list_filter_displays_only_selected_courses_rows(): void
    {
        $lesson = $this->lesson();
        $otherCourse = LearningCourse::create([
            'learning_category_id' => $lesson->course->learning_category_id,
            'title' => 'Other course', 'slug' => 'other-course', 'is_published' => false,
        ]);
        $other = LearningLesson::create([
            'learning_course_id' => $otherCourse->id, 'title' => 'Other video', 'slug' => 'other-video', 'is_published' => false,
        ]);
        $this->actingAs($this->user(true))->get(route('learning.admin.index', ['course' => $lesson->learning_course_id]))
            ->assertOk()->assertSee('data-learning-video-row="'.$lesson->id.'"', false)
            ->assertDontSee('data-learning-video-row="'.$other->id.'"', false);
        $this->get(route('learning.admin.index'))->assertOk()
            ->assertSee('data-learning-video-row="'.$other->id.'"', false);
    }

    public function test_feedback_is_saved_and_only_authorized_admin_preview_displays_employee_comments(): void
    {
        $lesson = $this->lesson(true);
        $lesson->course()->update(['is_published' => true]);
        $employee = $this->user();
        $this->actingAs($employee)->postJson(route('learning.notes.store', $lesson), [
            'content' => 'Private learning note sentinel',
        ])->assertOk()->assertJsonPath('ok', true);
        $this->postJson(route('learning.ratings.store', $lesson), [
            'rating' => 4, 'comment' => 'Employee feedback sentinel',
        ])->assertOk()->assertJsonPath('ok', true)->assertJsonPath('count', 1);
        $this->get(route('learning.lesson', $lesson->slug))->assertOk()
            ->assertSee('Private learning note sentinel')->assertSee('Employee feedback sentinel')
            ->assertSee('data-learning-note-form', false)->assertSee('data-learning-rating-form', false)
            ->assertSee('controls playsinline preload="metadata"', false)
            ->assertDontSee('cdn.jsdelivr.net/npm/@videojs', false);
        $other = $this->user();
        $this->actingAs($other)->get(route('learning.lesson', $lesson->slug))->assertOk()
            ->assertDontSee('Private learning note sentinel')->assertDontSee('Employee feedback sentinel');
        $this->get(route('learning.admin.lessons.preview', $lesson))->assertForbidden();
        $this->actingAs($this->user(true))->get(route('learning.admin.lessons.preview', $lesson))->assertOk()
            ->assertSee('بازخورد کاربران')->assertSee('Employee feedback sentinel')
            ->assertDontSee('Private learning note sentinel')->assertDontSee('data-learning-note-form', false);
        $this->assertDatabaseHas('learning_notes', ['user_id' => $employee->id, 'learning_lesson_id' => $lesson->id, 'content' => 'Private learning note sentinel']);
    }

    public function test_multiple_notes_are_independent_private_and_editable(): void
    {
        $lesson = $this->lesson(true);
        $lesson->course()->update(['is_published' => true]);
        $employee = $this->user();
        $legacy = \App\Models\LearningNote::create([
            'learning_lesson_id' => $lesson->id, 'user_id' => $employee->id, 'content' => 'Existing private note',
        ]);
        $this->actingAs($employee);
        $second = $this->postJson(route('learning.notes.store', $lesson), ['content' => 'Second private note'])
            ->assertOk()->assertJsonPath('note.content', 'Second private note')->json('note.id');
        $this->assertNotEquals($legacy->id, $second);
        $this->assertDatabaseHas('learning_notes', ['id' => $legacy->id, 'content' => 'Existing private note']);
        $this->get(route('learning.lesson', $lesson->slug))->assertOk()
            ->assertSee('Existing private note')->assertSee('Second private note')->assertSee('data-learning-notes-list', false);
        $this->postJson(route('learning.notes.store', $lesson), ['content' => '   '])->assertUnprocessable();
        $this->putJson(route('learning.notes.update', [$lesson, $second]), ['content' => 'Edited private note'])
            ->assertOk()->assertJsonPath('note.content', 'Edited private note');
        $this->actingAs($this->user())->get(route('learning.lesson', $lesson->slug))->assertOk()
            ->assertDontSee('Existing private note')->assertDontSee('Edited private note');
        $this->putJson(route('learning.notes.update', [$lesson, $second]), ['content' => 'Unauthorized'])->assertNotFound();
        $this->deleteJson(route('learning.notes.destroy', [$lesson, $second]))->assertNotFound();
        $this->actingAs($this->user(true))->get(route('learning.admin.lessons.preview', $lesson))->assertOk()
            ->assertDontSee('Existing private note')->assertDontSee('Edited private note');
        $this->deleteJson(route('learning.notes.destroy', [$lesson, $second]))->assertNotFound();
        $this->actingAs($employee)->deleteJson(route('learning.notes.destroy', [$lesson, $second]))->assertOk();
        $this->assertDatabaseMissing('learning_notes', ['id' => $second]);
        $this->assertDatabaseHas('learning_notes', ['id' => $legacy->id, 'content' => 'Existing private note']);
    }

    public function test_video_settings_autosave_individual_fields_without_resetting_others(): void
    {
        $lesson = $this->lesson(true);
        $lesson->course()->update(['is_published' => true]);
        $employee = $this->user();
        $this->actingAs($employee)->putJson(route('learning.lesson-preferences.update', $lesson), ['mini_player_enabled' => true])
            ->assertOk()->assertJsonPath('mini_player_enabled', true);
        $this->putJson(route('learning.lesson-preferences.update', $lesson), ['playback_rate' => 1.75])
            ->assertOk()->assertJsonPath('playback_rate', 1.75)->assertJsonPath('mini_player_enabled', true);
        $this->putJson(route('learning.lesson-preferences.update', $lesson), ['pip_enabled' => true])
            ->assertOk()->assertJsonPath('playback_rate', 1.75)->assertJsonPath('pip_enabled', true);
        $this->putJson(route('learning.lesson-preferences.update', $lesson), ['playback_rate' => 3])->assertUnprocessable();
        $this->get(route('learning.lesson', $lesson->slug))->assertOk()
            ->assertSee('value="1.75" selected', false)->assertDontSee('سرعت پیش‌فرض');
        $this->get(route('learning.mini-player', $lesson->slug))->assertOk()->assertSee('value="1.75" selected', false);
        $this->actingAs($this->user())->get(route('learning.lesson', $lesson->slug))->assertOk()
            ->assertSee('value="1" selected', false)->assertDontSee('value="1.75" selected', false);
        $this->assertDatabaseHas('learning_lesson_preferences', [
            'user_id' => $employee->id, 'learning_lesson_id' => $lesson->id,
            'playback_rate' => 1.75, 'mini_player_enabled' => true, 'pip_enabled' => true,
        ]);
    }

}
