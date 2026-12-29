<?php

namespace App\Http\Middleware;

use App\Support\ArchivedUsers;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

class EnsureActiveUser
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = Auth::guard('web')->user();
        if ($user && ($user->is_active === false || $user->can_access_erp === false || ArchivedUsers::contains($user->getKey()))) {
            Auth::guard('web')->logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            return redirect()->route('login')->withErrors([
                'phone' => 'حساب کاربری شما غیرفعال شده است.',
            ]);
        }

        return $next($request);
    }
}
