@extends('layouts.app')

@section('title', 'آموزش سامانه')
@section('content_class', 'app-content-wide')

@section('content')
<div class="learning-page">
    <header class="learning-heading">
        <div class="learning-heading__copy">
            <span class="learning-eyebrow">پرسنل و همکاری</span>
            <h1>آموزش سامانه</h1>
            <p>راهنمای کار با بخش‌های مختلف نرم‌افزار؛ آموزش‌ها را جستجو کنید و از آخرین نقطه ادامه دهید.</p>
        </div>
        <div class="learning-heading__actions">
            @if(auth()->user()->isAdministrator())
                <a class="learning-button learning-button--primary" href="{{ route('learning.admin.index') }}">مدیریت آموزش</a>
            @endif
        </div>
    </header>

    <form class="learning-filterbar" method="GET" action="{{ route('learning.index') }}">
        <label class="learning-search">
            <span aria-hidden="true">⌕</span>
            <span class="visually-hidden">جستجوی آموزش</span>
            <input type="search" name="q" value="{{ $search }}" placeholder="نام قابلیت یا آموزش را جستجو کنید…" maxlength="120">
        </label>
        <label class="learning-filter">
            <span class="visually-hidden">دسته‌بندی آموزشی</span>
            <select name="category">
                <option value="">همه دسته‌های آموزشی</option>
                @if($sidebarCategories->isNotEmpty())
                    <optgroup label="بخش‌های سامانه">
                        @foreach($sidebarCategories as $category)
                            <option value="{{ $category->id }}" @selected($selectedCategoryId === (int) $category->id)>{{ $category->name }}</option>
                        @endforeach
                    </optgroup>
                @endif
                @if($customCategories->isNotEmpty())
                    <optgroup label="دسته‌های اختصاصی آموزش">
                        @foreach($customCategories as $category)
                            <option value="{{ $category->id }}" @selected($selectedCategoryId === (int) $category->id)>{{ $category->name }}</option>
                        @endforeach
                    </optgroup>
                @endif
            </select>
        </label>
        <label class="learning-filter">
            <span class="visually-hidden">وضعیت یادگیری</span>
            <select name="progress">
                <option value="">همه آموزش‌ها</option>
                <option value="in_progress" @selected(request('progress') === 'in_progress')>در حال یادگیری</option>
                <option value="completed" @selected(request('progress') === 'completed')>تکمیل‌شده</option>
            </select>
        </label>
        <button class="learning-button learning-button--primary" type="submit">جستجو</button>
        @if(request()->hasAny(['q', 'category', 'progress']))
            <a class="learning-reset" href="{{ route('learning.index') }}">پاک کردن فیلترها</a>
        @endif
    </form>

    <div class="learning-results-meta">
        <span>{{ number_format($courses->total()) }} دوره آموزشی</span>
        <span>محتوای آموزشی به‌روز و قابل استفاده در موبایل</span>
    </div>

    <section class="learning-course-grid" aria-label="فهرست دوره‌ها">
        @forelse($courses as $course)
            @php
                $totalLessons = $course->lessons->count();
                $completedLessons = $course->lessons->filter(fn ($lesson) => $lesson->progress->first()?->completed_at)->count();
                $coursePercent = $totalLessons > 0 ? (int) round(($completedLessons / $totalLessons) * 100) : 0;
                $inProgress = $course->lessons->contains(fn ($lesson) => $lesson->progress->first() && ! $lesson->progress->first()->completed_at && $lesson->progress->first()->max_position_seconds > 0);
            @endphp
            <article class="learning-course-card">
                <div class="learning-course-card__top">
                    <span class="learning-category-tag">{{ $course->category->name }}</span>
                    <span class="learning-course-count">{{ number_format($course->published_lessons_count) }} ویدئو</span>
                </div>
                <h2><a href="{{ route('learning.course', $course->slug) }}">{{ $course->title }}</a></h2>
                <p>{{ $course->description ?: 'آموزش قابلیت‌ها و مراحل کار با این بخش از سامانه.' }}</p>
                <div class="learning-course-progress" aria-label="{{ $coursePercent }} درصد تکمیل‌شده">
                    <div class="learning-course-progress__labels">
                        <span>{{ $completedLessons }} از {{ $totalLessons }} آموزش تکمیل‌شده</span>
                        <strong>{{ $coursePercent }}٪</strong>
                    </div>
                    <div class="learning-progress-track"><span style="width: {{ $coursePercent }}%"></span></div>
                </div>
                <div class="learning-course-card__footer">
                    @if($completedLessons === $totalLessons && $totalLessons > 0)
                        <span class="learning-status learning-status--done">تکمیل‌شده</span>
                    @elseif($inProgress)
                        <span class="learning-status learning-status--active">در حال یادگیری</span>
                    @else
                        <span class="learning-status">شروع‌نشده</span>
                    @endif
                    <a href="{{ route('learning.course', $course->slug) }}">مشاهده آموزش‌ها <span aria-hidden="true">←</span></a>
                </div>
            </article>
        @empty
            <div class="learning-empty">
                <span class="learning-empty__icon" aria-hidden="true">⌕</span>
                <h2>آموزشی پیدا نشد</h2>
                <p>عبارت جستجو یا فیلترها را تغییر دهید. آموزش‌های جدید پس از انتشار توسط مدیر در این بخش نمایش داده می‌شوند.</p>
                @if(request()->hasAny(['q', 'category', 'progress']))
                    <a class="learning-button learning-button--quiet" href="{{ route('learning.index') }}">نمایش همه آموزش‌ها</a>
                @endif
            </div>
        @endforelse
    </section>

    @if($courses->hasPages())
        <div class="learning-pagination">{{ $courses->links() }}</div>
    @endif
</div>
@endsection

@push('styles')
<link rel="stylesheet" href="{{ asset('css/learning.css') }}?v={{ filemtime(public_path('css/learning.css')) }}">
@endpush
