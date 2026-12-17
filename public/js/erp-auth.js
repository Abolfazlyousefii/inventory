(() => {
    'use strict';

    const digits = value => String(value).replace(/[۰-۹٠-٩]/g, digit => String(digit.charCodeAt(0) - (digit >= '۰' ? 0x06f0 : 0x0660)));
    const fa = value => String(value).replace(/[0-9]/g, digit => '۰۱۲۳۴۵۶۷۸۹'[Number(digit)]);
    const secondsText = seconds => fa(`${String(Math.floor(seconds / 60)).padStart(2, '0')}:${String(seconds % 60).padStart(2, '0')}`);
    const normalizeOtp = value => digits(value).replace(/[^0-9]/g, '').slice(0, 6);
    const isCompleteOtp = value => digits(value).replace(/[^0-9]/g, '').length === 6;

    // Advisory only. Laravel's central password rule is authoritative.
    let updateCountdown = () => {};

    const passwordLevel = value => {
        if (!value) return 0;
        if (value.length < 8) return 1;
        const kinds = [/\p{L}/u, /\p{N}/u, /[^\p{L}\p{N}\s]/u].filter(rule => rule.test(value)).length;
        return value.length >= 16 && kinds >= 2 ? 4 : value.length >= 12 && kinds >= 2 ? 3 : 2;
    };

    if (typeof module !== 'undefined' && module.exports) {
        module.exports = {digits, fa, secondsText, passwordLevel, normalizeOtp, isCompleteOtp};
        return;
    }

    document.querySelectorAll('[data-erp-auth-toggle]').forEach(button => {
        const field = document.getElementById(button.dataset.erpAuthToggle);
        if (!field) return;
        button.hidden = false;
        button.addEventListener('click', () => {
            const show = field.type === 'password';
            field.type = show ? 'text' : 'password';
            button.setAttribute('aria-pressed', String(show));
            button.setAttribute('aria-label', show ? 'پنهان کردن رمز عبور' : 'نمایش رمز عبور');
        });
    });

    const codeWrap = document.querySelector('[data-erp-auth-code]');
    if (codeWrap) {
        const input = codeWrap.querySelector('input');
        const cells = codeWrap.querySelector('.erp-auth-code-cells');
        const slots = [...cells.children];
        const form = input.form;
        const autoVerify = Boolean(form?.hasAttribute('data-erp-auth-auto-verify'));
        const feedback = form?.querySelector('[data-erp-auth-otp-feedback]');
        const controls = form ? [...form.elements].filter(control => control.hasAttribute('data-erp-auth-submit')) : [];
        const secondaryControls = [...document.querySelectorAll('[data-erp-auth-otp-secondary]')];
        const resendControl = document.querySelector('[data-erp-auth-resend]');
        let verifyInFlight = false;
        let autoVerifyTimer = null;

        const render = () => {
            const value = normalizeOtp(input.value);
            if (input.value !== value) input.value = value;
            const index = Math.min(input.selectionStart ?? value.length, 5);
            slots.forEach((slot, i) => {
                slot.textContent = fa(value[i] ?? '');
                slot.classList.toggle('is-current', document.activeElement === input && i === index);
            });
        };

        const setFeedback = (message, success = false, pending = false) => {
            if (!feedback) return;
            feedback.textContent = message;
            feedback.hidden = !message;
            feedback.classList.toggle('is-success', success);
            feedback.classList.toggle('is-pending', pending);
        };

        const setBusy = busy => {
            if (!form) return;
            if (busy) {
                form.dataset.erpAuthBusy = '1';
                form.setAttribute('aria-busy', 'true');
            } else {
                delete form.dataset.erpAuthBusy;
                form.removeAttribute('aria-busy');
            }
            controls.forEach(button => { button.disabled = busy; });
            secondaryControls.forEach(control => { control.disabled = busy; });
            input.disabled = busy;
            if (resendControl) {
                if (busy) resendControl.disabled = true;
                else updateCountdown();
            }
        };

        const verify = async () => {
            if (!autoVerify || !form || verifyInFlight || !isCompleteOtp(input.value)) return;
            verifyInFlight = true;
            const payload = new FormData(form);
            codeWrap.classList.remove('is-verified');
            codeWrap.classList.add('is-verifying');
            input.removeAttribute('aria-invalid');
            setFeedback('در حال بررسی کد…', false, true);
            setBusy(true);
            let succeeded = false;

            try {
                const response = await fetch(form.action, {
                    method: (form.method || 'POST').toUpperCase(),
                    body: payload,
                    credentials: 'same-origin',
                    headers: {
                        'Accept': 'application/json',
                        'X-Requested-With': 'XMLHttpRequest',
                    },
                });
                const data = await response.json().catch(() => null);

                if (response.ok && data?.ok === true && typeof data.redirect === 'string') {
                    succeeded = true;
                    codeWrap.classList.remove('is-verifying');
                    codeWrap.classList.add('is-verified');
                    input.removeAttribute('aria-invalid');
                    setFeedback(data.message || 'کد تأیید شد؛ در حال ورود هستید.', true);
                    window.setTimeout(() => window.location.assign(data.redirect), 450);
                    return;
                }

                codeWrap.classList.remove('is-verifying', 'is-verified');
                input.setAttribute('aria-invalid', 'true');
                const fallbackMessage = response.status === 419
                    ? 'نشست ورود پایان یافته است. صفحه را تازه‌سازی و دوباره تلاش کنید.'
                    : response.status >= 500
                        ? 'سرویس ورود موقتاً در دسترس نیست؛ بعداً دوباره تلاش کنید.'
                        : 'کد تأیید نشد. دوباره تلاش کنید.';
                setFeedback(data?.message || fallbackMessage);
                input.value = '';
                render();
            } catch (error) {
                codeWrap.classList.remove('is-verifying', 'is-verified');
                setFeedback('ارتباط با سرور برقرار نشد؛ اتصال را بررسی و دوباره تلاش کنید.');
            } finally {
                if (!succeeded) {
                    verifyInFlight = false;
                    setBusy(false);
                    input.focus();
                    render();
                }
            }
        };

        const clearOtpError = () => {
            if (input.disabled) return;
            input.removeAttribute('aria-invalid');
            setFeedback('');
        };

        const scheduleAutoVerify = () => {
            if (!autoVerify || !isCompleteOtp(input.value) || verifyInFlight) return;
            window.clearTimeout(autoVerifyTimer);
            autoVerifyTimer = window.setTimeout(verify, 100);
        };

        cells.hidden = false;
        codeWrap.classList.add('is-enhanced');
        ['input', 'change', 'focus', 'blur', 'keyup', 'click', 'select'].forEach(event => {
            input.addEventListener(event, () => {
                render();
                if (event === 'input' || event === 'change') {
                    clearOtpError();
                    scheduleAutoVerify();
                }
            });
        });
        input.addEventListener('paste', event => {
            const pasted = event.clipboardData?.getData('text') || '';
            const pastedDigits = digits(pasted).replace(/[^0-9]/g, '');
            if (pastedDigits.length > 6) {
                event.preventDefault();
                setFeedback('کد تأیید باید دقیقاً شش رقم باشد.');
                return;
            }
            if (!isCompleteOtp(pasted)) return;
            event.preventDefault();
            input.value = normalizeOtp(pasted);
            clearOtpError();
            render();
            scheduleAutoVerify();
        });
        if (autoVerify && form) {
            form.addEventListener('submit', event => {
                event.preventDefault();
                window.clearTimeout(autoVerifyTimer);
                verify();
            });
        }
        render();
        scheduleAutoVerify();
    }

    const countdown = document.querySelector('[data-erp-auth-countdown]');
    const resend = document.querySelector('[data-erp-auth-resend]');
    if (countdown && resend) {
        const deadline = Date.now() + Math.max(0, Number(countdown.dataset.erpAuthCountdown) || 0) * 1000;
        updateCountdown = () => {
            const remaining = Math.max(0, Math.ceil((deadline - Date.now()) / 1000));
            resend.disabled = remaining > 0 || resend.form.dataset.erpAuthBusy === '1';
            countdown.textContent = remaining ? `ارسال مجدد تا ${secondsText(remaining)} دیگر` : 'می‌توانید کد دیگری دریافت کنید.';
            return remaining;
        };
        if (updateCountdown()) {
            const timer = window.setInterval(() => { if (!updateCountdown()) window.clearInterval(timer); }, 250);
        }
        document.addEventListener('visibilitychange', updateCountdown);
    }

    const forms = [...document.querySelectorAll('[data-erp-auth-form]')];
    const submitControls = form => [...form.elements].filter(control => control.hasAttribute('data-erp-auth-submit'));
    const resetForms = () => {
        forms.forEach(form => {
            delete form.dataset.erpAuthBusy;
            form.removeAttribute('aria-busy');
            submitControls(form).forEach(button => { button.disabled = false; });
        });
        updateCountdown();
    };
    forms.forEach(form => form.addEventListener('submit', event => {
        if (event.defaultPrevented || form.hasAttribute('data-erp-auth-auto-verify')) return;
        if (form.dataset.erpAuthBusy === '1') { event.preventDefault(); return; }
        form.dataset.erpAuthBusy = '1';
        form.setAttribute('aria-busy', 'true');
        submitControls(form).forEach(button => { button.disabled = true; });
    }));
    // Native form navigation handles network errors; Back/bfcache restores controls.
    window.addEventListener('pageshow', event => {
        resetForms();
        if (event.persisted && document.querySelector('[data-erp-auth-dialog], [data-erp-auth-code]')) window.location.reload();
    });

    const dialog = document.querySelector('[data-erp-auth-dialog]');
    if (!dialog) return;
    const requiredDialog = dialog.hasAttribute('data-erp-auth-required');
    const password = dialog.querySelector('input[name="password"]');
    const strength = dialog.querySelector('[data-erp-auth-strength]');
    if (password && strength) {
        const updateStrength = () => {
            const level = passwordLevel(password.value);
            strength.dataset.level = level;
            strength.hidden = !level;
            [...strength.querySelectorAll('.erp-auth-strength-track span')].forEach((span, i) => span.classList.toggle('is-filled', i < level));
            strength.querySelector('[data-erp-auth-strength-label]').textContent = `برآورد قدرت رمز: ${['', 'ضعیف', 'متوسط', 'خوب', 'قوی'][level]}`;
        };
        password.addEventListener('input', updateStrength);
        updateStrength();
    }

    const previousFocus = document.activeElement;
    if (typeof dialog.showModal === 'function') {
        // The open attribute keeps the form usable without JavaScript; upgrade it to a true modal here.
        dialog.removeAttribute('open');
        dialog.showModal();
    } else {
        dialog.setAttribute('open', '');
    }

    if (requiredDialog) {
        dialog.addEventListener('cancel', event => event.preventDefault());
        dialog.addEventListener('click', event => {
            if (event.target === dialog) event.preventDefault();
        });
        dialog.addEventListener('close', () => {
            // A required password setup dialog cannot be dismissed by another script.
            if (typeof dialog.showModal === 'function' && !dialog.open) {
                window.requestAnimationFrame(() => { if (!dialog.open) dialog.showModal(); });
            } else if (!dialog.open) {
                dialog.setAttribute('open', '');
            }
        });
    }

    const dismissForm = dialog.querySelector('form[data-erp-auth-dismiss]');
    if (!requiredDialog && dismissForm) {
        dialog.addEventListener('cancel', event => {
            event.preventDefault();
            dismissForm.requestSubmit();
        });
    }

    if (previousFocus && !requiredDialog) {
        dialog.addEventListener('close', () => {
            if (previousFocus !== document.body && !dialog.contains(previousFocus)) {
                previousFocus.focus({preventScroll: true});
            } else {
                const main = document.querySelector('main');
                if (main) { main.setAttribute('tabindex', '-1'); main.focus({preventScroll: true}); }
            }
        });
    }
})();
