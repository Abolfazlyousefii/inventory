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
    root.PurchaseCashValueCalculator = { calculate, parseNumber };
    const document = root.document;
    if (!document || typeof document.getElementById !== 'function') return;
    const modal = document.getElementById('purchaseCashValueCalculatorModal');
    const trigger = document.getElementById('openPurchaseCashValueCalculator');
    if (!modal || !trigger || modal.dataset.calculatorInitialized === '1') return;
    modal.dataset.calculatorInitialized = '1';
    const defaults = {
        purchaseCashUnitPrice: '990000', purchaseCashQuantity: '30', purchaseCashSupplierDiscount: '5',
        purchaseCashSupplierDays: '90', purchaseCashMonthlyRate: '4', purchaseCashMarkup: '30',
    };
    const inputIds = Object.keys(defaults);
    const get = id => document.getElementById(id);
    const format = value => new Intl.NumberFormat('fa-IR', { maximumFractionDigits: 0 }).format(Math.round(Number.isFinite(value) ? value : 0));
    const read = id => parseNumber(get(id)?.value);
    let previousBodyOverflow = '';
    function updateResults() {
        const result = calculate({
            purchaseUnitPrice: read('purchaseCashUnitPrice'), quantity: read('purchaseCashQuantity'),
            supplierDiscountPercent: read('purchaseCashSupplierDiscount'), supplierDays: read('purchaseCashSupplierDays'),
            monthlyDiscountRate: read('purchaseCashMonthlyRate'), markupPercent: read('purchaseCashMarkup'),
        });
        const outputMap = {
            purchaseCashGrossTotal: result.grossTotal, purchaseCashDiscountAmount: result.discountAmount,
            purchaseCashNetTotal: result.netTotal, purchaseCashDiscountedUnit: result.discountedUnitPrice,
            purchaseCashUnitResult: result.cashUnitPrice, purchaseCashTotalResultUnit: result.cashUnitPrice,
            purchaseCashTotalResult: result.cashTotal, purchaseCashDifference: result.cashDifferenceTotal,
            purchaseCashSuggestedSaleUnit: result.suggestedCashSaleUnitPrice, purchaseCashSuggestedSaleTotal: result.suggestedCashSaleTotal,
        };
        Object.entries(outputMap).forEach(([id, value]) => { const element = get(id); if (element) element.textContent = format(value); });
        document.querySelectorAll('[data-purchase-cash-days]').forEach(button => button.classList.toggle('is-selected', Number(button.dataset.purchaseCashDays) === result.supplierDays));
        document.querySelectorAll('[data-purchase-cash-markup]').forEach(button => button.classList.toggle('is-selected', Number(button.dataset.purchaseCashMarkup) === result.markupPercent));
        return result;
    }
    function openModal() {
        previousBodyOverflow = document.body?.style?.overflow || '';
        modal.hidden = false;
        if (document.body?.style) document.body.style.overflow = 'hidden';
        updateResults();
        get('purchaseCashUnitPrice')?.focus();
    }
    function closeModal() {
        modal.hidden = true;
        if (document.body?.style) document.body.style.overflow = previousBodyOverflow;
        trigger.focus();
    }
    function showFeedback(message) {
        const feedback = get('purchaseCashCalculatorFeedback');
        if (!feedback) return;
        feedback.textContent = message;
        feedback.hidden = false;
    }
    async function copyValue(value, label) {
        const text = String(Math.round(value));
        try {
            if (root.navigator?.clipboard?.writeText) await root.navigator.clipboard.writeText(text);
            else {
                const temporary = document.createElement('textarea');
                temporary.value = text; temporary.setAttribute('readonly', 'readonly');
                temporary.style.position = 'fixed'; temporary.style.opacity = '0';
                document.body.appendChild(temporary); temporary.select();
                const copied = document.execCommand('copy'); temporary.remove();
                if (!copied) throw new Error('clipboard unavailable');
            }
            showFeedback(label + ' (' + format(value) + ' ریال) کپی شد. هیچ تغییری در فاکتور خرید ایجاد نشد.');
        } catch {
            showFeedback('کپی خودکار ممکن نشد؛ مبلغ ' + format(value) + ' ریال را دستی کپی کنید.');
        }
    }
    inputIds.forEach(id => get(id)?.addEventListener('input', () => {
        updateResults();
        const feedback = get('purchaseCashCalculatorFeedback');
        if (feedback) feedback.hidden = true;
    }));
    trigger.addEventListener('click', openModal);
    get('closePurchaseCashValueCalculator')?.addEventListener('click', closeModal);
    modal.addEventListener('click', event => { if (event.target === modal) closeModal(); });
    document.addEventListener('keydown', event => { if (event.key === 'Escape' && !modal.hidden) closeModal(); });
    document.querySelectorAll('[data-purchase-cash-days]').forEach(button => button.addEventListener('click', () => {
        get('purchaseCashSupplierDays').value = String(button.dataset.purchaseCashDays);
        updateResults();
    }));
    document.querySelectorAll('[data-purchase-cash-markup]').forEach(button => button.addEventListener('click', () => {
        get('purchaseCashMarkup').value = String(button.dataset.purchaseCashMarkup);
        updateResults();
    }));
    get('togglePurchaseCashMarkup')?.addEventListener('click', () => {
        const panel = get('purchaseCashMarkupPanel');
        if (!panel) return;
        panel.hidden = !panel.hidden;
        const expanded = !panel.hidden;
        get('togglePurchaseCashMarkup').setAttribute('aria-expanded', String(expanded));
        const state = get('purchaseCashMarkupState');
        if (state) state.textContent = expanded ? 'بستن −' : 'نمایش +';
        const copySale = get('copyPurchaseCashSuggestedSale');
        if (copySale) copySale.hidden = !expanded;
        updateResults();
    });
    get('resetPurchaseCashCalculator')?.addEventListener('click', () => {
        inputIds.forEach(id => { get(id).value = defaults[id]; });
        const panel = get('purchaseCashMarkupPanel');
        if (panel) panel.hidden = true;
        get('togglePurchaseCashMarkup')?.setAttribute('aria-expanded', 'false');
        const state = get('purchaseCashMarkupState');
        if (state) state.textContent = 'نمایش +';
        const copySale = get('copyPurchaseCashSuggestedSale');
        if (copySale) copySale.hidden = true;
        updateResults();
        showFeedback('مقادیر نمونه بازنشانی شدند.');
    });
    get('copyPurchaseCashPrice')?.addEventListener('click', () => copyValue(updateResults().cashUnitPrice, 'ارزش نقدی هر عدد'));
    get('copyPurchaseCashSuggestedSale')?.addEventListener('click', () => {
        const panel = get('purchaseCashMarkupPanel');
        if (panel && !panel.hidden) copyValue(updateResults().suggestedCashSaleUnitPrice, 'قیمت فروش نقدی پیشنهادی هر عدد');
    });
    updateResults();
})(typeof window !== 'undefined' ? window : globalThis);