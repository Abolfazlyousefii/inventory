<?php $__env->startSection('title', $lesson->title); ?>
<?php $__env->startSection('content_class', 'app-content-wide'); ?>

<?php $__env->startSection('content'); ?>
<?php
    $isPreview = $isPreview ?? false;
    $courseUrl = $isPreview ? route('learning.admin.index', ['course' => $lesson->learning_course_id]).'#learning-video-list' : route('learning.course', $lesson->course->slug);
    $homeUrl = $isPreview ? route('learning.admin.index') : route('learning.index');
?>
<div class="learning-page learning-page--lesson" data-learning-player
     data-progress-url="<?php echo e($isPreview ? '' : route('learning.progress.update', $lesson)); ?>"
     data-resume-at="<?php echo e($progress?->last_position_seconds ?? 0); ?>"
     data-duration="<?php echo e($lesson->duration_seconds ?? $progress?->duration_seconds ?? 0); ?>"
     data-mini-player-url="<?php echo e($isPreview ? '' : route('learning.mini-player', $lesson->slug)); ?>"
     data-autoplay="0">
    <nav class="learning-breadcrumb" aria-label="مسیر صفحه">
        <a href="<?php echo e($homeUrl); ?>">آموزش سامانه</a><span>/</span>
        <a href="<?php echo e($courseUrl); ?>"><?php echo e($lesson->course->title); ?></a><span>/</span>
        <span><?php echo e($lesson->title); ?></span>
    </nav>

    <?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if BLOCK]><![endif]--><?php endif; ?><?php if($isPreview): ?>
        <div class="learning-admin-notice" role="status"><strong>پیش‌نمایش مدیر</strong><span>نمایش آزمایشی؛ وضعیت انتشار تغییر نمی‌کند.</span><a href="<?php echo e(route('learning.admin.lessons.edit', $lesson)); ?>">ویرایش آموزش</a></div>
    <?php endif; ?><?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if ENDBLOCK]><![endif]--><?php endif; ?>
    <header class="learning-lesson-heading">
        <div>
            <span class="learning-category-tag"><?php echo e($lesson->course->category->name); ?> · <?php echo e($lesson->course->title); ?></span>
            <h1><?php echo e($lesson->title); ?></h1>
            <?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if BLOCK]><![endif]--><?php endif; ?><?php if($lesson->summary): ?><p><?php echo e($lesson->summary); ?></p><?php endif; ?><?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if ENDBLOCK]><![endif]--><?php endif; ?>
        </div>
        <div class="learning-lesson-heading__actions">
            <a class="learning-button learning-button--quiet" href="<?php echo e($courseUrl); ?>">همه ویدئوهای دوره</a>
            <button type="button" class="learning-button learning-button--quiet" data-learning-related-toggle aria-expanded="false" aria-controls="learningRelatedLessons">
                فهرست این دوره <span class="learning-button__count"><?php echo e($relatedLessons->count() + 1); ?></span>
            </button>
        </div>
    </header>

    <div class="learning-related-panel" id="learningRelatedLessons" data-learning-related-panel hidden>
        <div class="learning-related-panel__head"><strong>آموزش‌های همین دوره</strong><a href="<?php echo e($courseUrl); ?>">مشاهده فهرست کامل</a></div>
        <div class="learning-related-list">
            <a class="learning-related-item is-current" href="<?php echo e($isPreview ? route('learning.admin.lessons.preview', $lesson) : route('learning.lesson', $lesson->slug)); ?>"><span>در حال مشاهده</span><strong><?php echo e($lesson->title); ?></strong></a>
            <?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if BLOCK]><![endif]--><?php \Livewire\Features\SupportCompiledWireKeys\SupportCompiledWireKeys::openLoop(); ?><?php endif; ?><?php $__currentLoopData = $relatedLessons; $__env->addLoop($__currentLoopData); foreach($__currentLoopData as $related): $__env->incrementLoopIndices(); $loop = $__env->getLastLoop(); ?><?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><?php \Livewire\Features\SupportCompiledWireKeys\SupportCompiledWireKeys::startLoopIteration(); ?><?php endif; ?>
                <?php ($relatedProgress = $isPreview ? null : $related->progress->first()); ?>
                <a class="learning-related-item" href="<?php echo e($isPreview ? route('learning.admin.lessons.preview', $related) : route('learning.lesson', $related->slug)); ?>">
                    <span><?php echo e($isPreview ? ($related->is_published ? 'منتشرشده' : 'پیش‌نویس') : ($relatedProgress?->completed_at ? 'تکمیل‌شده' : ($relatedProgress && $relatedProgress->max_position_seconds > 0 ? 'در حال یادگیری' : 'شروع نشده'))); ?></span>
                    <strong><?php echo e($related->title); ?></strong>
                </a>
            <?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><?php \Livewire\Features\SupportCompiledWireKeys\SupportCompiledWireKeys::endLoop(); ?><?php endif; ?><?php endforeach; $__env->popLoop(); $loop = $__env->getLastLoop(); ?><?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if ENDBLOCK]><![endif]--><?php \Livewire\Features\SupportCompiledWireKeys\SupportCompiledWireKeys::closeLoop(); ?><?php endif; ?>
        </div>
    </div>

    <div class="learning-lesson-layout">
        <main class="learning-lesson-main">
            <section class="learning-video-card">
                <?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if BLOCK]><![endif]--><?php endif; ?><?php if($videoUrl): ?>
                    <div class="learning-video-frame" data-learning-video-frame>
                        <video class="learning-native-video" src="<?php echo e($videoUrl); ?>" controls playsinline preload="metadata"
                               poster="<?php echo e(asset('images/learning-poster.jpg')); ?>" data-learning-video
                               data-learning-fallback-src="<?php echo e(route('learning.media.stream', $lesson->videoMedia, false)); ?>"
                               <?php if($isPreview || ! $lessonPreferences->pip_enabled): ?> disablepictureinpicture <?php endif; ?>></video>
                    </div>
                    <div class="learning-player-toolbar">
                        <div class="learning-player-toolbar__left">
                            <button type="button" class="learning-tool-button learning-icon-button" data-learning-seek="-10" title="۱۰ ثانیه عقب" aria-label="۱۰ ثانیه عقب"><span dir="ltr">−10</span></button>
                            <button type="button" class="learning-tool-button learning-icon-button" data-learning-seek="10" title="۱۰ ثانیه جلو" aria-label="۱۰ ثانیه جلو"><span dir="ltr">+10</span></button>
                            <?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if BLOCK]><![endif]--><?php endif; ?><?php if($videoDownloadUrl): ?>
                                <a class="learning-tool-button learning-icon-button" href="<?php echo e($videoDownloadUrl); ?>" rel="nofollow" title="دانلود ویدئو" aria-label="دانلود ویدئو"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 3v12m-5-5 5 5 5-5M4 17v3h16v-3"/></svg></a>
                            <?php endif; ?><?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if ENDBLOCK]><![endif]--><?php endif; ?>
                            <details class="learning-video-settings">
                                <summary class="learning-tool-button learning-icon-button" title="تنظیمات ویدئو" aria-label="تنظیمات ویدئو"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="3"/><path d="M12 2v3m0 14v3M2 12h3m14 0h3M4.9 4.9 7 7m10 10 2.1 2.1M4.9 19.1 7 17M17 7l2.1-2.1"/><circle cx="12" cy="12" r="7"/></svg></summary>
                                <div class="learning-video-settings__panel" <?php if (! ($isPreview)): ?> data-learning-lesson-preferences data-preferences-url="<?php echo e(route('learning.lesson-preferences.update', $lesson, false)); ?>" <?php endif; ?>>
                                    <strong>تنظیمات ویدئو</strong>
                                    <label class="learning-video-settings__option">
                                        <span><b>سرعت پخش</b></span>
                                        <select name="playback_rate" data-learning-rate aria-label="سرعت پخش" <?php if (! ($isPreview)): ?> disabled <?php endif; ?>>
                                            <?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if BLOCK]><![endif]--><?php \Livewire\Features\SupportCompiledWireKeys\SupportCompiledWireKeys::openLoop(); ?><?php endif; ?><?php $__currentLoopData = [0.5, 0.75, 1, 1.25, 1.5, 1.75, 2]; $__env->addLoop($__currentLoopData); foreach($__currentLoopData as $rate): $__env->incrementLoopIndices(); $loop = $__env->getLastLoop(); ?><?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><?php \Livewire\Features\SupportCompiledWireKeys\SupportCompiledWireKeys::startLoopIteration(); ?><?php endif; ?>
                                                <option value="<?php echo e($rate); ?>" <?php if((float) ($lessonPreferences->playback_rate ?? 1) === (float) $rate): echo 'selected'; endif; ?>><?php echo e($rate); ?>×</option>
                                            <?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><?php \Livewire\Features\SupportCompiledWireKeys\SupportCompiledWireKeys::endLoop(); ?><?php endif; ?><?php endforeach; $__env->popLoop(); $loop = $__env->getLastLoop(); ?><?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if ENDBLOCK]><![endif]--><?php \Livewire\Features\SupportCompiledWireKeys\SupportCompiledWireKeys::closeLoop(); ?><?php endif; ?>
                                        </select>
                                    </label>
                                    <?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if BLOCK]><![endif]--><?php endif; ?><?php if (! ($isPreview)): ?>
                                    <div class="learning-video-settings__row">
                                        <label class="learning-video-settings__option">
                                            <span><b>پنجره کوچک</b></span>
                                            <input type="checkbox" name="mini_player_enabled" value="1" <?php if($lessonPreferences->mini_player_enabled): echo 'checked'; endif; ?> disabled>
                                        </label>
                                    </div>
                                    <div class="learning-video-settings__row">
                                        <label class="learning-video-settings__option">
                                            <span><b>تصویر در تصویر</b></span>
                                            <input type="checkbox" name="pip_enabled" value="1" <?php if($lessonPreferences->pip_enabled): echo 'checked'; endif; ?> disabled>
                                        </label>
                                    </div>
                                    <span class="learning-settings-status" data-learning-lesson-preferences-status role="status" aria-live="polite"></span>
                                    <?php endif; ?><?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if ENDBLOCK]><![endif]--><?php endif; ?>
                                </div>
                            </details>
                        </div>
                    </div>
                    <div class="learning-playback-status"><span class="learning-video-feedback" data-learning-video-feedback role="status" aria-live="polite"></span><button class="learning-tool-button" type="button" data-learning-retry hidden>تلاش دوباره</button></div>
                    <div class="learning-resume-hint" data-learning-resume-hint hidden>ادامه از آخرین نقطه مشاهده‌شده…</div>
                <?php else: ?>
                    <div class="learning-video-unavailable"><span aria-hidden="true">▶</span><strong>ویدئوی این آموزش هنوز در دسترس نیست.</strong><p>در صورت نیاز با مدیر سامانه هماهنگ کنید.</p></div>
                <?php endif; ?><?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if ENDBLOCK]><![endif]--><?php endif; ?>
            </section>

            <section class="learning-info-card">
                <div class="learning-section-heading"><div><span class="learning-eyebrow">درباره آموزش</span><h2>توضیحات و نکات</h2></div>
                    <?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if BLOCK]><![endif]--><?php endif; ?><?php if($progress?->completed_at): ?><span class="learning-status learning-status--done">این آموزش تکمیل شده</span><?php endif; ?><?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if ENDBLOCK]><![endif]--><?php endif; ?>
                </div>
                <div class="learning-description"><?php echo nl2br(e($lesson->description ?: $lesson->summary ?: 'برای این آموزش توضیحات بیشتری ثبت نشده است.')); ?></div>
                <?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if BLOCK]><![endif]--><?php endif; ?><?php if($attachments->isNotEmpty()): ?>
                    <div class="learning-attachments">
                        <h3>فایل‌های همراه آموزش</h3>
                        <?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if BLOCK]><![endif]--><?php \Livewire\Features\SupportCompiledWireKeys\SupportCompiledWireKeys::openLoop(); ?><?php endif; ?><?php $__currentLoopData = $attachments; $__env->addLoop($__currentLoopData); foreach($__currentLoopData as $attachment): $__env->incrementLoopIndices(); $loop = $__env->getLastLoop(); ?><?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><?php \Livewire\Features\SupportCompiledWireKeys\SupportCompiledWireKeys::startLoopIteration(); ?><?php endif; ?>
                            <a class="learning-attachment" href="<?php echo e($attachment->download_url); ?>" rel="nofollow">
                                <span class="learning-attachment__icon">↧</span>
                                <span><strong><?php echo e($attachment->original_name); ?></strong><small><?php echo e($attachment->size_bytes ? number_format($attachment->size_bytes / 1024, 0).' KB' : 'فایل پیوست'); ?></small></span>
                                <span class="learning-attachment__download">دانلود</span>
                            </a>
                        <?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><?php \Livewire\Features\SupportCompiledWireKeys\SupportCompiledWireKeys::endLoop(); ?><?php endif; ?><?php endforeach; $__env->popLoop(); $loop = $__env->getLastLoop(); ?><?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if ENDBLOCK]><![endif]--><?php \Livewire\Features\SupportCompiledWireKeys\SupportCompiledWireKeys::closeLoop(); ?><?php endif; ?>
                    </div>
                <?php endif; ?><?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if ENDBLOCK]><![endif]--><?php endif; ?>
            </section>

            <?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if BLOCK]><![endif]--><?php endif; ?><?php if (! ($isPreview)): ?>
            <section class="learning-personal-card">
                <div class="learning-section-heading"><div><span class="learning-eyebrow">فقط برای حساب شما</span><h2>یادداشت‌های من</h2></div><span class="learning-private-label">خصوصی</span></div>
                <div data-learning-notes-list class="learning-notes-list">
                    <?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if BLOCK]><![endif]--><?php \Livewire\Features\SupportCompiledWireKeys\SupportCompiledWireKeys::openLoop(); ?><?php endif; ?><?php $__currentLoopData = $notes; $__env->addLoop($__currentLoopData); foreach($__currentLoopData as $entry): $__env->incrementLoopIndices(); $loop = $__env->getLastLoop(); ?><?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><?php \Livewire\Features\SupportCompiledWireKeys\SupportCompiledWireKeys::startLoopIteration(); ?><?php endif; ?>
                        <article class="learning-note-entry" data-learning-note-id="<?php echo e($entry->id); ?>">
                            <div class="learning-note-entry__head">
                                <time data-learning-note-date><?php echo e($entry->updated_at?->format('Y/m/d · H:i')); ?></time>
                                <div class="learning-note-entry__actions">
                                    <button type="button" class="learning-note-action" data-learning-note-edit disabled>ویرایش</button>
                                    <button type="button" class="learning-note-action learning-note-action--delete" data-learning-note-delete disabled>حذف</button>
                                </div>
                            </div>
                            <p data-learning-note-content><?php echo e($entry->content); ?></p>
                        </article>
                    <?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><?php \Livewire\Features\SupportCompiledWireKeys\SupportCompiledWireKeys::endLoop(); ?><?php endif; ?><?php endforeach; $__env->popLoop(); $loop = $__env->getLastLoop(); ?><?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if ENDBLOCK]><![endif]--><?php \Livewire\Features\SupportCompiledWireKeys\SupportCompiledWireKeys::closeLoop(); ?><?php endif; ?>
                </div>
                <p class="learning-notes-empty learning-muted" data-learning-notes-empty <?php if($notes->isNotEmpty()): ?> hidden <?php endif; ?>>هنوز یادداشتی ثبت نکرده‌اید.</p>
                <template data-learning-note-template>
                    <article class="learning-note-entry" data-learning-note-id="">
                        <div class="learning-note-entry__head">
                            <time data-learning-note-date></time>
                            <div class="learning-note-entry__actions">
                                <button type="button" class="learning-note-action" data-learning-note-edit>ویرایش</button>
                                <button type="button" class="learning-note-action learning-note-action--delete" data-learning-note-delete>حذف</button>
                            </div>
                        </div>
                        <p data-learning-note-content></p>
                    </article>
                </template>
                <form method="POST" action="<?php echo e(route('learning.notes.store', $lesson, false)); ?>" data-learning-note-form data-note-url="<?php echo e(route('learning.notes.store', $lesson, false)); ?>">
                    <?php echo csrf_field(); ?>
                    <label class="learning-note-compose-label" for="learningPersonalNote" data-learning-note-label>یادداشت جدید</label>
                    <textarea id="learningPersonalNote" name="content" rows="3" maxlength="12000" required placeholder="یادداشت خود را بنویسید…"></textarea>
                    <div class="learning-note-footer"><span data-learning-note-status role="status" aria-live="polite"></span><div class="learning-note-entry__actions"><button type="button" class="learning-button learning-button--quiet" data-learning-note-cancel hidden>انصراف</button><button class="learning-button learning-button--primary" type="submit" disabled>افزودن یادداشت</button></div></div>
                </form>
            </section>
            <?php endif; ?><?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if ENDBLOCK]><![endif]--><?php endif; ?>
            <?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if BLOCK]><![endif]--><?php endif; ?><?php if($isPreview): ?>
                <section class="learning-info-card learning-admin-feedback" id="learning-feedback">
                    <div class="learning-section-heading"><h2>بازخورد کاربران</h2><span class="learning-private-label"><?php echo e(number_format($ratingCount)); ?> امتیاز · <?php echo e($ratingAverage ?: '—'); ?> از ۵</span></div>
                    <?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if BLOCK]><![endif]--><?php \Livewire\Features\SupportCompiledWireKeys\SupportCompiledWireKeys::openLoop(); ?><?php endif; ?><?php $__empty_1 = true; $__currentLoopData = $feedback; $__env->addLoop($__currentLoopData); foreach($__currentLoopData as $entry): $__env->incrementLoopIndices(); $loop = $__env->getLastLoop(); $__empty_1 = false; ?><?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><?php \Livewire\Features\SupportCompiledWireKeys\SupportCompiledWireKeys::startLoopIteration(); ?><?php endif; ?>
                        <article class="learning-feedback-entry">
                            <div><strong><?php echo e($entry->user?->name ?? 'کاربر'); ?></strong><span dir="ltr" aria-label="<?php echo e($entry->rating); ?> از ۵"><?php echo e(str_repeat('★', $entry->rating)); ?><?php echo e(str_repeat('☆', 5 - $entry->rating)); ?></span></div>
                            <?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if BLOCK]><![endif]--><?php endif; ?><?php if($entry->comment): ?><p><?php echo e($entry->comment); ?></p><?php else: ?><small>بدون نظر متنی</small><?php endif; ?><?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if ENDBLOCK]><![endif]--><?php endif; ?>
                        </article>
                    <?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><?php \Livewire\Features\SupportCompiledWireKeys\SupportCompiledWireKeys::endLoop(); ?><?php endif; ?><?php endforeach; $__env->popLoop(); $loop = $__env->getLastLoop(); if ($__empty_1): ?><?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><?php \Livewire\Features\SupportCompiledWireKeys\SupportCompiledWireKeys::closeLoop(); ?><?php endif; ?>
                        <p class="learning-muted">هنوز بازخوردی ثبت نشده است.</p>
                    <?php endif; ?><?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if ENDBLOCK]><![endif]--><?php endif; ?>
                    <?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if BLOCK]><![endif]--><?php endif; ?><?php if($feedback->hasPages()): ?><div class="learning-pagination"><?php echo e($feedback->fragment('learning-feedback')->links()); ?></div><?php endif; ?><?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if ENDBLOCK]><![endif]--><?php endif; ?>
                </section>
            <?php endif; ?><?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if ENDBLOCK]><![endif]--><?php endif; ?>
        </main>

        <aside class="learning-lesson-aside">
            <?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if BLOCK]><![endif]--><?php endif; ?><?php if (! ($isPreview)): ?>
            <section class="learning-rating-card">
                <span class="learning-eyebrow">بازخورد شما</span>
                <h2>این آموزش چقدر مفید بود؟</h2>
                <div class="learning-rating-summary"><strong><?php echo e($ratingAverage ?: '—'); ?></strong><span>از ۵ · <?php echo e(number_format($ratingCount)); ?> امتیاز</span></div>
                <form method="POST" action="<?php echo e(route('learning.ratings.store', $lesson, false)); ?>" data-learning-rating-form data-rating-url="<?php echo e(route('learning.ratings.store', $lesson, false)); ?>">
                    <?php echo csrf_field(); ?>
                    <input type="hidden" name="rating" value="<?php echo e($rating?->rating ?? 0); ?>" data-learning-rating-value>
                    <div class="learning-stars" role="group" aria-label="امتیاز از یک تا پنج">
                        <?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if BLOCK]><![endif]--><?php \Livewire\Features\SupportCompiledWireKeys\SupportCompiledWireKeys::openLoop(); ?><?php endif; ?><?php $__currentLoopData = range(1,5); $__env->addLoop($__currentLoopData); foreach($__currentLoopData as $star): $__env->incrementLoopIndices(); $loop = $__env->getLastLoop(); ?><?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><?php \Livewire\Features\SupportCompiledWireKeys\SupportCompiledWireKeys::startLoopIteration(); ?><?php endif; ?>
                            <button type="button" data-learning-star="<?php echo e($star); ?>" aria-label="<?php echo e($star); ?> از ۵" aria-pressed="<?php echo e((int) ($rating?->rating ?? 0) >= $star ? 'true' : 'false'); ?>">★</button>
                        <?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><?php \Livewire\Features\SupportCompiledWireKeys\SupportCompiledWireKeys::endLoop(); ?><?php endif; ?><?php endforeach; $__env->popLoop(); $loop = $__env->getLastLoop(); ?><?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if ENDBLOCK]><![endif]--><?php \Livewire\Features\SupportCompiledWireKeys\SupportCompiledWireKeys::closeLoop(); ?><?php endif; ?>
                    </div>
                    <label class="visually-hidden" for="learningRatingComment">نظر اختیاری درباره آموزش</label>
                    <textarea id="learningRatingComment" name="comment" rows="3" maxlength="1000" placeholder="نظر کوتاه شما (اختیاری)"><?php echo e($rating?->comment); ?></textarea>
                    <p class="learning-feedback-hint">نظر شما برای مدیران آموزش قابل مشاهده است.</p>
                    <button class="learning-button learning-button--primary learning-button--block" type="submit" disabled>ثبت امتیاز</button>
                    <div class="learning-form-status" data-learning-rating-status role="status" aria-live="polite"><?php echo e($rating ? 'بازخورد شما ثبت شده است.' : ''); ?></div>
                </form>
            </section>

            <section class="learning-progress-card">
                <div class="learning-progress-card__top"><strong>پیشرفت شما</strong><span><?php echo e($progress?->progress_percent ?? 0); ?>٪</span></div>
                <div class="learning-progress-track"><span style="width: <?php echo e($progress?->progress_percent ?? 0); ?>%"></span></div>
                <p><?php echo e($progress?->completed_at ? 'این آموزش را با موفقیت به پایان رسانده‌اید.' : 'میزان مشاهده و آخرین موقعیت شما به‌صورت خودکار ذخیره می‌شود.'); ?></p>
            </section>

            <?php endif; ?><?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if ENDBLOCK]><![endif]--><?php endif; ?>
            <a class="learning-next-link" href="<?php echo e($courseUrl); ?>"><span>←</span><span><strong>بازگشت به فهرست دوره</strong><small>مشاهده همه آموزش‌های این عنوان</small></span></a>
        </aside>
    </div>
</div>
<?php $__env->stopSection(); ?>

<?php $__env->startPush('styles'); ?>
<?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if BLOCK]><![endif]--><?php endif; ?><?php if($videoUrl && ($mediaHost = parse_url($videoUrl, PHP_URL_HOST))): ?>
    <?php ($mediaOrigin = parse_url($videoUrl, PHP_URL_SCHEME).'://'.$mediaHost.(parse_url($videoUrl, PHP_URL_PORT) ? ':'.parse_url($videoUrl, PHP_URL_PORT) : '')); ?>
    <link rel="preconnect" href="<?php echo e($mediaOrigin); ?>">
<?php endif; ?><?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if ENDBLOCK]><![endif]--><?php endif; ?>
<link rel="stylesheet" href="<?php echo e(asset('css/learning.css')); ?>?v=<?php echo e(filemtime(public_path('css/learning.css'))); ?>">
<?php $__env->stopPush(); ?>

<?php $__env->startPush('scripts'); ?>
<script src="<?php echo e(asset('js/learning.js')); ?>?v=<?php echo e(filemtime(public_path('js/learning.js'))); ?>"></script>
<?php $__env->stopPush(); ?>

<?php echo $__env->make('layouts.app', array_diff_key(get_defined_vars(), ['__data' => 1, '__path' => 1]))->render(); ?><?php /**PATH F:\aria\inv\resources\views/learning/lesson.blade.php ENDPATH**/ ?>