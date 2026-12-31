<?php $__env->startSection('title', 'مدیریت آموزش'); ?>
<?php $__env->startSection('content_class', 'app-content-wide'); ?>

<?php $__env->startSection('content'); ?>
<div class="learning-page learning-admin-page">
    <header class="learning-heading learning-admin-heading">
        <div class="learning-heading__copy">
            <span class="learning-eyebrow">مدیریت محتوا</span>
            <h1>مدیریت آموزش</h1>
            <p>دسته‌ها، دوره‌ها و ویدئوهای آموزشی را مدیریت کنید.</p>
        </div>
        <a class="learning-button learning-button--quiet" href="<?php echo e(route('learning.index')); ?>">مشاهده آموزش‌ها</a>
    </header>


    <div class="learning-admin-grid learning-admin-grid--three">
        <section class="learning-admin-panel" data-learning-admin-step="categories">
            <div class="learning-section-heading">
                <div><span class="learning-eyebrow">مرحله ۱</span><h2>دسته‌ آموزشی جدید</h2></div>
                <span class="learning-admin-count"><?php echo e($customCategories->count()); ?></span>
            </div>
            <form class="learning-admin-form learning-admin-form--stacked" method="POST" action="<?php echo e(route('learning.admin.categories.store')); ?>">
                <?php echo csrf_field(); ?>
                <label>نام دسته<input name="name" required maxlength="120" placeholder="مثلاً آموزش‌های عمومی"></label>
                <label>توضیحات<textarea name="description" rows="2" maxlength="2000" placeholder="توضیح کوتاه (اختیاری)"></textarea></label>
                <input type="hidden" name="sort_order" value="0">
                <button class="learning-button learning-button--primary" type="submit"><?php echo $__env->make('learning.admin.partials.action-icon', ['icon' => 'plus'], array_diff_key(get_defined_vars(), ['__data' => 1, '__path' => 1]))->render(); ?><span>افزودن دسته</span></button>
            </form>

            <div class="learning-admin-list">
                <?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if BLOCK]><![endif]--><?php \Livewire\Features\SupportCompiledWireKeys\SupportCompiledWireKeys::openLoop(); ?><?php endif; ?><?php $__empty_1 = true; $__currentLoopData = $customCategories; $__env->addLoop($__currentLoopData); foreach($__currentLoopData as $category): $__env->incrementLoopIndices(); $loop = $__env->getLastLoop(); $__empty_1 = false; ?><?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><?php \Livewire\Features\SupportCompiledWireKeys\SupportCompiledWireKeys::startLoopIteration(); ?><?php endif; ?>
                    <details class="learning-admin-item">
                        <summary>
                            <span><strong><?php echo e($category->name); ?></strong><small><?php echo e(number_format($category->courses_count)); ?> دوره</small></span>
                            <b><?php echo e($category->is_active ? 'فعال' : 'غیرفعال'); ?></b>
                        </summary>
                        <form method="POST" action="<?php echo e(route('learning.admin.categories.update', $category)); ?>" class="learning-admin-form learning-admin-form--compact learning-admin-form--stacked">
                            <?php echo csrf_field(); ?> <?php echo method_field('PUT'); ?>
                            <label>نام دسته<input name="name" value="<?php echo e($category->name); ?>" required maxlength="120"></label>
                            <label>توضیحات<textarea name="description" rows="2" maxlength="2000"><?php echo e($category->description); ?></textarea></label>
                            <input type="hidden" name="sort_order" value="<?php echo e($category->sort_order); ?>">
                            <label class="learning-check-row"><input type="checkbox" name="is_active" value="1" <?php if($category->is_active): echo 'checked'; endif; ?>> فعال</label>
                            <button class="learning-button learning-button--primary" type="submit"><?php echo $__env->make('learning.admin.partials.action-icon', ['icon' => 'check'], array_diff_key(get_defined_vars(), ['__data' => 1, '__path' => 1]))->render(); ?><span>ذخیره</span></button>
                        </form>
                        <?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if BLOCK]><![endif]--><?php endif; ?><?php if($category->courses_count === 0): ?>
                            <form method="POST" action="<?php echo e(route('learning.admin.categories.destroy', $category)); ?>" class="learning-admin-delete" data-learning-confirm data-confirm-title="حذف دسته؟" data-confirm-text="این دسته فقط از آموزش حذف می‌شود و منوی سامانه تغییری نمی‌کند.">
                                <?php echo csrf_field(); ?> <?php echo method_field('DELETE'); ?>
                                <button class="learning-admin-action learning-admin-action--danger" type="submit"><?php echo $__env->make('learning.admin.partials.action-icon', ['icon' => 'trash'], array_diff_key(get_defined_vars(), ['__data' => 1, '__path' => 1]))->render(); ?><span>حذف دسته</span></button>
                            </form>
                        <?php else: ?>
                            <p class="learning-muted">برای حذف، ابتدا دوره‌های این دسته را منتقل کنید.</p>
                        <?php endif; ?><?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if ENDBLOCK]><![endif]--><?php endif; ?>
                    </details>
                <?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><?php \Livewire\Features\SupportCompiledWireKeys\SupportCompiledWireKeys::endLoop(); ?><?php endif; ?><?php endforeach; $__env->popLoop(); $loop = $__env->getLastLoop(); if ($__empty_1): ?><?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><?php \Livewire\Features\SupportCompiledWireKeys\SupportCompiledWireKeys::closeLoop(); ?><?php endif; ?>
                    <p class="learning-muted">هنوز دسته اختصاصی ندارید.</p>
                <?php endif; ?><?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if ENDBLOCK]><![endif]--><?php endif; ?>
            </div>
        </section>

        <section class="learning-admin-panel" data-learning-admin-step="courses">
            <div class="learning-section-heading">
                <div><span class="learning-eyebrow">مرحله ۲</span><h2>دوره‌ها</h2></div>
                <div class="learning-step-next">
                    <span class="learning-admin-count"><?php echo e($courses->total()); ?></span>
                    <svg class="learning-step-arrow" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M19 12H5m6-6-6 6 6 6"/></svg>
                </div>
            </div>
            <form class="learning-admin-form learning-admin-form--stacked" method="POST" action="<?php echo e(route('learning.admin.courses.store')); ?>">
                <?php echo csrf_field(); ?>
                <label>دسته یا بخش سامانه
                    <select name="learning_category_id" required>
                        <option value="">انتخاب دسته</option>
                        <?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if BLOCK]><![endif]--><?php endif; ?><?php if($sidebarCategories->isNotEmpty()): ?>
                            <optgroup label="بخش‌های اصلی سامانه">
                                <?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if BLOCK]><![endif]--><?php \Livewire\Features\SupportCompiledWireKeys\SupportCompiledWireKeys::openLoop(); ?><?php endif; ?><?php $__currentLoopData = $sidebarCategories; $__env->addLoop($__currentLoopData); foreach($__currentLoopData as $category): $__env->incrementLoopIndices(); $loop = $__env->getLastLoop(); ?><?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><?php \Livewire\Features\SupportCompiledWireKeys\SupportCompiledWireKeys::startLoopIteration(); ?><?php endif; ?>
                                    <option value="<?php echo e($category->id); ?>"><?php echo e($category->name); ?></option>
                                <?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><?php \Livewire\Features\SupportCompiledWireKeys\SupportCompiledWireKeys::endLoop(); ?><?php endif; ?><?php endforeach; $__env->popLoop(); $loop = $__env->getLastLoop(); ?><?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if ENDBLOCK]><![endif]--><?php \Livewire\Features\SupportCompiledWireKeys\SupportCompiledWireKeys::closeLoop(); ?><?php endif; ?>
                            </optgroup>
                        <?php endif; ?><?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if ENDBLOCK]><![endif]--><?php endif; ?>
                        <?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if BLOCK]><![endif]--><?php endif; ?><?php if($customCategories->where('is_active', true)->isNotEmpty()): ?>
                            <optgroup label="دسته‌های اختصاصی آموزش">
                                <?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if BLOCK]><![endif]--><?php \Livewire\Features\SupportCompiledWireKeys\SupportCompiledWireKeys::openLoop(); ?><?php endif; ?><?php $__currentLoopData = $customCategories->where('is_active', true); $__env->addLoop($__currentLoopData); foreach($__currentLoopData as $category): $__env->incrementLoopIndices(); $loop = $__env->getLastLoop(); ?><?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><?php \Livewire\Features\SupportCompiledWireKeys\SupportCompiledWireKeys::startLoopIteration(); ?><?php endif; ?>
                                    <option value="<?php echo e($category->id); ?>"><?php echo e($category->name); ?></option>
                                <?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><?php \Livewire\Features\SupportCompiledWireKeys\SupportCompiledWireKeys::endLoop(); ?><?php endif; ?><?php endforeach; $__env->popLoop(); $loop = $__env->getLastLoop(); ?><?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if ENDBLOCK]><![endif]--><?php \Livewire\Features\SupportCompiledWireKeys\SupportCompiledWireKeys::closeLoop(); ?><?php endif; ?>
                            </optgroup>
                        <?php endif; ?><?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if ENDBLOCK]><![endif]--><?php endif; ?>
                    </select>
                </label>
                <label>عنوان دوره<input name="title" required maxlength="160" placeholder="مثلاً مدیریت مرخصی‌ها"></label>
                <label>توضیحات<textarea name="description" rows="2" maxlength="5000" placeholder="توضیح کوتاه (اختیاری)"></textarea></label>
                <input type="hidden" name="sort_order" value="0">
                <button class="learning-button learning-button--primary" type="submit"><?php echo $__env->make('learning.admin.partials.action-icon', ['icon' => 'plus'], array_diff_key(get_defined_vars(), ['__data' => 1, '__path' => 1]))->render(); ?><span>افزودن دوره</span></button>
            </form>

            <div class="learning-admin-list">
                <?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if BLOCK]><![endif]--><?php \Livewire\Features\SupportCompiledWireKeys\SupportCompiledWireKeys::openLoop(); ?><?php endif; ?><?php $__empty_1 = true; $__currentLoopData = $courses; $__env->addLoop($__currentLoopData); foreach($__currentLoopData as $course): $__env->incrementLoopIndices(); $loop = $__env->getLastLoop(); $__empty_1 = false; ?><?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><?php \Livewire\Features\SupportCompiledWireKeys\SupportCompiledWireKeys::startLoopIteration(); ?><?php endif; ?>
                    <div class="learning-admin-item learning-admin-item--course">
                        <div class="learning-course-card-copy">
                            <strong dir="auto"><?php echo e($course->title); ?></strong>
                            <small><?php echo e($course->category->name); ?> · <?php echo e(number_format($course->lessons_count)); ?> ویدئو</small>
                            <span class="learning-video-status learning-video-status--<?php echo e(!$course->category->isAvailableForLearning() ? 'inactive' : ($course->is_published && $course->published_ready_lessons_count > 0 ? 'published' : 'draft')); ?>"><?php echo e(!$course->category->isAvailableForLearning() ? 'دسته غیرفعال' : ($course->is_published && $course->published_ready_lessons_count > 0 ? 'قابل مشاهده برای کاربران' : 'منتشر نشده')); ?></span>
                        </div>
                        <div class="learning-admin-actions learning-admin-actionbar">
                            <?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if BLOCK]><![endif]--><?php endif; ?><?php if($course->category->isAvailableForLearning()): ?>
                                <a class="learning-admin-action learning-admin-action--accent" href="<?php echo e(route('learning.admin.index', ['course' => $course->id])); ?>#learning-new-video"><?php echo $__env->make('learning.admin.partials.action-icon', ['icon' => 'plus'], array_diff_key(get_defined_vars(), ['__data' => 1, '__path' => 1]))->render(); ?><span>افزودن ویدئو</span></a>
                            <?php endif; ?><?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if ENDBLOCK]><![endif]--><?php endif; ?>
                            <a class="learning-admin-action learning-admin-action--neutral" href="<?php echo e(route('learning.admin.courses.edit', $course)); ?>#learning-course-videos"><?php echo $__env->make('learning.admin.partials.action-icon', ['icon' => 'list-video'], array_diff_key(get_defined_vars(), ['__data' => 1, '__path' => 1]))->render(); ?><span>ویدئوها</span></a>
                            <?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if BLOCK]><![endif]--><?php endif; ?><?php if(!$course->is_published && $course->published_ready_lessons_count > 0 && $course->category->isAvailableForLearning()): ?>
                                <form method="POST" action="<?php echo e(route('learning.admin.courses.publish', $course)); ?>" data-learning-confirm data-confirm-title="انتشار دوره؟" data-confirm-text="تمام ویدئوهای آماده‌ای که قبلاً برای کاربران منتشر کرده‌اید قابل مشاهده خواهند شد. پیش‌نویس‌ها مخفی می‌مانند.">
                                    <?php echo csrf_field(); ?> <button class="learning-admin-action learning-admin-action--accent" type="submit"><?php echo $__env->make('learning.admin.partials.action-icon', ['icon' => 'check'], array_diff_key(get_defined_vars(), ['__data' => 1, '__path' => 1]))->render(); ?><span>انتشار دوره</span></button>
                                </form>
                            <?php endif; ?><?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if ENDBLOCK]><![endif]--><?php endif; ?>
                            <a class="learning-admin-action learning-admin-action--neutral" href="<?php echo e(route('learning.admin.courses.edit', $course)); ?>"><?php echo $__env->make('learning.admin.partials.action-icon', ['icon' => 'edit'], array_diff_key(get_defined_vars(), ['__data' => 1, '__path' => 1]))->render(); ?><span>ویرایش</span></a>
                            <form method="POST" action="<?php echo e(route('learning.admin.courses.destroy', $course)); ?>" class="learning-admin-delete" data-learning-confirm data-confirm-title="حذف دوره؟" data-confirm-text="محتوا و فایل‌های این دوره نیز حذف می‌شوند.">
                                <?php echo csrf_field(); ?> <?php echo method_field('DELETE'); ?><button class="learning-admin-action learning-admin-action--danger" type="submit"><?php echo $__env->make('learning.admin.partials.action-icon', ['icon' => 'trash'], array_diff_key(get_defined_vars(), ['__data' => 1, '__path' => 1]))->render(); ?><span>حذف</span></button>
                            </form>
                        </div>

                    </div>
                <?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><?php \Livewire\Features\SupportCompiledWireKeys\SupportCompiledWireKeys::endLoop(); ?><?php endif; ?><?php endforeach; $__env->popLoop(); $loop = $__env->getLastLoop(); if ($__empty_1): ?><?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><?php \Livewire\Features\SupportCompiledWireKeys\SupportCompiledWireKeys::closeLoop(); ?><?php endif; ?>
                    <p class="learning-muted">هنوز دوره‌ای ایجاد نشده است.</p>
                <?php endif; ?><?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if ENDBLOCK]><![endif]--><?php endif; ?>
            </div>
        </section>

        <section class="learning-admin-panel" data-learning-admin-step="lessons">
            <div id="learning-new-video" class="learning-new-video-guide">
            <div class="learning-section-heading">
                <div><span class="learning-eyebrow">مرحله ۳</span><h2>ویدئوی آموزشی جدید</h2></div>
            </div>
            <form class="learning-admin-form learning-admin-form--stacked" method="POST"
                  action="<?php echo e(route('learning.admin.lessons.store')); ?>"
                  data-learning-create-lesson>
                <?php echo csrf_field(); ?>
                <label>دوره
                    <select name="learning_course_id" required>
                        <option value="">انتخاب دوره</option>
                        <?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if BLOCK]><![endif]--><?php \Livewire\Features\SupportCompiledWireKeys\SupportCompiledWireKeys::openLoop(); ?><?php endif; ?><?php $__currentLoopData = $allCourses; $__env->addLoop($__currentLoopData); foreach($__currentLoopData as $course): $__env->incrementLoopIndices(); $loop = $__env->getLastLoop(); ?><?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><?php \Livewire\Features\SupportCompiledWireKeys\SupportCompiledWireKeys::startLoopIteration(); ?><?php endif; ?>
                            <option value="<?php echo e($course->id); ?>" <?php if((string) old('learning_course_id', request()->query('course')) === (string) $course->id): echo 'selected'; endif; ?>><?php echo e($course->category->name); ?> / <?php echo e($course->title); ?></option>
                        <?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><?php \Livewire\Features\SupportCompiledWireKeys\SupportCompiledWireKeys::endLoop(); ?><?php endif; ?><?php endforeach; $__env->popLoop(); $loop = $__env->getLastLoop(); ?><?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if ENDBLOCK]><![endif]--><?php \Livewire\Features\SupportCompiledWireKeys\SupportCompiledWireKeys::closeLoop(); ?><?php endif; ?>
                    </select>
                </label>
                <label>عنوان ویدئو<input name="title" required maxlength="180" placeholder="مثلاً ثبت ورود کالا"></label>
                <label>توضیح کوتاه<textarea name="summary" rows="2" maxlength="500" placeholder="خلاصه آموزش (اختیاری)"></textarea></label>
                <label>توضیحات<textarea name="description" rows="3" maxlength="20000" placeholder="توضیحات آموزش (اختیاری)"></textarea></label>
                <input type="hidden" name="sort_order" value="9999">
                <label class="learning-check-row"><input type="checkbox" name="is_published" value="1"> انتشار برای کاربران پس از بارگذاری (شامل انتشار دوره)</label>

                <div class="learning-upload-box learning-upload-box--compact" data-learning-video-upload data-learning-upload-create>
                    <div class="learning-video-picker">
                        <input type="file" accept="video/mp4,video/webm,video/quicktime,.mp4,.webm,.mov,.m4v" data-learning-video-file hidden>
                        <button type="button" class="learning-button learning-button--quiet" data-learning-select-file>انتخاب فایل ویدئو</button>
                        <small>MP4، WebM، MOV یا M4V · حداکثر <?php echo e(number_format(config('learning.max_video_size_mb') / 1024, 0)); ?> گیگابایت</small>
                    </div>
                    <div class="learning-upload-selected" data-learning-upload-selected hidden></div>
                    <div class="learning-upload-progress" data-learning-upload-progress hidden><span data-learning-upload-progress-bar></span></div>
                    <div class="learning-upload-footer">
                        <span data-learning-upload-status role="status" aria-live="polite">ویدئو را انتخاب کنید.</span>
                        <button class="learning-button learning-button--primary" type="submit" data-learning-upload-start disabled>ایجاد و بارگذاری</button>
                    </div>
                </div>
            </form>
            </div>

            <div id="learning-video-list" class="learning-admin-video-list">
                <div class="learning-section-heading">
                    <h2>فهرست ویدئوها</h2><span class="learning-admin-count"><?php echo e($videos->total()); ?></span>
                </div>
                <form method="GET" action="<?php echo e(route('learning.admin.index', [], false)); ?>#learning-video-list" data-learning-video-filter class="learning-admin-form learning-admin-form--stacked learning-video-filter learning-video-filter--compact">
                    <label>فیلتر دوره
                        <select name="course">
                            <option value="">همه دوره‌ها</option>
                            <?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if BLOCK]><![endif]--><?php \Livewire\Features\SupportCompiledWireKeys\SupportCompiledWireKeys::openLoop(); ?><?php endif; ?><?php $__currentLoopData = $filterCourses; $__env->addLoop($__currentLoopData); foreach($__currentLoopData as $filterCourse): $__env->incrementLoopIndices(); $loop = $__env->getLastLoop(); ?><?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><?php \Livewire\Features\SupportCompiledWireKeys\SupportCompiledWireKeys::startLoopIteration(); ?><?php endif; ?>
                                <option value="<?php echo e($filterCourse->id); ?>" <?php if($selectedCourseId === (int) $filterCourse->id): echo 'selected'; endif; ?>><?php echo e($filterCourse->title); ?></option>
                            <?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><?php \Livewire\Features\SupportCompiledWireKeys\SupportCompiledWireKeys::endLoop(); ?><?php endif; ?><?php endforeach; $__env->popLoop(); $loop = $__env->getLastLoop(); ?><?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if ENDBLOCK]><![endif]--><?php \Livewire\Features\SupportCompiledWireKeys\SupportCompiledWireKeys::closeLoop(); ?><?php endif; ?>
                            <?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if BLOCK]><![endif]--><?php endif; ?><?php if($selectedCourseId && !$filterCourses->contains('id', $selectedCourseId)): ?>
                                <option value="<?php echo e($selectedCourseId); ?>" selected>دوره یافت نشد</option>
                            <?php endif; ?><?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if ENDBLOCK]><![endif]--><?php endif; ?>
                        </select>
                    </label>
                    <div class="learning-filter-actions"><button class="learning-admin-action learning-admin-action--neutral" type="submit"><?php echo $__env->make('learning.admin.partials.action-icon', ['icon' => 'filter'], array_diff_key(get_defined_vars(), ['__data' => 1, '__path' => 1]))->render(); ?><span>اعمال فیلتر</span></button>
                    <?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if BLOCK]><![endif]--><?php endif; ?><?php if($selectedCourseId): ?><a href="<?php echo e(route('learning.admin.index')); ?>#learning-video-list" class="learning-admin-action learning-admin-action--neutral"><?php echo $__env->make('learning.admin.partials.action-icon', ['icon' => 'reset'], array_diff_key(get_defined_vars(), ['__data' => 1, '__path' => 1]))->render(); ?><span>حذف فیلتر</span></a><?php endif; ?><?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if ENDBLOCK]><![endif]--><?php endif; ?></div>
                </form>
                <div class="learning-admin-list">
                    <?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if BLOCK]><![endif]--><?php \Livewire\Features\SupportCompiledWireKeys\SupportCompiledWireKeys::openLoop(); ?><?php endif; ?><?php $__empty_1 = true; $__currentLoopData = $videos; $__env->addLoop($__currentLoopData); foreach($__currentLoopData as $videoLesson): $__env->incrementLoopIndices(); $loop = $__env->getLastLoop(); $__empty_1 = false; ?><?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><?php \Livewire\Features\SupportCompiledWireKeys\SupportCompiledWireKeys::startLoopIteration(); ?><?php endif; ?>
                        <div class="learning-admin-item learning-video-list-item" data-learning-video-row="<?php echo e($videoLesson->id); ?>">
                            <?php
                                $videoState = !$videoLesson->video_media_exists ? 'missing' : (!$videoLesson->is_published ? 'draft' : (!$videoLesson->course->category->isAvailableForLearning() ? 'inactive' : (!$videoLesson->course->is_published ? 'pending' : 'published')));
                                $videoStateLabels = ['missing' => 'بدون ویدئو', 'draft' => 'پیش‌نویس', 'inactive' => 'دسته غیرفعال', 'pending' => 'دوره منتشر نشده', 'published' => 'منتشرشده'];
                            ?>
                            <div class="learning-video-list-head">
                                <span class="learning-video-list-glyph" aria-hidden="true"><?php echo $__env->make('learning.admin.partials.action-icon', ['icon' => 'play'], array_diff_key(get_defined_vars(), ['__data' => 1, '__path' => 1]))->render(); ?></span>
                                <div class="learning-video-list-copy">
                                    <strong dir="auto"><?php echo e($videoLesson->title); ?></strong>
                                    <small dir="auto"><?php echo e($videoLesson->course->title); ?></small>
                                </div>
                                <span class="learning-video-status learning-video-status--<?php echo e($videoState); ?>"><?php echo e($videoStateLabels[$videoState]); ?></span>
                            </div>
                            <div class="learning-admin-actions learning-admin-actionbar">
                                <a class="learning-admin-action learning-admin-action--neutral" href="<?php echo e(route('learning.admin.lessons.edit', $videoLesson)); ?>"><?php echo $__env->make('learning.admin.partials.action-icon', ['icon' => 'edit'], array_diff_key(get_defined_vars(), ['__data' => 1, '__path' => 1]))->render(); ?><span>ویرایش</span></a>
                                <a class="learning-admin-action learning-admin-action--neutral" href="<?php echo e(route('learning.admin.lessons.preview', $videoLesson)); ?>"  title="پیش‌نمایش مدیر" aria-label="پیش‌نمایش مدیر (پنجره جدید)"><?php echo $__env->make('learning.admin.partials.action-icon', ['icon' => 'play'], array_diff_key(get_defined_vars(), ['__data' => 1, '__path' => 1]))->render(); ?><span>پیش‌نمایش</span></a>
                                <?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if BLOCK]><![endif]--><?php endif; ?><?php if($videoLesson->video_media_exists && $videoLesson->is_published && $videoLesson->course->is_published && $videoLesson->course->category->isAvailableForLearning()): ?>
                                    <a class="learning-admin-action learning-admin-action--neutral" href="<?php echo e(route('learning.lesson', $videoLesson->slug)); ?>" title="نمایش مانند کاربران"><?php echo $__env->make('learning.admin.partials.action-icon', ['icon' => 'eye'], array_diff_key(get_defined_vars(), ['__data' => 1, '__path' => 1]))->render(); ?><span>نمایش کاربر</span></a>
                                <?php endif; ?><?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if ENDBLOCK]><![endif]--><?php endif; ?>
                                <form method="POST" action="<?php echo e(route('learning.admin.lessons.destroy', $videoLesson)); ?>" class="learning-admin-delete" data-learning-confirm data-confirm-title="حذف آموزش؟" data-confirm-text="ویدئو، پیوست‌ها، یادداشت‌ها، امتیازها و پیشرفت این آموزش حذف می‌شوند.">
                                    <?php echo csrf_field(); ?> <?php echo method_field('DELETE'); ?>
                                    <button class="learning-admin-action learning-admin-action--danger" type="submit"><?php echo $__env->make('learning.admin.partials.action-icon', ['icon' => 'trash'], array_diff_key(get_defined_vars(), ['__data' => 1, '__path' => 1]))->render(); ?><span>حذف</span></button>
                                </form>
                            </div>
                        </div>
                    <?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><?php \Livewire\Features\SupportCompiledWireKeys\SupportCompiledWireKeys::endLoop(); ?><?php endif; ?><?php endforeach; $__env->popLoop(); $loop = $__env->getLastLoop(); if ($__empty_1): ?><?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><?php \Livewire\Features\SupportCompiledWireKeys\SupportCompiledWireKeys::closeLoop(); ?><?php endif; ?>
                        <p class="learning-muted">ویدئویی ثبت نشده است.</p>
                    <?php endif; ?><?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if ENDBLOCK]><![endif]--><?php endif; ?>
                </div>
                <?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if BLOCK]><![endif]--><?php endif; ?><?php if($videos->hasPages()): ?><div class="learning-pagination"><?php echo e($videos->links()); ?></div><?php endif; ?><?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if ENDBLOCK]><![endif]--><?php endif; ?>
            </div>
        </section>
    </div>

    <?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if BLOCK]><![endif]--><?php endif; ?><?php if($courses->hasPages()): ?>
        <div class="learning-pagination"><?php echo e($courses->links()); ?></div>
    <?php endif; ?><?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if ENDBLOCK]><![endif]--><?php endif; ?>
</div>
<?php $__env->stopSection(); ?>

<?php $__env->startPush('styles'); ?>
<link rel="stylesheet" href="<?php echo e(asset('css/learning.css')); ?>?v=<?php echo e(filemtime(public_path('css/learning.css'))); ?>">
<link rel="stylesheet" href="<?php echo e(asset('css/learning-admin-actions.css')); ?>?v=<?php echo e(filemtime(public_path('css/learning-admin-actions.css'))); ?>">
<?php $__env->stopPush(); ?>

<?php $__env->startPush('scripts'); ?>
<script defer src="<?php echo e(asset('js/learning.js')); ?>?v=<?php echo e(filemtime(public_path('js/learning.js'))); ?>"></script>
<script defer src="<?php echo e(asset('js/learning-admin.js')); ?>?v=<?php echo e(filemtime(public_path('js/learning-admin.js'))); ?>"></script>
<script defer src="<?php echo e(asset('js/learning-admin-guide.js')); ?>?v=<?php echo e(filemtime(public_path('js/learning-admin-guide.js'))); ?>"></script>
<?php $__env->stopPush(); ?>

<?php echo $__env->make('layouts.app', array_diff_key(get_defined_vars(), ['__data' => 1, '__path' => 1]))->render(); ?><?php /**PATH F:\aria\inv\resources\views/learning/admin/index.blade.php ENDPATH**/ ?>