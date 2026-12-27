<?php

namespace App\Services\SalesWorkflow;

use App\Models\Customer;
use App\Support\PhoneNormalizer;
use App\Support\ProductFinderSearchNormalizer;
use App\Support\SalesActivityFormat;
use Illuminate\Database\Eloquent\Builder;

final class DiamondCustomerSearch
{
    /** @return list<array{id: int, name: string, mobile: string}> */
    public function search(string $query): array
    {
        $term = ProductFinderSearchNormalizer::compact($query);
        if ($term === '' || mb_strlen($term) > 120) {
            return [];
        }

        $customers = Customer::active();
        if (preg_match('/^\+?[0-9()-]+$/D', $term)) {
            $digits = str_replace(['(', ')', '-'], '', $term);
            // A short suffix beginning with 98 is not a country code.
            if (str_starts_with($digits, '+98') || str_starts_with($digits, '0098')
                || preg_match('/^989[0-9]{9}$/D', $digits)) {
                $digits = PhoneNormalizer::normalize($digits);
            }
            if (! ctype_digit($digits) || strlen($digits) < 4) {
                return [];
            }
            if (preg_match('/^09[0-9]{9}$/D', $digits)) {
                $digits = substr($digits, 1);
            }

            $customers->where(function (Builder $where) use ($digits) {
                $this->matchPhone($where, 'mobile', $digits);
                $where->orWhereHas('phones', fn (Builder $phones) => $this->matchPhone($phones, 'phone', $digits));
            });
        } elseif (preg_match('/\p{L}.*\p{L}/u', $term)) {
            $fullName = $customers->getConnection()->getDriverName() === 'sqlite'
                ? "COALESCE(first_name,'') || COALESCE(last_name,'')"
                : "CONCAT(COALESCE(first_name,''), COALESCE(last_name,''))";
            $pattern = '%'.strtr($term, ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
            $customers->where(function (Builder $where) use ($fullName, $pattern) {
                foreach (['name', $fullName, 'company_name'] as $column) {
                    $name = "REPLACE(REPLACE(REPLACE(REPLACE(REPLACE($column,'ي','ی'),'ى','ی'),'ك','ک'),'‌',''),' ','')";
                    $where->orWhereRaw("$name LIKE ? ESCAPE '!'", [$pattern]);
                }
            });
        } else {
            return [];
        }

        return $customers->orderBy('name')->orderBy('last_name')->orderBy('id')->limit(12)
            ->get(['id', 'name', 'first_name', 'last_name', 'company_name', 'mobile'])
            ->map(static fn (Customer $customer) => [
                'id' => (int) $customer->id,
                'name' => trim($customer->display_name) ?: (string) $customer->company_name,
                'mobile' => PhoneNormalizer::normalize((string) $customer->mobile),
            ])->all();
    }

    private function matchPhone(Builder $where, string $column, string $digits): void
    {
        $phone = "REPLACE(REPLACE(REPLACE(REPLACE($column,' ',''),'-',''),'(',''),')','')";
        $arabic = strtr($digits, array_combine(range(0, 9), mb_str_split('٠١٢٣٤٥٦٧٨٩')));
        $where->where(function (Builder $matches) use ($phone, $digits, $arabic) {
            foreach ([$digits, SalesActivityFormat::fa($digits), $arabic] as $variant) {
                $matches->orWhereRaw("$phone LIKE ?", ['%'.$variant.'%']);
            }
        });
    }
}
