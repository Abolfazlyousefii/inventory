@extends('layouts.app')

@section('title', $course->title)
@section('content_class', 'app-content-wide')

@section('content')
<div class="learning-page">
    <nav class="learning-breadcrumb" aria-label="مسیر صفحه">
        <a href="{{ route('learning.index') }}">آموزش سامانه</a><span>/</span><span>{{ $course->category->name }}</span>
    </nav>

    <header class="learning-course-hero">
        <div>
            <span class="learning-category-tag">{{ $course->category->name }}</span>
            <h1>{{ $course->title }}</h1>
            <p>{{ $course->description ?: 'ویدئوهای آموزشی این بخش را به‌ترتیب مشاهده کنید و پیشرفت خود را دنبال کنید.' }}</p>
            <div class="learning-course-hero__meta">
                <span>{{ number_format($course->lessons->count()) }} آموزش</span>
                <span>{{ number_format($course->lessons->filter(fn ($lesson) => $lesson->progress->first()?->completed_at)->count()) }} آموزش تکمیل‌شده</span>
            </div>
        </div>
        <a class="learning-button learning-button--quiet" href="{{ route('learning.index') }}">بازگشت به همه آموزش‌ها</a>
    </header>

    <section class="learning-lesson-list" aria-label="آموزش‌های دوره">
        @forelse($course->lessons as $index => $lesson)
            @php($lessonProgress = $lesson->progress->first())
            <a class="learning-lesson-row" href="{{ route('learning.lesson', $lesson->slug) }}">
                <span class="learning-lesson-row__number">{{ $index + 1 }}</span>
                <span class="learning-lesson-row__body">
                    <strong>{{ $lesson->title }}</strong>
                    <small>{{ $lesson->summary ?: 'مشاهده ویدئوی آموزشی و نکات مرتبط' }}</small>
                </span>
                <span class="learning-lesson-row__meta">
                    @if($lessonProgress?->completed_at)
                        <span class="learning-status learning-status--done">تکمیل‌شده</span>
                    @elseif($lessonProgress && $lessonProgress->max_position_seconds > 0)
                        <span class="learning-status learning-status--active">{{ $lessonProgress->progress_percent }}٪ مشاهده</span>
                    @else
                        <span class="learning-status">شروع نشده</span>
                    @endif
                    <span class="learning-lesson-row__arrow" aria-hidden="true">←</span>
                </span>
            </a>
        @empty
            <div class="learning-empty"><h2>هنوز آموزشی منتشر نشده است</h2><p>پس از انتشار ویدئوها، فهرست آن‌ها در این صفحه قرار می‌گیرد.</p></div>
        @endforelse
    </section>
</div>
@endsection

@push('styles')
<link rel="stylesheet" href="{{ asset('css/learning.css') }}?v={{ filemtime(public_path('css/learning.css')) }}">
@endpush
