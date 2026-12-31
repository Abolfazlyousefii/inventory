<?php $__env->startSection('title', 'آموزش سامانه'); ?>
<?php $__env->startSection('content_class', 'app-content-wide'); ?>

<?php $__env->startSection('content'); ?>
<div class="learning-page">
    <header class="learning-heading">
        <div class="learning-heading__copy">
            <span class="learning-eyebrow">پرسنل و همکاری</span>
            <h1>آموزش سامانه</h1>
            <p>راهنمای کار با بخش‌های مختلف نرم‌افزار؛ آموزش‌ها را جستجو کنید و از آخرین نقطه ادامه دهید.</p>
        </div>
        <div class="learning-heading__actions">
            <?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if BLOCK]><![endif]--><?php endif; ?><?php if(auth()->user()->isAdministrator()): ?>
                <a class="learning-button learning-button--primary" href="<?php echo e(route('learning.admin.index')); ?>">مدیریت آموزش</a>
            <?php endif; ?><?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if ENDBLOCK]><![endif]--><?php endif; ?>
        </div>
    </header>

    <form class="learning-filterbar" method="GET" action="<?php echo e(route('learning.index')); ?>">
        <label class="learning-search">
            <span aria-hidden="true">⌕</span>
            <span class="visually-hidden">جستجوی آموزش</span>
            <input type="search" name="q" value="<?php echo e($search); ?>" placeholder="نام قابلیت یا آموزش را جستجو کنید…" maxlength="120">
        </label>
        <label class="learning-filter">
            <span class="visually-hidden">دسته‌بندی آموزشی</span>
            <select name="category">
                <option value="">همه دسته‌های آموزشی</option>
                <?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if BLOCK]><![endif]--><?php endif; ?><?php if($sidebarCategories->isNotEmpty()): ?>
                    <optgroup label="بخش‌های سامانه">
                        <?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if BLOCK]><![endif]--><?php \Livewire\Features\SupportCompiledWireKeys\SupportCompiledWireKeys::openLoop(); ?><?php endif; ?><?php $__currentLoopData = $sidebarCategories; $__env->addLoop($__currentLoopData); foreach($__currentLoopData as $category): $__env->incrementLoopIndices(); $loop = $__env->getLastLoop(); ?><?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><?php \Livewire\Features\SupportCompiledWireKeys\SupportCompiledWireKeys::startLoopIteration(); ?><?php endif; ?>
                            <option value="<?php echo e($category->id); ?>" <?php if($selectedCategoryId === (int) $category->id): echo 'selected'; endif; ?>><?php echo e($category->name); ?></option>
                        <?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><?php \Livewire\Features\SupportCompiledWireKeys\SupportCompiledWireKeys::endLoop(); ?><?php endif; ?><?php endforeach; $__env->popLoop(); $loop = $__env->getLastLoop(); ?><?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if ENDBLOCK]><![endif]--><?php \Livewire\Features\SupportCompiledWireKeys\SupportCompiledWireKeys::closeLoop(); ?><?php endif; ?>
                    </optgroup>
                <?php endif; ?><?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if ENDBLOCK]><![endif]--><?php endif; ?>
                <?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if BLOCK]><![endif]--><?php endif; ?><?php if($customCategories->isNotEmpty()): ?>
                    <optgroup label="دسته‌های اختصاصی آموزش">
                        <?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if BLOCK]><![endif]--><?php \Livewire\Features\SupportCompiledWireKeys\SupportCompiledWireKeys::openLoop(); ?><?php endif; ?><?php $__currentLoopData = $customCategories; $__env->addLoop($__currentLoopData); foreach($__currentLoopData as $category): $__env->incrementLoopIndices(); $loop = $__env->getLastLoop(); ?><?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><?php \Livewire\Features\SupportCompiledWireKeys\SupportCompiledWireKeys::startLoopIteration(); ?><?php endif; ?>
                            <option value="<?php echo e($category->id); ?>" <?php if($selectedCategoryId === (int) $category->id): echo 'selected'; endif; ?>><?php echo e($category->name); ?></option>
                        <?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><?php \Livewire\Features\SupportCompiledWireKeys\SupportCompiledWireKeys::endLoop(); ?><?php endif; ?><?php endforeach; $__env->popLoop(); $loop = $__env->getLastLoop(); ?><?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if ENDBLOCK]><![endif]--><?php \Livewire\Features\SupportCompiledWireKeys\SupportCompiledWireKeys::closeLoop(); ?><?php endif; ?>
                    </optgroup>
                <?php endif; ?><?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if ENDBLOCK]><![endif]--><?php endif; ?>
            </select>
        </label>
        <label class="learning-filter">
            <span class="visually-hidden">وضعیت یادگیری</span>
            <select name="progress">
                <option value="">همه آموزش‌ها</option>
                <option value="in_progress" <?php if(request('progress') === 'in_progress'): echo 'selected'; endif; ?>>در حال یادگیری</option>
                <option value="completed" <?php if(request('progress') === 'completed'): echo 'selected'; endif; ?>>تکمیل‌شده</option>
            </select>
        </label>
        <button class="learning-button learning-button--primary" type="submit">جستجو</button>
        <?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if BLOCK]><![endif]--><?php endif; ?><?php if(request()->hasAny(['q', 'category', 'progress'])): ?>
            <a class="learning-reset" href="<?php echo e(route('learning.index')); ?>">پاک کردن فیلترها</a>
        <?php endif; ?><?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if ENDBLOCK]><![endif]--><?php endif; ?>
    </form>

    <div class="learning-results-meta">
        <span><?php echo e(number_format($courses->total())); ?> دوره آموزشی</span>
        <span>محتوای آموزشی به‌روز و قابل استفاده در موبایل</span>
    </div>

    <section class="learning-course-grid" aria-label="فهرست دوره‌ها">
        <?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if BLOCK]><![endif]--><?php \Livewire\Features\SupportCompiledWireKeys\SupportCompiledWireKeys::openLoop(); ?><?php endif; ?><?php $__empty_1 = true; $__currentLoopData = $courses; $__env->addLoop($__currentLoopData); foreach($__currentLoopData as $course): $__env->incrementLoopIndices(); $loop = $__env->getLastLoop(); $__empty_1 = false; ?><?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><?php \Livewire\Features\SupportCompiledWireKeys\SupportCompiledWireKeys::startLoopIteration(); ?><?php endif; ?>
            <?php
                $totalLessons = $course->lessons->count();
                $completedLessons = $course->lessons->filter(fn ($lesson) => $lesson->progress->first()?->completed_at)->count();
                $coursePercent = $totalLessons > 0 ? (int) round(($completedLessons / $totalLessons) * 100) : 0;
                $inProgress = $course->lessons->contains(fn ($lesson) => $lesson->progress->first() && ! $lesson->progress->first()->completed_at && $lesson->progress->first()->max_position_seconds > 0);
            ?>
            <article class="learning-course-card">
                <div class="learning-course-card__top">
                    <span class="learning-category-tag"><?php echo e($course->category->name); ?></span>
                    <span class="learning-course-count"><?php echo e(number_format($course->published_lessons_count)); ?> ویدئو</span>
                </div>
                <h2><a href="<?php echo e(route('learning.course', $course->slug)); ?>"><?php echo e($course->title); ?></a></h2>
                <p><?php echo e($course->description ?: 'آموزش قابلیت‌ها و مراحل کار با این بخش از سامانه.'); ?></p>
                <div class="learning-course-progress" aria-label="<?php echo e($coursePercent); ?> درصد تکمیل‌شده">
                    <div class="learning-course-progress__labels">
                        <span><?php echo e($completedLessons); ?> از <?php echo e($totalLessons); ?> آموزش تکمیل‌شده</span>
                        <strong><?php echo e($coursePercent); ?>٪</strong>
                    </div>
                    <div class="learning-progress-track"><span style="width: <?php echo e($coursePercent); ?>%"></span></div>
                </div>
                <div class="learning-course-card__footer">
                    <?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if BLOCK]><![endif]--><?php endif; ?><?php if($completedLessons === $totalLessons && $totalLessons > 0): ?>
                        <span class="learning-status learning-status--done">تکمیل‌شده</span>
                    <?php elseif($inProgress): ?>
                        <span class="learning-status learning-status--active">در حال یادگیری</span>
                    <?php else: ?>
                        <span class="learning-status">شروع‌نشده</span>
                    <?php endif; ?><?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if ENDBLOCK]><![endif]--><?php endif; ?>
                    <a href="<?php echo e(route('learning.course', $course->slug)); ?>">مشاهده آموزش‌ها <span aria-hidden="true">←</span></a>
                </div>
            </article>
        <?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><?php \Livewire\Features\SupportCompiledWireKeys\SupportCompiledWireKeys::endLoop(); ?><?php endif; ?><?php endforeach; $__env->popLoop(); $loop = $__env->getLastLoop(); if ($__empty_1): ?><?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><?php \Livewire\Features\SupportCompiledWireKeys\SupportCompiledWireKeys::closeLoop(); ?><?php endif; ?>
            <div class="learning-empty">
                <span class="learning-empty__icon" aria-hidden="true">⌕</span>
                <h2>آموزشی پیدا نشد</h2>
                <p>عبارت جستجو یا فیلترها را تغییر دهید. آموزش‌های جدید پس از انتشار توسط مدیر در این بخش نمایش داده می‌شوند.</p>
                <?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if BLOCK]><![endif]--><?php endif; ?><?php if(request()->hasAny(['q', 'category', 'progress'])): ?>
                    <a class="learning-button learning-button--quiet" href="<?php echo e(route('learning.index')); ?>">نمایش همه آموزش‌ها</a>
                <?php endif; ?><?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if ENDBLOCK]><![endif]--><?php endif; ?>
            </div>
        <?php endif; ?><?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if ENDBLOCK]><![endif]--><?php endif; ?>
    </section>

    <?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if BLOCK]><![endif]--><?php endif; ?><?php if($courses->hasPages()): ?>
        <div class="learning-pagination"><?php echo e($courses->links()); ?></div>
    <?php endif; ?><?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if ENDBLOCK]><![endif]--><?php endif; ?>
</div>
<?php $__env->stopSection(); ?>

<?php $__env->startPush('styles'); ?>
<link rel="stylesheet" href="<?php echo e(asset('css/learning.css')); ?>?v=<?php echo e(filemtime(public_path('css/learning.css'))); ?>">
<?php $__env->stopPush(); ?>

<?php echo $__env->make('layouts.app', array_diff_key(get_defined_vars(), ['__data' => 1, '__path' => 1]))->render(); ?><?php /**PATH F:\aria\inv\resources\views/learning/index.blade.php ENDPATH**/ ?>