<?php

namespace App\Http\Controllers;

use App\Models\LearningCourse;
use App\Models\LearningLesson;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class LearningLessonOrderController extends Controller
{
    public function __invoke(Request $request, LearningCourse $course): JsonResponse
    {
        $data = $request->validate([
            'original_ids' => ['required', 'array', 'list', 'min:1', 'max:9999'],
            'original_ids.*' => ['required', 'integer', 'min:1', 'distinct'],
            'lesson_ids' => ['required', 'array', 'list', 'min:1', 'max:9999'],
            'lesson_ids.*' => ['required', 'integer', 'min:1', 'distinct'],
        ]);

        $original = array_map('intval', $data['original_ids']);
        $desired = array_map('intval', $data['lesson_ids']);

        return DB::transaction(function () use ($course, $original, $desired): JsonResponse {
            $lockedCourse = LearningCourse::query()->lockForUpdate()->findOrFail($course->id);
            $lessons = $lockedCourse->lessons()->lockForUpdate()->get(['id', 'sort_order']);
            $current = $lessons->map(fn (LearningLesson $lesson): int => (int) $lesson->id)->all();

            // Reject stale lists, missing IDs, duplicates and lessons from another course.
            if ($current !== $original) {
                return response()->json(['message' => 'فهرست ویدئوها تغییر کرده است؛ صفحه را تازه‌سازی کنید.'], 409);
            }
            $expectedSet = $current;
            $desiredSet = $desired;
            sort($expectedSet, SORT_NUMERIC);
            sort($desiredSet, SORT_NUMERIC);
            if ($expectedSet !== $desiredSet) {
                return response()->json(['message' => 'ترتیب ارسالی با ویدئوهای این دوره مطابقت ندارد.'], 422);
            }

            // Compact the course order into positions compatible with the existing editor.
            $byId = $lessons->keyBy('id');
            foreach ($desired as $index => $id) {
                $lesson = $byId->get($id);
                $position = $index + 1;
                if ((int) $lesson->sort_order !== $position) {
                    $lesson->update(['sort_order' => $position]);
                }
            }

            return response()->json(['lesson_ids' => $desired]);
        }, 3);
    }
}
