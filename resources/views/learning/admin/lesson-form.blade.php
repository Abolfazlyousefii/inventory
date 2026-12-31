@extends('layouts.app')

@section('title', 'مدیریت ویدئوی آموزشی')
@section('content_class', 'app-content-wide')

@section('content')
<div class="learning-page learning-admin-page" data-learning-admin-lesson>
    <nav class="learning-breadcrumb"><a href="{{ route('learning.admin.index', ['course' => $lesson->learning_course_id]).'#learning-video-list' }}">مدیریت آموزش</a><span>/</span><span>{{ $lesson->title }}</span></nav>
    <header class="learning-heading"><div class="learning-heading__copy"><span class="learning-eyebrow">مدیریت محتوای آموزشی</span><h1>{{ $lesson->title }}</h1><p>{{ $lesson->course->category->name }} / {{ $lesson->course->title }}</p></div><div class="learning-heading__actions"><a class="learning-button learning-button--quiet" href="{{ route('learning.admin.index', ['course' => $lesson->learning_course_id]).'#learning-video-list' }}">@include('learning.admin.partials.action-icon', ['icon' => 'arrow-right'])<span>بازگشت</span></a><a class="learning-button learning-button--primary" href="{{ route('learning.admin.lessons.preview', $lesson) }}" target="_blank" rel="noopener">@include('learning.admin.partials.action-icon', ['icon' => 'play'])<span>پیش‌نمایش آموزش</span></a><a class="learning-button learning-button--quiet" href="{{ route('learning.admin.lessons.preview', $lesson) }}#learning-feedback" target="_blank" rel="noopener">@include('learning.admin.partials.action-icon', ['icon' => 'message'])<span>بازخورد کاربران</span></a></div></header>
    @if(!$lesson->course->category->isAvailableForLearning())
        <div class="learning-admin-notice" role="status">
            <strong>دوره این آموزش به یک دسته قدیمی یا غیرفعال متصل است.</strong>
            <span>برای امکان انتشار، دوره را از صفحه ویرایش به یکی از بخش‌های اصلی سامانه یا یک دسته‌بندی اختصاصی فعال منتقل کنید. ویدئوها و فایل‌های فعلی حفظ می‌شوند.</span>
            <a href="{{ route('learning.admin.courses.edit', $lesson->course) }}">ویرایش دوره و انتخاب دسته آموزشی</a>
        </div>
    @endif

    @php
        $currentVideo = $lesson->media->first(function ($item) {
            return $item->kind === 'video' && $item->status === 'ready' && $item->is_primary;
        });
    @endphp
    <section class="learning-admin-panel learning-form-panel" data-learning-lesson-editor>
        <div class="learning-section-heading">
            <div><span class="learning-eyebrow">محتوای آموزش</span><h2>عنوان، توضیحات و ویدئو</h2></div>
            <span class="learning-admin-status {{ $currentVideo && $lesson->is_published && $lesson->course->is_published && $lesson->course->category->isAvailableForLearning() ? 'is-published' : '' }}">{{ !$currentVideo ? 'بدون ویدئو' : (!$lesson->is_published ? 'پیش‌نویس' : (!$lesson->course->category->isAvailableForLearning() ? 'دسته غیرفعال' : (!$lesson->course->is_published ? 'دوره منتشر نشده' : 'منتشرشده'))) }}</span>
        </div>
        @if($currentVideo)
            <div class="learning-media-current">
                <span class="learning-media-current__icon">▶</span>
                <div><strong>{{ $currentVideo->original_name }}</strong><small>{{ $currentVideo->size_bytes ? number_format($currentVideo->size_bytes / 1048576, 1).' MB' : 'ویدئوی ذخیره‌شده' }}</small></div>
                <form method="POST" action="{{ route('learning.admin.media.destroy', $currentVideo) }}" class="learning-admin-delete" data-learning-confirm data-confirm-title="حذف ویدئو؟" data-confirm-text="با حذف ویدئو، این آموزش از حالت انتشار خارج می‌شود.">@csrf @method('DELETE')<button class="learning-admin-action learning-admin-action--danger" type="submit">@include('learning.admin.partials.action-icon', ['icon' => 'trash'])<span>حذف</span></button></form>
            </div>
        @endif
        <form class="learning-admin-form learning-admin-form--lesson" data-learning-lesson-form method="POST" action="{{ route('learning.admin.lessons.update', $lesson) }}">
            @csrf @method('PUT')
            <label>دوره<select name="learning_course_id" required>@foreach($courses as $course)<option value="{{ $course->id }}" @selected($lesson->learning_course_id === $course->id)>{{ $course->category->name }} / {{ $course->title }}</option>@endforeach</select></label>
            <label>عنوان ویدئو<input name="title" value="{{ $lesson->title }}" required maxlength="180"></label>
            <label class="learning-admin-field--full">توضیح کوتاه<textarea name="summary" rows="2" maxlength="500">{{ $lesson->summary }}</textarea></label>
            <label class="learning-admin-field--full">توضیحات<textarea name="description" rows="4" maxlength="20000">{{ $lesson->description }}</textarea></label>
            <input type="hidden" name="duration_seconds" value="{{ $lesson->duration_seconds }}">
            <input type="hidden" name="sort_order" value="{{ $lesson->sort_order }}">
            <label class="learning-check-row"><input type="checkbox" name="is_published" value="1" @checked($lesson->is_published)> انتشار برای کاربران (شامل انتشار دوره)</label>

            <div class="learning-upload-box learning-upload-box--compact learning-admin-field--full"
                 data-learning-video-upload
                 data-lesson-id="{{ $lesson->id }}"
                 data-has-ready-video="{{ $currentVideo ? '1' : '0' }}"
                 data-upload-initiate-url="{{ route('learning.admin.lessons.video-multipart.initiate', $lesson) }}"
                 data-upload-status-template="{{ route('learning.admin.lessons.video-multipart.status', [$lesson, '__MEDIA_ID__']) }}"
                 data-upload-parts-template="{{ route('learning.admin.lessons.video-multipart.parts', [$lesson, '__MEDIA_ID__']) }}"
                 data-upload-part-template="{{ route('learning.admin.lessons.video-multipart.upload-part', [$lesson, '__MEDIA_ID__', '__PART_NUMBER__'], false) }}"
                 data-upload-complete-template="{{ route('learning.admin.lessons.video-multipart.complete', [$lesson, '__MEDIA_ID__']) }}"
                 data-upload-abort-template="{{ route('learning.admin.lessons.video-multipart.abort', [$lesson, '__MEDIA_ID__']) }}">
                <div class="learning-video-picker">
                        <input type="file" accept="video/mp4,video/webm,video/quicktime,.mp4,.webm,.mov,.m4v" data-learning-video-file hidden>
                        <button type="button" class="learning-button learning-button--quiet" data-learning-select-file>انتخاب فایل ویدئو</button>
                        <small>MP4، WebM، MOV یا M4V · حداکثر {{ number_format(config('learning.max_video_size_mb') / 1024, 0) }} گیگابایت</small>
                    </div>
                <div class="learning-upload-selected" data-learning-upload-selected hidden></div>
                <div class="learning-upload-progress" data-learning-upload-progress hidden><span data-learning-upload-progress-bar></span></div>
                <div class="learning-upload-footer">
                    <span data-learning-upload-status role="status" aria-live="polite">{{ $currentVideo ? 'برای جایگزینی، ویدئوی جدید انتخاب کنید.' : 'ویدئو انتخاب نشده است.' }}</span>
                    <button type="button" class="learning-button learning-button--primary" data-learning-upload-start disabled>بارگذاری ویدئو</button>
                </div>
            </div>
            <div class="learning-admin-actions learning-admin-field--full"><button class="learning-button learning-button--primary" type="submit">@include('learning.admin.partials.action-icon', ['icon' => 'check'])<span>ذخیره مشخصات</span></button></div>
        </form>
    </section>

    <section class="learning-admin-panel learning-form-panel">
        <div class="learning-section-heading"><div><span class="learning-eyebrow">فایل‌های همراه</span><h2>پیوست‌های آموزش</h2></div></div>
        <form class="learning-attachment-upload" method="POST" enctype="multipart/form-data" action="{{ route('learning.admin.lessons.attachments.store', $lesson) }}">
            @csrf
            <label class="learning-file-picker"><input type="file" name="attachment" required accept=".pdf,.doc,.docx,.xls,.xlsx,.ppt,.pptx,.zip,.rar,.7z,.png,.jpg,.jpeg,.webp,.txt,.csv"><span><strong>انتخاب فایل پیوست</strong><small>مستندات، فایل‌های تمرینی و راهنماها · حداکثر ۵۰ مگابایت</small></span></label>
            <button class="learning-button learning-button--primary" type="submit">@include('learning.admin.partials.action-icon', ['icon' => 'plus'])<span>افزودن فایل</span></button>
        </form>
        <div class="learning-admin-list">
            @forelse($lesson->media->where('kind', 'attachment')->where('status', 'ready') as $attachment)
                <div class="learning-admin-item learning-admin-item--course"><div><strong>{{ $attachment->original_name }}</strong><small>{{ $attachment->size_bytes ? number_format($attachment->size_bytes / 1024, 0).' KB' : 'فایل پیوست' }}</small></div><form method="POST" action="{{ route('learning.admin.media.destroy', $attachment) }}" class="learning-admin-delete" data-learning-confirm data-confirm-title="حذف فایل پیوست؟" data-confirm-text="این فایل از فضای ذخیره‌سازی حذف خواهد شد.">@csrf @method('DELETE')<button class="learning-admin-action learning-admin-action--danger" type="submit">@include('learning.admin.partials.action-icon', ['icon' => 'trash'])<span>حذف فایل</span></button></form></div>
            @empty
                <p class="learning-muted">برای این آموزش فایلی بارگذاری نشده است.</p>
            @endforelse
        </div>
    </section>
</div>
@endsection

@push('styles')
<link rel="stylesheet" href="{{ asset('css/learning.css') }}?v={{ filemtime(public_path('css/learning.css')) }}">
<link rel="stylesheet" href="{{ asset('css/learning-admin-actions.css') }}?v={{ filemtime(public_path('css/learning-admin-actions.css')) }}">
@endpush

@push('scripts')
<script defer src="{{ asset('js/learning.js') }}?v={{ filemtime(public_path('js/learning.js')) }}"></script>
<script defer src="{{ asset('js/learning-admin.js') }}?v={{ filemtime(public_path('js/learning-admin.js')) }}"></script>
@endpush
