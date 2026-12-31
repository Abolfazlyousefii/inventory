@extends('layouts.app')

@section('title', 'ویرایش دوره آموزشی')
@section('content_class', 'app-content-wide')

@section('content')
<div class="learning-page learning-admin-page">
    <nav class="learning-breadcrumb"><a href="{{ route('learning.admin.index') }}">مدیریت آموزش</a><span>/</span><span>ویرایش دوره</span></nav>
    <header class="learning-heading"><div class="learning-heading__copy"><span class="learning-eyebrow">ویرایش عنوان دوره</span><h1>{{ $course->title }}</h1><p>دوره شامل چند آموزش با عنوان قابلیت‌های مستقل است.</p></div><a class="learning-button learning-button--quiet" href="{{ route('learning.admin.index') }}">بازگشت به مدیریت</a></header>

    @if(!$course->category->isAvailableForLearning())
        <div class="learning-admin-notice" role="status">
            <strong>این دوره به یک دسته قدیمی یا غیرفعال متصل است.</strong>
            <span>برای نمایش به کاربران، یک بخش اصلی سامانه یا دسته‌بندی اختصاصی فعال انتخاب کنید. اطلاعات، ویدئوها و فایل‌های فعلی حفظ می‌شوند.</span>
        </div>
    @endif

    <section class="learning-admin-panel learning-form-panel">
        <form class="learning-admin-form" method="POST" action="{{ route('learning.admin.courses.update', $course) }}">
            @csrf @method('PUT')
            <label>بخش یا دسته آموزشی
                <select name="learning_category_id" required>
                    <option value="">انتخاب دسته</option>
                    @if($sidebarCategories->isNotEmpty())
                        <optgroup label="بخش‌های اصلی سامانه">
                            @foreach($sidebarCategories as $category)
                                <option value="{{ $category->id }}" @selected($course->learning_category_id === $category->id)>{{ $category->name }}</option>
                            @endforeach
                        </optgroup>
                    @endif
                    @if($customCategories->isNotEmpty())
                        <optgroup label="دسته‌بندی‌های اختصاصی آموزش">
                            @foreach($customCategories as $category)
                                <option value="{{ $category->id }}" @selected($course->learning_category_id === $category->id)>{{ $category->name }}{{ !$category->is_active ? ' (غیرفعال)' : '' }}</option>
                            @endforeach
                        </optgroup>
                    @endif
                </select>
            </label>
            <label>عنوان دوره<input name="title" value="{{ $course->title }}" required maxlength="160"></label>
            <label class="learning-admin-field--full">توضیحات<textarea name="description" rows="5" maxlength="5000">{{ $course->description }}</textarea></label>
            <label>ترتیب نمایش<input type="number" name="sort_order" min="0" max="9999" value="{{ $course->sort_order }}"></label>
            <label class="learning-check-row"><input type="checkbox" name="is_published" value="1" @checked($course->is_published)> دوره برای کاربران منتشر شود</label>
            <div class="learning-admin-actions learning-admin-field--full"><button class="learning-button learning-button--primary" type="submit">@include('learning.admin.partials.action-icon', ['icon' => 'check'])<span>ذخیره تغییرات</span></button></div>
        </form>
    </section>

    <section id="learning-course-videos" class="learning-admin-panel learning-form-panel">
        <div class="learning-section-heading"><div><span class="learning-eyebrow">محتوای دوره</span><h2>ویدئوهای دوره</h2></div><div class="learning-admin-actions learning-admin-actionbar">
            @if($course->category->isAvailableForLearning())
                <a class="learning-admin-action learning-admin-action--accent" href="{{ route('learning.admin.index', ['course' => $course->id]) }}#learning-new-video">@include('learning.admin.partials.action-icon', ['icon' => 'plus'])<span>افزودن ویدئو</span></a>
            @endif
            <span class="learning-admin-count">{{ $course->lessons->count() }}</span></div></div>
        @if($course->lessons->count() > 1)
            <div id="learning-lesson-order-status" class="learning-order-status" role="status" aria-live="polite">برای فعال شدن مرتب‌سازی، بارگذاری کامل صفحه لازم است.</div>
        @endif
        <div class="learning-admin-list" data-learning-lesson-order data-reorder-url="{{ route('learning.admin.courses.lessons.reorder', $course) }}" data-csrf-token="{{ csrf_token() }}">
            @forelse($course->lessons as $lesson)
                @php
                    $videoState = !$lesson->video_media_exists ? 'missing' : (!$lesson->is_published ? 'draft' : (!$course->category->isAvailableForLearning() ? 'inactive' : (!$course->is_published ? 'pending' : 'published')));
                    $videoStateLabels = ['missing' => 'بدون ویدئو', 'draft' => 'پیش‌نویس', 'inactive' => 'دسته غیرفعال', 'pending' => 'دوره منتشر نشده', 'published' => 'منتشرشده'];
                @endphp
                <div class="learning-admin-item learning-video-list-item" data-learning-order-row="{{ $lesson->id }}">
                    <div class="learning-video-list-head">
                        @if($course->lessons->count() > 1)
                            <div class="learning-order-controls">
                                <span class="learning-order-handle" data-learning-order-handle title="جابجایی ویدئو" aria-hidden="true">
                                    <svg viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><circle cx="9" cy="5" r="1.7"/><circle cx="15" cy="5" r="1.7"/><circle cx="9" cy="12" r="1.7"/><circle cx="15" cy="12" r="1.7"/><circle cx="9" cy="19" r="1.7"/><circle cx="15" cy="19" r="1.7"/></svg>
                                </span>
                                <span class="learning-order-position" data-learning-order-position>{{ $loop->iteration }}</span>
                                <button type="button" class="learning-order-button" data-learning-order-up title="انتقال به بالا" aria-label="انتقال {{ $lesson->title }} به بالا" disabled><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m6 15 6-6 6 6"/></svg></button>
                                <button type="button" class="learning-order-button" data-learning-order-down title="انتقال به پایین" aria-label="انتقال {{ $lesson->title }} به پایین" disabled><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m6 9 6 6 6-6"/></svg></button>
                            </div>
                        @endif
                        <span class="learning-video-list-glyph" aria-hidden="true">@include('learning.admin.partials.action-icon', ['icon' => 'play'])</span>
                        <div class="learning-video-list-copy"><strong dir="auto">{{ $lesson->title }}</strong><small dir="auto">{{ $course->title }}</small></div>
                        <span class="learning-video-status learning-video-status--{{ $videoState }}">{{ $videoStateLabels[$videoState] }}</span>
                    </div>
                    <div class="learning-admin-actions learning-admin-actionbar">
                        <a class="learning-admin-action learning-admin-action--neutral" href="{{ route('learning.admin.lessons.edit', $lesson) }}">@include('learning.admin.partials.action-icon', ['icon' => 'edit'])<span>ویرایش</span></a>
                        <a class="learning-admin-action learning-admin-action--neutral" href="{{ route('learning.admin.lessons.preview', $lesson) }}" target="_blank" rel="noopener" title="پیش‌نمایش مدیر" aria-label="پیش‌نمایش مدیر (پنجره جدید)">@include('learning.admin.partials.action-icon', ['icon' => 'play'])<span>پیش‌نمایش</span></a>
                        @if($videoState === 'published')
                            <a class="learning-admin-action learning-admin-action--neutral" href="{{ route('learning.lesson', $lesson->slug) }}" title="نمایش مانند کاربران">@include('learning.admin.partials.action-icon', ['icon' => 'eye'])<span>نمایش کاربر</span></a>
                        @endif
                        <form method="POST" action="{{ route('learning.admin.lessons.destroy', $lesson) }}" class="learning-admin-delete" data-learning-confirm data-confirm-title="حذف آموزش؟" data-confirm-text="ویدئو و پیوست‌های این آموزش حذف می‌شوند.">
                            @csrf @method('DELETE')<button class="learning-admin-action learning-admin-action--danger" type="submit">@include('learning.admin.partials.action-icon', ['icon' => 'trash'])<span>حذف</span></button>
                        </form>
                    </div>
                </div>
            @empty
                <p class="learning-muted">هنوز آموزشی برای این دوره ایجاد نشده است.</p>
            @endforelse
        </div>
    </section>
</div>
@endsection

@push('styles')
<link rel="stylesheet" href="{{ asset('css/learning-lesson-order.css') }}?v={{ filemtime(public_path('css/learning-lesson-order.css')) }}">
<link rel="stylesheet" href="{{ asset('css/learning.css') }}?v={{ filemtime(public_path('css/learning.css')) }}">
<link rel="stylesheet" href="{{ asset('css/learning-admin-actions.css') }}?v={{ filemtime(public_path('css/learning-admin-actions.css')) }}">
@endpush

@push('scripts')
<script defer src="{{ asset('js/learning-lesson-order.js') }}?v={{ filemtime(public_path('js/learning-lesson-order.js')) }}"></script>
<script defer src="{{ asset('js/learning.js') }}?v={{ filemtime(public_path('js/learning.js')) }}"></script>
@endpush
