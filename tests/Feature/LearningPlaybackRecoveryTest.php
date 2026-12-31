<?php

namespace Tests\Feature;

use App\Models\LearningCategory;
use App\Models\LearningCourse;
use App\Models\LearningLesson;
use App\Models\LearningMedia;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class LearningPlaybackRecoveryTest extends TestCase
{
    use RefreshDatabase;

    private function media(bool $published = true): LearningMedia
    {
        Storage::fake('learning');
        Storage::disk('learning')->buildTemporaryUrlsUsing(fn ($path, $expiration, $options = []) => 'https://storage.example.test/'.$path);
        $course = LearningCourse::create([
            'learning_category_id' => LearningCategory::where('sidebar_key', 'warehouse')->firstOrFail()->id,
            'title' => 'Playback test', 'slug' => 'playback-test', 'is_published' => $published,
        ]);
        $lesson = LearningLesson::create(['learning_course_id' => $course->id, 'title' => 'Video', 'slug' => 'playback-video', 'is_published' => $published]);
        return LearningMedia::create([
            'learning_lesson_id' => $lesson->id, 'kind' => 'video', 'disk' => 'learning', 'path' => 'videos/test.mp4',
            'original_name' => 'test.mp4', 'mime_type' => 'video/mp4', 'size_bytes' => 8, 'status' => 'ready', 'is_primary' => true,
        ]);
    }

    private function user(bool $admin = false): User
    {
        $user = User::factory()->create(['is_active' => true, 'can_access_erp' => true]);
        if ($admin) $user->assignRole(Role::findOrCreate('admin', 'web'));
        return $user;
    }

    public function test_published_video_relay_preserves_partial_content_and_private_cache_policy(): void
    {
        $media = $this->media();
        Http::fake(['https://storage.example.test/*' => Http::response('abcd', 206, ['Content-Type' => 'video/mp4', 'Content-Range' => 'bytes 0-3/8', 'Content-Length' => '4'])]);
        $response = $this->actingAs($this->user())->withHeader('Range', 'bytes=0-3')->get(route('learning.media.stream', $media));
        $response->assertStatus(206)->assertHeader('Content-Range', 'bytes 0-3/8')->assertHeader('Accept-Ranges', 'bytes');
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
        $this->assertSame('abcd', $response->streamedContent());
        Http::assertSent(fn ($request) => $request->hasHeader('Range', 'bytes=0-3'));
    }

    public function test_staff_cannot_relay_drafts_but_admin_can_preview(): void
    {
        $media = $this->media(false);
        Http::fake(['*' => Http::response('abcdefgh', 200, ['Content-Type' => 'video/mp4', 'Content-Length' => '8'])]);
        $this->actingAs($this->user())->get(route('learning.media.stream', $media))->assertNotFound();
        Http::assertNothingSent();
        $this->actingAs($this->user(true))->get(route('learning.media.stream', $media))->assertOk();
    }

    public function test_invalid_range_is_rejected_without_contacting_storage(): void
    {
        $media = $this->media();
        Http::fake();
        $this->actingAs($this->user())->withHeader('Range', 'bytes=20-')->get(route('learning.media.stream', $media))
            ->assertStatus(416)->assertHeader('Content-Range', 'bytes */8');
        Http::assertNothingSent();
    }

    public function test_relay_rejects_wrong_upstream_range_and_html(): void
    {
        $media = $this->media();
        Http::fake(['*' => Http::response('<html>', 206, ['Content-Type' => 'text/html', 'Content-Range' => 'bytes 0-3/8'])]);
        $this->actingAs($this->user())->withHeader('Range', 'bytes=0-3')->get(route('learning.media.stream', $media))->assertStatus(502);
    }
}
