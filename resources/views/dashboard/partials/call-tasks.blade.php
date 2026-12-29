@push('styles')
    <link rel="stylesheet" href="{{ asset('css/dashboard-call-tasks.css') }}?v={{ filemtime(public_path('css/dashboard-call-tasks.css')) }}">
@endpush
@php
    $hasTasks = !empty($callTasks['open_count']) || !empty($callTasks['upcoming_count']) || !empty($callTasks['done_count']);
    $tomorrow = \App\Support\JalaliDate::date(today()->addDay());
@endphp
<section id="wp-call-tasks" class="wp-tasks" aria-labelledby="wp-tasks-heading"
         data-today="{{ \App\Support\JalaliDate::date(today()) }}"
         data-list-url="{{ route('commercial.satisfaction.referrals.mine') }}"
         data-finish-url="{{ route('commercial.satisfaction.referrals.finish', ['referral' => '__id__']) }}"
         data-reschedule-url="{{ route('commercial.satisfaction.referrals.reschedule', ['referral' => '__id__']) }}"
         data-review-url="{{ route('commercial.sales-activity.index', ['tab' => 'leads', 'lead' => '__id__']) }}#sf-lead-__id__">
    <header>
        <h2 id="wp-tasks-heading">کارهای من</h2>
        <span data-empty @if($hasTasks) hidden @endif>فعلاً کاری برای پیگیری ندارید.</span>
        <span class="wp-task-counts" hidden></span>
        <div class="wp-tasks-filters" aria-label="وضعیت کارها" role="group" @unless($hasTasks) hidden @endunless>
            <button type="button" aria-pressed="true" data-open>باز <b>{{ $fa($callTasks['open_count']) }}</b></button>
            <button type="button" aria-pressed="false" data-upcoming>زمان‌بندی <b>{{ $fa($callTasks['upcoming_count'] ?? 0) }}</b></button>
            <button type="button" aria-pressed="false" data-closed>انجام‌شده <b>{{ $fa($callTasks['done_count']) }}</b></button>
        </div>
        <button type="button" class="wp-task-refresh" data-refresh aria-label="تازه‌سازی کارهای من">
            <svg aria-hidden="true" width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">
                <path d="M3 11a9 9 0 0 1 15-6l3 3m0-5v5h-5m5 5a9 9 0 0 1-15 6l-3-3m0 5v-5h5"/>
            </svg>
        </button>
    </header>
    <p data-message role="status" hidden></p>
    <div data-rows></div>
    <nav aria-label="صفحه‌های کارهای من" hidden>
        <button type="button" class="wp-button" data-previous>قبلی</button>
        <span aria-live="polite"></span>
        <button type="button" class="wp-button" data-next>بعدی</button>
    </nav>
    <template>
        <article class="wp-task">
            <div class="wp-task-line">
                <div class="wp-task-copy">
                    <strong data-summary></strong>
                    <div class="wp-task-caption">
                        <bdi data-contact></bdi>
                        <span class="wp-task-due" data-due></span>
                        <span class="wp-task-demo" data-demo hidden>دمو</span>
                    </div>
                </div>
                <a class="wp-task-trigger" data-review hidden>واگذاری</a>
                <button type="button" class="wp-task-trigger" data-task-toggle aria-expanded="false">بررسی</button>
            </div>
            <div class="wp-task-detail" hidden>
                <div class="wp-task-meta">
                    <div>
                        <span data-context></span>
                        <small data-date></small>
                    </div>
                    <a dir="ltr" data-phone hidden></a>
                </div>
                <details data-history hidden>
                    <summary>سوابق پیگیری <span></span></summary>
                    <ol></ol>
                </details>
                <div data-finished hidden>
                    <strong>نتیجهٔ پیگیری</strong>
                    <p></p>
                </div>
                <form>
                    <label><span data-note-title>نتیجهٔ پیگیری</span>
                        <textarea name="result" required maxlength="1500" rows="2" placeholder="چه اقدامی انجام شد؟"></textarea>
                    </label>
                    <div class="wp-task-schedule" hidden>
                        <label>تاریخ پیگیری بعدی
                            <input type="text" name="due_date" value="{{ $fa($tomorrow) }}" autocomplete="off"
                                   dir="ltr" maxlength="10" data-jdp data-jdp-only-date data-jdp-min-date="{{ $tomorrow }}" disabled>
                        </label>
                        <small>از فردا به بعد</small>
                    </div>
                    <div class="wp-task-actions">
                        <button class="wp-button wp-primary" type="submit">ثبت نتیجه و پایان کار</button>
                        <button class="wp-button" data-reschedule type="button" aria-expanded="false">تعیین پیگیری بعدی</button>
                    </div>
                </form>
            </div>
        </article>
    </template>
    <script type="application/json">{!! json_encode($callTasks, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE) !!}</script>
</section>
@push('scripts')
    <script src="{{ asset('js/dashboard-call-tasks.js') }}?v={{ filemtime(public_path('js/dashboard-call-tasks.js')) }}" defer></script>
@endpush
