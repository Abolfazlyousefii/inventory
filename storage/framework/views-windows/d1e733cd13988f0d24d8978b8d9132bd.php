<?php $__env->startSection('title', 'ویرایش دوره آموزشی'); ?>
<?php $__env->startSection('content_class', 'app-content-wide'); ?>

<?php $__env->startSection('content'); ?>
<div class="learning-page learning-admin-page">
    <nav class="learning-breadcrumb"><a href="<?php echo e(route('learning.admin.index')); ?>">مدیریت آموزش</a><span>/</span><span>ویرایش دوره</span></nav>
    <header class="learning-heading"><div class="learning-heading__copy"><span class="learning-eyebrow">ویرایش عنوان دوره</span><h1><?php echo e($course->title); ?></h1><p>دوره شامل چند آموزش با عنوان قابلیت‌های مستقل است.</p></div><a class="learning-button learning-button--quiet" href="<?php echo e(route('learning.admin.index')); ?>">بازگشت به مدیریت</a></header>

    <?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if BLOCK]><![endif]--><?php endif; ?><?php if(!$course->category->isAvailableForLearning()): ?>
        <div class="learning-admin-notice" role="status">
            <strong>این دوره به یک دسته قدیمی یا غیرفعال متصل است.</strong>
            <span>برای نمایش به کاربران، یک بخش اصلی سامانه یا دسته‌بندی اختصاصی فعال انتخاب کنید. اطلاعات، ویدئوها و فایل‌های فعلی حفظ می‌شوند.</span>
        </div>
    <?php endif; ?><?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if ENDBLOCK]><![endif]--><?php endif; ?>

    <section class="learning-admin-panel learning-form-panel">
        <form class="learning-admin-form" method="POST" action="<?php echo e(route('learning.admin.courses.update', $course)); ?>">
            <?php echo csrf_field(); ?> <?php echo method_field('PUT'); ?>
            <label>بخش یا دسته آموزشی
                <select name="learning_category_id" required>
                    <option value="">انتخاب دسته</option>
                    <?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if BLOCK]><![endif]--><?php endif; ?><?php if($sidebarCategories->isNotEmpty()): ?>
                        <optgroup label="بخش‌های اصلی سامانه">
                            <?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if BLOCK]><![endif]--><?php \Livewire\Features\SupportCompiledWireKeys\SupportCompiledWireKeys::openLoop(); ?><?php endif; ?><?php $__currentLoopData = $sidebarCategories; $__env->addLoop($__currentLoopData); foreach($__currentLoopData as $category): $__env->incrementLoopIndices(); $loop = $__env->getLastLoop(); ?><?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><?php \Livewire\Features\SupportCompiledWireKeys\SupportCompiledWireKeys::startLoopIteration(); ?><?php endif; ?>
                                <option value="<?php echo e($category->id); ?>" <?php if($course->learning_category_id === $category->id): echo 'selected'; endif; ?>><?php echo e($category->name); ?></option>
                            <?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><?php \Livewire\Features\SupportCompiledWireKeys\SupportCompiledWireKeys::endLoop(); ?><?php endif; ?><?php endforeach; $__env->popLoop(); $loop = $__env->getLastLoop(); ?><?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if ENDBLOCK]><![endif]--><?php \Livewire\Features\SupportCompiledWireKeys\SupportCompiledWireKeys::closeLoop(); ?><?php endif; ?>
                        </optgroup>
                    <?php endif; ?><?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if ENDBLOCK]><![endif]--><?php endif; ?>
                    <?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if BLOCK]><![endif]--><?php endif; ?><?php if($customCategories->isNotEmpty()): ?>
                        <optgroup label="دسته‌بندی‌های اختصاصی آموزش">
                            <?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if BLOCK]><![endif]--><?php \Livewire\Features\SupportCompiledWireKeys\SupportCompiledWireKeys::openLoop(); ?><?php endif; ?><?php $__currentLoopData = $customCategories; $__env->addLoop($__currentLoopData); foreach($__currentLoopData as $category): $__env->incrementLoopIndices(); $loop = $__env->getLastLoop(); ?><?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><?php \Livewire\Features\SupportCompiledWireKeys\SupportCompiledWireKeys::startLoopIteration(); ?><?php endif; ?>
                                <option value="<?php echo e($category->id); ?>" <?php if($course->learning_category_id === $category->id): echo 'selected'; endif; ?>><?php echo e($category->name); ?><?php echo e(!$category->is_active ? ' (غیرفعال)' : ''); ?></option>
                            <?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><?php \Livewire\Features\SupportCompiledWireKeys\SupportCompiledWireKeys::endLoop(); ?><?php endif; ?><?php endforeach; $__env->popLoop(); $loop = $__env->getLastLoop(); ?><?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if ENDBLOCK]><![endif]--><?php \Livewire\Features\SupportCompiledWireKeys\SupportCompiledWireKeys::closeLoop(); ?><?php endif; ?>
                        </optgroup>
                    <?php endif; ?><?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if ENDBLOCK]><![endif]--><?php endif; ?>
                </select>
            </label>
            <label>عنوان دوره<input name="title" value="<?php echo e($course->title); ?>" required maxlength="160"></label>
            <label class="learning-admin-field--full">توضیحات<textarea name="description" rows="5" maxlength="5000"><?php echo e($course->description); ?></textarea></label>
            <label>ترتیب نمایش<input type="number" name="sort_order" min="0" max="9999" value="<?php echo e($course->sort_order); ?>"></label>
            <label class="learning-check-row"><input type="checkbox" name="is_published" value="1" <?php if($course->is_published): echo 'checked'; endif; ?>> دوره برای کاربران منتشر شود</label>
            <div class="learning-admin-actions learning-admin-field--full"><button class="learning-button learning-button--primary" type="submit"><?php echo $__env->make('learning.admin.partials.action-icon', ['icon' => 'check'], array_diff_key(get_defined_vars(), ['__data' => 1, '__path' => 1]))->render(); ?><span>ذخیره تغییرات</span></button></div>
        </form>
    </section>

    <section id="learning-course-videos" class="learning-admin-panel learning-form-panel">
        <div class="learning-section-heading"><div><span class="learning-eyebrow">محتوای دوره</span><h2>ویدئوهای دوره</h2></div><div class="learning-admin-actions learning-admin-actionbar">
            <?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if BLOCK]><![endif]--><?php endif; ?><?php if($course->category->isAvailableForLearning()): ?>
                <a class="learning-admin-action learning-admin-action--accent" href="<?php echo e(route('learning.admin.index', ['course' => $course->id])); ?>#learning-new-video"><?php echo $__env->make('learning.admin.partials.action-icon', ['icon' => 'plus'], array_diff_key(get_defined_vars(), ['__data' => 1, '__path' => 1]))->render(); ?><span>افزودن ویدئو</span></a>
            <?php endif; ?><?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if ENDBLOCK]><![endif]--><?php endif; ?>
            <span class="learning-admin-count"><?php echo e($course->lessons->count()); ?></span></div></div>
        <?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if BLOCK]><![endif]--><?php endif; ?><?php if($course->lessons->count() > 1): ?>
            <div id="learning-lesson-order-status" class="learning-order-status" role="status" aria-live="polite">برای فعال شدن مرتب‌سازی، بارگذاری کامل صفحه لازم است.</div>
        <?php endif; ?><?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if ENDBLOCK]><![endif]--><?php endif; ?>
        <div class="learning-admin-list" data-learning-lesson-order data-reorder-url="<?php echo e(route('learning.admin.courses.lessons.reorder', $course)); ?>" data-csrf-token="<?php echo e(csrf_token()); ?>">
            <?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if BLOCK]><![endif]--><?php \Livewire\Features\SupportCompiledWireKeys\SupportCompiledWireKeys::openLoop(); ?><?php endif; ?><?php $__empty_1 = true; $__currentLoopData = $course->lessons; $__env->addLoop($__currentLoopData); foreach($__currentLoopData as $lesson): $__env->incrementLoopIndices(); $loop = $__env->getLastLoop(); $__empty_1 = false; ?><?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><?php \Livewire\Features\SupportCompiledWireKeys\SupportCompiledWireKeys::startLoopIteration(); ?><?php endif; ?>
                <?php
                    $videoState = !$lesson->video_media_exists ? 'missing' : (!$lesson->is_published ? 'draft' : (!$course->category->isAvailableForLearning() ? 'inactive' : (!$course->is_published ? 'pending' : 'published')));
                    $videoStateLabels = ['missing' => 'بدون ویدئو', 'draft' => 'پیش‌نویس', 'inactive' => 'دسته غیرفعال', 'pending' => 'دوره منتشر نشده', 'published' => 'منتشرشده'];
                ?>
                <div class="learning-admin-item learning-video-list-item" data-learning-order-row="<?php echo e($lesson->id); ?>">
                    <div class="learning-video-list-head">
                        <?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if BLOCK]><![endif]--><?php endif; ?><?php if($course->lessons->count() > 1): ?>
                            <div class="learning-order-controls">
                                <span class="learning-order-handle" data-learning-order-handle title="جابجایی ویدئو" aria-hidden="true">
                                    <svg viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><circle cx="9" cy="5" r="1.7"/><circle cx="15" cy="5" r="1.7"/><circle cx="9" cy="12" r="1.7"/><circle cx="15" cy="12" r="1.7"/><circle cx="9" cy="19" r="1.7"/><circle cx="15" cy="19" r="1.7"/></svg>
                                </span>
                                <span class="learning-order-position" data-learning-order-position><?php echo e($loop->iteration); ?></span>
                                <button type="button" class="learning-order-button" data-learning-order-up title="انتقال به بالا" aria-label="انتقال <?php echo e($lesson->title); ?> به بالا" disabled><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m6 15 6-6 6 6"/></svg></button>
                                <button type="button" class="learning-order-button" data-learning-order-down title="انتقال به پایین" aria-label="انتقال <?php echo e($lesson->title); ?> به پایین" disabled><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m6 9 6 6 6-6"/></svg></button>
                            </div>
                        <?php endif; ?><?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if ENDBLOCK]><![endif]--><?php endif; ?>
                        <span class="learning-video-list-glyph" aria-hidden="true"><?php echo $__env->make('learning.admin.partials.action-icon', ['icon' => 'play'], array_diff_key(get_defined_vars(), ['__data' => 1, '__path' => 1]))->render(); ?></span>
                        <div class="learning-video-list-copy"><strong dir="auto"><?php echo e($lesson->title); ?></strong><small dir="auto"><?php echo e($course->title); ?></small></div>
                        <span class="learning-video-status learning-video-status--<?php echo e($videoState); ?>"><?php echo e($videoStateLabels[$videoState]); ?></span>
                    </div>
                    <div class="learning-admin-actions learning-admin-actionbar">
                        <a class="learning-admin-action learning-admin-action--neutral" href="<?php echo e(route('learning.admin.lessons.edit', $lesson)); ?>"><?php echo $__env->make('learning.admin.partials.action-icon', ['icon' => 'edit'], array_diff_key(get_defined_vars(), ['__data' => 1, '__path' => 1]))->render(); ?><span>ویرایش</span></a>
                        <a class="learning-admin-action learning-admin-action--neutral" href="<?php echo e(route('learning.admin.lessons.preview', $lesson)); ?>" target="_blank" rel="noopener" title="پیش‌نمایش مدیر" aria-label="پیش‌نمایش مدیر (پنجره جدید)"><?php echo $__env->make('learning.admin.partials.action-icon', ['icon' => 'play'], array_diff_key(get_defined_vars(), ['__data' => 1, '__path' => 1]))->render(); ?><span>پیش‌نمایش</span></a>
                        <?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if BLOCK]><![endif]--><?php endif; ?><?php if($videoState === 'published'): ?>
                            <a class="learning-admin-action learning-admin-action--neutral" href="<?php echo e(route('learning.lesson', $lesson->slug)); ?>" title="نمایش مانند کاربران"><?php echo $__env->make('learning.admin.partials.action-icon', ['icon' => 'eye'], array_diff_key(get_defined_vars(), ['__data' => 1, '__path' => 1]))->render(); ?><span>نمایش کاربر</span></a>
                        <?php endif; ?><?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if ENDBLOCK]><![endif]--><?php endif; ?>
                        <form method="POST" action="<?php echo e(route('learning.admin.lessons.destroy', $lesson)); ?>" class="learning-admin-delete" data-learning-confirm data-confirm-title="حذف آموزش؟" data-confirm-text="ویدئو و پیوست‌های این آموزش حذف می‌شوند.">
                            <?php echo csrf_field(); ?> <?php echo method_field('DELETE'); ?><button class="learning-admin-action learning-admin-action--danger" type="submit"><?php echo $__env->make('learning.admin.partials.action-icon', ['icon' => 'trash'], array_diff_key(get_defined_vars(), ['__data' => 1, '__path' => 1]))->render(); ?><span>حذف</span></button>
                        </form>
                    </div>
                </div>
            <?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><?php \Livewire\Features\SupportCompiledWireKeys\SupportCompiledWireKeys::endLoop(); ?><?php endif; ?><?php endforeach; $__env->popLoop(); $loop = $__env->getLastLoop(); if ($__empty_1): ?><?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><?php \Livewire\Features\SupportCompiledWireKeys\SupportCompiledWireKeys::closeLoop(); ?><?php endif; ?>
                <p class="learning-muted">هنوز آموزشی برای این دوره ایجاد نشده است.</p>
            <?php endif; ?><?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if ENDBLOCK]><![endif]--><?php endif; ?>
        </div>
    </section>
</div>
<?php $__env->stopSection(); ?>

<?php $__env->startPush('styles'); ?>
<link rel="stylesheet" href="<?php echo e(asset('css/learning-lesson-order.css')); ?>?v=<?php echo e(filemtime(public_path('css/learning-lesson-order.css'))); ?>">
<link rel="stylesheet" href="<?php echo e(asset('css/learning.css')); ?>?v=<?php echo e(filemtime(public_path('css/learning.css'))); ?>">
<link rel="stylesheet" href="<?php echo e(asset('css/learning-admin-actions.css')); ?>?v=<?php echo e(filemtime(public_path('css/learning-admin-actions.css'))); ?>">
<?php $__env->stopPush(); ?>

<?php $__env->startPush('scripts'); ?>
<script defer src="<?php echo e(asset('js/learning-lesson-order.js')); ?>?v=<?php echo e(filemtime(public_path('js/learning-lesson-order.js'))); ?>"></script>
<script defer src="<?php echo e(asset('js/learning.js')); ?>?v=<?php echo e(filemtime(public_path('js/learning.js'))); ?>"></script>
<?php $__env->stopPush(); ?>

<?php echo $__env->make('layouts.app', array_diff_key(get_defined_vars(), ['__data' => 1, '__path' => 1]))->render(); ?><?php /**PATH F:\aria\inv\resources\views/learning/admin/course-form.blade.php ENDPATH**/ ?>