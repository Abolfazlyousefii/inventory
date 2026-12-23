(function (root) {
    'use strict';
    const clamp = (value, min, max) => Math.min(max, Math.max(min, value));
    function parseNumber(value) {
        const normalized = String(value ?? '')
            .replace(/[۰-۹]/g, digit => String('۰۱۲۳۴۵۶۷۸۹'.indexOf(digit)))
            .replace(/[٠-٩]/g, digit => String('٠١٢٣٤٥٦٧٨٩'.indexOf(digit)))
            .replace(/[٬,\s]/g, '')
            .replace(/٫/g, '.');
        const parsed = Number(normalized);
        return Number.isFinite(parsed) ? parsed : 0;
    }
    function calculate(input = {}) {
        const purchaseUnitPrice = Math.max(0, parseNumber(input.purchaseUnitPrice));
        const quantity = clamp(Math.floor(parseNumber(input.quantity)), 0, 1000000);
        const supplierDiscountPercent = clamp(parseNumber(input.supplierDiscountPercent), 0, 100);
        const supplierDays = clamp(Math.floor(parseNumber(input.supplierDays)), 0, 3650);
        const monthlyDiscountRate = clamp(parseNumber(input.monthlyDiscountRate), 0, 1000);
        const markupPercent = clamp(parseNumber(input.markupPercent), 0, 1000);
        const grossTotal = purchaseUnitPrice * quantity;
        const discountAmount = grossTotal * supplierDiscountPercent / 100;
        const netTotal = grossTotal - discountAmount;
        const discountedUnitPrice = purchaseUnitPrice * (1 - supplierDiscountPercent / 100);
        const discountFactor = 1 + (monthlyDiscountRate / 100) * (supplierDays / 30);
        const cashUnitPrice = discountFactor > 0 ? discountedUnitPrice / discountFactor : 0;
        const cashTotal = cashUnitPrice * quantity;
        const cashDifferenceTotal = Math.max(0, netTotal - cashTotal);
        const suggestedCashSaleUnitPrice = cashUnitPrice * (1 + markupPercent / 100);
        const suggestedCashSaleTotal = suggestedCashSaleUnitPrice * quantity;
        return { grossTotal, discountAmount, netTotal, discountedUnitPrice, cashUnitPrice, cashTotal, cashDifferenceTotal, suggestedCashSaleUnitPrice, suggestedCashSaleTotal, quantity, supplierDays, supplierDiscountPercent, monthlyDiscountRate, markupPercent };
    }
    // Validate the interactive quote instead of silently turning invalid input into zero.
    function strictNumber(value) {
        const normalized = String(value ?? '').trim()
            .replace(/[۰-۹]/g, digit => String('۰۱۲۳۴۵۶۷۸۹'.indexOf(digit)))
            .replace(/[٠-٩]/g, digit => String('٠١٢٣٤٥٦٧٨٩'.indexOf(digit)))
            .replace(/٫/g, '.');
        if (!/^(?:\d+|\d{1,3}(?:[,٬]\d{3})+)(?:\.\d+)?$/.test(normalized)) return NaN;
        return Number(normalized.replace(/[,٬]/g, ''));
    }
    function quote(input = {}) {
        const purchaseUnitPrice = strictNumber(input.purchaseUnitPrice);
        const supplierDiscountPercent = strictNumber(input.supplierDiscountPercent);
        const supplierDays = strictNumber(input.supplierDays);
        const monthlyDiscountRate = strictNumber(input.monthlyDiscountRate);
        const markupPercent = strictNumber(input.markupPercent);
        const invalid = message => ({ valid: false, message });
        if (!Number.isSafeInteger(purchaseUnitPrice) || purchaseUnitPrice <= 0) return invalid('قیمت خرید هر عدد را به ریال و بیشتر از صفر وارد کنید.');
        if (!(supplierDiscountPercent >= 0 && supplierDiscountPercent < 100)) return invalid('تخفیف باید از صفر تا کمتر از ۱۰۰ درصد باشد.');
        if (!Number.isInteger(supplierDays) || supplierDays < 0 || supplierDays > 3650) return invalid('مدت تسویه باید عدد صحیح بین صفر و ۳۶۵۰ روز باشد.');
        if (!(monthlyDiscountRate >= 0 && monthlyDiscountRate <= 1000)) return invalid('نرخ ماهانه باید بین صفر و ۱۰۰۰ درصد باشد.');
        if (!(markupPercent >= 0 && markupPercent <= 1000)) return invalid('درصد افزایش باید بین صفر و ۱۰۰۰ باشد.');
        const result = calculate({ purchaseUnitPrice, quantity: 1, supplierDiscountPercent, supplierDays, monthlyDiscountRate, markupPercent });
        const roundedSalePrice = Math.round(result.suggestedCashSaleUnitPrice / 10000) * 10000;
        if (!Number.isSafeInteger(roundedSalePrice) || roundedSalePrice <= 0) return invalid('قیمت فروش گرد شده باید مبلغ معتبر و بیشتر از صفر باشد.');
        const actualMarkupPercent = (roundedSalePrice / result.cashUnitPrice - 1) * 100;
        return { ...result, valid: true, roundedSalePrice, actualMarkupPercent, belowPurchasePrice: roundedSalePrice < purchaseUnitPrice, belowCashPrice: roundedSalePrice < result.cashUnitPrice };
    }
    function formatPurchaseInput(value) {
        const raw = String(value ?? '');
        if (!/^[0-9۰-۹٠-٩,٬]+$/.test(raw)) return raw;
        const amount = parseNumber(raw);
        if (!Number.isSafeInteger(amount) || !/[0-9۰-۹٠-٩]/.test(raw)) return raw;
        return new Intl.NumberFormat('fa-IR', { maximumFractionDigits: 0 }).format(amount);
    }
    const api = root.PurchaseCashValueCalculator = { calculate, parseNumber, quote, formatPurchaseInput };
    const document = root.document;
    if (!document || typeof document.getElementById !== 'function') return;
    const get = id => document.getElementById(id);
    const modal = get('purchaseCashValueCalculatorModal');
    const trigger = get('openPurchaseCashValueCalculator');
    if (!modal || !trigger || modal.dataset.calculatorInitialized === '1') return;
    modal.dataset.calculatorInitialized = '1';
    const defaults = { purchaseCashUnitPrice: '', purchaseCashSupplierDiscount: '0', purchaseCashSupplierDays: '0', purchaseCashMonthlyRate: '4', purchaseCashMarkup: '30' };
    const inputIds = Object.keys(defaults);
    const format = value => new Intl.NumberFormat('fa-IR', { maximumFractionDigits: 0 }).format(Math.round(value));
    const priceInput = get('purchaseCashUnitPrice');
    const applyButton = get('applyPurchaseCashSuggestedSale');
    const copyCash = get('copyPurchaseCashPrice');
    const copySale = get('copyPurchaseCashSuggestedSale');
    const feedback = get('purchaseCashCalculatorFeedback');
    let product = null, returnFocus = trigger, standalonePrice = '', previousBodyOverflow = '';
    // Presentation-only provenance for each card; never persisted or submitted.
    const appliedPrices = new WeakMap();
    function refreshCardStatus(card) {
        const status = card.querySelector('[data-purchase-cash-status]');
        if (!status) return;
        const applied = appliedPrices.get(card);
        const buy = strictNumber(card.querySelector('[data-product-buy]')?.value);
        const sell = strictNumber(card.querySelector('[data-product-sell]')?.value);
        if (!applied || sell !== applied.sell) {
            appliedPrices.delete(card);
            status.hidden = true;
            status.dataset.state = '';
            status.textContent = '';
            return;
        }
        const stale = buy !== applied.buy;
        status.dataset.state = stale ? 'stale' : 'applied';
        status.textContent = stale ? 'قیمت خرید تغییر کرد؛ نیازمند محاسبه مجدد' : 'قیمت فروش پیشنهادی درج شد';
        status.hidden = false;
    }
    api.refreshCardStatus = refreshCardStatus;
    api.recordAppliedPrice = (card, buy, sell) => {
        appliedPrices.set(card, { buy, sell });
        refreshCardStatus(card);
    };
    function showFeedback(message) { feedback.textContent = message; feedback.hidden = !message; }
    function updateResults() {
        const result = quote({ purchaseUnitPrice: priceInput.value, supplierDiscountPercent: get('purchaseCashSupplierDiscount').value, supplierDays: get('purchaseCashSupplierDays').value, monthlyDiscountRate: get('purchaseCashMonthlyRate').value, markupPercent: get('purchaseCashMarkup').value });
        const outputs = { purchaseCashUnitResult: result.cashUnitPrice, purchaseCashSuggestedSaleUnit: result.roundedSalePrice, purchaseCashSuggestedSaleExact: result.suggestedCashSaleUnitPrice, purchaseCashDiscountedUnit: result.discountedUnitPrice };
        Object.entries(outputs).forEach(([id, value]) => { get(id).textContent = result.valid ? format(value) : '—'; });
        get('purchaseCashSuggestedSaleToman').textContent = result.valid ? format(result.roundedSalePrice / 10) + ' تومان' : '—';
        get('purchaseCashActualMarkup').textContent = result.valid ? new Intl.NumberFormat('fa-IR', { maximumFractionDigits: 2 }).format(result.actualMarkupPercent) + '٪' : '—';
        const warning = get('purchaseCashPriceWarning');
        warning.textContent = !result.valid ? '' : result.belowCashPrice ? 'قیمت فروش پس از گردکردن از ارزش نقدی خرید کمتر است؛ درصد افزایش را بررسی کنید.' : result.belowPurchasePrice ? 'قیمت فروش از مبلغ خرید شرایطی قبل از تخفیف کمتر است؛ شرایط تسویه و تخفیف را بررسی کنید. این اختلاف لزوماً زیان نیست.' : '';
        warning.hidden = !warning.textContent;
        warning.dataset.state = result.valid && result.belowCashPrice ? 'danger' : 'warning';
        get('purchaseCashValidation').textContent = result.valid ? '' : result.message;
        get('purchaseCashValidation').hidden = result.valid;
        copyCash.disabled = copySale.disabled = !result.valid;
        applyButton.hidden = !product || typeof product.onApply !== 'function';
        applyButton.disabled = !result.valid;
        const rate = strictNumber(get('purchaseCashMarkup').value);
        get('purchaseCashMarkupLabel').textContent = Number.isFinite(rate) ? new Intl.NumberFormat('fa-IR', { maximumFractionDigits: 6 }).format(rate) + '٪' : '—';
        for (const [selector, key, inputId] of [['[data-purchase-cash-days]', 'purchaseCashDays', 'purchaseCashSupplierDays'], ['[data-purchase-cash-markup]', 'purchaseCashMarkup', 'purchaseCashMarkup']]) {
            document.querySelectorAll(selector).forEach(button => {
                const selected = Number(button.dataset[key]) === strictNumber(get(inputId).value);
                button.classList.toggle('is-selected', selected);
                button.setAttribute('aria-pressed', String(selected));
            });
        }
        return result;
    }
    function openModal(context = null) {
        if (!modal.hidden) return;
        product = context;
        returnFocus = context?.trigger || trigger;
        priceInput.readOnly = !!context;
        priceInput.value = context ? format(context.purchaseUnitPrice) : standalonePrice;
        get('purchaseCashProductName').textContent = context ? context.name : 'محاسبه مستقل';
        get('purchaseCashContextHint').textContent = context ? 'قیمت خرید از کارت کالا خوانده می‌شود و تغییر نمی‌کند.' : 'فقط برای برآورد؛ هیچ سندی تغییر نمی‌کند.';
        get('purchaseCashDetails').open = false;
        showFeedback('');
        previousBodyOverflow = document.body.style.overflow;
        document.body.style.overflow = 'hidden';
        modal.hidden = false;
        updateResults();
        (context ? get('purchaseCashSupplierDiscount') : priceInput).focus();
    }
    function closeModal() {
        if (modal.hidden) return;
        if (!product) standalonePrice = priceInput.value;
        modal.hidden = true;
        document.body.style.overflow = previousBodyOverflow;
        product = null;
        priceInput.readOnly = false;
        (returnFocus?.isConnected !== false ? returnFocus : trigger).focus();
    }
    api.openForProduct = context => openModal(context);
    async function copyValue(value, label) {
        try {
            const text = String(Math.round(value));
            if (root.navigator?.clipboard?.writeText) await root.navigator.clipboard.writeText(text);
            else {
                const temporary = document.createElement('textarea');
                temporary.value = text; temporary.setAttribute('readonly', 'readonly'); temporary.style.position = 'fixed'; temporary.style.opacity = '0';
                document.body.appendChild(temporary); temporary.select();
                try { if (!document.execCommand('copy')) throw new Error('clipboard unavailable'); } finally { temporary.remove(); }
            }
            showFeedback(label + ' کپی شد.');
        } catch { showFeedback('کپی خودکار ممکن نشد؛ مبلغ ' + format(value) + ' ریال را دستی کپی کنید.'); }
    }
    inputIds.forEach(id => get(id).addEventListener('input', () => {
        if (id === 'purchaseCashUnitPrice' && !priceInput.readOnly) {
            const oldValue = priceInput.value;
            const cursor = priceInput.selectionStart;
            const formatted = formatPurchaseInput(oldValue);
            if (formatted !== oldValue) {
                priceInput.value = formatted;
                if (typeof cursor === 'number' && typeof priceInput.setSelectionRange === 'function') {
                    const digitsBefore = (oldValue.slice(0, cursor).match(/[0-9۰-۹٠-٩]/g) || []).length;
                    let position = 0, count = 0;
                    while (position < formatted.length && count < digitsBefore) {
                        if (/[0-9۰-۹٠-٩]/.test(formatted[position])) count++;
                        position++;
                    }
                    priceInput.setSelectionRange(position, position);
                }
            }
        }
        showFeedback(''); updateResults();
    }));
    trigger.addEventListener('click', () => openModal());
    get('closePurchaseCashValueCalculator').addEventListener('click', closeModal);
    modal.addEventListener('click', event => { if (event.target === modal) closeModal(); });
    document.addEventListener('keydown', event => {
        if (modal.hidden) return;
        if (event.key === 'Escape') { event.preventDefault(); closeModal(); }
        if (event.key === 'Tab') {
            const controls = [...modal.querySelectorAll('button:not([disabled]), input:not([disabled]), summary')].filter(el => el.getClientRects().length);
            if (!controls.length) return;
            const first = controls[0], last = controls[controls.length - 1];
            if (event.shiftKey && document.activeElement === first) { event.preventDefault(); last.focus(); }
            else if (!event.shiftKey && document.activeElement === last) { event.preventDefault(); first.focus(); }
        }
    });
    document.querySelectorAll('[data-purchase-cash-days]').forEach(button => button.addEventListener('click', () => { get('purchaseCashSupplierDays').value = button.dataset.purchaseCashDays; showFeedback(''); updateResults(); }));
    document.querySelectorAll('[data-purchase-cash-markup]').forEach(button => button.addEventListener('click', () => { get('purchaseCashMarkup').value = button.dataset.purchaseCashMarkup; showFeedback(''); updateResults(); }));
    get('resetPurchaseCashCalculator').addEventListener('click', () => {
        inputIds.forEach(id => { if (!product || id !== 'purchaseCashUnitPrice') get(id).value = defaults[id]; });
        get('purchaseCashDetails').open = false; showFeedback(''); updateResults();
    });
    copyCash.addEventListener('click', () => { const result = updateResults(); if (result.valid) copyValue(result.cashUnitPrice, 'قیمت نقدی'); });
    copySale.addEventListener('click', () => { const result = updateResults(); if (result.valid) copyValue(result.roundedSalePrice, 'قیمت فروش پیشنهادی'); });
    applyButton.addEventListener('click', () => {
        const result = updateResults();
        if (!result.valid || !product || typeof product.onApply !== 'function') return;
        if (product.onApply(result.roundedSalePrice) !== true) { showFeedback('شرایط کارت کالا تغییر کرده است؛ ماشین‌حساب را دوباره از همان کارت باز کنید.'); return; }
        closeModal();
    });
    updateResults();
})(typeof window !== 'undefined' ? window : globalThis);
