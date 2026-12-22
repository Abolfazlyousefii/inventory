<div class="purchase-cash-calculator-backdrop" id="purchaseCashValueCalculatorModal" hidden>
    <section class="purchase-cash-calculator-dialog" role="dialog" aria-modal="true" aria-labelledby="purchaseCashCalculatorTitle">
        <header class="purchase-cash-calculator-header">
            <div class="purchase-cash-calculator-heading">
                <span class="purchase-cash-calculator-icon" aria-hidden="true">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"><rect x="5" y="2.5" width="14" height="19" rx="2"></rect><path d="M8 6h8v4H8zM8 14h.01M12 14h.01M16 14h.01M8 18h.01M12 18h.01M16 18h.01"></path></svg>
                </span>
                <div><h2 id="purchaseCashCalculatorTitle">ماشین‌حساب ارزش نقدی خرید</h2><p>محاسبه قیمت واقعی خرید شرایطی به معادل نقدی امروز</p></div>
            </div>
            <button type="button" class="purchase-cash-calculator-close" id="closePurchaseCashValueCalculator" aria-label="بستن پنجره">×</button>
        </header>
        <div class="purchase-cash-calculator-notice">
            <span class="purchase-cash-calculator-notice-dot" aria-hidden="true"></span>
            <span>ابزار جانبی و اختیاری؛ اطلاعات را دستی وارد کنید. هیچ تغییری در فاکتور، قیمت کالا یا اسناد مالی ایجاد نمی‌شود.</span>
            <b>مستقل از روند خرید</b>
        </div>
        <div class="purchase-cash-calculator-content">
            <section class="purchase-cash-calculator-panel">
                <div class="purchase-cash-calculator-panel-heading"><b>اطلاعات خرید از تأمین‌کننده</b><small>مقادیر قابل ویرایش</small></div>
                <div class="purchase-cash-calculator-fields">
                    <div class="purchase-cash-calculator-field">
                        <label for="purchaseCashUnitPrice">قیمت خرید هر عدد <small>ریال</small></label>
                        <input type="text" id="purchaseCashUnitPrice" value="990000" inputmode="decimal" autocomplete="off" dir="ltr">
                    </div>
                    <div class="purchase-cash-calculator-field">
                        <label for="purchaseCashQuantity">تعداد کالا <small>عدد</small></label>
                        <input type="text" id="purchaseCashQuantity" value="30" inputmode="numeric" autocomplete="off" dir="ltr">
                    </div>
                    <div class="purchase-cash-calculator-field">
                        <label for="purchaseCashSupplierDiscount">تخفیف تأمین‌کننده <small>درصد</small></label>
                        <div class="purchase-cash-calculator-unit-input"><input type="text" id="purchaseCashSupplierDiscount" value="5" inputmode="decimal" autocomplete="off" dir="ltr"><span>٪</span></div>
                    </div>
                    <div class="purchase-cash-calculator-field">
                        <label for="purchaseCashMonthlyRate">نرخ تنزیل ساده ماهانه <small>درصد</small></label>
                        <div class="purchase-cash-calculator-unit-input"><input type="text" id="purchaseCashMonthlyRate" value="4" inputmode="decimal" autocomplete="off" dir="ltr"><span>٪</span></div>
                        <small class="purchase-cash-calculator-hint">۴٪ فقط مقدار نمونه است و قابل تغییر است.</small>
                    </div>
                    <div class="purchase-cash-calculator-field purchase-cash-calculator-field-full">
                        <label for="purchaseCashSupplierDays">مدت تسویه تأمین‌کننده <small>روز</small></label>
                        <div class="purchase-cash-calculator-unit-input"><input type="text" id="purchaseCashSupplierDays" value="90" inputmode="numeric" autocomplete="off" dir="ltr"><span>روز</span></div>
                        <div class="purchase-cash-calculator-presets" aria-label="میان‌بر مدت تسویه">
                            <button type="button" data-purchase-cash-days="30">۱ ماه</button>
                            <button type="button" data-purchase-cash-days="60">۲ ماه</button>
                            <button type="button" data-purchase-cash-days="90" class="is-selected">۳ ماه</button>
                            <button type="button" data-purchase-cash-days="120">۴ ماه</button>
                        </div>
                        <small class="purchase-cash-calculator-hint">میان‌برها بر مبنای ماه ۳۰ روزه‌اند؛ روز دقیق مثل ۹۱ روز را هم می‌توان وارد کرد.</small>
                    </div>
                </div>
                <div class="purchase-cash-calculator-formula"><b>روش محاسبه</b><span>تنزیل ساده و غیرمرکب · ماه ۳۰ روزه</span><small>قیمت پس از تخفیف ÷ (۱ + نرخ ماهانه × روز ÷ ۳۰)</small></div>
            </section>
            <aside class="purchase-cash-calculator-panel purchase-cash-calculator-result" aria-live="polite">
                <div class="purchase-cash-calculator-panel-heading"><b>نتیجه اصلی محاسبه</b><span class="purchase-cash-calculator-live"><i></i> زنده</span></div>
                <div class="purchase-cash-calculator-main-result">
                    <small>ارزش نقدی معادل امروز · هر عدد</small><strong id="purchaseCashUnitResult">۸۳۹٬۷۳۲</strong><span>ریال</span>
                    <p>مبنای مقایسه خرید شرایطی با خرید نقدی</p>
                </div>
                <div class="purchase-cash-calculator-result-lines">
                    <div class="purchase-cash-calculator-group-title">خلاصه فاکتور خرید</div>
                    <div class="purchase-cash-calculator-line"><span>مبلغ اولیه فاکتور</span><b id="purchaseCashGrossTotal">۲۹٬۷۰۰٬۰۰۰</b></div>
                    <div class="purchase-cash-calculator-line is-discount"><span>تخفیف تأمین‌کننده</span><b id="purchaseCashDiscountAmount">۱٬۴۸۵٬۰۰۰</b></div>
                    <div class="purchase-cash-calculator-line is-total"><span>مبلغ خالص فاکتور</span><b id="purchaseCashNetTotal">۲۸٬۲۱۵٬۰۰۰</b></div>
                    <div class="purchase-cash-calculator-line"><span>قیمت واحد پس از تخفیف</span><b id="purchaseCashDiscountedUnit">۹۴۰٬۵۰۰</b></div>
                    <div class="purchase-cash-calculator-separator"></div>
                    <div class="purchase-cash-calculator-group-title">ارزش نقدی خرید</div>
                    <div class="purchase-cash-calculator-line"><span>ارزش نقدی هر عدد</span><b id="purchaseCashTotalResultUnit">۸۳۹٬۷۳۲</b></div>
                    <div class="purchase-cash-calculator-line is-total"><span>ارزش نقدی کل تعداد</span><b id="purchaseCashTotalResult">۲۵٬۱۹۱٬۹۶۴</b></div>
                    <div class="purchase-cash-calculator-line is-difference"><span>اختلاف خرید شرایطی با نقدی</span><b id="purchaseCashDifference">۳٬۰۲۳٬۰۳۶</b></div>
                </div>
            </aside>
        </div>
        <section class="purchase-cash-calculator-optional">
            <button type="button" class="purchase-cash-calculator-optional-trigger" id="togglePurchaseCashMarkup" aria-expanded="false">
                <span><b>محاسبه اختیاری قیمت فروش نقدی</b><small>در صورت نیاز، درصد دلخواهی روی ارزش نقدی خرید اضافه کنید.</small></span>
                <span id="purchaseCashMarkupState">نمایش +</span>
            </button>
            <div class="purchase-cash-calculator-optional-content" id="purchaseCashMarkupPanel" hidden>
                <div class="purchase-cash-calculator-markup-field">
                    <label for="purchaseCashMarkup">درصد افزایش روی قیمت نقدی خرید</label>
                    <div class="purchase-cash-calculator-unit-input"><input type="text" id="purchaseCashMarkup" value="30" inputmode="decimal" autocomplete="off" dir="ltr"><span>٪</span></div>
                    <div class="purchase-cash-calculator-presets">
                        <button type="button" data-purchase-cash-markup="25">۲۵٪</button>
                        <button type="button" data-purchase-cash-markup="30" class="is-selected">۳۰٪</button>
                    </div>
                    <small class="purchase-cash-calculator-hint">درصد ثابت نیست؛ هر مقدار دلخواه قابل ورود است.</small>
                </div>
                <div class="purchase-cash-calculator-suggested">
                    <div><small>قیمت فروش نقدی پیشنهادی هر عدد</small><strong id="purchaseCashSuggestedSaleUnit">۱٬۰۹۱٬۶۵۲</strong><span>ریال</span></div>
                    <div><small>قیمت فروش پیشنهادی کل</small><b id="purchaseCashSuggestedSaleTotal">۳۲٬۷۴۹٬۵۵۴ ریال</b></div>
                </div>
            </div>
        </section>
        <footer class="purchase-cash-calculator-footer">
            <p>قیمت نقدی خروجی اصلی است. درصد افزایش فقط یک برآورد اختیاری است و به هیچ فیلد یا سندی منتقل نمی‌شود.</p>
            <div class="purchase-cash-calculator-actions">
                <button type="button" class="purchase-cash-calculator-btn is-quiet" id="resetPurchaseCashCalculator">بازنشانی</button>
                <button type="button" class="purchase-cash-calculator-btn is-outline" id="copyPurchaseCashPrice">کپی قیمت نقدی</button>
                <button type="button" class="purchase-cash-calculator-btn is-primary" id="copyPurchaseCashSuggestedSale" hidden>کپی قیمت پیشنهادی</button>
            </div>
            <div class="purchase-cash-calculator-feedback" id="purchaseCashCalculatorFeedback" role="status" hidden></div>
        </footer>
    </section>
</div>