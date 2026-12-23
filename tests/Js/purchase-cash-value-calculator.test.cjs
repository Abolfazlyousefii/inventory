const { test } = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');

const source = fs.readFileSync('public/js/purchase-cash-value-calculator.js', 'utf8');
const context = { window: {}, Intl, Number, Math, Object, String, Array, parseFloat, isFinite };
vm.runInNewContext(source, context);
const calculator = context.window.PurchaseCashValueCalculator;

test('calculates the discounted supplier invoice and today cash equivalent using simple discounting', () => {
  const result = calculator.calculate({ purchaseUnitPrice: 990000, quantity: 30, supplierDiscountPercent: 5, supplierDays: 90, monthlyDiscountRate: 4 });
  assert.equal(result.grossTotal, 29700000);
  assert.equal(result.discountAmount, 1485000);
  assert.equal(result.netTotal, 28215000);
  assert.equal(result.discountedUnitPrice, 940500);
  assert.ok(Math.abs(result.cashUnitPrice - 839732.1428571428) < 0.0001);
  assert.ok(Math.abs(result.cashTotal - 25191964.285714287) < 0.001);
  assert.ok(Math.abs(result.cashDifferenceTotal - 3023035.7142857122) < 0.001);
});

test('uses exact day input such as 91 days and does not compound monthly interest', () => {
  const result = calculator.calculate({ purchaseUnitPrice: 940500, quantity: 1, supplierDiscountPercent: 0, supplierDays: 91, monthlyDiscountRate: 4 });
  const expected = 940500 / (1 + (0.04 * 91 / 30));
  assert.ok(Math.abs(result.cashUnitPrice - expected) < 0.000001);
  assert.notEqual(result.cashUnitPrice, 940500 / Math.pow(1.04, 91 / 30));
});

test('a cash purchase with zero settlement days keeps the discounted unit price', () => {
  const result = calculator.calculate({ purchaseUnitPrice: 500000, quantity: 2, supplierDiscountPercent: 10, supplierDays: 0, monthlyDiscountRate: 4 });
  assert.equal(result.cashUnitPrice, 450000);
  assert.equal(result.cashTotal, 900000);
  assert.equal(result.cashDifferenceTotal, 0);
});

test('optional markup is independent and can be changed from 25 to 30 percent', () => {
  const base = { purchaseUnitPrice: 100000, quantity: 1, supplierDiscountPercent: 0, supplierDays: 0, monthlyDiscountRate: 4 };
  const twentyFive = calculator.calculate({ ...base, markupPercent: 25 });
  const thirty = calculator.calculate({ ...base, markupPercent: 30 });
  assert.equal(twentyFive.cashUnitPrice, 100000);
  assert.equal(twentyFive.suggestedCashSaleUnitPrice, 125000);
  assert.equal(thirty.suggestedCashSaleUnitPrice, 130000);
});

test('normalizes Persian and Arabic numerals and grouped amounts', () => {
  assert.equal(calculator.parseNumber('۹۹۰٬۰۰۰'), 990000);
  assert.equal(calculator.parseNumber('٩٩٠,٠٠٠'), 990000);
  assert.equal(calculator.parseNumber('۹۱'), 91);
});

test('clamps discount to 100 percent and prevents invalid negative inputs from creating negative results', () => {
  const result = calculator.calculate({ purchaseUnitPrice: -100, quantity: -4, supplierDiscountPercent: 150, supplierDays: -90, monthlyDiscountRate: -4 });
  assert.equal(result.grossTotal, 0);
  assert.equal(result.discountedUnitPrice, 0);
  assert.equal(result.cashUnitPrice, 0);
  assert.equal(result.cashTotal, 0);
});

const base = { purchaseUnitPrice: '۹۹۰٬۰۰۰', supplierDiscountPercent: 5, supplierDays: 90, monthlyDiscountRate: 4, markupPercent: 30 };

test('quotes a single unit and rounds only the selling price to the nearest 1000 toman', () => {
  const q = calculator.quote(base);
  assert.equal(q.valid, true);
  assert.ok(Math.abs(q.cashUnitPrice - 839732.1428571428) < .001);
  assert.ok(Math.abs(q.suggestedCashSaleUnitPrice - 1091651.7857142857) < .001);
  assert.equal(q.roundedSalePrice, 1090000);
  assert.equal(calculator.quote({ ...base, quantity: 50 }).roundedSalePrice, q.roundedSalePrice);
});

test('accepts 25 percent and exact days, and handles cash purchases', () => {
  const q = calculator.quote({ ...base, supplierDays: 91, markupPercent: 25 });
  assert.ok(Math.abs(q.cashUnitPrice - 940500 / (1 + .04 * 91 / 30)) < .001);
  assert.equal(q.roundedSalePrice, 1050000);
  assert.equal(calculator.quote({ ...base, supplierDays: 0 }).cashUnitPrice, 940500);
  assert.equal(calculator.quote({ ...base, supplierDays: 0, supplierDiscountPercent: 0, monthlyDiscountRate: 0 }).roundedSalePrice, 1290000);
});

test('rejects invalid entries rather than suggesting a zero or misleading selling price', () => {
  for (const patch of [{purchaseUnitPrice:''},{purchaseUnitPrice:'abc'},{purchaseUnitPrice:'1e6'},{purchaseUnitPrice:-1},{supplierDays:-1},{supplierDays:1.5},{supplierDiscountPercent:100},{supplierDiscountPercent:101},{monthlyDiscountRate:''},{markupPercent:-1},{purchaseUnitPrice:100}]) {
    assert.equal(calculator.quote({ ...base, ...patch }).valid, false, JSON.stringify(patch));
  }
});

class FakeElement {
  constructor(id, value = '') {
    this.id = id; this.value = value; this.textContent = ''; this.hidden = false;
    this.dataset = {}; this.style = {}; this.listeners = {}; this.attributes = {}; this.classes = new Set();
    this.classList = {
      toggle: (name, force) => { if (force === undefined ? !this.classes.has(name) : force) this.classes.add(name); else this.classes.delete(name); },
      add: name => this.classes.add(name), remove: name => this.classes.delete(name), contains: name => this.classes.has(name),
    };
  }
  addEventListener(type, callback) { (this.listeners[type] ||= []).push(callback); }
  emit(type, event = {}) { for (const callback of this.listeners[type] || []) callback({ target: this, key: '', preventDefault() {}, ...event }); }
  click() { if (!this.disabled) this.emit('click'); }
  focus() { this.focused = true; }
  setAttribute(name, value) { this.attributes[name] = value; }
  appendChild(element) { this.child = element; }
  select() {}
  remove() {}
}

function bootCalculatorUi() {
  const ids = [
    'purchaseCashValueCalculatorModal', 'openPurchaseCashValueCalculator', 'closePurchaseCashValueCalculator',
    'purchaseCashUnitPrice', 'purchaseCashSupplierDiscount', 'purchaseCashSupplierDays',
    'purchaseCashMonthlyRate', 'purchaseCashMarkup', 'purchaseCashDiscountedUnit', 'purchaseCashUnitResult',
    'purchaseCashSuggestedSaleUnit', 'purchaseCashSuggestedSaleExact', 'purchaseCashSuggestedSaleToman',
    'purchaseCashMarkupLabel', 'purchaseCashActualMarkup', 'purchaseCashPriceWarning', 'purchaseCashValidation', 'purchaseCashProductName', 'purchaseCashContextHint',
    'purchaseCashDetails', 'applyPurchaseCashSuggestedSale',
    'copyPurchaseCashSuggestedSale', 'resetPurchaseCashCalculator', 'purchaseCashCalculatorFeedback', 'copyPurchaseCashPrice',
  ];
  const values = { purchaseCashUnitPrice: '', purchaseCashSupplierDiscount: '0', purchaseCashSupplierDays: '0', purchaseCashMonthlyRate: '4', purchaseCashMarkup: '30' };
  const elements = Object.fromEntries(ids.map(id => [id, new FakeElement(id, values[id] || '')]));
  elements.purchaseCashValueCalculatorModal.hidden = true;
  const dayPresets = [0, 30, 60, 90, 120].map(days => { const button = new FakeElement('day-' + days); button.dataset.purchaseCashDays = String(days); return button; });
  const markupPresets = [25, 30].map(rate => { const button = new FakeElement('markup-' + rate); button.dataset.purchaseCashMarkup = String(rate); return button; });
  const documentListeners = {};
  const copied = [];
  const document = {
    body: { style: { overflow: 'auto' } },
    getElementById: id => elements[id] || null,
    querySelectorAll: selector => selector === '[data-purchase-cash-days]' ? dayPresets : selector === '[data-purchase-cash-markup]' ? markupPresets : [],
    addEventListener: (type, callback) => { (documentListeners[type] ||= []).push(callback); },
    createElement: id => new FakeElement(id), execCommand: () => true,
  };
  const window = { document, navigator: { clipboard: { writeText: async value => { copied.push(value); } } } };
  vm.runInNewContext(source, { window, Intl, Number, Math, Object, String, Array, parseFloat, isFinite });
  return { elements, dayPresets, markupPresets, document, documentListeners, copied, api: window.PurchaseCashValueCalculator };
}

test('standalone modal starts without sample prices and shows both outputs without changing a purchase', async () => {
  const ui = bootCalculatorUi(), e = ui.elements;
  assert.equal(e.purchaseCashValueCalculatorModal.hidden, true);
  e.openPurchaseCashValueCalculator.click();
  assert.equal(e.purchaseCashValueCalculatorModal.hidden, false);
  assert.equal(ui.document.body.style.overflow, 'hidden');
  assert.equal(e.purchaseCashUnitPrice.value, '');
  assert.equal(e.copyPurchaseCashSuggestedSale.disabled, true);
  assert.equal(e.applyPurchaseCashSuggestedSale.hidden, true);
  e.purchaseCashUnitPrice.value = '990000';
  e.purchaseCashSupplierDiscount.value = '5';
  ui.dayPresets[3].click();
  assert.equal(e.purchaseCashSupplierDays.value, '90');
  assert.equal(e.purchaseCashUnitResult.textContent, '۸۳۹٬۷۳۲');
  assert.equal(e.purchaseCashSuggestedSaleUnit.textContent, '۱٬۰۹۰٬۰۰۰');
  e.copyPurchaseCashSuggestedSale.click();
  await Promise.resolve();
  assert.equal(ui.copied[0], '1090000');
  ui.markupPresets[0].click();
  assert.equal(e.purchaseCashSuggestedSaleUnit.textContent, '۱٬۰۵۰٬۰۰۰');
  ui.documentListeners.keydown[0]({ key: 'Escape', preventDefault() {} });
  assert.equal(e.purchaseCashValueCalculatorModal.hidden, true);
  assert.equal(ui.document.body.style.overflow, 'auto');
});

test('scoped modal keeps the actual purchase price read-only and applies the rounded selling price only on explicit action', () => {
  const ui = bootCalculatorUi(), e = ui.elements;
  const card = { buy: 990000, sell: 200000, quantity: 30, discount: 5 };
  const other = { buy: 990000, sell: 200000 };
  ui.api.openForProduct({ name: 'F-022', purchaseUnitPrice: card.buy, onApply: price => { card.sell = price; return true; } });
  assert.equal(e.purchaseCashUnitPrice.readOnly, true);
  assert.equal(e.purchaseCashProductName.textContent, 'F-022');
  e.purchaseCashSupplierDiscount.value = '5';
  ui.dayPresets[3].click();
  assert.equal(card.sell, 200000);
  e.purchaseCashMonthlyRate.value = '';
  e.purchaseCashMonthlyRate.emit('input');
  assert.equal(e.applyPurchaseCashSuggestedSale.disabled, true);
  e.purchaseCashMonthlyRate.value = '4';
  e.purchaseCashMonthlyRate.emit('input');
  e.applyPurchaseCashSuggestedSale.click();
  assert.deepEqual(card, { buy: 990000, sell: 1090000, quantity: 30, discount: 5 });
  assert.deepEqual(other, { buy: 990000, sell: 200000 });
  assert.equal(e.purchaseCashValueCalculatorModal.hidden, true);
  ui.api.openForProduct({ name: 'other', purchaseUnitPrice: other.buy, onApply: () => false });
  e.applyPurchaseCashSuggestedSale.click();
  assert.equal(e.purchaseCashValueCalculatorModal.hidden, false);
  assert.equal(other.sell, 200000);
  e.resetPurchaseCashCalculator.click();
  assert.equal(e.purchaseCashUnitPrice.value, '۹۹۰٬۰۰۰');
  assert.equal(e.purchaseCashSupplierDays.value, '0');
  e.closePurchaseCashValueCalculator.click();
  ui.api.openForProduct({ name: 'read only', purchaseUnitPrice: other.buy });
  assert.equal(e.applyPurchaseCashSuggestedSale.hidden, true);
});


test('reports actual markup and distinguishes nominal purchase price from cash-equivalent cost', () => {
  const q = calculator.quote({ purchaseUnitPrice: 200000, supplierDiscountPercent: 10, supplierDays: 120, monthlyDiscountRate: 4, markupPercent: 25 });
  assert.equal(q.roundedSalePrice, 190000);
  assert.ok(Math.abs(q.actualMarkupPercent - 22.4444444444) < .00001);
  assert.equal(q.belowPurchasePrice, true);
  assert.equal(q.belowCashPrice, false);
  const loss = calculator.quote({ purchaseUnitPrice: 104000, supplierDiscountPercent: 0, supplierDays: 0, monthlyDiscountRate: 4, markupPercent: 0 });
  assert.equal(loss.belowCashPrice, true);
  assert.ok(loss.actualMarkupPercent < 0);
});

test('formats typed Rial amounts without accepting invalid letters or decimals', () => {
  assert.equal(calculator.formatPurchaseInput('200000'), '۲۰۰٬۰۰۰');
  assert.equal(calculator.formatPurchaseInput('۲۰۰٬۰۰۰۱'), '۲٬۰۰۰٬۰۰۱');
  assert.equal(calculator.formatPurchaseInput('20x0'), '20x0');
  assert.equal(calculator.formatPurchaseInput('20.5'), '20.5');
  assert.equal(calculator.formatPurchaseInput(''), '');
});

test('applied-price state is scoped to one card and invalidates on buy or manual sale edits', () => {
  const ui = bootCalculatorUi();
  const makeCard = () => {
    const buy = new FakeElement('buy', '200,000'), sell = new FakeElement('sell', '190,000'), status = new FakeElement('status');
    status.hidden = true;
    const card = { querySelector: selector => ({ '[data-product-buy]': buy, '[data-product-sell]': sell, '[data-purchase-cash-status]': status })[selector] };
    return { card, buy, sell, status };
  };
  const first = makeCard(), second = makeCard();
  ui.api.recordAppliedPrice(first.card, 200000, 190000);
  assert.equal(first.status.dataset.state, 'applied');
  assert.equal(first.status.hidden, false);
  ui.api.refreshCardStatus(second.card);
  assert.equal(second.status.hidden, true);
  first.buy.value = '210,000';
  ui.api.refreshCardStatus(first.card);
  assert.equal(first.status.dataset.state, 'stale');
  assert.equal(first.sell.value, '190,000');
  first.sell.value = '220,000';
  ui.api.refreshCardStatus(first.card);
  assert.equal(first.status.hidden, true);
  first.sell.value = '190,000';
  ui.api.refreshCardStatus(first.card);
  assert.equal(first.status.hidden, true);
});


test('shows actual markup and an informative warning, and clears both when input is invalid', () => {
  const ui = bootCalculatorUi(), e = ui.elements;
  ui.api.openForProduct({ name: 'AUX', purchaseUnitPrice: 200000 });
  e.purchaseCashSupplierDiscount.value = '10';
  ui.dayPresets[4].click();
  ui.markupPresets[0].click();
  assert.equal(e.purchaseCashActualMarkup.textContent, '۲۲٫۴۴٪');
  assert.equal(e.purchaseCashMarkupLabel.textContent, '۲۵٪');
  assert.equal(e.purchaseCashPriceWarning.hidden, false);
  assert.equal(e.purchaseCashPriceWarning.dataset.state, 'warning');
  e.purchaseCashMonthlyRate.value = '';
  e.purchaseCashMonthlyRate.emit('input');
  assert.equal(e.purchaseCashActualMarkup.textContent, '—');
  assert.equal(e.purchaseCashPriceWarning.hidden, true);
});
