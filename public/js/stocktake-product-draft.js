(function () {
    'use strict';

    window.stocktakeProductDraft = function ({form, product, documentId, number, onRestore}) {
        const status = document.getElementById('productSaveStatus');
        const restoreButton = document.getElementById('productRestore');
        const discardButton = document.getElementById('productDiscard');
        const draftLink = document.getElementById('productDraftLink');
        const description = form.querySelector('[name="description"]');
        const tokenField = document.getElementById('productReviewToken');
        const key = 'inventory.stocktake.product:' + form.dataset.owner + ':' + (documentId || 'new');
        const createUrl = form.action;
        const changes = new Map();
        const format = new Intl.NumberFormat('fa-IR');
        let token = tokenField.value;
        let draftId = Number(documentId) || null;
        let numberLabel = number;
        let updateUrl = draftId ? createUrl : null;
        let pending = null;
        let lastSaved = null;
        let saving = null;
        let timer = null;
        let blocked = false;
        let existingDraft = false;
        let retries = 0;
        let descriptionDirty = false;
        let recovery = readRecovery();

        function readRecovery() {
            let raw = null;
            try { raw = localStorage.getItem(key); } catch (_) {}
            try {
                const value = JSON.parse(raw || sessionStorage.getItem(key) || 'null');
                return value?.version === 1 && Array.isArray(value.changes) ? value : null;
            } catch (_) {
                return null;
            }
        }

        function tell(message) {
            status.textContent = message;
        }

        function showRecovery() {
            restoreButton.hidden = !recovery;
            discardButton.hidden = !recovery;
            if (recovery) tell('شمارش قبلی در این مرورگر آماده ادامه است.');
        }

        function checkpoint() {
            const snapshot = {
                version: 1, productId: product.value, productName: product.selectedOptions[0]?.textContent,
                draftId, token, updateUrl, numberLabel, lastSaved, pending,
                changes: [...changes], description: description.value, descriptionDirty,
            };
            const keep = Boolean(pending || changes.size || descriptionDirty || (draftId && !documentId));
            const storageValue = keep ? JSON.stringify(snapshot) : null;
            try {
                if (storageValue) localStorage.setItem(key, storageValue);
                else localStorage.removeItem(key);
                try { sessionStorage.removeItem(key); } catch (_) {}
            } catch (_) {
                try {
                    if (storageValue) sessionStorage.setItem(key, storageValue);
                    else sessionStorage.removeItem(key);
                    if (keep) tell('نسخهٔ بازیابی فقط در همین تب در دسترس است.');
                } catch (_) {
                    tell('نسخهٔ مرورگر ذخیره نشد. تا دریافت تأیید سرور تب را باز نگه دارید.');
                }
            }
        }

        function updateDraftLink() {
            if (!draftId) return;
            draftLink.href = '/stock-count-documents/' + draftId + '/edit';
            draftLink.hidden = Boolean(documentId);
        }

        function schedule(delay = 1400) {
            if (timer || blocked || recovery) return;
            timer = setTimeout(() => {
                timer = null;
                save();
            }, delay);
        }

        function changed(id, value, persist = true) {
            changes.set(Number(id), value);
            if (!persist) return;
            tell(format.format(changes.size) + ' ردیف در انتظار ذخیره');
            checkpoint();
            schedule();
        }

        async function send() {
            tell('در حال ذخیره پیش‌نویس…');
            try {
                const response = await fetch(pending.url, {
                    method: pending.method,
                    credentials: 'same-origin',
                    headers: {
                        'Accept': 'application/json',
                        'Content-Type': 'application/json',
                        'X-CSRF-TOKEN': form.querySelector('[name="_token"]').value,
                    },
                    body: JSON.stringify(pending.payload),
                });
                const result = await response.json().catch(() => ({}));
                if (!response.ok) {
                    blocked = [401, 403, 404, 409, 419, 422].includes(response.status);
                    if ([409, 422].includes(response.status)) pending = null;
                    throw new Error(result.errors ? Object.values(result.errors).flat().join('، ') :
                        result.message || 'ارتباط با سرور برقرار نشد.');
                }
                const id = Number(result.document_id);
                if (!Number.isSafeInteger(id) || id < 1 || !result.review_token ||
                    !result.update_url || new URL(result.update_url, location.origin).origin !== location.origin ||
                    (draftId && id !== draftId)) throw new Error('پاسخ ذخیره معتبر نبود. دوباره تلاش کنید.');

                for (const [variant, value] of Object.entries(pending.payload.actual_quantities)) {
                    if (changes.get(Number(variant)) === (value ?? '')) changes.delete(Number(variant));
                }
                if (description.value === pending.payload.description) descriptionDirty = false;
                pending = null;
                draftId = id;
                token = result.review_token;
                tokenField.value = token;
                tokenField.disabled = false;
                updateUrl = result.update_url;
                numberLabel = result.document_number;
                if (number) number.value = numberLabel;
                lastSaved = Date.now();
                updateDraftLink();
                tell(format.format(result.counted_count) + ' از ' + format.format(result.variants_count) +
                    ' تنوع ذخیره شد · ' + new Date(lastSaved).toLocaleTimeString('fa-IR', {hour:'2-digit', minute:'2-digit'}));
                return true;
            } catch (error) {
                tell((error.message || 'ذخیره انجام نشد.') + ' تعدادهای واردشده در صفحه حفظ شده‌اند.');
                return false;
            } finally {
                checkpoint();
            }
        }

        function save(manual = false) {
            if (manual) {
                blocked = false;
                retries = 0;
            }
            if (saving) return saving;
            if (recovery || blocked || existingDraft || form.dataset.categoryMode === '1' || !product.value) return Promise.resolve(false);
            if (navigator.onLine === false) {
                tell(format.format(changes.size) + ' ردیف در انتظار ذخیره · اینترنت قطع است.');
                return Promise.resolve(false);
            }
            if (!pending) {
                if (!manual && !descriptionDirty && !changes.size) return Promise.resolve(true);
                if (!draftId && !manual && ![...changes.values()].some(value => value !== '')) return Promise.resolve(true);
                const requestId = crypto.randomUUID();
                pending = {
                    method: draftId ? 'PUT' : 'POST',
                    url: updateUrl || createUrl,
                    payload: {
                        request_id: requestId,
                        product_id: Number(product.value),
                        ...(draftId ? {expected_review_token: token} : {}),
                        description: description.value,
                        actual_quantities: Object.fromEntries([...changes].slice(0, 200)
                            .map(([id, value]) => [id, value === '' ? null : value])),
                    },
                };
            }
            checkpoint();
            saving = send().then(ok => {
                saving = null;
                if (ok) {
                    retries = 0;
                    if (changes.size || descriptionDirty) schedule(120);
                } else if (pending && !blocked && navigator.onLine !== false && retries < 3) {
                    retries++;
                    schedule(2000 * retries);
                }
                return ok;
            });
            return saving;
        }

        function canLeaveProduct() {
            if (saving || pending || changes.size || descriptionDirty || recovery) {
                tell('ابتدا ذخیره یا بازیابی شمارش همین کالا را انجام دهید.');
                return false;
            }
            return true;
        }

        function leaveProduct() {
            if (!canLeaveProduct()) return false;
            if (!documentId) {
                draftId = null;
                existingDraft = false;
                updateUrl = null;
                tokenField.disabled = true;
                draftLink.hidden = true;
                checkpoint();
                tell('ذخیره خودکار با ورود تعداد شروع می‌شود.');
            }
            return true;
        }

        showRecovery();
        restoreButton.addEventListener('click', () => {
            const saved = recovery;
            if (!saved) return;
            if (documentId && Number(saved.productId) !== Number(product.value)) return;
            if (!documentId && ![...product.options].some(option => option.value === saved.productId)) {
                product.add(new Option(saved.productName || 'کالای شمارش‌شده', saved.productId));
            }
            product.value = saved.productId;
            draftId = Number(saved.draftId) || null;
            // A reopened edit page supplies the current token. Never overwrite another editor's changes.
            const stale = Boolean(documentId && saved.token !== token && !saved.pending);
            if (!documentId) token = saved.token;
            tokenField.value = token || '';
            tokenField.disabled = !token;
            updateUrl = saved.updateUrl || updateUrl;
            if (number && saved.numberLabel) number.value = saved.numberLabel;
            lastSaved = saved.lastSaved;
            pending = saved.pending;
            description.value = saved.description;
            descriptionDirty = Boolean(saved.descriptionDirty);
            for (const [id, value] of saved.changes) changes.set(Number(id), value);
            recovery = null;
            showRecovery();
            updateDraftLink();
            onRestore(Object.fromEntries(changes));
            if (stale) {
                blocked = true;
                token = saved.token;
                tell('نسخه سرور در صفحه دیگری تغییر کرده است. تعدادهای بازیابی‌شده برای بررسی در صفحه مانده‌اند.');
            } else {
                tell(changes.size ? format.format(changes.size) + ' ردیف بازیابی شد و در انتظار ذخیره است.' : 'پیش‌نویس قبلی باز شد.');
                schedule(0);
            }
        });
        discardButton.addEventListener('click', () => {
            if (!window.confirm('نسخهٔ بازیابی این مرورگر کنار گذاشته شود؟ پیش‌نویس ذخیره‌شده در آرشیو می‌ماند.')) return;
            recovery = null;
            checkpoint();
            showRecovery();
            tell('ذخیره خودکار با ورود تعداد شروع می‌شود.');
        });
        description.addEventListener('input', () => {
            if (recovery || !product.value) return;
            descriptionDirty = true;
            checkpoint();
            schedule();
        });
        draftLink.addEventListener('click', event => {
            if (!pending && !saving && !changes.size && !descriptionDirty) return;
            event.preventDefault();
            tell('ابتدا منتظر ذخیره تغییرات بمانید.');
        });
        form.addEventListener('stocktake:before-category', event => {
            if (!canLeaveProduct()) event.preventDefault();
        });
        window.addEventListener('online', () => {
            retries = 0;
            clearTimeout(timer);
            timer = null;
            schedule(0);
        });
        window.addEventListener('beforeunload', event => {
            if (!pending && !changes.size && !descriptionDirty) return;
            event.preventDefault();
            event.returnValue = '';
        });

        return {
            documentId: () => draftId,
            changed, leaveProduct,
            checkpoint() {
                checkpoint();
                schedule();
            },
            canEdit: () => !recovery && !existingDraft,
            offerExistingDraft(url) {
                if (!url || draftId || pending || changes.size || recovery) return;
                existingDraft = true;
                draftLink.href = url;
                draftLink.hidden = false;
                tell('برای این کالا پیش‌نویس باز وجود دارد. شمارش را از همان سند ادامه دهید.');
            },
            async flush() {
                do {
                    if (!await save(true)) return false;
                } while (changes.size || descriptionDirty);
                return true;
            },
        };
    };
})();
