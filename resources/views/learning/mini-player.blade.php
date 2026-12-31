<!doctype html>
<html lang="fa" dir="rtl">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>{{ $lesson->title }} · پنجره کوچک آموزش</title>
    <link rel="stylesheet" href="{{ asset('css/Vazirmatn.css') }}">
    <link rel="stylesheet" href="{{ asset('css/learning.css') }}?v={{ filemtime(public_path('css/learning.css')) }}">
</head>
<body class="learning-mini-body">
    <main class="learning-mini-shell" data-learning-player
          data-progress-url="{{ route('learning.progress.update', $lesson) }}"
          data-resume-at="{{ $resumeAt }}"
          data-duration="{{ $lesson->duration_seconds ?? $progress?->duration_seconds ?? 0 }}"
          data-autoplay="1">
        <header class="learning-mini-header">
            <div><small>{{ $lesson->course->title }}</small><strong>{{ $lesson->title }}</strong></div>
            <a href="{{ route('learning.lesson', $lesson->slug) }}" target="_blank" rel="noopener" title="باز کردن صفحه آموزش">↗</a>
        </header>
        <video class="learning-native-video learning-native-video--mini" src="{{ $videoUrl }}" controls playsinline preload="metadata"
               poster="{{ asset('images/learning-poster.jpg') }}" data-learning-video
                               data-learning-fallback-src="{{ route('learning.media.stream', $lesson->videoMedia, false) }}"
               @unless($lessonPreferences->pip_enabled) disablepictureinpicture @endunless></video>
        <div class="learning-mini-toolbar">
            <details class="learning-video-settings learning-video-settings--mini">
                <summary class="learning-tool-button learning-icon-button" aria-label="تنظیمات ویدئو" title="تنظیمات ویدئو"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" aria-hidden="true"><circle cx="12" cy="12" r="3"/><path d="M12 2v3m0 14v3M2 12h3m14 0h3M4.9 4.9 7 7m10 10 2.1 2.1M4.9 19.1 7 17M17 7l2.1-2.1"/><circle cx="12" cy="12" r="7"/></svg></summary>
                <div class="learning-video-settings__panel" data-learning-lesson-preferences data-preferences-url="{{ route('learning.lesson-preferences.update', $lesson, false) }}">
                    <label class="learning-video-settings__option"><span><b>سرعت پخش</b></span><select name="playback_rate" data-learning-rate aria-label="سرعت پخش" disabled>
                        @foreach([0.5, 0.75, 1, 1.25, 1.5, 1.75, 2] as $rate)
                            <option value="{{ $rate }}" @selected((float) ($lessonPreferences->playback_rate ?? 1) === (float) $rate)>{{ $rate }}×</option>
                        @endforeach
                    </select></label>
                    <div class="learning-video-settings__row">
                        <label class="learning-video-settings__option"><span><b>تصویر در تصویر</b></span><input type="checkbox" name="pip_enabled" value="1" @checked($lessonPreferences->pip_enabled) disabled></label>
                    </div>
                    <span class="learning-settings-status" data-learning-lesson-preferences-status role="status" aria-live="polite"></span>
                </div>
            </details>
            <span class="learning-mini-status" data-learning-video-feedback role="status" aria-live="polite"></span><button type="button" class="learning-tool-button" data-learning-retry hidden>تلاش دوباره</button>
        </div>
    </main>
    <script src="{{ asset('js/learning.js') }}?v={{ filemtime(public_path('js/learning.js')) }}"></script>
</body>
</html>
