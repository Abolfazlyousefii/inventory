<?php

namespace App\Support;

use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/** A single JSON form value avoids PHP max_input_vars truncating large recipes. */
final class BundleFormPayload
{
    public static function merge(Request $request, array $fields = []): void
    {
        if ($request->has('bundle_form_payload')) {
            $request->merge(self::decode($request, $fields));
            // Flash only the decoded rows on validation failures.
            unset($request['bundle_form_payload']);
        }

        $values = $request->only([...$fields, 'bundle_shared_quantity', 'bundle_discount_value']);
        array_walk_recursive($values, static function (&$value): void {
            if (is_string($value)) $value = PhoneNormalizer::normalizeDigits($value);
        });
        $request->merge($values);
    }

    /** Variant existence and eligibility are checked in bulk by the recipe and pricing services. */
    public static function componentRules(bool $required = true): array
    {
        return [
            'components' => $required ? ['required', 'array', 'min:1'] : ['nullable', 'array'],
            'components.*' => ['array'],
            'components.*.variant_id' => ['required', 'integer', 'min:1', 'distinct'],
            'components.*.quantity' => ['required', 'integer', 'min:1', 'max:100000'],
            'components.*.discount_type' => ['nullable', 'in:percent,fixed'],
            'components.*.discount_value' => ['nullable', 'integer', 'min:0', 'max:999999999999'],
            'components.*.allocated_quantity' => ['nullable', 'integer', 'min:0', 'max:1000000'],
        ];
    }

    private static function decode(Request $request, array $fields): array
    {
        $raw = $request->input('bundle_form_payload');
        try {
            if (! is_string($raw) || strlen($raw) > 2_000_000) throw new \InvalidArgumentException;
            $decoded = json_decode($raw, true, 16, JSON_THROW_ON_ERROR);
            if (! is_array($decoded) || $decoded === [] || array_diff(array_keys($decoded), $fields)) {
                throw new \InvalidArgumentException;
            }
            foreach ($decoded as $rows) {
                if (! is_array($rows)) throw new \InvalidArgumentException;
            }
        } catch (\JsonException|\InvalidArgumentException $exception) {
            throw ValidationException::withMessages(['components' => 'اطلاعات اقلام بسته کامل یا معتبر نیست. صفحه را بررسی و دوباره ارسال کنید.']);
        }
        return $decoded;
    }
}
