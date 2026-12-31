<?php $__env->startSection('title', 'مدیریت ویدئوی آموزشی'); ?>
<?php $__env->startSection('content_class', 'app-content-wide'); ?>

<?php $__env->startSection('content'); ?>
<div class="learning-page learning-admin-page" data-learning-admin-lesson>
    <nav class="learning-breadcrumb"><a href="<?php echo e(route('learning.admin.index', ['course' => $lesson->learning_course_id]).'#learning-video-list'); ?>">مدیریت آموزش</a><span>/</span><span><?php echo e($lesson->title); ?></span></nav>
    <header class="learning-heading"><div class="learning-heading__copy"><span class="learning-eyebrow">مدیریت محتوای آموزشی</span><h1><?php echo e($lesson->title); ?></h1><p><?php echo e($lesson->course->category->name); ?> / <?php echo e($lesson->course->title); ?></p></div><div class="learning-heading__actions"><a class="learning-button learning-button--quiet" href="<?php echo e(route('learning.admin.index', ['course' => $lesson->learning_course_id]).'#learning-video-list'); ?>"><?php echo $__env->make('learning.admin.partials.action-icon', ['icon' => 'arrow-right'], array_diff_key(get_defined_vars(), ['__data' => 1, '__path' => 1]))->render(); ?><span>بازگشت</span></a><a class="learning-button learning-button--primary" href="<?php echo e(route('learning.admin.lessons.preview', $lesson)); ?>" ><?php echo $__env->make('learning.admin.partials.action-icon', ['icon' => 'play'], array_diff_key(get_defined_vars(), ['__data' => 1, '__path' => 1]))->render(); ?><span>پیش‌نمایش آموزش</span></a><a class="learning-button learning-button--quiet" href="<?php echo e(route('learning.admin.lessons.preview', $lesson)); ?>#learning-feedback" target="_blank" rel="noopener"><?php echo $__env->make('learning.admin.partials.action-icon', ['icon' => 'message'], array_diff_key(get_defined_vars(), ['__data' => 1, '__path' => 1]))->render(); ?><span>بازخورد کاربران</span></a></div></header>
    <?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if BLOCK]><![endif]--><?php endif; ?><?php if(!$lesson->course->category->isAvailableForLearning()): ?>
        <div class="learning-admin-notice" role="status">
            <strong>دوره این آموزش به یک دسته قدیمی یا غیرفعال متصل است.</strong>
            <span>برای امکان انتشار، دوره را از صفحه ویرایش به یکی از بخش‌های اصلی سامانه یا یک دسته‌بندی اختصاصی فعال منتقل کنید. ویدئوها و فایل‌های فعلی حفظ می‌شوند.</span>
            <a href="<?php echo e(route('learning.admin.courses.edit', $lesson->course)); ?>">ویرایش دوره و انتخاب دسته آموزشی</a>
        </div>
    <?php endif; ?><?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if ENDBLOCK]><![endif]--><?php endif; ?>

    <?php
        $currentVideo = $lesson->media->first(function ($item) {
            return $item->kind === 'video' && $item->status === 'ready' && $item->is_primary;
        });
    ?>
    <section class="learning-admin-panel learning-form-panel" data-learning-lesson-editor>
        <div class="learning-section-heading">
            <div><span class="learning-eyebrow">محتوای آموزش</span><h2>عنوان، توضیحات و ویدئو</h2></div>
            <span class="learning-admin-status <?php echo e($currentVideo && $lesson->is_published && $lesson->course->is_published && $lesson->course->category->isAvailableForLearning() ? 'is-published' : ''); ?>"><?php echo e(!$currentVideo ? 'بدون ویدئو' : (!$lesson->is_published ? 'پیش‌نویس' : (!$lesson->course->category->isAvailableForLearning() ? 'دسته غیرفعال' : (!$lesson->course->is_published ? 'دوره منتشر نشده' : 'منتشرشده')))); ?></span>
        </div>
        <?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if BLOCK]><![endif]--><?php endif; ?><?php if($currentVideo): ?>
            <div class="learning-media-current">
                <span class="learning-media-current__icon">▶</span>
                <div><strong><?php echo e($currentVideo->original_name); ?></strong><small><?php echo e($currentVideo->size_bytes ? number_format($currentVideo->size_bytes / 1048576, 1).' MB' : 'ویدئوی ذخیره‌شده'); ?></small></div>
                <form method="POST" action="<?php echo e(route('learning.admin.media.destroy', $currentVideo)); ?>" class="learning-admin-delete" data-learning-confirm data-confirm-title="حذف ویدئو؟" data-confirm-text="با حذف ویدئو، این آموزش از حالت انتشار خارج می‌شود."><?php echo csrf_field(); ?> <?php echo method_field('DELETE'); ?><button class="learning-admin-action learning-admin-action--danger" type="submit"><?php echo $__env->make('learning.admin.partials.action-icon', ['icon' => 'trash'], array_diff_key(get_defined_vars(), ['__data' => 1, '__path' => 1]))->render(); ?><span>حذف</span></button></form>
            </div>
        <?php endif; ?><?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if ENDBLOCK]><![endif]--><?php endif; ?>
        <form class="learning-admin-form learning-admin-form--lesson" data-learning-lesson-form method="POST" action="<?php echo e(route('learning.admin.lessons.update', $lesson)); ?>">
            <?php echo csrf_field(); ?> <?php echo method_field('PUT'); ?>
            <label>دوره<select name="learning_course_id" required><?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if BLOCK]><![endif]--><?php \Livewire\Features\SupportCompiledWireKeys\SupportCompiledWireKeys::openLoop(); ?><?php endif; ?><?php $__currentLoopData = $courses; $__env->addLoop($__currentLoopData); foreach($__currentLoopData as $course): $__env->incrementLoopIndices(); $loop = $__env->getLastLoop(); ?><?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><?php \Livewire\Features\SupportCompiledWireKeys\SupportCompiledWireKeys::startLoopIteration(); ?><?php endif; ?><option value="<?php echo e($course->id); ?>" <?php if($lesson->learning_course_id === $course->id): echo 'selected'; endif; ?>><?php echo e($course->category->name); ?> / <?php echo e($course->title); ?></option><?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><?php \Livewire\Features\SupportCompiledWireKeys\SupportCompiledWireKeys::endLoop(); ?><?php endif; ?><?php endforeach; $__env->popLoop(); $loop = $__env->getLastLoop(); ?><?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if ENDBLOCK]><![endif]--><?php \Livewire\Features\SupportCompiledWireKeys\SupportCompiledWireKeys::closeLoop(); ?><?php endif; ?></select></label>
            <label>عنوان ویدئو<input name="title" value="<?php echo e($lesson->title); ?>" required maxlength="180"></label>
            <label class="learning-admin-field--full">توضیح کوتاه<textarea name="summary" rows="2" maxlength="500"><?php echo e($lesson->summary); ?></textarea></label>
            <label class="learning-admin-field--full">توضیحات<textarea name="description" rows="4" maxlength="20000"><?php echo e($lesson->description); ?></textarea></label>
            <input type="hidden" name="duration_seconds" value="<?php echo e($lesson->duration_seconds); ?>">
            <input type="hidden" name="sort_order" value="<?php echo e($lesson->sort_order); ?>">
            <label class="learning-check-row"><input type="checkbox" name="is_published" value="1" <?php if($lesson->is_published): echo 'checked'; endif; ?>> انتشار برای کاربران (شامل انتشار دوره)</label>

            <div class="learning-upload-box learning-upload-box--compact learning-admin-field--full"
                 data-learning-video-upload
                 data-lesson-id="<?php echo e($lesson->id); ?>"
                 data-has-ready-video="<?php echo e($currentVideo ? '1' : '0'); ?>"
                 data-upload-initiate-url="<?php echo e(route('learning.admin.lessons.video-multipart.initiate', $lesson)); ?>"
                 data-upload-status-template="<?php echo e(route('learning.admin.lessons.video-multipart.status', [$lesson, '__MEDIA_ID__'])); ?>"
                 data-upload-parts-template="<?php echo e(route('learning.admin.lessons.video-multipart.parts', [$lesson, '__MEDIA_ID__'])); ?>"
                 data-upload-part-template="<?php echo e(route('learning.admin.lessons.video-multipart.upload-part', [$lesson, '__MEDIA_ID__', '__PART_NUMBER__'], false)); ?>"
                 data-upload-complete-template="<?php echo e(route('learning.admin.lessons.video-multipart.complete', [$lesson, '__MEDIA_ID__'])); ?>"
                 data-upload-abort-template="<?php echo e(route('learning.admin.lessons.video-multipart.abort', [$lesson, '__MEDIA_ID__'])); ?>">
                <div class="learning-video-picker">
                        <input type="file" accept="video/mp4,video/webm,video/quicktime,.mp4,.webm,.mov,.m4v" data-learning-video-file hidden>
                        <button type="button" class="learning-button learning-button--quiet" data-learning-select-file>انتخاب فایل ویدئو</button>
                        <small>MP4، WebM، MOV یا M4V · حداکثر <?php echo e(number_format(config('learning.max_video_size_mb') / 1024, 0)); ?> گیگابایت</small>
                    </div>
                <div class="learning-upload-selected" data-learning-upload-selected hidden></div>
                <div class="learning-upload-progress" data-learning-upload-progress hidden><span data-learning-upload-progress-bar></span></div>
                <div class="learning-upload-footer">
                    <span data-learning-upload-status role="status" aria-live="polite"><?php echo e($currentVideo ? 'برای جایگزینی، ویدئوی جدید انتخاب کنید.' : 'ویدئو انتخاب نشده است.'); ?></span>
                    <button type="button" class="learning-button learning-button--primary" data-learning-upload-start disabled>بارگذاری ویدئو</button>
                </div>
            </div>
            <div class="learning-admin-actions learning-admin-field--full"><button class="learning-button learning-button--primary" type="submit"><?php echo $__env->make('learning.admin.partials.action-icon', ['icon' => 'check'], array_diff_key(get_defined_vars(), ['__data' => 1, '__path' => 1]))->render(); ?><span>ذخیره مشخصات</span></button></div>
        </form>
    </section>

    <section class="learning-admin-panel learning-form-panel">
        <div class="learning-section-heading"><div><span class="learning-eyebrow">فایل‌های همراه</span><h2>پیوست‌های آموزش</h2></div></div>
        <form class="learning-attachment-upload" method="POST" enctype="multipart/form-data" action="<?php echo e(route('learning.admin.lessons.attachments.store', $lesson)); ?>">
            <?php echo csrf_field(); ?>
            <label class="learning-file-picker"><input type="file" name="attachment" required accept=".pdf,.doc,.docx,.xls,.xlsx,.ppt,.pptx,.zip,.rar,.7z,.png,.jpg,.jpeg,.webp,.txt,.csv"><span><strong>انتخاب فایل پیوست</strong><small>مستندات، فایل‌های تمرینی و راهنماها · حداکثر ۵۰ مگابایت</small></span></label>
            <button class="learning-button learning-button--primary" type="submit"><?php echo $__env->make('learning.admin.partials.action-icon', ['icon' => 'plus'], array_diff_key(get_defined_vars(), ['__data' => 1, '__path' => 1]))->render(); ?><span>افزودن فایل</span></button>
        </form>
        <div class="learning-admin-list">
            <?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if BLOCK]><![endif]--><?php \Livewire\Features\SupportCompiledWireKeys\SupportCompiledWireKeys::openLoop(); ?><?php endif; ?><?php $__empty_1 = true; $__currentLoopData = $lesson->media->where('kind', 'attachment')->where('status', 'ready'); $__env->addLoop($__currentLoopData); foreach($__currentLoopData as $attachment): $__env->incrementLoopIndices(); $loop = $__env->getLastLoop(); $__empty_1 = false; ?><?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><?php \Livewire\Features\SupportCompiledWireKeys\SupportCompiledWireKeys::startLoopIteration(); ?><?php endif; ?>
                <div class="learning-admin-item learning-admin-item--course"><div><strong><?php echo e($attachment->original_name); ?></strong><small><?php echo e($attachment->size_bytes ? number_format($attachment->size_bytes / 1024, 0).' KB' : 'فایل پیوست'); ?></small></div><form method="POST" action="<?php echo e(route('learning.admin.media.destroy', $attachment)); ?>" class="learning-admin-delete" data-learning-confirm data-confirm-title="حذف فایل پیوست؟" data-confirm-text="این فایل از فضای ذخیره‌سازی حذف خواهد شد."><?php echo csrf_field(); ?> <?php echo method_field('DELETE'); ?><button class="learning-admin-action learning-admin-action--danger" type="submit"><?php echo $__env->make('learning.admin.partials.action-icon', ['icon' => 'trash'], array_diff_key(get_defined_vars(), ['__data' => 1, '__path' => 1]))->render(); ?><span>حذف فایل</span></button></form></div>
            <?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><?php \Livewire\Features\SupportCompiledWireKeys\SupportCompiledWireKeys::endLoop(); ?><?php endif; ?><?php endforeach; $__env->popLoop(); $loop = $__env->getLastLoop(); if ($__empty_1): ?><?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><?php \Livewire\Features\SupportCompiledWireKeys\SupportCompiledWireKeys::closeLoop(); ?><?php endif; ?>
                <p class="learning-muted">برای این آموزش فایلی بارگذاری نشده است.</p>
            <?php endif; ?><?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if ENDBLOCK]><![endif]--><?php endif; ?>
        </div>
    </section>
</div>
<?php $__env->stopSection(); ?>

<?php $__env->startPush('styles'); ?>
<link rel="stylesheet" href="<?php echo e(asset('css/learning.css')); ?>?v=<?php echo e(filemtime(public_path('css/learning.css'))); ?>">
<link rel="stylesheet" href="<?php echo e(asset('css/learning-admin-actions.css')); ?>?v=<?php echo e(filemtime(public_path('css/learning-admin-actions.css'))); ?>">
<?php $__env->stopPush(); ?>

<?php $__env->startPush('scripts'); ?>
<script defer src="<?php echo e(asset('js/learning.js')); ?>?v=<?php echo e(filemtime(public_path('js/learning.js'))); ?>"></script>
<script defer src="<?php echo e(asset('js/learning-admin.js')); ?>?v=<?php echo e(filemtime(public_path('js/learning-admin.js'))); ?>"></script>
<?php $__env->stopPush(); ?>

<?php echo $__env->make('layouts.app', array_diff_key(get_defined_vars(), ['__data' => 1, '__path' => 1]))->render(); ?><?php /**PATH F:\aria\inv\resources\views/learning/admin/lesson-form.blade.php ENDPATH**/ ?>