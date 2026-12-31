<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureLearningCsrf
{
    public function handle(Request $request, Closure $next): Response
    {
        if (in_array($request->method(), ['GET', 'HEAD', 'OPTIONS'], true)) {
            return $next($request);
        }

        $submittedToken = $request->input('_token')
            ?: $request->header('X-CSRF-TOKEN')
            ?: $request->header('X-XSRF-TOKEN');

        abort_unless(
            is_string($submittedToken)
                && $submittedToken !== ''
                && hash_equals($request->session()->token(), $submittedToken),
            419,
            'درخواست منقضی شده است. صفحه را تازه‌سازی و دوباره تلاش کنید.'
        );

        return $next($request);
    }
}
