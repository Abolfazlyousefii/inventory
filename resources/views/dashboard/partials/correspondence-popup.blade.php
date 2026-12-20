@if($popup['items']->isNotEmpty())
    @php($hasPayments = $popup['paymentCount'] > 0)
    <a class="correspondence-entry" id="dashboardCorrespondenceTrigger" href="{{ route('correspondence.index', ['box' => 'search', 'attention' => 1]) }}">
        <span class="correspondence-entry__icon" aria-hidden="true">
            <svg viewBox="0 0 24 24" fill="none" width="22" height="22"><rect x="3" y="5" width="18" height="14" rx="3" stroke="currentColor" stroke-width="1.7"/><path d="m4 7 8 6 8-6" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"/></svg>
        </span>
        <span class="correspondence-entry__text"><strong>مکاتبات خوانده‌نشده</strong><small>{{ number_format($popup['count']) }} {{ $hasPayments ? 'مورد' : 'نامه' }} نیازمند مشاهده</small></span>
        <span class="correspondence-entry__action">مشاهده <span aria-hidden="true">←</span></span>
    </a>

    <dialog class="correspondence-popup" id="dashboardCorrespondencePopup" dir="rtl"
            aria-labelledby="dashboardCorrespondenceTitle" data-correspondence-auto-open="{{ $popup['autoOpen'] ? '1' : '0' }}">
        <header class="correspondence-popup__header">
            <span class="correspondence-popup__icon" aria-hidden="true">
                <svg viewBox="0 0 24 24" fill="none" width="25" height="25"><rect x="3" y="5" width="18" height="14" rx="3" stroke="currentColor" stroke-width="1.7"/><path d="m4 7 8 6 8-6" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"/></svg>
                <span></span>
            </span>
            <button type="button" class="correspondence-popup__close" data-correspondence-dismiss aria-label="بستن" autofocus>
                <svg viewBox="0 0 24 24" fill="none" width="20" height="20" aria-hidden="true"><path d="m6 6 12 12M18 6 6 18" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"/></svg>
            </button>
        </header>
        <div class="correspondence-popup__intro">
            <span>مکاتبات اداری</span>
            <h2 id="dashboardCorrespondenceTitle">{{ $popup['count'] === 1 ? 'یک' : number_format($popup['count']) }} {{ $hasPayments ? 'مورد' : 'نامه' }} نیازمند مشاهده دارید</h2>
            <p>برای مشاهده جزئیات، مورد دلخواه را انتخاب کنید. تا زمان مشاهده، یادآوری روزانه ادامه دارد.</p>
        </div>
        <div class="correspondence-popup__list">
            @foreach($popup['items'] as $notice)
                @if($notice instanceof \App\Models\PersonnelEntry)
                    <a class="correspondence-popup__item" href="{{ route(\App\Models\PersonnelEntry::inboxRoutePrefix($notice->kind).'.show', ['entry'=>$notice->id, 'mailbox'=>['box'=>'search','attention'=>1]], false) }}">
                        <span class="correspondence-popup__item-main">
                            <span class="correspondence-popup__meta">
                                <span class="correspondence-popup__event">{{ $notice->label() }}</span>
                                <time datetime="{{ $notice->updated_at?->toIso8601String() }}">{{ $notice->updated_at?->locale('fa')->diffForHumans() }}</time>
                            </span>
                            <strong>{{ \App\Services\Correspondence\MailboxPayments::LABELS[$notice->kind] }} · {{ $notice->user?->name }}</strong>
                            <span class="correspondence-popup__number">شماره درخواست <bdi>{{ $notice->id }}</bdi></span>
                        </span>
                        <span class="correspondence-popup__open">مشاهده درخواست <span aria-hidden="true">←</span></span>
                    </a>
                    @continue
                @endif
                <a class="correspondence-popup__item" href="{{ route('correspondence.show', $notice, false) }}">
                    <span class="correspondence-popup__item-main">
                        <span class="correspondence-popup__meta">
                            <span class="correspondence-popup__event">{{ $notice->notice_title ?: ($notice->relation_type === 'reply' ? 'پاسخ خوانده‌نشده' : 'نامه خوانده‌نشده') }}</span>
                            <time datetime="{{ ($notice->notice_created_at ?? $notice->sent_at)?->toIso8601String() }}">{{ ($notice->notice_created_at ?? $notice->sent_at)?->locale('fa')->diffForHumans() }}</time>
                        </span>
                        <strong>{{ $notice->subject }}</strong>
                        <span class="correspondence-popup__number">شماره نامه: <bdi>{{ $notice->number }}</bdi></span>
                    </span>
                    <span class="correspondence-popup__open">{{ $notice->relation_type === 'reply' ? 'مشاهده پاسخ' : 'مشاهده نامه' }} <span aria-hidden="true">←</span></span>
                </a>
            @endforeach
        </div>
        <footer class="correspondence-popup__footer">
            <button type="button" class="correspondence-popup__later" data-correspondence-dismiss>بعداً بررسی می‌کنم</button>
            @if($popup['hasMore'] || $popup['items']->count() > 1)
                <a class="correspondence-popup__all" href="{{ route('correspondence.index', ['box' => 'search', 'attention' => 1]) }}">{{ $hasPayments ? 'همه موارد نیازمند مشاهده' : 'همه نامه‌های نیازمند مشاهده' }} <span aria-hidden="true">←</span></a>
            @endif
        </footer>
    </dialog>

    @push('scripts')
        <script>
            (() => {
                const dialog = document.getElementById('dashboardCorrespondencePopup');
                const trigger = document.getElementById('dashboardCorrespondenceTrigger');
                if (!dialog || !trigger || typeof dialog.showModal !== 'function') return;

                const open = () => { if (!dialog.open) dialog.showModal(); };
                trigger.setAttribute('aria-haspopup', 'dialog');
                trigger.addEventListener('click', event => { event.preventDefault(); open(); });
                dialog.querySelectorAll('[data-correspondence-dismiss]').forEach(button => {
                    button.addEventListener('click', () => dialog.close());
                });
                dialog.addEventListener('close', () => trigger.focus({ preventScroll: true }));
                // No read mutation on close, Escape, or automatic display.
                if (dialog.dataset.correspondenceAutoOpen === '1') open();
                // A history restore can contain an already-opened/read notification.
                window.addEventListener('pageshow', event => { if (event.persisted) window.location.reload(); });
            })();
        </script>
    @endpush
@endif
