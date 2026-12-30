<?php

use App\Models\Customer;
use App\Models\Supplier;
use App\Services\PersonDirectoryService;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

it('matches normalized primary phones across roles without counting hidden records', function () {
    $customer = Customer::factory()->create(['mobile' => '۰۹۱۲-۳۴۵۶۷۸۹', 'opening_balance' => 530]);
    $customer->phones()->create(['phone' => '09351111111', 'is_primary' => false]);
    $supplier = Supplier::create(['name' => 'شرکت نمونه', 'phone' => '+٩٨ (٩١٢) ٣٤٥ ٦٧٨٩']);
    Customer::factory()->create(['mobile' => '00989123456789'])->delete();
    Supplier::create(['name' => 'انبارگردانی', 'phone' => '09123456789'])
        ->forceFill(['is_inventory_adjustment_source' => true])->save();
    $other = Supplier::create(['name' => 'شماره دیگر', 'phone' => '09351111111']);

    $directory = app(PersonDirectoryService::class);
    $people = $directory->paginate(['role' => 'both', 'q' => '۰۰۹۸۹۱۲۳۴۵۶۷۸۹'])->items();
    expect($people)->toHaveCount(1)
        ->and($people[0])->toMatchArray([
            'key' => '09123456789', 'customer_id' => $customer->id,
            'supplier_id' => $supplier->id, 'balance' => 530,
        ]);

    // Secondary numbers are searchable but do not merge two accounts.
    $results = $directory->paginate(['q' => '۰۹۳۵۱۱۱۱۱۱۱'])->getCollection();
    expect($results->pluck('supplier_id')->all())->toEqualCanonicalizing([$supplier->id, $other->id]);
});

it('keeps duplicates separate even when a filter leaves just one matching customer', function () {
    $first = Customer::factory()->create(['mobile' => '09128889900', 'is_active' => true]);
    $second = Customer::factory()->create(['mobile' => '00989128889900', 'is_active' => false]);
    $supplier = Supplier::create(['name' => 'فروشگاه', 'phone' => '۹۱۲۸۸۸۹۹۰۰']);
    $directory = app(PersonDirectoryService::class);

    $keys = $directory->paginate(['q' => '09128889900'])->getCollection()->pluck('key');
    expect($keys->all())->toEqualCanonicalizing([
        'customer-'.$first->id, 'customer-'.$second->id, 'supplier-'.$supplier->id,
    ]);
    $active = $directory->paginate(['status' => 'active'])->items();
    expect($active)->toHaveCount(1)
        ->and($active[0]['key'])->toBe('customer-'.$first->id)
        ->and($active[0]['supplier_id'])->toBeNull();
});

it('never joins empty phones and orders tied timestamps consistently across pages', function () {
    $timestamp = '2026-03-01 10:00:00';
    $customer = Customer::factory()->create(['mobile' => '---', 'updated_at' => $timestamp]);
    $suppliers = [];
    for ($i = 0; $i < PersonDirectoryService::PER_PAGE; $i++) {
        $supplier = new Supplier(['name' => 'بدون شماره', 'phone' => $i % 2 ? null : '()']);
        $supplier->updated_at = $timestamp;
        $supplier->save();
        $suppliers[] = 'supplier-'.$supplier->id;
    }

    $directory = app(PersonDirectoryService::class);
    $first = $directory->paginate([]);
    request()->query->set('page', 2);
    $second = $directory->paginate([]);
    sort($suppliers, SORT_STRING);
    expect($first->hasMorePages())->toBeTrue()
        ->and($second->hasMorePages())->toBeFalse()
        ->and([...$first->getCollection()->pluck('key'), ...$second->getCollection()->pluck('key')])
        ->toBe(['customer-'.$customer->id, ...$suppliers]);
});
