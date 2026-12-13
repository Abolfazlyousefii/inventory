<?php

namespace App\Http\Requests;

use App\Rules\IranianMobile;
use App\Services\Personnel\PersonnelDates;
use App\Support\PhoneNormalizer;
use Closure;
use Illuminate\Foundation\Http\FormRequest;

class ProfileUpdateRequest extends FormRequest
{
    protected function prepareForValidation(): void
    {
        $phone = $this->input('contact_phone');
        if (is_string($phone) && mb_strlen($phone) <= 24 && preg_match('/^[+\p{Nd}\s()\-]+$/u', $phone)) {
            $this->merge(['contact_phone' => PhoneNormalizer::normalize($phone)]);
        }
        if (is_string($this->input('national_code'))) {
            $code = PersonnelDates::digits($this->input('national_code'));
            $this->merge(['national_code' => $code === '' ? null : $code]);
        }
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, \Illuminate\Contracts\Validation\ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'contact_phone' => ['bail', 'nullable', 'string', new IranianMobile],
            'national_code' => [
                'bail', 'nullable', 'string', 'regex:/^[0-9]{10}$/D',
                function (string $attribute, string $value, Closure $fail): void {
                    $digits = array_map('intval', str_split($value));
                    $sum = 0;
                    foreach (array_slice($digits, 0, 9) as $index => $digit) {
                        $sum += (10 - $index) * $digit;
                    }
                    $check = $sum % 11;
                    if (count(array_unique($digits)) === 1 || $digits[9] !== ($check < 2 ? $check : 11 - $check)) {
                        $fail('کد ملی واردشده معتبر نیست.');
                    }
                },
            ],
            'birth_date' => ['nullable', 'string', 'max:10'],
        ];
    }

    public function messages(): array
    {
        return [
            'national_code.regex' => 'کد ملی باید ۱۰ رقم باشد.',
            'birth_date.max' => 'تاریخ تولد شمسی را با قالب ۱۳۷۵/۰۱/۳۱ وارد کنید.',
        ];
    }
}
