@extends('layouts.app')

@section('title', 'مدیریت آموزش')
@section('content_class', 'app-content-wide')

@section('content')
<div class="learning-page learning-admin-page">
    <header class="learning-heading learning-admin-heading">
        <div class="learning-heading__copy">
            <span class="learning-eyebrow">مدیریت محتوا</span>
            <h1>مدیریت آموزش</h1>
            <p>دسته‌ها، دوره‌ها و ویدئوهای آموزشی را مدیریت کنید.</p>
        </div>
        <a class="learning-button learning-button--quiet" href="{{ route('learning.index') }}">مشاهده آموزش‌ها</a>
    </header>


    <div class="learning-admin-grid learning-admin-grid--three">
        <section class="learning-admin-panel" data-learning-admin-step="categories">
            <div class="learning-section-heading">
                <div><span class="learning-eyebrow">مرحله ۱</span><h2>دسته‌ آموزشی جدید</h2></div>
                <span class="learning-admin-count">{{ $customCategories->count() }}</span>
            </div>
            <form class="learning-admin-form learning-admin-form--stacked" method="POST" action="{{ route('learning.admin.categories.store') }}">
                @csrf
                <label>نام دسته<input name="name" required maxlength="120" placeholder="مثلاً آموزش‌های عمومی"></label>
                <label>توضیحات<textarea name="description" rows="2" maxlength="2000" placeholder="توضیح کوتاه (اختیاری)"></textarea></label>
                <input type="hidden" name="sort_order" value="0">
                <button class="learning-button learning-button--primary" type="submit">@include('learning.admin.partials.action-icon', ['icon' => 'plus'])<span>افزودن دسته</span></button>
            </form>

            <div class="learning-admin-list">
                @forelse($customCategories as $category)
                    <details class="learning-admin-item">
                        <summary>
                            <span><strong>{{ $category->name }}</strong><small>{{ number_format($category->courses_count) }} دوره</small></span>
                            <b>{{ $category->is_active ? 'فعال' : 'غیرفعال' }}</b>
                        </summary>
                        <form method="POST" action="{{ route('learning.admin.categories.update', $category) }}" class="learning-admin-form learning-admin-form--compact learning-admin-form--stacked">
                            @csrf @method('PUT')
                            <label>نام دسته<input name="name" value="{{ $category->name }}" required maxlength="120"></label>
                            <label>توضیحات<textarea name="description" rows="2" maxlength="2000">{{ $category->description }}</textarea></label>
                            <input type="hidden" name="sort_order" value="{{ $category->sort_order }}">
                            <label class="learning-check-row"><input type="checkbox" name="is_active" value="1" @checked($category->is_active)> فعال</label>
                            <button class="learning-button learning-button--primary" type="submit">@include('learning.admin.partials.action-icon', ['icon' => 'check'])<span>ذخیره</span></button>
                        </form>
                        @if($category->courses_count === 0)
                            <form method="POST" action="{{ route('learning.admin.categories.destroy', $category) }}" class="learning-admin-delete" data-learning-confirm data-confirm-title="حذف دسته؟" data-confirm-text="این دسته فقط از آموزش حذف می‌شود و منوی سامانه تغییری نمی‌کند.">
                                @csrf @method('DELETE')
                                <button class="learning-admin-action learning-admin-action--danger" type="submit">@include('learning.admin.partials.action-icon', ['icon' => 'trash'])<span>حذف دسته</span></button>
                            </form>
                        @else
                            <p class="learning-muted">برای حذف، ابتدا دوره‌های این دسته را منتقل کنید.</p>
                        @endif
                    </details>
                @empty
                    <p class="learning-muted">هنوز دسته اختصاصی ندارید.</p>
                @endforelse
            </div>
        </section>

        <section class="learning-admin-panel" data-learning-admin-step="courses">
            <div class="learning-section-heading">
                <div><span class="learning-eyebrow">مرحله ۲</span><h2>دوره‌ها</h2></div>
                <div class="learning-step-next">
                    <span class="learning-admin-count">{{ $courses->total() }}</span>
                    <svg class="learning-step-arrow" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M19 12H5m6-6-6 6 6 6"/></svg>
                </div>
            </div>
            <form class="learning-admin-form learning-admin-form--stacked" method="POST" action="{{ route('learning.admin.courses.store') }}">
                @csrf
                <label>دسته یا بخش سامانه
                    <select name="learning_category_id" required>
                        <option value="">انتخاب دسته</option>
                        @if($sidebarCategories->isNotEmpty())
                            <optgroup label="بخش‌های اصلی سامانه">
                                @foreach($sidebarCategories as $category)
                                    <option value="{{ $category->id }}">{{ $category->name }}</option>
                                @endforeach
                            </optgroup>
                        @endif
                        @if($customCategories->where('is_active', true)->isNotEmpty())
                            <optgroup label="دسته‌های اختصاصی آموزش">
                                @foreach($customCategories->where('is_active', true) as $category)
                                    <option value="{{ $category->id }}">{{ $category->name }}</option>
                                @endforeach
                            </optgroup>
                        @endif
                    </select>
                </label>
                <label>عنوان دوره<input name="title" required maxlength="160" placeholder="مثلاً مدیریت مرخصی‌ها"></label>
                <label>توضیحات<textarea name="description" rows="2" maxlength="5000" placeholder="توضیح کوتاه (اختیاری)"></textarea></label>
                <input type="hidden" name="sort_order" value="0">
                <button class="learning-button learning-button--primary" type="submit">@include('learning.admin.partials.action-icon', ['icon' => 'plus'])<span>افزودن دوره</span></button>
            </form>

            <div class="learning-admin-list">
                @forelse($courses as $course)
                    <div class="learning-admin-item learning-admin-item--course">
                        <div class="learning-course-card-copy">
                            <strong dir="auto">{{ $course->title }}</strong>
                            <small>{{ $course->category->name }} · {{ number_format($course->lessons_count) }} ویدئو</small>
                            <span class="learning-video-status learning-video-status--{{ !$course->category->isAvailableForLearning() ? 'inactive' : ($course->is_published && $course->published_ready_lessons_count > 0 ? 'published' : 'draft') }}">{{ !$course->category->isAvailableForLearning() ? 'دسته غیرفعال' : ($course->is_published && $course->published_ready_lessons_count > 0 ? 'قابل مشاهده برای کاربران' : 'منتشر نشده') }}</span>
                        </div>
                        <div class="learning-admin-actions learning-admin-actionbar">
                            @if($course->category->isAvailableForLearning())
                                <a class="learning-admin-action learning-admin-action--accent" href="{{ route('learning.admin.index', ['course' => $course->id]) }}#learning-new-video">@include('learning.admin.partials.action-icon', ['icon' => 'plus'])<span>افزودن ویدئو</span></a>
                            @endif
                            <a class="learning-admin-action learning-admin-action--neutral" href="{{ route('learning.admin.courses.edit', $course) }}#learning-course-videos">@include('learning.admin.partials.action-icon', ['icon' => 'list-video'])<span>ویدئوها</span></a>
                            @if(!$course->is_published && $course->published_ready_lessons_count > 0 && $course->category->isAvailableForLearning())
                                <form method="POST" action="{{ route('learning.admin.courses.publish', $course) }}" data-learning-confirm data-confirm-title="انتشار دوره؟" data-confirm-text="تمام ویدئوهای آماده‌ای که قبلاً برای کاربران منتشر کرده‌اید قابل مشاهده خواهند شد. پیش‌نویس‌ها مخفی می‌مانند.">
                                    @csrf <button class="learning-admin-action learning-admin-action--accent" type="submit">@include('learning.admin.partials.action-icon', ['icon' => 'check'])<span>انتشار دوره</span></button>
                                </form>
                            @endif
                            <a class="learning-admin-action learning-admin-action--neutral" href="{{ route('learning.admin.courses.edit', $course) }}">@include('learning.admin.partials.action-icon', ['icon' => 'edit'])<span>ویرایش</span></a>
                            <form method="POST" action="{{ route('learning.admin.courses.destroy', $course) }}" class="learning-admin-delete" data-learning-confirm data-confirm-title="حذف دوره؟" data-confirm-text="محتوا و فایل‌های این دوره نیز حذف می‌شوند.">
                                @csrf @method('DELETE')<button class="learning-admin-action learning-admin-action--danger" type="submit">@include('learning.admin.partials.action-icon', ['icon' => 'trash'])<span>حذف</span></button>
                            </form>
                        </div>

                    </div>
                @empty
                    <p class="learning-muted">هنوز دوره‌ای ایجاد نشده است.</p>
                @endforelse
            </div>
        </section>

        <section class="learning-admin-panel" data-learning-admin-step="lessons">
            <div id="learning-new-video" class="learning-new-video-guide">
            <div class="learning-section-heading">
                <div><span class="learning-eyebrow">مرحله ۳</span><h2>ویدئوی آموزشی جدید</h2></div>
            </div>
            <form class="learning-admin-form learning-admin-form--stacked" method="POST"
                  action="{{ route('learning.admin.lessons.store') }}"
                  data-learning-create-lesson>
                @csrf
                <label>دوره
                    <select name="learning_course_id" required>
                        <option value="">انتخاب دوره</option>
                        @foreach($allCourses as $course)
                            <option value="{{ $course->id }}" @selected((string) old('learning_course_id', request()->query('course')) === (string) $course->id)>{{ $course->category->name }} / {{ $course->title }}</option>
                        @endforeach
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
                        <small>MP4، WebM، MOV یا M4V · حداکثر {{ number_format(config('learning.max_video_size_mb') / 1024, 0) }} گیگابایت</small>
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
                    <h2>فهرست ویدئوها</h2><span class="learning-admin-count">{{ $videos->total() }}</span>
                </div>
                <form method="GET" action="{{ route('learning.admin.index', [], false) }}#learning-video-list" data-learning-video-filter class="learning-admin-form learning-admin-form--stacked learning-video-filter learning-video-filter--compact">
                    <label>فیلتر دوره
                        <select name="course">
                            <option value="">همه دوره‌ها</option>
                            @foreach($filterCourses as $filterCourse)
                                <option value="{{ $filterCourse->id }}" @selected($selectedCourseId === (int) $filterCourse->id)>{{ $filterCourse->title }}</option>
                            @endforeach
                            @if($selectedCourseId && !$filterCourses->contains('id', $selectedCourseId))
                                <option value="{{ $selectedCourseId }}" selected>دوره یافت نشد</option>
                            @endif
                        </select>
                    </label>
                    <div class="learning-filter-actions"><button class="learning-admin-action learning-admin-action--neutral" type="submit">@include('learning.admin.partials.action-icon', ['icon' => 'filter'])<span>اعمال فیلتر</span></button>
                    @if($selectedCourseId)<a href="{{ route('learning.admin.index') }}#learning-video-list" class="learning-admin-action learning-admin-action--neutral">@include('learning.admin.partials.action-icon', ['icon' => 'reset'])<span>حذف فیلتر</span></a>@endif</div>
                </form>
                <div class="learning-admin-list">
                    @forelse($videos as $videoLesson)
                        <div class="learning-admin-item learning-video-list-item" data-learning-video-row="{{ $videoLesson->id }}">
                            @php
                                $videoState = !$videoLesson->video_media_exists ? 'missing' : (!$videoLesson->is_published ? 'draft' : (!$videoLesson->course->category->isAvailableForLearning() ? 'inactive' : (!$videoLesson->course->is_published ? 'pending' : 'published')));
                                $videoStateLabels = ['missing' => 'بدون ویدئو', 'draft' => 'پیش‌نویس', 'inactive' => 'دسته غیرفعال', 'pending' => 'دوره منتشر نشده', 'published' => 'منتشرشده'];
                            @endphp
                            <div class="learning-video-list-head">
                                <span class="learning-video-list-glyph" aria-hidden="true">@include('learning.admin.partials.action-icon', ['icon' => 'play'])</span>
                                <div class="learning-video-list-copy">
                                    <strong dir="auto">{{ $videoLesson->title }}</strong>
                                    <small dir="auto">{{ $videoLesson->course->title }}</small>
                                </div>
                                <span class="learning-video-status learning-video-status--{{ $videoState }}">{{ $videoStateLabels[$videoState] }}</span>
                            </div>
                            <div class="learning-admin-actions learning-admin-actionbar">
                                <a class="learning-admin-action learning-admin-action--neutral" href="{{ route('learning.admin.lessons.edit', $videoLesson) }}">@include('learning.admin.partials.action-icon', ['icon' => 'edit'])<span>ویرایش</span></a>
                                <a class="learning-admin-action learning-admin-action--neutral" href="{{ route('learning.admin.lessons.preview', $videoLesson) }}" target="_blank" rel="noopener" title="پیش‌نمایش مدیر" aria-label="پیش‌نمایش مدیر (پنجره جدید)">@include('learning.admin.partials.action-icon', ['icon' => 'play'])<span>پیش‌نمایش</span></a>
                                @if($videoLesson->video_media_exists && $videoLesson->is_published && $videoLesson->course->is_published && $videoLesson->course->category->isAvailableForLearning())
                                    <a class="learning-admin-action learning-admin-action--neutral" href="{{ route('learning.lesson', $videoLesson->slug) }}" title="نمایش مانند کاربران">@include('learning.admin.partials.action-icon', ['icon' => 'eye'])<span>نمایش کاربر</span></a>
                                @endif
                                <form method="POST" action="{{ route('learning.admin.lessons.destroy', $videoLesson) }}" class="learning-admin-delete" data-learning-confirm data-confirm-title="حذف آموزش؟" data-confirm-text="ویدئو، پیوست‌ها، یادداشت‌ها، امتیازها و پیشرفت این آموزش حذف می‌شوند.">
                                    @csrf @method('DELETE')
                                    <button class="learning-admin-action learning-admin-action--danger" type="submit">@include('learning.admin.partials.action-icon', ['icon' => 'trash'])<span>حذف</span></button>
                                </form>
                            </div>
                        </div>
                    @empty
                        <p class="learning-muted">ویدئویی ثبت نشده است.</p>
                    @endforelse
                </div>
                @if($videos->hasPages())<div class="learning-pagination">{{ $videos->links() }}</div>@endif
            </div>
        </section>
    </div>

    @if($courses->hasPages())
        <div class="learning-pagination">{{ $courses->links() }}</div>
    @endif
</div>
@endsection

@push('styles')
<link rel="stylesheet" href="{{ asset('css/learning.css') }}?v={{ filemtime(public_path('css/learning.css')) }}">
<link rel="stylesheet" href="{{ asset('css/learning-admin-actions.css') }}?v={{ filemtime(public_path('css/learning-admin-actions.css')) }}">
@endpush

@push('scripts')
<script defer src="{{ asset('js/learning.js') }}?v={{ filemtime(public_path('js/learning.js')) }}"></script>
<script defer src="{{ asset('js/learning-admin.js') }}?v={{ filemtime(public_path('js/learning-admin.js')) }}"></script>
<script defer src="{{ asset('js/learning-admin-guide.js') }}?v={{ filemtime(public_path('js/learning-admin-guide.js')) }}"></script>
@endpush
