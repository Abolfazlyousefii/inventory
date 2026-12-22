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
  emit(type, event = {}) { for (const callback of this.listeners[type] || []) callback({ target: this, key: '', ...event }); }
  click() { this.emit('click'); }
  focus() { this.focused = true; }
  setAttribute(name, value) { this.attributes[name] = value; }
  appendChild(element) { this.child = element; }
  select() {}
  remove() {}
}

function bootCalculatorUi() {
  const ids = [
    'purchaseCashValueCalculatorModal', 'openPurchaseCashValueCalculator', 'closePurchaseCashValueCalculator',
    'purchaseCashUnitPrice', 'purchaseCashQuantity', 'purchaseCashSupplierDiscount', 'purchaseCashSupplierDays',
    'purchaseCashMonthlyRate', 'purchaseCashMarkup', 'purchaseCashGrossTotal', 'purchaseCashDiscountAmount',
    'purchaseCashNetTotal', 'purchaseCashDiscountedUnit', 'purchaseCashUnitResult', 'purchaseCashTotalResultUnit',
    'purchaseCashTotalResult', 'purchaseCashDifference', 'purchaseCashSuggestedSaleUnit', 'purchaseCashSuggestedSaleTotal',
    'togglePurchaseCashMarkup', 'purchaseCashMarkupPanel', 'purchaseCashMarkupState',
    'copyPurchaseCashSuggestedSale', 'resetPurchaseCashCalculator', 'purchaseCashCalculatorFeedback', 'copyPurchaseCashPrice',
  ];
  const values = { purchaseCashUnitPrice: '990000', purchaseCashQuantity: '30', purchaseCashSupplierDiscount: '5', purchaseCashSupplierDays: '90', purchaseCashMonthlyRate: '4', purchaseCashMarkup: '30' };
  const elements = Object.fromEntries(ids.map(id => [id, new FakeElement(id, values[id] || '')]));
  elements.purchaseCashValueCalculatorModal.hidden = true;
  elements.purchaseCashMarkupPanel.hidden = true;
  elements.copyPurchaseCashSuggestedSale.hidden = true;
  const dayPresets = [30, 60, 90, 120].map(days => { const button = new FakeElement('day-' + days); button.dataset.purchaseCashDays = String(days); return button; });
  const markupPresets = [25, 30].map(rate => { const button = new FakeElement('markup-' + rate); button.dataset.purchaseCashMarkup = String(rate); return button; });
  const documentListeners = {};
  const document = {
    body: { style: { overflow: 'auto' } },
    getElementById: id => elements[id] || null,
    querySelectorAll: selector => selector === '[data-purchase-cash-days]' ? dayPresets : selector === '[data-purchase-cash-markup]' ? markupPresets : [],
    addEventListener: (type, callback) => { (documentListeners[type] ||= []).push(callback); },
    createElement: id => new FakeElement(id), execCommand: () => true,
  };
  const window = { document, navigator: { clipboard: { writeText: async () => {} } } };
  vm.runInNewContext(source, { window, Intl, Number, Math, Object, String, Array, parseFloat, isFinite });
  return { elements, dayPresets, document, documentListeners };
}

test('opens as a separate modal, supports day presets and keeps optional markup collapsed until requested', () => {
  const ui = bootCalculatorUi();
  const expectedCash = new Intl.NumberFormat('fa-IR', { maximumFractionDigits: 0 }).format(Math.round(990000 * 0.95 / 1.12));
  assert.equal(ui.elements.purchaseCashUnitResult.textContent, expectedCash);
  assert.equal(ui.elements.purchaseCashValueCalculatorModal.hidden, true);
  ui.elements.openPurchaseCashValueCalculator.click();
  assert.equal(ui.elements.purchaseCashValueCalculatorModal.hidden, false);
  assert.equal(ui.document.body.style.overflow, 'hidden');
  ui.dayPresets[0].click();
  assert.equal(ui.elements.purchaseCashSupplierDays.value, '30');
  assert.notEqual(ui.elements.purchaseCashUnitResult.textContent, expectedCash);
  ui.elements.togglePurchaseCashMarkup.click();
  assert.equal(ui.elements.purchaseCashMarkupPanel.hidden, false);
  assert.equal(ui.elements.copyPurchaseCashSuggestedSale.hidden, false);
  ui.documentListeners.keydown[0]({ key: 'Escape' });
  assert.equal(ui.elements.purchaseCashValueCalculatorModal.hidden, true);
  assert.equal(ui.document.body.style.overflow, 'auto');
});