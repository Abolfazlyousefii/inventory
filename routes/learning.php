<?php

use App\Http\Controllers\LearningAdminController;
use App\Http\Controllers\LearningController;
use App\Http\Controllers\LearningPlaybackController;
use App\Http\Middleware\EnsureLearningAdministrator;
use App\Http\Middleware\EnsureLearningCsrf;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth', EnsureLearningCsrf::class])->prefix('learning')->name('learning.')->group(function () {
    Route::get('/', [LearningController::class, 'index'])->name('index');
    Route::get('/preferences', [LearningController::class, 'preferences'])->name('preferences.edit');
    Route::put('/preferences', [LearningController::class, 'updatePreferences'])->name('preferences.update');

    Route::get('/courses/{slug}', [LearningController::class, 'course'])->name('course');
    Route::get('/lessons/{slug}', [LearningController::class, 'lesson'])->name('lesson');
    Route::get('/lessons/{slug}/mini-player', [LearningController::class, 'miniPlayer'])->name('mini-player');
    Route::post('/lessons/{lesson}/progress', [LearningController::class, 'updateProgress'])
        ->whereNumber('lesson')->middleware('throttle:30,1')->name('progress.update');
    Route::put('/lessons/{lesson}/preferences', [LearningController::class, 'updateLessonPreferences'])
        ->whereNumber('lesson')->middleware('throttle:60,1,learning-lesson-preferences:')->name('lesson-preferences.update');
    Route::post('/lessons/{lesson}/notes', [LearningController::class, 'saveNote'])
        ->whereNumber('lesson')->middleware('throttle:30,1,learning-notes:')->name('notes.store');
    Route::put('/lessons/{lesson}/notes/{note}', [LearningController::class, 'updateNote'])
        ->whereNumber('lesson')->whereNumber('note')->middleware('throttle:30,1,learning-notes:')->name('notes.update');
    Route::delete('/lessons/{lesson}/notes/{note}', [LearningController::class, 'destroyNote'])
        ->whereNumber('lesson')->whereNumber('note')->middleware('throttle:30,1,learning-notes:')->name('notes.destroy');
    Route::post('/lessons/{lesson}/rating', [LearningController::class, 'saveRating'])
        ->whereNumber('lesson')->middleware('throttle:10,1')->name('ratings.store');
    Route::get('/media/{media}/stream', LearningPlaybackController::class)
        ->whereNumber('media')->name('media.stream');
    Route::get('/media/{media}/download', [LearningController::class, 'download'])
        ->whereNumber('media')->name('media.download');

    Route::prefix('admin')->name('admin.')->middleware(EnsureLearningAdministrator::class)->group(function () {
        Route::get('/', [LearningAdminController::class, 'index'])->name('index');

        Route::post('/categories', [LearningAdminController::class, 'storeCategory'])->name('categories.store');
        Route::put('/categories/{category}', [LearningAdminController::class, 'updateCategory'])->whereNumber('category')->name('categories.update');
        Route::delete('/categories/{category}', [LearningAdminController::class, 'destroyCategory'])->whereNumber('category')->name('categories.destroy');

        Route::post('/courses', [LearningAdminController::class, 'storeCourse'])->name('courses.store');
        Route::get('/courses/{course}/edit', [LearningAdminController::class, 'editCourse'])->whereNumber('course')->name('courses.edit');
        Route::put('/courses/{course}', [LearningAdminController::class, 'updateCourse'])->whereNumber('course')->name('courses.update');
        Route::post('/courses/{course}/lessons/reorder', \App\Http\Controllers\LearningLessonOrderController::class)
            ->whereNumber('course')->middleware('throttle:90,1,learning-order:')->name('courses.lessons.reorder');
        Route::post('/courses/{course}/publish', [LearningAdminController::class, 'publishCourse'])->whereNumber('course')->name('courses.publish');
        Route::delete('/courses/{course}', [LearningAdminController::class, 'destroyCourse'])->whereNumber('course')->name('courses.destroy');

        Route::post('/lessons', [LearningAdminController::class, 'storeLesson'])->name('lessons.store');
        Route::get('/lessons/{lesson}/preview', [LearningController::class, 'preview'])->whereNumber('lesson')->name('lessons.preview');
        Route::get('/lessons/{lesson}/edit', [LearningAdminController::class, 'editLesson'])->whereNumber('lesson')->name('lessons.edit');
        Route::put('/lessons/{lesson}', [LearningAdminController::class, 'updateLesson'])->whereNumber('lesson')->name('lessons.update');
        Route::delete('/lessons/{lesson}', [LearningAdminController::class, 'destroyLesson'])->whereNumber('lesson')->name('lessons.destroy');
        Route::post('/lessons/{lesson}/video-multipart/initiate', [LearningAdminController::class, 'initiateVideoMultipartUpload'])
            ->whereNumber('lesson')->middleware('throttle:10,1,learning-upload-initiate:')->name('lessons.video-multipart.initiate');
        Route::get('/lessons/{lesson}/video-multipart/{media}/status', [LearningAdminController::class, 'videoMultipartStatus'])
            ->whereNumber('lesson')->whereNumber('media')->middleware('throttle:30,1,learning-upload-status:')->name('lessons.video-multipart.status');
        Route::post('/lessons/{lesson}/video-multipart/{media}/parts', [LearningAdminController::class, 'videoMultipartPartUrls'])
            ->whereNumber('lesson')->whereNumber('media')->middleware('throttle:60,1,learning-upload-parts:')->name('lessons.video-multipart.parts');
        Route::put('/lessons/{lesson}/video-multipart/{media}/part/{part}', [LearningAdminController::class, 'relayVideoPart'])
            ->whereNumber('lesson')->whereNumber('media')->whereNumber('part')->middleware('throttle:240,1,learning-upload-upload-part:')->name('lessons.video-multipart.upload-part');
        Route::post('/lessons/{lesson}/video-multipart/{media}/complete', [LearningAdminController::class, 'finalizeVideoMultipartUpload'])
            ->whereNumber('lesson')->whereNumber('media')->middleware('throttle:10,1,learning-upload-complete:')->name('lessons.video-multipart.complete');
        Route::delete('/lessons/{lesson}/video-multipart/{media}', [LearningAdminController::class, 'abortVideoMultipartUpload'])
            ->whereNumber('lesson')->whereNumber('media')->middleware('throttle:10,1,learning-upload-abort:')->name('lessons.video-multipart.abort');
        Route::post('/lessons/{lesson}/attachments', [LearningAdminController::class, 'storeAttachment'])
            ->whereNumber('lesson')->name('lessons.attachments.store');
        Route::delete('/media/{media}', [LearningAdminController::class, 'destroyMedia'])
            ->whereNumber('media')->name('media.destroy');
    });
});
