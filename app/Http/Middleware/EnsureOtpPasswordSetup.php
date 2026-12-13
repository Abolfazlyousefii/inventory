<?php

namespace App\Http\Middleware;

use App\Support\OtpPasswordSetup;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/** Keep OTP-authenticated users inside the existing password setup flow until completion. */
final class EnsureOtpPasswordSetup
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user('web');

        if (! $user || ! OtpPasswordSetup::pending($request, $user)) {
            return $next($request);
        }

        // Users may always leave the account, even if the short OTP proof has expired.
        if ($request->routeIs('logout')) {
            return $next($request);
        }

        if (! OtpPasswordSetup::recent($request, $user)) {
            Auth::guard('web')->logout();
            OtpPasswordSetup::clear($request);
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            $message = 'اعتبار احراز پیامکی پایان یافته است. برای ادامه دوباره با کد پیامکی وارد شوید.';

            if ($request->expectsJson()) {
                return response()->json([
                    'ok' => false,
                    'message' => $message,
                    'redirect' => route('login.otp', [], false),
                ], 401);
            }

            return redirect()->route('login.otp')->with('status', $message);
        }

        if ($request->routeIs('password.otp-setup')) {
            return $next($request);
        }

        if (OtpPasswordSetup::isDestination($request)) {
            return $next($request);
        }

        $destination = OtpPasswordSetup::destination($request);
        $message = 'برای ادامه کار، ابتدا رمز عبور جدید خود را تنظیم کنید.';

        if ($request->expectsJson()) {
            return response()->json([
                'ok' => false,
                'message' => $message,
                'redirect' => OtpPasswordSetup::relativeDestination($request),
            ], 423);
        }

        return redirect()->to($destination);
    }
}
