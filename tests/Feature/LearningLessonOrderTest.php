<?php

namespace Tests\Feature;

use App\Models\LearningCategory;
use App\Models\LearningCourse;
use App\Models\LearningLesson;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class LearningLessonOrderTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->withSession(['_token' => 'learning-order-token']);
        $this->withHeader('X-CSRF-TOKEN', 'learning-order-token');
    }

    private function administrator(): User
    {
        $user = User::factory()->create(['is_active' => true, 'can_access_erp' => true]);
        $user->assignRole(Role::findOrCreate('admin', 'web'));
        return $user;
    }

    private function makeCourse(string $suffix): LearningCourse
    {
        return LearningCourse::create([
            'learning_category_id' => LearningCategory::where('sidebar_key', 'warehouse')->firstOrFail()->id,
            'title' => 'Ordering '.$suffix, 'slug' => 'ordering-'.$suffix, 'is_published' => false,
        ]);
    }

    private function makeLesson(LearningCourse $course, string $suffix): LearningLesson
    {
        return LearningLesson::create([
            'learning_course_id' => $course->id, 'title' => 'Video '.$suffix,
            'slug' => 'order-'.$suffix, 'sort_order' => 0, 'is_published' => false,
        ]);
    }

    public function test_admin_saves_order_used_by_the_course_relationship(): void
    {
        $course = $this->makeCourse('main');
        $a = $this->makeLesson($course, 'a');
        $b = $this->makeLesson($course, 'b');
        $c = $this->makeLesson($course, 'c');
        $this->actingAs($this->administrator())->postJson(route('learning.admin.courses.lessons.reorder', $course), [
            'original_ids' => [$a->id, $b->id, $c->id], 'lesson_ids' => [$c->id, $a->id, $b->id],
        ])->assertOk()->assertJsonPath('lesson_ids', [$c->id, $a->id, $b->id]);
        $this->assertSame([$c->id, $a->id, $b->id], $course->lessons()->pluck('id')->all());
        $this->assertSame(1, (int) $c->fresh()->sort_order);
        $this->assertFalse($c->fresh()->is_published);
    }

    public function test_stale_order_is_rejected_without_mutating_lessons(): void
    {
        $course = $this->makeCourse('stale');
        $a = $this->makeLesson($course, 'stale-a');
        $b = $this->makeLesson($course, 'stale-b');
        $this->actingAs($this->administrator())->postJson(route('learning.admin.courses.lessons.reorder', $course), [
            'original_ids' => [$b->id, $a->id], 'lesson_ids' => [$a->id, $b->id],
        ])->assertStatus(409);
        $this->assertSame([$a->id, $b->id], $course->lessons()->pluck('id')->all());
    }

    public function test_foreign_course_lesson_cannot_be_reordered(): void
    {
        $course = $this->makeCourse('first');
        $other = $this->makeCourse('second');
        $a = $this->makeLesson($course, 'first-a');
        $b = $this->makeLesson($other, 'second-b');
        $this->actingAs($this->administrator())->postJson(route('learning.admin.courses.lessons.reorder', $course), [
            'original_ids' => [$a->id], 'lesson_ids' => [$b->id],
        ])->assertStatus(422);
        $this->assertSame(0, (int) $b->fresh()->sort_order);
    }

    public function test_non_admin_cannot_reorder(): void
    {
        $course = $this->makeCourse('private');
        $a = $this->makeLesson($course, 'private-a');
        $this->actingAs(User::factory()->create(['is_active' => true, 'can_access_erp' => true]))
            ->postJson(route('learning.admin.courses.lessons.reorder', $course), [
                'original_ids' => [$a->id], 'lesson_ids' => [$a->id],
            ])->assertForbidden();
    }
}
