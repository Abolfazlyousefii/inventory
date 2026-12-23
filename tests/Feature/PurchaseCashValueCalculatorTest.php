<?php

use App\Models\Supplier;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    config()->set('cache.default', 'array');
    $this->withoutVite();
    $user = User::factory()->create(['is_active' => true]);
    $user->assignRole(Role::findOrCreate('super_admin', 'web'));
    app(PermissionRegistrar::class)->forgetCachedPermissions();
    $this->actingAs($user);
    Supplier::query()->create(['name' => 'تأمین‌کننده ماشین‌حساب']);
});

it('renders the optional calculator outside the purchase form without changing the purchase form contract', function (): void {
    $page = $this->get(route('purchases.create'))->assertOk()->getContent();
    $formEnd = strpos($page, '</form>');
    $calculatorPosition = strpos($page, 'id="purchaseCashValueCalculatorModal"');
    expect($page)->toContain('id="openPurchaseCashValueCalculator"')
        ->toContain('id="purchaseForm"')
        ->toContain('name="items_json"')
        ->toContain('purchase-cash-value-calculator.css')
        ->toContain('purchase-cash-value-calculator.js')
        ->and($formEnd)->not->toBeFalse()
        ->and($calculatorPosition)->toBeGreaterThan($formEnd);
});

it('shows the single-unit cash value and selling recommendation with editable rate and markup', function (): void {
    $page = $this->get(route('purchases.create'))->assertOk()->getContent();
    expect($page)->toContain('id="openPurchaseCashValueCalculator"')
        ->toContain('id="closePurchaseCashValueCalculator"')
        ->toContain('id="purchaseCashMarkup" value="30"')
        ->toContain('id="purchaseCashMonthlyRate" value="4"')
        ->toContain('id="purchaseCashSuggestedSaleUnit"')
        ->toContain('id="purchaseCashUnitResult"')
        ->toContain('id="applyPurchaseCashSuggestedSale" hidden disabled')
        ->toContain('data-purchase-cash-days="0"')
        ->toContain('data-purchase-cash-days="30"')
        ->toContain('data-purchase-cash-days="60"')
        ->toContain('data-purchase-cash-days="90"')
        ->toContain('data-purchase-cash-days="120"')
        ->not->toContain('id="purchaseCashQuantity"');
});

it('offers a per-product action without bypassing the existing sale price approval and form handlers', function (): void {
    $page = $this->get(route('purchases.create'))->assertOk()->getContent();
    expect($page)->toContain('data-purchase-cash-product')
        ->toContain('onApply: CAN_CHANGE_SALE_PRICE')
        ->toContain('parseNumericInput(buyInput.value) !== purchaseUnitPrice')
        ->toContain('sellInput.value = String(price);')
        ->toContain('id="salePriceChangeModal"')
        ->toContain('name="sale_price_change_confirmed"');
});

it('uses a compact responsive dialog with readable inputs and collapsed calculation details', function (): void {
    $page = $this->get(route('purchases.create'))->assertOk()->getContent();
    $css = file_get_contents(public_path('css/purchase-cash-value-calculator.css'));
    expect($page)->toContain('<details id="purchaseCashDetails"')
        ->not->toContain('id="purchaseCashTotalResultUnit"')
        ->and($css)->toContain('width: min(840px, 100%)')
        ->and($css)->toContain('font-size: 15px')
        ->and($css)->toContain('border-color: rgba(255, 255, 255, .48)')
        ->and($css)->toContain('@media (max-width: 680px)')
        ->and($css)->toContain('grid-template-columns: minmax(0,1fr)')
        ->and($css)->toContain('prefers-reduced-motion');
});

it('renders actual markup, non-blocking warnings and a scoped status next to the sale price', function (): void {
    $page = $this->get(route('purchases.create'))->assertOk()->getContent();
    expect($page)->toContain('id="purchaseCashActualMarkup"')
        ->toContain('id="purchaseCashPriceWarning"')
        ->toContain('class="purchase-cash-card-price-row"')
        ->toContain('data-purchase-cash-status role="status" hidden')
        ->toContain('calculator.recordAppliedPrice(card, purchaseUnitPrice, price)')
        ->toContain('PurchaseCashValueCalculator?.refreshCardStatus(card)');
});
