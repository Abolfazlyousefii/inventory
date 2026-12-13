<?php

namespace App\Http\Controllers\Auth;

use App\Actions\UserAuth\IssueUserOtpAction;
use App\Contracts\OtpSender;
use App\Exceptions\OtpDeliveryFailed;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Models\UserLoginCode;
use App\Rules\IranianMobile;
use App\Support\FirstAllowedPageResolver;
use App\Support\OtpPasswordSetup;
use App\Support\PhoneNormalizer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\View\View;

class UserOtpLoginController extends Controller
{
    private const CHALLENGE = 'user_otp_challenge';
    private const PUBLIC_STATUS = 'اگر حساب فعالی با این شماره وجود داشته باشد، کد ورود ارسال می‌شود.';

    public function create(Request $request): View
    {
        $challenge = $request->session()->get(self::CHALLENGE);
        return view('auth.otp', [
            'challenge' => $challenge,
            'publicNotice' => self::PUBLIC_STATUS,
            'retryAfter' => $challenge ? $this->retryAfter($this->sendKey($challenge['phone'], $request)) : 0,
            'expiresMinutes' => max(1, (int) config('jahesh.otp.expires_minutes', 5)),
        ]);
    }

    public function request(Request $request, IssueUserOtpAction $issuer, OtpSender $sender): RedirectResponse|JsonResponse
    {
        $challenge = $request->session()->get(self::CHALLENGE);
        if ($request->has('challenge')) {
            if (! $this->matches($request, $challenge)) {
                return $this->staleChallenge($request);
            }
            $phone = $challenge['phone'];
        } else {
            $input = $request->input('phone');
            $phone = is_string($input) ? PhoneNormalizer::normalize($input) : '';
            $validator = Validator::make(['phone' => $phone], ['phone' => ['required', new IranianMobile]], [
                'phone.required' => 'شماره موبایل را وارد کنید.',
            ]);
            if ($validator->fails()) {
                return redirect()->route('login.otp')->withErrors($validator)->withInput(['phone' => $phone]);
            }
        }

        $key = $this->sendKey($phone, $request);
        // Guard check + increment together for simultaneous requests across sessions.
        $lock = Cache::lock($key.':lock', 10);
        if (! $lock->get()) {
            return redirect()->route('login.otp')->withErrors(['phone' => 'درخواست دیگری در حال پردازش است. کمی بعد دوباره تلاش کنید.']);
        }
        try {
            if ($this->retryAfter($key) > 0) {
                return redirect()->route('login.otp')->withErrors(['phone' => 'تا پایان زمان ارسال مجدد صبر کنید.'])
                    ->withInput(['phone' => $phone]);
            }
            RateLimiter::hit($key, 60); // Preserve the existing three-per-minute ceiling.
            RateLimiter::hit($key.':cooldown', max(1, (int) config('jahesh.otp.user_cooldown_seconds', 60)));
        } finally {
            $lock->release();
        }

        try {
            $issuer->execute($phone, $sender);
        } catch (OtpDeliveryFailed $exception) {
            // The public response must also be identical during delivery failure;
            // otherwise the error reveals whether an account exists.
            Log::warning('ERP OTP delivery failed.');
        }

        $request->session()->put(self::CHALLENGE, ['id' => Str::random(32), 'phone' => $phone]);
        $request->session()->forget('user_login_phone');
        return redirect()->route('login.otp')->with('status', self::PUBLIC_STATUS);
    }

    public function edit(Request $request): RedirectResponse|JsonResponse
    {
        $challenge = $request->session()->get(self::CHALLENGE);
        if (! $this->matches($request, $challenge)) {
            return $this->staleChallenge($request);
        }
        $request->session()->forget(self::CHALLENGE);
        return redirect()->route('login.otp')->withInput(['phone' => $challenge['phone']]);
    }

    public function verify(Request $request, FirstAllowedPageResolver $resolver): RedirectResponse|JsonResponse
    {
        $challenge = $request->session()->get(self::CHALLENGE);
        if (! $this->matches($request, $challenge)) {
            return $this->staleChallenge($request);
        }
        $input = $request->input('code');
        $code = is_string($input) ? PhoneNormalizer::normalizeDigits(trim($input)) : '';
        if (! preg_match('/\A[0-9]{6}\z/', $code)) {
            return $this->codeError($request, 'کد تأیید باید دقیقاً شش رقم باشد.');
        }

        $phone = $challenge['phone'];
        $key = 'user-otp-verify:'.hash('sha256', $phone.'|'.$request->ip());
        if (RateLimiter::tooManyAttempts($key, 10)) {
            return $this->codeError($request, 'تعداد تلاش‌ها بیش از حد مجاز است. کمی بعد دوباره تلاش کنید.');
        }
        RateLimiter::hit($key, 300);
        $user = DB::transaction(function () use ($phone, $code): ?User {
            $record = UserLoginCode::where('phone', $phone)->whereNull('consumed_at')->latest('id')->lockForUpdate()->first();
            if (! $record || $record->expires_at->lte(now()) || $record->attempts >= 5) {
                return null;
            }
            if (! Hash::check($code, $record->code_hash)) {
                $record->increment('attempts');
                return null;
            }
            $user = User::query()->activeErpUsers()->whereKey($record->user_id)->where('phone', $phone)->first();
            if (! $user) {
                return null;
            }
            $record->update(['consumed_at' => now()]);
            return $user;
        });
        if (! $user) {
            return $this->codeError($request, 'کد ورود صحیح نیست، منقضی شده یا تعداد تلاش‌ها بیش از حد مجاز است. در صورت نیاز کد جدید دریافت کنید.');
        }

        Auth::guard('web')->login($user);
        $request->session()->regenerate();
        $destination = $resolver->destination($user, $request);
        OtpPasswordSetup::begin($request, $user, $destination);
        RateLimiter::clear($key);

        if ($request->expectsJson()) {
            return response()->json([
                'ok' => true,
                'message' => 'کد تأیید شد؛ در حال ورود هستید.',
                'redirect' => OtpPasswordSetup::relativeDestination($request),
            ]);
        }

        return redirect()->to($destination);
    }

    private function matches(Request $request, ?array $challenge): bool
    {
        $id = $request->input('challenge');
        return $challenge !== null && is_string($id) && hash_equals($challenge['id'], $id);
    }

    private function staleChallenge(Request $request): RedirectResponse|JsonResponse
    {
        return $this->codeError($request, 'مرحلهٔ ورود تغییر کرده یا نشست پایان یافته است. شماره را بررسی و دوباره تلاش کنید.');
    }

    private function codeError(Request $request, string $message): RedirectResponse|JsonResponse
    {
        // Do not flash the OTP or the challenge token back into the session.
        if ($request->expectsJson()) {
            return response()->json(['ok' => false, 'message' => $message], 422);
        }

        return redirect()->route('login.otp')->withErrors(['code' => $message]);
    }

    private function sendKey(string $phone, Request $request): string
    {
        return 'user-otp-send:'.hash('sha256', $phone.'|'.$request->ip());
    }

    private function retryAfter(string $key): int
    {
        return max(RateLimiter::availableIn($key.':cooldown'),
            RateLimiter::tooManyAttempts($key, 3) ? RateLimiter::availableIn($key) : 0);
    }
}
