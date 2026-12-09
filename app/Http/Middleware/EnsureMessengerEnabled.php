<?php

namespace App\Http\Middleware;

use App\Support\MessengerAccess;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureMessengerEnabled
{
    public function handle(Request $request, Closure $next): Response
    {
        abort_unless(MessengerAccess::enabled(), 403, 'پیام‌رسان داخلی غیرفعال شده است.');
        return $next($request);
    }
}
