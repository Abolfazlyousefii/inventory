@extends('layouts.app')

@section('title', $lesson->title)
@section('content_class', 'app-content-wide')

@section('content')
@php
    $isPreview = $isPreview ?? false;
    $courseUrl = $isPreview ? route('learning.admin.index', ['course' => $lesson->learning_course_id]).'#learning-video-list' : route('learning.course', $lesson->course->slug);
    $homeUrl = $isPreview ? route('learning.admin.index') : route('learning.index');
@endphp
<div class="learning-page learning-page--lesson" data-learning-player
     data-progress-url="{{ $isPreview ? '' : route('learning.progress.update', $lesson) }}"
     data-resume-at="{{ $progress?->last_position_seconds ?? 0 }}"
     data-duration="{{ $lesson->duration_seconds ?? $progress?->duration_seconds ?? 0 }}"
     data-mini-player-url="{{ $isPreview ? '' : route('learning.mini-player', $lesson->slug) }}"
     data-autoplay="0">
    <nav class="learning-breadcrumb" aria-label="مسیر صفحه">
        <a href="{{ $homeUrl }}">آموزش سامانه</a><span>/</span>
        <a href="{{ $courseUrl }}">{{ $lesson->course->title }}</a><span>/</span>
        <span>{{ $lesson->title }}</span>
    </nav>

    @if($isPreview)
        <div class="learning-admin-notice" role="status"><strong>پیش‌نمایش مدیر</strong><span>نمایش آزمایشی؛ وضعیت انتشار تغییر نمی‌کند.</span><a href="{{ route('learning.admin.lessons.edit', $lesson) }}">ویرایش آموزش</a></div>
    @endif
    <header class="learning-lesson-heading">
        <div>
            <span class="learning-category-tag">{{ $lesson->course->category->name }} · {{ $lesson->course->title }}</span>
            <h1>{{ $lesson->title }}</h1>
            @if($lesson->summary)<p>{{ $lesson->summary }}</p>@endif
        </div>
        <div class="learning-lesson-heading__actions">
            <a class="learning-button learning-button--quiet" href="{{ $courseUrl }}">همه ویدئوهای دوره</a>
            <button type="button" class="learning-button learning-button--quiet" data-learning-related-toggle aria-expanded="false" aria-controls="learningRelatedLessons">
                فهرست این دوره <span class="learning-button__count">{{ $relatedLessons->count() + 1 }}</span>
            </button>
        </div>
    </header>

    <div class="learning-related-panel" id="learningRelatedLessons" data-learning-related-panel hidden>
        <div class="learning-related-panel__head"><strong>آموزش‌های همین دوره</strong><a href="{{ $courseUrl }}">مشاهده فهرست کامل</a></div>
        <div class="learning-related-list">
            <a class="learning-related-item is-current" href="{{ $isPreview ? route('learning.admin.lessons.preview', $lesson) : route('learning.lesson', $lesson->slug) }}"><span>در حال مشاهده</span><strong>{{ $lesson->title }}</strong></a>
            @foreach($relatedLessons as $related)
                @php($relatedProgress = $isPreview ? null : $related->progress->first())
                <a class="learning-related-item" href="{{ $isPreview ? route('learning.admin.lessons.preview', $related) : route('learning.lesson', $related->slug) }}">
                    <span>{{ $isPreview ? ($related->is_published ? 'منتشرشده' : 'پیش‌نویس') : ($relatedProgress?->completed_at ? 'تکمیل‌شده' : ($relatedProgress && $relatedProgress->max_position_seconds > 0 ? 'در حال یادگیری' : 'شروع نشده')) }}</span>
                    <strong>{{ $related->title }}</strong>
                </a>
            @endforeach
        </div>
    </div>

    <div class="learning-lesson-layout">
        <main class="learning-lesson-main">
            <section class="learning-video-card">
                @if($videoUrl)
                    <div class="learning-video-frame" data-learning-video-frame>
                        <video class="learning-native-video" src="{{ $videoUrl }}" controls playsinline preload="metadata"
                               poster="{{ asset('images/learning-poster.jpg') }}" data-learning-video
                               data-learning-fallback-src="{{ route('learning.media.stream', $lesson->videoMedia, false) }}"
                               @if($isPreview || ! $lessonPreferences->pip_enabled) disablepictureinpicture @endif></video>
                    </div>
                    <div class="learning-player-toolbar">
                        <div class="learning-player-toolbar__left">
                            <button type="button" class="learning-tool-button learning-icon-button" data-learning-seek="-10" title="۱۰ ثانیه عقب" aria-label="۱۰ ثانیه عقب"><span dir="ltr">−10</span></button>
                            <button type="button" class="learning-tool-button learning-icon-button" data-learning-seek="10" title="۱۰ ثانیه جلو" aria-label="۱۰ ثانیه جلو"><span dir="ltr">+10</span></button>
                            @if($videoDownloadUrl)
                                <a class="learning-tool-button learning-icon-button" href="{{ $videoDownloadUrl }}" rel="nofollow" title="دانلود ویدئو" aria-label="دانلود ویدئو"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 3v12m-5-5 5 5 5-5M4 17v3h16v-3"/></svg></a>
                            @endif
                            <details class="learning-video-settings">
                                <summary class="learning-tool-button learning-icon-button" title="تنظیمات ویدئو" aria-label="تنظیمات ویدئو"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="3"/><path d="M12 2v3m0 14v3M2 12h3m14 0h3M4.9 4.9 7 7m10 10 2.1 2.1M4.9 19.1 7 17M17 7l2.1-2.1"/><circle cx="12" cy="12" r="7"/></svg></summary>
                                <div class="learning-video-settings__panel" @unless($isPreview) data-learning-lesson-preferences data-preferences-url="{{ route('learning.lesson-preferences.update', $lesson, false) }}" @endunless>
                                    <strong>تنظیمات ویدئو</strong>
                                    <label class="learning-video-settings__option">
                                        <span><b>سرعت پخش</b></span>
                                        <select name="playback_rate" data-learning-rate aria-label="سرعت پخش" @unless($isPreview) disabled @endunless>
                                            @foreach([0.5, 0.75, 1, 1.25, 1.5, 1.75, 2] as $rate)
                                                <option value="{{ $rate }}" @selected((float) ($lessonPreferences->playback_rate ?? 1) === (float) $rate)>{{ $rate }}×</option>
                                            @endforeach
                                        </select>
                                    </label>
                                    @unless($isPreview)
                                    <div class="learning-video-settings__row">
                                        <label class="learning-video-settings__option">
                                            <span><b>پنجره کوچک</b></span>
                                            <input type="checkbox" name="mini_player_enabled" value="1" @checked($lessonPreferences->mini_player_enabled) disabled>
                                        </label>
                                    </div>
                                    <div class="learning-video-settings__row">
                                        <label class="learning-video-settings__option">
                                            <span><b>تصویر در تصویر</b></span>
                                            <input type="checkbox" name="pip_enabled" value="1" @checked($lessonPreferences->pip_enabled) disabled>
                                        </label>
                                    </div>
                                    <span class="learning-settings-status" data-learning-lesson-preferences-status role="status" aria-live="polite"></span>
                                    @endunless
                                </div>
                            </details>
                        </div>
                    </div>
                    <div class="learning-playback-status"><span class="learning-video-feedback" data-learning-video-feedback role="status" aria-live="polite"></span><button class="learning-tool-button" type="button" data-learning-retry hidden>تلاش دوباره</button></div>
                    <div class="learning-resume-hint" data-learning-resume-hint hidden>ادامه از آخرین نقطه مشاهده‌شده…</div>
                @else
                    <div class="learning-video-unavailable"><span aria-hidden="true">▶</span><strong>ویدئوی این آموزش هنوز در دسترس نیست.</strong><p>در صورت نیاز با مدیر سامانه هماهنگ کنید.</p></div>
                @endif
            </section>

            <section class="learning-info-card">
                <div class="learning-section-heading"><div><span class="learning-eyebrow">درباره آموزش</span><h2>توضیحات و نکات</h2></div>
                    @if($progress?->completed_at)<span class="learning-status learning-status--done">این آموزش تکمیل شده</span>@endif
                </div>
                <div class="learning-description">{!! nl2br(e($lesson->description ?: $lesson->summary ?: 'برای این آموزش توضیحات بیشتری ثبت نشده است.')) !!}</div>
                @if($attachments->isNotEmpty())
                    <div class="learning-attachments">
                        <h3>فایل‌های همراه آموزش</h3>
                        @foreach($attachments as $attachment)
                            <a class="learning-attachment" href="{{ $attachment->download_url }}" rel="nofollow">
                                <span class="learning-attachment__icon">↧</span>
                                <span><strong>{{ $attachment->original_name }}</strong><small>{{ $attachment->size_bytes ? number_format($attachment->size_bytes / 1024, 0).' KB' : 'فایل پیوست' }}</small></span>
                                <span class="learning-attachment__download">دانلود</span>
                            </a>
                        @endforeach
                    </div>
                @endif
            </section>

            @unless($isPreview)
            <section class="learning-personal-card">
                <div class="learning-section-heading"><div><span class="learning-eyebrow">فقط برای حساب شما</span><h2>یادداشت‌های من</h2></div><span class="learning-private-label">خصوصی</span></div>
                <div data-learning-notes-list class="learning-notes-list">
                    @foreach($notes as $entry)
                        <article class="learning-note-entry" data-learning-note-id="{{ $entry->id }}">
                            <div class="learning-note-entry__head">
                                <time data-learning-note-date>{{ $entry->updated_at?->format('Y/m/d · H:i') }}</time>
                                <div class="learning-note-entry__actions">
                                    <button type="button" class="learning-note-action" data-learning-note-edit disabled>ویرایش</button>
                                    <button type="button" class="learning-note-action learning-note-action--delete" data-learning-note-delete disabled>حذف</button>
                                </div>
                            </div>
                            <p data-learning-note-content>{{ $entry->content }}</p>
                        </article>
                    @endforeach
                </div>
                <p class="learning-notes-empty learning-muted" data-learning-notes-empty @if($notes->isNotEmpty()) hidden @endif>هنوز یادداشتی ثبت نکرده‌اید.</p>
                <template data-learning-note-template>
                    <article class="learning-note-entry" data-learning-note-id="">
                        <div class="learning-note-entry__head">
                            <time data-learning-note-date></time>
                            <div class="learning-note-entry__actions">
                                <button type="button" class="learning-note-action" data-learning-note-edit>ویرایش</button>
                                <button type="button" class="learning-note-action learning-note-action--delete" data-learning-note-delete>حذف</button>
                            </div>
                        </div>
                        <p data-learning-note-content></p>
                    </article>
                </template>
                <form method="POST" action="{{ route('learning.notes.store', $lesson, false) }}" data-learning-note-form data-note-url="{{ route('learning.notes.store', $lesson, false) }}">
                    @csrf
                    <label class="learning-note-compose-label" for="learningPersonalNote" data-learning-note-label>یادداشت جدید</label>
                    <textarea id="learningPersonalNote" name="content" rows="3" maxlength="12000" required placeholder="یادداشت خود را بنویسید…"></textarea>
                    <div class="learning-note-footer"><span data-learning-note-status role="status" aria-live="polite"></span><div class="learning-note-entry__actions"><button type="button" class="learning-button learning-button--quiet" data-learning-note-cancel hidden>انصراف</button><button class="learning-button learning-button--primary" type="submit" disabled>افزودن یادداشت</button></div></div>
                </form>
            </section>
            @endunless
            @if($isPreview)
                <section class="learning-info-card learning-admin-feedback" id="learning-feedback">
                    <div class="learning-section-heading"><h2>بازخورد کاربران</h2><span class="learning-private-label">{{ number_format($ratingCount) }} امتیاز · {{ $ratingAverage ?: '—' }} از ۵</span></div>
                    @forelse($feedback as $entry)
                        <article class="learning-feedback-entry">
                            <div><strong>{{ $entry->user?->name ?? 'کاربر' }}</strong><span dir="ltr" aria-label="{{ $entry->rating }} از ۵">{{ str_repeat('★', $entry->rating) }}{{ str_repeat('☆', 5 - $entry->rating) }}</span></div>
                            @if($entry->comment)<p>{{ $entry->comment }}</p>@else<small>بدون نظر متنی</small>@endif
                        </article>
                    @empty
                        <p class="learning-muted">هنوز بازخوردی ثبت نشده است.</p>
                    @endforelse
                    @if($feedback->hasPages())<div class="learning-pagination">{{ $feedback->fragment('learning-feedback')->links() }}</div>@endif
                </section>
            @endif
        </main>

        <aside class="learning-lesson-aside">
            @unless($isPreview)
            <section class="learning-rating-card">
                <span class="learning-eyebrow">بازخورد شما</span>
                <h2>این آموزش چقدر مفید بود؟</h2>
                <div class="learning-rating-summary"><strong>{{ $ratingAverage ?: '—' }}</strong><span>از ۵ · {{ number_format($ratingCount) }} امتیاز</span></div>
                <form method="POST" action="{{ route('learning.ratings.store', $lesson, false) }}" data-learning-rating-form data-rating-url="{{ route('learning.ratings.store', $lesson, false) }}">
                    @csrf
                    <input type="hidden" name="rating" value="{{ $rating?->rating ?? 0 }}" data-learning-rating-value>
                    <div class="learning-stars" role="group" aria-label="امتیاز از یک تا پنج">
                        @foreach(range(1,5) as $star)
                            <button type="button" data-learning-star="{{ $star }}" aria-label="{{ $star }} از ۵" aria-pressed="{{ (int) ($rating?->rating ?? 0) >= $star ? 'true' : 'false' }}">★</button>
                        @endforeach
                    </div>
                    <label class="visually-hidden" for="learningRatingComment">نظر اختیاری درباره آموزش</label>
                    <textarea id="learningRatingComment" name="comment" rows="3" maxlength="1000" placeholder="نظر کوتاه شما (اختیاری)">{{ $rating?->comment }}</textarea>
                    <p class="learning-feedback-hint">نظر شما برای مدیران آموزش قابل مشاهده است.</p>
                    <button class="learning-button learning-button--primary learning-button--block" type="submit" disabled>ثبت امتیاز</button>
                    <div class="learning-form-status" data-learning-rating-status role="status" aria-live="polite">{{ $rating ? 'بازخورد شما ثبت شده است.' : '' }}</div>
                </form>
            </section>

            <section class="learning-progress-card">
                <div class="learning-progress-card__top"><strong>پیشرفت شما</strong><span>{{ $progress?->progress_percent ?? 0 }}٪</span></div>
                <div class="learning-progress-track"><span style="width: {{ $progress?->progress_percent ?? 0 }}%"></span></div>
                <p>{{ $progress?->completed_at ? 'این آموزش را با موفقیت به پایان رسانده‌اید.' : 'میزان مشاهده و آخرین موقعیت شما به‌صورت خودکار ذخیره می‌شود.' }}</p>
            </section>

            @endunless
            <a class="learning-next-link" href="{{ $courseUrl }}"><span>←</span><span><strong>بازگشت به فهرست دوره</strong><small>مشاهده همه آموزش‌های این عنوان</small></span></a>
        </aside>
    </div>
</div>
@endsection

@push('styles')
@if($videoUrl && ($mediaHost = parse_url($videoUrl, PHP_URL_HOST)))
    @php($mediaOrigin = parse_url($videoUrl, PHP_URL_SCHEME).'://'.$mediaHost.(parse_url($videoUrl, PHP_URL_PORT) ? ':'.parse_url($videoUrl, PHP_URL_PORT) : ''))
    <link rel="preconnect" href="{{ $mediaOrigin }}">
@endif
<link rel="stylesheet" href="{{ asset('css/learning.css') }}?v={{ filemtime(public_path('css/learning.css')) }}">
@endpush

@push('scripts')
<script src="{{ asset('js/learning.js') }}?v={{ filemtime(public_path('js/learning.js')) }}"></script>
@endpush
