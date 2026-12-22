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

it('keeps calculator controls non-submitting and keeps the optional sale estimate collapsed by default', function (): void {
    $page = $this->get(route('purchases.create'))->assertOk()->getContent();
    expect($page)->toContain('id="openPurchaseCashValueCalculator"')
        ->toContain('id="closePurchaseCashValueCalculator"')
        ->toContain('type="button"')
        ->toContain('id="purchaseCashMarkupPanel" hidden')
        ->toContain('id="purchaseCashSupplierDays"')
        ->toContain('data-purchase-cash-days="30"')
        ->toContain('data-purchase-cash-days="60"')
        ->toContain('data-purchase-cash-days="90"')
        ->toContain('data-purchase-cash-days="120"');
});