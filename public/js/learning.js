(() => {
    'use strict';

    const csrfToken = () => document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || document.querySelector('input[name="_token"]')?.value || '';
    const jsonHeaders = () => ({
        'Accept': 'application/json',
        'Content-Type': 'application/json',
        'X-CSRF-TOKEN': csrfToken(),
        'X-Requested-With': 'XMLHttpRequest',
    });

    const readJson = async (response, fallback) => {
        const type = response.headers.get('content-type') || '';
        if (!type.includes('json')) {
            throw new Error(response.redirected || response.status === 401 || response.status === 419
                ? 'نشست شما منقضی شده است. پس از ورود دوباره تلاش کنید.' : fallback);
        }
        const result = await response.json();
        if (!response.ok || result.ok !== true) {
            throw new Error(Object.values(result.errors || {}).flat()[0] || result.message || fallback);
        }
        return result;
    };

    const showStatus = (root, message, isError = false) => {
        const target = root.querySelector('[data-learning-video-feedback]');
        if (!target) return;
        target.textContent = message;
        target.dataset.state = isError ? 'error' : 'success';
    };

    const sendProgress = async (root, video) => {
        const url = root.dataset.progressUrl;
        if (!url || !Number.isFinite(video.currentTime)) return;
        const position = Math.max(0, Math.floor(video.currentTime));
        const duration = Number.isFinite(video.duration) && video.duration > 0
            ? Math.floor(video.duration)
            : Number(root.dataset.duration || 0);
        try {
            await fetch(url, {
                method: 'POST',
                headers: jsonHeaders(),
                credentials: 'same-origin',
                keepalive: true,
                body: JSON.stringify({ position, duration: duration > 0 ? duration : null }),
            });
        } catch (error) {
            // Playback remains available even when a progress update cannot be saved.
        }
    };

    const initPlayer = (root) => {
        const video = root.querySelector('[data-learning-video]');
        if (!video || root.dataset.learningPlayerBound === '1') return;
        root.dataset.learningPlayerBound = '1';
        // Keep browser-native controls from the first HTML paint. No CDN or custom element is required.
        video.controls = true;
        const retry = root.querySelector('[data-learning-retry]');
        let playRequested = false;
        let playbackStarted = !video.paused && video.readyState >= 2;
        let restoreAt = null;
        let loadingTimer;
        const clearLoading = () => { window.clearTimeout(loadingTimer); loadingTimer = null; };
        const loading = () => {
            clearLoading();
            if (!playRequested) return;
            loadingTimer = window.setTimeout(() => showStatus(root, 'در حال آماده‌سازی ویدئو…'), 350);
        };
        const ready = () => { clearLoading(); showStatus(root, ''); if (retry) retry.hidden = true; };
        video.addEventListener('play', () => { playRequested = true; if (video.readyState < 3) loading(); });
        video.addEventListener('waiting', loading);
        video.addEventListener('stalled', loading);
        video.addEventListener('canplay', ready);
        video.addEventListener('playing', () => { playbackStarted = true; ready(); });
        video.addEventListener('pause', () => { playRequested = false; clearLoading(); });
        const fallbackSrc = video.dataset.learningFallbackSrc;
        let usingFallback = !!fallbackSrc && (video.getAttribute?.('src') === fallbackSrc || video.src === fallbackSrc);
        const switchToFallback = () => {
            if (!fallbackSrc || usingFallback) return false;
            usingFallback = true;
            restoreAt = playbackStarted && Number.isFinite(video.currentTime) ? video.currentTime : restoreAt;
            playbackStarted = false;
            const shouldPlay = playRequested || !video.paused;
            if (retry) retry.hidden = true;
            showStatus(root, 'در حال اتصال مجدد به ویدئو…');
            video.src = fallbackSrc;
            video.load();
            if (shouldPlay) video.play().catch(() => {});
            return true;
        };
        const reportMediaError = () => {
            clearLoading();
            if (switchToFallback()) return;
            const code = video.error?.code;
            const message = code === 3 || code === 4
                ? 'پخش ویدئو ممکن نیست؛ فرمت یا کدک فایل، یا پاسخ فضای ذخیره‌سازی را بررسی کنید. نسخه دانلودی را امتحان کنید.'
                : 'دریافت ویدئو انجام نشد. اتصال اینترنت را بررسی و دوباره تلاش کنید.';
            showStatus(root, message, true);
            if (retry) retry.hidden = false;
        };
        video.addEventListener('error', reportMediaError);
        retry?.addEventListener('click', () => {
            restoreAt = playbackStarted && Number.isFinite(video.currentTime) ? video.currentTime : restoreAt;
            playbackStarted = false;
            playRequested = true;
            if (fallbackSrc) {
                usingFallback = true;
                video.src = fallbackSrc;
            }
            video.load();
            loading();
            video.play().catch(() => { /* native controls and the error event remain available */ });
        });

        const resumeAt = Math.max(0, Number(root.dataset.resumeAt || 0));
        const rateSelect = root.querySelector('[data-learning-rate]');
        const resumeHint = root.querySelector('[data-learning-resume-hint]');
        let lastProgressSentAt = 0;
        let progressBusy = false;

        const persistProgress = async () => {
            if (progressBusy || !playbackStarted || video.readyState < 1) return;
            progressBusy = true;
            await sendProgress(root, video);
            progressBusy = false;
            lastProgressSentAt = Date.now();
        };

        const applyVideoMetadata = () => {
            const desiredPosition = restoreAt ?? resumeAt;
            restoreAt = null;
            if (desiredPosition > 0 && (!video.duration || desiredPosition < video.duration - 4)) {
                try {
                    video.currentTime = desiredPosition;
                    if (resumeHint) {
                        resumeHint.hidden = false;
                        window.setTimeout(() => { resumeHint.hidden = true; }, 3500);
                    }
                } catch (error) {
                    // Some media sources do not allow seeking until enough metadata is available.
                }
            }
            if (rateSelect) {
                const rate = Number(rateSelect.value || 1);
                if ([0.5, 0.75, 1, 1.25, 1.5, 1.75, 2].includes(rate)) video.playbackRate = rate;
            }
            if (root.dataset.autoplay === '1' && !playRequested) {
                video.play().catch(() => showStatus(root, 'برای شروع پخش، دکمه پخش را انتخاب کنید.'));
            }
        };
        if (video.readyState >= 1) applyVideoMetadata();
        video.addEventListener('loadedmetadata', applyVideoMetadata);
        if (video.error) reportMediaError();

        video.addEventListener('timeupdate', () => {
            if (Date.now() - lastProgressSentAt > 15000) persistProgress();
        });
        video.addEventListener('pause', () => persistProgress());
        video.addEventListener('ended', () => persistProgress());
        window.addEventListener('pagehide', () => persistProgress());

        if (rateSelect) {
            rateSelect.addEventListener('change', () => {
                const rate = Number(rateSelect.value);
                if ([0.5, 0.75, 1, 1.25, 1.5, 1.75, 2].includes(rate)) video.playbackRate = rate;
            });
        }

        root.querySelectorAll('[data-learning-seek]').forEach((button) => {
            button.addEventListener('click', () => {
                const delta = Number(button.dataset.learningSeek || 0);
                if (!Number.isFinite(delta) || video.readyState < 1) return;
                const upperBound = Number.isFinite(video.duration) ? video.duration : Number.MAX_SAFE_INTEGER;
                video.currentTime = Math.max(0, Math.min(upperBound, (video.currentTime || 0) + delta));
                persistProgress();
            });
        });

    };

    const initLessonPreferences = (root) => {
        const panel = root.querySelector('[data-learning-lesson-preferences]');
        if (!panel || !panel.dataset.preferencesUrl || panel.dataset.learningBound === '1') return;
        panel.dataset.learningBound = '1';
        const status = panel.querySelector('[data-learning-lesson-preferences-status]');
        const video = root.querySelector('[data-learning-video]');
        const inputs = Array.from(panel.querySelectorAll('input[name], select[name]'));
        const valueOf = input => input.type === 'checkbox' ? input.checked : Number(input.value);
        const confirmed = new Map(inputs.map(input => [input.name, valueOf(input)]));
        const pending = new Map();
        let saving = false;
        const statusText = (text, state) => {
            if (status) { status.textContent = text; status.dataset.state = state; }
        };
        let miniPopup = null;
        let miniNeedsNavigation = false;
        let pipRequestVersion = 0;
        let modeMessage = '';
        const modeError = message => {
            modeMessage = message;
            statusText(message, 'error');
            showStatus(root, message, true);
        };
        const closeMini = () => {
            if (miniPopup && !miniPopup.closed) miniPopup.close();
            miniPopup = null;
            miniNeedsNavigation = false;
        };
        // Reserve the popup during the actual user gesture; opening after fetch
        // would be blocked by many browsers. Navigate only after the server saves.
        const reserveMini = () => {
            if (!video || !root.dataset.miniPlayerUrl) return;
            closeMini();
            try {
                miniPopup = window.open('about:blank', '_blank', 'popup=yes,width=560,height=360,resizable=yes,scrollbars=no');
            } catch (_) { miniPopup = null; }
            if (!miniPopup) {
                modeError('مرورگر پنجره کوچک را مسدود کرد. پس از دادن اجازه، گزینه را خاموش و روشن کنید.');
                return;
            }
            miniNeedsNavigation = true;
            try {
                miniPopup.document.title = 'پنجره کوچک آموزش';
                miniPopup.document.body.textContent = 'در حال آماده‌سازی ویدئو…';
            } catch (_) { /* Browser may restrict access to the reserved window. */ }
        };
        const startMini = () => {
            if (!miniNeedsNavigation || !miniPopup) return;
            miniNeedsNavigation = false;
            if (miniPopup.closed) { miniPopup = null; return; }
            try {
                const url = new URL(root.dataset.miniPlayerUrl, window.location.origin);
                url.searchParams.set('at', String(Math.floor(video.currentTime || 0)));
                miniPopup.location.replace(url.toString());
                sendProgress(root, video);
                video.pause();
                miniPopup.focus();
            } catch (_) {
                closeMini();
                modeError('باز شدن پنجره کوچک انجام نشد؛ گزینه را خاموش و روشن کنید.');
            }
        };
        const exitPip = async () => {
            if (!video) return;
            try {
                if (document.pictureInPictureElement === video) await document.exitPictureInPicture();
                else if (video.webkitPresentationMode === 'picture-in-picture') video.webkitSetPresentationMode('inline');
            } catch (_) { /* Browser may already have closed the window. */ }
        };
        const changePip = async enabled => {
            if (!video) return;
            const version = ++pipRequestVersion;
            video.toggleAttribute('disablepictureinpicture', !enabled);
            if (!enabled) { await exitPip(); return; }
            // Call the browser API before any await/network request, while user activation is valid.
            try {
                if (document.pictureInPictureElement === video || video.webkitPresentationMode === 'picture-in-picture') return;
                if (document.pictureInPictureEnabled && typeof video.requestPictureInPicture === 'function') {
                    await video.requestPictureInPicture();
                } else if (typeof video.webkitSetPresentationMode === 'function') {
                    video.webkitSetPresentationMode('picture-in-picture');
                } else {
                    modeError('باز کردن خودکار تصویر در تصویر در این مرورگر پشتیبانی نمی‌شود؛ از پنجره کوچک استفاده کنید.');
                }
                if (version !== pipRequestVersion && !inputs.find(input => input.name === 'pip_enabled')?.checked) await exitPip();
            } catch (_) {
                if (version === pipRequestVersion) modeError('تصویر در تصویر باز نشد. ابتدا ویدئو را پخش و گزینه را خاموش و روشن کنید.');
            }
        };
        const applyConfirmed = (name, value) => {
            if (name === 'mini_player_enabled' && !value) closeMini();
            if (name === 'pip_enabled' && video) {
                video.toggleAttribute('disablepictureinpicture', !value);
                if (!value) { ++pipRequestVersion; void exitPip(); }
            }
            if (name === 'playback_rate' && video) video.playbackRate = Number(value);
        };
        const writeInput = (input, value) => {
            if (input.type === 'checkbox') input.checked = Boolean(value);
            else input.value = String(value);
        };
        const flush = async () => {
            if (saving || !pending.size) return;
            saving = true;
            statusText('در حال ذخیره…', 'pending');
            let errorMessage = '';
            // Serialize writes. Coalesce rapid changes to the same field; never overwrite unrelated settings.
            while (pending.size) {
                const [name, value] = pending.entries().next().value;
                pending.delete(name);
                const input = inputs.find(item => item.name === name);
                try {
                    const response = await fetch(panel.dataset.preferencesUrl, {
                        method: 'PUT', headers: jsonHeaders(), credentials: 'same-origin', keepalive: true,
                        body: JSON.stringify({ [name]: value }),
                    });
                    const result = await readJson(response, 'ذخیره تنظیمات انجام نشد.');
                    const saved = result[name];
                    confirmed.set(name, saved);
                    // Do not revert a newer unsaved selection when an older request returns.
                    if (!pending.has(name)) {
                        writeInput(input, saved);
                        applyConfirmed(name, saved);
                        if (name === 'mini_player_enabled' && saved) startMini();
                    }
                } catch (error) {
                    errorMessage = error.message || 'ذخیره نشد؛ دوباره تلاش کنید.';
                    if (!pending.has(name)) {
                        if (name === 'mini_player_enabled' && miniNeedsNavigation) closeMini();
                        const previous = confirmed.get(name);
                        writeInput(input, previous);
                        applyConfirmed(name, previous);
                    }
                }
            }
            saving = false;
            statusText(errorMessage || modeMessage || 'ذخیره شد.', (errorMessage || modeMessage) ? 'error' : 'success');
        };
        inputs.forEach(input => {
            input.addEventListener('change', () => {
                const value = valueOf(input);
                modeMessage = '';
                if (input.name === 'mini_player_enabled') {
                    if (value) reserveMini();
                    else closeMini();
                }
                if (input.name === 'pip_enabled') void changePip(value);
                pending.set(input.name, value);
                // Speed takes effect immediately; failed writes restore the confirmed speed.
                if (input.name === 'playback_rate' && video) video.playbackRate = valueOf(input);
                flush();
            });
            input.disabled = false;
        });
    };

    const initSettingsDismissal = () => {
        document.querySelectorAll('.learning-video-settings').forEach(menu => {
            if (menu.dataset.learningDismissBound === '1') return;
            menu.dataset.learningDismissBound = '1';
            document.addEventListener('click', event => {
                if (menu.open && !menu.contains(event.target)) menu.open = false;
            }, true);
            document.addEventListener('keydown', event => {
                if (menu.open && event.key === 'Escape') {
                    menu.open = false;
                    menu.querySelector('summary')?.focus();
                }
            });
        });
    };

    const initConfirmForms = () => {
        document.querySelectorAll('form[data-learning-confirm]').forEach((form) => {
            if (form.dataset.learningConfirmBound === '1') return;
            form.dataset.learningConfirmBound = '1';
            form.addEventListener('submit', async (event) => {
                event.preventDefault();
                event.stopImmediatePropagation();
                if (form.dataset.learningConfirmBusy === '1') return;
                form.dataset.learningConfirmBusy = '1';
                const title = form.dataset.confirmTitle || 'تأیید عملیات';
                const text = form.dataset.confirmText || 'آیا از انجام این عملیات مطمئن هستید؟';
                const nativeConfirm = () => window.confirm(`${title}\n${text}`);
                let confirmed = false;
                try {
                    if (typeof window.Swal?.fire === 'function') {
                        try {
                            const result = await window.Swal.fire({
                                title, text, icon: 'warning', showCancelButton: true,
                                confirmButtonText: 'حذف', cancelButtonText: 'انصراف',
                            });
                            confirmed = result?.isConfirmed === true || (result?.isConfirmed === undefined && result?.value === true);
                        } catch (_) {
                            confirmed = nativeConfirm();
                        }
                    } else {
                        confirmed = nativeConfirm();
                    }
                    if (!confirmed) return;
                    form.querySelectorAll('button[type="submit"]').forEach(button => { button.disabled = true; });
                    // Native submission sends the existing CSRF and _method inputs once,
                    // without dispatching a second cancellable submit event.
                    HTMLFormElement.prototype.submit.call(form);
                } catch (error) {
                    confirmed = false;
                    form.querySelectorAll('button[type="submit"]').forEach(button => { button.disabled = false; });
                    window.alert?.('ارسال درخواست حذف انجام نشد؛ دوباره تلاش کنید.');
                } finally {
                    if (!confirmed) delete form.dataset.learningConfirmBusy;
                }
            }, true);
        });
    };

    const initRelatedList = () => {
        const button = document.querySelector('[data-learning-related-toggle]');
        const panel = document.querySelector('[data-learning-related-panel]');
        if (!button || !panel || button.dataset.learningBound === '1') return;
        button.dataset.learningBound = '1';
        button.addEventListener('click', () => {
            const open = button.getAttribute('aria-expanded') === 'true';
            button.setAttribute('aria-expanded', open ? 'false' : 'true');
            panel.hidden = open;
        });
    };

    const initNoteForm = () => {
        const form = document.querySelector('[data-learning-note-form]');
        if (!form || form.dataset.learningBound === '1') return;
        const button = form.querySelector('button[type="submit"]');
        const status = form.querySelector('[data-learning-note-status]');
        const field = form.querySelector('textarea[name="content"]');
        const label = form.querySelector('[data-learning-note-label]');
        const cancel = form.querySelector('[data-learning-note-cancel]');
        const list = document.querySelector('[data-learning-notes-list]');
        const empty = document.querySelector('[data-learning-notes-empty]');
        const template = document.querySelector('[data-learning-note-template]');
        if (!button || !status || !field || !label || !cancel || !list || !empty || !template || !form.dataset.noteUrl) return;
        form.dataset.learningBound = '1';
        let editing = null;
        let busy = false;
        const say = (message, state) => { status.textContent = message; status.dataset.state = state; };
        const entries = () => Array.from(list.querySelectorAll('[data-learning-note-id]'));
        const updateEmpty = () => { empty.hidden = entries().length > 0; };
        const setBusy = value => {
            busy = value;
            button.disabled = value;
            field.readOnly = value;
            cancel.disabled = value;
            list.querySelectorAll('button').forEach(action => { action.disabled = value; });
        };
        const resetComposer = () => {
            editing = null;
            field.value = '';
            label.textContent = 'یادداشت جدید';
            button.textContent = 'افزودن یادداشت';
            cancel.hidden = true;
        };
        const upsertNote = note => {
            let entry = entries().find(item => item.dataset.learningNoteId === String(note.id));
            if (!entry) entry = template.content.firstElementChild.cloneNode(true);
            entry.dataset.learningNoteId = String(note.id);
            // Use textContent to render user notes as plain text, never HTML.
            entry.querySelector('[data-learning-note-content]').textContent = note.content;
            entry.querySelector('[data-learning-note-date]').textContent = note.updated_at || '';
            list.prepend(entry);
            updateEmpty();
        };
        cancel.addEventListener('click', () => { if (!busy) { resetComposer(); say('', ''); } });
        list.addEventListener('click', async event => {
            const action = event.target.closest('button[data-learning-note-edit], button[data-learning-note-delete]');
            if (!action || busy) return;
            const entry = action.closest('[data-learning-note-id]');
            const id = entry?.dataset.learningNoteId;
            if (!id || !/^\d+$/.test(id)) return;
            if (action.hasAttribute('data-learning-note-edit')) {
                if (editing === id) return;
                if (field.value.trim() && !window.confirm('تغییرات ذخیره‌نشده کنار گذاشته شود؟')) return;
                editing = id;
                field.value = entry.querySelector('[data-learning-note-content]').textContent;
                label.textContent = 'ویرایش یادداشت';
                button.textContent = 'ذخیره تغییرات';
                cancel.hidden = false;
                say('', '');
                field.focus();
                return;
            }
            if (!window.confirm('این یادداشت حذف شود؟')) return;
            setBusy(true);
            say('در حال حذف…', 'pending');
            try {
                const response = await fetch(`${form.dataset.noteUrl}/${id}`, {
                    method: 'DELETE', headers: jsonHeaders(), credentials: 'same-origin',
                });
                await readJson(response, 'حذف یادداشت انجام نشد.');
                entry.remove();
                if (editing === id) resetComposer();
                updateEmpty();
                say('یادداشت حذف شد.', 'success');
            } catch (error) {
                say(error.message || 'حذف یادداشت انجام نشد.', 'error');
            } finally { setBusy(false); }
        });
        form.addEventListener('submit', async event => {
            event.preventDefault();
            event.stopImmediatePropagation();
            if (busy) return;
            const content = field.value.trim();
            if (!content) { say('متن یادداشت را وارد کنید.', 'error'); return; }
            const id = editing;
            setBusy(true);
            say('در حال ذخیره…', 'pending');
            try {
                const response = await fetch(id ? `${form.dataset.noteUrl}/${id}` : form.dataset.noteUrl, {
                    method: id ? 'PUT' : 'POST', headers: jsonHeaders(), credentials: 'same-origin',
                    body: JSON.stringify({ content }),
                });
                const result = await readJson(response, 'ذخیره یادداشت انجام نشد. دوباره تلاش کنید.');
                upsertNote(result.note);
                resetComposer();
                say('ذخیره شد.', 'success');
            } catch (error) {
                say(error.message || 'ارتباط با سرور برقرار نشد.', 'error');
            } finally { setBusy(false); }
        }, true);
        setBusy(false);
        updateEmpty();
    };

    const initRatingForm = () => {
        const form = document.querySelector('[data-learning-rating-form]');
        if (!form || form.dataset.learningBound === '1') return;
        const value = form.querySelector('[data-learning-rating-value]');
        const status = form.querySelector('[data-learning-rating-status]');
        const button = form.querySelector('button[type="submit"]');
        const comment = form.querySelector('[name="comment"]');
        if (!value || !status || !button || !comment || !form.dataset.ratingUrl) return;
        form.dataset.learningBound = '1';
        const stars = [...form.querySelectorAll('[data-learning-star]')];
        const paint = (selected) => stars.forEach((star) => {
            const active = Number(star.dataset.learningStar) <= selected;
            star.classList.toggle('is-selected', active);
            star.setAttribute('aria-pressed', active ? 'true' : 'false');
        });
        paint(Number(value.value || 0));
        stars.forEach((star) => star.addEventListener('click', () => {
            value.value = star.dataset.learningStar;
            paint(Number(value.value));
        }));
        form.addEventListener('submit', async (event) => {
            event.preventDefault();
            event.stopImmediatePropagation();
            if (button.disabled) return;
            const rating = Number(value.value || 0);
            if (!Number.isInteger(rating) || rating < 1 || rating > 5) {
                status.dataset.state = 'error';
                status.textContent = 'لطفاً ابتدا امتیاز خود را انتخاب کنید.';
                return;
            }
            const submittedComment = comment.value;
            button.disabled = true;
            status.dataset.state = 'pending';
            status.textContent = 'در حال ثبت…';
            try {
                const response = await fetch(form.dataset.ratingUrl, {
                    method: 'POST', headers: jsonHeaders(), credentials: 'same-origin',
                    body: JSON.stringify({ rating, comment: submittedComment }),
                });
                const result = await readJson(response, 'ثبت امتیاز انجام نشد. دوباره تلاش کنید.');
                status.dataset.state = 'success';
                status.textContent = Number(value.value) !== rating || comment.value !== submittedComment
                    ? 'نسخه قبلی ثبت شد؛ تغییرات جدید را ثبت کنید.' : 'بازخورد شما ثبت شد.';
                const summary = form.closest('.learning-rating-card')?.querySelector('.learning-rating-summary span');
                if (summary) summary.textContent = `از ۵ · ${result.count} امتیاز`;
                const average = form.closest('.learning-rating-card')?.querySelector('.learning-rating-summary strong');
                if (average) average.textContent = result.average;
            } catch (error) {
                status.dataset.state = 'error';
                status.textContent = error.message || 'ارتباط با سرور برقرار نشد.';
            } finally {
                button.disabled = false;
            }
        }, true);
        button.disabled = false;
    };

    const initialize = () => {
        // Forms are bound independently and first, so even a player failure cannot trigger navigation.
        initNoteForm();
        initRatingForm();
        initConfirmForms();
        initRelatedList();
        initSettingsDismissal();
        document.querySelectorAll('[data-learning-player]').forEach(root => {
            initLessonPreferences(root);
            initPlayer(root);
        });
    };
    // Learning's local script is at the end of its pages. Initialize immediately rather than
    // waiting for unrelated deferred scripts; also support the script being added after DOM ready.
    if (document.readyState !== 'loading' || document.querySelector('[data-learning-player]')) initialize();
    else document.addEventListener('DOMContentLoaded', initialize, { once: true });
})();
