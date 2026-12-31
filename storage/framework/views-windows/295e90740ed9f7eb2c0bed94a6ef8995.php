<?php $__env->startSection('title', $course->title); ?>
<?php $__env->startSection('content_class', 'app-content-wide'); ?>

<?php $__env->startSection('content'); ?>
<div class="learning-page">
    <nav class="learning-breadcrumb" aria-label="مسیر صفحه">
        <a href="<?php echo e(route('learning.index')); ?>">آموزش سامانه</a><span>/</span><span><?php echo e($course->category->name); ?></span>
    </nav>

    <header class="learning-course-hero">
        <div>
            <span class="learning-category-tag"><?php echo e($course->category->name); ?></span>
            <h1><?php echo e($course->title); ?></h1>
            <p><?php echo e($course->description ?: 'ویدئوهای آموزشی این بخش را به‌ترتیب مشاهده کنید و پیشرفت خود را دنبال کنید.'); ?></p>
            <div class="learning-course-hero__meta">
                <span><?php echo e(number_format($course->lessons->count())); ?> آموزش</span>
                <span><?php echo e(number_format($course->lessons->filter(fn ($lesson) => $lesson->progress->first()?->completed_at)->count())); ?> آموزش تکمیل‌شده</span>
            </div>
        </div>
        <a class="learning-button learning-button--quiet" href="<?php echo e(route('learning.index')); ?>">بازگشت به همه آموزش‌ها</a>
    </header>

    <section class="learning-lesson-list" aria-label="آموزش‌های دوره">
        <?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if BLOCK]><![endif]--><?php \Livewire\Features\SupportCompiledWireKeys\SupportCompiledWireKeys::openLoop(); ?><?php endif; ?><?php $__empty_1 = true; $__currentLoopData = $course->lessons; $__env->addLoop($__currentLoopData); foreach($__currentLoopData as $index => $lesson): $__env->incrementLoopIndices(); $loop = $__env->getLastLoop(); $__empty_1 = false; ?><?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><?php \Livewire\Features\SupportCompiledWireKeys\SupportCompiledWireKeys::startLoopIteration(); ?><?php endif; ?>
            <?php ($lessonProgress = $lesson->progress->first()); ?>
            <a class="learning-lesson-row" href="<?php echo e(route('learning.lesson', $lesson->slug)); ?>">
                <span class="learning-lesson-row__number"><?php echo e($index + 1); ?></span>
                <span class="learning-lesson-row__body">
                    <strong><?php echo e($lesson->title); ?></strong>
                    <small><?php echo e($lesson->summary ?: 'مشاهده ویدئوی آموزشی و نکات مرتبط'); ?></small>
                </span>
                <span class="learning-lesson-row__meta">
                    <?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if BLOCK]><![endif]--><?php endif; ?><?php if($lessonProgress?->completed_at): ?>
                        <span class="learning-status learning-status--done">تکمیل‌شده</span>
                    <?php elseif($lessonProgress && $lessonProgress->max_position_seconds > 0): ?>
                        <span class="learning-status learning-status--active"><?php echo e($lessonProgress->progress_percent); ?>٪ مشاهده</span>
                    <?php else: ?>
                        <span class="learning-status">شروع نشده</span>
                    <?php endif; ?><?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if ENDBLOCK]><![endif]--><?php endif; ?>
                    <span class="learning-lesson-row__arrow" aria-hidden="true">←</span>
                </span>
            </a>
        <?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><?php \Livewire\Features\SupportCompiledWireKeys\SupportCompiledWireKeys::endLoop(); ?><?php endif; ?><?php endforeach; $__env->popLoop(); $loop = $__env->getLastLoop(); if ($__empty_1): ?><?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><?php \Livewire\Features\SupportCompiledWireKeys\SupportCompiledWireKeys::closeLoop(); ?><?php endif; ?>
            <div class="learning-empty"><h2>هنوز آموزشی منتشر نشده است</h2><p>پس از انتشار ویدئوها، فهرست آن‌ها در این صفحه قرار می‌گیرد.</p></div>
        <?php endif; ?><?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if ENDBLOCK]><![endif]--><?php endif; ?>
    </section>
</div>
<?php $__env->stopSection(); ?>

<?php $__env->startPush('styles'); ?>
<link rel="stylesheet" href="<?php echo e(asset('css/learning.css')); ?>?v=<?php echo e(filemtime(public_path('css/learning.css'))); ?>">
<?php $__env->stopPush(); ?>

<?php echo $__env->make('layouts.app', array_diff_key(get_defined_vars(), ['__data' => 1, '__path' => 1]))->render(); ?><?php /**PATH F:\aria\inv\resources\views/learning/course.blade.php ENDPATH**/ ?>