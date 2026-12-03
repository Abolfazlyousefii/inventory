<?php

namespace App\Support;

use Illuminate\Http\Request;

/** Canonicalize integer notation only; invalid, blank and fractional counts remain unchanged. */
final class StocktakeCountInput
{
    public static function quantities(mixed $values): mixed
    {
        if (! is_array($values)) {
            return $values;
        }
        foreach ($values as $id => $value) {
            if (! is_string($value)) {
                continue;
            }
            $normalized = str_replace(['۰', '۱', '۲', '۳', '۴', '۵', '۶', '۷', '۸', '۹', '٠', '١', '٢', '٣', '٤', '٥', '٦', '٧', '٨', '٩'], str_split('01234567890123456789'), trim($value));
            if (preg_match('/^[0-9]+$/D', $normalized)) {
                $values[$id] = ltrim($normalized, '0') ?: '0';
            }
        }

        return $values;
    }

    public static function request(Request $request): void
    {
        if ($request->has('actual_quantities')) {
            $request->merge(['actual_quantities' => self::quantities($request->input('actual_quantities'))]);
        }
        $products = $request->input('products');
        if (! is_array($products)) {
            return;
        }
        foreach ($products as &$product) {
            if (is_array($product) && array_key_exists('actual_quantities', $product)) {
                $product['actual_quantities'] = self::quantities($product['actual_quantities']);
            }
        }unset($product);
        $request->merge(['products' => $products]);
    }

    public static function messages(): array
    {
        $messages = [];
        foreach (['actual_quantities.*', 'products.*.actual_quantities.*'] as $field) {
            $messages[$field.'.integer'] = 'موجودی واقعی باید عدد صحیح نامنفی باشد؛ عدد اعشاری یا متن مجاز نیست.';
            $messages[$field.'.min'] = 'موجودی واقعی نمی‌تواند منفی باشد.';
            $messages[$field.'.max'] = 'موجودی واقعی بیشتر از حد مجاز است.';
        }

return $messages;
    }
}
