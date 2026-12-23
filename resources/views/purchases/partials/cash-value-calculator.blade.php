<div class="purchase-cash-calculator-backdrop" id="purchaseCashValueCalculatorModal" hidden>
    <section class="purchase-cash-calculator-dialog" role="dialog" aria-modal="true" aria-labelledby="purchaseCashCalculatorTitle" dir="rtl">
        <header class="purchase-cash-calculator-header">
            <div class="purchase-cash-calculator-heading">
                <span class="purchase-cash-calculator-icon" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"><rect x="5" y="2.5" width="14" height="19" rx="2"></rect><path d="M8 6h8v4H8zM8 14h.01M12 14h.01M16 14h.01M8 18h.01M12 18h.01M16 18h.01"></path></svg></span>
                <div><h2 id="purchaseCashCalculatorTitle">محاسبه قیمت فروش</h2><p id="purchaseCashProductName">محاسبه مستقل</p></div>
            </div>
            <button type="button" class="purchase-cash-calculator-close" id="closePurchaseCashValueCalculator" aria-label="بستن پنجره">×</button>
        </header>
        <div class="purchase-cash-calculator-content">
            <section class="purchase-cash-calculator-panel">
                <h3>شرایط خرید هر عدد</h3>
                <div class="purchase-cash-calculator-fields">
                    <div class="purchase-cash-calculator-field purchase-cash-calculator-field-full">
                        <label for="purchaseCashUnitPrice">قیمت واقعی خرید <small>ریال</small></label>
                        <input type="text" id="purchaseCashUnitPrice" inputmode="numeric" autocomplete="off" dir="ltr" placeholder="مثلاً ۹۹۰٬۰۰۰" maxlength="24">
                        <p id="purchaseCashContextHint" class="purchase-cash-calculator-hint">فقط برای برآورد؛ هیچ سندی تغییر نمی‌کند.</p>
                    </div>
                    <div class="purchase-cash-calculator-field">
                        <label for="purchaseCashSupplierDiscount">تخفیف تأمین‌کننده <small>٪</small></label>
                        <input type="text" id="purchaseCashSupplierDiscount" value="0" inputmode="decimal" autocomplete="off" dir="ltr" maxlength="12">
                    </div>
                    <div class="purchase-cash-calculator-field">
                        <label for="purchaseCashMonthlyRate">نرخ تنزیل ماهانه <small>٪</small></label>
                        <input type="text" id="purchaseCashMonthlyRate" value="4" inputmode="decimal" autocomplete="off" dir="ltr" maxlength="12">
                    </div>
                    <div class="purchase-cash-calculator-field purchase-cash-calculator-field-full">
                        <label for="purchaseCashSupplierDays">مدت تسویه <small>روز</small></label>
                        <input type="text" id="purchaseCashSupplierDays" value="0" inputmode="numeric" autocomplete="off" dir="ltr" maxlength="4">
                        <div class="purchase-cash-calculator-presets" aria-label="میان‌بر مدت تسویه">
                            <button type="button" data-purchase-cash-days="0" class="is-selected" aria-pressed="true">نقدی</button>
                            <button type="button" data-purchase-cash-days="30">۱ ماه</button>
                            <button type="button" data-purchase-cash-days="60">۲ ماه</button>
                            <button type="button" data-purchase-cash-days="90">۳ ماه</button>
                            <button type="button" data-purchase-cash-days="120">۴ ماه</button>
                        </div>
                    </div>
                    <div class="purchase-cash-calculator-field purchase-cash-calculator-field-full">
                        <label for="purchaseCashMarkup">افزایش روی قیمت نقدی <small>٪</small></label>
                        <div class="purchase-cash-calculator-markup-row">
                            <input type="text" id="purchaseCashMarkup" value="30" inputmode="decimal" autocomplete="off" dir="ltr" maxlength="12">
                            <div class="purchase-cash-calculator-presets" aria-label="میان‌بر درصد افزایش">
                                <button type="button" data-purchase-cash-markup="25">۲۵٪</button>
                                <button type="button" data-purchase-cash-markup="30" class="is-selected" aria-pressed="true">۳۰٪</button>
                            </div>
                        </div>
                    </div>
                </div>
            </section>
            <aside class="purchase-cash-calculator-panel purchase-cash-calculator-result" aria-live="polite">
                <h3>نتیجه برای هر عدد</h3>
                <div class="purchase-cash-calculator-cash">
                    <span>ارزش نقدی امروز</span>
                    <div><strong id="purchaseCashUnitResult">—</strong> <small>ریال</small></div>
                    <button type="button" class="purchase-cash-calculator-copy" id="copyPurchaseCashPrice" disabled>کپی مبلغ نقدی</button>
                </div>
                <div class="purchase-cash-calculator-sale">
                    <span>قیمت فروش پیشنهادی</span>
                    <div><strong id="purchaseCashSuggestedSaleUnit">—</strong> <small>ریال</small></div>
                    <span id="purchaseCashSuggestedSaleToman" class="purchase-cash-calculator-toman">—</span>
                    <div class="purchase-cash-calculator-markup-comparison">
                        <div><span>افزایش انتخابی</span><b id="purchaseCashMarkupLabel">۳۰٪</b></div>
                        <div><span>افزایش واقعی پس از گردکردن</span><b id="purchaseCashActualMarkup">—</b></div>
                    </div>
                    <p>گرد شده به نزدیک‌ترین ۱٬۰۰۰ تومان</p>
                    <button type="button" class="purchase-cash-calculator-copy" id="copyPurchaseCashSuggestedSale" disabled>کپی قیمت فروش</button>
                </div>
                <p id="purchaseCashPriceWarning" class="purchase-cash-calculator-warning" role="status" hidden></p>
                <p id="purchaseCashValidation" class="purchase-cash-calculator-validation" role="status" hidden></p>
                <details id="purchaseCashDetails" class="purchase-cash-calculator-details">
                    <summary>جزئیات محاسبه</summary>
                    <dl><div><dt>قیمت پس از تخفیف</dt><dd><span id="purchaseCashDiscountedUnit">—</span> ریال</dd></div><div><dt>فروش قبل از گردکردن</dt><dd><span id="purchaseCashSuggestedSaleExact">—</span> ریال</dd></div></dl>
                    <p>قیمت نقدی = قیمت پس از تخفیف ÷ (۱ + نرخ ماهانه × روز تسویه ÷ ۳۰)</p>
                    <p>نرخ ماهانه به‌صورت درصد و تنزیل ساده محاسبه می‌شود.</p>
                </details>
            </aside>
        </div>
        <footer class="purchase-cash-calculator-footer">
            <p>فقط قیمت فروش پیشنهادی است؛ مبلغ خرید، تخفیف سند، تعداد و حساب تأمین‌کننده تغییر نمی‌کنند.</p>
            <div class="purchase-cash-calculator-actions">
                <button type="button" class="purchase-cash-calculator-btn" id="resetPurchaseCashCalculator">بازنشانی</button>
                <button type="button" class="purchase-cash-calculator-btn is-primary" id="applyPurchaseCashSuggestedSale" hidden disabled>درج قیمت فروش در کارت کالا</button>
            </div>
            <div id="purchaseCashCalculatorFeedback" class="purchase-cash-calculator-feedback" role="status" hidden></div>
        </footer>
    </section>
</div>
