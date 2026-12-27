<?php

use App\Models\Customer;
use App\Services\SalesWorkflow\DiamondCustomerSearch;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->lookup = new DiamondCustomerSearch;
});

it('matches normalized primary and secondary numbers and returns the primary contact only once', function () {
    $customer = Customer::factory()->create([
        'name' => 'فروشگاه آزمایشی', 'mobile' => '۰۹۱۲ ۳۴۵-۹۸۷۶', 'notes' => 'خصوصی',
    ]);
    $customer->phones()->create(['phone' => '٠٩١١-٣٤٥-٩٨٧٦']);
    $result = [['id' => $customer->id, 'name' => 'فروشگاه آزمایشی', 'mobile' => '09123459876']];
    foreach (['+۹۸ (۹۱۲) ۳۴۵ ۹۸۷۶', '00989123459876', '989123459876', '۰۹۱۲۳۴۵۹۸۷۶', '٩٨٧٦', '09113459876'] as $term) {
        expect($this->lookup->search($term))->toBe($result);
    }
});

it('matches mixed Persian and Arabic spelling across full names and companies', function () {
    $customer = Customer::factory()->create([
        'name' => null, 'first_name' => 'علي', 'last_name' => 'كریم‌زاده', 'company_name' => 'شرکت فردا',
    ]);
    foreach (['علی  کریم زاده', 'كريم', 'شركت فردا'] as $term) {
        $rows = $this->lookup->search($term);
        expect(array_column($rows, 'id'))->toBe([$customer->id])
            ->and($rows[0]['name'])->toBe($customer->display_name);
    }
});

it('never returns an unfiltered directory or interprets search input as SQL wildcards', function () {
    Customer::factory()->create(['name' => 'مشتری', 'mobile' => '09123456789']);
    foreach (['', ' ‌ ', 'م', 'م ', '۰۹۱', '+98 ۹۱۲', '___', '%', 'مش%', 'مش_ری', '()--(())'] as $term) {
        expect($this->lookup->search($term))->toBe([]);
    }
});

it('excludes inactive and deleted customers and caps results even when names repeat', function () {
    $inactive = Customer::factory()->create(['name' => 'مشتری', 'is_active' => false, 'mobile' => '09123456789']);
    $deleted = Customer::factory()->create(['name' => 'مشتری', 'mobile' => '09123456788']);
    $deleted->delete();
    expect($this->lookup->search('مشتری'))->toBe([])
        ->and($this->lookup->search($inactive->mobile))->toBe([])
        ->and($this->lookup->search($deleted->mobile))->toBe([]);
    Customer::factory()->count(14)->create(['name' => 'مشتری']);
    expect($this->lookup->search('مشتری'))->toHaveCount(12);
});
