<?php

namespace App\Http\Controllers;

use App\Models\LearningCategory;
use App\Models\LearningCourse;
use App\Models\LearningLesson;
use App\Models\LearningLessonPreference;
use App\Models\LearningMedia;
use App\Models\LearningNote;
use App\Models\LearningProgress;
use App\Models\LearningRating;
use App\Services\Learning\LearningMediaService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\RedirectResponse as SymfonyRedirectResponse;

class LearningController extends Controller
{
    public function __construct(private readonly LearningMediaService $mediaService)
    {
    }

    public function index(Request $request)
    {
        $user = $request->user();
        $query = LearningCourse::query()
            ->published()
            ->with('category')
            ->withPublishedLessonCount()
            ->with(['lessons' => fn ($lessons) => $lessons->readyForPublication()
                ->with(['progress' => fn ($progress) => $progress->where('user_id', $user->id)])]);

        $search = trim((string) $request->query('q', ''));
        if ($search !== '') {
            $query->where(function (Builder $courses) use ($search): void {
                $courses->where('title', 'like', '%'.$search.'%')
                    ->orWhere('description', 'like', '%'.$search.'%')
                    ->orWhereHas('lessons', function (Builder $lessons) use ($search): void {
                        $lessons->readyForPublication()->where(function (Builder $matches) use ($search): void {
                            $matches->where('title', 'like', '%'.$search.'%')
                                ->orWhere('summary', 'like', '%'.$search.'%')
                                ->orWhere('description', 'like', '%'.$search.'%');
                        });
                    });
            });
        }

        // Match the administrator's category sources; never use product/legacy categories.
        $sidebarCategories = LearningCategory::query()->active()->forSidebarSections()
            ->orderBy('sort_order')->orderBy('name')->get();
        $customCategories = LearningCategory::query()->active()->custom()
            ->orderBy('sort_order')->orderBy('name')->get();
        $requestedCategory = $request->integer('category');
        $selectedCategoryId = $sidebarCategories->contains('id', $requestedCategory)
            || $customCategories->contains('id', $requestedCategory) ? $requestedCategory : null;
        if ($selectedCategoryId !== null) {
            $query->where('learning_category_id', $selectedCategoryId);
        }

        if ($request->query('progress') === 'completed') {
            $query->whereDoesntHave('lessons', fn (Builder $lesson) => $lesson->readyForPublication()
                ->whereDoesntHave('progress', fn (Builder $progress) => $progress
                    ->where('user_id', $user->id)->whereNotNull('completed_at')));
        } elseif ($request->query('progress') === 'in_progress') {
            $query->whereHas('lessons', fn (Builder $lesson) => $lesson->readyForPublication()
                ->whereHas('progress', fn (Builder $progress) => $progress->where('user_id', $user->id)
                    ->whereNull('completed_at')->where('max_position_seconds', '>', 0)));
        }

        $courses = $query->orderBy('learning_category_id')->orderBy('sort_order')->orderBy('title')->paginate(12)->withQueryString();
        return view('learning.index', compact('courses', 'sidebarCategories', 'customCategories', 'selectedCategoryId', 'search'));
    }

    public function course(Request $request, string $slug)
    {
        $user = $request->user();
        $course = LearningCourse::query()
            ->published()
            ->with(['category', 'lessons' => fn ($lessons) => $lessons
                ->readyForPublication()
                ->with(['videoMedia', 'progress' => fn ($progress) => $progress->where('user_id', $user->id)])])
            ->where('slug', $slug)
            ->firstOrFail();

        return view('learning.course', compact('course'));
    }

    public function lesson(Request $request, string $slug)
    {
        $user = $request->user();
        $lesson = LearningLesson::query()
            ->published()
            ->with(['course.category', 'videoMedia', 'attachments'])
            ->where('slug', $slug)
            ->firstOrFail();

        return $this->renderLesson($request, $lesson);
    }

    public function preview(Request $request, LearningLesson $lesson)
    {
        // Defense in depth: the route also uses administrator middleware.
        abort_unless($request->user()?->isAdministrator(), 403);
        $lesson->load(['course.category', 'videoMedia', 'attachments']);

        return $this->renderLesson($request, $lesson, true);
    }

    public function miniPlayer(Request $request, string $slug)
    {
        $lesson = LearningLesson::query()->published()
            ->with(['course.category', 'videoMedia'])
            ->where('slug', $slug)->firstOrFail();
        $lessonPreferences = LearningLessonPreference::firstOrCreate([
            'user_id' => $request->user()->id,
            'learning_lesson_id' => $lesson->id,
        ]);
        abort_unless($lessonPreferences->mini_player_enabled, 404);

        $videoUrl = $this->mediaService->temporaryUrl($lesson->videoMedia, false)
            ?? ($lesson->videoMedia ? route('learning.media.stream', $lesson->videoMedia, false) : null);
        abort_if(! $videoUrl, 503, 'ویدئو در حال حاضر در دسترس نیست.');
        $progress = LearningProgress::where('user_id', $request->user()->id)
            ->where('learning_lesson_id', $lesson->id)->first();
        $resumeAt = max(0, min(86400, (int) $request->query('at', $progress?->last_position_seconds ?? 0)));

        return view('learning.mini-player', compact('lesson', 'videoUrl', 'progress', 'lessonPreferences', 'resumeAt'));
    }

    // Legacy links remain safe, but account-wide playback preferences are retired.
    public function preferences(): RedirectResponse
    {
        return redirect()->route('learning.index');
    }

    public function updatePreferences(): RedirectResponse
    {
        return redirect()->route('learning.index');
    }

    public function updateLessonPreferences(Request $request, LearningLesson $lesson): JsonResponse
    {
        $lesson = LearningLesson::query()->published()->whereKey($lesson->id)->firstOrFail();
        $data = $request->validate([
            'mini_player_enabled' => ['sometimes', 'required', 'boolean'],
            'pip_enabled' => ['sometimes', 'required', 'boolean'],
            'playback_rate' => ['sometimes', 'required', 'numeric', Rule::in([0.5, 0.75, 1, 1.25, 1.5, 1.75, 2])],
        ]);
        // Patch only supplied fields; changes in the mini-player must not reset the toggles.
        $preferences = LearningLessonPreference::firstOrCreate([
            'user_id' => $request->user()->id,
            'learning_lesson_id' => $lesson->id,
        ]);
        $preferences->fill($data)->save();
        $preferences->refresh();

        return response()->json([
            'ok' => true,
            'mini_player_enabled' => $preferences->mini_player_enabled,
            'pip_enabled' => $preferences->pip_enabled,
            'playback_rate' => (float) $preferences->playback_rate,
        ]);
    }

    public function updateProgress(Request $request, LearningLesson $lesson): JsonResponse
    {
        $lesson = LearningLesson::query()->published()->whereKey($lesson->id)->firstOrFail();
        $data = $request->validate([
            'position' => ['required', 'integer', 'min:0', 'max:86400'],
            'duration' => ['nullable', 'integer', 'min:1', 'max:86400'],
        ]);

        $userId = $request->user()->id;
        $progress = LearningProgress::firstOrNew([
            'user_id' => $userId,
            'learning_lesson_id' => $lesson->id,
        ]);
        $position = (int) $data['position'];
        $duration = isset($data['duration']) ? (int) $data['duration'] : $lesson->duration_seconds;

        $progress->last_position_seconds = $position;
        $progress->max_position_seconds = max((int) $progress->max_position_seconds, $position);
        $progress->duration_seconds = $duration ?: $progress->duration_seconds;
        $progress->last_watched_at = now();

        $completed = $duration && $position >= (int) ceil($duration * 0.9);
        if ($completed && ! $progress->completed_at) {
            $progress->completed_at = now();
        }
        $progress->save();

        return response()->json([
            'ok' => true,
            'progress_percent' => $progress->progress_percent,
            'completed' => (bool) $progress->completed_at,
        ]);
    }

    public function saveNote(Request $request, LearningLesson $lesson): JsonResponse
    {
        $lesson = LearningLesson::query()->published()->whereKey($lesson->id)->firstOrFail();
        $content = $this->validatedNoteContent($request);
        $note = LearningNote::create([
            'user_id' => $request->user()->id,
            'learning_lesson_id' => $lesson->id,
            'content' => $content,
        ]);

        return response()->json(['ok' => true, 'note' => $this->notePayload($note)]);
    }

    public function updateNote(Request $request, LearningLesson $lesson, LearningNote $note): JsonResponse
    {
        $this->authorizePersonalNote($request, $lesson, $note);
        $note->update(['content' => $this->validatedNoteContent($request)]);

        return response()->json(['ok' => true, 'note' => $this->notePayload($note->refresh())]);
    }

    public function destroyNote(Request $request, LearningLesson $lesson, LearningNote $note): JsonResponse
    {
        $this->authorizePersonalNote($request, $lesson, $note);
        $note->delete();

        return response()->json(['ok' => true, 'deleted' => true]);
    }

    private function authorizePersonalNote(Request $request, LearningLesson $lesson, LearningNote $note): void
    {
        abort_unless(LearningLesson::query()->published()->whereKey($lesson->id)->exists(), 404);
        abort_unless((int) $note->user_id === (int) $request->user()->id
            && (int) $note->learning_lesson_id === (int) $lesson->id, 404);
    }

    private function validatedNoteContent(Request $request): string
    {
        $request->merge(['content' => is_string($request->input('content')) ? trim($request->input('content')) : $request->input('content')]);
        return $request->validate(['content' => ['required', 'string', 'max:12000']])['content'];
    }

    private function notePayload(LearningNote $note): array
    {
        return [
            'id' => $note->id,
            'content' => $note->content,
            'updated_at' => $note->updated_at?->format('Y/m/d · H:i'),
        ];
    }

    public function saveRating(Request $request, LearningLesson $lesson): JsonResponse
    {
        $lesson = LearningLesson::query()->published()->whereKey($lesson->id)->firstOrFail();
        $data = $request->validate([
            'rating' => ['required', 'integer', 'between:1,5'],
            'comment' => ['nullable', 'string', 'max:1000'],
        ]);

        LearningRating::updateOrCreate(
            ['user_id' => $request->user()->id, 'learning_lesson_id' => $lesson->id],
            ['rating' => $data['rating'], 'comment' => trim((string) ($data['comment'] ?? '')) ?: null],
        );

        return response()->json([
            'ok' => true,
            'average' => round((float) $lesson->ratings()->avg('rating'), 1),
            'count' => $lesson->ratings()->count(),
        ]);
    }

    public function download(Request $request, LearningMedia $media): SymfonyRedirectResponse
    {
        $media->loadMissing('lesson.course.category');
        abort_unless($media->status === 'ready', 404);
        $isAdministrator = $request->user()->isAdministrator();
        if (! $isAdministrator) {
            abort_unless(LearningLesson::query()->published()->whereKey($media->learning_lesson_id)->exists(), 404);
        }

        $url = $this->mediaService->temporaryUrl($media, true);
        abort_if(! $url, 503, 'دریافت فایل در حال حاضر ممکن نیست.');

        return redirect()->away($url);
    }

    private function renderLesson(Request $request, LearningLesson $lesson, bool $isPreview = false): mixed
    {
        $user = $request->user();
        $lessonPreferences = $isPreview
            ? new LearningLessonPreference(['mini_player_enabled' => false, 'pip_enabled' => false, 'playback_rate' => 1])
            : LearningLessonPreference::firstOrCreate([
                'user_id' => $user->id,
                'learning_lesson_id' => $lesson->id,
            ]);
        $progress = $isPreview ? null : LearningProgress::where('user_id', $user->id)->where('learning_lesson_id', $lesson->id)->first();
        $notes = $isPreview ? collect() : LearningNote::where('user_id', $user->id)->where('learning_lesson_id', $lesson->id)->latest('updated_at')->orderByDesc('id')->get();
        $rating = $isPreview ? null : LearningRating::where('user_id', $user->id)->where('learning_lesson_id', $lesson->id)->first();
        $ratingAverage = round((float) $lesson->ratings()->avg('rating'), 1);
        $ratingCount = $lesson->ratings()->count();
        $feedback = $isPreview
            ? $lesson->ratings()->with('user:id,name')->latest('updated_at')->orderByDesc('id')->paginate(20, ['*'], 'feedback_page')
            : null;
        $videoUrl = $this->mediaService->temporaryUrl($lesson->videoMedia, false)
            ?? ($lesson->videoMedia ? route('learning.media.stream', $lesson->videoMedia, false) : null);
        $videoDownloadUrl = $this->mediaService->temporaryUrl($lesson->videoMedia, true);

        $attachments = $lesson->attachments->map(function (LearningMedia $media): LearningMedia {
            $media->setAttribute('download_url', $this->mediaService->temporaryUrl($media, true));
            return $media;
        });

        $relatedQuery = $lesson->course->lessons()->where('id', '<>', $lesson->id);
        if (! $isPreview) {
            $relatedQuery->readyForPublication()
                ->with(['progress' => fn ($query) => $query->where('user_id', $user->id)]);
        }
        $relatedLessons = $relatedQuery->get();

        return view('learning.lesson', compact(
            'lesson', 'lessonPreferences', 'progress', 'notes', 'rating', 'ratingAverage',
            'ratingCount', 'videoUrl', 'videoDownloadUrl', 'attachments', 'relatedLessons', 'isPreview', 'feedback'
        ));
    }

}
