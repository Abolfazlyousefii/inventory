<?php

namespace App\Http\Controllers;

use App\Models\LearningCategory;
use App\Models\LearningCourse;
use App\Models\LearningLesson;
use App\Models\LearningMedia;
use App\Services\Learning\LearningMediaService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Throwable;

class LearningAdminController extends Controller
{
    public function __construct(private readonly LearningMediaService $mediaService)
    {
    }

    public function index(Request $request)
    {
        // Fixed ERP sections are read-only and never created from education data.
        $sidebarCategories = LearningCategory::query()->active()->forSidebarSections()
            ->withCount('courses')->orderBy('sort_order')->get();

        // Custom categories are education-only and never become sidebar items.
        $customCategories = LearningCategory::query()->custom()
            ->withCount('courses')->orderByDesc('is_active')->orderBy('sort_order')->orderBy('name')->get();

        $allCourses = LearningCourse::with('category')
            ->whereHas('category', fn ($query) => $query->active()->eligibleForLearning())
            ->orderBy('title')->get();
        $courses = LearningCourse::with('category')
            ->withCount(['lessons', 'lessons as published_ready_lessons_count' => fn ($query) => $query->readyForPublication()])->orderByDesc('updated_at')->paginate(30)->withQueryString();

        $filterCourses = LearningCourse::query()->orderBy('title')->get(['id', 'title']);
        $selectedCourseId = $request->integer('course');
        $videos = LearningLesson::query()->with('course.category')->withExists('videoMedia')
            ->when($selectedCourseId > 0, fn ($query) => $query->where('learning_course_id', $selectedCourseId))
            ->orderByDesc('id')->paginate(15, ['*'], 'videos_page')->withQueryString()->fragment('learning-video-list');

        return view('learning.admin.index', compact(
            'sidebarCategories', 'customCategories', 'allCourses', 'courses', 'videos', 'selectedCourseId', 'filterCourses'
        ));
    }

    public function storeCategory(Request $request): RedirectResponse
    {
        $request->merge(['name' => trim((string) $request->input('name'))]);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:120', Rule::notIn(array_values(LearningCategory::sidebarSectionLabels())), Rule::unique('learning_categories', 'name')->where('is_active', true)],
            'description' => ['nullable', 'string', 'max:2000'],
            'sort_order' => ['nullable', 'integer', 'min:0', 'max:9999'],
        ]);

        LearningCategory::create([
            'name' => $data['name'],
            'slug' => $this->uniqueSlug($data['name'], LearningCategory::class),
            'sidebar_key' => null,
            'is_custom' => true,
            'description' => trim((string) ($data['description'] ?? '')) ?: null,
            'is_active' => true,
            'sort_order' => (int) ($data['sort_order'] ?? 0),
            'created_by' => $request->user()->id,
        ]);

        return redirect()->route('learning.admin.index')->with('success', 'دسته‌بندی اختصاصی آموزش ایجاد شد؛ این دسته به منوی اصلی اضافه نمی‌شود.');
    }

    public function updateCategory(Request $request, LearningCategory $category): RedirectResponse
    {
        abort_unless($category->is_custom && blank($category->sidebar_key), 404);

        $request->merge(['name' => trim((string) $request->input('name'))]);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:120', Rule::notIn(array_values(LearningCategory::sidebarSectionLabels())), Rule::unique('learning_categories', 'name')->where('is_active', true)->ignore($category->id)],
            'description' => ['nullable', 'string', 'max:2000'],
            'sort_order' => ['nullable', 'integer', 'min:0', 'max:9999'],
            'is_active' => ['nullable', 'boolean'],
        ]);

        $category->update([
            'name' => $data['name'],
            'slug' => $data['name'] === $category->name ? $category->slug : $this->uniqueSlug($data['name'], LearningCategory::class, $category->id),
            'description' => trim((string) ($data['description'] ?? '')) ?: null,
            'sort_order' => (int) ($data['sort_order'] ?? 0),
            'is_active' => (bool) ($data['is_active'] ?? false),
        ]);

        return redirect()->route('learning.admin.index')->with('success', 'دسته‌بندی اختصاصی آموزش به‌روزرسانی شد.');
    }

    public function destroyCategory(LearningCategory $category): RedirectResponse
    {
        abort_unless($category->is_custom && blank($category->sidebar_key), 404);

        if ($category->courses()->exists()) {
            return back()->with('error', 'این دسته‌بندی دارای دوره است؛ ابتدا دوره‌ها را به دسته دیگری منتقل کنید.');
        }

        $category->delete();

        return redirect()->route('learning.admin.index')->with('success', 'دسته‌بندی اختصاصی حذف شد.');
    }

    public function storeCourse(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'learning_category_id' => [
                'required', 'integer',
                Rule::exists('learning_categories', 'id')->where('is_active', true)->where(fn ($query) => $query->whereIn('sidebar_key', array_keys(LearningCategory::sidebarSectionLabels()))->orWhere(fn ($custom) => $custom->where('is_custom', true)->whereNull('sidebar_key'))),
            ],
            'title' => ['required', 'string', 'max:160'],
            'description' => ['nullable', 'string', 'max:5000'],
            'sort_order' => ['nullable', 'integer', 'min:0', 'max:9999'],
        ]);

        $course = LearningCourse::create([
            'learning_category_id' => $data['learning_category_id'],
            'title' => trim($data['title']),
            'slug' => $this->uniqueSlug($data['title'], LearningCourse::class),
            'description' => trim((string) ($data['description'] ?? '')) ?: null,
            'is_published' => false,
            'sort_order' => (int) ($data['sort_order'] ?? 0),
            'created_by' => $request->user()->id,
        ]);

        return redirect()->to(route('learning.admin.index', ['course' => $course->id]).'#learning-new-video')->with('success', 'دوره ایجاد شد؛ حالا ویدئوی آن را اضافه کنید.');
    }

    public function editCourse(LearningCourse $course)
    {
        $course->load(['category', 'lessons' => fn ($lessons) => $lessons->withExists('videoMedia')])->loadCount('lessons');
        $sidebarCategories = LearningCategory::query()->active()->forSidebarSections()->orderBy('sort_order')->get();
        $customCategories = LearningCategory::query()->custom()->active()->orderBy('sort_order')->orderBy('name')->get();

        return view('learning.admin.course-form', compact('course', 'sidebarCategories', 'customCategories'));
    }

    public function updateCourse(Request $request, LearningCourse $course): RedirectResponse
    {
        $data = $request->validate([
            'learning_category_id' => [
                'required', 'integer',
                Rule::exists('learning_categories', 'id')->where('is_active', true)->where(fn ($query) => $query->whereIn('sidebar_key', array_keys(LearningCategory::sidebarSectionLabels()))->orWhere(fn ($custom) => $custom->where('is_custom', true)->whereNull('sidebar_key'))),
            ],
            'title' => ['required', 'string', 'max:160'],
            'description' => ['nullable', 'string', 'max:5000'],
            'sort_order' => ['nullable', 'integer', 'min:0', 'max:9999'],
            'is_published' => ['nullable', 'boolean'],
        ]);

        $publish = (bool) ($data['is_published'] ?? false);
        $selectedCategory = LearningCategory::findOrFail($data['learning_category_id']);
        if ($publish && ! $selectedCategory->isAvailableForLearning()) {
            throw ValidationException::withMessages(['learning_category_id' => 'برای انتشار دوره، یک بخش سامانه یا دسته‌بندی آموزشی فعال انتخاب کنید.']);
        }
        if ($publish && ! $course->lessons()->readyForPublication()->exists()) {
            throw ValidationException::withMessages(['is_published' => 'برای انتشار دوره، حداقل یک آموزش منتشرشده با ویدئوی آماده لازم است.']);
        }

        $course->update([
            'learning_category_id' => $data['learning_category_id'],
            'title' => trim($data['title']),
            'slug' => trim($data['title']) === $course->title ? $course->slug : $this->uniqueSlug($data['title'], LearningCourse::class, $course->id),
            'description' => trim((string) ($data['description'] ?? '')) ?: null,
            'sort_order' => (int) ($data['sort_order'] ?? 0),
            'is_published' => $publish,
        ]);

        return redirect()->route('learning.admin.courses.edit', $course)->with('success', 'اطلاعات دوره ذخیره شد.');
    }

    public function publishCourse(LearningCourse $course): RedirectResponse
    {
        DB::transaction(function () use ($course): void {
            $course = LearningCourse::query()->lockForUpdate()->findOrFail($course->id);
            if (! $course->category->isAvailableForLearning() || ! $course->lessons()->readyForPublication()->exists()) {
                throw ValidationException::withMessages(['is_published' => 'برای انتشار دوره، دسته فعال و حداقل یک ویدئوی منتشرشده و آماده لازم است.']);
            }
            $course->update(['is_published' => true]);
        });

        return redirect()->to($this->videoListUrl($course->id))->with('success', 'دوره و ویدئوهای منتشرشده آن برای کاربران قابل مشاهده شدند.');
    }

    public function destroyCourse(LearningCourse $course): RedirectResponse
    {
        $media = LearningMedia::whereHas('lesson', fn ($query) => $query->where('learning_course_id', $course->id))->get();
        try {
            $this->mediaService->deleteFiles($media);
            $course->delete();
        } catch (Throwable $exception) {
            Log::warning('Learning course deletion failed.', ['course_id' => $course->id, 'exception_type' => get_class($exception)]);
            return redirect()->route('learning.admin.index')->with('error', 'حذف کامل دوره انجام نشد. خطای ذخیره‌سازی یا پایگاه داده را بررسی و دوباره تلاش کنید.');
        }

        return redirect()->route('learning.admin.index')->with('success', 'دوره و محتوای وابسته به آن حذف شد.');
    }

    public function storeLesson(Request $request): RedirectResponse|JsonResponse
    {
        $data = $request->validate([
            'learning_course_id' => ['required', 'integer', 'exists:learning_courses,id'],
            'title' => ['required', 'string', 'max:180'],
            'summary' => ['nullable', 'string', 'max:500'],
            'description' => ['nullable', 'string', 'max:20000'],
            'sort_order' => ['nullable', 'integer', 'min:0', 'max:9999'],
        ]);
        $this->ensureEligibleCourse((int) $data['learning_course_id']);

        $lesson = LearningLesson::create([
            'learning_course_id' => $data['learning_course_id'],
            'title' => trim($data['title']),
            'slug' => $this->uniqueSlug($data['title'], LearningLesson::class),
            'summary' => trim((string) ($data['summary'] ?? '')) ?: null,
            'description' => trim((string) ($data['description'] ?? '')) ?: null,
            'is_published' => false,
            'sort_order' => (int) ($data['sort_order'] ?? 0),
            'created_by' => $request->user()->id,
        ]);

        if ($request->expectsJson()) {
            return response()->json([
                'lesson_id' => (int) $lesson->id,
                'edit_url' => route('learning.admin.lessons.edit', $lesson),
                'list_url' => $this->videoListUrl($lesson->learning_course_id),
                'update_url' => route('learning.admin.lessons.update', $lesson),
                'upload_urls' => $this->videoUploadRouteUrls($lesson),
            ], 201);
        }

        return redirect()->route('learning.admin.lessons.edit', $lesson)->with('success', 'عنوان آموزش ایجاد شد؛ ویدئو و فایل‌های آن را اضافه کنید.');
    }

    public function editLesson(LearningLesson $lesson)
    {
        $lesson->load(['course.category', 'media' => fn ($query) => $query->orderByDesc('is_primary')->orderByDesc('id')]);
        $courses = LearningCourse::with('category')
            ->whereHas('category', fn ($query) => $query->active()->eligibleForLearning())
            ->orderBy('title')->get();

        return view('learning.admin.lesson-form', compact('lesson', 'courses'));
    }

    public function updateLesson(Request $request, LearningLesson $lesson): RedirectResponse|JsonResponse
    {
        $data = $request->validate([
            'learning_course_id' => ['required', 'integer', 'exists:learning_courses,id'],
            'title' => ['required', 'string', 'max:180'],
            'summary' => ['nullable', 'string', 'max:500'],
            'description' => ['nullable', 'string', 'max:20000'],
            'duration_seconds' => ['nullable', 'integer', 'min:1', 'max:86400'],
            'sort_order' => ['nullable', 'integer', 'min:0', 'max:9999'],
            'is_published' => ['nullable', 'boolean'],
        ]);
        $this->ensureEligibleCourse((int) $data['learning_course_id']);

        $publish = (bool) ($data['is_published'] ?? false);
        if ($publish && ! $lesson->media()->where('kind', 'video')->where('status', 'ready')->where('is_primary', true)->exists()) {
            throw ValidationException::withMessages(['is_published' => 'برای انتشار آموزش، ابتدا ویدئوی آن را بارگذاری کنید.']);
        }

        // An explicit employee-publication request also enables the destination course.
        // Do not publish unrelated drafts or change category status.
        DB::transaction(function () use ($lesson, $data, $publish): void {
            $course = LearningCourse::query()->lockForUpdate()->findOrFail($data['learning_course_id']);
            $this->ensureEligibleCourse($course->id);
            $lesson->update([
                'learning_course_id' => $data['learning_course_id'],
                'title' => trim($data['title']),
                'slug' => trim($data['title']) === $lesson->title ? $lesson->slug : $this->uniqueSlug($data['title'], LearningLesson::class, $lesson->id),
                'summary' => trim((string) ($data['summary'] ?? '')) ?: null,
                'description' => trim((string) ($data['description'] ?? '')) ?: null,
                'duration_seconds' => $data['duration_seconds'] ?? null,
                'sort_order' => (int) ($data['sort_order'] ?? 0),
                'is_published' => $publish,
            ]);
            if ($publish && ! $course->is_published) {
                $course->update(['is_published' => true]);
            }
        });

        if ($request->expectsJson()) {
            return response()->json(['ok' => true, 'edit_url' => route('learning.admin.lessons.edit', $lesson), 'list_url' => $this->videoListUrl($lesson->learning_course_id)]);
        }

        return redirect()
            ->to(route('learning.admin.courses.edit', [
                    'course' => $lesson->learning_course_id,
                ]).'#learning-course-videos')
            ->with('success', 'اطلاعات آموزش ذخیره شد.');    }

    public function destroyLesson(LearningLesson $lesson): RedirectResponse
    {
        $listUrl = $this->videoListUrl($lesson->learning_course_id);
        try {
            $this->mediaService->deleteFiles($lesson->media()->get());
            $lesson->delete();
        } catch (Throwable $exception) {
            Log::warning('Learning lesson deletion failed.', ['lesson_id' => $lesson->id, 'exception_type' => get_class($exception)]);
            return redirect()->to($listUrl)->with('error', 'حذف کامل آموزش انجام نشد. خطای ذخیره‌سازی یا پایگاه داده را بررسی و دوباره تلاش کنید.');
        }

        return redirect()->to($listUrl)->with('success', 'آموزش و فایل‌های آن حذف شد.');
    }

    private function videoListUrl(int $courseId): string
    {
        return route('learning.admin.index', ['course' => $courseId]).'#learning-video-list';
    }

    public function initiateVideoMultipartUpload(Request $request, LearningLesson $lesson): JsonResponse
    {
        $data = $request->validate([
            'file_name' => ['required', 'string', 'max:255'],
            'mime_type' => ['nullable', 'string', 'max:150'],
            'size_bytes' => ['required', 'integer', 'min:1', 'max:'.((int) config('learning.max_video_size_mb', 20480) * 1024 * 1024)],
        ]);

        $extension = strtolower(pathinfo($data['file_name'], PATHINFO_EXTENSION));
        if (! in_array($extension, config('learning.allowed_video_extensions', []), true)) {
            throw ValidationException::withMessages(['video' => 'فرمت ویدئو باید MP4، WebM، MOV یا M4V باشد.']);
        }

        $mimeType = match ($extension) {
            'webm' => 'video/webm',
            'mov' => 'video/quicktime',
            default => 'video/mp4',
        };
        $reportedMime = strtolower((string) ($data['mime_type'] ?? ''));
        $acceptedMimes = [$mimeType, 'application/octet-stream'];
        if ($extension === 'm4v') {
            $acceptedMimes[] = 'video/x-m4v';
        }
        if ($reportedMime !== '' && ! in_array($reportedMime, $acceptedMimes, true)) {
            throw ValidationException::withMessages(['video' => 'نوع فایل انتخاب‌شده با پسوند آن مطابقت ندارد.']);
        }

        try {
            $upload = $this->mediaService->initiateVideoMultipartUpload($lesson, $request->user(), [
                'file_name' => basename($data['file_name']),
                'extension' => $extension,
                'mime_type' => $mimeType,
                'size_bytes' => (int) $data['size_bytes'],
            ]);
        } catch (Throwable $exception) {
            Log::error('Learning multipart upload could not be initiated.', [
                'lesson_id' => $lesson->id,
                'exception' => $exception->getMessage(),
            ]);

            return response()->json([
                'message' => 'شروع بارگذاری انجام نشد. تنظیمات اتصال و دسترسی مخزن را بررسی کنید.',
            ], 503);
        }

        return response()->json($upload, 201);
    }

    public function videoMultipartStatus(Request $request, LearningLesson $lesson, LearningMedia $media): JsonResponse
    {
        $media = $this->ownedPendingVideo($request, $lesson, $media);

        return response()->json($this->mediaService->videoMultipartStatus($media));
    }

    public function videoMultipartPartUrls(Request $request, LearningLesson $lesson, LearningMedia $media): JsonResponse
    {
        $media = $this->ownedPendingVideo($request, $lesson, $media);
        $data = $request->validate([
            'part_numbers' => ['required', 'array', 'min:1', 'max:1000'],
            'part_numbers.*' => ['required', 'integer', 'min:1', 'max:10000', 'distinct'],
        ]);

        try {
            $parts = $this->mediaService->createVideoPartUrls($media, $data['part_numbers']);
        } catch (Throwable $exception) {
            Log::warning('Learning multipart part URLs could not be generated.', [
                'lesson_id' => $lesson->id,
                'media_id' => $media->id,
                'exception' => $exception->getMessage(),
            ]);
            throw $exception;
        }

        return response()->json(['parts' => $parts]);
    }

    public function relayVideoPart(Request $request, LearningLesson $lesson, LearningMedia $media, int $part): JsonResponse
    {
        $media = $this->ownedPendingVideo($request, $lesson, $media);
        abort_unless(strtolower(trim(explode(';', (string) $request->header('Content-Type'))[0])) === 'application/octet-stream', 415);
        $length = $request->header('Content-Length');
        $input = $request->getContent(true);
        try {
            $this->mediaService->relayVideoPart($media, $part, $input, $length === null ? null : (int) $length);
        } catch (ValidationException $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            $code = $exception instanceof \Aws\Exception\AwsException ? $exception->getAwsErrorCode() : null;
            Log::warning('Learning S3 relay failed.', [
                'lesson_id' => $lesson->id, 'media_id' => $media->id, 'part' => $part,
                'exception_type' => get_class($exception), 'storage_code' => $code,
            ]);
            return response()->json([
                'message' => 'ارسال بخش ناموفق بود'.($code ? ' ('.$code.')' : '').'؛ دوباره تلاش کنید.',
            ], 502);
        } finally {
            if (is_resource($input)) fclose($input);
        }
        return response()->json(['ok' => true, 'part_number' => $part]);
    }

    public function finalizeVideoMultipartUpload(Request $request, LearningLesson $lesson, LearningMedia $media): JsonResponse
    {
        $media = $this->ownedPendingVideo($request, $lesson, $media);
        $data = $request->validate([
            'duration_seconds' => ['nullable', 'integer', 'min:1', 'max:86400'],
        ]);

        $this->mediaService->finalizeVideoMultipartUpload(
            $media,
            $lesson,
            isset($data['duration_seconds']) ? (int) $data['duration_seconds'] : null,
        );

        return response()->json(['ok' => true, 'message' => 'ویدئو با موفقیت بارگذاری شد.', 'list_url' => $this->videoListUrl($lesson->learning_course_id)]);
    }

    public function abortVideoMultipartUpload(Request $request, LearningLesson $lesson, LearningMedia $media): JsonResponse
    {
        $media = $this->ownedPendingVideo($request, $lesson, $media);
        $this->mediaService->abortVideoMultipartUpload($media);

        return response()->json(['ok' => true]);
    }

    public function storeAttachment(Request $request, LearningLesson $lesson): RedirectResponse
    {
        $data = $request->validate([
            'attachment' => ['required', 'file', 'max:'.(int) config('learning.max_attachment_size_kb', 51200), 'mimes:'.implode(',', config('learning.allowed_attachment_mimes', []))],
        ]);

        $this->mediaService->storeAttachment($lesson, $request->user(), $data['attachment']);

        return redirect()->route('learning.admin.lessons.edit', $lesson)->with('success', 'فایل پیوست اضافه شد.');
    }

    public function destroyMedia(LearningMedia $media): RedirectResponse
    {
        $lesson = $media->lesson;
        try {
            $this->mediaService->deleteMedia($media);
        } catch (Throwable $exception) {
            Log::error('Learning media could not be deleted from storage.', [
                'media_id' => $media->id,
                'exception' => $exception->getMessage(),
            ]);

            return back()->with('error', 'حذف فایل از فضای ذخیره‌سازی انجام نشد؛ رکورد فایل حفظ شد.');
        }

        return redirect()->route('learning.admin.lessons.edit', $lesson)->with('success', 'فایل حذف شد.');
    }

    private function ownedPendingVideo(Request $request, LearningLesson $lesson, LearningMedia $media): LearningMedia
    {
        return LearningMedia::query()
            ->whereKey($media->id)
            ->where('learning_lesson_id', $lesson->id)
            ->where('uploaded_by', $request->user()->id)
            ->where('kind', 'video')
            ->where('status', 'pending')
            ->firstOrFail();
    }

    private function videoUploadRouteUrls(LearningLesson $lesson): array
    {
        $mediaPlaceholder = '__MEDIA_ID__';

        return [
            'initiate' => route('learning.admin.lessons.video-multipart.initiate', $lesson),
            'status_template' => route('learning.admin.lessons.video-multipart.status', [$lesson, $mediaPlaceholder]),
            'parts_template' => route('learning.admin.lessons.video-multipart.parts', [$lesson, $mediaPlaceholder]),
            'part_upload_template' => route('learning.admin.lessons.video-multipart.upload-part', [$lesson, $mediaPlaceholder, '__PART_NUMBER__'], false),
            'complete_template' => route('learning.admin.lessons.video-multipart.complete', [$lesson, $mediaPlaceholder]),
            'abort_template' => route('learning.admin.lessons.video-multipart.abort', [$lesson, $mediaPlaceholder]),
        ];
    }

    private function uniqueSlug(string $title, string $modelClass, ?int $ignoreId = null): string
    {
        $base = Str::slug($title);
        if ($base === '') {
            $base = 'learning-'.Str::lower(Str::random(8));
        }

        $slug = $base;
        $suffix = 2;
        while ($modelClass::query()->where('slug', $slug)->when($ignoreId, fn ($query) => $query->where('id', '<>', $ignoreId))->exists()) {
            $slug = $base.'-'.$suffix++;
        }

        return $slug;
    }

    private function ensureEligibleCourse(int $courseId): void
    {
        $isEligible = LearningCourse::query()
            ->whereKey($courseId)
            ->whereHas('category', fn ($query) => $query->active()->eligibleForLearning())
            ->exists();

        if (! $isEligible) {
            throw ValidationException::withMessages([
                'learning_course_id' => 'ابتدا دوره را به یکی از بخش‌های اصلی سامانه یا یک دسته‌بندی آموزشی فعال منتقل کنید.',
            ]);
        }
    }

}
