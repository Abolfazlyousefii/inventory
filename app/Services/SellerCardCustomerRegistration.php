<?php

namespace App\Services;

use App\Actions\Customers\CreateCustomerAction;
use App\Models\Customer;
use App\Models\CustomerPhone;
use App\Models\SellerBusinessCardLead;
use App\Models\User;
use App\Support\PhoneNormalizer;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class SellerCardCustomerRegistration
{
    public function __construct(
        private readonly CreateCustomerAction $createCustomer,
        private readonly CustomerOwnership $ownership,
    ) {}

    public function register(SellerBusinessCardLead $lead, User $seller): void
    {
        try {
            $this->registerOnce($lead, $seller);
        } catch (UniqueConstraintViolationException) {
            // A simultaneous registration for the same mobile may have committed first.
            $this->registerOnce($lead, $seller);
        }
    }

    private function registerOnce(SellerBusinessCardLead $lead, User $seller): void
    {
        DB::transaction(function () use ($lead, $seller) {
            $lead = SellerBusinessCardLead::whereKey($lead->id)->lockForUpdate()->firstOrFail();
            if ($lead->customer_id !== null) {
                return;
            }

            $customer = $this->findExistingCustomer($lead->mobile, $seller) ?? $this->createCustomer->execute([
                'name' => $lead->name,
                'company_name' => $lead->shop,
                'city' => $lead->city,
                'is_active' => true,
                'phones' => [['phone' => $lead->mobile]],
                'primary_phone' => 0,
            ], $seller);

            $lead->forceFill([
                'customer_id' => $customer->id,
                'status' => 'customer',
                'version' => $lead->version + 1,
            ])->save();
        }, 3);
    }

    private function findExistingCustomer(string $mobile, User $seller): ?Customer
    {
        // The directory also contains legacy numbers saved with prefixes or Persian digits.
        $primary = Customer::withTrashed()->whereNotNull('mobile')->select('id', 'mobile')->lazyById()
            ->filter(fn (Customer $customer) => PhoneNormalizer::normalize($customer->mobile) === $mobile)
            ->take(2)->pluck('id');
        $additional = CustomerPhone::query()->select('id', 'customer_id', 'phone')->lazyById()
            ->filter(fn (CustomerPhone $phone) => PhoneNormalizer::normalize($phone->phone) === $mobile)
            ->take(2)->pluck('customer_id');
        $ids = $primary->concat($additional)->unique()->values()->all();

        if ($ids === []) {
            return null;
        }

        $customer = count($ids) === 1
            ? $this->ownership->visible(Customer::query()->where('is_active', true), $seller)->whereKey($ids[0])->lockForUpdate()->first()
            : null;

        if ($customer === null) {
            throw ValidationException::withMessages(['person' => 'این شماره در پرونده‌ای غیرفعال، مشترک یا خارج از دسترسی شما ثبت شده است. برای بررسی با مسئول اشخاص هماهنگ کنید.']);
        }

        return $customer;
    }
}
