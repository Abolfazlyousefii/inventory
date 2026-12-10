<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;

class EnsureSalesLimitsCsrf
{
    public function handle(Request $request, Closure $next)
    {
        if(!$request->isMethodSafe()){
            $token=$request->header('X-CSRF-TOKEN')?:$request->input('_token');
            abort_unless(is_string($token)&&$token!==''&&hash_equals((string)$request->session()->token(),$token),419,'نشست منقضی شده است؛ صفحه را تازه‌سازی کنید.');
        }
        return $next($request);
    }
}
