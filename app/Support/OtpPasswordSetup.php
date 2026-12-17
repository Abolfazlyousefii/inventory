<?php

namespace App\Support;

use App\Models\User;
use Illuminate\Http\Request;

/** Session-bound proof for optional local password setup after OTP login. */
final class OtpPasswordSetup
{
    private const PROOF = 'auth.otp_password_proof';

    public static function begin(Request $request, User $user, string $destination): void
    {
        $request->session()->put(self::PROOF, [
            'user_id' => (string) $user->getKey(),
            'verified_at' => now()->timestamp,
            'session_binding' => hash('sha256', $request->session()->getId()),
            'password_version' => self::passwordVersion($user),
            'destination' => $destination,
        ]);
    }

    public static function clear(Request $request): void
    {
        $request->session()->forget([self::PROOF, 'user_otp_challenge', 'user_login_phone']);
    }

    /** A pending marker lets middleware distinguish expiry from invalid session binding. */
    public static function pending(Request $request, ?User $user): bool
    {
        if (! $request->hasSession() || ! $user) {
            return false;
        }

        $proof = $request->session()->get(self::PROOF);

        return is_array($proof)
            && ($proof['user_id'] ?? null) === (string) $user->getKey();
    }

    public static function validForSession(Request $request, ?User $user): bool
    {
        if (! self::pending($request, $user) || ! $user->is_active || ! $user->can_access_erp) {
            return false;
        }

        $proof = $request->session()->get(self::PROOF);

        return hash_equals(hash('sha256', $request->session()->getId()), (string) ($proof['session_binding'] ?? ''))
            && hash_equals(self::passwordVersion($user), (string) ($proof['password_version'] ?? ''));
    }

    public static function recent(Request $request, ?User $user): bool
    {
        if (! self::validForSession($request, $user)) {
            return false;
        }

        $proof = $request->session()->get(self::PROOF);
        $age = now()->timestamp - (int) ($proof['verified_at'] ?? 0);

        return $age >= 0
            && $age < max(1, (int) config('jahesh.otp.password_setup_minutes', 10)) * 60;
    }

    /** Whether to show the optional setup offer, not an access requirement. */
    public static function requiresSetup(Request $request): bool
    {
        return self::recent($request, $request->user());
    }

    public static function destination(Request $request): string
    {
        $proof = $request->hasSession() ? $request->session()->get(self::PROOF) : null;
        $destination = is_array($proof) ? ($proof['destination'] ?? null) : null;

        return is_string($destination) && $destination !== ''
            ? $destination
            : route('access.unassigned');
    }

    public static function relativeDestination(Request $request): string
    {
        $destination = self::destination($request);
        $path = parse_url($destination, PHP_URL_PATH) ?: '/';
        $query = parse_url($destination, PHP_URL_QUERY);

        return $path.($query !== null && $query !== '' ? '?'.$query : '');
    }

    public static function isDestination(Request $request): bool
    {
        $destination = self::destination($request);
        $expectedPath = parse_url($destination, PHP_URL_PATH) ?: '/';
        $expectedQuery = parse_url($destination, PHP_URL_QUERY) ?: '';

        return in_array($request->method(), ['GET', 'HEAD'], true)
            && $request->getPathInfo() === $expectedPath
            && (string) $request->getQueryString() === (string) $expectedQuery;
    }

    private static function passwordVersion(User $user): string
    {
        return hash('sha256', (string) $user->getAuthPassword());
    }
}
