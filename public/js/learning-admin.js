(() => {
    'use strict';

    const csrf = () => document.querySelector('meta[name="csrf-token"]')?.content || '';
    const sleep = (ms) => new Promise((resolve) => window.setTimeout(resolve, ms));
    const formatBytes = (bytes) => {
        if (!bytes) return '۰ بایت';
        const units = ['بایت', 'KB', 'MB', 'GB'];
        let value = bytes;
        let unit = 0;
        while (value >= 1024 && unit < units.length - 1) { value /= 1024; unit++; }
        return `${value.toFixed(unit > 0 ? 1 : 0)} ${units[unit]}`;
    };

    const responseError = (payload, fallback) => {
        const validation = Object.values(payload?.errors || {}).flat()[0];
        return validation || payload?.message || fallback;
    };

    const requestJson = async (url, method = 'GET', body = null) => {
        const headers = {
            'Accept': 'application/json',
            'X-CSRF-TOKEN': csrf(),
            'X-Requested-With': 'XMLHttpRequest',
        };
        if (body !== null) headers['Content-Type'] = 'application/json';

        const response = await fetch(url, {
            method,
            credentials: 'same-origin',
            headers,
            body: body === null ? undefined : JSON.stringify(body),
        });
        const payload = await response.json().catch(() => ({}));
        if (!response.ok) {
            const error = new Error(responseError(payload, `درخواست ناموفق بود (HTTP ${response.status}).`));
            error.status = response.status;
            throw error;
        }
        return payload;
    };

    // Check that the selected local file actually decodes a video frame before creating
    // a lesson or sending large chunks. This tests the admin browser, not every device.
    const validateVideoFile = (file) => new Promise((resolve, reject) => {
        const objectUrl = URL.createObjectURL(file);
        const probe = document.createElement('video');
        let settled = false;
        const finish = (error, duration = null) => {
            if (settled) return;
            settled = true;
            window.clearTimeout(timeout);
            probe.onloadeddata = null;
            probe.onerror = null;
            probe.removeAttribute('src');
            probe.load();
            URL.revokeObjectURL(objectUrl);
            if (error) reject(error); else resolve(duration);
        };
        const timeout = window.setTimeout(() => finish(new Error('بررسی قابلیت پخش ویدئو در زمان مجاز انجام نشد؛ دوباره تلاش کنید یا فایل دیگری انتخاب کنید.')), 20000);
        probe.preload = 'auto';
        probe.muted = true;
        probe.playsInline = true;
        probe.onloadeddata = () => {
            if (probe.videoWidth < 1 || probe.videoHeight < 1 || !Number.isFinite(probe.duration) || probe.duration <= 0) {
                finish(new Error('فایل انتخاب‌شده تصویر ویدئویی معتبر ندارد.'));
                return;
            }
            finish(null, Math.max(1, Math.floor(probe.duration)));
        };
        probe.onerror = () => finish(new Error('مرورگر قادر به پخش فایل انتخاب‌شده نیست. یک ویدئوی MP4 با کدک H.264 و صدای AAC انتخاب کنید یا آن را در مرورگر دیگری بررسی کنید.'));
        probe.src = objectUrl;
    });

    const endpoint = (template, mediaId) => String(template || '').replace('__MEDIA_ID__', String(mediaId));
    const sessionKey = (lessonId, file) => `learning-relay-v1:${lessonId}:${file.name}:${file.size}:${file.lastModified}`;

    const uploadPart = (url, blob, onProgress) => new Promise((resolve, reject) => {
        const target = new URL(url, window.location.href);
        if (target.origin !== window.location.origin) {
            reject(new Error('مسیر بارگذاری باید در همین سامانه باشد.'));
            return;
        }
        const xhr = new XMLHttpRequest();
        xhr.open('PUT', target.href, true);
        xhr.setRequestHeader('Accept', 'application/json');
        xhr.setRequestHeader('Content-Type', 'application/octet-stream');
        xhr.setRequestHeader('X-CSRF-TOKEN', csrf());
        xhr.setRequestHeader('X-Requested-With', 'XMLHttpRequest');
        xhr.timeout = 15 * 60 * 1000;
        const fail = (message, status = 0) => {
            const error = new Error(message);
            error.status = status;
            reject(error);
        };
        xhr.upload.addEventListener('progress', (event) => {
            if (event.lengthComputable) onProgress(event.loaded);
        });
        xhr.addEventListener('load', () => {
            let payload = {};
            try { payload = JSON.parse(xhr.responseText); } catch (_) { /* non-JSON server error */ }
            if (xhr.status >= 200 && xhr.status < 300 && payload.ok === true) return resolve();
            if (xhr.status === 413) return fail('حجم هر بخش از محدودیت درخواست سرور بیشتر است (HTTP 413). تنظیمات post_max_size و وب‌سرور را بررسی کنید.', 413);
            if (xhr.status === 419 || xhr.status === 401) return fail('نشست شما منقضی شده است؛ صفحه را تازه‌سازی و همان فایل را دوباره انتخاب کنید.', xhr.status);
            fail(responseError(payload, `ارسال بخش ناموفق بود (HTTP ${xhr.status}).`), xhr.status);
        });
        xhr.addEventListener('error', () => fail('ارتباط با سرور سامانه برقرار نشد. اتصال شبکه را بررسی کنید.'));
        xhr.addEventListener('timeout', () => fail('زمان ارسال بخش به سامانه تمام شد.'));
        xhr.addEventListener('abort', () => fail('بارگذاری لغو شد.'));
        xhr.send(blob);
    });

    const setUploadStatus = (box, message) => {
        const status = box.querySelector('[data-learning-upload-status]');
        if (status) status.textContent = message;
    };

    const setProgress = (box, percent, loaded, total) => {
        const progress = box.querySelector('[data-learning-upload-progress]');
        const bar = box.querySelector('[data-learning-upload-progress-bar]');
        if (progress) progress.hidden = false;
        if (bar) bar.style.width = `${Math.max(0, Math.min(100, percent))}%`;
        setUploadStatus(box, `بارگذاری ${percent}٪ · ${formatBytes(loaded)} از ${formatBytes(total)}`);
    };

    const resolveUploadSession = async (box, lessonId, file) => {
        const key = sessionKey(lessonId, file);
        const savedMediaId = (() => {
            try { return window.localStorage.getItem(key); } catch (_) { return null; }
        })();

        if (savedMediaId) {
            try {
                const status = await requestJson(endpoint(box.dataset.uploadStatusTemplate, savedMediaId));
                return { mediaId: savedMediaId, status, key };
            } catch (error) {
                if (![404, 410, 422].includes(error.status)) throw error;
                try { window.localStorage.removeItem(key); } catch (_) { /* storage may be disabled */ }
            }
        }

        const initiated = await requestJson(box.dataset.uploadInitiateUrl, 'POST', {
            file_name: file.name,
            mime_type: file.type || 'application/octet-stream',
            size_bytes: file.size,
        });
        const mediaId = String(initiated.media_id);
        try { window.localStorage.setItem(key, mediaId); } catch (_) { /* upload still works without resume storage */ }
        const status = await requestJson(endpoint(box.dataset.uploadStatusTemplate, mediaId));

        return { mediaId, status, key };
    };

    const uploadFile = async (box, file, lessonId, duration) => {
        const session = await resolveUploadSession(box, lessonId, file);
        const { mediaId, status, key } = session;
        const totalBytes = file.size;
        const partSize = Number(status.part_size_bytes);
        const partCount = Number(status.part_count);
        const completed = new Set((status.completed_parts || []).map(Number));
        let completedBytes = Number(status.uploaded_bytes || 0);
        const missing = Array.from({ length: partCount }, (_, index) => index + 1).filter((number) => !completed.has(number));
        const progressByPart = new Map();
        if (!Number.isSafeInteger(partSize) || partSize < 1 || partCount !== Math.ceil(totalBytes / partSize)) {
            throw new Error('اطلاعات جلسه بارگذاری با فایل انتخاب‌شده مطابقت ندارد.');
        }
        if (!box.dataset.uploadPartTemplate) throw new Error('مسیر بارگذاری جدید در دسترس نیست. صفحه را تازه‌سازی کنید.');
        let cursor = 0;
        let fatalError = null;

        const update = () => {
            const activeBytes = Array.from(progressByPart.values()).reduce((sum, value) => sum + value, 0);
            const loaded = Math.min(totalBytes, completedBytes + activeBytes);
            // Include in-flight browser bytes in visual progress, but keep below 100% until finalization.
            setProgress(box, Math.min(99, Math.floor((loaded / totalBytes) * 100)), loaded, totalBytes);
            if (activeBytes && loaded === totalBytes) setUploadStatus(box, 'در حال ثبت آخرین بخش در آروان…');
        };

        const uploadOne = async (partNumber) => {
            const start = (partNumber - 1) * partSize;
            const end = Math.min(totalBytes, start + partSize);
            const blob = file.slice(start, end);
            let lastError = null;

            const url = endpoint(box.dataset.uploadPartTemplate, mediaId).replace('__PART_NUMBER__', String(partNumber));
            for (let attempt = 0; attempt < 3; attempt++) {
                if (fatalError) return;
                try {
                    progressByPart.set(partNumber, 0);
                    update();
                    await uploadPart(url, blob, (loaded) => {
                        progressByPart.set(partNumber, loaded);
                        update();
                    });
                    progressByPart.delete(partNumber);
                    completedBytes += blob.size;
                    update();
                    return;
                } catch (error) {
                    lastError = error;
                    progressByPart.delete(partNumber);
                    update();
                    if (fatalError) return;
                    if (error.status >= 400 && error.status < 500 && ![408, 429].includes(error.status)) throw error;
                    if (attempt < 2) {
                        setUploadStatus(box, `بخش ${partNumber} ناموفق بود؛ تلاش مجدد ${attempt + 1} از 2…`);
                        await sleep(900 * (2 ** attempt));
                    }
                }
            }
            throw lastError || new Error('بارگذاری یکی از بخش‌ها ناموفق بود.');
        };

        const worker = async () => {
            while (!fatalError) {
                const index = cursor++;
                if (index >= missing.length) return;
                try { await uploadOne(missing[index]); }
                catch (error) { fatalError = fatalError || error; return; }
            }
        };

        if (missing.length) {
            setUploadStatus(box, `ادامه بارگذاری؛ ${completed.size} بخش قبلاً ذخیره شده است.`);
            await Promise.allSettled(Array.from({ length: Math.min(3, Math.max(1, Number(status.concurrency || 2)), missing.length) }, () => worker()));
            if (fatalError) throw fatalError;
        }

        setUploadStatus(box, 'همه بخش‌ها دریافت شد؛ در حال نهایی‌سازی ویدئو…');
        const finalized = await requestJson(endpoint(box.dataset.uploadCompleteTemplate, mediaId), 'POST', {
            duration_seconds: duration,
        });
        try { window.localStorage.removeItem(key); } catch (_) { /* storage may be disabled */ }
        const progress = box.querySelector('[data-learning-upload-progress]');
        const bar = box.querySelector('[data-learning-upload-progress-bar]');
        if (progress) progress.hidden = false;
        if (bar) bar.style.width = '100%';
        setUploadStatus(box, 'ویدئو با موفقیت ثبت شد.');
        return { duration, listUrl: finalized.list_url };
    };

    const payloadFromForm = (form) => {
        const data = new FormData(form);
        return {
            learning_course_id: data.get('learning_course_id'),
            title: data.get('title'),
            summary: data.get('summary') || null,
            description: data.get('description') || null,
            sort_order: data.get('sort_order') || 0,
        };
    };


    const payloadFromEditForm = (form) => {
        const data = new FormData(form);
        return {
            learning_course_id: data.get('learning_course_id'),
            title: data.get('title'),
            summary: data.get('summary') || null,
            description: data.get('description') || null,
            duration_seconds: data.get('duration_seconds') || null,
            sort_order: data.get('sort_order') || 0,
            is_published: data.get('is_published') === '1',
        };
    };

    const setUploadUrls = (box, urls) => {
        box.dataset.uploadInitiateUrl = urls.initiate;
        box.dataset.uploadStatusTemplate = urls.status_template;
        box.dataset.uploadPartsTemplate = urls.parts_template;
        box.dataset.uploadPartTemplate = urls.part_upload_template;
        box.dataset.uploadCompleteTemplate = urls.complete_template;
        box.dataset.uploadAbortTemplate = urls.abort_template;
    };

    const setBusy = (box, busy) => {
        box.querySelectorAll('[data-learning-video-file], [data-learning-select-file], [data-learning-upload-start]').forEach((control) => { control.disabled = busy; });
        const form = box.closest('[data-learning-lesson-form]');
        form?.querySelectorAll('button[type="submit"]').forEach((control) => { control.disabled = busy; });
    };

    document.addEventListener('DOMContentLoaded', () => {
        const filterForm = document.querySelector('[data-learning-video-filter]');
        const courseFilter = filterForm?.querySelector('select[name="course"]');
        if (filterForm && courseFilter) {
            const applyFilter = () => {
                const url = new URL(filterForm.action, window.location.href);
                url.search = '';
                if (courseFilter.value) url.searchParams.set('course', courseFilter.value);
                url.hash = 'learning-video-list';
                window.location.assign(url.href);
            };
            courseFilter.addEventListener('change', applyFilter);
            filterForm.addEventListener('submit', event => {
                event.preventDefault();
                applyFilter();
            });
        }

        document.querySelectorAll('[data-learning-video-upload]').forEach((box) => {
            const input = box.querySelector('[data-learning-video-file]');
            const selected = box.querySelector('[data-learning-upload-selected]');
            const start = box.querySelector('[data-learning-upload-start]');
            const choose = box.querySelector('[data-learning-select-file]');
            if (!input || !start || !choose) return;
            choose.addEventListener('click', () => { if (!choose.disabled) input.click(); });
            input.addEventListener('change', () => {
                const file = input.files?.[0] || null;
                if (selected) {
                    selected.hidden = !file;
                    selected.textContent = file ? `${file.name} · ${formatBytes(file.size)}` : '';
                }
                start.disabled = !file;
                start.textContent = box.hasAttribute('data-learning-upload-create') ? 'ایجاد و بارگذاری' : 'بارگذاری ویدئو';
                choose.textContent = file ? 'انتخاب ویدئوی دیگر' : 'انتخاب فایل ویدئو';
                const progress = box.querySelector('[data-learning-upload-progress]');
                const bar = box.querySelector('[data-learning-upload-progress-bar]');
                if (progress) progress.hidden = true;
                if (bar) bar.style.width = '0%';
                setUploadStatus(box, file ? 'آماده بارگذاری' : 'ویدئو انتخاب نشده است.');
            });
        });

        const createForm = document.querySelector('[data-learning-create-lesson]');
        if (createForm) {
            const box = createForm.querySelector('[data-learning-video-upload]');
            const input = box?.querySelector('[data-learning-video-file]');
            const submit = createForm.querySelector('[data-learning-upload-start]');
            let busy = false;
            createForm.addEventListener('submit', async (event) => {
                event.preventDefault();
                if (busy || !input?.files?.[0] || !createForm.reportValidity()) return;
                const file = input.files[0];
                busy = true;
                setBusy(box, true);
                submit.textContent = 'در حال آماده‌سازی…';
                try {
                    setUploadStatus(box, 'در حال بررسی قابلیت پخش ویدئو…');
                    const duration = await validateVideoFile(file);
                    const payload = payloadFromForm(createForm);
                    const publishAfterUpload = new FormData(createForm).get('is_published') === '1';
                    let lessonId = createForm.dataset.lessonId;
                    if (!lessonId) {
                        const created = await requestJson(createForm.action, 'POST', payload);
                        lessonId = String(created.lesson_id);
                        createForm.dataset.lessonId = lessonId;
                        createForm.dataset.listUrl = created.list_url;
                        createForm.dataset.updateUrl = created.update_url;
                        box.dataset.lessonId = lessonId;
                        setUploadUrls(box, created.upload_urls);
                    } else {
                        const updated = await requestJson(createForm.dataset.updateUrl, 'PUT', payload);
                        createForm.dataset.listUrl = updated.list_url;
                    }
                    submit.textContent = 'در حال بارگذاری…';
                    const completed = await uploadFile(box, file, lessonId, duration);
                    if (publishAfterUpload) {
                        try {
                            await requestJson(createForm.dataset.updateUrl, 'PUT', { ...payload, is_published: true, duration_seconds: completed.duration });
                        } catch (error) {
                            // Storage already succeeded. Return to the list rather than re-uploading.
                            window.alert('ویدئو ثبت شد، اما انتشار انجام نشد: ' + (error.message || 'وضعیت انتشار را بررسی کنید.'));
                        }
                    }
                    window.location.assign(completed.listUrl || createForm.dataset.listUrl);
                } catch (error) {
                    setUploadStatus(box, error.message || 'بارگذاری ویدئو ناموفق بود.');
                    submit.textContent = 'تلاش دوباره';
                } finally {
                    busy = false;
                    setBusy(box, false);
                    submit.disabled = !input.files?.[0];
                }
            });
        }

        document.querySelectorAll('[data-learning-video-upload]:not([data-learning-upload-create])').forEach((box) => {
            const input = box.querySelector('[data-learning-video-file]');
            const start = box.querySelector('[data-learning-upload-start]');
            if (!input || !start) return;
            let busy = false;
            start.addEventListener('click', async () => {
                const file = input.files?.[0];
                const lessonId = box.dataset.lessonId;
                const metadataForm = box.closest('[data-learning-lesson-form]');
                if (!file || !lessonId || busy || (metadataForm && !metadataForm.reportValidity())) return;
                busy = true;
                setBusy(box, true);
                start.textContent = 'در حال بارگذاری…';
                try {
                    setUploadStatus(box, 'در حال بررسی قابلیت پخش ویدئو…');
                    const duration = await validateVideoFile(file);
                    if (metadataForm) {
                        const payload = payloadFromEditForm(metadataForm);
                        // New videos cannot be published before the storage object is ready.
                        const publishAfterUpload = payload.is_published && box.dataset.hasReadyVideo !== '1';
                        const updated = await requestJson(metadataForm.action, 'PUT', { ...payload, is_published: publishAfterUpload ? false : payload.is_published });
                        const completed = await uploadFile(box, file, lessonId, duration);
                        if (publishAfterUpload) {
                            try {
                                await requestJson(metadataForm.action, 'PUT', { ...payload, duration_seconds: completed.duration });
                            } catch (error) {
                                // The video is already stored; do not encourage a duplicate upload.
                                window.alert('ویدئو ثبت شد، اما انتشار انجام نشد. پس از بارگذاری مجدد صفحه، وضعیت انتشار را بررسی کنید.');
                                window.location.reload();
                                return;
                            }
                        }
                        window.location.assign(completed.listUrl || updated.list_url);
                    } else {
                        const completed = await uploadFile(box, file, lessonId, duration);
                        if (completed.listUrl) window.location.assign(completed.listUrl);
                        else window.location.reload();
                    }
                } catch (error) {
                    setUploadStatus(box, error.message || 'بارگذاری ویدئو ناموفق بود.');
                    start.textContent = 'تلاش دوباره';
                } finally {
                    busy = false;
                    setBusy(box, false);
                    start.disabled = !input.files?.[0];
                }
            });
        });
    });
})();
