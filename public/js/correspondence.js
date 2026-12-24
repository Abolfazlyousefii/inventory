(() => {
    'use strict';
    const normalize = value => value.toLowerCase().replace(/ي/g, 'ی').replace(/ك/g, 'ک').trim();
    const number = new Intl.NumberFormat('fa-IR');
    document.querySelectorAll('[data-co-emoji-picker]').forEach(picker => {
        const toggle = picker.querySelector('[data-co-emoji-toggle]');
        const panel = picker.querySelector('[data-co-emoji-panel]');
        const close = picker.querySelector('[data-co-emoji-close]');
        const search = picker.querySelector('[data-co-emoji-search]');
        const emptyState = picker.querySelector('[data-co-emoji-empty]');
        const form = picker.closest('form') ?? picker.closest('[data-co-compose]');
        const textarea = form?.querySelector('[data-co-letter-body], [data-co-discussion-body]');

        if (!toggle || !panel || !textarea) return;

        const emojis = [...picker.querySelectorAll('[data-co-emoji]')];
        const filterEmojis = () => {
            const query = normalize(search?.value ?? '');
            let visible = 0;

            emojis.forEach(button => {
                const keywords = normalize(`${button.dataset.coEmoji ?? ''} ${button.dataset.coEmojiKeywords ?? ''}`);
                const matches = !query || keywords.includes(query);
                button.hidden = !matches;
                if (matches) visible++;
            });

            if (emptyState) emptyState.hidden = visible > 0;
        };

        const setOpen = open => {
            panel.hidden = !open;
            toggle.setAttribute('aria-expanded', open ? 'true' : 'false');

            if (!open && search?.value) {
                search.value = '';
                filterEmojis();
            }
        };

        const clearEmojiValidity = () => textarea.setCustomValidity('');
        textarea.addEventListener('input', clearEmojiValidity);
        search?.addEventListener('input', filterEmojis);
        filterEmojis();

        emojis.forEach(button => {
            button.addEventListener('click', () => {
                const emoji = button.dataset.coEmoji;
                const start = textarea.selectionStart ?? textarea.value.length;
                const end = textarea.selectionEnd ?? textarea.value.length;
                const nextLength = textarea.value.length - (end - start) + emoji.length;

                if (textarea.maxLength >= 0 && nextLength > textarea.maxLength) {
                    textarea.setCustomValidity('ظرفیت متن نامه تکمیل شده است.');
                    textarea.reportValidity();
                    textarea.focus({preventScroll:true});
                    return;
                }

                clearEmojiValidity();
                textarea.setRangeText(emoji, start, end, 'end');
                textarea.dispatchEvent(new Event('input', {bubbles:true}));
                setOpen(false);
                textarea.focus({preventScroll:true});
            });
        });

        toggle.addEventListener('click', () => {
            const open = panel.hidden;
            setOpen(open);
            if (open) search?.focus({preventScroll:true});
        });
        close?.addEventListener('click', () => {
            setOpen(false);
            toggle.focus();
        });
        picker.addEventListener('keydown', event => {
            if (event.key !== 'Escape' || panel.hidden) return;
            event.preventDefault();
            setOpen(false);
            toggle.focus();
        });
        document.addEventListener('pointerdown', event => {
            if (!picker.contains(event.target)) setOpen(false);
        });
    });
    document.querySelectorAll('[data-co-picker]').forEach(picker => {
        const search = picker.querySelector('[data-co-person-search]');
        const people = [...picker.querySelectorAll('[data-co-person]')];
        const inputs = people.map(person => person.querySelector('input'));
        const updateCount = () => {
            picker.querySelector('[data-co-count]').textContent = `${number.format(inputs.filter(input => input.checked).length)} نفر انتخاب شده`;
        };
        search.addEventListener('input', () => {
            const query = normalize(search.value);
            people.forEach(person => { person.hidden = !normalize(person.textContent).includes(query); });
        });
        picker.querySelector('[data-co-select-all]').addEventListener('click', () => {
            people.filter(person => !person.hidden).forEach(person => { person.querySelector('input').checked = true; });
            updateCount();
        });
        picker.querySelector('[data-co-clear]').addEventListener('click', () => {
            inputs.forEach(input => { input.checked = false; });
            updateCount();
        });
        picker.addEventListener('change', updateCount);
        updateCount();
    });
    document.querySelectorAll('[data-co-files]').forEach(input => {
        input.addEventListener('change', () => {
            const list = input.closest('.co-attachment-editor').querySelector('[data-co-file-list]');
            list.replaceChildren();
            const files = [...input.files];
            const invalid = files.length > 10 || files.some(file => file.size > 20 * 1024 * 1024);
            input.setCustomValidity(invalid ? 'حداکثر ۱۰ فایل و هر فایل تا ۲۰ مگابایت مجاز است.' : '');
            files.forEach(file => {
                const entry = document.createElement('div');
                entry.className = 'co-file';
                entry.textContent = `${file.name} · ${number.format(Math.ceil(file.size / 1024))} KB`;
                list.append(entry);
            });
        });
    });
    document.querySelectorAll('[data-co-compose]').forEach(form => {
        form.addEventListener('submit', event => {
            if (!event.submitter?.matches('[data-co-send]')) return;
            const fields = [...form.querySelectorAll('[data-co-required]')];
            const blank = fields.find(field => !field.value.trim());
            if (blank) {
                event.preventDefault();
                blank.setCustomValidity('این فیلد برای ارسال رسمی الزامی است.');
                blank.reportValidity();
                blank.addEventListener('input', () => blank.setCustomValidity(''), {once:true});
                return;
            }
            const recipients = [...form.querySelectorAll('input[name="to[]"]')];
            const cc = [...form.querySelectorAll('input[name="cc[]"]:checked')];
            const selected = recipients.filter(input => input.checked || (input.type === 'hidden' && input.hasAttribute('data-co-fixed-recipient')));
            if (event.submitter.value === 'send' && (!selected.length || cc.some(input => selected.some(to => to.value === input.value)))) {
                event.preventDefault();
                window.alert(!selected.length ? 'حداقل یک گیرنده اصلی انتخاب کنید.' : 'یک شخص نمی‌تواند هم گیرنده اصلی و هم رونوشت باشد.');
                const target = !selected.length ? recipients[0] : cc.find(input => selected.some(to => to.value === input.value));
                const picker = target?.closest('details');
                if (picker) picker.open = true;
                target?.focus();
            }
        });
    });
    document.querySelectorAll('[data-co-confirm]').forEach(form => {
        form.addEventListener('submit', event => {
            if (!window.confirm(form.dataset.coConfirm)) event.preventDefault();
        });
    });
    const revealHash = () => {
        const id = window.location.hash.slice(1);
        if (!id.startsWith('referral-')) return;
        const target = document.getElementById(id);
        if (!target || !target.closest('.co-detail')) return;
        for (let parent = target.parentElement; parent; parent = parent.parentElement) {
            if (parent.tagName === 'DETAILS') parent.open = true;
        }
        target.scrollIntoView({block: 'start'});
    };
    window.addEventListener('hashchange', revealHash);
    revealHash();
    document.querySelectorAll('[data-co-infinite-scroll]').forEach(container => {
        const list = container.querySelector('[data-co-mail-items]');
        const sentinel = container.querySelector('[data-co-infinite-sentinel]');
        const loading = container.querySelector('[data-co-infinite-loading]');
        const end = container.querySelector('[data-co-infinite-end]');
        const loadMore = container.querySelector('[data-co-load-more]');

        if (!list || !sentinel) return;

        let nextUrl = container.dataset.nextPageUrl || loadMore?.getAttribute('href') || '';
        let isLoading = false;
        let observer = null;
        const seen = new Set(
            [...list.querySelectorAll('[data-co-row-key]')]
                .map(row => row.dataset.coRowKey)
                .filter(Boolean)
        );

        const attachObserver = () => {
            if (!nextUrl || typeof window.IntersectionObserver !== 'function') {
                if (loadMore && nextUrl) loadMore.hidden = false;
                return;
            }

            observer = new window.IntersectionObserver(entries => {
                if (entries.some(entry => entry.isIntersecting)) void loadNextPage();
            }, {rootMargin: '420px 0px'});
            observer.observe(sentinel);
            if (loadMore) loadMore.hidden = true;
        };

        const loadNextPage = async () => {
            if (isLoading || !nextUrl) return;

            isLoading = true;
            if (loading) loading.hidden = false;
            if (loadMore) {
                loadMore.hidden = true;
                loadMore.setAttribute('aria-disabled', 'true');
            }

            try {
                const target = new URL(nextUrl, window.location.href);
                if (target.origin !== window.location.origin) {
                    throw new Error('The next correspondence page must be same-origin.');
                }

                const response = await window.fetch(target.href, {
                    credentials: 'same-origin',
                    headers: {
                        Accept: 'application/json',
                        'X-Requested-With': 'XMLHttpRequest',
                    },
                });

                if (!response.ok) throw new Error('Unable to load the next correspondence page.');

                const payload = await response.json();
                if (typeof payload.html !== 'string') {
                    throw new Error('The correspondence response is invalid.');
                }

                const template = document.createElement('template');
                template.innerHTML = payload.html;
                const incomingRows = [...template.content.querySelectorAll('[data-co-row-key]')];
                const fragment = document.createDocumentFragment();

                incomingRows.forEach(row => {
                    const key = row.dataset.coRowKey;
                    if (!key || seen.has(key)) return;
                    seen.add(key);
                    fragment.append(row);
                });

                list.append(fragment);
                nextUrl = typeof payload.next_page_url === 'string' ? payload.next_page_url : '';

                if (loadMore) {
                    if (nextUrl) {
                        loadMore.href = nextUrl;
                        loadMore.textContent = 'بارگذاری بیشتر';
                    } else {
                        loadMore.hidden = true;
                    }
                    loadMore.removeAttribute('aria-disabled');
                }

                observer?.disconnect();
                observer = null;

                if (nextUrl) {
                    attachObserver();
                } else if (end) {
                    end.hidden = false;
                }
            } catch (error) {
                observer?.disconnect();
                observer = null;

                if (loadMore) {
                    loadMore.href = nextUrl || '#';
                    loadMore.textContent = 'تلاش دوباره';
                    loadMore.hidden = !nextUrl;
                    loadMore.removeAttribute('aria-disabled');
                }
            } finally {
                isLoading = false;
                if (loading) loading.hidden = true;
            }
        };

        loadMore?.addEventListener('click', event => {
            if (!nextUrl || isLoading) return;
            event.preventDefault();
            void loadNextPage();
        });

        if (nextUrl) {
            attachObserver();
        } else if (loadMore) {
            loadMore.hidden = true;
        }
    });

    document.querySelectorAll('[data-co-print]').forEach(button => button.addEventListener('click', () => window.print()));
})();
