<?php

namespace App\Http\Requests\Auth;

use App\Support\PhoneNormalizer;
use Illuminate\Auth\Events\Lockout;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class LoginRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'phone' => ['required', 'string'],
            'password' => ['required', 'string'],
        ];
    }

    public function messages(): array
    {
        return [
            'phone.required' => 'شماره موبایل را وارد کنید.',
            'phone.string' => 'شماره موبایل معتبر نیست.',
            'password.required' => 'رمز عبور را وارد کنید.',
            'password.string' => 'رمز عبور معتبر نیست.',
        ];
    }

    /**
     * Attempt to authenticate the request's credentials.
     *
     * @throws ValidationException
     */
    public function authenticate(): void
    {
        $loginColumn = Schema::hasColumn('users', 'phone') ? 'phone' : 'email';
        $login = $this->string('phone')->toString();
        // Use the same canonical phone value for lookup and rate limiting as OTP.
        // Do not transform the legacy email fallback or arbitrary identifiers.
        if ($loginColumn === 'phone' && preg_match('/\A[+0-9۰-۹٠-٩\s()-]+\z/u', $login) === 1) {
            $login = PhoneNormalizer::normalize($login);
            $this->merge(['phone' => $login]);
        }

        $this->ensureIsNotRateLimited();

        if ($login === '' || ! Auth::guard('web')->attempt([
            $loginColumn => $login,
            'password' => $this->string('password')->toString(),
            static fn ($query) => $query->activeErpUsers(),
        ], $this->boolean('remember'))) {
            RateLimiter::hit($this->throttleKey());

            throw ValidationException::withMessages([
                'phone' => 'شماره موبایل یا رمز عبور صحیح نیست، یا امکان ورود به این حساب وجود ندارد.',
            ]);
        }

        RateLimiter::clear($this->throttleKey());
    }

    /**
     * Ensure the login request is not rate limited.
     *
     * @throws ValidationException
     */
    public function ensureIsNotRateLimited(): void
    {
        if (! RateLimiter::tooManyAttempts($this->throttleKey(), 5)) {
            return;
        }

        event(new Lockout($this));

        $seconds = RateLimiter::availableIn($this->throttleKey());

        throw ValidationException::withMessages([
            'phone' => 'تعداد تلاش‌ها بیش از حد مجاز است. لطفاً پس از '.$seconds.' ثانیه دوباره تلاش کنید.',
        ]);
    }

    /**
     * Get the rate limiting throttle key for the request.
     */
    public function throttleKey(): string
    {
        return Str::transliterate(Str::lower($this->string('phone')).'|'.$this->ip());
    }
}
